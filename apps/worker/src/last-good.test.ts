import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import worker from './index';

/** GitHub refuses the Worker often. The last good answer stands in, dated, for up to a week. */
const HOUR = 3600 * 1000;
const store = new Map<string, { body: string; until: number }>();
let github: (url: string) => Response;

beforeEach(() => {
  vi.useFakeTimers({ now: new Date('2026-12-20T10:00:00Z') });
  store.clear();
  // The Cache API as far as the Worker uses it: an entry lives for its max-age.
  vi.stubGlobal('caches', {
    default: {
      match: async (key: URL) => {
        const hit = store.get(key.href);
        return hit && hit.until > Date.now() ? new Response(hit.body) : undefined;
      },
      put: async (key: URL, res: Response) => {
        const seconds = Number(/max-age=(\d+)/.exec(res.headers.get('Cache-Control') ?? '')?.[1]);
        store.set(key.href, { body: await res.text(), until: Date.now() + seconds * 1000 });
      },
    },
  });
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string) => github(url))
  );
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

const refuse = () => new Response('{"message":"API rate limit exceeded"}', { status: 403, statusText: 'rate limit' });
const release = () => Response.json({ tag_name: 'v0.1.0-alpha', published_at: '2026-12-03T10:00:00Z' });

async function ask(path: string) {
  const headers = { Origin: 'https://monitoring.bloodkings.eu' };
  const res = await worker.fetch(new Request(`https://api.bloodkings.eu${path}`, { headers }), {}, undefined);
  return { status: res.status, readAt: res.headers.get('X-Read-At'), body: await res.json(), headers: res.headers };
}

describe('poslední dobrá odpověď GitHubu', () => {
  it('čerstvá odpověď žádné datum nenese', async () => {
    github = release;
    const { status, readAt, body } = await ask('/api/versions');
    expect([status, readAt]).toEqual([200, null]);
    expect(body).toEqual({ monitoring: 'v0.1.0-alpha', latestReleaseDate: '2026-12-03' });
  });

  it('když GitHub odmítne, vrátí ji i s dobou čtení a prohlížeč ji smí přečíst', async () => {
    github = release;
    await ask('/api/versions');
    vi.advanceTimersByTime(48 * HOUR);
    github = refuse;
    const { status, readAt, body, headers } = await ask('/api/versions');
    expect([status, readAt]).toEqual([200, '2026-12-20T10:00:00.000Z']);
    expect(body).toEqual({ monitoring: 'v0.1.0-alpha', latestReleaseDate: '2026-12-03' });
    expect(headers.get('Access-Control-Expose-Headers')).toBe('X-Read-At');
  });

  it('verze z odkazu ke stažení nezahodí den, který je už známý', async () => {
    const zipOf = (tag: string) => (url: string) =>
      url.startsWith('https://api.github.com/')
        ? refuse()
        : new Response(null, {
            status: 302,
            headers: { Location: `https://github.com/BKPepe/monitoring/releases/download/${tag}/x.zip` },
          });
    github = release;
    await ask('/api/versions');
    vi.advanceTimersByTime(HOUR);
    github = zipOf('v0.1.0-alpha');
    // The same release, asked now: its day holds and the answer is no older one.
    const same = await ask('/api/versions');
    expect(same.body).toEqual({ monitoring: 'v0.1.0-alpha', latestReleaseDate: '2026-12-03' });
    expect(same.readAt).toBeNull();
    vi.advanceTimersByTime(HOUR);
    github = zipOf('v0.1.1-alpha');
    expect((await ask('/api/versions')).body).toEqual({ monitoring: 'v0.1.1-alpha', latestReleaseDate: null });
  });

  it('po týdnu už ne a bez ní zůstane chyba chybou', async () => {
    github = refuse;
    expect((await ask('/api/versions')).status).toBe(503);
    github = release;
    await ask('/api/versions');
    vi.advanceTimersByTime(7 * 24 * HOUR);
    github = refuse;
    expect((await ask('/api/versions')).status).toBe(503);
  });

  it('odmítnutí se nikdy neuloží, další návštěva se zeptá znovu', async () => {
    github = refuse;
    await ask('/api/changelog');
    expect(store.size).toBe(0);
    github = () => Response.json([]);
    expect((await ask('/api/changelog')).status).toBe(200);
  });

  it('platí i pro seznam vydání', async () => {
    github = () => Response.json([{ tag_name: 'v0.1.0-alpha', html_url: 'x' }]);
    await ask('/api/changelog');
    vi.advanceTimersByTime(24 * HOUR);
    github = refuse;
    const { status, readAt, body } = await ask('/api/changelog');
    expect([status, readAt]).toEqual([200, '2026-12-20T10:00:00.000Z']);
    expect(body).toHaveLength(1);
  });
});
