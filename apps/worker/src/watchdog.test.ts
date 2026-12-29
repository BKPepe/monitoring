import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  WATCHDOG_DEFAULT_TARGET,
  WATCHDOG_RETRY_PAUSES_MS,
  healthcheckSignal,
  pingHealthcheck,
  probeWebhook,
  runWatchdogCheck,
  sendWatchdogAlert,
  timingSafeEqual,
  watchdogAlertToSend,
  watchdogTestText,
  watchdogTick,
  type WatchdogCache,
  type WatchdogDeps,
  type WatchdogKv,
  type WatchdogResult,
} from './watchdog';

// The watchdog is the one alert left when cron on the hosting dies. Every
// branch runs here on a fake fetch and a fake cache, never the network.
const WEBHOOK = 'https://discord.com/api/webhooks/1/test';
const HEALTHCHECK = 'https://hc-ping.com/00000000-0000-4000-8000-000000000000';
const STATUS_OK = { stale: false, lastRunAt: '2026-11-01T10:00:00+01:00', ageSecs: 42, maxAgeSecs: 900 };

/** The Cache API of one data centre as a Map: what was put is matched until its max-age ends. */
class FakeCache implements WatchdogCache {
  readonly entries = new Map<string, { response: Response; until: number }>();
  async match(key: string) {
    const entry = this.entries.get(key);
    return entry && entry.until > Date.now() ? entry.response.clone() : undefined;
  }
  async put(key: string, response: Response) {
    const seconds = Number(/max-age=(\d+)/.exec(response.headers.get('Cache-Control') ?? '')?.[1]);
    this.entries.set(key, { response: response.clone(), until: Date.now() + seconds * 1000 });
  }
}

/** Workers KV as a Map, the same one for every data centre. */
class FakeKv implements WatchdogKv {
  readonly entries = new Map<string, string>();
  readonly ttls: number[] = [];
  async get(key: string) {
    return this.entries.get(key) ?? null;
  }
  async put(key: string, value: string, options: { expirationTtl: number }) {
    this.entries.set(key, value);
    this.ttls.push(options.expirationTtl);
  }
}

type Answer = Response | Error | (() => Response);

/**
 * Answers the status URL with `status` and the webhook with `discord`; records
 * every call. An Error is thrown as a network failure would be.
 */
function fakeFetch(
  status: Answer,
  discord: Answer = new Response(null, { status: 204 }),
  healthcheck: Answer = new Response('OK')
) {
  const answer = (a: Answer) => {
    if (a instanceof Error) throw a;
    return typeof a === 'function' ? a() : a.clone();
  };
  return vi.fn(async (input: string, _init?: RequestInit) =>
    answer(input === WEBHOOK ? discord : input.startsWith(HEALTHCHECK) ? healthcheck : status)
  );
}

function deps(
  fetch: WatchdogDeps['fetch'],
  options: {
    webhook?: string | null;
    cache?: WatchdogCache | null;
    kv?: WatchdogKv;
    healthcheck?: string;
    lang?: string;
    wait?: WatchdogDeps['wait'];
  } = {}
) {
  const webhook = options.webhook === undefined ? WEBHOOK : options.webhook;
  return {
    env: {
      ...(webhook === null ? {} : { WATCHDOG_DISCORD_WEBHOOK: webhook }),
      ...(options.healthcheck ? { WATCHDOG_HEALTHCHECK_URL: options.healthcheck } : {}),
      ...(options.lang ? { WATCHDOG_LANG: options.lang } : {}),
      ...(options.kv ? { WATCHDOG_STATE: options.kv } : {}),
    },
    fetch,
    cache: options.cache === undefined ? new FakeCache() : options.cache,
    wait: options.wait ?? (async () => {}),
  } satisfies WatchdogDeps;
}

/** The pings the outside switch got: the URL and the body sent along. */
const healthcheckPings = (fetch: ReturnType<typeof fakeFetch>) =>
  fetch.mock.calls
    .filter(([url]) => url.startsWith(HEALTHCHECK))
    .map(([url, init]) => ({ url, body: String(init?.body ?? '') }));

/** How many times the status API was asked. */
const statusCalls = (fetch: ReturnType<typeof fakeFetch>) =>
  fetch.mock.calls.filter(([url]) => url === WATCHDOG_DEFAULT_TARGET).length;

const discordPosts = (fetch: ReturnType<typeof fakeFetch>) =>
  fetch.mock.calls
    .filter(([url, init]) => url === WEBHOOK && init?.method === 'POST')
    .map(([, init]) => JSON.parse(String(init?.body)).content as string);

afterEach(() => {
  vi.restoreAllMocks();
  vi.useRealTimers();
});

describe('kontrola sběru dat', () => {
  it('běžící cron je zdravý s časem posledního běhu a odezvou měřenou odsud', async () => {
    const fetch = fakeFetch(Response.json(STATUS_OK));
    const result = await runWatchdogCheck(deps(fetch));
    expect(result).toMatchObject({ healthy: true, reason: null, lastRunAt: STATUS_OK.lastRunAt, ageSecs: 42 });
    expect(result.latencyMs).toBeGreaterThanOrEqual(0);
    expect(fetch).toHaveBeenCalledWith(
      WATCHDOG_DEFAULT_TARGET,
      expect.objectContaining({ headers: { 'User-Agent': 'BloodKings-Monitoring-Watchdog' } })
    );
  });

  it('WATCHDOG_TARGET_URL přepíše sledovanou adresu', async () => {
    const fetch = fakeFetch(Response.json(STATUS_OK));
    await runWatchdogCheck({ ...deps(fetch), env: { WATCHDOG_TARGET_URL: 'https://test.example/status' } });
    expect(fetch.mock.calls[0][0]).toBe('https://test.example/status');
  });

  it('zastavený cron řekne, jak dávno běžel a jaký je limit', async () => {
    const fetch = fakeFetch(
      Response.json({ stale: true, lastRunAt: STATUS_OK.lastRunAt, ageSecs: 1260, maxAgeSecs: 900 })
    );
    expect(await runWatchdogCheck(deps(fetch))).toMatchObject({
      healthy: false,
      reason: 'Sběr dat stojí - poslední běh před 21 min (limit 15 min)',
      ageSecs: 1260,
    });
  });

  it('cron, který nikdy neběžel, se odliší od zastaveného', async () => {
    const fetch = fakeFetch(Response.json({ stale: true, lastRunAt: null, ageSecs: null, maxAgeSecs: 900 }));
    expect((await runWatchdogCheck(deps(fetch))).reason).toBe('Sběr dat stojí - cron zatím neproběhl ani jednou');
  });

  it('HTTP chyba a nečitelná odpověď nejsou zdravé a nic si nedomýšlejí', async () => {
    const http = await runWatchdogCheck(deps(fakeFetch(new Response('oops', { status: 500 }))));
    expect(http).toMatchObject({
      healthy: false,
      reason: 'Status server vrátil HTTP 500',
      lastRunAt: null,
      ageSecs: null,
    });
    const html = await runWatchdogCheck(deps(fakeFetch(new Response('<html>', { status: 200 }))));
    expect(html).toMatchObject({ healthy: false, reason: 'Odpověď status serveru nejde přečíst jako JSON' });
  });

  it('odpověď bez pole stale (prázdný objekt, cizí JSON) není zdravá', async () => {
    for (const body of [{}, { ok: true }, { stale: 'no' }]) {
      const result = await runWatchdogCheck(deps(fakeFetch(Response.json(body))));
      expect(result).toMatchObject({
        healthy: false,
        reason: 'Odpověď status serveru neobsahuje stav sběru (chybí pole stale)',
      });
    }
  });

  it('nedosažitelný server nemá odezvu, jen důvod', async () => {
    const result = await runWatchdogCheck(deps(fakeFetch(new Error('connect ECONNREFUSED'))));
    expect(result).toMatchObject({
      healthy: false,
      reason: 'Status server neodpovídá: connect ECONNREFUSED',
      latencyMs: null,
    });
  });
});

describe('rozhodnutí o alertu', () => {
  /** A check at `checkedAt`. Without `lastRunAt` the server did not answer. */
  const check = (healthy: boolean, checkedAt: string, lastRunAt: string | null): WatchdogResult => ({
    healthy,
    answered: lastRunAt !== null,
    reason: healthy ? null : 'x',
    latencyMs: null,
    lastRunAt,
    ageSecs: null,
    checkedAt,
  });
  const down = check(false, '2026-12-29T10:20:00.000Z', '2026-12-29T11:00:00+01:00');
  const later = check(false, '2026-12-29T10:25:00.000Z', '2026-12-29T11:00:00+01:00');
  const up = check(true, '2026-12-29T10:30:00.000Z', '2026-12-29T11:29:00+01:00');

  it('výpadek jednou, obnova jen po ohlášeném výpadku', () => {
    expect(watchdogAlertToSend(down, null)).toBe('outage');
    expect(watchdogAlertToSend(later, down)).toBeNull();
    expect(watchdogAlertToSend(up, down)).toBe('recovery');
    expect(watchdogAlertToSend(up, up)).toBeNull();
    expect(watchdogAlertToSend(up, null)).toBeNull();
    expect(watchdogAlertToSend(down, up)).toBe('outage');
  });

  it('sběr, který po ohlášeném výpadku běžel a zase stojí, je další výpadek', () => {
    const another = check(false, '2026-12-29T12:00:00.000Z', '2026-12-29T12:40:00+01:00');
    expect(watchdogAlertToSend(another, down)).toBe('outage');
    // Once an hour at most: with a limit shorter than the interval of cron
    // every run would look like the end of one outage and the start of another.
    expect(watchdogAlertToSend({ ...another, checkedAt: '2026-12-29T11:15:00.000Z' }, down)).toBeNull();
    // The server kept silent first, then it says when its collection stopped:
    // before that silence it is the same outage, after it another one.
    const silent = check(false, '2026-12-29T11:00:00.000Z', null);
    expect(
      watchdogAlertToSend(check(false, '2026-12-29T12:30:00.000Z', '2026-12-29T11:59:00+01:00'), silent)
    ).toBeNull();
    expect(watchdogAlertToSend(another, silent)).toBe('outage');
    expect(watchdogAlertToSend(silent, down)).toBeNull();
  });

  it('výpadek, který trvá, se připomene po dni', () => {
    const at = (checkedAt: string) => watchdogAlertToSend(check(false, checkedAt, down.lastRunAt), down);
    expect(at('2026-12-30T10:15:00.000Z')).toBeNull();
    expect(at('2026-12-30T10:20:00.000Z')).toBe('outage');
  });
});

describe('běh hlídače', () => {
  it('ohlášený výpadek se nezopakuje, obnova se ohlásí jednou', async () => {
    let status = Response.json({ ...STATUS_OK, stale: true, ageSecs: 1800 });
    const fetch = fakeFetch(() => status.clone());
    const d = deps(fetch);
    expect((await watchdogTick(d)).alertSent).toBe(true);
    expect((await watchdogTick(d)).alertSent).toBe(false);
    status = Response.json(STATUS_OK);
    expect((await watchdogTick(d)).alertSent).toBe(true);
    expect((await watchdogTick(d)).alertSent).toBe(false);
    const posts = discordPosts(fetch);
    expect(posts).toHaveLength(2);
    expect(posts[0]).toContain('**Monitoring nesbírá data**\nSběr dat stojí - poslední běh před 30 min (limit 15 min)');
    expect(posts[1]).toBe('🟢 **Monitoring zase běží** - server odpovídá a cron se ozval v očekávaném intervalu.');
    // A collection that stands still is an answer, nobody is asked twice.
    expect(statusCalls(fetch)).toBe(4);
  });

  // While a deploy replaces the files, one request can end in an error. That
  // used to be an outage of the collection, and its end five minutes later.
  it('ztracená odpověď není výpadek: hlídač se v tomtéž běhu zeptá znovu', async () => {
    const bad: (Response | Error)[][] = [
      [new Error('The operation was aborted due to timeout')],
      [new Response('error', { status: 520 }), new Response('<html>')],
    ];
    for (const lost of bad) {
      const answers = [...lost];
      const fetch = fakeFetch(() => {
        const next = answers.shift();
        if (next instanceof Error) throw next;
        return next ?? Response.json(STATUS_OK);
      });
      const wait = vi.fn(async (_ms: number) => {});
      expect(await watchdogTick(deps(fetch, { wait }))).toMatchObject({ healthy: true, alertSent: false });
      expect(discordPosts(fetch)).toEqual([]);
      expect(wait.mock.calls.map(([ms]) => ms)).toEqual(WATCHDOG_RETRY_PAUSES_MS.slice(0, lost.length));
    }
  });

  it('server, který neodpoví ani napotřetí, má vlastní nadpis a radu, ne cron', async () => {
    const fetch = fakeFetch(new Response('error', { status: 503 }));
    expect((await watchdogTick(deps(fetch))).alertSent).toBe(true);
    expect(statusCalls(fetch)).toBe(3);
    const [post] = discordPosts(fetch);
    expect(post).toContain('**Server monitoringu neodpovídá, jak má**\nStatus server vrátil HTTP 503');
    expect(post).toContain('Hlídač se zeptal 3×');
    expect(post).not.toMatch(/cron|nesbírá data/);
  });

  it('když server mezi dotazy odpoví, že sběr stojí, platí to', async () => {
    let first = true;
    const fetch = fakeFetch(() => {
      if (first) {
        first = false;
        throw new Error('timeout');
      }
      return Response.json({ ...STATUS_OK, stale: true, ageSecs: 1800 });
    });
    await watchdogTick(deps(fetch));
    expect(statusCalls(fetch)).toBe(2);
    expect(discordPosts(fetch)[0]).toContain('**Monitoring nesbírá data**');
  });

  it('výpadek, který Discord nepřevzal, se další běh pošle znovu (R184)', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    let discord = new Response('rate limited', { status: 429 });
    const fetch = fakeFetch(Response.json({ ...STATUS_OK, stale: true }), () => discord.clone());
    const d = deps(fetch);
    expect((await watchdogTick(d)).alertSent).toBe(false);
    discord = new Response(null, { status: 204 });
    expect((await watchdogTick(d)).alertSent).toBe(true);
    expect((await watchdogTick(d)).alertSent).toBe(false);
    expect(discordPosts(fetch)).toHaveLength(2);
  });

  it('nedoručená obnova se zkusí znovu, ohlášený výpadek zatím trvá', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const cache = new FakeCache();
    await watchdogTick(deps(fakeFetch(Response.json({ ...STATUS_OK, stale: true })), { cache }));
    let discord: Response | Error = new Error('network down');
    const fetch = fakeFetch(Response.json(STATUS_OK), () => {
      if (discord instanceof Error) throw discord;
      return discord.clone();
    });
    expect((await watchdogTick(deps(fetch, { cache }))).alertSent).toBe(false);
    discord = new Response(null, { status: 204 });
    expect((await watchdogTick(deps(fetch, { cache }))).alertSent).toBe(true);
    expect((await watchdogTick(deps(fetch, { cache }))).alertSent).toBe(false);
  });

  it('bez webhooku nic neodejde, zaloguje se to a výpadek se nepovažuje za ohlášený', async () => {
    const error = vi.spyOn(console, 'error').mockImplementation(() => {});
    const cache = new FakeCache();
    const fetch = fakeFetch(Response.json({ ...STATUS_OK, stale: true }));
    const result = await watchdogTick(deps(fetch, { webhook: null, cache }));
    expect(result.alertSent).toBe(false);
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(cache.entries.size).toBe(0);
    expect(error).toHaveBeenCalledWith(
      '[watchdog] WATCHDOG_DISCORD_WEBHOOK není nastaven, alert nemá kam odejít:',
      expect.stringContaining('Monitoring nesbírá data')
    );
  });

  it('zdravý sběr bez ohlášeného výpadku nic neposílá', async () => {
    const fetch = fakeFetch(Response.json(STATUS_OK));
    expect((await watchdogTick(deps(fetch))).alertSent).toBe(false);
    expect(discordPosts(fetch)).toEqual([]);
  });

  /** One run of the cron trigger, five minutes after the last one. Tells whether it sent an alert. */
  const nextRun = async (d: WatchdogDeps) => {
    vi.useFakeTimers({ toFake: ['Date'], now: Date.now() + 300_000 });
    return (await watchdogTick(d)).alertSent;
  };

  // Cloudflare picks the data centre of every run and each has its own cache.
  it('s KV se výpadek i jeho konec ohlásí jednou, ať běh pustí kterékoli datacentrum', async () => {
    const kv = new FakeKv();
    const [prague, vienna] = [new FakeCache(), new FakeCache()];
    let status: Response | Error = new Error('connect ECONNREFUSED');
    const fetch = fakeFetch(() => {
      if (status instanceof Error) throw status;
      return status.clone();
    });
    const tick = (cache: FakeCache) => nextRun(deps(fetch, { cache, kv }));
    expect([await tick(prague), await tick(vienna)]).toEqual([true, false]);
    status = Response.json(STATUS_OK);
    expect([await tick(vienna), await tick(prague)]).toEqual([true, false]);
    // Prague remembers its first outage still, KV its end. A server that
    // keeps silent again is another outage.
    status = new Error('connect ECONNREFUSED');
    expect([await tick(prague), await tick(vienna)]).toEqual([true, false]);
    expect(discordPosts(fetch).map((post) => post.slice(0, 2))).toEqual(['🔴', '🟢', '🔴']);
    // The entry outlives the reminder after a day, or the end would not be told.
    expect(Math.min(...kv.ttls)).toBeGreaterThan(86_400);
  });

  it('KV, která selže, hlídače neumlčí ani nerozkřičí: zastoupí ji cache', async () => {
    const error = vi.spyOn(console, 'error').mockImplementation(() => {});
    const refused = async () => {
      throw new Error('KV PUT failed: 429 Too Many Requests');
    };
    // What breaks before the outage, and what only before its end.
    for (const [first, then] of [
      [{ put: refused }, {}],
      [{ get: refused }, {}],
      [{ get: refused, put: refused }, {}],
      [{}, { put: refused }],
    ]) {
      const kv = Object.assign(new FakeKv(), first);
      const cache = new FakeCache();
      let status = Response.json({ ...STATUS_OK, stale: true });
      const fetch = fakeFetch(() => status.clone());
      const d = deps(fetch, { cache, kv });
      expect([await nextRun(d), await nextRun(d)]).toEqual([true, false]);
      status = Response.json(STATUS_OK);
      Object.assign(kv, then);
      expect([await nextRun(d), await nextRun(d)]).toEqual([true, false]);
    }
    expect(error).toHaveBeenCalledWith('[watchdog] KV did not keep what was told: Error');
  });

  it('záznam, kterému hlídač nerozumí, výpadek neumlčí ani nevymyslí', async () => {
    for (const entry of ['', '1', '{}', '{"healthy":', 'null', '{"healthy":false}']) {
      const sent = [];
      for (const stale of [true, false]) {
        const kv = new FakeKv();
        kv.entries.set('last-told', entry);
        const fetch = fakeFetch(Response.json({ ...STATUS_OK, stale }));
        sent.push((await watchdogTick(deps(fetch, { cache: null, kv }))).alertSent);
      }
      expect(sent, entry).toEqual([true, entry === '{"healthy":false}']);
    }
  });

  it('bez KV se výpadek, který trvá, ohlásí každou hodinu', async () => {
    const d = deps(fakeFetch(Response.json({ ...STATUS_OK, stale: true })));
    const sent = [];
    for (let run = 0; run <= 24; run++) sent.push(await nextRun(d));
    expect(sent.flatMap((yes, run) => (yes ? [run * 5] : []))).toEqual([0, 60, 120]);
  });

  it('bez Cache API hlídač nic nepamatuje a výpadek hlásí každý běh', async () => {
    const fetch = fakeFetch(Response.json({ ...STATUS_OK, stale: true }));
    const d = deps(fetch, { cache: null });
    await watchdogTick(d);
    await watchdogTick(d);
    expect(discordPosts(fetch)).toHaveLength(2);
  });
});

describe('odeslání a ověření webhooku', () => {
  it('alert jde jako JSON POST s textem v content', async () => {
    const fetch = fakeFetch(Response.json(STATUS_OK));
    expect(await sendWatchdogAlert(deps(fetch), 'zkouška')).toEqual({ ok: true, detail: null });
    expect(fetch.mock.calls[0][1]).toMatchObject({ method: 'POST', headers: { 'Content-Type': 'application/json' } });
    expect(discordPosts(fetch)).toEqual(['zkouška']);
  });

  it('odmítnutí Discordem nese kód v důvodu', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const fetch = fakeFetch(Response.json(STATUS_OK), new Response('nope', { status: 404 }));
    expect(await sendWatchdogAlert(deps(fetch), 'x')).toEqual({
      ok: false,
      detail: 'Discord odmítl webhook: HTTP 404',
    });
  });

  it('platný webhook se ověří jednou za hodinu, ne při každém dotazu', async () => {
    const fetch = fakeFetch(Response.json(STATUS_OK), Response.json({ id: '1' }));
    const d = deps(fetch);
    expect(await probeWebhook(d)).toEqual({ valid: true, detail: null });
    expect(await probeWebhook(d)).toEqual({ valid: true, detail: null });
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(fetch.mock.calls[0][1]).toMatchObject({ method: 'GET' });
  });

  it('smazaný webhook je neplatný, výpadek ověření je neznámo, ne neplatný', async () => {
    const gone = await probeWebhook(deps(fakeFetch(Response.json(STATUS_OK), new Response(null, { status: 404 }))));
    expect(gone.valid).toBe(false);
    expect(gone.detail).toContain('HTTP 404');
    const busy = await probeWebhook(deps(fakeFetch(Response.json(STATUS_OK), new Response(null, { status: 503 }))));
    expect(busy).toEqual({ valid: null, detail: 'Ověření nevyšlo (HTTP 503), platnost webhooku neznámá' });
    const late = Object.assign(new Error('The operation was aborted due to timeout'), { name: 'TimeoutError' });
    const down = await probeWebhook(deps(fakeFetch(Response.json(STATUS_OK), late)));
    expect(down).toEqual({ valid: null, detail: 'Ověření nevyšlo: TimeoutError' });
  });

  // The runtime puts a mistyped address into the message, and anyone may ask /api/watchdog.
  it('adresu webhooku neřekne ani chyba, která ji nese v textu', async () => {
    const error = vi.spyOn(console, 'error').mockImplementation(() => {});
    const d = deps(fakeFetch(Response.json(STATUS_OK), new TypeError(`Invalid URL: ${WEBHOOK}`)));
    const said = [await probeWebhook(d), await sendWatchdogAlert(d, 'x')];
    expect(said.map((s) => s.detail)).toEqual(['Ověření nevyšlo: TypeError', 'Odeslání selhalo: TypeError']);
    expect(JSON.stringify([said, error.mock.calls])).not.toContain(WEBHOOK);
  });

  it('bez webhooku se nic neověřuje', async () => {
    const fetch = fakeFetch(Response.json(STATUS_OK));
    expect(await probeWebhook(deps(fetch, { webhook: null }))).toEqual({ valid: null, detail: null });
    expect(fetch).not.toHaveBeenCalled();
  });
});

describe('externí hlídač hlídače', () => {
  const set = { WATCHDOG_DISCORD_WEBHOOK: WEBHOOK };
  const state = {
    webhookValid: true as boolean | null,
    alertDue: false,
    alertDelivered: false,
  };

  it('chybějící nebo neplatný webhook a nedoručený alert jsou selhání, zbytek je v pořádku', () => {
    expect(healthcheckSignal(set, state)).toEqual({ ok: true, reason: null });
    expect(healthcheckSignal(set, { ...state, webhookValid: null })).toEqual({ ok: true, reason: null });
    expect(healthcheckSignal({}, state).reason).toContain('WATCHDOG_DISCORD_WEBHOOK');
    expect(healthcheckSignal(set, { ...state, alertDue: true }).reason).toContain('Discord ho nepřevzal');
    expect(healthcheckSignal(set, { ...state, webhookValid: false }).reason).toContain('neplatí');
    // A message that got through just now beats an hour-old probe.
    expect(healthcheckSignal(set, { webhookValid: false, alertDue: true, alertDelivered: true }).ok).toBe(true);
  });

  it('bez adresy se nepinguje a webhook se při běhu neověřuje', async () => {
    const fetch = fakeFetch(Response.json(STATUS_OK));
    expect((await watchdogTick(deps(fetch))).externalPing).toBeNull();
    expect(fetch).toHaveBeenCalledTimes(1);
  });

  it('zdravý běh pošle ping na samotnou adresu; webhook se ověří jednou za hodinu', async () => {
    const fetch = fakeFetch(Response.json(STATUS_OK));
    const d = deps(fetch, { healthcheck: HEALTHCHECK });
    expect((await watchdogTick(d)).externalPing).toBe(true);
    expect((await watchdogTick(d)).externalPing).toBe(true);
    expect(healthcheckPings(fetch)).toEqual([
      { url: HEALTHCHECK, body: '' },
      { url: HEALTHCHECK, body: '' },
    ]);
    expect(fetch.mock.calls.filter(([url, init]) => url === WEBHOOK && init?.method === 'GET')).toHaveLength(1);
  });

  it('ohlášený výpadek sběru je úspěch hlídače, ne selhání', async () => {
    const fetch = fakeFetch(Response.json({ ...STATUS_OK, stale: true }));
    const result = await watchdogTick(deps(fetch, { healthcheck: HEALTHCHECK }));
    expect(result).toMatchObject({ healthy: false, alertSent: true, externalPing: true });
    expect(healthcheckPings(fetch)).toEqual([{ url: HEALTHCHECK, body: '' }]);
  });

  it('alert, který Discord nepřevzal, jde na /fail s důvodem', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const fetch = fakeFetch(
      Response.json({ ...STATUS_OK, stale: true }),
      new Response('rate limited', { status: 429 })
    );
    expect((await watchdogTick(deps(fetch, { healthcheck: HEALTHCHECK }))).alertSent).toBe(false);
    expect(healthcheckPings(fetch)).toEqual([
      { url: `${HEALTHCHECK}/fail`, body: 'Hlídač měl poslat alert do Discordu, ale Discord ho nepřevzal.' },
    ]);
  });

  it('smazaný webhook i chybějící webhook jdou na /fail, i když se nic hlásit nemuselo', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const gone = fakeFetch(Response.json(STATUS_OK), new Response(null, { status: 404 }));
    await watchdogTick(deps(gone, { healthcheck: `${HEALTHCHECK}/` }));
    expect(healthcheckPings(gone)).toEqual([
      {
        url: `${HEALTHCHECK}/fail`,
        body: 'Discord webhook hlídače neplatí (smazaný nebo přegenerovaný): alert by nedorazil.',
      },
    ]);
    const none = fakeFetch(Response.json(STATUS_OK));
    await watchdogTick(deps(none, { webhook: null, healthcheck: HEALTHCHECK }));
    expect(healthcheckPings(none)[0].url).toBe(`${HEALTHCHECK}/fail`);
    expect(healthcheckPings(none)[0].body).toContain('WATCHDOG_DISCORD_WEBHOOK');
  });

  it('nedostupný externí hlídač běh nerozbije a jeho adresa se nezaloguje', async () => {
    const error = vi.spyOn(console, 'error').mockImplementation(() => {});
    const fetch = fakeFetch(
      Response.json(STATUS_OK),
      undefined,
      new TypeError(`Fetch API cannot load: ${HEALTHCHECK}`)
    );
    const result = await watchdogTick(deps(fetch, { healthcheck: HEALTHCHECK }));
    expect(result).toMatchObject({ healthy: true, externalPing: false });
    expect(error).toHaveBeenCalledWith('[watchdog] Ping externího hlídače selhal: TypeError');
    expect(JSON.stringify(error.mock.calls)).not.toContain('hc-ping.com');
  });

  it('odpověď 200 bez "OK" (neznámá kontrola, omezení) se nepočítá za doručenou', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const d = deps(fakeFetch(Response.json(STATUS_OK), undefined, new Response('not found')), {
      healthcheck: HEALTHCHECK,
    });
    expect(await pingHealthcheck(d, { ok: true, reason: null })).toBe(false);
    const padded = fakeFetch(Response.json(STATUS_OK));
    await pingHealthcheck(deps(padded, { healthcheck: ` ${HEALTHCHECK}/ ` }), { ok: true, reason: null });
    expect(healthcheckPings(padded)).toEqual([{ url: HEALTHCHECK, body: '' }]);
    expect(await pingHealthcheck(deps(fakeFetch(Response.json(STATUS_OK))), { ok: true, reason: null })).toBeNull();
  });
});

// The English documentation sends people to this Worker, and it spoke only Czech.
describe('jazyk zpráv', () => {
  const CZECH = /[á-ž]|Monitoring (?:nesb|zase)|Sb[eě]r|server vr/i;

  it('s WATCHDOG_LANG=en jde anglicky výpadek, důvod i obnova', async () => {
    let status = () => Response.json({ ...STATUS_OK, stale: true, ageSecs: 1800 });
    const fetch = fakeFetch(() => status());
    // The way it is typed into `wrangler secret put` does not matter.
    const d = deps(fetch, { lang: ' EN ' });
    await watchdogTick(d);
    status = () => Response.json(STATUS_OK);
    await watchdogTick(d);
    const posts = discordPosts(fetch);
    expect(posts[0]).toContain(
      '**Monitoring is not collecting data**\nThe collection has stopped - the last run was 30 min ago (limit 15 min)'
    );
    expect(posts[1]).toBe(
      '🟢 **Monitoring is running again** - the server answers and cron reported within the expected interval.'
    );
    expect(posts.join()).not.toMatch(CZECH);
  });

  it('anglicky mluví i server bez odpovědi, zkouška, ověření webhooku a ping', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const answers: [Answer, string][] = [
      [new Response('error', { status: 503 }), 'The status server answered HTTP 503'],
      [new Response('<html>'), 'The answer of the status server is no JSON'],
      [Response.json({}), 'The answer of the status server does not say how the collection is (no field stale)'],
      [new Error('timeout'), 'The status server does not answer: timeout'],
      [Response.json({ stale: true, ageSecs: null }), 'The collection has stopped - cron has not run yet'],
    ];
    for (const [answer, reason] of answers) {
      const fetch = fakeFetch(answer);
      await watchdogTick(deps(fetch, { lang: 'en' }));
      const [post] = discordPosts(fetch);
      expect(post).toContain(reason);
      expect(post).not.toMatch(CZECH);
    }
    expect(watchdogTestText({ WATCHDOG_LANG: 'en' })).not.toMatch(CZECH);
    expect(watchdogTestText({})).toContain('Zkouška hlídače');

    const probes: Answer[] = [
      new Response(null, { status: 404 }),
      new Response(null, { status: 503 }),
      new Error('timeout'),
    ];
    for (const discord of probes) {
      const { detail } = await probeWebhook(deps(fakeFetch(Response.json(STATUS_OK), discord), { lang: 'en' }));
      expect(detail).toMatch(/^(The Discord webhook|The check of the webhook)/);
      expect(detail).not.toMatch(CZECH);
    }
    const sends: [string | null, Answer][] = [
      [null, new Response()],
      [WEBHOOK, new Response('nope', { status: 404 })],
      [WEBHOOK, new Error('timeout')],
    ];
    for (const [webhook, discord] of sends) {
      const fetch = fakeFetch(Response.json({ ...STATUS_OK, stale: true }), discord);
      const d = deps(fetch, { lang: 'en', healthcheck: HEALTHCHECK, webhook });
      expect((await sendWatchdogAlert(d, 'x')).detail).not.toMatch(CZECH);
      await watchdogTick(d);
      expect(healthcheckPings(fetch)[0].body).toMatch(/^The watchdog /);
    }
    const gone = fakeFetch(Response.json(STATUS_OK), new Response(null, { status: 404 }));
    await watchdogTick(deps(gone, { lang: 'en', healthcheck: HEALTHCHECK }));
    expect(healthcheckPings(gone)[0].body).toMatch(/^The Discord webhook of the watchdog /);
  });
});

describe('porovnání tokenu', () => {
  it('shodný projde, jiný ani jinak dlouhý ne', () => {
    expect(timingSafeEqual('tajne-heslo', 'tajne-heslo')).toBe(true);
    expect(timingSafeEqual('tajne-heslo', 'tajne-hesla')).toBe(false);
    expect(timingSafeEqual('tajne', 'tajne-heslo')).toBe(false);
    expect(timingSafeEqual('', 'x')).toBe(false);
  });
});
