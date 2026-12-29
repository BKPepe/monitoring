import * as React from 'react';
import { Link } from 'react-router';
import { ChevronRight, Search } from 'lucide-react';
import { DayStrip, DayStripLegend } from '@/components/day-strip';
import { MonitorTypeIcon } from '@/components/monitor-type-icon';
import { uptimeTone } from '@/components/stat-block';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/panel';
import { Pill } from '@/components/ui/pill';
import { EmptyState, ErrorState, LoadingState, Skeleton } from '@/components/ui/states';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useLanguage } from '@/context/language-context';
import type { DayUptime } from '@/data/model';
import { formatDuration } from '@/lib/metric-format';
import { atServerText } from '@/lib/monitor-server';
import { monitorTypeLabel } from '@/lib/monitor-type';
import {
  EVERY_SERVICE,
  filterServices,
  sortServices,
  type ServiceFilter,
  type ServiceRow,
  type ServiceSort,
} from '@/lib/service-rows';
import { statusLabel, statusMeta, type StatusKey } from '@/lib/status';
import { useMediaQuery } from '@/lib/use-media-query';
import { cn, formatMs, formatPercent } from '@/lib/utils';
import { coverageStart, formatCoverageDay } from '@/lib/window-coverage';

/** What a row draws beyond the monitor itself. Undefined is still on its way. */
interface ServiceHistory {
  /** Null when the request failed, empty when nothing was measured yet. */
  days: DayUptime[] | null | undefined;
  /** Null when nobody knows, for whichever of the two reasons. */
  uptime: number | null | undefined;
  /** "22. 12." when the data starts inside the 30 days. */
  since: string | null;
}

/** The states in the order the filter offers them, worst first. */
const STATES: readonly StatusKey[] = ['down', 'unknown_stale', 'warning', 'up', 'maintenance', 'paused', 'unknown_new'];

const selectCls =
  'bg-secondary/60 border-input hover:border-border-strong focus-visible:border-ring h-9 cursor-pointer rounded-md border px-2 text-sm max-sm:min-w-36 max-sm:flex-1 max-sm:text-base pointer-coarse:h-11 max-sm:h-11';

/**
 * Every watched service with its state, its last 30 days, the availability
 * and the last response, the troubled ones first. A table where there is
 * room for it, a card per service where there is not.
 */
export function ServiceList({
  rows,
  loading,
  error,
  onReload,
  daily,
  windows,
  filter,
  onFilter,
  footer,
}: {
  rows: readonly ServiceRow[];
  loading: boolean;
  /** Why the last request for the list failed. The rows may still be the older ones. */
  error: string | null;
  onReload: () => void;
  daily: { rows: Record<number, DayUptime[]>; error: string | null; loaded: boolean; retry: () => void };
  windows: {
    answer: { windows: Record<string, { d30: number | null; since?: string | null }>; start: string | null } | null;
    failed: boolean;
    retry: () => void;
  };
  filter: ServiceFilter;
  onFilter: (filter: ServiceFilter) => void;
  /** The way out beside the legend. */
  footer: React.ReactNode;
}) {
  const { t, lang } = useLanguage();
  const [sort, setSort] = React.useState<ServiceSort>('state');
  // The table needs some 900 px and the menu takes 240 of the window.
  const wide = useMediaQuery('(min-width: 1280px)');
  const title = t('overview.services', 'Sledované služby');
  const known = !loading && !(error !== null && rows.length === 0);

  const uptimeOf = (id: number) => windows.answer?.windows[id]?.d30 ?? null;
  const shown = sortServices(
    filterServices(rows, filter, (row) => serviceKind(row, t)),
    sort,
    uptimeOf
  );
  const count = (state: ServiceFilter['state']) =>
    rows.filter((row) => (state === 'attention' ? row.problem !== null : row.key === state)).length;
  // Only the states that are there, and the chosen one even when its last service has left it.
  const offered = (['attention', ...STATES] as const).filter((state) => state === filter.state || count(state) > 0);

  const historyOf = ({ monitor }: ServiceRow): ServiceHistory => {
    const window = windows.answer?.windows[monitor.id];
    const since = coverageStart(window?.since, windows.answer?.start);
    return {
      days: daily.rows[monitor.id] ?? (daily.loaded ? [] : daily.error !== null ? null : undefined),
      uptime: windows.answer === null && !windows.failed ? undefined : (window?.d30 ?? null),
      since: since === null ? null : formatCoverageDay(since, lang),
    };
  };

  return (
    <Panel
      title={title}
      count={known ? (shown.length === rows.length ? rows.length : `${shown.length} / ${rows.length}`) : undefined}
      padding="none"
      action={
        <div className="flex w-full flex-wrap gap-2 sm:w-auto">
          <div className="relative w-full sm:w-52">
            <Search
              aria-hidden="true"
              className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2"
            />
            <Input
              type="search"
              value={filter.query}
              onChange={(e) => onFilter({ ...filter, query: e.target.value })}
              placeholder={t('overview.search', 'Hledat službu…')}
              aria-label={t('overview.search', 'Hledat službu…')}
              className="pl-8 pointer-coarse:h-11"
            />
          </div>
          <select
            aria-label={t('common.status', 'Stav')}
            value={filter.state}
            onChange={(e) => onFilter({ ...filter, state: e.target.value as ServiceFilter['state'] })}
            className={selectCls}
          >
            <option value="all">{t('overview.all_states', 'Všechny stavy')}</option>
            {offered.map((state) => (
              <option key={state} value={state}>
                {state === 'attention' ? t('overview.attention', 'K řešení') : statusLabel(state, t)} ({count(state)})
              </option>
            ))}
          </select>
          <select
            aria-label={t('overview.sort', 'Řazení')}
            value={sort}
            onChange={(e) => setSort(e.target.value as ServiceSort)}
            className={selectCls}
          >
            <option value="state">{t('overview.sort_state', 'Dle stavu')}</option>
            <option value="name">{t('overview.sort_name', 'Dle názvu')}</option>
            <option value="uptime">{t('overview.sort_uptime', 'Dle dostupnosti')}</option>
            <option value="response">{t('overview.sort_response', 'Dle odezvy')}</option>
          </select>
        </div>
      }
    >
      {error !== null && rows.length === 0 ? (
        <ErrorState message={error} onRetry={onReload} className="mx-5 mb-5" />
      ) : loading ? (
        <LoadingState label={t('dashboard.loading_monitors', 'Načítám monitory…')} />
      ) : (
        <>
          <div className="mx-5 mb-3 space-y-2 empty:hidden">
            {/* A failed minute refresh keeps the last good list and says it is old. */}
            {error !== null && (
              <ErrorState
                tone="warning"
                message={`${t('dashboard.refresh_failed', 'Obnovení selhalo, data mohou být zastaralá')} — ${error}`}
                onRetry={onReload}
              />
            )}
            <HistoryFault daily={daily} windows={windows} />
          </div>
          {/* Said aloud when the filter or the search changes the list. */}
          <p role="status" className="sr-only">
            {t(
              'dashboard.showing',
              { shown: shown.length, total: rows.length },
              `Zobrazeno ${shown.length} z ${rows.length} monitorovaných služeb`
            )}
          </p>
          {shown.length === 0 ? (
            <EmptyState
              title={t('overview.no_match', 'Žádná služba neodpovídá filtru.')}
              action={
                <Button size="sm" variant="outline" onClick={() => onFilter(EVERY_SERVICE)}>
                  {t('overview.show_everything', 'Zobrazit všechny služby')}
                </Button>
              }
            />
          ) : wide ? (
            <ServiceTable rows={shown} label={title} historyOf={historyOf} />
          ) : (
            <ul aria-label={title} className="grid grid-cols-1 gap-2 px-4 sm:grid-cols-2">
              {shown.map((row) => (
                <ServiceCard key={row.monitor.id} row={row} history={historyOf(row)} />
              ))}
            </ul>
          )}
        </>
      )}
      <div className="mt-4 flex flex-wrap items-center justify-between gap-x-6 gap-y-3 border-t border-border px-5 py-3">
        {known && <DayStripLegend />}
        {footer}
      </div>
    </Panel>
  );
}

type Translate = ReturnType<typeof useLanguage>['t'];

/**
 * The kind of the service, with its device when that says more. The server it
 * runs on goes before the kind, for a narrow column cuts the end.
 */
function serviceKind({ monitor: { type, name, assetName, server } }: ServiceRow, t: Translate): string {
  const kind = monitorTypeLabel(type, t);
  if (server) return `${atServerText(server, t)} · ${kind}`;
  return assetName && assetName !== name ? `${kind} · ${assetName}` : kind;
}

/**
 * One line when the 30 days did not arrive. The states and the responses come
 * from another request and stay valid, so it is a warning and not an error,
 * and it says which half is missing.
 */
function HistoryFault({
  daily,
  windows,
}: {
  daily: { error: string | null; loaded: boolean; retry: () => void };
  windows: { answer: unknown; failed: boolean; retry: () => void };
}) {
  const { t } = useLanguage();
  const strips = daily.error !== null;
  if (!strips && !windows.failed) return null;
  const old = (!strips || daily.loaded) && (!windows.failed || windows.answer !== null);
  return (
    <ErrorState
      tone="warning"
      message={
        old
          ? t('overview.history_old', 'Historii se nepodařilo obnovit, posledních 30 dní nemusí být aktuální.')
          : t('overview.history_failed', 'Historii se nepodařilo načíst. Stav a odezva v seznamu platí.')
      }
      onRetry={() => {
        if (strips) daily.retry();
        if (windows.failed) windows.retry();
      }}
    />
  );
}

/**
 * The state pill, and under it how long it lasts and what else is wrong. The
 * server's findings are whole sentences and a failing machine has several, so
 * the row tells the worst one and counts the rest. The device page has them all.
 */
function ServiceState({ row, className }: { row: ServiceRow; className?: string }) {
  const { t, lang } = useLanguage();
  const [worst, ...rest] = row.findings;
  const secs = row.monitor.sinceStatusChangeSeconds;
  const lasting = ['down', 'warning', 'unknown_stale'].includes(row.key) && secs != null;
  return (
    <div className={cn('flex flex-wrap items-center gap-x-2 gap-y-1', className)}>
      <Pill tone={row.tone} dot className={cn(statusMeta(row.key).dashed && 'border-dashed')}>
        {statusLabel(row.key, t)}
      </Pill>
      {lasting && <span className="text-muted-foreground text-xs tabular-nums">{formatDuration(secs, lang)}</span>}
      {worst && (
        <span
          className={cn(
            'flex items-end gap-1.5 text-xs font-medium xl:max-w-44 min-[90rem]:max-w-64',
            worst.severity === 'down' ? 'text-down' : 'text-warning'
          )}
        >
          <span className="line-clamp-2 min-w-0 break-words" title={worst.text}>
            {worst.text}
          </span>
          {rest.length > 0 && (
            <span className="shrink-0 tabular-nums" title={rest.map((finding) => finding.text).join('\n')}>
              <span aria-hidden="true">+{rest.length}</span>
              <span className="sr-only">
                {t('overview.more_findings', { n: rest.length }, `a další (${rest.length})`)}
              </span>
            </span>
          )}
        </span>
      )}
    </div>
  );
}

function HistoryStrip({ row, history, size }: { row: ServiceRow; history: ServiceHistory; size: 'sm' | 'fluid' }) {
  const { t } = useLanguage();
  const { name } = row.monitor;
  if (history.days === undefined) return <Skeleton className={cn('h-6', size === 'sm' && 'w-[297px]')} />;
  // The warning above the list says why. "No history yet" would be a claim about the service.
  if (history.days === null) return <p className="text-muted-foreground text-xs">—</p>;
  if (history.days.length === 0) {
    return <p className="text-muted-foreground text-xs">{t('overview.no_history', 'Zatím bez historie')}</p>;
  }
  return (
    <DayStrip
      days={history.days}
      size={size}
      detail="caption"
      label={t('reports.strip_label', { name }, `Dostupnost ${name} po dnech`)}
    />
  );
}

function Uptime({ history }: { history: ServiceHistory }) {
  const { t, lang } = useLanguage();
  if (history.uptime === undefined) return <Skeleton className="ml-auto w-14" />;
  const tone = uptimeTone(history.uptime);
  return (
    <>
      {/* Never rounded up to 100: a month with an outage in it is not "100 %". */}
      <span className={cn('figure', tone === 'down' && 'text-down', tone === 'warning' && 'text-warning')}>
        {formatPercent(history.uptime, 2, lang)}
      </span>
      {history.uptime !== null && history.since !== null && (
        <span className="text-muted-foreground block text-2xs">
          {t('overview.since', { date: history.since }, `od ${history.since}`)}
        </span>
      )}
    </>
  );
}

function ServiceTable({
  rows,
  label,
  historyOf,
}: {
  rows: readonly ServiceRow[];
  label: string;
  historyOf: (row: ServiceRow) => ServiceHistory;
}) {
  const { t, lang } = useLanguage();
  return (
    <Table aria-label={label}>
      <TableHeader>
        <TableRow>
          <TableHead className="pl-5">{t('overview.col_service', 'Služba')}</TableHead>
          <TableHead>{t('common.status', 'Stav')}</TableHead>
          <TableHead className="print:hidden">{t('public.range_30d', 'Posledních 30 dní')}</TableHead>
          <TableHead className="text-right">{t('avail.title', 'Dostupnost')}</TableHead>
          <TableHead className="text-right">{t('common.response', 'Odezva')}</TableHead>
          <TableHead className="w-10 pr-5 print:hidden">
            <span className="sr-only">{t('overview.detail', 'Detail')}</span>
          </TableHead>
        </TableRow>
      </TableHeader>
      <TableBody>
        {rows.map((row) => {
          const { monitor } = row;
          const history = historyOf(row);
          const to = `/infrastructure/${monitor.id}`;
          return (
            <TableRow key={monitor.id} data-service={monitor.id}>
              <TableCell className="pl-5">
                <div className="flex items-center gap-3">
                  <TypeTile type={monitor.type} />
                  {/* At 1280 px the six columns just fit, wider windows give the room to the name. */}
                  <div className="max-w-52 min-w-0 leading-tight min-[90rem]:max-w-72">
                    <Link
                      to={to}
                      title={monitor.name}
                      className="focus-visible:ring-ring block truncate rounded-sm font-medium hover:underline focus-visible:ring-2 focus-visible:outline-none"
                    >
                      {monitor.name}
                    </Link>
                    <p className="text-muted-foreground truncate text-xs" title={serviceKind(row, t)}>
                      {serviceKind(row, t)}
                    </p>
                  </div>
                </div>
              </TableCell>
              <TableCell>
                <ServiceState row={row} />
              </TableCell>
              {/* The day's caption hangs under the strip, so the strip itself stays in the row's middle. */}
              <TableCell className="py-0 print:hidden">
                <div className={cn(Boolean(history.days?.length) && 'pt-4.5')}>
                  <HistoryStrip row={row} history={history} size="sm" />
                </div>
              </TableCell>
              <TableCell className="text-right whitespace-nowrap">
                <Uptime history={history} />
              </TableCell>
              <TableCell className="figure text-right whitespace-nowrap">
                {formatMs(monitor.responseMs, lang)}
              </TableCell>
              <TableCell className="pr-5 print:hidden">
                {/* The name is the link. This one is the same way for a mouse, so nobody tabs or hears it twice. */}
                <Link
                  to={to}
                  tabIndex={-1}
                  aria-hidden="true"
                  className="text-muted-foreground hover:text-foreground block"
                >
                  <ChevronRight className="size-4" />
                </Link>
              </TableCell>
            </TableRow>
          );
        })}
      </TableBody>
    </Table>
  );
}

/**
 * One service on a phone or a tablet. The strip stays outside the link: its
 * days are tapped one by one, and a tap inside a link would leave the page.
 */
function ServiceCard({ row, history }: { row: ServiceRow; history: ServiceHistory }) {
  const { t, lang } = useLanguage();
  const { monitor } = row;
  return (
    <li
      data-service={monitor.id}
      className="bg-inset flex flex-col gap-2 rounded-lg border border-border p-3 print:break-inside-avoid"
    >
      <Link
        to={`/infrastructure/${monitor.id}`}
        className="focus-visible:ring-ring flex min-h-11 items-start gap-3 rounded-sm focus-visible:ring-2 focus-visible:outline-none"
      >
        <TypeTile type={monitor.type} label={monitorTypeLabel(monitor.type, t)} />
        <div className="min-w-0 flex-1">
          {/* The name wraps: cut off, it would not say which service this is. */}
          <p className="text-sm leading-tight font-semibold break-words">{monitor.name}</p>
          {monitor.server && (
            <p className="text-muted-foreground mt-0.5 text-xs break-words">{atServerText(monitor.server, t)}</p>
          )}
          <ServiceState row={row} className="mt-1.5" />
        </div>
        <ChevronRight aria-hidden="true" className="text-muted-foreground mt-0.5 size-4 shrink-0" />
      </Link>
      <div className="mt-auto">
        <HistoryStrip row={row} history={history} size="fluid" />
        <dl className="mt-1 flex justify-between gap-4 text-sm">
          <div>
            <dt className="micro-label">{t('avail.title', 'Dostupnost')}</dt>
            <dd>
              <Uptime history={history} />
            </dd>
          </div>
          <div className="text-right">
            <dt className="micro-label">{t('common.response', 'Odezva')}</dt>
            <dd className="figure">{formatMs(monitor.responseMs, lang)}</dd>
          </div>
        </dl>
      </div>
    </li>
  );
}

/**
 * The kind of a service is a category, not a verdict: one neutral tile for
 * all. `label` says the kind where no text beside the tile does.
 */
function TypeTile({ type, label }: { type: string; label?: string }) {
  return (
    <span className="bg-card grid size-8 shrink-0 place-items-center rounded-lg border border-border">
      <MonitorTypeIcon type={type} label={label} />
    </span>
  );
}
