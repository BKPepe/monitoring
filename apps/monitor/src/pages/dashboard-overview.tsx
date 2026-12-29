import * as React from 'react';
import { Link } from 'react-router';
import { Activity, ArrowRight, CircleX, LayoutGrid, Server, Timer, TriangleAlert } from 'lucide-react';
import type { ApiMonitor } from '@/api/app-api';
import { ServiceList } from '@/components/service-list';
import { Sparkline } from '@/components/sparkline';
import { StatBlock, uptimeTone } from '@/components/stat-block';
import { StateRing } from '@/components/state-ring';
import { Button, tapArea } from '@/components/ui/button';
import { LoadingState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { isStateItem, type AttentionItem } from '@/lib/attention';
import type { DashboardView } from '@/lib/dashboard-view';
import { withServerFindings } from '@/lib/findings';
import { statusCounts, verdictSentence } from '@/lib/fleet-verdict';
import { formatDuration, localeFor } from '@/lib/metric-format';
import {
  EVERY_SERVICE,
  fleetDays,
  serviceRows,
  sortServices,
  type ServiceFilter,
  type ServiceRow,
} from '@/lib/service-rows';
import type { SparkSample } from '@/lib/sparkline-segments';
import { cn, formatPercentValue } from '@/lib/utils';
import { useDailyUptime, useServerFindings, useUptimeWindows, type DashboardData } from './dashboard-data';

// Not with the first screen: the summary is what opens, the critical path has a byte budget.
const MonitorsPanel = React.lazy(() =>
  import('@/components/monitor-table').then((m) => ({ default: m.MonitorsPanel }))
);

/**
 * The overview: how many services run, the worst problem, and every service
 * with its last 30 days. The metrics view keeps the top and swaps the list
 * for the table with the values of the last check.
 */
export function DashboardOverview({
  data,
  view,
  onView,
}: {
  data: DashboardData;
  view: 'summary' | 'metrics';
  onView: (view: DashboardView, remember?: boolean) => void;
}) {
  const { t } = useLanguage();
  const { monitors, monitorsLoading, monitorsError, needsAttention, alerts, counts, historyKey, refresh } = data;
  const daily = useDailyUptime(historyKey);
  const windows = useUptimeWindows(historyKey);
  const findings = useServerFindings(alerts, historyKey);
  const [filter, setFilter] = React.useState<ServiceFilter>(EVERY_SERVICE);

  const rows = React.useMemo(
    () => serviceRows(monitors, withServerFindings(needsAttention, findings, monitors)),
    [monitors, needsAttention, findings]
  );
  const traces = React.useMemo(
    () =>
      fleetDays(
        daily.rows,
        monitors.map((m) => m.id)
      ),
    [daily.rows, monitors]
  );
  const troubled = sortServices(
    rows.filter((row) => row.problem),
    'state',
    () => null
  );
  const worst = troubled.at(0);

  const panelsLink = (
    <Button variant="ghost" size="sm" onClick={() => onView('panels')}>
      <LayoutGrid aria-hidden="true" /> {t('overview.panels', 'Vlastní panely')}
    </Button>
  );

  return (
    <>
      <Figures data={data} rows={rows} traces={traces} />

      {worst?.problem && (
        <WorstProblem
          monitor={worst.monitor}
          problem={worst.problem}
          affected={troubled.length}
          onShowAll={() => {
            // The search goes away with it, or the list would show fewer than the button says.
            setFilter({ state: 'attention', query: '' });
            if (view !== 'summary') onView('summary', false);
          }}
        />
      )}

      {view === 'summary' ? (
        <ServiceList
          rows={rows}
          loading={monitorsLoading}
          error={monitorsError}
          onReload={refresh}
          daily={daily}
          windows={windows}
          filter={filter}
          onFilter={setFilter}
          footer={panelsLink}
        />
      ) : (
        <React.Suspense
          fallback={<LoadingState size="page" label={t('dashboard.loading_monitors', 'Načítám monitory…')} />}
        >
          <MonitorsPanel
            monitors={monitors}
            counts={counts}
            loading={monitorsLoading}
            error={monitorsError}
            refreshKey={historyKey}
          />
          <div className="flex justify-end">{panelsLink}</div>
        </React.Suspense>
      )}
    </>
  );
}

/** The three figures everything starts from. Each says "—" when nobody measured it, never a zero. */
function Figures({
  data: { live, liveError, monitorsData, monitorsError, alerts, unverified },
  rows,
  traces,
}: {
  data: DashboardData;
  rows: readonly ServiceRow[];
  traces: { uptime: SparkSample[]; response: SparkSample[] };
}) {
  const { t, lang } = useLanguage();
  const unknown = t('dashboard.kpi_unknown', 'Stav nelze zjistit');
  // A failed refresh leaves the older list: a count from it is a claim about now nobody checked.
  const failed = monitorsError !== null;
  const inState = (key: ServiceRow['key']) => rows.filter((row) => row.key === key).length;
  // An online service with a finding is amber in the list, so it is a warning here too.
  const states = statusCounts(
    rows.map((row) => {
      const key = row.key === 'up' && row.findings.length > 0 ? 'warning' : row.key;
      return { status: key, statusKey: key };
    })
  );
  const noSummary = live === null && liveError !== null;
  const waiting = live === null && liveError === null;
  // Beside the text a trace fits only where a tile is some 300 px wide.
  const trace = 'h-10 w-32 max-xl:hidden';
  // Two tiles share a phone's width. Without its icon the label stays on one line.
  const narrow = 'max-sm:p-3 max-sm:[&_.micro-label>svg]:hidden';

  return (
    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-4">
      <StatBlock
        variant="card"
        className="max-sm:col-span-2 max-sm:p-3"
        icon={Server}
        label={t('overview.online', 'Služby online')}
        value={failed ? null : inState('up')}
        secondary={`/ ${rows.length}`}
        loading={monitorsData === null && !failed}
        tone={!failed && inState('down') > 0 ? 'down' : null}
        hint={failed ? unknown : verdictSentence(states, lang, t, alerts, unverified)}
        // Green all round is a claim about now as well.
        aside={<StateRing counts={failed || unverified ? {} : states} />}
      />
      <StatBlock
        variant="card"
        className={narrow}
        icon={Activity}
        label={t('overview.uptime', 'Dostupnost · 30 dní')}
        value={live?.uptimePercent == null ? null : formatPercentValue(live.uptimePercent, 2, lang)}
        secondary="%"
        loading={waiting}
        tone={uptimeTone(live?.uptimePercent)}
        hint={
          noSummary
            ? unknown
            : live?.uptimePercent == null
              ? t('dashboard.uptime_pending', 'Zatím žádná data za 30 dní')
              : t('overview.uptime_hint', 'Průměr všech služeb')
        }
        // One point at least from top to bottom: 99.9 beside 100 is no cliff.
        aside={<Sparkline points={traces.uptime} tone="neutral" unit="%" minRange={1} className={trace} />}
      />
      <StatBlock
        variant="card"
        className={narrow}
        icon={Timer}
        label={t('dashboard.avg_response', 'Průměrná odezva')}
        value={live?.avgLatencyMs ?? null}
        secondary="ms"
        loading={waiting}
        hint={
          noSummary ? (
            unknown
          ) : live?.avgLatencyMs == null ? (
            t('overview.response_none', 'Za poslední hodinu nic nezměřeno')
          ) : (
            <>
              {t('overview.response_hint', 'Za poslední hodinu')}
              <span className="max-xl:hidden">{t('overview.response_trace', ', křivka za 30 dní')}</span>
            </>
          )
        }
        aside={<Sparkline points={traces.response} tone="neutral" unit="ms" className={trace} />}
      />
    </div>
  );
}

/** The one thing to look at first, with the way to it and to the rest. */
function WorstProblem({
  monitor,
  problem,
  affected,
  onShowAll,
}: {
  monitor: ApiMonitor;
  problem: AttentionItem;
  /** How many services the "K řešení" filter shows, this one included. */
  affected: number;
  onShowAll: () => void;
}) {
  const { t, lang } = useLanguage();
  const down = problem.severity === 'down';
  const Icon = down ? CircleX : TriangleAlert;
  // Only a change of state has a start the server measured.
  const measured = isStateItem(problem);
  const since = measured && monitor.lastStatusChange ? new Date(monitor.lastStatusChange) : null;
  const secs = measured ? monitor.sinceStatusChangeSeconds : null;
  const when = [
    since &&
      t(
        'overview.since_time',
        {
          time: since.toLocaleString(localeFor(lang), { dateStyle: 'medium', timeStyle: 'short' }),
        },
        'Od {time}'
      ),
    secs != null && formatDuration(secs, lang),
  ].filter(Boolean);

  return (
    <section
      aria-label={t('overview.worst', 'Nejzávažnější problém')}
      data-tone={problem.severity}
      className={cn(
        'flex items-start gap-3 rounded-xl border p-4',
        down ? 'border-down/35 bg-down/10' : 'border-warning/35 bg-warning/10'
      )}
    >
      {/* Bare, not in a tile: the strip is tinted already. */}
      <Icon aria-hidden="true" className={cn('mt-0.5 size-5 shrink-0', down ? 'text-down' : 'text-warning')} />
      {/* On a phone the button falls under the text, far enough not to share its taps. */}
      <div className="flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-5">
        <div className="min-w-0 flex-1 basis-56">
          <p className={cn('text-sm font-semibold break-words', down ? 'text-down' : 'text-warning')}>
            {monitor.name} · {problem.text}
          </p>
          <p className="text-foreground mt-1 flex flex-wrap items-center gap-x-3 gap-y-2 text-xs">
            {when.length > 0 && <span className="tabular-nums">{when.join(' · ')}</span>}
            {affected > 1 && (
              <button
                type="button"
                onClick={onShowAll}
                className={cn(
                  'focus-visible:ring-ring rounded-sm font-medium underline underline-offset-2 hover:no-underline focus-visible:ring-2 focus-visible:outline-none',
                  tapArea
                )}
              >
                {t('overview.show_all', { n: affected }, `Zobrazit všechny (${affected})`)}
              </button>
            )}
          </p>
        </div>
        <Button asChild variant="outline" className="bg-card">
          <Link to={`/infrastructure/${monitor.id}`}>
            {t('overview.investigate', 'Prozkoumat')}
            <span className="sr-only">: {monitor.name}</span>
            <ArrowRight aria-hidden="true" />
          </Link>
        </Button>
      </div>
    </section>
  );
}
