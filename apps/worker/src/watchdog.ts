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
}

/** The part of the Cache API the watchdog uses; caches.default in the Worker. */
export interface WatchdogCache {
  match(key: string): Promise<Response | undefined>;
  put(key: string, response: Response): Promise<void>;
  delete(key: string): Promise<boolean>;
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

/** How long "already reported" is kept, so the alert does not go out every 5 minutes. */
const WATCHDOG_ALERT_TTL_SECONDS = 3600;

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
  const target = deps.env.WATCHDOG_TARGET_URL ?? WATCHDOG_DEFAULT_TARGET;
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
      reason: `Status server neodpovídá: ${err?.message ?? 'neznámá chyba'}`,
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
      reason: `Status server vrátil HTTP ${response.status}`,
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
      reason: 'Odpověď status serveru nejde přečíst jako JSON',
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
      reason: 'Odpověď status serveru neobsahuje stav sběru (chybí pole stale)',
      latencyMs,
      lastRunAt,
      ageSecs,
      checkedAt,
    };
  }

  if (payload?.stale === true) {
    // "Never ran" and "stopped running" are told apart: the first is a cron
    // set up wrong, the second a server that went down. The advice differs.
    const detail =
      ageSecs === null
        ? 'cron zatím neproběhl ani jednou'
        : `poslední běh před ${Math.round(ageSecs / 60)} min (limit ${Math.round((payload?.maxAgeSecs ?? 0) / 60)} min)`;
    return {
      healthy: false,
      answered: true,
      reason: `Sběr dat stojí - ${detail}`,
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

/**
 * The alert decision: an outage once, and the recovery once after an outage
 * that was announced. null = nothing to send.
 */
export function watchdogAlertToSend(healthy: boolean, alreadyAlerted: boolean): WatchdogAlert | null {
  if (!healthy && !alreadyAlerted) return 'outage';
  if (healthy && alreadyAlerted) return 'recovery';
  return null;
}

/**
 * What the alert says. A server that does not answer has its own heading and
 * advice: nobody knows whether the collection runs, and a person sent to the
 * cron job would look in the wrong place.
 */
export function watchdogAlertText(alert: WatchdogAlert, result: WatchdogResult): string {
  if (alert === 'recovery') {
    return '🟢 **Monitoring zase běží** - server odpovídá a cron se ozval v očekávaném intervalu.';
  }
  return result.answered
    ? `🔴 **Monitoring nesbírá data**\n${result.reason}\n\nAplikace přitom dál zobrazuje poslední známé stavy, takže na první pohled vypadá v pořádku. Zkontrolujte na hostingu úlohu cronu.`
    : `🔴 **Server monitoringu neodpovídá, jak má**\n${result.reason}\n\nHlídač se zeptal ${WATCHDOG_RETRY_PAUSES_MS.length + 1}× a ani jednou se nedozvěděl, jestli se data sbírají. Zkontrolujte, jestli běží hosting a jde otevřít web.`;
}

/**
 * What the memory holds after a send: true = an outage was announced,
 * false = it is over, null = leave it as it is. Only a message that reached
 * Discord changes it. The memory used to say "announced" after a failed
 * send too, so the outage was not told for an hour (R184); now the next
 * tick, 5 minutes later, tries again, the recovery as well.
 */
export function watchdogMemoryAfter(alert: WatchdogAlert, delivered: boolean): boolean | null {
  if (!delivered) return null;
  return alert === 'outage';
}

/**
 * Memory between runs, through the Cache API.
 *
 * The Worker keeps no state, and KV would mean one more binding someone has
 * to create for a single flag. The cache is per data centre, so when a run
 * moves elsewhere the alert can repeat. For a watchdog that is the right side
 * to err on: worse than one alert too many is an alert that never arrives.
 */
const WATCHDOG_STATE_KEY = 'https://cache.local/watchdog-alerted';

async function wasAlreadyAlerted(cache: WatchdogCache | null): Promise<boolean> {
  try {
    return cache !== null && (await cache.match(WATCHDOG_STATE_KEY)) !== undefined;
  } catch {
    return false;
  }
}

async function rememberAlerted(cache: WatchdogCache | null, alerted: boolean): Promise<void> {
  if (cache === null) return;
  try {
    if (alerted) {
      await cache.put(
        WATCHDOG_STATE_KEY,
        new Response('1', { headers: { 'Cache-Control': `max-age=${WATCHDOG_ALERT_TTL_SECONDS}` } })
      );
    } else {
      await cache.delete(WATCHDOG_STATE_KEY);
    }
  } catch {
    // Without the memory the watchdog still works; it may only repeat itself.
  }
}

/** The result of a send - `detail` carries why it failed, not just "it did not work". */
export interface AlertSendResult {
  ok: boolean;
  detail: string | null;
}

export async function sendWatchdogAlert(deps: WatchdogDeps, text: string): Promise<AlertSendResult> {
  const webhook = deps.env.WATCHDOG_DISCORD_WEBHOOK;
  if (!webhook) {
    // Without a channel the watchdog stays silent, so it says so in the log
    // and on /api/watchdog. A silent watchdog is worse than none: it looks
    // as if it were watching.
    console.error('[watchdog] Není nastaven WATCHDOG_DISCORD_WEBHOOK, alert nemá kam odejít:', text);
    return { ok: false, detail: 'WATCHDOG_DISCORD_WEBHOOK není nastaven' };
  }

  try {
    const res = await deps.fetch(webhook, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ content: text }),
      signal: AbortSignal.timeout(10_000),
    });
    if (!res.ok) {
      console.error(`[watchdog] Discord odmítl webhook: HTTP ${res.status}`);
      return { ok: false, detail: `Discord odmítl webhook: HTTP ${res.status}` };
    }
    return { ok: true, detail: null };
  } catch (err: any) {
    const message = err?.message ?? String(err);
    console.error('[watchdog] Odeslání alertu selhalo:', message);
    return { ok: false, detail: `Odeslání selhalo: ${message}` };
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
  const webhook = deps.env.WATCHDOG_DISCORD_WEBHOOK;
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
        detail: `Discord webhook neplatí (HTTP ${res.status}) - byl nejspíš smazán nebo přegenerován`,
      };
    } else {
      result = { valid: null, detail: `Ověření nevyšlo (HTTP ${res.status}), platnost webhooku neznámá` };
    }
  } catch (err: any) {
    result = { valid: null, detail: `Ověření nevyšlo: ${err?.message ?? err}` };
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

export function healthcheckSignal(state: {
  webhookConfigured: boolean;
  /** probeWebhook: false = Discord no longer knows it, null = could not tell. */
  webhookValid: boolean | null;
  /** An outage or recovery was due this tick. */
  alertDue: boolean;
  alertDelivered: boolean;
}): HealthcheckSignal {
  if (!state.webhookConfigured) {
    return { ok: false, reason: 'Hlídač nemá nastavený WATCHDOG_DISCORD_WEBHOOK: alert by neměl kam odejít.' };
  }
  // A message that just got through outweighs an hour-old answer of the probe.
  if (state.alertDue) {
    return state.alertDelivered
      ? { ok: true, reason: null }
      : { ok: false, reason: 'Hlídač měl poslat alert do Discordu, ale Discord ho nepřevzal.' };
  }
  if (state.webhookValid === false) {
    return { ok: false, reason: 'Discord webhook hlídače neplatí (smazaný nebo přegenerovaný): alert by nedorazil.' };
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
    // The name only: the message may hold the URL, which is the check's secret.
    console.error(`[watchdog] Ping externího hlídače selhal: ${err?.name ?? 'Error'}`);
    return false;
  }
}

/** One run of the cron trigger: check, decide, send, remember what went out, ping the outside switch. */
export async function watchdogTick(
  deps: WatchdogDeps
): Promise<WatchdogResult & { alertSent: boolean; externalPing: boolean | null }> {
  const result = await confirmedWatchdogCheck(deps);
  const alert = watchdogAlertToSend(result.healthy, await wasAlreadyAlerted(deps.cache));
  let alertSent = false;
  if (alert !== null) {
    const sent = await sendWatchdogAlert(deps, watchdogAlertText(alert, result));
    const memory = watchdogMemoryAfter(alert, sent.ok);
    if (memory !== null) {
      await rememberAlerted(deps.cache, memory);
    }
    alertSent = sent.ok;
  }

  // Only with the outside switch set: the webhook check is one GET to
  // Discord an hour (probeWebhook keeps its answer), not one per tick.
  let externalPing: boolean | null = null;
  if (deps.env.WATCHDOG_HEALTHCHECK_URL) {
    const probe = await probeWebhook(deps);
    externalPing = await pingHealthcheck(
      deps,
      healthcheckSignal({
        webhookConfigured: Boolean(deps.env.WATCHDOG_DISCORD_WEBHOOK),
        webhookValid: probe.valid,
        alertDue: alert !== null,
        alertDelivered: alertSent,
      })
    );
  }
  return { ...result, alertSent, externalPing };
}

/** The message POST /api/watchdog/test sends along the path a real alert takes. */
export const WATCHDOG_TEST_TEXT =
  '🧪 **Zkouška hlídače** - tahle zpráva prošla stejnou cestou jako skutečný alert. Když ji vidíte, výpadek sběru dat se sem dostane taky.';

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
