import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import worker from './index';

/** What anyone may ask the Worker for must not reach the hosting every time, nor wait without an end. */
const store = new Map<string, { body: string; until: number }>();
let upstream: ReturnType<typeof vi.fn>;

beforeEach(() => {
  vi.useFakeTimers({ now: new Date('2026-12-26T10:00:00Z') });
  store.clear();
  vi.stubGlobal('caches', {
    default: {
      match: async (key: URL | Request | string) => {
        const hit = store.get(String(key instanceof Request ? key.url : key));
        return hit && hit.until > Date.now() ? new Response(hit.body) : undefined;
      },
      put: async (key: URL | Request | string, res: Response) => {
        const seconds = Number(/max-age=(\d+)/.exec(res.headers.get('Cache-Control') ?? '')?.[1]);
        store.set(String(key instanceof Request ? key.url : key), {
          body: await res.text(),
          until: Date.now() + seconds * 1000,
        });
      },
    },
  });
  upstream = vi.fn(async () => Response.json({ stale: false, lastRunAt: '2026-12-26T09:59:30Z', ageSecs: 30 }));
  vi.stubGlobal('fetch', upstream);
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

const ask = (path: string) => worker.fetch(new Request(`https://api.example.test${path}`), {}, undefined);
const read = async (res: Response) => (await res.json()) as { healthy: boolean; checkedAt: string };

it('stav hlídače se hostingu ptá nejvýš jednou za minutu a odpověď řekne, kdy to bylo', async () => {
  const first = await ask('/api/watchdog');
  const answer = await read(first);
  expect([first.status, answer.healthy, answer.checkedAt]).toEqual([200, true, '2026-12-26T10:00:00.000Z']);
  vi.advanceTimersByTime(59_000);
  expect(await read(await ask('/api/watchdog'))).toEqual(answer);
  expect(upstream).toHaveBeenCalledTimes(1);

  vi.advanceTimersByTime(2_000);
  expect((await read(await ask('/api/watchdog'))).checkedAt).toBe('2026-12-26T10:01:01.000Z');
  expect(upstream).toHaveBeenCalledTimes(2);
});

it('chybu hlídač řekne i z mezipaměti, stále jako 503', async () => {
  upstream.mockImplementation(async () => new Response('', { status: 500 }));
  expect((await ask('/api/watchdog')).status).toBe(503);
  expect((await ask('/api/watchdog')).status).toBe(503);
  expect(upstream).toHaveBeenCalledTimes(1);
});

it('ohlášený výpadek jde do připojené KV a stav hlídače řekne, že ji má', async () => {
  vi.spyOn(console, 'log').mockImplementation(() => {});
  const kept = new Map<string, string>();
  const kv = {
    get: async (key: string) => kept.get(key) ?? null,
    put: async (key: string, value: string) => void kept.set(key, value),
  };
  const env = {
    WATCHDOG_DISCORD_WEBHOOK: 'https://discord.example.test/hook',
    WATCHDOG_STATE: kv as unknown as KVNamespace,
  };
  upstream.mockImplementation(async (url: string) =>
    url === env.WATCHDOG_DISCORD_WEBHOOK
      ? new Response(null, { status: 204 })
      : Response.json({ stale: true, lastRunAt: '2026-12-26T09:00:00Z', ageSecs: 3600 })
  );
  await worker.scheduled({} as ScheduledController, env);
  expect([...kept.values()].map((entry) => JSON.parse(entry))).toEqual([
    expect.objectContaining({ healthy: false, lastRunAt: '2026-12-26T09:00:00Z' }),
  ]);

  const state = async (bindings: object) => {
    const res = await worker.fetch(new Request('https://api.example.test/api/watchdog'), bindings, undefined);
    return ((await res.json()) as { stateStoreConfigured: boolean }).stateStoreConfigured;
  };
  expect([await state(env), await state({})]).toEqual([true, false]);
});

it('zkušební zpráva odejde jen s tokenem a v jazyce hlídače', async () => {
  const env = {
    WATCHDOG_TEST_TOKEN: 'token',
    WATCHDOG_DISCORD_WEBHOOK: 'https://discord.example.test/hook',
    WATCHDOG_LANG: 'en',
  };
  const send = (token: string) => {
    const headers = { Authorization: `Bearer ${token}` };
    const url = 'https://api.example.test/api/watchdog/test';
    return worker.fetch(new Request(url, { method: 'POST', headers }), env, undefined);
  };
  expect((await send('other')).status).toBe(404);
  expect(upstream).not.toHaveBeenCalled();
  expect((await send('token')).status).toBe(200);
  expect(upstream.mock.calls.map(([url, init]) => [url, JSON.parse(init.body).content.split(' - ')[0]])).toEqual([
    [env.WATCHDOG_DISCORD_WEBHOOK, '🧪 **A test of the watchdog**'],
  ]);
});

it('každý dotaz na GitHub má časový limit', async () => {
  for (const path of ['/api/versions', '/api/changelog', '/api/agents']) {
    upstream.mockClear();
    await ask(path);
    expect(upstream).toHaveBeenCalled();
    for (const [, init] of upstream.mock.calls) expect(init?.signal, path).toBeInstanceOf(AbortSignal);
  }
});

// /api/test fetched any address for anybody. No page of the site asks for it or for the other three now.
it('cizí adresu Worker nenačte a na zrušené dotazy odpoví 404', async () => {
  for (const path of ['/api/test?url=https%3A%2F%2Fexample.com', '/api/stats', '/api/contributors', '/api/status']) {
    expect((await ask(path)).status, path).toBe(404);
  }
  expect(upstream).not.toHaveBeenCalled();
});
