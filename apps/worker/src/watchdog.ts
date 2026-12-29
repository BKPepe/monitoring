/**
 * The collection watchdog (dead man's switch).
 *
 * All of monitoring runs from one cron on cPanel. When that cron dies, the app
 * does not fall over: it keeps showing the last known states and looks
 * healthy. Nobody hears about it, because the one that should report problems
 * is the one that is dead.
 *
 * So the watchdog runs here: another machine, another network, another
 * provider. It asks from outside whether collection still runs, and when it
 * does not, it speaks up itself. It is also a second place of measurement: it
 * measures the site from somewhere other than its own hosting, so "the
 * service is dead" can be told from "our server cannot see it".
 *
 * index.ts wires it to the routes and the cron trigger. Everything here takes
 * fetch and the cache as arguments, so the one alert path left when cron dies
 * has tests (watchdog.test.ts).
 */

/** The bindings the watchdog reads (see Bindings in index.ts). */
export interface WatchdogEnv {
  /** The Discord webhook the watchdog reports to; set with `wrangler secret put`. */
  WATCHDOG_DISCORD_WEBHOOK?: string;
  /** Overrides the address checked (another environment, a test instance). */
  WATCHDOG_TARGET_URL?: string;
  /**
   * The ping URL of an outside dead man's switch that watches this watchdog
   * (healthchecks.io: https://hc-ping.com/<uuid>); optional, set with
   * `wrangler secret put`. Anyone who knows it can ping the check, so it is
   * never logged and /api/watchdog says only whether it is set.
   */
  WATCHDOG_HEALTHCHECK_URL?: string;
  /** `en` = the watchdog writes English. Left out it writes Czech. */
  WATCHDOG_LANG?: string;
  /** The KV namespace that holds what was last told, optional. See lastTold. */
  WATCHDOG_STATE?: WatchdogKv;
}

/** A text for a person, in the language the watchdog is set to. */
const say = (env: WatchdogEnv, cs: string, en: string): string =>
  env.WATCHDOG_LANG?.trim().toLowerCase() === 'en' ? en : cs;

/** The part of Workers KV the watchdog uses. */
export interface WatchdogKv {
  get(key: string): Promise<string | null>;
  put(key: string, value: string, options: { expirationTtl: number }): Promise<void>;
}

/** The part of the Cache API the watchdog uses; caches.default in the Worker. */
export interface WatchdogCache {
  match(key: string): Promise<Response | undefined>;
  put(key: string, response: Response): Promise<void>;
}

export interface WatchdogDeps {
  env: WatchdogEnv;
  fetch: (input: string, init?: RequestInit) => Promise<Response>;
  /** null where the runtime has no Cache API (local development): nothing is kept between runs. */
  cache: WatchdogCache | null;
  /** Waits before a server is asked again. A timer when left out, the tests do not wait. */
  wait?: (ms: number) => Promise<void>;
}

export const WATCHDOG_DEFAULT_TARGET = 'https://bloodkings.eu/status/api.php?action=collection_health';

export interface WatchdogResult {
  healthy: boolean;
  /** The server said how the collection is. false = no answer, an error, or something else. */
  answered: boolean;
  /** Why it is wrong; null when it is fine. */
  reason: string | null;
  /** The server's response time measured from here - the second place of measurement. */
  latencyMs: number | null;
  lastRunAt: string | null;
  ageSecs: number | null;
  checkedAt: string;
}

export async function runWatchdogCheck(deps: WatchdogDeps): Promise<WatchdogResult> {
  const { env } = deps;
  const target = env.WATCHDOG_TARGET_URL ?? WATCHDOG_DEFAULT_TARGET;
  const startedAt = Date.now();
  const checkedAt = new Date().toISOString();

  let response: Response;
  try {
    response = await deps.fetch(target, {
      headers: { 'User-Agent': 'BloodKings-Monitoring-Watchdog' },
      signal: AbortSignal.timeout(10_000),
    });
  } catch (err: any) {
    // An unreachable server is the worst case: the page does not work
    // either, not just the collection.
    return {
      healthy: false,
      answered: false,
      reason:
        say(env, 'Status server neodpovídá', 'The status server does not answer') +
        `: ${err?.message ?? say(env, 'neznámá chyba', 'unknown error')}`,
      latencyMs: null,
      lastRunAt: null,
      ageSecs: null,
      checkedAt,
    };
  }

  const latencyMs = Date.now() - startedAt;

  if (!response.ok) {
    return {
      healthy: false,
      answered: false,
      reason: say(env, 'Status server vrátil HTTP', 'The status server answered HTTP') + ` ${response.status}`,
      latencyMs,
      lastRunAt: null,
      ageSecs: null,
      checkedAt,
    };
  }

  let payload: any;
  try {
    payload = await response.json();
  } catch {
    return {
      healthy: false,
      answered: false,
      reason: say(env, 'Odpověď status serveru nejde přečíst jako JSON', 'The answer of the status server is no JSON'),
      latencyMs,
      lastRunAt: null,
      ageSecs: null,
      checkedAt,
    };
  }

  const lastRunAt = typeof payload?.lastRunAt === 'string' ? payload.lastRunAt : null;
  const ageSecs = typeof payload?.ageSecs === 'number' ? payload.ageSecs : null;

  // No verdict is not a good verdict. The server always sends `stale`; an
  // answer without it (an empty {}, a page of another app on the same URL)
  // used to read as healthy, the one way this watchdog could call a dead
  // collection fine.
  if (typeof payload?.stale !== 'boolean') {
    return {
      healthy: false,
      answered: false,
      reason: say(
        env,
        'Odpověď status serveru neobsahuje stav sběru (chybí pole stale)',
        'The answer of the status server does not say how the collection is (no field stale)'
      ),
      latencyMs,
      lastRunAt,
      ageSecs,
      checkedAt,
    };
  }

  if (payload?.stale === true) {
    // "Never ran" and "stopped running" are told apart: the first is a cron
    // set up wrong, the second a server that went down. The advice differs.
    const limit = Math.round((payload?.maxAgeSecs ?? 0) / 60);
    const ago = Math.round((ageSecs ?? 0) / 60);
    const detail =
      ageSecs === null
        ? say(env, 'cron zatím neproběhl ani jednou', 'cron has not run yet')
        : say(
            env,
            `poslední běh před ${ago} min (limit ${limit} min)`,
            `the last run was ${ago} min ago (limit ${limit} min)`
          );
    return {
      healthy: false,
      answered: true,
      reason: say(env, 'Sběr dat stojí', 'The collection has stopped') + ` - ${detail}`,
      latencyMs,
      lastRunAt,
      ageSecs,
      checkedAt,
    };
  }

  return { healthy: true, answered: true, reason: null, latencyMs, lastRunAt, ageSecs, checkedAt };
}

/** How long to wait before a server that did not answer is asked again, in one tick. */
export const WATCHDOG_RETRY_PAUSES_MS = [10_000, 20_000];

/**
 * The verdict a tick acts on. One lost answer is no outage: while a deploy
 * replaces the files a request can end in an error and the next one is served.
 * So a server that did not say how the collection is gets asked twice more.
 * "The collection stands still" is an answer and needs no second question.
 */
async function confirmedWatchdogCheck(deps: WatchdogDeps): Promise<WatchdogResult> {
  const wait = deps.wait ?? ((ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms)));
  let result = await runWatchdogCheck(deps);
  for (const pause of WATCHDOG_RETRY_PAUSES_MS) {
    if (result.answered) break;
    await wait(pause);
    result = await runWatchdogCheck(deps);
  }
  return result;
}

/** What one tick sends. */
export type WatchdogAlert = 'outage' | 'recovery';

const HOUR_MS = 3_600_000;

/**
 * The alert decision: an outage once, and the recovery once after an outage
 * that was announced. null = nothing to send. `told` is the check that was
 * last told, null when the memory holds none.
 */
export function watchdogAlertToSend(now: WatchdogResult, told: WatchdogResult | null): WatchdogAlert | null {
  const announced = told?.healthy === false;
  if (now.healthy) return announced ? 'recovery' : null;
  if (!announced) return 'outage';
  // An outage that goes on is told again after a day. When the collection ran
  // since, it is another one and the end of the first was missed: an hour is
  // enough then.
  const ranSince = now.lastRunAt !== null && Date.parse(now.lastRunAt) > Date.parse(told.checkedAt);
  const age = Date.parse(now.checkedAt) - Date.parse(told.checkedAt);
  return age < (ranSince ? HOUR_MS : 24 * HOUR_MS) ? null : 'outage';
}

/**
 * What the alert says. A server that does not answer has its own heading and
 * advice: nobody knows whether the collection runs, and a person sent to the
 * cron job would look in the wrong place.
 */
export function watchdogAlertText(env: WatchdogEnv, alert: WatchdogAlert, result: WatchdogResult): string {
  if (alert === 'recovery') {
    return say(
      env,
      '🟢 **Monitoring zase běží** - server odpovídá a cron se ozval v očekávaném intervalu.',
      '🟢 **Monitoring is running again** - the server answers and cron reported within the expected interval.'
    );
  }
  const asked = WATCHDOG_RETRY_PAUSES_MS.length + 1;
  return result.answered
    ? say(
        env,
        `🔴 **Monitoring nesbírá data**\n${result.reason}\n\nAplikace přitom dál zobrazuje poslední známé stavy, takže na první pohled vypadá v pořádku. Zkontrolujte na hostingu úlohu cronu.`,
        `🔴 **Monitoring is not collecting data**\n${result.reason}\n\nThe app still shows the last known states, so at first sight it looks fine. Check the cron job on the hosting.`
      )
    : say(
        env,
        `🔴 **Server monitoringu neodpovídá, jak má**\n${result.reason}\n\nHlídač se zeptal ${asked}× a ani jednou se nedozvěděl, jestli se data sbírají. Zkontrolujte, jestli běží hosting a jde otevřít web.`,
        `🔴 **The monitoring server does not answer as it should**\n${result.reason}\n\nThe watchdog asked ${asked} times and never learned whether data is being collected. Check that the hosting is up and the website opens.`
      );
}

/**
 * Memory between runs: the check whose outage or end was last told.
 *
 * Cloudflare picks the data centre of every run, and the Cache API belongs to
 * one of them. With it alone an outage is told again every hour and wherever
 * a run moves to, and its end only where the entry still is. A KV namespace
 * bound as WATCHDOG_STATE is read the same everywhere.
 *
 * Both are written and the newer entry counts, so when one fails the other
 * stands in. An entry in the cache ends after an hour, because one left
 * behind in a data centre can keep a new outage quiet for as long. Worse than
 * one alert too many is an alert that never arrives.
 */
const WATCHDOG_KV_KEY = 'last-told';
/** Longer than a day, so an outage that is told again every day keeps its entry. */
const WATCHDOG_KV_TTL_SECONDS = 2 * 86_400;
const WATCHDOG_CACHE_KEY = 'https://cache.local/watchdog-last-told';
const WATCHDOG_CACHE_TTL_SECONDS = 3600;

async function lastTold({ env, cache }: WatchdogDeps): Promise<WatchdogResult | null> {
  // A store that fails or holds something else is a memory without an entry.
  const read = async (entry: () => Promise<string | null | undefined> | undefined): Promise<WatchdogResult | null> => {
    try {
      return JSON.parse((await entry()) ?? 'null');
    } catch {
      return null;
    }
  };
  const [kv, local] = await Promise.all([
    read(() => env.WATCHDOG_STATE?.get(WATCHDOG_KV_KEY)),
    read(() => cache?.match(WATCHDOG_CACHE_KEY).then((entry) => entry?.text())),
  ]);
  return kv && local && kv.checkedAt >= local.checkedAt ? kv : (local ?? kv);
}

/**
 * Called once Discord took the message. After a failed send the memory stays
 * as it was, and the next tick tries again (R184).
 */
async function rememberTold({ env, cache }: WatchdogDeps, told: WatchdogResult): Promise<void> {
  const entry = JSON.stringify(told);
  const [kv] = await Promise.allSettled([
    env.WATCHDOG_STATE?.put(WATCHDOG_KV_KEY, entry, { expirationTtl: WATCHDOG_KV_TTL_SECONDS }),
    cache?.put(
      WATCHDOG_CACHE_KEY,
      new Response(entry, { headers: { 'Cache-Control': `max-age=${WATCHDOG_CACHE_TTL_SECONDS}` } })
    ),
  ]);
  if (kv.status === 'rejected') {
    console.error(`[watchdog] KV did not keep what was told: ${failureName(kv.reason)}`);
  }
}

/** The result of a send - `detail` carries why it failed, not just "it did not work". */
export interface AlertSendResult {
  ok: boolean;
  detail: string | null;
}

/**
 * What a failed request to a secret address may say of itself. The name only:
 * the message of a mistyped address holds all of it, and /api/watchdog answers
 * anyone.
 */
const failureName = (err: any): string => err?.name ?? 'Error';

export async function sendWatchdogAlert(deps: WatchdogDeps, text: string): Promise<AlertSendResult> {
  const { env } = deps;
  const webhook = env.WATCHDOG_DISCORD_WEBHOOK;
  if (!webhook) {
    // Without a channel the watchdog stays silent, so it says so in the log
    // and on /api/watchdog. A silent watchdog is worse than none: it looks
    // as if it were watching.
    const detail = say(
      env,
      'WATCHDOG_DISCORD_WEBHOOK není nastaven, alert nemá kam odejít',
      'WATCHDOG_DISCORD_WEBHOOK is not set, the alert has nowhere to go'
    );
    console.error(`[watchdog] ${detail}:`, text);
    return { ok: false, detail };
  }

  try {
    const res = await deps.fetch(webhook, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ content: text }),
      signal: AbortSignal.timeout(10_000),
    });
    if (!res.ok) {
      const detail = say(env, 'Discord odmítl webhook', 'Discord refused the webhook') + `: HTTP ${res.status}`;
      console.error(`[watchdog] ${detail}`);
      return { ok: false, detail };
    }
    return { ok: true, detail: null };
  } catch (err: any) {
    const detail = say(env, 'Odeslání selhalo', 'Sending failed') + `: ${failureName(err)}`;
    console.error(`[watchdog] ${detail}`);
    return { ok: false, detail };
  }
}

/**
 * Checks that the webhook still exists - without sending a message.
 *
 * `alertChannelConfigured` says only that the secret is not empty. A deleted
 * channel, a regenerated token or a typo in the URL look exactly the same, so
 * the watchdog could report "channel set" for months with nowhere to send an
 * alert. Discord answers a GET of the same address with the webhook object,
 * so it can be checked without a single message in the channel.
 *
 * `valid` is null when it cannot be told (a service other than Discord, a
 * network failure) - another answer than "invalid", never merged into it.
 */
const WATCHDOG_PROBE_KEY = 'https://cache.local/watchdog-webhook-probe';
const WATCHDOG_PROBE_TTL_SECONDS = 3600;

export async function probeWebhook(deps: WatchdogDeps): Promise<{ valid: boolean | null; detail: string | null }> {
  const { env } = deps;
  const webhook = env.WATCHDOG_DISCORD_WEBHOOK;
  if (!webhook) return { valid: null, detail: null };

  // The answer is kept for an hour: without that, hammering /api/watchdog
  // would make the worker hammer Discord.
  try {
    const cached = deps.cache === null ? undefined : await deps.cache.match(WATCHDOG_PROBE_KEY);
    if (cached) return await cached.json();
  } catch {
    // The cache saves work; nothing depends on it.
  }

  let result: { valid: boolean | null; detail: string | null };
  try {
    const res = await deps.fetch(webhook, { method: 'GET', signal: AbortSignal.timeout(10_000) });
    if (res.ok) {
      result = { valid: true, detail: null };
    } else if (res.status === 401 || res.status === 403 || res.status === 404) {
      // What Discord answers for a deleted or overwritten webhook: a firm
      // "no alert arrives here", not a passing outage.
      result = {
        valid: false,
        detail: say(
          env,
          `Discord webhook neplatí (HTTP ${res.status}) - byl nejspíš smazán nebo přegenerován`,
          `The Discord webhook is not valid (HTTP ${res.status}) - it was probably deleted or made anew`
        ),
      };
    } else {
      result = {
        valid: null,
        detail: say(
          env,
          `Ověření nevyšlo (HTTP ${res.status}), platnost webhooku neznámá`,
          `The check of the webhook failed (HTTP ${res.status}), nobody knows whether it is valid`
        ),
      };
    }
  } catch (err: any) {
    result = {
      valid: null,
      detail: say(env, 'Ověření nevyšlo', 'The check of the webhook failed') + `: ${failureName(err)}`,
    };
  }

  try {
    await deps.cache?.put(
      WATCHDOG_PROBE_KEY,
      new Response(JSON.stringify(result), {
        headers: { 'Content-Type': 'application/json', 'Cache-Control': `max-age=${WATCHDOG_PROBE_TTL_SECONDS}` },
      })
    );
  } catch {
    // Without the cache it is only checked more often.
  }
  return result;
}

/**
 * Who watches the watchdog.
 *
 * Nothing told anyone when the watchdog itself stopped: Cloudflare's cron
 * trigger paused, a deploy broke the Worker, Discord no longer took the
 * webhook. /api/watchdog says so, but only to someone who asks.
 *
 * So with WATCHDOG_HEALTHCHECK_URL set, every tick ends with a ping to an
 * outside dead man's switch. Pings that stop coming mean the watchdog no
 * longer runs; a ping to <url>/fail means it runs, but an alert of it would
 * not reach anyone. That service then mails the owner, on a path that shares
 * nothing with Cloudflare or Discord.
 *
 * An outage of the collection is not a failure here: the watchdog told
 * Discord, so it did its job. One alert path for each kind of failure.
 */
export interface HealthcheckSignal {
  ok: boolean;
  /**
   * Why it fails, sent along as the ping's body. Always one of the fixed
   * texts below, never an error message: a fetch error can carry the
   * webhook's URL, and with it its token.
   */
  reason: string | null;
}

export function healthcheckSignal(
  env: WatchdogEnv,
  state: {
    /** probeWebhook: false = Discord no longer knows it, null = could not tell. */
    webhookValid: boolean | null;
    /** An outage or recovery was due this tick. */
    alertDue: boolean;
    alertDelivered: boolean;
  }
): HealthcheckSignal {
  if (!env.WATCHDOG_DISCORD_WEBHOOK) {
    return {
      ok: false,
      reason: say(
        env,
        'Hlídač nemá nastavený WATCHDOG_DISCORD_WEBHOOK: alert by neměl kam odejít.',
        'The watchdog has no WATCHDOG_DISCORD_WEBHOOK: an alert would have nowhere to go.'
      ),
    };
  }
  // A message that just got through outweighs an hour-old answer of the probe.
  if (state.alertDue) {
    return state.alertDelivered
      ? { ok: true, reason: null }
      : {
          ok: false,
          reason: say(
            env,
            'Hlídač měl poslat alert do Discordu, ale Discord ho nepřevzal.',
            'The watchdog had an alert for Discord, but Discord did not take it.'
          ),
        };
  }
  if (state.webhookValid === false) {
    return {
      ok: false,
      reason: say(
        env,
        'Discord webhook hlídače neplatí (smazaný nebo přegenerovaný): alert by nedorazil.',
        'The Discord webhook of the watchdog is not valid (deleted or made anew): an alert would not arrive.'
      ),
    };
  }
  return { ok: true, reason: null };
}

/**
 * Sends the signal: the URL itself for success, <url>/fail for a failure,
 * the reason as the body (healthchecks.io keeps it with the event). null =
 * no URL set; false = the ping did not get through. It never throws: a
 * broken outside switch must not break the watchdog it watches.
 */
export async function pingHealthcheck(deps: WatchdogDeps, signal: HealthcheckSignal): Promise<boolean | null> {
  // Once, for both forms: a pasted URL may carry a space or a trailing slash.
  let url = deps.env.WATCHDOG_HEALTHCHECK_URL?.trim() ?? '';
  while (url.endsWith('/')) url = url.slice(0, -1);
  if (!url) return null;
  try {
    const res = await deps.fetch(signal.ok ? url : `${url}/fail`, {
      method: 'POST',
      headers: { 'Content-Type': 'text/plain; charset=utf-8', 'User-Agent': 'BloodKings-Monitoring-Watchdog' },
      body: signal.reason ?? '',
      signal: AbortSignal.timeout(10_000),
    });
    // healthchecks.io answers an unknown or rate-limited check with 200 as
    // well; only the text tells it apart from "OK".
    const text = (await res.text()).trim();
    if (!res.ok || !/^(ok|created)$/i.test(text)) {
      console.error(`[watchdog] Externí hlídač ping nepřijal: HTTP ${res.status} ${text.slice(0, 60)}`);
      return false;
    }
    return true;
  } catch (err: any) {
    console.error(`[watchdog] Ping externího hlídače selhal: ${failureName(err)}`);
    return false;
  }
}

/** One run of the cron trigger: check, decide, send, remember what went out, ping the outside switch. */
export async function watchdogTick(
  deps: WatchdogDeps
): Promise<WatchdogResult & { alertSent: boolean; externalPing: boolean | null }> {
  const result = await confirmedWatchdogCheck(deps);
  const alert = watchdogAlertToSend(result, await lastTold(deps));
  let alertSent = false;
  if (alert !== null) {
    const sent = await sendWatchdogAlert(deps, watchdogAlertText(deps.env, alert, result));
    if (sent.ok) await rememberTold(deps, result);
    alertSent = sent.ok;
  }

  // Only with the outside switch set: the webhook check is one GET to
  // Discord an hour (probeWebhook keeps its answer), not one per tick.
  let externalPing: boolean | null = null;
  if (deps.env.WATCHDOG_HEALTHCHECK_URL) {
    const probe = await probeWebhook(deps);
    externalPing = await pingHealthcheck(
      deps,
      healthcheckSignal(deps.env, {
        webhookValid: probe.valid,
        alertDue: alert !== null,
        alertDelivered: alertSent,
      })
    );
  }
  return { ...result, alertSent, externalPing };
}

/** The message POST /api/watchdog/test sends along the path a real alert takes. */
export const watchdogTestText = (env: WatchdogEnv): string =>
  say(
    env,
    '🧪 **Zkouška hlídače** - tahle zpráva prošla stejnou cestou jako skutečný alert. Když ji vidíte, výpadek sběru dat se sem dostane taky.',
    '🧪 **A test of the watchdog** - this message took the same path as a real alert. If you can read it, an outage of the collection gets here too.'
  );

/**
 * Comparison in constant time.
 *
 * A plain `===` stops at the first character that differs, so the time of
 * the answer tells how many characters of the token match, and the token can
 * be guessed one character at a time.
 */
export function timingSafeEqual(a: string, b: string): boolean {
  const bytesA = new TextEncoder().encode(a);
  const bytesB = new TextEncoder().encode(b);
  // The lengths are compared on their own; a different length shows anyway,
  // but the comparison itself must not end early.
  let diff = bytesA.length ^ bytesB.length;
  for (let i = 0; i < Math.max(bytesA.length, bytesB.length); i++) {
    diff |= (bytesA[i] ?? 0) ^ (bytesB[i] ?? 0);
  }
  return diff === 0;
}
