import * as React from 'react';
import { useOutletContext } from 'react-router';
import { appApi, type ApiMonitor } from '@/api/app-api';
import type { Finding } from '@/api/types';
import { usePublicStatus } from '@/api/use-asset-charts';
import { useSession } from '@/api/use-session';
import { usePageChrome } from '@/components/layout/shell-context';
import { useLanguage } from '@/context/language-context';
import type { DayUptime } from '@/data/model';
import { buildNeedsAttention } from '@/lib/attention';
import { everyWhileVisible } from '@/lib/every-while-visible';
import { findingsFrom } from '@/lib/findings';
import { isProbeMonitor } from '@/lib/monitor-type';

/** One stable empty list for "not loaded yet", so memo dependencies do not churn. */
const NO_MONITORS: ApiMonitor[] = [];
const NO_FINDINGS: Finding[] = [];

/**
 * What every part of the dashboard reads: the monitor list on its minute
 * clock, the public summary, the counts by state and the findings.
 */
export function useDashboardData() {
  const { t } = useLanguage();
  // The public status refreshes every minute. The monitor list keeps its own
  // minute clock instead of following `live`: a failed refresh deliberately
  // keeps the old `live` object, so a list tied to it silently stopped
  // reloading while the caption kept promising a refresh every minute.
  const { data: live, error: liveError, reload: reloadLive } = usePublicStatus(60_000);
  const [refreshTick, setRefreshTick] = React.useState(0);
  const refresh = React.useCallback(() => setRefreshTick((n) => n + 1), []);
  // The header's button asks for everything, also for what is not asked every minute.
  const [pressed, setPressed] = React.useState(0);
  const refreshAll = React.useCallback(() => {
    refresh();
    reloadLive();
    setPressed((n) => n + 1);
  }, [refresh, reloadLive]);
  React.useEffect(() => {
    return everyWhileVisible(refresh, 60_000);
  }, [refresh]);
  // When the monitor list was last loaded. The page refreshes every minute
  // and said nothing about it, so a reader could not tell whether the
  // numbers were from now or from before the last outage.
  const [loadedAt, setLoadedAt] = React.useState<Date | null>(null);

  const { session } = useSession();
  // null until the first answer: an empty list before it arrived drew
  // "Výpadky 0 - Všechny systémy bez výpadku" on every page load (W1-A4).
  const [monitorsData, setMonitors] = React.useState<ApiMonitor[] | null>(null);
  const monitors = monitorsData ?? NO_MONITORS;
  const [monitorsLoading, setMonitorsLoading] = React.useState(true);
  const [monitorsError, setMonitorsError] = React.useState<string | null>(null);
  // The server's ssl_alert_days. Null (older server) falls back to lib/attention's 14.
  const [sslAlertDays, setSslAlertDays] = React.useState<number | null>(null);
  // Cron does not run. A router that still reports every minute kept the pill
  // on "Živě" and the sentence on "Žádný výpadek ani varování".
  const [unverified, setUnverified] = React.useState(false);

  React.useEffect(() => {
    let active = true;

    appApi
      .getMonitorList()
      .then(({ monitors: rows, sslAlertDays: sslDays, collectionStopped }) => {
        if (!active) return;
        const list = Array.isArray(rows) ? rows : [];
        setSslAlertDays(sslDays);
        setUnverified(collectionStopped);
        const userTargets = list.filter((m: ApiMonitor) => {
          // By type, like api.php - never by name (W1-D2).
          return !isProbeMonitor(m.type);
        });

        // Only the user's own monitors. Falling back to the whole list put the
        // vantage points on the dashboard of a fresh install, so a fleet with
        // nothing to watch looked like one with nodes to watch (conv-12).
        setMonitors(userTargets);
        setMonitorsError(null);
        setLoadedAt(new Date());
      })
      .catch(() => {
        if (active) setMonitorsError(t('dashboard.monitors_load_error', 'Seznam monitorů se nepodařilo načíst.'));
      })
      .finally(() => {
        if (active) setMonitorsLoading(false);
      });

    return () => {
      active = false;
    };
  }, [session, refreshTick, t]);

  // Every count on the page comes from this one pass: the tabs, the tiles
  // and the ring used to filter the list again each, six times per render.
  const counts = React.useMemo(() => {
    const c: Record<ApiMonitor['status'], number> = {
      up: 0,
      down: 0,
      warning: 0,
      paused: 0,
      maintenance: 0,
      unknown: 0,
    };
    for (const m of monitors) c[m.status]++;
    return c;
  }, [monitors]);
  // The newest measurement in the list - what the freshness pill judges.
  // The fetch time alone would call data "live" that cron wrote an hour ago.
  const newestCheck = monitors.reduce<number | null>((max, m) => {
    const at = m.lastCheck ? Date.parse(m.lastCheck) : NaN;
    return at > (max ?? -Infinity) ? at : max;
  }, null);

  // The header's LIVE pill and refresh button speak for this page's data.
  // Cron writes every 1-5 minutes, so 300 s is the cadence the age is judged
  // by: live up to 10 min, late up to the server's 15-minute collection
  // limit, stale after.
  usePageChrome({
    freshness: {
      at: newestCheck,
      intervalSecs: 300,
      failed: monitorsError !== null,
      okAt: loadedAt?.getTime() ?? null,
      unverified,
    },
    onRefresh: refreshAll,
  });
  const stateChanges = useStateChanges(monitorsData);
  // What the bell counts, null while it is not known (knownAttention).
  const alerts = useOutletContext<number | null>();

  // What needs attention - logic and thresholds in lib/attention.ts, so it
  // can be tested without a render (see attention.test.ts).
  const needsAttention = React.useMemo(
    () =>
      buildNeedsAttention(
        monitors,
        {
          down: ({ type, advice, server }) => {
            if (advice === 'process') return t('attention.no_process', 'Běží, ale chybí mu hlídaný proces');
            if (type === 'vps' || type === 'openwrt') {
              if (advice === 'agent') return t('attention.silent', 'Agent přestal hlásit data');
              return type === 'vps'
                ? t('attention.server_silent', 'Server se neozývá')
                : t('attention.router_silent', 'Router se neozývá');
            }
            if (advice === 'runs')
              return server
                ? t('attention.down_alone', { name: server.name }, `Nedostupná, i když ${server.name} běží`)
                : t('attention.down_alone_server', 'Nedostupná, i když její server běží');
            if (advice === 'closed')
              return server
                ? t('attention.down_outside', { name: server.name }, `Neodpovídá zvenku, i když na ${server.name} běží`)
                : t('attention.down_outside_server', 'Neodpovídá zvenku, i když na svém serveru běží');
            if (advice !== 'out') return t('attention.down', 'Služba je nedostupná');
            return server
              ? t('attention.down_with', { name: server.name }, `Nedostupná, protože ${server.name} má výpadek`)
              : t('attention.down_with_server', 'Nedostupná, protože její server má výpadek');
          },
          warning: t('attention.warning', 'Monitor hlásí varování'),
          silent: t('attention.silent', 'Agent přestal hlásit data'),
          unreachable: t('attention.unreachable', 'Cíl je trvale nedosažitelný — zvažte kontrolu agentem'),
          sslExpired: t('asset.ssl_expired', 'SSL certifikát vypršel!'),
          sslExpiring: (days) =>
            days > 0
              ? t('attention.ssl_expiring', { days }, `SSL certifikát vyprší za ${days} dní`)
              : t('attention.ssl_last_day', 'SSL certifikát vyprší do 24 hodin'),
          sslInvalid: t('attention.ssl_invalid', 'Certifikát neprošel ověřením'),
          agentUpdate: (version) =>
            t('attention.agent_update', { version }, `Agent je zastaralý — k dispozici je verze ${version}`),
          metricHigh: (metric, value) => t('attention.metric_high', { metric, value }, `${metric} na ${value} %`),
        },
        { sslAlertDays }
      ),
    [monitors, sslAlertDays, t]
  );

  return {
    live,
    liveError,
    reloadLive,
    monitorsData,
    monitors,
    monitorsLoading,
    monitorsError,
    counts,
    needsAttention,
    alerts,
    /** Cron does not run: the states are the last known ones and no all-clear. */
    unverified,
    refreshTick,
    refresh,
    /** Changes when the 30-day data is worth asking for again (useDailyUptime, useUptimeWindows). */
    historyKey: pressed + stateChanges,
  };
}

export type DashboardData = ReturnType<typeof useDashboardData>;

/**
 * How many times the 30-day data went out of date: a state changed between two
 * loads of the list, or ten minutes passed. The list is asked every minute, so
 * without this a service could read "Výpadek" beside a strip whose today is
 * still green.
 */
function useStateChanges(monitors: ApiMonitor[] | null): number {
  const [count, setCount] = React.useState(0);
  const last = React.useRef<string | null>(null);
  React.useEffect(() => {
    if (monitors === null) return;
    const states = monitors.map((m) => `${m.id}:${m.status}`).join();
    if (last.current !== null && last.current !== states) setCount((n) => n + 1);
    last.current = states;
  }, [monitors]);
  React.useEffect(() => {
    return everyWhileVisible(() => setCount((n) => n + 1), 600_000);
  }, []);
  return count;
}

/**
 * The server's findings, for the rows of the overview. The server puts the
 * whole list together anew for each request, so it is asked for when the count
 * at the bell changes or the history goes out of date, not every minute, and
 * not at all when the bell counts nothing. After a failure the last answer
 * stays. The bell counts on, and the sentence at the top says how many.
 *
 * @param alerts What the bell counts, null while it is not known.
 */
export function useServerFindings(alerts: number | null, refreshKey: number): Finding[] {
  const { lang } = useLanguage();
  const [findings, setFindings] = React.useState(NO_FINDINGS);
  React.useEffect(() => {
    if (!alerts) return;
    let active = true;
    appApi
      .getFindings(lang, { limit: 500 })
      .then((data) => {
        if (active) setFindings(findingsFrom(data));
      })
      .catch(() => {});
    return () => {
      active = false;
    };
  }, [lang, alerts, refreshKey]);
  return alerts ? findings : NO_FINDINGS;
}

/** The last 30 days of every monitor, one state per day. */
export function useDailyUptime(refreshKey = 0) {
  const { t, lang } = useLanguage();
  const [rows, setRows] = React.useState<Record<number, DayUptime[]>>({});
  const [error, setError] = React.useState<string | null>(null);
  // Whether an answer has arrived. A non-2xx answer used to return quietly, so
  // "Načítám historii" spun for ever on a server that had already said no.
  const [loaded, setLoaded] = React.useState(false);
  const [attempt, setAttempt] = React.useState(0);

  React.useEffect(() => {
    let active = true;
    fetch(`/status/api.php?action=daily_uptime&days=30&lang=${lang}`, { credentials: 'include' })
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`))))
      .then((data) => {
        if (!active) return;
        if (
          data?.series == null ||
          typeof data.series !== 'object' ||
          (typeof data.error === 'string' && data.error !== '')
        ) {
          throw new Error('invalid response');
        }
        setRows(data.series);
        setError(null);
        setLoaded(true);
      })
      .catch(() => {
        if (active) setError(t('dashboard.uptime_load_error', 'Chyba při načítání denní dostupnosti.'));
      });
    return () => {
      active = false;
    };
  }, [t, lang, attempt, refreshKey]);

  const retry = () => {
    setError(null);
    setAttempt((n) => n + 1);
  };
  return { rows, error, loaded, retry };
}

/** One monitor's availability per window, null for a window nobody measured. */
interface UptimeWindow {
  d30: number | null;
  /** The first day with data, 'Y-m-d'. */
  since?: string | null;
}

/** Every monitor's availability over the last 30 days. */
export function useUptimeWindows(refreshKey: number) {
  const [answer, setAnswer] = React.useState<{ windows: Record<string, UptimeWindow>; start: string | null } | null>(
    null
  );
  const [failed, setFailed] = React.useState(false);
  const [attempt, setAttempt] = React.useState(0);

  React.useEffect(() => {
    let active = true;
    fetch('/status/api.php?action=uptime_windows', { credentials: 'include' })
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`))))
      .then((data) => {
        if (!active) return;
        if (data?.windows == null || typeof data.windows !== 'object') throw new Error('invalid response');
        setAnswer({ windows: data.windows, start: data.windowStart?.d30 ?? null });
        setFailed(false);
      })
      .catch(() => {
        if (active) setFailed(true);
      });
    return () => {
      active = false;
    };
  }, [attempt, refreshKey]);

  const retry = () => {
    setFailed(false);
    setAttempt((n) => n + 1);
  };
  return { answer, failed, retry };
}
