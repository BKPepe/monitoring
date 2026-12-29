import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { CircleCheck, CircleX, Download, FileText, TableProperties, Target, Timer } from 'lucide-react';
import { Panel } from '@/components/ui/panel';
import { FilterPills } from '@/components/filter-pills';
import { usePageChrome } from '@/components/layout/shell-context';
import { PageHeader } from '@/components/layout/page-header';
import { Button } from '@/components/ui/button';
import { StatBlock } from '@/components/stat-block';
import { DigestCard } from '@/components/digest-card';
import type { MonitorSla } from '@/components/reports/sla-detail';
import { SlaTable, type StripsState } from '@/components/reports/sla-table';
import { useLanguage } from '@/context/language-context';
import { useSession } from '@/api/use-session';
import { EmptyState, ErrorState, LoadingState } from '@/components/ui/states';
import { LOGO_ON_LIGHT } from '@/lib/brand';
import { formatDuration, formatNumber, localeFor } from '@/lib/metric-format';
import { capitalize, fullDay, monthName, reportMonths, type ReportPeriod } from '@/lib/report-period';
import { coverageStart, formatCoverageDay } from '@/lib/window-coverage';
import { formatPercentValue } from '@/lib/utils';

const API_BASE = '/status/api.php';

interface SlaReport {
  slaGoal: number;
  overallUptime: number | null;
  totalOutageMinutes: number | null;
  overallMttrSec: number | null;
  monitors: MonitorSla[];
  since?: string | null;
  days?: number;
  windowStart?: string | null;
  windowEnd?: string | null;
  /** The months a report can be asked for ("2026-08"). */
  firstMonth?: string;
  currentMonth?: string;
  /** How many of the last days the response percentiles cover. */
  percentileDays?: number;
  siteTitle?: string;
  customLogoUrl?: string;
}

/**
 * The exported file carries the name of its own installation: "Hlídač, z. s."
 * becomes "Hlidac_z_s". A name with no letter or digit adds nothing.
 */
function exportFileName(siteTitle: string | undefined, period: string): string {
  const name = (siteTitle ?? '')
    .normalize('NFD')
    .replace(/\p{M}/gu, '')
    .replace(/[^\p{L}\p{N}]+/gu, '_')
    .replace(/^_+|_+$/g, '');
  return `${['SLA', name, period].filter(Boolean).join('_')}.csv`;
}

/** The days of an exported window, or only today when the server does not say them. */
function exportedDays(report: SlaReport | null): string {
  return report?.windowStart && report.windowEnd
    ? `${report.windowStart}_${report.windowEnd}`
    : new Date().toISOString().slice(0, 10);
}

type ReportState =
  { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; report: SlaReport };

/**
 * The SLA report (W2-7): four figures, one table worst first, the digest.
 *
 * A failed request is an error with a retry - it used to be the hint "no
 * data yet, check that cron runs", and a failed switch to another period
 * left the previous period's numbers standing under it (correctness-18).
 * Now nothing from another period stays on screen.
 */
export function ReportsPage() {
  const { t, lang } = useLanguage();
  const { isAdmin } = useSession();
  const [days, setDays] = useState<30 | 90 | 365>(30);
  /** A calendar month ("2026-11") instead of the days up to now. */
  const [month, setMonth] = useState<string | null>(null);
  /** The months on offer, the running one first. They stay while another period loads or after it failed. */
  const [months, setMonths] = useState<string[]>([]);
  const [state, setState] = useState<ReportState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);
  const [strips, setStrips] = useState<StripsState>({ status: 'loading' });
  const closed = month !== null && month !== months[0];
  const lastDays = (n: number) => t('reports.period_last', { days: n }, `posledních ${n} dní`);
  const name = month && monthName(month, lang);
  const phrase = !name
    ? lastDays(days)
    : closed
      ? name
      : t('reports.period_so_far', { month: name }, `${name} do dneška`);
  const periodLabel = name
    ? phrase
    : days === 30
      ? t('common.days_30', '30 dní')
      : days === 90
        ? t('reports.period_90', 'Kvartál')
        : t('reports.period_365', 'Rok');

  const asked = month ? `month=${month}` : `days=${days}`;
  useEffect(() => {
    let active = true;
    fetch(`${API_BASE}?action=sla_report&${asked}`, { credentials: 'include' })
      .then(async (res) => {
        const data = await res.json().catch(() => null);
        if (!res.ok || !data || !Array.isArray(data.monitors)) {
          throw new Error(data && typeof data.message === 'string' ? data.message : `HTTP ${res.status}`);
        }
        if (!active) return;
        setState({ status: 'ready', report: data });
        setMonths(reportMonths(data.firstMonth, data.currentMonth));
      })
      .catch((e: unknown) => {
        if (active) setState({ status: 'error', message: e instanceof Error ? e.message : String(e) });
      });
    return () => {
      active = false;
    };
  }, [asked, attempt]);

  // The day strips are those of the chosen month, for any other period the
  // last 30 days: 365 cells in a table row would say nothing. Their failure
  // is said once.
  const stripDays = month ? asked : 'days=30';
  useEffect(() => {
    let active = true;
    fetch(`${API_BASE}?action=daily_uptime&${stripDays}&lang=${lang}`, { credentials: 'include' })
      .then((res) => (res.ok ? res.json() : Promise.reject(new Error(`HTTP ${res.status}`))))
      .then((data) => {
        if (!active) return;
        setStrips(
          data && data.series && typeof data.series === 'object'
            ? { status: 'ready', series: data.series }
            : { status: 'error' }
        );
      })
      .catch(() => {
        if (active) setStrips({ status: 'error' });
      });
    return () => {
      active = false;
    };
  }, [stripDays, lang, attempt]);

  const pickPeriod = (d: 30 | 90 | 365, m: string | null) => {
    // The same period again asks for nothing, so nothing would end the loading.
    if (d === days && m === month) return;
    setState({ status: 'loading' });
    if (m !== month) setStrips({ status: 'loading' });
    setDays(d);
    setMonth(m);
  };
  const retry = () => {
    setState({ status: 'loading' });
    setAttempt((n) => n + 1);
  };

  usePageChrome({ onRefresh: retry });

  const report = state.status === 'ready' ? state.report : null;
  const monitors = report?.monitors ?? [];
  const slaGoal = report?.slaGoal ?? 99.95;
  const coveredFrom = report ? coverageStart(report.since, report.windowStart) : null;

  const handleExportCSV = () => {
    const quote = (v: string) => `"${v.replace(/"/g, '""')}"`;
    const headers = [
      'ID',
      t('common.name', 'Název'),
      t('common.target', 'Cíl'),
      t('common.type', 'Typ'),
      t('common.status', 'Stav'),
      t('reports.csv_uptime', 'Uptime SLA (%)'),
      t('reports.csv_outage_min', 'Celkový výpadek (min)'),
      t('reports.csv_budget_min', 'Rozpočet výpadku (min)'),
      t('reports.csv_measured_min', 'Změřeno (min)'),
      t('nav.incidents', 'Incidenty'),
      t('reports.csv_total_checks', 'Celkem kontrol'),
      t('reports.csv_mttr', 'MTTR (s)'),
      'p50 (ms)',
      'p95 (ms)',
      'p99 (ms)',
    ];
    // An empty cell means "unmeasured" - a zero would claim a perfect SLA or
    // an instant recovery that never happened.
    const rows = monitors.map((m) => [
      m.id,
      quote(m.name),
      quote(m.target),
      m.type,
      // What it is now says nothing about a month that is over.
      closed ? '' : m.currentStatus,
      m.uptimePercent != null ? m.uptimePercent.toFixed(3) : '',
      m.outageMinutes ?? '',
      m.budgetMinutes ?? '',
      m.measuredMinutes ?? '',
      m.incidentCount ?? '',
      m.totalChecks,
      m.mttrSec ?? '',
      m.p50Ms ?? '',
      m.p95Ms ?? '',
      m.p99Ms ?? '',
    ]);
    // A Blob, not a data: URL. encodeURI leaves '#' alone, and to a browser that
    // starts the fragment: the file ended at the first monitor with one in its name.
    const csv = '\uFEFF' + [headers.join(','), ...rows.map((r) => r.join(','))].join('\n');
    const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
    const link = document.createElement('a');
    link.setAttribute('href', url);
    link.setAttribute('download', exportFileName(report?.siteTitle, month ?? exportedDays(report)));
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    // After the browser has picked the download up, not during the click.
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
  };

  return (
    <div className="space-y-6 print:space-y-4">
      {report && <PrintHeader report={report} phrase={phrase} />}

      <PageHeader
        title={t('nav.reports', 'Výkazy SLA')}
        subtitle={t(
          'reports.subtitle',
          'Reálná data z monitorovací databáze — uptime, výpadky, doba obnovení (MTTR) a důvody výpadků.'
        )}
        actions={
          <div className="flex flex-wrap items-center gap-2 print:hidden">
            <FilterPills
              label={t('speed.period', 'Období')}
              value={month ? '' : (String(days) as '30' | '90' | '365')}
              options={[
                { value: '30', label: t('common.days_30', '30 dní') },
                { value: '90', label: t('reports.period_90', 'Kvartál') },
                { value: '365', label: t('reports.period_365', 'Rok') },
              ]}
              onChange={(v) => pickPeriod(Number(v) as 30 | 90 | 365, null)}
            />
            {months.length > 0 && (
              <select
                aria-label={t('reports.month_label', 'Kalendářní měsíc')}
                value={month ?? ''}
                onChange={(e) => pickPeriod(days, e.target.value || null)}
                className="bg-secondary/60 border-input hover:border-border-strong focus-visible:border-ring h-8 max-w-full rounded-md border px-2 text-xs max-sm:h-11 max-sm:text-base"
              >
                <option value="">{t('reports.month_pick', 'Měsíc…')}</option>
                {months.map((m) => (
                  <option key={m} value={m}>
                    {monthName(m, lang)}
                  </option>
                ))}
              </select>
            )}
            <Button variant="outline" size="sm" onClick={handleExportCSV} disabled={!report} className="gap-2">
              <Download className="text-muted-foreground size-4" /> {t('reports.export_csv', 'Exportovat CSV')}
            </Button>
            <Button variant="outline" size="sm" onClick={() => window.print()} disabled={!report} className="gap-2">
              <FileText className="text-muted-foreground size-4" /> {t('reports.export_pdf', 'Tisknout / PDF')}
            </Button>
          </div>
        }
      />

      {state.status === 'loading' ? (
        <LoadingState size="page" label={t('reports.loading', 'Načítám SLA metriky z databáze…')} />
      ) : state.status === 'error' ? (
        <ErrorState
          message={t(
            'reports.load_failed',
            { period: periodLabel, error: state.message },
            `SLA výkaz za období ${periodLabel} se nepodařilo sestavit (${state.message}). Čísla za toto období teď nejsou známá.`
          )}
          onRetry={retry}
        />
      ) : monitors.length === 0 ? (
        <EmptyState
          boxed
          title={t('reports.no_monitors', 'Žádné monitory k zobrazení.')}
          hint={t('reports.no_monitors_hint', 'Výkaz se naplní, jakmile budou monitory a první kontroly.')}
          action={
            <Link to="/infrastructure" className="text-link text-xs font-semibold hover:underline">
              {t('nav.infrastructure', 'Infrastruktura')} →
            </Link>
          }
        />
      ) : (
        <ReportBody
          report={state.report}
          period={{
            phrase,
            short: name ?? `${days} d`,
            days: state.report.days ?? days,
            closed,
            percentiles:
              (state.report.percentileDays ?? days) < (state.report.days ?? days)
                ? lastDays(state.report.percentileDays ?? days)
                : null,
          }}
          coverageLabel={capitalize(periodLabel)}
          coveredFrom={coveredFrom}
          strips={strips}
          stripsTitle={name ? capitalize(name) : t('public.range_30d', 'Posledních 30 dní')}
          slaGoal={slaGoal}
        />
      )}

      {isAdmin && <DigestCard />}
    </div>
  );
}

/** The four figures and the table of a loaded report. */
function ReportBody({
  report,
  period,
  coverageLabel,
  coveredFrom,
  strips,
  stripsTitle,
  slaGoal,
}: {
  report: SlaReport;
  period: ReportPeriod;
  coverageLabel: string;
  coveredFrom: string | null;
  strips: StripsState;
  stripsTitle: string;
  slaGoal: number;
}) {
  const { t, lang } = useLanguage();
  const monitors = report.monitors;
  const measured = monitors.filter((m) => m.uptimePercent != null);
  const compliant = measured.filter((m) => (m.uptimePercent as number) >= slaGoal).length;
  const unmeasured = monitors.length - measured.length;
  const overall = report.overallUptime;
  const goal = `${formatNumber(slaGoal, lang, 3)} %`;

  return (
    <>
      {/* A quarter or a year over a shorter history: the numbers below cover
          only the days that were measured, and the period label must say so. */}
      {coveredFrom && (
        <p className="text-muted-foreground text-xs" data-testid="reports-coverage">
          {t(
            'reports.coverage',
            { period: coverageLabel, date: formatCoverageDay(coveredFrom, lang) },
            `${coverageLabel} (data od ${formatCoverageDay(coveredFrom, lang)}): starší dny v databázi nejsou, čísla níže pokrývají jen změřenou dobu.`
          )}
        </p>
      )}
      {/* Said once for the whole report, a printed one opens every row. */}
      {period.closed && (
        <p className="text-muted-foreground text-xs" data-testid="reports-closed">
          {t(
            'reports.month_closed',
            'Měsíc už skončil, proto tu není aktuální stav ani percentily odezvy: jednotlivé kontroly se drží jen 30 dní. Poslední výpadek je podle incidentu, tedy od potvrzení výpadku do potvrzeného návratu.'
          )}
        </p>
      )}
      {monitors.some((m) => (m.approxDays ?? 0) > 0) && (
        <p className="text-muted-foreground text-xs" data-testid="reports-approx">
          {t(
            'reports.approx_days',
            'Část těchto dnů zná databáze jen podle počtu kontrol, bez časů. Výpadek za ně je odhad podle podílu neúspěšných.'
          )}
        </p>
      )}

      {/* Neutral figures (C-1): a value takes a colour only when it misses the goal. */}
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatBlock
          variant="card"
          icon={Target}
          label={t('reports.overall_sla', 'Celkové plnění SLA')}
          value={overall != null ? formatNumber(Number(formatPercentValue(overall, 2)), lang, 2) : null}
          secondary="%"
          hint={t('reports.sla_target_value', { goal }, `SLA cíl: ${goal}`)}
          tone={overall != null && overall < slaGoal ? 'down' : null}
        />
        <StatBlock
          variant="card"
          icon={CircleCheck}
          label={t('reports.kpi_compliant', 'Splňuje SLA')}
          value={measured.length > 0 ? compliant : null}
          secondary={`/ ${measured.length}`}
          hint={
            unmeasured > 0
              ? t('reports.kpi_unmeasured', { n: unmeasured }, `${unmeasured} bez měření`)
              : t('reports.kpi_compliant_hint', 'monitorů v cíli')
          }
          tone={compliant < measured.length ? 'warning' : null}
        />
        <StatBlock
          variant="card"
          icon={CircleX}
          label={t('reports.total_outage_30d', { period: period.short }, `Celkový výpadek (${period.short})`)}
          value={report.totalOutageMinutes != null ? formatDuration(report.totalOutageMinutes * 60, lang) : null}
          hint={t('reports.outage_sum_hint', 'Suma výpadků všech cílů')}
        />
        <StatBlock
          variant="card"
          icon={Timer}
          label={t('reports.mttr', 'Průměrná doba obnovení (MTTR)')}
          value={report.overallMttrSec != null ? formatDuration(report.overallMttrSec, lang) : null}
          hint={t('reports.mttr_hint', 'Průměr z výpadků, které v tomto období skončily')}
        />
      </div>

      {/* In print the card must not be an unbreakable box: it would move
          whole to page two and leave page one half-empty. */}
      <Panel
        icon={TableProperties}
        title={t('reports.sla_per_monitor_title', 'Plnění SLA garancí po jednotlivých serverech a webech')}
        hint={t(
          'reports.sla_per_monitor_desc',
          { period: period.phrase },
          `Za ${period.phrase}, nejhorší nahoře. Výpadek se měří proti rozpočtu, který cíl SLA dovoluje za změřenou dobu. Název otevře podrobnosti.`
        )}
        className="print:border-0 print:bg-transparent print:shadow-none"
        bodyClassName="print:p-0"
      >
        <SlaTable
          rows={monitors}
          slaGoal={slaGoal}
          period={period}
          windowStart={report.windowStart}
          coveredFrom={coveredFrom}
          strips={strips}
          stripsTitle={stripsTitle}
        />
      </Panel>
    </>
  );
}

/** The letterhead of the printed report (only shown when printing). */
function PrintHeader({ report, phrase }: { report: SlaReport; phrase: string }) {
  const { t, lang } = useLanguage();
  const { siteTitle, customLogoUrl: logo, windowStart, windowEnd } = report;
  const title = siteTitle || 'Blood Kings Monitoring';
  const period =
    windowStart && windowEnd ? `${phrase} (${fullDay(windowStart, lang)} – ${fullDay(windowEnd, lang)})` : phrase;
  const now = new Date();
  const date = now.toLocaleDateString(localeFor(lang));
  const time = now.toLocaleTimeString(localeFor(lang), { hour: '2-digit', minute: '2-digit' });
  return (
    <div className="border-primary/80 mb-4 hidden items-center justify-between border-b-2 pb-4 print:flex">
      <div className="flex items-center gap-3">
        {/* The custom logo from settings wins, otherwise ours for light grounds: PDFs print on white. */}
        <img src={logo || LOGO_ON_LIGHT} alt={title} className="h-12 max-w-[240px] object-contain" />
        <div>
          <h2 className="text-foreground text-2xl font-extrabold tracking-tight">{title}</h2>
          <p className="text-muted-foreground mt-0.5 text-xs font-medium">
            {t('reports.pdf_header_subtitle', 'Oficiální garance dostupnosti, výpadky a auditní výkaz SLA')}
          </p>
        </div>
      </div>
      <div className="text-muted-foreground ml-4 shrink-0 space-y-0.5 text-right text-xs">
        <p className="text-foreground text-sm font-semibold">{t('reports.pdf_audit_report', 'Auditní výkaz SLA')}</p>
        <p className="text-foreground whitespace-nowrap">{t('reports.pdf_period', { period }, `Období: ${period}`)}</p>
        <p className="text-2xs whitespace-nowrap tabular-nums">
          {t('reports.pdf_generated_at', { date, time }, `Vygenerováno: ${date} ${time}`)}
        </p>
        <p className="text-3xs whitespace-nowrap">
          {t('reports.pdf_source', { host: window.location.host }, `Zdroj: ${window.location.host}`)}
        </p>
      </div>
    </div>
  );
}
