import * as React from 'react';
import { Link } from 'react-router';
import { CalendarDays, CheckCircle2, CircleX, CloudOff, Info, LayoutGrid, PieChart, TriangleAlert } from 'lucide-react';
import { SectionTitle } from '@/components/ui/section-title';
import { ageText } from '@/components/freshness-pill';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { breachTone, StatBlock, StatRow, uptimeTone } from '@/components/stat-block';
import { STATUS_TEXT } from '@/components/status-word';
import { MonitorsPanel } from '@/components/monitor-table';
import { HealthDonut } from '@/components/health-donut';
import { HealthBreakdown, HealthRing } from '@/components/health-ring';
import { HealthDeductions } from '@/components/health-deductions';
import { Panel } from '@/components/ui/panel';
import { Pill, type PillTone } from '@/components/ui/pill';
import { ListRow, ListRows } from '@/components/ui/list-row';
import { withNewTiles, type DashboardTile } from '@/components/dashboard-layout';
import type { UptimeHistoryRow } from '@/data/model';
import type { ApiMonitor } from '@/api/app-api';
import { useLanguage } from '@/context/language-context';
import { cn, formatMs, formatPercent, formatPercentValue, formatRelative } from '@/lib/utils';
import { localeFor } from '@/lib/metric-format';
import { isStateItem, metricSeverity, thresholdFor } from '@/lib/attention';
import { STATUS_RANK, statusFilterParam, statusLabel, statusMeta, type StatusKey } from '@/lib/status';
import { splitHistory, statusCounts, verdictSentence, worstNamedState } from '@/lib/fleet-verdict';
import { pluralForm } from '@/lib/plural';
import { hasAgent, normalizeMonitorType, typeAndAddress } from '@/lib/monitor-type';
import { LoadingState, EmptyState, ErrorState, Skeleton } from '@/components/ui/states';
import { useFleetHealth } from '@/api/use-fleet-health';
import { useDailyUptime, type DashboardData } from './dashboard-data';
import { DeviceCards } from './dashboard-devices';
import type { TrafficSource } from './dashboard-traffic';

// Loaded on demand, not with the first screen: the layout editor opens on a
// click, the regions panel only when someone put it on their dashboard, the
// findings and the history sit below the fold, and the traffic card brings
// the chart library. The critical path has a byte budget and the dashboard is
// on it (UX wave 2, check:bundle).
const DashboardLayoutEditor = React.lazy(() =>
  import('@/components/dashboard-layout-editor').then((m) => ({ default: m.DashboardLayoutEditor }))
);
const RegionsPanel = React.lazy(() => import('@/components/regions-panel').then((m) => ({ default: m.RegionsPanel })));
const FindingsList = React.lazy(() => import('@/components/findings-list').then((m) => ({ default: m.FindingsList })));
const UptimeHeatmap = React.lazy(() =>
  import('@/components/uptime-heatmap').then((m) => ({ default: m.UptimeHeatmap }))
);
const DashboardTraffic = React.lazy(() => import('./dashboard-traffic'));

/** At most this many device cards, the rest are one "Zobrazit vše" away. */
const DEVICE_CARDS = 8;

/** The states of the "Stavy monitorů" card, in the order of its bar. */
const STATES: readonly StatusKey[] = ['up', 'warning', 'down', 'paused', 'maintenance', 'unknown_stale', 'unknown_new'];

/** The dashboard made of panels, in the order and the size each user can set. */
export function DashboardPanels({ data }: { data: DashboardData }) {
  const { t, lang } = useLanguage();
  const {
    live,
    liveError,
    monitorsData,
    monitors,
    monitorsLoading,
    monitorsError,
    counts,
    needsAttention,
    alerts,
    unverified,
    refreshTick,
    refresh,
    historyKey,
  } = data;
  // The user's dashboard layout (panel visibility + order). An empty array
  // = the default layout is kept, so nothing is lost until the user
  // configures something.
  const [layoutOpen, setLayoutOpen] = React.useState(false);
  const [tiles, setTiles] = React.useState<DashboardTile[]>([]);
  // A layout that did not arrive is no "never configured": the page says so
  // over the default one.
  const [layoutFailed, setLayoutFailed] = React.useState(false);
  const [layoutAttempt, setLayoutAttempt] = React.useState(0);
  React.useEffect(() => {
    let active = true;
    fetch('/status/api.php?action=dashboard_layout', { credentials: 'include' })
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`))))
      .then((d) => {
        if (!active) return;
        if (!Array.isArray(d?.tiles)) throw new Error('invalid response');
        setTiles(d.tiles.length > 0 ? withNewTiles(d.tiles, Array.isArray(d.catalog) ? d.catalog : []) : []);
        setLayoutFailed(false);
      })
      .catch(() => {
        if (active) setLayoutFailed(true);
      });
    return () => {
      active = false;
    };
  }, [layoutAttempt]);

  const daily = useDailyUptime(historyKey);
  // The network score and every device's own, on the same minute clock.
  const fleetHealth = useFleetHealth(lang, refreshTick);

  // The same counts in the words of lib/status: a new monitor waits for data, a silent agent is a problem.
  const byState = React.useMemo(() => statusCounts(monitors), [monitors]);
  const totalMonitors = monitors.length > 0 ? monitors.length : (live?.totalMonitors ?? 0);
  const downMonitors = counts.down;
  // Healthy = actually UP. "Total minus down" counted warnings, paused
  // checks and silent agents as healthy, so the tile said 100 % with a
  // degraded service on the list.
  const healthyCount = counts.up;
  // While every monitor waits for its first data there is no share to tell.
  const healthyPct = monitors.length > (byState.unknown_new ?? 0) ? (healthyCount / monitors.length) * 100 : null;
  // null/missing means nobody measured a 30-day uptime (new install, dead
  // cron, unreachable API) - that state renders as "no data". Falling back
  // to a number here would fabricate an SLA, which already happened once
  // with the mock's 100.0 default.
  const uptimeKnown = live?.uptimePercent != null;
  const uptime = live?.uptimePercent ?? 0;
  // The KPI row: a placeholder until the first answer, a dash once the latest
  // request failed. A stale 0 under "Výpadky" is an all-clear nobody measured.
  const kpiLoading = monitorsData === null && monitorsError === null;
  const kpiFailed = monitorsError !== null;
  const uptimeLoading = live === null && liveError === null;

  const realAlerts = React.useMemo(() => {
    const alertsList: {
      /** monitors.id, also the /infrastructure/:id link. */
      id: number;
      title: string;
      source: string;
      severity: 'down' | 'warning';
      /** When the state changed. Null when the server never recorded a change, never "now". */
      at: string | null;
    }[] = [];
    monitors.forEach((m) => {
      // The state in words, not an emoji: a warning used to be titled
      // "Zvýšená latence" whatever raised it - a disk or a certificate too.
      if (m.status === 'down' || m.status === 'warning') {
        alertsList.push({
          id: m.id,
          title: m.name,
          source: `${m.status === 'down' ? t('common.offline', 'Offline') : t('common.warning', 'Varování')} · ${typeAndAddress(m)}`,
          severity: m.status,
          at: m.lastStatusChange ?? null,
        });
      }
    });

    // Newest change first, and a row whose change time was never recorded goes
    // last rather than to a random place. Unsorted, the timestamps in the
    // right-hand column jumped around and the card read as random.
    return alertsList.sort((a, b) => {
      const ta = a.at ? Date.parse(a.at) : NaN;
      const tb = b.at ? Date.parse(b.at) : NaN;
      if (Number.isNaN(ta) && Number.isNaN(tb)) return 0;
      if (Number.isNaN(ta)) return 1;
      if (Number.isNaN(tb)) return -1;
      return tb - ta;
    });
  }, [monitors, t]);

  const liveUptimeHistory = React.useMemo<UptimeHistoryRow[]>(() => {
    if (monitors.length === 0) return [];
    // Every monitor, not the first six by id: splitHistory picks the rows
    // worth drawing, worst first (charts-16).
    return monitors.map((m) => {
      const dbDays = daily.rows[m.id];
      if (dbDays && dbDays.length > 0) {
        return { monitorId: m.id, name: m.name, days: dbDays };
      }
      // No history from the API yet for this monitor (e.g. it was added after
      // the last fetch) - show real "no data" days instead of fabricating an
      // all-up history, which would misrepresent actual availability.
      const days = [];
      const today = new Date();
      for (let i = 29; i >= 0; i--) {
        const d = new Date(today);
        d.setDate(d.getDate() - i);
        // In the page's language: an English page printed Czech dates here.
        const dateStr = d.toLocaleDateString(localeFor(lang), { day: 'numeric', month: 'numeric' });
        // Never measured is not the same as switched off - the legend used to
        // label these days "Pozastaveno".
        days.push({ date: dateStr, status: 'nodata' as const, uptimePct: null });
      }
      return { monitorId: m.id, name: m.name, days };
    });
  }, [monitors, daily.rows, lang]);
  const history = React.useMemo(() => splitHistory(liveUptimeHistory), [liveUptimeHistory]);

  // What the panel counts: problems only, like the bell and the tab bar. An
  // agent update is listed, but it is not a fault (CORR-4).
  const problemCount = needsAttention.filter((item) => item.severity !== 'info').length;
  // The fleet's states in one sentence over the ring ("1 výpadek, 2 varování"),
  // in the shared status vocabulary. The attention list beside it names the
  // devices, and what only the server finds counts too, as under the bell.
  const verdict = React.useMemo(
    () => ({
      text: verdictSentence(byState, lang, t, alerts, unverified),
      worst: worstNamedState(byState) ?? (alerts ? 'warning' : null),
    }),
    [byState, lang, t, alerts, unverified]
  );

  // Every machine with an agent gets a card with its own readings, the worst
  // state first so a failing device is never the ninth card.
  const devices = React.useMemo(
    () => monitors.filter(hasAgent).sort((a, b) => STATUS_RANK[a.status] - STATUS_RANK[b.status] || a.id - b.id),
    [monitors]
  );

  // Whose series the traffic card draws: the first router's WAN throughput,
  // else the response time of the first monitor that measures one. The lowest
  // id, so the card does not jump to another device on the minute refresh.
  const trafficSource = React.useMemo<(TrafficSource & { gatewayLatencyMs: number | null }) | null>(() => {
    const byId = [...monitors].sort((a, b) => a.id - b.id);
    const router = byId.find((m) => normalizeMonitorType(m.type) === 'openwrt');
    if (router) {
      const gw = router.details?.wan_latency_ms;
      return {
        id: router.id,
        name: router.name,
        metric: 'net',
        gatewayLatencyMs: typeof gw === 'number' && Number.isFinite(gw) ? gw : null,
      };
    }
    const probe = byId.find((m) => m.responseMs != null);
    return probe ? { id: probe.id, name: probe.name, metric: 'response_time', gatewayLatencyMs: null } : null;
  }, [monitors]);

  // --- Dashboard sections as named blocks ------------------------------
  // The stored layout drives their order and visibility. Without a stored
  // layout the default (NetPulse overview) order renders.

  const heroSection = (
    // The answer to "how is my network", first: the monitors' states in one
    // sentence, the server's health score with what it is made of and what
    // took points off, and the four fleet figures.
    <Panel key="hero" className="relative h-full" bodyClassName="flex flex-col items-center gap-4 text-center">
      <Button
        variant="ghost"
        size="icon"
        onClick={() => setLayoutOpen(true)}
        aria-label={t('dashboard.customize', 'Upravit rozložení')}
        title={t('dashboard.customize', 'Upravit rozložení')}
        className="absolute top-3 right-3"
      >
        <LayoutGrid className="size-4" aria-hidden="true" />
      </Button>
      <FleetVerdict
        text={verdict.text}
        worst={verdict.worst}
        loading={monitorsLoading}
        // A failed refresh leaves an old list: a sentence from it would be a
        // verdict nobody measured, so it says the state is unknown.
        failed={monitorsError !== null}
        unverified={unverified}
      />
      <NetworkHealth state={fleetHealth} />
    </Panel>
  );

  // The four fleet figures as a row of their own, above everything but the
  // alerts: they were the bottom of the score card, below the ring, a whole
  // screen down on a phone.
  const kpiSection = (
    <StatRow cols={4} className="gap-3 sm:gap-4">
      <StatBlock
        variant="card"
        label={t('dashboard.total_monitors', 'Monitorů celkem')}
        value={kpiFailed ? null : totalMonitors}
        loading={kpiLoading}
        hint={kpiFailed ? undefined : t('dashboard.monitors_hint', { healthy: healthyCount, down: downMonitors })}
      />
      <StatBlock
        variant="card"
        label={t('dashboard.healthy_pct', 'Zdravých')}
        // The sign small, as on the uptime beside it.
        value={kpiFailed || healthyPct == null ? null : formatPercentValue(healthyPct, 0, lang)}
        secondary="%"
        loading={kpiLoading}
        // One tile kind (C-1): the figure takes a status colour only past a
        // limit - 40 % healthy used to look as reassuring as 100 %.
        tone={kpiFailed || healthyPct == null || healthyPct >= 100 ? null : downMonitors > 0 ? 'down' : 'warning'}
        hint={
          kpiFailed ? undefined : t('dashboard.healthy_of_total', { healthy: healthyCount, total: monitors.length })
        }
      />
      <StatBlock
        variant="card"
        label={t('dashboard.outages', 'Výpadky')}
        value={kpiFailed ? null : downMonitors}
        loading={kpiLoading}
        tone={!kpiFailed && downMonitors > 0 ? 'down' : null}
        hint={
          kpiFailed
            ? t('dashboard.kpi_unknown', 'Stav nelze zjistit')
            : downMonitors > 0
              ? t('dashboard.ongoing_outage', 'Probíhající výpadek')
              : unverified
                ? t('public.unverified', 'Stav služeb nelze ověřit')
                : counts.unknown > 0
                  ? t('incidents.some_unknown', { n: counts.unknown }, `Stav neznámý: ${counts.unknown}`)
                  : t('dashboard.no_outages', 'Všechny systémy bez výpadku')
        }
      />
      <StatBlock
        variant="card"
        label={t('dashboard.uptime_30d', 'Uptime (30 d)')}
        // In the page's language (CR-13): a Czech page printed "99.99".
        value={uptimeKnown ? formatPercentValue(uptime, 2, lang) : null}
        secondary="%"
        loading={uptimeLoading}
        tone={uptimeTone(live?.uptimePercent)}
        hint={
          live === null && liveError !== null
            ? t('dashboard.kpi_unknown', 'Stav nelze zjistit')
            : !uptimeKnown
              ? t('dashboard.uptime_pending', 'Zatím žádná data za 30 dní')
              : live && live.avgLatencyMs != null
                ? `${t('dashboard.avg_response', 'Průměrná odezva')} ${formatMs(live.avgLatencyMs, lang)}`
                : t('dashboard.whole_infra', 'Celá infrastruktura')
        }
      />
    </StatRow>
  );

  const trafficSection = trafficSource ? (
    <React.Suspense
      key="traffic"
      fallback={
        <Panel className="h-full" aria-busy="true">
          <Skeleton className="h-64 w-full" />
        </Panel>
      }
    >
      <DashboardTraffic
        source={trafficSource}
        gatewayLatencyMs={trafficSource.gatewayLatencyMs}
        minuteKey={refreshTick}
        historyKey={historyKey}
      />
    </React.Suspense>
  ) : monitorsLoading ? (
    // Hold the slot until the list says whether there is a series to draw.
    <Panel key="traffic" className="h-full" aria-busy="true">
      <Skeleton className="h-64 w-full" />
    </Panel>
  ) : null;

  const attentionSection = (
    // The answer to "is anything wrong right now": every outage, warning,
    // expiring certificate and silent agent, each with how long it has been
    // so where the server measured it.
    <Panel
      key="attention"
      // The check mark only for a measured all-clear, not while loading (V-18).
      icon={!monitorsLoading && !monitorsError && problemCount === 0 && alerts === 0 ? CheckCircle2 : TriangleAlert}
      title={t('attention.title', 'Vyžaduje pozornost')}
      // A failed refresh leaves an old list: its count would be an all-clear nobody measured.
      // And a 0 of its own is none either while the bell says otherwise.
      count={monitorsLoading || monitorsError || (problemCount === 0 && alerts !== 0) ? undefined : problemCount}
      viewAll={{ to: '/incidents', label: t('nav.incidents', 'Incidenty') }}
      padding="sm"
    >
      {monitorsLoading ? (
        <LoadingState size="inline" label={t('dashboard.loading_monitors', 'Načítám monitory…')} />
      ) : monitorsError && monitors.length === 0 ? (
        <p className="text-muted-foreground px-3 py-3 text-sm">
          {t('attention.unknown', 'Stav nelze zjistit — seznam monitorů se nenačetl.')}
        </p>
      ) : needsAttention.length === 0 && monitorsError ? (
        // Stale list after a failed refresh: no problems in it is not "all clear".
        <p className="text-muted-foreground px-3 py-3 text-sm">
          {t('dashboard.refresh_failed', 'Obnovení selhalo, data mohou být zastaralá')}
        </p>
      ) : needsAttention.length === 0 && alerts ? (
        <BellRow alerts={alerts} />
      ) : needsAttention.length === 0 ? (
        <p className="text-muted-foreground flex items-center gap-2 px-3 py-3 text-sm">
          <StatusDot variant={unverified ? 'neutral' : 'up'} />
          {unverified
            ? t('public.unverified', 'Stav služeb nelze ověřit')
            : alerts === 0
              ? t('attention.all_clear', 'Nic nevyžaduje pozornost — vše v normálu.')
              : t('dashboard.verdict_no_outage', 'Žádný výpadek')}
        </p>
      ) : (
        <ListRows>
          {needsAttention.map((item) => {
            const since = isStateItem(item)
              ? monitors.find((m) => m.id === item.monitorId)?.sinceStatusChangeSeconds
              : null;
            return (
              <ListRow
                key={item.key}
                to={`/infrastructure/${item.monitorId}`}
                icon={item.severity === 'down' ? CircleX : item.severity === 'warning' ? TriangleAlert : Info}
                iconTone={item.severity}
                // The edge only for a problem. An agent update is worth knowing, not a fault.
                highlight={item.severity === 'info' ? null : item.severity}
                title={item.name}
                subtitle={item.text}
                meta={since == null ? undefined : ageText(since)}
              />
            );
          })}
        </ListRows>
      )}
    </Panel>
  );

  const monitorsSection = (
    <MonitorsPanel
      monitors={monitors}
      counts={counts}
      loading={monitorsLoading}
      error={monitorsError}
      refreshKey={historyKey}
    />
  );

  const alertsSection = (
    // Named for what it holds: monitors that are down or degraded RIGHT NOW,
    // newest change first. It never contained history - a service that failed
    // and recovered an hour ago was never in it.
    <Panel
      key="alerts"
      icon={TriangleAlert}
      title={t('dashboard.active_alerts', 'Aktivní výstrahy')}
      // No count from a list that never arrived: "0" there is a zero nobody measured.
      count={monitorsLoading || monitorsData === null ? undefined : realAlerts.length}
      viewAll={{ to: '/incidents', label: t('nav.incidents', 'Incidenty') }}
      padding="sm"
    >
      {realAlerts.length === 0 && !monitorsLoading && !monitorsError && alerts ? (
        <BellRow alerts={alerts} />
      ) : realAlerts.length === 0 ? (
        <p className="text-muted-foreground flex items-center gap-2 px-3 py-4 text-sm">
          {monitorsLoading ? (
            t('dashboard.loading_monitors', 'Načítám monitory…')
          ) : monitorsError ? (
            t('dashboard.alerts_unknown', 'Stav výstrah nelze zjistit — seznam monitorů se nenačetl.')
          ) : unverified ? (
            <>
              <StatusDot variant="neutral" />
              {t('public.unverified', 'Stav služeb nelze ověřit')}
            </>
          ) : counts.unknown > 0 ? (
            // Nothing alerting is not "all online" while some states are unknown.
            <>
              <StatusDot variant="neutral" />
              {t(
                'dashboard.no_alerts_some_unknown',
                { n: counts.unknown },
                `Žádné aktivní výstrahy. Stav neznámý: ${counts.unknown}.`
              )}
            </>
          ) : (
            <>
              <StatusDot variant="up" />
              {alerts !== 0
                ? t('dashboard.verdict_no_outage', 'Žádný výpadek')
                : counts.up === monitors.length
                  ? t('dashboard.no_active_alerts', 'Žádné aktivní výstrahy — všechny sledované služby jsou online.')
                  : t('dashboard.verdict_clear', 'Žádný výpadek ani varování')}
            </>
          )}
        </p>
      ) : (
        <ListRows>
          {realAlerts.map((alert) => (
            <ListRow
              key={alert.id}
              to={`/infrastructure/${alert.id}`}
              icon={alert.severity === 'down' ? CircleX : TriangleAlert}
              iconTone={alert.severity}
              highlight={alert.severity}
              title={alert.title}
              subtitle={alert.source}
              meta={alert.at ? formatRelative(alert.at, lang) : '—'}
            />
          ))}
        </ListRows>
      )}
    </Panel>
  );

  const healthSection = (
    // The shape of the fleet by state. Titled for that ("Stavy monitorů"):
    // the health score is the ring above, and two "health" cards with
    // different numbers would contradict each other.
    <Panel key="health" icon={PieChart} title={t('dashboard.infra_health', 'Stavy monitorů')} className="self-start">
      {/* No bar before the list arrived or after it failed: an empty bar
          with "Offline 0" is an all-clear drawn from no data. */}
      {monitorsData === null ? (
        monitorsError !== null ? (
          <ErrorState message={monitorsError} onRetry={refresh} />
        ) : (
          <LoadingState size="inline" label={t('dashboard.loading_monitors', 'Načítám monitory…')} />
        )
      ) : (
        <HealthDonut
          centerLabel={{
            // No monitors = nothing measured. It used to print "0 %".
            value: healthyPct == null ? '—' : formatPercent(healthyPct, 0, lang),
            caption: t('dashboard.healthy_pct', 'Zdravých'),
          }}
          // Each status leads to the device list narrowed to it - the ring
          // named a problem and offered no way to reach it.
          hrefFor={(segment) => `/infrastructure?status=${statusFilterParam(segment.variant)}`}
          segments={STATES.map((key) => ({ label: statusLabel(key, t), value: byState[key] ?? 0, variant: key }))}
        />
      )}
    </Panel>
  );

  // The few worst findings (C-12) from the one server feed. The attention
  // list above already names outages, certificates, metrics and agents, so
  // this row keeps to what only the feed knows - services, disks, domains,
  // trends and router advice - and takes no room when there is none. Lazy:
  // most visits never scroll here.
  const insightsSection = (
    <React.Suspense key="insights" fallback={null}>
      <FindingsList density="top" refreshKey={historyKey} />
    </React.Suspense>
  );

  const devicesSection =
    devices.length > 0 ? (
      <DevicesSection
        key="devices"
        devices={devices}
        health={fleetHealth.data?.assets ?? null}
        healthLoading={fleetHealth.status === 'loading'}
        refreshKey={historyKey}
      />
    ) : null;

  const uptimeSection = (
    <Panel
      key="uptime_history"
      icon={CalendarDays}
      title={t('dashboard.availability_history', 'Historie dostupnosti sledovaných služeb')}
      hint={t('dashboard.availability_30d', 'Sledovaná dostupnost v čase (posledních 30 dní)')}
      viewAll={{ to: '/reports', label: t('dashboard.full_report', 'Celý report') }}
      // The day cells open a popover over the next section.
      className="relative z-20 overflow-visible"
      bodyClassName="overflow-visible"
    >
      {daily.error ? (
        <ErrorState message={daily.error} onRetry={daily.retry} />
      ) : monitorsData === null && monitorsError !== null ? (
        <ErrorState message={monitorsError} onRetry={refresh} />
      ) : monitorsData === null || !daily.loaded ? (
        <LoadingState label={t('dashboard.loading_uptime', 'Načítám historii dostupnosti…')} />
      ) : liveUptimeHistory.length === 0 ? (
        <EmptyState title={t('dashboard.uptime_no_monitors', 'Zatím nesledujete žádnou službu.')} />
      ) : (
        <div className="space-y-3">
          {history.shown.length > 0 && (
            <React.Suspense
              fallback={<LoadingState label={t('dashboard.loading_uptime', 'Načítám historii dostupnosti…')} />}
            >
              <UptimeHeatmap rows={history.shown} />
            </React.Suspense>
          )}
          <HistoryFootnote
            clean={history.clean}
            moreProblems={history.moreProblems}
            days={liveUptimeHistory[0]?.days.length ?? 30}
            allClean={history.shown.length === 0}
          />
        </div>
      )}
    </Panel>
  );

  // Aggregated metric tiles (catalogue: metric_cpu/ram/hdd) - the highest
  // value across agents. Without a single measurement the tile does not render.
  const metricTile = (key: string) => {
    // The key is either aggregated ("metric_cpu" = the highest value across
    // machines) or bound to one monitor ("metric_cpu_12").
    const parts = key.split('_');
    const field = parts[1] === 'cpu' ? 'cpu' : parts[1] === 'ram' ? 'ram' : 'hdd';
    const label = parts[1] === 'cpu' ? 'CPU' : parts[1] === 'ram' ? 'RAM' : 'Disk';
    const monitorId = parts.length > 2 ? Number(parts[2]) : null;

    const pool = monitorId != null ? monitors.filter((m) => m.id === monitorId) : monitors;
    const reporting = pool.filter((m) => typeof m[field] === 'number');
    // Without a single measurement the tile is not drawn - better than an empty card.
    if (reporting.length === 0) return null;

    const worst = reporting.reduce((a, b) => ((a[field] ?? 0) >= (b[field] ?? 0) ? a : b));
    const value = worst[field] as number;
    return (
      <StatBlock
        variant="card"
        label={
          monitorId != null ? `${label} — ${worst.name}` : t('dashboard.metric_worst', { label }, `Nejvyšší ${label}`)
        }
        // The sign small, as in the KPI row.
        value={formatPercentValue(value, 0, lang)}
        secondary="%"
        // Coloured only past the monitor's own limit (C-1, CR-8).
        tone={breachTone(
          metricSeverity(value, thresholdFor(worst, field === 'cpu' ? 'cpu' : field === 'ram' ? 'ram' : 'hdd'))
        )}
        hint={monitorId != null ? undefined : worst.name}
      />
    );
  };

  // Rendered in the stored order in a two-column grid, where the width from
  // the editor decides whether a tile takes one column ("normal") or both
  // ("wide"). The width used to be stored and read by nobody - the switch in
  // the editor did nothing.
  const orderedLayout = () => {
    const sectionFor = (key: string): React.ReactNode => {
      if (key === 'attention') return attentionSection;
      if (key === 'monitors') return monitorsSection;
      if (key === 'alerts') return alertsSection;
      if (key === 'health') return healthSection;
      if (key === 'insights') return insightsSection;
      if (key === 'devices') return devicesSection;
      if (key === 'uptime_history') return uptimeSection;
      if (key === 'regions')
        return (
          <React.Suspense fallback={null}>
            <RegionsPanel refreshKey={historyKey} />
          </React.Suspense>
        );
      if (key.startsWith('metric_')) return metricTile(key);
      return null;
    };

    const rendered = tiles
      .filter((tl) => tl.visible)
      .map((tl) => {
        const wide = tl.size === 'wide';
        const node = sectionFor(tl.key);
        if (!node) return null;
        return (
          <div key={tl.key} className={cn('min-w-0', wide && 'md:col-span-2')}>
            {node}
          </div>
        );
      })
      .filter(Boolean);

    return <div className="grid gap-4 md:grid-cols-2">{rendered}</div>;
  };

  return (
    <>
      {layoutOpen && (
        <React.Suspense fallback={null}>
          <DashboardLayoutEditor
            open
            onClose={() => setLayoutOpen(false)}
            onSaved={(next) => {
              setTiles(next);
              setLayoutFailed(false);
            }}
          />
        </React.Suspense>
      )}
      {layoutFailed && (
        <ErrorState
          tone="warning"
          message={t('layout.load_error', 'Rozložení se nepodařilo načíst.')}
          onRetry={() => setLayoutAttempt((n) => n + 1)}
        />
      )}
      {kpiFailed && (
        <ErrorState
          message={t(
            'dashboard.kpi_failed',
            'Souhrnná čísla nejsou k dispozici - seznam monitorů se nepodařilo načíst.'
          )}
          onRetry={refresh}
        />
      )}
      {/* The fleet figures first, in every layout. */}
      {kpiSection}

      {tiles.length === 0 ? (
        <>
          {/* What is wrong now, beside the score; then the traffic, the
              devices, the full list and the history. In this order in
              the document too: a phone shows the list of what is down
              right under the figures (it used to be three screens down,
              below the ring and the chart), and the focus order is the
              order on screen. The "Stavy monitorů" card is left to custom
              layouts: its "89 % healthy" repeated the figure above. The
              separate "Aktivní výstrahy" card too: it listed the same
              outages as this one, a screen apart. min-w-0 on every grid
              child: a grid item is never narrower than its content by
              default, so one wide child made the page scroll sideways. */}
          <div className="grid items-start gap-6 *:min-w-0 xl:grid-cols-3">
            <div className="flex flex-col gap-6 xl:col-span-2">
              {attentionSection}
              {insightsSection}
            </div>
            {heroSection}
          </div>
          {trafficSection}
          {devicesSection}
          {monitorsSection}
          {uptimeSection}
        </>
      ) : (
        <>
          {/* A custom layout keeps the score and the traffic as its
              head row; the tiles it chose follow. */}
          <div className={cn('grid gap-6 *:min-w-0', trafficSection && 'xl:grid-cols-2')}>
            {heroSection}
            {trafficSection}
          </div>
          {orderedLayout()}
        </>
      )}
    </>
  );
}

/**
 * The hero's headline: the icon of the worst state it names and the sentence
 * from lib/fleet-verdict. One line of the same height while loading, so the
 * ring does not move when the list arrives (PA-R1).
 */
function FleetVerdict({
  text,
  worst,
  loading,
  failed,
  unverified,
}: {
  text: string;
  worst: StatusKey | null;
  loading: boolean;
  failed: boolean;
  /** Cron does not run: without a problem to name there is no verdict either. */
  unverified: boolean;
}) {
  const { t } = useLanguage();
  const line = 'flex items-center justify-center gap-2 text-lg font-semibold tracking-tight sm:text-xl';
  if (loading) {
    return (
      <div
        data-testid="fleet-verdict-sentence"
        data-state="loading"
        aria-hidden="true"
        className="flex h-7 items-center px-8"
      >
        <Skeleton className="h-6 w-56 max-w-full" />
      </div>
    );
  }
  if (failed || (unverified && worst === null)) {
    return (
      <p data-testid="fleet-verdict-sentence" data-state="unknown" className={cn(line, 'text-muted-foreground px-8')}>
        <CloudOff aria-hidden="true" className="size-5 shrink-0" />
        {failed ? t('dashboard.kpi_unknown', 'Stav nelze zjistit') : text}
      </p>
    );
  }
  const meta = statusMeta(worst ?? 'up');
  const Icon = meta.icon;
  return (
    <p data-testid="fleet-verdict-sentence" data-state={worst ?? 'clear'} className={cn(line, 'px-8')}>
      <Icon aria-hidden="true" className={cn('size-5 shrink-0', STATUS_TEXT[meta.variant])} />
      {text}
    </p>
  );
}

/**
 * The network's health ring (owner decision): the server's score, the points
 * of each component, and the named deductions. A failed request is an error
 * with a retry, never a "—" ring - "—" is the server saying it had too little
 * measured data.
 */
function NetworkHealth({ state }: { state: ReturnType<typeof useFleetHealth> }) {
  const { t } = useLanguage();
  if (state.status === 'loading') {
    return (
      // The shape of an answer with a score: ring, grade pill, caption and the
      // one-line breakdown, so the answer does not push the page down.
      <div aria-busy="true" className="flex w-full flex-col items-center gap-4">
        <div className="flex flex-col items-center gap-2">
          <Skeleton className="size-44 rounded-full" />
          <Skeleton className="h-6 w-20 rounded-full" />
          <Skeleton className="h-4 w-24" />
        </div>
        <Skeleton className="h-9 w-full max-w-sm" />
        <span className="sr-only">{t('dashboard.health_loading', 'Počítám skóre zdraví…')}</span>
      </div>
    );
  }
  if (state.data === null) {
    return (
      <ErrorState
        className="w-full text-left"
        message={t('dashboard.health_failed', 'Skóre zdraví se nepodařilo načíst.')}
        onRetry={state.retry}
      />
    );
  }
  const net = state.data.network;
  const scored = net.assetsScored ?? null;
  const total = net.assetsTotal ?? null;
  return (
    <div className="flex w-full flex-col items-center gap-4">
      <HealthRing
        score={net.score}
        grade={net.grade}
        size="lg"
        caption={t('dashboard.network_health', 'Zdraví sítě')}
      />
      {net.score != null && <HealthBreakdown components={net.components} variant="compact" />}
      {/* How many devices the number stands for, when not all of them: a
          score of three out of five is not the network's whole story. */}
      {scored != null && total != null && scored < total && (
        <p className="text-muted-foreground text-2xs">
          {t('dashboard.health_scored', { scored, total }, `Hodnoceno ${scored} z ${total} zařízení`)}
        </p>
      )}
      {net.score != null && (
        <HealthDeductions deductions={net.deductions} linkDevices className="w-full max-w-lg text-left" />
      )}
      {state.status === 'failed' && (
        <ErrorState
          tone="warning"
          className="w-full text-left"
          message={t('dashboard.health_refresh_failed', 'Obnovení skóre selhalo, ukazuje se poslední známé.')}
          onRetry={state.retry}
        />
      )}
    </div>
  );
}

const PILL: Record<ReturnType<typeof statusMeta>['variant'], PillTone> = {
  up: 'up',
  warning: 'warning',
  down: 'down',
  info: 'info',
  paused: 'paused',
  neutral: 'neutral',
};

/** The order of the section's state chips: the worst one first. */
const CHIPS: readonly StatusKey[] = ['down', 'unknown_stale', 'warning', 'maintenance', 'paused', 'unknown_new', 'up'];

/**
 * "Routery a servery": the routers and servers as cards under a heading whose
 * chips count them by state - the state's icon and the number, worst first,
 * the state's name for a screen reader and on hover. The heading speaks of all
 * of them, also of those that did not get a card.
 */
function DevicesSection({
  devices,
  health,
  healthLoading,
  refreshKey,
}: {
  devices: ApiMonitor[];
  health: Parameters<typeof DeviceCards>[0]['health'];
  healthLoading: boolean;
  refreshKey: number;
}) {
  const { t } = useLanguage();
  const headingId = React.useId();
  const byState = statusCounts(devices);
  const keys = CHIPS.filter((key) => byState[key]);
  return (
    <section aria-labelledby={headingId} className="flex flex-col gap-3">
      <SectionTitle
        headingId={headingId}
        title={t('dashboard.devices_title', 'Routery a servery')}
        count={devices.length}
        chip={
          keys.length > 0 ? (
            <span data-testid="devices-state-counts" className="flex flex-wrap items-center gap-1.5">
              {keys.map((k) => {
                const meta = statusMeta(k);
                const Icon = meta.icon;
                const label = `${statusLabel(k, t)}: ${byState[k]}`;
                return (
                  <Pill key={k} tone={PILL[meta.variant]} title={label} className={cn(meta.dashed && 'border-dashed')}>
                    <Icon aria-hidden="true" className="size-3 shrink-0" />
                    <span aria-hidden="true">{byState[k]}</span>
                    <span className="sr-only">{label}</span>
                  </Pill>
                );
              })}
            </span>
          ) : undefined
        }
        viewAll={{ to: '/infrastructure' }}
      />
      <DeviceCards
        devices={devices.slice(0, DEVICE_CARDS)}
        health={health}
        healthLoading={healthLoading}
        refreshKey={refreshKey}
      />
    </section>
  );
}

/**
 * The footnote under the history: what the list leaves out, and where it is.
 * "N dalších: 30 dní bez výpadku" is only said of rows that really were up on
 * every day - a monitor with unmeasured days stays on the list above.
 */
function HistoryFootnote({
  clean,
  moreProblems,
  days,
  allClean,
}: {
  clean: number;
  moreProblems: number;
  days: number;
  allClean: boolean;
}) {
  const { t, lang } = useLanguage();
  if (clean === 0 && moreProblems === 0) return null;
  const form = pluralForm(lang, clean);
  const cleanText = allClean
    ? t('dashboard.history_all_clean', { n: clean, days }, `Všech ${clean}: ${days} dní bez výpadku`)
    : form === 'one'
      ? t('dashboard.history_more_one', { n: clean, days }, `${clean} další: ${days} dní bez výpadku`)
      : form === 'few'
        ? t('dashboard.history_more_few', { n: clean, days }, `${clean} další: ${days} dní bez výpadku`)
        : t('dashboard.history_more_other', { n: clean, days }, `${clean} dalších: ${days} dní bez výpadku`);
  return (
    <p className="flex flex-wrap gap-x-4 gap-y-1 text-xs">
      {clean > 0 && (
        <Link to="/reports" className="text-muted-foreground hover:text-foreground hover:underline">
          {cleanText} →
        </Link>
      )}
      {moreProblems > 0 && (
        <Link to="/reports" className="text-warning hover:underline">
          {t('dashboard.history_more_problems', { n: moreProblems }, `Další se zhoršenými dny: ${moreProblems}`)} →
        </Link>
      )}
    </p>
  );
}

/** Where a card has nothing of its own to list, but the bell counts something the monitors' states do not say. */
function BellRow({ alerts }: { alerts: number }) {
  const { t } = useLanguage();
  return (
    <ListRows>
      <ListRow
        to="/insights"
        icon={TriangleAlert}
        iconTone="warning"
        highlight="warning"
        title={t('header.bell_count', { count: alerts }, `Upozornění k řešení: ${alerts}`)}
      />
    </ListRows>
  );
}
