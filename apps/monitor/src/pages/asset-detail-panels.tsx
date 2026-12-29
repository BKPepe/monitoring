import * as React from 'react';
import { Link } from 'react-router';
import { ChevronDown, ChevronRight, Cpu, Gauge, Globe, HardDrive, Users, Wifi } from 'lucide-react';
import type { MonitorServer } from '@/api/app-api';
import type { ChartData, MetricPoint, StorageDisk, WifiRadio } from '@/api/types';
import { MetricChart } from '@/components/charts/metric-chart';
import { displayData, formatChartTime, summarizeSeries } from '@/components/charts/chart-style';
import { HealthBreakdown, HealthRing } from '@/components/health-ring';
import { HealthDeductions } from '@/components/health-deductions';
import { RangeMeter } from '@/components/meter';
import { MonitorTypeIcon } from '@/components/monitor-type-icon';
import { ServerLine } from '@/components/on-server';
import { StatBlock, StatRow } from '@/components/stat-block';
import { Panel } from '@/components/ui/panel';
import { Pill, type PillTone } from '@/components/ui/pill';
import { ErrorState, Skeleton } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { diskVerdict, fullTone, isImage, tempLabel, tempTone } from '@/lib/disk-health';
import type { ScoredHealth } from '@/lib/health';
import { formatDuration, formatNumber } from '@/lib/metric-format';
import { rateChannelBusy } from '@/lib/signal-quality';
import { signalLevelLabel } from '@/lib/signal-texts';
import { statusLabel, statusMeta, type StatusKey } from '@/lib/status';
import { wanLinkState } from '@/lib/wan-link';
import { bandLabel, radioGenerationLabel } from '@/lib/wifi-profile';
import { cn } from '@/lib/utils';
import { tapArea } from '@/components/ui/button';
import { serverStamp, stampText } from '@/lib/public-time';
import type { MaintenanceState } from '@/lib/maintenance';

/**
 * The NetPulse "Device detail" pieces of the asset page: the header card, the
 * performance, latency and WAN panels, the Wi-Fi radios, the clients summary
 * and the storage summary. Each reads what the page already loaded (the
 * monitor row, its last report, the chart batch, monitor_insights) - nothing
 * here fetches, and nothing guesses: a value the device did not report is a
 * dash or the panel stays away.
 */

type T = ReturnType<typeof useLanguage>['t'];

const PILL: Record<ReturnType<typeof statusMeta>['variant'], PillTone> = {
  up: 'up',
  warning: 'warning',
  down: 'down',
  info: 'info',
  paused: 'paused',
  neutral: 'neutral',
};

const num = (value: unknown): number | null => (typeof value === 'number' && Number.isFinite(value) ? value : null);

/** monitor_insights' health: loading, failed (the request), or the answer (whose `health` may be null). */
export type AssetHealthState =
  { status: 'loading' } | { status: 'failed' } | { status: 'ok'; health: ScoredHealth | null | undefined };

// ------------------------------------------------------------------ header

const crumbLink =
  'focus-visible:ring-ring hover:text-foreground rounded-sm font-medium focus-visible:ring-2 focus-visible:outline-none';

/**
 * The header card (NetPulse device header): where the device sits, what it
 * is, its state in words, its actions, and the health ring with what the
 * score is made of and what took points off.
 *
 * The card itself is never toned: the state is the pill's job, and a toned
 * card would colour every figure inside it (C-1: colour only on a breach).
 */
export function AssetHeaderPanel({
  name,
  kind,
  subtitle,
  breadcrumb,
  server,
  now,
  statusKey,
  maintenance,
  maintenanceStart,
  maintenanceEnd,
  archived,
  health,
  actions,
}: {
  name: string;
  kind: string;
  subtitle: string;
  /** Between "Infrastruktura" and the name. One with an address is a link. */
  breadcrumb: { label: string; to?: string }[];
  /** The server a service runs on, null when it runs on none or the user may not see it. */
  server: MonitorServer | null;
  now: number;
  statusKey: StatusKey;
  maintenance: MaintenanceState;
  /** When a scheduled window begins, as the server sent it. */
  maintenanceStart: string | null;
  /** When the window ends by itself, null when somebody has to end it. */
  maintenanceEnd: string | null;
  archived: boolean;
  health: AssetHealthState;
  /** The desktop buttons and the phone's overflow menu. */
  actions: React.ReactNode;
}) {
  const { t, lang } = useLanguage();
  const stamp = (at: Date | null) => at && stampText(at, now, lang);
  const begins = stamp(serverStamp(maintenanceStart));
  const ends = stamp(serverStamp(maintenanceEnd));
  const meta = statusMeta(statusKey);
  const scored = health.status === 'ok' ? health.health : null;
  const [scoreOpen, setScoreOpen] = React.useState(false);
  const scoreId = React.useId();
  const showBreakdown = scored != null && scored.score != null;
  const deductions = (scored?.deductions ?? []).filter((d) => Number.isFinite(d.points) && d.points > 0);
  const worst = deductions[0] ?? null;
  // HeaderRing draws nothing for an unscored or paused monitor.
  const ringShown = !(health.status === 'ok' && (health.health === undefined || health.health?.paused));
  const ring = <HeaderRing health={health} name={name} />;

  return (
    <Panel className="relative" bodyClassName="flex flex-col gap-4">
      {/* The breadcrumb and the actions share a row from sm. On a phone the
          breadcrumb goes (the shell's title and the h1 name the device
          already - it read three times) and the actions keep the card's
          corner: a row of their own pushed the tabs down. One actions element
          either way (`contents` below sm), so no dialog is mounted twice. */}
      <div className="contents sm:flex sm:flex-wrap sm:items-center sm:justify-between sm:gap-2">
        <nav
          aria-label={t('asset.breadcrumb', 'Umístění')}
          className="text-muted-foreground hidden min-w-0 text-2xs sm:block"
        >
          <ol className="flex flex-wrap items-center gap-1.5">
            <li>
              <Link to="/infrastructure" className={crumbLink}>
                {t('nav.infrastructure', 'Infrastruktura')}
              </Link>
            </li>
            {breadcrumb
              .filter(({ label }) => label !== 'Infrastructure' && label !== 'Infrastruktura')
              .map(({ label, to }) => (
                <li key={label} className="flex items-center gap-1.5">
                  <span aria-hidden="true">/</span>
                  {to ? (
                    <Link to={to} className={crumbLink}>
                      {label}
                    </Link>
                  ) : (
                    label
                  )}
                </li>
              ))}
            <li className="text-foreground flex items-center gap-1.5 font-medium" aria-current="page">
              <span aria-hidden="true" className="text-muted-foreground font-normal">
                /
              </span>
              {name}
            </li>
          </ol>
        </nav>
        <div className="absolute top-5 right-5 sm:static">{actions}</div>
      </div>

      <div className="flex items-center gap-4 pr-12 sm:pr-0">
        {/* By type, from the one shared map (V-17). */}
        <span className="bg-inset grid size-12 shrink-0 place-items-center rounded-xl border border-border sm:size-14">
          <MonitorTypeIcon type={kind} className="text-foreground size-6" />
        </span>
        <div className="min-w-0 flex-1">
          <h1 className="text-xl font-semibold tracking-tight break-words sm:text-2xl">{name}</h1>
          <p className="text-muted-foreground mt-0.5 text-sm break-words">{subtitle}</p>
          {server && <ServerLine server={server} now={now} className="mt-1" />}
          <div className="mt-2 flex flex-wrap items-center gap-2">
            {/* One status vocabulary (C-11): "Agent mlčí" and "Čeká na data" are two states.
                An archived one has none, it only had one when it was put away. */}
            {!archived && (
              <Pill tone={PILL[meta.variant]} dot pulse={statusKey === 'up'}>
                {statusLabel(statusKey, t)}
              </Pill>
            )}
            {/* Without an end it would only say the word of the state again. */}
            {maintenance === 'active' && (ends || statusKey !== 'maintenance') && (
              <Pill tone="info">
                {ends
                  ? t('asset.maintenance_until', { to: ends }, `Údržba do ${ends}`)
                  : t('common.maintenance', 'Údržba')}
              </Pill>
            )}
            {maintenance === 'scheduled' && (
              <Pill tone="neutral">
                {begins
                  ? t('asset.maintenance_scheduled', { from: begins }, `Údržba od ${begins}`)
                  : t('asset.maintenance_scheduled_bare', 'Naplánovaná údržba')}
              </Pill>
            )}
            {archived && <Pill tone="neutral">{t('asset.archived_pill', 'Archivováno')}</Pill>}
          </div>
        </div>
        {/* The score beside the name from sm: a small ring with its grade.
            The big ring under the name filled the first screen of a phone and
            put the first measured tile 750 px down on a desktop. */}
        {ringShown && <div className="hidden shrink-0 sm:block">{ring}</div>}
      </div>

      {/* While the score loads, its place is held at the size it will have
          (PA-R3): the summary line below lg, the two columns from lg. */}
      {health.status === 'loading' && (
        <div aria-hidden="true" className="border-border border-t pt-4">
          <Skeleton className="h-11 w-full lg:hidden" />
          <div className="hidden gap-8 lg:grid lg:grid-cols-2">
            <Skeleton className="h-24 w-full" />
            <Skeleton className="h-24 w-full" />
          </div>
        </div>
      )}
      {/* No breakdown to show (failed, no data): on a phone the ring or its
          error still says so, under the name. */}
      {health.status !== 'loading' && !showBreakdown && ringShown && <div className="sm:hidden">{ring}</div>}
      {/* What the score is made of and what took points off (owner decision:
          the breakdown with the score). Always open from lg; below lg one line
          says how many deductions and the worst, and the rest folds - it was
          a screen of bars before the first tile. Folded, it stays in the
          document. Two columns from lg, split by a rule: side by side without
          one, the first deduction read as part of the last bar (V-19). */}
      {showBreakdown && (
        <div className="border-border flex flex-col gap-3 border-t pt-4">
          {/* Phone: ring and toggle on one line, the summary under them at
              full width (squeezed between them it took four lines). */}
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1 lg:hidden">
            <div className="shrink-0 sm:hidden">{ring}</div>
            <p className="text-muted-foreground order-last min-w-0 basis-full text-xs sm:order-none sm:flex-1 sm:basis-auto">
              {worst
                ? t(
                    'asset.score_summary',
                    { count: deductions.length, worst: worst.label ?? worst.kind },
                    `Co ubírá body: ${deductions.length} · ${worst.label ?? worst.kind}`
                  )
                : t('asset.score_summary_none', 'Nic body neubírá.')}
            </p>
            <button
              type="button"
              aria-expanded={scoreOpen}
              aria-controls={scoreId}
              onClick={() => setScoreOpen((v) => !v)}
              className="text-muted-foreground hover:text-foreground focus-visible:ring-ring ml-auto inline-flex min-h-11 shrink-0 items-center gap-1 rounded-md px-2 text-xs font-medium focus-visible:ring-2 focus-visible:outline-none"
            >
              {scoreOpen ? t('common.hide', 'Skrýt') : t('common.details', 'Podrobnosti')}
              <ChevronDown
                aria-hidden="true"
                className={cn('size-4 transition-transform', scoreOpen && 'rotate-180')}
              />
            </button>
          </div>
          <div id={scoreId} className={cn('gap-4 lg:grid lg:grid-cols-2 lg:gap-8', scoreOpen ? 'grid' : 'hidden')}>
            <HealthBreakdown components={scored.components} />
            <div className="lg:border-border min-w-0 lg:border-l lg:pl-8">
              {/* All of them: the line above says how many there are. */}
              <HealthDeductions deductions={deductions} limit={deductions.length} />
            </div>
          </div>
        </div>
      )}
    </Panel>
  );
}

function HeaderRing({ health, name }: { health: AssetHealthState; name: string }) {
  const { t } = useLanguage();
  if (health.status === 'loading') {
    return (
      <div aria-busy="true" className="flex items-center gap-2">
        <Skeleton className="size-11 rounded-full" />
        <span className="sr-only">{t('dashboard.health_loading', 'Počítám skóre zdraví…')}</span>
      </div>
    );
  }
  // An older server that does not send the score: no ring, nothing claimed.
  if (health.status === 'ok' && health.health === undefined) return null;
  // A paused monitor is not scored: the state pill says why, a "—" ring would
  // claim the server lacked data (CORR-1).
  if (health.status === 'ok' && health.health?.paused) return null;
  // A failed request, or a server that could not compute it: said, never a "—" ring.
  if (health.status === 'failed' || !health.health) {
    return (
      <ErrorState
        size="inline"
        className="max-w-40 text-center"
        message={t('asset.health_failed', 'Skóre zdraví se nepodařilo zjistit.')}
      />
    );
  }
  return (
    <HealthRing
      score={health.health.score}
      grade={health.health.grade}
      size="sm"
      // The grade beside the small ring: 'sm' leaves it out by default.
      showGrade
      className="flex-row"
      caption={t('common.health_of', { name }, `Zdraví: ${name}`)}
    />
  );
}

// ------------------------------------------------------------- performance

/** Peak, when it was, the average and the jitter of the measured points - nulls are not samples. */
export function seriesFacts(points: readonly MetricPoint[]) {
  const s = summarizeSeries([...points]);
  let peakAt: number | null = null;
  let prev: number | null = null;
  let jumps = 0;
  let jumpSum = 0;
  for (const p of points) {
    if (p.v == null || !Number.isFinite(p.v)) {
      // A gap breaks the chain: the step across it is not one measurement to the next.
      prev = null;
      continue;
    }
    if (s.max != null && p.v === s.max && peakAt === null) peakAt = p.t;
    if (prev != null) {
      jumps += 1;
      jumpSum += Math.abs(p.v - prev);
    }
    prev = p.v;
  }
  return { ...s, peakAt, jitter: jumps > 0 ? jumpSum / jumps : null };
}

/** The performance rows (NetPulse "Performance"): the chart, and the peak and the average of the window. */
const PERF_IDS = ['cpu', 'ram', 'temperature_c'] as const;

export function pickPerformance(cards: readonly ChartData[]): ChartData[] {
  return PERF_IDS.map((id) => cards.find((c) => c.id === id)).filter((c): c is ChartData => c != null);
}

export function PerformancePanel({
  charts,
  metricHref,
  className,
}: {
  charts: ChartData[];
  metricHref: (id: string) => string;
  className?: string;
}) {
  const { t, lang } = useLanguage();
  const locale = lang === 'en' ? 'en-GB' : 'cs-CZ';
  if (charts.length === 0) return null;
  return (
    <Panel title={t('asset.perf_title', 'Výkon')} icon={Cpu} className={className} bodyClassName="flex flex-col gap-5">
      {charts.map((raw) => {
        const chart = displayData(raw);
        const s = chart.series[0];
        const facts = seriesFacts(s?.points ?? []);
        const unit = s?.unit ?? '';
        return (
          <div
            key={chart.id}
            className="grid grid-cols-[minmax(0,1fr)_5.5rem] items-center gap-x-4 sm:grid-cols-[minmax(0,1fr)_7rem]"
          >
            <div className="min-w-0">
              {/* The row's name leads to the metric detail; the plot itself
                  belongs to the chart's own drag and tooltip. */}
              <Link
                to={metricHref(chart.id)}
                className="micro-label focus-visible:ring-ring hover:text-foreground rounded-sm focus-visible:ring-2 focus-visible:outline-none"
              >
                {chart.title}
              </Link>
              <MetricChart data={chart} height={120} legend={false} group="asset-performance" />
            </div>
            <div className="text-right">
              <p className="micro-label">{t('metric.peak_neutral', 'Špička')}</p>
              <p className="figure text-2xl font-semibold">
                {/* One decimal: "29,17 %" claimed a precision a minute average does not have. */}
                {facts.max == null ? '—' : formatNumber(facts.max, lang, 1)}
                {facts.max != null && unit && <span className="text-muted-foreground font-sans text-xs"> {unit}</span>}
              </p>
              {facts.peakAt != null && (
                <p className="text-muted-foreground text-2xs">{formatChartTime(facts.peakAt, locale)}</p>
              )}
              <p className="text-muted-foreground mt-1 text-2xs">
                {t('metric.average', 'Průměr')}{' '}
                <span className="figure text-foreground">
                  {facts.avg == null ? '—' : `${formatNumber(facts.avg, lang, 1)}${unit ? ` ${unit}` : ''}`}
                </span>
              </p>
            </div>
          </div>
        );
      })}
    </Panel>
  );
}

// ------------------------------------------------------------------ latency

/**
 * The latency panel (NetPulse "Latency"): the last measured value in a dial,
 * the trace of the window, and its average, jitter and peak.
 *
 * The dial's arc is the value against the monitor's own latency limit, and
 * only when one is set - without a limit there is no scale, so only the
 * track is drawn. Packet loss is not shown: no agent measures it (SCORE).
 */
export function LatencyPanel({
  chart,
  current,
  limitMs,
  router,
  metricHref,
  className,
}: {
  chart: ChartData | null;
  /** The last check's value in ms; null = not measured. */
  current: number | null;
  /** The latency limit configured on the monitor; null = none. */
  limitMs: number | null;
  /** A router measures the echo over its WAN (to the gateway, or 1.1.1.1), not a check from outside. */
  router: boolean;
  metricHref: (id: string) => string;
  className?: string;
}) {
  const { t, lang } = useLanguage();
  const points = chart?.series[0]?.points ?? [];
  const facts = seriesFacts(points);
  const title = router ? t('rsvc.wan_latency', 'Odezva WAN') : t('common.response', 'Odezva');
  const share = current != null && limitMs != null && limitMs > 0 ? Math.min(1, current / limitMs) : null;
  const breach = current != null && limitMs != null && limitMs > 0 && current >= limitMs;
  const r = 44;
  const length = 2 * Math.PI * r;
  return (
    <Panel title={title} icon={Gauge} className={className} bodyClassName="flex flex-col gap-4">
      <div className="flex flex-col items-center gap-1">
        <div
          role="img"
          aria-label={
            current == null
              ? t('asset.latency_aria_none', { name: title }, `${title}: neměřeno`)
              : t(
                  'asset.latency_aria',
                  { name: title, value: formatNumber(current, lang, 0) },
                  `${title}: ${current} ms`
                )
          }
          className="relative size-32"
        >
          <svg viewBox="0 0 100 100" className="size-full -rotate-90" aria-hidden="true">
            <circle cx="50" cy="50" r={r} fill="none" strokeWidth="7" className="stroke-border-strong" />
            {share != null && share > 0 && (
              <circle
                cx="50"
                cy="50"
                r={r}
                fill="none"
                stroke="currentColor"
                strokeWidth="7"
                strokeLinecap="round"
                strokeDasharray={length}
                strokeDashoffset={length * (1 - share)}
                className={cn('chart-glow', breach ? 'text-down' : 'text-chart-latency')}
              />
            )}
          </svg>
          <div aria-hidden="true" className="absolute inset-0 grid place-items-center">
            <div className="flex flex-col items-center leading-none">
              <span className={cn('figure text-3xl font-semibold', current == null && 'text-muted-foreground')}>
                {current == null ? '—' : formatNumber(current, lang, 0)}
              </span>
              <span className="text-muted-foreground mt-1 text-2xs">ms</span>
            </div>
          </div>
        </div>
        <p className="text-muted-foreground text-2xs">
          {limitMs != null && limitMs > 0
            ? t('asset.latency_limit', { limit: formatNumber(limitMs, lang, 0) }, `limit ${limitMs} ms`)
            : t('asset.latency_last', 'poslední měření')}
        </p>
      </div>
      {chart && points.some((p) => p.v != null) && (
        <div className="min-w-0">
          <Link
            to={metricHref(chart.id)}
            className="micro-label focus-visible:ring-ring hover:text-foreground rounded-sm focus-visible:ring-2 focus-visible:outline-none"
          >
            {chart.title}
          </Link>
          <MetricChart data={chart} height={110} legend={false} group="asset-performance" />
        </div>
      )}
      <StatRow cols={3} className="border-border border-t pt-3">
        <StatBlock
          variant="plain"
          size="xs"
          label={t('metric.average', 'Průměr')}
          value={facts.avg == null ? null : formatNumber(facts.avg, lang, 0)}
          secondary="ms"
        />
        {/* Jitter: the average change from one measurement to the next, gaps excluded. */}
        <StatBlock
          variant="plain"
          size="xs"
          label={
            <span title={t('asset.jitter_title', 'Průměrná změna mezi dvěma po sobě jdoucími měřeními')}>
              {t('asset.jitter', 'Jitter')}
            </span>
          }
          value={facts.jitter == null ? null : formatNumber(facts.jitter, lang, 1)}
          secondary="ms"
        />
        <StatBlock
          variant="plain"
          size="xs"
          label={t('metric.peak_neutral', 'Špička')}
          value={facts.max == null ? null : formatNumber(facts.max, lang, 0)}
          secondary="ms"
        />
      </StatRow>
    </Panel>
  );
}

/** What stands under a panel's title when its figures are not the present ones. */
const lastReport = (old: boolean, t: T) =>
  old ? t('last_known.report', 'Z posledního hlášení, není to živý stav') : undefined;

// ---------------------------------------------------------------------- WAN

/**
 * The router's WAN (NetPulse "WAN network"): the traffic chart of the line
 * (both links stacked when there is an LTE backup) and the facts of the link.
 * No public address or provider: the agent's WAN addresses reach admins only,
 * on the Síť tab, and a provider is nothing the router reports.
 */
export function WanPanel({
  d,
  old,
  chart,
  metricHref,
  className,
}: {
  d: Record<string, any>;
  /** The report is not the present any more (reportIsOld): the state is the last known one. */
  old: boolean;
  chart: ChartData | null;
  metricHref: (id: string) => string;
  className?: string;
}) {
  const { t, lang } = useLanguage();
  const wan = wanLinkState(d);
  const word = wan.ok
    ? t('common.online', 'Online')
    : wan.reason === 'no_internet'
      ? t('asset.wan_no_internet_short', 'Bez internetu')
      : t('common.offline', 'Offline');
  const chip =
    wan.ok === null ? undefined : old ? (
      // A silent router read "WAN Online" in green right under "Výpadek".
      <Pill tone="neutral">{t('last_known.value', { value: word }, `Naposledy: ${word}`)}</Pill>
    ) : wan.ok ? (
      <Pill tone="up" dot>
        {word}
      </Pill>
    ) : (
      <Pill tone={wan.reason === 'no_internet' ? 'warning' : 'down'} dot>
        {word}
      </Pill>
    );
  const uptime = old ? null : num(d.wan_uptime);
  const link = num(d.wan_link_mbit);
  const reconnects = num(d.wan_reconnect_count);
  return (
    <Panel
      title={t('asset.wan_title', 'WAN')}
      hint={lastReport(old, t)}
      icon={Globe}
      chip={chip}
      className={className}
      bodyClassName="flex flex-col gap-4"
    >
      {chart && (
        <div className="min-w-0">
          <Link
            to={metricHref(chart.id === 'net-combined' ? 'net' : chart.id)}
            className="micro-label focus-visible:ring-ring hover:text-foreground rounded-sm focus-visible:ring-2 focus-visible:outline-none"
          >
            {chart.title}
          </Link>
          <MetricChart data={chart} height={190} group="asset-performance" />
        </div>
      )}
      <StatRow cols={4} className={cn(chart && 'border-border border-t pt-3')}>
        <StatBlock
          variant="plain"
          size="xs"
          label={t('net.proto', 'Protokol')}
          value={typeof d.wan_proto === 'string' && d.wan_proto ? d.wan_proto : null}
        />
        <StatBlock
          variant="plain"
          size="xs"
          label={t('net.port_speed', 'Rychlost portu')}
          value={link == null ? null : formatNumber(link, lang, 0)}
          secondary="Mbit/s"
        />
        <StatBlock
          variant="plain"
          size="xs"
          label={t('net.wan_uptime', 'WAN uptime')}
          value={uptime == null || uptime <= 0 ? null : formatDuration(uptime, lang)}
        />
        {/* Until 0.1.7 an uncounted reconnect arrived as 0 (G24): unknown stays a dash. */}
        <StatBlock
          variant="plain"
          size="xs"
          label={t('net.reconnects', 'Reconnecty (od startu)')}
          value={reconnects == null ? null : String(reconnects)}
        />
      </StatRow>
    </Panel>
  );
}

// ---------------------------------------------------------------- Wi-Fi + clients

const radios = (d: Record<string, any>): WifiRadio[] => (Array.isArray(d.wifi_radios) ? d.wifi_radios : []);

/**
 * The radios at a glance (NetPulse "WiFi radios"): band, channel and width,
 * generation, clients and how busy the channel is. No network names - the
 * full list with every reading is on the Síť tab, one click away.
 */
export function WifiSummaryPanel({
  d,
  old,
  onOpen,
  className,
}: {
  d: Record<string, any>;
  old: boolean;
  onOpen: () => void;
  className?: string;
}) {
  const { t, lang } = useLanguage();
  const list = radios(d).filter((r) => r.band);
  if (list.length === 0) return null;
  return (
    <Panel
      title={t('asset.wifi_title', 'Wi-Fi rádia')}
      hint={lastReport(old, t)}
      icon={Wifi}
      count={list.length}
      padding="sm"
      className={className}
      action={
        <button
          type="button"
          onClick={onOpen}
          className={cn(
            'text-link focus-visible:ring-ring inline-flex items-center gap-1 rounded-sm text-xs font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none',
            tapArea
          )}
        >
          {t('common.details', 'Podrobnosti')}
          <ChevronRight aria-hidden="true" className="size-3.5" />
        </button>
      }
    >
      <ul className="flex flex-col gap-2">
        {list.map((r, i) => {
          const busy = num(r.busy_pct);
          const rating = rateChannelBusy(busy);
          const clients = num(r.clients);
          return (
            <li key={`${r.radio ?? r.band}-${i}`} className="bg-inset rounded-lg border border-border p-3">
              <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <Pill tone="info">{bandLabel(r.band, lang)}</Pill>
                <span className="figure text-muted-foreground text-xs">
                  {[
                    num(r.channel) != null
                      ? t('asset.wifi_channel', { n: r.channel as number }, `kanál ${r.channel}`)
                      : null,
                    num(r.width_mhz) != null ? `${r.width_mhz} MHz` : null,
                    radioGenerationLabel(r, t),
                  ]
                    .filter(Boolean)
                    .join(' · ')}
                </span>
                <span className="ml-auto flex items-center gap-1.5 text-xs">
                  <Users aria-hidden="true" className="text-muted-foreground size-3.5" />
                  <span className="figure">{clients == null ? '—' : clients}</span>
                  <span className="sr-only">{t('dashboard.device_clients', 'Wi-Fi klienti')}</span>
                </span>
              </div>
              {busy != null && (
                <div className="mt-2 flex items-center gap-3">
                  <span className="text-muted-foreground w-24 shrink-0 text-2xs">
                    {t('asset.wifi_busy', 'Obsazení kanálu')}
                  </span>
                  <RangeMeter
                    min={0}
                    max={100}
                    value={busy}
                    tone={rating && (rating.level === 'poor' || rating.level === 'fair') ? 'warning' : null}
                    label={t('asset.wifi_busy', 'Obsazení kanálu')}
                    valueText={`${formatNumber(busy, lang, 0)} %`}
                    className="flex-1"
                  />
                  <span className="figure w-20 shrink-0 text-right text-2xs">
                    {formatNumber(busy, lang, 0)} %{rating ? ` · ${signalLevelLabel(t, rating.level)}` : ''}
                  </span>
                </div>
              )}
            </li>
          );
        })}
      </ul>
    </Panel>
  );
}

/**
 * How many devices the router serves (NetPulse "Connected clients"), as
 * counts only: the agents deliberately send no client names or addresses,
 * and this panel says so instead of leaving a list-shaped hole.
 */
export function ClientsPanel({ d, old, className }: { d: Record<string, any>; old: boolean; className?: string }) {
  const { t, lang } = useLanguage();
  const list = radios(d);
  const byBand = (band: string) => {
    const on = list.filter((r) => r.band === band && num(r.clients) != null);
    return on.length === 0 ? null : on.reduce((sum, r) => sum + (r.clients as number), 0);
  };
  const wifi = num(d.wifi_clients_count);
  const leases = num(d.dhcp_leases_count);
  const bands = (['2.4GHz', '5GHz', '6GHz'] as const)
    .map((band) => ({ band, n: byBand(band) }))
    .filter((b) => b.n != null);
  if (wifi == null && leases == null && bands.length === 0) return null;
  return (
    <Panel
      title={t('asset.clients_title', 'Klienti')}
      hint={lastReport(old, t)}
      icon={Users}
      className={className}
      bodyClassName="flex flex-col gap-3"
    >
      <StatRow cols={bands.length + 2 > 4 ? 4 : ((bands.length + 2) as 2 | 3 | 4)}>
        <StatBlock
          variant="plain"
          size="sm"
          label={t('asset.clients_wifi', 'Wi-Fi celkem')}
          value={wifi == null ? null : String(wifi)}
        />
        {bands.map((b) => (
          <StatBlock key={b.band} variant="plain" size="sm" label={bandLabel(b.band, lang)} value={String(b.n)} />
        ))}
        <StatBlock
          variant="plain"
          size="sm"
          label={t('asset.clients_dhcp', 'DHCP výpůjčky')}
          value={leases == null ? null : String(leases)}
        />
      </StatRow>
      <p className="text-muted-foreground text-2xs">
        {t('asset.clients_privacy', 'Jen počty: agent neposílá jména ani adresy zařízení.')}
      </p>
    </Panel>
  );
}

// ------------------------------------------------------------------ storage

const TONE_PILL: Record<'up' | 'warning' | 'down' | 'muted', PillTone> = {
  up: 'up',
  warning: 'warning',
  down: 'down',
  muted: 'neutral',
};

/**
 * The disks at a glance (NetPulse "Storage"): each disk's fullest partition,
 * its temperature and its SMART verdict in one word. The SMART details, the
 * write history and the partitions live on the Úložiště tab.
 */
export function StorageSummaryPanel({
  d,
  old,
  limit,
  onOpen,
  className,
}: {
  d: Record<string, any>;
  old: boolean;
  /** How full a file system may be before the monitor's message, in %. */
  limit: number;
  onOpen: () => void;
  className?: string;
}) {
  const { t, lang } = useLanguage();
  const disks: StorageDisk[] = Array.isArray(d.storage_disks) ? d.storage_disks : [];
  if (disks.length === 0) return null;
  return (
    <Panel
      title={t('asset.tab_storage', 'Úložiště')}
      hint={lastReport(old, t)}
      icon={HardDrive}
      count={disks.length}
      padding="sm"
      className={className}
      action={
        <button
          type="button"
          onClick={onOpen}
          className={cn(
            'text-link focus-visible:ring-ring inline-flex items-center gap-1 rounded-sm text-xs font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none',
            tapArea
          )}
        >
          {t('common.details', 'Podrobnosti')}
          <ChevronRight aria-hidden="true" className="size-3.5" />
        </button>
      }
    >
      <ul className="flex flex-col gap-2">
        {disks.map((disk) => {
          const used = (disk.partitions ?? [])
            .map((p) => (isImage(p.fstype) ? null : num(p.used_pct)))
            .filter((v): v is number => v != null);
          const fullest = used.length > 0 ? Math.max(...used) : null;
          const verdict = diskVerdict(disk);
          const temp = tempTone(disk);
          return (
            <li key={disk.key ?? disk.name} className="bg-inset rounded-lg border border-border p-3">
              <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <span className="figure text-sm font-medium">{disk.name}</span>
                <span className="text-muted-foreground min-w-0 flex-1 truncate text-xs">{disk.model ?? ''}</span>
                <Pill tone={TONE_PILL[verdict.tone]} size="sm">
                  {t('asset.smart_word', 'SMART')} {verdictWord(verdict.tone, t)}
                </Pill>
              </div>
              <div className="mt-2 flex items-center gap-3">
                <RangeMeter
                  min={0}
                  max={100}
                  value={fullest}
                  tone={fullTone(fullest, limit)}
                  label={t('asset.disk_used', 'Zaplnění')}
                  valueText={fullest == null ? '—' : `${formatNumber(fullest, lang, 0)} %`}
                  className="flex-1"
                />
                <span className="figure w-12 shrink-0 text-right text-xs">
                  {fullest == null ? '—' : `${formatNumber(fullest, lang, 0)} %`}
                </span>
                <span
                  className={cn(
                    'figure w-16 shrink-0 text-right text-xs',
                    temp === 'down' ? 'text-down' : temp === 'warning' ? 'text-warning' : 'text-muted-foreground'
                  )}
                >
                  {tempLabel(disk, t)}
                </span>
              </div>
            </li>
          );
        })}
      </ul>
    </Panel>
  );
}

function verdictWord(tone: 'up' | 'warning' | 'down' | 'muted', t: T): string {
  if (tone === 'up') return t('asset.smart_ok_word', 'v pořádku');
  if (tone === 'down') return t('asset.smart_failing_word', 'selhává');
  if (tone === 'warning') return t('asset.smart_check_word', 'ke kontrole');
  return t('common.not_measured', 'neměřeno');
}
