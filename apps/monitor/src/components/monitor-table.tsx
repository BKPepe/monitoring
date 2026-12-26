import * as React from 'react';
import { Link } from 'react-router';
import {
  Gamepad2,
  Globe,
  LayoutList,
  MessageSquare,
  Mic,
  Radar,
  Router as RouterIcon,
  Search,
  Server,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ApiMonitor } from '@/api/app-api';
import { Sparkline } from '@/components/sparkline';
import { StatusWord } from '@/components/status-word';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/panel';
import { EmptyState, ErrorState, LoadingState } from '@/components/ui/states';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useLanguage } from '@/context/language-context';
import { metricSeverity, thresholdFor } from '@/lib/attention';
import { windowFor } from '@/lib/chart-window';
import { formatDuration } from '@/lib/metric-format';
import { nestUnderAgents, processUsage } from '@/lib/monitor-grouping';
import { STATUS_RANK, statusLabel } from '@/lib/status';
import { cn, formatMs, formatPercent, formatRelative } from '@/lib/utils';

type StatusFilter = 'all' | ApiMonitor['status'];

const typeIcon: Record<string, LucideIcon> = {
  web: Globe,
  http: Globe,
  https: Globe,
  teamspeak: Mic,
  minecraft: Gamepad2,
  discord: MessageSquare,
  openwrt: RouterIcon,
  vps: Server,
  port: Server,
  dns: Server,
  agent_service: Radar,
};

/** Six-hour response-time traces for the table, and the window they cover. */
interface LatencySeries {
  points: Record<number, { t: number; v: number | null }[]>;
  window: { from: number; to: number } | null;
}

/**
 * Mini latency trends for the table (mockup: a trend next to the value). One
 * light request per monitor after the list loads, for the first twelve.
 * Without data there is simply no sparkline.
 */
function useLatencySeries(monitors: ApiMonitor[]): LatencySeries {
  const [latencySeries, setLatencySeries] = React.useState<LatencySeries>({ points: {}, window: null });
  // Keyed on the id list, not on the array: with the minute refresh a fresh
  // array would re-fire twelve requests every minute for a six-hour trend.
  const sparklineKey = React.useMemo(
    () =>
      monitors
        .slice(0, 12)
        .map((m) => m.id)
        .join(','),
    [monitors]
  );
  React.useEffect(() => {
    if (sparklineKey === '') return;
    let active = true;
    const targets = sparklineKey.split(',').map((id) => ({ id: Number(id) }));
    Promise.all(
      targets.map((m) =>
        fetch(`/status/api.php?action=metric_series&monitor_id=${m.id}&metric=response_time&period=6h`, {
          credentials: 'include',
        })
          .then((r) => (r.ok ? r.json() : null))
          .then(
            (data) =>
              [
                m.id,
                // Nulls are kept: the sparkline draws a gap where nothing was
                // measured. Filtering them out closed the gap and drew an
                // outage as a smooth line. Timestamps are kept too: the
                // sparkline's x is time, so an outage is as wide as it lasted (C-4).
                Array.isArray(data?.points)
                  ? data.points.map((p: [number, number]) => ({
                      t: p[0] * 1000,
                      v: typeof p[1] === 'number' ? p[1] : null,
                    }))
                  : [],
              ] as const
          )
          .catch(() => [m.id, []] as const)
      )
    ).then((entries) => {
      if (!active) return;
      const map: LatencySeries['points'] = {};
      for (const [id, vals] of entries) map[id] = vals;
      setLatencySeries({ points: map, window: windowFor('6h', Date.now()) });
    });
    return () => {
      active = false;
    };
  }, [sparklineKey]);
  return latencySeries;
}

/**
 * The monitor list with everything the last check measured: a search, a tab
 * per state, and the table below them.
 */
export function MonitorsPanel({
  monitors,
  counts,
  loading,
  error,
}: {
  monitors: ApiMonitor[];
  counts: Record<ApiMonitor['status'], number>;
  loading: boolean;
  /** Why the last request failed. The list may still be the older one. */
  error: string | null;
}) {
  const { t } = useLanguage();
  const [query, setQuery] = React.useState('');
  const [filter, setFilter] = React.useState<StatusFilter>('all');
  const latencySeries = useLatencySeries(monitors);
  // Counts only for a list that arrived: "Vše (0)" before the first answer,
  // or after a failed one, was a zero nobody measured (V-18).
  const listKnown = !loading && !(error && monitors.length === 0);
  const count = (n: number): number | string => (listKnown ? n : '—');

  const visibleMonitors = React.useMemo(() => {
    const needle = query.trim().toLowerCase();
    const matched = monitors.filter((m) => {
      const matchesStatus = filter === 'all' || m.status === filter;
      const matchesQuery =
        !needle ||
        m.name.toLowerCase().includes(needle) ||
        (m.target ?? '').toLowerCase().includes(needle) ||
        (m.type ?? '').toLowerCase().includes(needle);
      return matchesStatus && matchesQuery;
    });
    return [...matched].sort((a, b) => {
      const rank = STATUS_RANK[a.status] - STATUS_RANK[b.status];
      if (rank !== 0) return rank;
      return (b.sinceStatusChangeSeconds ?? 0) - (a.sinceStatusChangeSeconds ?? 0);
    });
  }, [query, filter, monitors]);

  return (
    <Panel
      icon={LayoutList}
      title={t('dashboard.monitors_card_title', 'Sledované monitory a služby')}
      viewAll={{ to: '/infrastructure', label: t('nav.infrastructure', 'Infrastruktura') }}
      action={
        <div className="relative w-full sm:w-56">
          <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
          <Input
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={t('dashboard.search_placeholder', 'Hledat monitory…')}
            aria-label={t('dashboard.search_placeholder', 'Hledat monitory…')}
            className="h-8 pl-8 text-xs"
          />
        </div>
      }
      padding="none"
    >
      <Tabs value={filter} onValueChange={(v) => setFilter(v as StatusFilter)}>
        {/* Six tabs are wider than a phone. The strip scrolls on its own
            instead of stretching the card, which pushed each card's status
            past the screen edge (W1-D3). The wrapper scrolls, not the list,
            so the active tab's underline is not clipped at its border. */}
        <div className="mx-5 overflow-x-auto">
          <TabsList className="mb-0 whitespace-nowrap">
            {(
              [
                ['all', t('common.all', 'Vše'), monitors.length],
                // The same words as the status column (C-11): a tab "Offline"
                // over rows reading "Výpadek" named one state twice.
                ['up', statusLabel('up', t), counts.up],
                ['warning', statusLabel('warning', t), counts.warning],
                ['down', statusLabel('down', t), counts.down],
                ['paused', statusLabel('paused', t), counts.paused],
                // Silent agents had no tab - they were invisible in every filter but "all".
                ['unknown', t('status.unknown', 'Neznámý'), counts.unknown],
              ] as const
            )
              .filter(([key, , n]) => key !== 'unknown' || n > 0 || filter === 'unknown')
              .map(([key, label, n]) => (
                <TabsTrigger key={key} value={key}>
                  {/* "Vše (0)" before the list arrived is a zero nobody measured (V-18). */}
                  {label} ({count(n)})
                </TabsTrigger>
              ))}
          </TabsList>
        </div>

        <TabsContent value={filter} className="mt-0">
          {error && monitors.length === 0 ? (
            <ErrorState message={error} className="m-4" />
          ) : loading ? (
            <LoadingState label={t('dashboard.loading_monitors', 'Načítám monitory…')} />
          ) : (
            <>
              {/* A failed minute refresh keeps the last good list on screen and
                  says it is stale - it used to replace the whole table. */}
              {error && (
                <ErrorState
                  tone="warning"
                  message={`${t('dashboard.refresh_failed', 'Obnovení selhalo, data mohou být zastaralá')} — ${error}`}
                  className="mx-5 mt-3"
                />
              )}
              <MonitorTable rows={visibleMonitors} latencySeries={latencySeries} />
            </>
          )}
        </TabsContent>
      </Tabs>

      {/* No "Zobrazeno 0 z 0" for a list that never arrived (V-18). */}
      {listKnown && (
        <p className="text-muted-foreground border-border border-t px-5 py-3 text-xs">
          {t('dashboard.showing', { shown: visibleMonitors.length, total: monitors.length })}
        </p>
      )}
    </Panel>
  );
}

/** Figures in the table: mono, tabular, and never broken over two lines ("48 / ms"). */
const NUM = 'px-2 font-mono text-xs tabular-nums whitespace-nowrap';

function MonitorTable({ rows, latencySeries }: { rows: ApiMonitor[]; latencySeries: LatencySeries }) {
  const { t, lang } = useLanguage();

  if (rows.length === 0) {
    return <EmptyState title={t('dashboard.no_monitors', 'Žádný monitor neodpovídá filtru.')} />;
  }

  return (
    <>
      {/* Mobile: cards instead of the table - 8 columns cannot be read on a
          390 px screen even with a horizontal scroll. */}
      <div className="flex flex-col gap-2 px-4 pt-3 pb-4 md:hidden">
        {nestUnderAgents(rows).map(({ row: monitor, child }) => {
          const usage = processUsage(monitor, rows);
          return (
            <Link
              key={monitor.id}
              to={`/infrastructure/${monitor.id}`}
              className={cn(
                'focus-visible:ring-ring bg-inset rounded-lg border border-border p-3 transition-colors hover:border-border-strong focus-visible:ring-2 focus-visible:outline-none',
                child && 'ml-5'
              )}
            >
              {/* The status comes first: it is what the card is for, and a
                  long name used to truncate it off a 390 px screen (W1-D3). */}
              <div className="flex min-w-0 items-center gap-2">
                {child && (
                  <span aria-hidden="true" className="text-muted-foreground/60 shrink-0 font-mono text-xs">
                    └
                  </span>
                )}
                <StatusWord monitor={monitor} />
                <span className="min-w-0 truncate text-sm font-semibold">{monitor.name}</span>
              </div>
              <div className="text-muted-foreground mt-1.5 flex flex-wrap gap-x-4 gap-y-0.5 font-mono text-xs tabular-nums">
                <span>{monitor.responseMs != null ? formatMs(monitor.responseMs) : '—'}</span>
                {usage.cpu != null && <span>CPU {formatPercent(usage.cpu, 0, lang)}</span>}
                {usage.ram != null && (
                  <span>
                    RAM{' '}
                    {(monitor.type || '').toLowerCase() === 'agent_service'
                      ? `${usage.ram} MB`
                      : formatPercent(usage.ram, 0, lang)}
                  </span>
                )}
                {monitor.hdd != null && <span>HDD {formatPercent(monitor.hdd, 0, lang)}</span>}
                {monitor.lastCheck && <span>{formatRelative(monitor.lastCheck, lang)}</span>}
              </div>
            </Link>
          );
        })}
      </div>

      {/* No overflow-x-auto here and none on the panel body above: the Table
          primitive brings its own scroll box, focusable and labelled, and
          three boxes inside one another meant the outer two never knew the
          table was wider than the card - only the innermost clipped it. The
          eight columns fit a 1440 card since the monitor column stopped
          taking its full content width. */}
      <div className="hidden md:block">
        <Table aria-label={t('dashboard.monitors_card_title', 'Sledované monitory a služby')}>
          <TableHeader>
            <TableRow>
              <TableHead className="pl-5">{t('dashboard.col_monitor_name', 'Monitor')}</TableHead>
              <TableHead className="px-2">{t('common.status', 'Stav')}</TableHead>
              <TableHead className="px-2">{t('common.response', 'Odezva')}</TableHead>
              <TableHead className="px-2">CPU</TableHead>
              <TableHead className="px-2">RAM</TableHead>
              <TableHead className="px-2">HDD</TableHead>
              {/* Time in the current state - for a down monitor that is the
                  outage, so "Uptime" was the wrong word for half the rows. */}
              <TableHead className="px-2">{t('dashboard.col_in_state', 'Ve stavu')}</TableHead>
              {/* The one header allowed to wrap: two words on two lines cost 40 px
                  of column, which is what pushed the values off the card edge. */}
              <TableHead className="pr-5 pl-2 whitespace-normal">
                {t('common.last_check', 'Poslední kontrola')}
              </TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {nestUnderAgents(rows).map(({ row: monitor, child }) => (
              <TableRow key={monitor.id}>
                <TableCell className={child ? 'pl-10' : 'pl-5'}>
                  <div className="flex items-center gap-2.5">
                    {child && <span className="text-muted-foreground/60 -ml-4 shrink-0 font-mono text-xs">└</span>}
                    {(() => {
                      const tkey = (monitor.type || '').toLowerCase();
                      const Icon = typeIcon[tkey] ?? Server;
                      return (
                        // The kind of a monitor is a category, not a verdict: one
                        // neutral tile for all of them, the word does the telling.
                        <span className="bg-inset text-muted-foreground grid size-8 shrink-0 place-items-center rounded-lg border border-border">
                          <Icon className="size-4" aria-hidden="true" />
                        </span>
                      );
                    })()}
                    <div className="leading-tight min-w-0 max-w-64">
                      <Link
                        to={`/infrastructure/${monitor.id}`}
                        className="block truncate font-medium hover:underline text-foreground"
                        title={monitor.name}
                      >
                        {monitor.name}
                      </Link>
                      <p
                        className="text-muted-foreground text-xs truncate"
                        title={`${monitor.type} · ${monitor.target}`}
                      >
                        {monitor.type} · {monitor.target}
                      </p>
                    </div>
                  </div>
                </TableCell>
                <TableCell className="px-2">
                  {/* Status as coloured text with a dot, not a pill badge. */}
                  <StatusWord monitor={monitor} />
                </TableCell>
                <TableCell className={NUM}>
                  <div className="flex items-center gap-1.5">
                    <span>{formatMs(monitor.responseMs)}</span>
                    {(latencySeries.points[monitor.id]?.length ?? 0) >= 2 && (
                      <Sparkline
                        points={latencySeries.points[monitor.id]}
                        window={latencySeries.window}
                        tone="neutral"
                        unit="ms"
                        className="h-4 w-10 shrink-0"
                      />
                    )}
                  </div>
                </TableCell>
                {(() => {
                  // An agent-side check has no machine CPU/RAM of its own - show
                  // ITS process's consumption from the agent rankings (user request).
                  const usage = processUsage(monitor, rows);
                  const isProc = (monitor.type || '').toLowerCase() === 'agent_service';
                  return (
                    <>
                      <TableCell className={NUM}>
                        <ThresholdValue value={usage.cpu} limit={thresholdFor(monitor, 'cpu')} />
                      </TableCell>
                      <TableCell className={NUM}>
                        {isProc ? (
                          usage.ram != null ? (
                            <span className="text-muted-foreground">{usage.ram} MB</span>
                          ) : (
                            <span className="text-muted-foreground">—</span>
                          )
                        ) : (
                          <ThresholdValue value={usage.ram} limit={thresholdFor(monitor, 'ram')} />
                        )}
                      </TableCell>
                    </>
                  );
                })()}
                <TableCell className={NUM}>
                  <ThresholdValue value={monitor.hdd} limit={thresholdFor(monitor, 'hdd')} />
                </TableCell>
                <TableCell className={cn(NUM, monitor.status === 'down' ? 'text-down' : 'text-muted-foreground')}>
                  {/* Since the last recorded change; the status column says which
                      state, so a down row reads as the outage's length. */}
                  {monitor.sinceStatusChangeSeconds == null
                    ? '—'
                    : formatDuration(monitor.sinceStatusChangeSeconds, lang)}
                </TableCell>
                <TableCell className="text-muted-foreground pr-5 pl-2 font-mono text-xs whitespace-nowrap tabular-nums">
                  {monitor.lastCheck ? formatRelative(monitor.lastCheck, lang) : '—'}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>
    </>
  );
}

function ThresholdValue({ value, limit }: { value: number | null; limit: number }) {
  const { lang } = useLanguage();
  if (value == null) return <span className="text-muted-foreground">—</span>;
  // Coloured against the limit configured on this monitor, not a number
  // invented in this file.
  const severity = metricSeverity(value, limit);
  return (
    <span className={severity === 'down' ? 'text-down font-medium' : severity === 'warning' ? 'text-warning' : ''}>
      {formatPercent(value, 0, lang)}
    </span>
  );
}
