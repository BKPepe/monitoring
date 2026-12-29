import { Hono, type Context } from 'hono';
import { cors } from 'hono/cors';
import { AGENT_SOURCE_REPO, AgentVersionsIncomplete, NO_AGENT_VERSIONS, readAgentVersions } from './agent-versions';
import {
  probeWebhook,
  runWatchdogCheck,
  sendWatchdogAlert,
  timingSafeEqual,
  watchdogTestText,
  watchdogTick,
  type WatchdogDeps,
} from './watchdog';

type Bindings = {
  GITHUB_TOKEN?: string;
  /** Discord webhook, kam hlídač hlásí, že sběr dat stojí. Nastavuje se přes `wrangler secret put`. */
  WATCHDOG_DISCORD_WEBHOOK?: string;
  /** Přepíše sledovanou adresu (jiné prostředí, testovací instance). */
  WATCHDOG_TARGET_URL?: string;
  /**
   * Heslo pro `POST /api/watchdog/test`, které skutečně pošle zprávu do Discordu.
   * Bez něj endpoint neexistuje - jinak by kdokoli mohl zaplavit kanál.
   */
  WATCHDOG_TEST_TOKEN?: string;
  /** The outside dead man's switch that watches the watchdog (watchdog.ts: pingHealthcheck). Optional. */
  WATCHDOG_HEALTHCHECK_URL?: string;
  /** `en` = the watchdog writes English, left out it writes Czech. */
  WATCHDOG_LANG?: string;
  /** The KV namespace with the watchdog's memory (watchdog.ts: lastTold). Optional. */
  WATCHDOG_STATE?: KVNamespace;
};

const app = new Hono<{ Bindings: Bindings }>();

/**
 * CORS allowlist místo `cors()` bez parametrů.
 *
 * Původní konfigurace posílala `Access-Control-Allow-Origin: *`, takže
 * kdokoli mohl API vestavět do svého webu a čerpat naši GitHub kvótu.
 * Povolené jsou jen vlastní doména, náhledy z Pages a lokální vývoj.
 */
const ALLOWED_ORIGIN_PATTERNS = [
  /^https:\/\/monitoring\.bloodkings\.eu$/,
  /^https:\/\/([a-z0-9-]+\.)?bloodkings\.eu$/,
  /^https:\/\/[a-z0-9-]+\.bloodkings-monitoring-web\.pages\.dev$/,
  /^https:\/\/bloodkings-monitoring-web\.pages\.dev$/,
  /^http:\/\/localhost:\d+$/,
  /^http:\/\/127\.0\.0\.1:\d+$/,
];

/** Set only on an older answer that stands in for GitHub: when it was read. */
const READ_AT_HEADER = 'X-Read-At';

app.use(
  '*',
  cors({
    origin: (origin) => (ALLOWED_ORIGIN_PATTERNS.some((pattern) => pattern.test(origin)) ? origin : null),
    allowMethods: ['GET', 'OPTIONS'],
    exposeHeaders: [READ_AT_HEADER],
    maxAge: 86400,
  })
);

// The Cache API is missing in local development and can fail. Then nothing is
// cached and the next request asks again.
const cacheUrl = (key: string) => new URL(`https://cache.local/${key}`);

async function readCache(key: string): Promise<any> {
  try {
    return await (await caches.default.match(cacheUrl(key)))?.json();
  } catch {
    return undefined;
  }
}

async function writeCache(key: string, data: unknown, maxAge: number): Promise<void> {
  try {
    await caches.default.put(
      cacheUrl(key),
      new Response(JSON.stringify(data), {
        headers: { 'Content-Type': 'application/json', 'Cache-Control': `public, max-age=${maxAge}` },
      })
    );
  } catch {
    // A cache that refuses the write costs only the next request.
  }
}

// Helper for caching GET responses with Cloudflare Cache API. The fetcher
// runs once: a failing upstream used to be asked a second time from the
// catch, doubling the requests and the wait before the error.
export async function withCache(cacheKey: string, ttlSeconds: number, fetcher: () => Promise<any>): Promise<any> {
  const cached = await readCache(cacheKey);
  if (cached !== undefined) return cached;
  const data = await fetcher();
  await writeCache(cacheKey, data, ttlSeconds);
  return data;
}

/** How long the last good answer may stand in for GitHub, in seconds. */
const KEEP_LAST_SECONDS = 7 * 24 * 3600;

/**
 * withCache for what the site shows from GitHub. Without a token GitHub often
 * refuses the Worker, because other Workers behind the same address used up
 * the hourly limit. The last good answer then stands in for up to a week, with
 * the time it was read. A failure is never stored, and without an older answer
 * it stays a failure.
 *
 * The cache is local to one Cloudflare data centre, so this helps and promises
 * nothing. The cure is the GITHUB_TOKEN secret.
 */
export async function withLastGood(
  cacheKey: string,
  ttlSeconds: number,
  fetcher: () => Promise<any>
): Promise<{ data: any; readAt: string | null }> {
  try {
    const data = await withCache(cacheKey, ttlSeconds, async () => {
      const fresh = await fetcher();
      await writeCache(`last/${cacheKey}`, { data: fresh, readAt: new Date().toISOString() }, KEEP_LAST_SECONDS);
      return fresh;
    });
    return { data, readAt: null };
  } catch (err) {
    const last = await readCache(`last/${cacheKey}`);
    if (last === undefined) throw err;
    return last;
  }
}

/** Sends the answer, and says when it was read if it is an older one. */
function sendLastGood(c: Context, { data, readAt }: { data: any; readAt: string | null }) {
  if (readAt !== null) c.header(READ_AT_HEADER, readAt);
  return c.json(data);
}

class GitHubError extends Error {
  constructor(
    readonly status: number,
    statusText: string
  ) {
    super(`GitHub API error: ${status} ${statusText}`);
  }
}

/** Nobody waits longer for a page, and a server that never answers would hold the request open. */
const UPSTREAM_TIMEOUT_MS = 10_000;

const USER_AGENT = 'BloodKings-Monitoring-Website-Worker';

// GitHub API Fetcher wrapper with headers and authentication
async function fetchGitHub(path: string, token?: string): Promise<any> {
  const headers: HeadersInit = {
    'User-Agent': USER_AGENT,
    Accept: 'application/vnd.github.v3+json',
  };
  if (token) {
    headers['Authorization'] = `token ${token}`;
  }

  const res = await fetch(`https://api.github.com${path}`, {
    headers,
    signal: AbortSignal.timeout(UPSTREAM_TIMEOUT_MS),
  });
  if (!res.ok) {
    throw new GitHubError(res.status, res.statusText);
  }
  return await res.json();
}

/** Where the download button on the site leads. */
const LATEST_ZIP = 'https://github.com/BKPepe/monitoring/releases/latest/download/bloodkings-monitoring.zip';

/**
 * The version that address leads to, null when there is none (a 404) and
 * undefined when it does not say. It is a page of github.com, not the API, so
 * the limit that makes the API refuse the Worker does not apply to it. It
 * names the version and not its day.
 */
async function versionBehindDownload(): Promise<string | null | undefined> {
  try {
    const res = await fetch(LATEST_ZIP, {
      redirect: 'manual',
      headers: { 'User-Agent': USER_AGENT },
      signal: AbortSignal.timeout(UPSTREAM_TIMEOUT_MS),
    });
    if (res.status === 404) return null;
    return /\/releases\/download\/([^/]+)\//.exec(res.headers.get('Location') ?? '')?.[1];
  } catch {
    return undefined;
  }
}

const VERSIONS_KEY = 'github-versions-v2';

// 1. GET /api/versions - Latest release of the monitoring server (agents: /api/agents)
//
// The install guide's release line reads this. "Latest" is GitHub's
// releases/latest, the same release that
// releases/latest/download/bloodkings-monitoring.zip serves, so the site never
// names a version the download button cannot fetch. A bare tag without a
// release has no ZIP, so it does not count.
//   200 { monitoring: "v0.3.0-alpha", latestReleaseDate: "2026-09-24" }
//   200 { monitoring: "v0.3.0-alpha", latestReleaseDate: null }  - the API refused, the download address told the version
//   200 { monitoring: null, latestReleaseDate: null }  - no release published yet
//   503 { error }                                        - GitHub did not answer and no older answer is at hand
app.get('/api/versions', async (c) => {
  const token = c.env?.GITHUB_TOKEN;

  try {
    const versions = await withLastGood(VERSIONS_KEY, 1800, async () => {
      try {
        const latest = await fetchGitHub('/repos/BKPepe/monitoring/releases/latest', token);
        if (typeof latest?.tag_name !== 'string') throw new GitHubError(200, 'without a version');
        // No agents map here: the agents are versioned on their own (0.1.x in
        // BKPepe/monitoring-agent), and /api/agents reads the real ones.
        return {
          monitoring: latest.tag_name,
          latestReleaseDate: latest.published_at ? new Date(latest.published_at).toISOString().split('T')[0] : null,
        };
      } catch (err) {
        // Only when it refused. After ten seconds of silence nobody waits for more.
        if (!(err instanceof GitHubError)) throw err;
        const tag = await versionBehindDownload();
        // The site takes the version away after a "no release yet", so one 404
        // is not enough for it. The download address has to say so too.
        if (tag === null && err.status === 404) return { monitoring: null, latestReleaseDate: null };
        if (!tag) throw err;
        // An older answer about the same release still knows its day.
        const last = (await readCache(`last/${VERSIONS_KEY}`))?.data;
        return last?.monitoring === tag ? last : { monitoring: tag, latestReleaseDate: null };
      }
    });

    return sendLastGood(c, versions);
  } catch (err: any) {
    // No invented version numbers: the caller shows a dash and says the
    // version could not be read.
    return c.json({ error: err.message }, 503);
  }
});

// 2. GET /api/changelog - Release logs
app.get('/api/changelog', async (c) => {
  const token = c.env?.GITHUB_TOKEN;

  try {
    const changelog = await withLastGood('github-changelog', 1800, async () => {
      const releases = await fetchGitHub('/repos/BKPepe/monitoring/releases', token);
      if (!Array.isArray(releases)) throw new GitHubError(200, 'without a list of releases');

      return releases.map((release: any) => ({
        tag: release.tag_name,
        title: release.name || release.tag_name,
        // The day (ISO, as /api/versions sends it), not a Czech text: the
        // English changelog showed "24. září 2026". The page formats it.
        date: typeof release.published_at === 'string' ? release.published_at.slice(0, 10) : null,
        body: release.body,
        url: release.html_url,
        author: {
          name: release.author?.login || 'BKPepe',
          avatar: release.author?.avatar_url,
          url: release.author?.html_url,
        },
      }));
    });

    return sendLastGood(c, changelog);
  } catch (err: any) {
    // The changelog page says the list could not be loaded and links GitHub;
    // serving a fabricated release list from here would just hide the outage.
    return c.json({ error: err.message }, 503);
  }
});

// 3. GET /api/agents - Current agent versions (for the download page).
// Read from the monitoring-agent repository, see agent-versions.ts.
app.get('/api/agents', async (c) => {
  const token = c.env?.GITHUB_TOKEN;

  try {
    // New cache key: the old one may still hold the "unknown" answers from
    // the dead apps/status paths for up to an hour after a deploy.
    const agents = await withCache('agent-versions', 3600, async () => {
      const { versions, missing } = await readAgentVersions(
        (input, init) => fetch(input, { ...init, signal: AbortSignal.timeout(UPSTREAM_TIMEOUT_MS) }),
        token
      );
      // Throwing keeps an incomplete answer out of the cache: one failed
      // fetch must not blank a version for the next hour.
      if (missing.length > 0) {
        throw new AgentVersionsIncomplete(versions, missing);
      }
      return { ...versions, source: AGENT_SOURCE_REPO, updatedAt: new Date().toISOString() };
    });

    return c.json(agents);
  } catch (err: any) {
    // No invented fallback: a version nobody read is null, the site shows a
    // dash, and the status code says the answer is incomplete.
    const partial = err instanceof AgentVersionsIncomplete ? err.versions : NO_AGENT_VERSIONS;
    return c.json({ ...partial, source: AGENT_SOURCE_REPO, updatedAt: null, error: err.message }, 503);
  }
});

// ---------------------------------------------------------------------------
// The collection watchdog (dead man's switch): watchdog.ts
// ---------------------------------------------------------------------------

/** The watchdog's fetch and cache: the Worker's own (watchdog.ts takes them as arguments). */
function watchdogDeps(env: Bindings | undefined): WatchdogDeps {
  return {
    env: env ?? {},
    fetch: (input, init) => fetch(input, init),
    cache: typeof caches === 'undefined' ? null : caches.default,
  };
}

// 4. GET /api/watchdog - stav hlídače na vyžádání.
// Existuje proto, aby šlo ověřit, že hlídač funguje, bez čekání na výpadek.
// Every call used to ask the hosting and Discord again, and anyone may call
// it. One answer now serves a minute, its checkedAt says how old it is. The
// scheduled check does not come through here.
app.get('/api/watchdog', async (c) => {
  const deps = watchdogDeps(c.env);
  const [result, probe] = await withCache('watchdog', 60, () =>
    Promise.all([runWatchdogCheck(deps), probeWebhook(deps)])
  );
  return c.json(
    {
      ...result,
      // Přiznaná mezera: bez tohohle by se dalo věřit, že alerty chodí, i když
      // není kam.
      alertChannelConfigured: Boolean(c.env?.WATCHDOG_DISCORD_WEBHOOK),
      // Nastavený a funkční nejsou totéž. `null` = nedalo se ověřit.
      alertChannelValid: probe.valid,
      alertChannelDetail: probe.detail,
      // Whether something outside watches this watchdog; never the URL itself.
      externalPingConfigured: Boolean(c.env?.WATCHDOG_HEALTHCHECK_URL),
      // Whether every run remembers what was told (KV), or only its data centre.
      stateStoreConfigured: Boolean(c.env?.WATCHDOG_STATE),
    },
    result.healthy ? 200 : 503
  );
});

/**
 * 4b. POST /api/watchdog/test - pošle zkušební zprávu do Discordu.
 *
 * Ověření přes GET pozná smazaný webhook, ale ne to, jestli zpráva opravdu
 * dorazí do kanálu (chybějící oprávnění, blokace obsahu). Tohle projde celou
 * cestu, kterou by šel skutečný alert.
 *
 * Bez nastaveného `WATCHDOG_TEST_TOKEN` endpoint odpovídá 404, jako by
 * neexistoval - jinak by kdokoli mohl kanál zaplavit.
 */
app.post('/api/watchdog/test', async (c) => {
  const expected = c.env?.WATCHDOG_TEST_TOKEN;
  const provided = (c.req.header('Authorization') ?? '').replace(/^Bearer\s+/i, '');

  if (!expected || !timingSafeEqual(provided, expected)) {
    return c.json({ error: 'Nenalezeno.' }, 404);
  }

  const deps = watchdogDeps(c.env);
  const sent = await sendWatchdogAlert(deps, watchdogTestText(deps.env));

  return c.json(
    {
      delivered: sent.ok,
      detail: sent.detail,
      checkedAt: new Date().toISOString(),
    },
    sent.ok ? 200 : 502
  );
});

export default {
  fetch: app.fetch,
  /**
   * The cron trigger of wrangler.jsonc, the only thing that runs the watchdog.
   * Awaited, not left to waitUntil: a server that keeps silent is asked three
   * times within a minute, and only the handler itself has that long.
   */
  scheduled: async (_event: ScheduledController, env: Bindings) => {
    const result = await watchdogTick(watchdogDeps(env));
    console.log(
      `[watchdog] healthy=${result.healthy} latencyMs=${result.latencyMs ?? '-'} alertSent=${result.alertSent}` +
        ` externalPing=${result.externalPing ?? '-'}` +
        (result.reason ? ` reason=${result.reason}` : '')
    );
  },
};
