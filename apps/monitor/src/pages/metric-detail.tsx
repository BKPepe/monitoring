import * as React from 'react';
import { Link, useParams, useSearchParams } from 'react-router';
import {
  ArrowLeft,
  Activity,
  BarChart3,
  Crosshair,
  LayoutGrid,
  LineChart,
  Network,
  GitCompareArrows,
  PenLine,
  ScrollText,
  Sigma,
  StickyNote,
  Trash2,
} from 'lucide-react';
import { Panel } from '@/components/ui/panel';
import { Pill } from '@/components/ui/pill';
import { usePageChrome } from '@/components/layout/shell-context';
import { Button } from '@/components/ui/button';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { MetricChart } from '@/components/charts/metric-chart';
import { HeatmapPanel } from '@/components/charts/heatmap-panel';
import { HistogramPanel } from '@/components/charts/histogram-panel';
import { CorrelationPanel } from '@/components/charts/correlation-panel';
import { RangePills } from '@/components/charts/range-pills';
import { StatBlock } from '@/components/stat-block';
import { windowFor } from '@/lib/chart-window';
import { metricTone } from '@/lib/metric-tone';
import { trendDelta } from '@/lib/trend';
import { MetricHelpIcon } from '@/components/metric-help-icon';
import { ProcessCulprits } from '@/components/process-culprits';
import { RegionsPanel } from '@/components/regions-panel';
import { httpMetricsSource } from '@/api/http-source';
import { appApi, type ChartAnnotation } from '@/api/app-api';
import { useSession } from '@/api/use-session';
import type {
  ChartData,
  ChartEvent,
  MetricCorrelationsResponse,
  MetricDetail,
  MetricHeatmapResponse,
  MetricRange,
  MetricSeriesResponse,
} from '@/api/types';
import { useLanguage } from '@/context/language-context';
import { convertRate, isRateMetric, suggestRateUnit, RATE_UNITS, type RateUnit } from '@/lib/rate-units';
import { holeAfter, insertGaps, medianStep } from '@/lib/series-gaps';
import { chartCoverageStart, formatCoverageDay } from '@/lib/window-coverage';
import { extentOf } from '@/lib/extent';
import { percentile } from '@/lib/percentiles';
import { metricHelp } from '@/lib/metric-help';
import { betterDirection } from '@/lib/metric-direction';
import { metricVerdict } from '@/lib/metric-verdict';
import { lteVerdict, rateSignalMetric, signalTone } from '@/lib/signal-quality';
import { signalAdvice, signalLevelLabel } from '@/lib/signal-texts';
import { cn } from '@/lib/utils';
import { LoadingState, ErrorState } from '@/components/ui/states';
import { LogErrorLines } from '@/components/log-error-lines';
import { readLogLines, type LogLinesView } from '@/lib/log-lines';
import { formatMetricValue, formatNumber, formatRate } from '@/lib/metric-format';
import { metricSubsystem } from '@/lib/metric-groups';
import { devicePath, metricPath } from '@/lib/metric-path';
import { monitorAddress } from '@/lib/monitor-type';
import { pluralForm } from '@/lib/plural';
import { timelineSeverity, timelineTitle } from '@/lib/timeline-events';

/**
 * Level 3 - detail of a single metric.
 *
 * Until now this existed only in the legacy page (`index.php?view=metric`),
 * with no link to it from this app - the feature that got the most design
 * thought was unreachable from /app.
 *
 * It has three layers, deliberately in this order:
 *   1. What is happening - numbers before the chart. Most people do not read a
 *      chart, they read a value.
 *   2. Why - the chart with events and threshold bands.
 *   3. What to do - related metrics of the same device, so you need not go back up.
 */
export function MetricDetailPage() {
  // :id is the monitors.id of the detail page this metric sits under; it is
  // never replaced by monitor.assetId, which is a different id space (W1-D2).
  const { id: detailId, monitorId, metricKey } = useParams();
  const { t, lang } = useLanguage();
  const { isAdmin } = useSession();

  const monId = Number(monitorId);
  const metric = String(metricKey ?? '');
  const locale = lang === 'cs' ? 'cs-CZ' : 'en-GB';

  /**
   * The period lives in the address, not in component state.
   *
   * A reload, the browser's back button or a link sent to a colleague used to
   * land on the default 24 hours - so "look at this, the spike on the 30-day
   * chart" could not be shared at all, and drilling from one metric to another
   * silently reset the window the operator had chosen.
   */
  const [searchParams, setSearchParams] = useSearchParams();
  const rangeParam = searchParams.get('range');
  const range: MetricRange = isKnownRange(rangeParam) ? rangeParam : '24h';
  const setRange = React.useCallback(
    (next: MetricRange) => {
      const params = new URLSearchParams(searchParams);
      params.set('range', next);
      // replace: switching a period is not a place in history to go back to.
      setSearchParams(params, { replace: true });
    },
    [searchParams, setSearchParams]
  );
  // What the user did on the page is kept with the question it was done for,
  // not as a bare value: another metric or period starts without it on its
  // own, with no effect resetting state after a render.
  const subject = `${monId}|${metric}`;
  const question = `${subject}|${range}`;
  // The moment the user clicked in the chart - the answer to "what caused it".
  const [picked, setPicked] = React.useState<{ of: string; at: number } | null>(null);
  const pickedAt = picked?.of === question ? picked.at : null;
  // Whether every correlation is listed, or the closest ones only.
  const [corrAllFor, setCorrAllFor] = React.useState<string | null>(null);
  const corrAll = corrAllFor === question;
  // "Všechny metriky" is asked per metric.
  const [relatedAllFor, setRelatedAllFor] = React.useState<string | null>(null);
  const [loaded, setLoaded] = React.useState<{ of: string; days: number; detail: MetricDetail } | null>(null);
  const detail = loaded?.of === subject ? loaded.detail : null;
  // The marks reach as far back as the chart. A month at least, so the shorter
  // periods share one answer.
  const eventDays = Math.max(30, RANGE_HOURS[range] / 24);
  const eventsHere = loaded?.of === subject && loaded.days >= eventDays;
  const [detailAttempt, setDetailAttempt] = React.useState(0);
  const [series, setSeries] = React.useState<MetricSeriesResponse | null>(null);
  /** When the series was received, so "it stops early" is judged against a fixed moment. */
  const [seriesAt, setSeriesAt] = React.useState<number | null>(null);
  const [seriesFailed, setSeriesFailed] = React.useState(false);
  const [seriesAttempt, setSeriesAttempt] = React.useState(0);
  const [heatmap, setHeatmap] = React.useState<MetricHeatmapResponse | null>(null);
  const [heatmapFailed, setHeatmapFailed] = React.useState(false);
  const [heatmapAttempt, setHeatmapAttempt] = React.useState(0);
  const [corrAnswer, setCorrAnswer] = React.useState<{ of: string; data: MetricCorrelationsResponse } | null>(null);
  const corr = corrAnswer?.of === question ? corrAnswer.data : null;
  const [corrError, setCorrError] = React.useState<string | null>(null);
  const [corrAttempt, setCorrAttempt] = React.useState(0);
  // The response time is not stored alongside the agent's metrics.
  const isResponse = metric === 'response_time' || metric === 'latency';
  const hasCorrelations = !isResponse;
  const [error, setError] = React.useState<string | null>(null);

  // Chart notes. `null` = not loaded, [] = none exist.
  const [anns, setAnns] = React.useState<ChartAnnotation[] | null>(null);
  /** Why the notes did not load, or why one of them was not deleted. */
  const [annsError, setAnnsError] = React.useState<string | null>(null);
  const annsAsked = React.useRef(0);
  const [annMode, setAnnMode] = React.useState(false);
  // The clicked moment a note is being written for (unix seconds). It stays
  // over a change of the period, and never goes to another metric.
  const [annDraft, setAnnDraft] = React.useState<{ of: string; ts: number } | null>(null);
  const annDraftTs = annDraft?.of === subject ? annDraft.ts : null;
  const [annText, setAnnText] = React.useState('');
  const [annBusy, setAnnBusy] = React.useState(false);
  const [annError, setAnnError] = React.useState<string | null>(null);

  // The context (metric description, thresholds, events) loads once, and again
  // only when the events have to reach further back. The page stays meanwhile.
  // The series loads separately so switching the range does not repaint it.
  React.useEffect(() => {
    if (eventsHere) return;
    let active = true;
    setError(null);
    httpMetricsSource
      .getMetricDetail(monId, metric, eventDays)
      .then((d) => {
        if (active) setLoaded({ of: subject, days: eventDays, detail: d });
      })
      .catch((e: unknown) => {
        if (active) setError(reasonOf(e));
      });
    return () => {
      active = false;
    };
  }, [monId, metric, subject, eventDays, eventsHere, detailAttempt]);

  React.useEffect(() => {
    let active = true;
    setSeries(null);
    setSeriesFailed(false);
    httpMetricsSource
      .getMetricSeries(monId, metric, range)
      .then((s) => {
        if (!active) return;
        setSeries(s);
        // When the data arrived. Used to tell "the series stops early" from
        // "the window simply ends here" without reading the clock during a
        // render, which is not allowed and would not be stable anyway.
        setSeriesAt(Date.now());
      })
      .catch(() => {
        // A failing series does not take the page down - the context is still
        // useful - but it has to say so: `series` stays null, which alone reads
        // as still loading, for ever.
        if (active) setSeriesFailed(true);
      });
    return () => {
      active = false;
    };
  }, [monId, metric, range, seriesAttempt]);

  // The heatmap has its own fixed window (30 days of raw samples) - switching
  // the range picker must not repaint it, so it loads independently.
  React.useEffect(() => {
    let active = true;
    setHeatmap(null);
    setHeatmapFailed(false);
    httpMetricsSource
      .getMetricHeatmap(monId, metric, 30)
      .then((h) => {
        if (active) setHeatmap(h);
      })
      .catch(() => {
        // Its own failure flag: rendering a loading state forever would claim
        // the data is on its way when it is not.
        if (active) setHeatmapFailed(true);
      });
    return () => {
      active = false;
    };
  }, [monId, metric, heatmapAttempt]);

  // Correlations follow the range picker: "what moved with this" over the last
  // hour and over the last month are different questions. The short list stays
  // while the whole one is on its way, and also when it does not come.
  React.useEffect(() => {
    if (!hasCorrelations) return;
    let active = true;
    setCorrError(null);
    httpMetricsSource
      .getMetricCorrelations(monId, metric, range, corrAll)
      .then((data) => {
        if (active) setCorrAnswer({ of: question, data });
      })
      .catch((e: unknown) => {
        if (active) setCorrError(reasonOf(e));
      });
    return () => {
      active = false;
    };
  }, [hasCorrelations, question, monId, metric, range, corrAll, corrAttempt]);

  /**
   * The lines behind the log error count (agent 0.1.8, W1-C3). A count of
   * log lines has no daily rhythm and correlates with nothing: what the
   * operator needs is which program said what. They live in the monitor's
   * last report, not in a series. null = not asked yet, 'failed' = the
   * monitors call failed (said out loud, the rest of the page stays).
   */
  const [logAttempt, setLogAttempt] = React.useState(0);
  // The answer carries the request it answers, so another metric or a retry
  // reads as "not asked yet" without a reset inside the effect.
  const logKey = `${monId}|${metric}|${logAttempt}`;
  const [logAnswer, setLogAnswer] = React.useState<{ key: string; view: LogLinesView | 'failed' } | null>(null);
  const logLines = metric === 'log_errors_24h' && logAnswer?.key === logKey ? logAnswer.view : null;
  const loadLogLines = React.useCallback(() => setLogAttempt((n) => n + 1), []);
  React.useEffect(() => {
    if (metric !== 'log_errors_24h') return;
    let active = true;
    appApi
      .getMonitors()
      .then((list) => {
        if (!active) return;
        const mon = list.find((m) => m.id === monId);
        setLogAnswer({ key: logKey, view: readLogLines(mon?.details as Record<string, unknown> | undefined) });
      })
      .catch(() => {
        if (active) setLogAnswer({ key: logKey, view: 'failed' });
      });
    return () => {
      active = false;
    };
  }, [logKey, monId, metric]);
  // Only once the lines exist do they replace the heatmap and correlations; an
  // older agent keeps the page it had.
  const linesReplaceCharts = logLines !== null && logLines !== 'failed' && logLines.kind !== 'absent';

  const loadAnnotations = React.useCallback(() => {
    // The notes of the period before may come after those of this one.
    const asked = ++annsAsked.current;
    appApi
      .getAnnotations(monId, metric, RANGE_HOURS[range])
      .then((list) => [list, null] as const)
      // null, because an empty list would claim "no notes" about a window
      // nobody could read.
      .catch((e: unknown) => [null, reasonOf(e)] as const)
      .then(([list, failure]) => {
        if (asked !== annsAsked.current) return;
        setAnns(list);
        setAnnsError(failure);
      });
  }, [monId, metric, range]);

  React.useEffect(() => {
    setAnns(null);
    setAnnsError(null);
    loadAnnotations();
  }, [loadAnnotations]);

  // insertGaps here for the same reason as in http-source: the endpoint only
  // returns rows that were measured, so a silent agent looks like a straight
  // line between the last sample before it and the first one after.
  const rawPoints = React.useMemo(
    () => insertGaps((series?.points ?? []).map(([ts, v]) => ({ t: ts * 1000, v }))),
    [series]
  );
  /**
   * Breaks in the window: the marked holes, plus one when the series simply
   * stops before the end. `null` when there is not enough data to say - a
   * window nobody measured used to print "0", an affirmative claim that
   * measurement was never interrupted.
   */
  const gapCount = React.useMemo(() => {
    const measured = rawPoints.filter((p) => p.v != null);
    if (measured.length < 2) return null;
    const marked = rawPoints.filter((p) => p.v == null).length;
    return marked + (stopsEarly(measured, seriesAt) ? 1 : 0);
  }, [rawPoints, seriesAt]);
  /**
   * When the window peaked - the moment worth asking "what was running" about.
   * Only on raw samples: on the 90d/1y rollup a point is a whole day stamped
   * at midnight, and opening the process list there would attribute whatever
   * ran at 00:00 to a peak that happened at some unknown hour.
   */
  const peakAt = React.useMemo(() => {
    if (series?.dailyRange && series.dailyRange.length > 0) return null;
    let best: { t: number; v: number } | null = null;
    for (const p of rawPoints) {
      if (p.v == null) continue;
      if (!best || p.v > best.v) best = { t: p.t, v: p.v };
    }
    return best ? Math.round(best.t / 1000) : null;
  }, [rawPoints, series]);

  const tone = metricTone(metric);
  /** 90 days and a year: a point is a whole day. */
  const daily = series?.resolution === 'daily';
  // A 90-day or one-year window over a shorter history (W1-B2): the daily
  // rollup starts where the monitor's data starts, and the note says where
  // instead of letting the axis quietly shrink to the measured weeks.
  const dailyCoverage = React.useMemo(() => {
    if (series?.resolution !== 'daily' || (range !== '90d' && range !== '1y')) return null;
    const first = series.points.find(([, v]) => v != null)?.[0];
    const from = chartCoverageStart(first, range === '90d' ? 90 : 365);
    if (!from) return null;
    const day = `${from.getFullYear()}-${String(from.getMonth() + 1).padStart(2, '0')}-${String(from.getDate()).padStart(2, '0')}`;
    return formatCoverageDay(day, lang);
  }, [series, range, lang]);

  const sourceUnit = detail?.metric.unit ?? series?.unit ?? '';
  const isRate = isRateMetric(sourceUnit);

  // Agents report throughput in KB/s, which is not how anyone reads a link.
  // The initial unit follows the data (an idle link stays in KB/s, a busy one
  // opens in Mb/s); `null` from the picker means the user chose deliberately
  // and their choice must survive a period switch.
  const [rateUnit, setRateUnit] = React.useState<RateUnit | null>(null);
  const suggestedUnit = React.useMemo(() => {
    const values = rawPoints.map((p) => p.v).filter((v): v is number => v != null);
    if (values.length === 0) return 'KB/s' as RateUnit;
    return suggestRateUnit(values.reduce((sum, v) => sum + v, 0) / values.length);
  }, [rawPoints]);
  const activeUnit: RateUnit = rateUnit ?? suggestedUnit;

  const unit = isRate ? activeUnit : sourceUnit;
  const points = React.useMemo(
    () => (isRate ? rawPoints.map((p) => ({ t: p.t, v: convertRate(p.v, activeUnit) })) : rawPoints),
    [rawPoints, isRate, activeUnit]
  );

  /**
   * The days of a 90-day or one-year window. A point there is a day's average,
   * and the server sends with it the lowest and the highest reading of the day:
   * without them a day that peaked at 100 % is drawn, and counted, as its 40 %.
   */
  const dayRanges = React.useMemo(
    () =>
      series?.dailyRange?.map((r) => ({
        t: r.ts * 1000,
        min: isRate ? convertRate(r.min, activeUnit) : r.min,
        max: isRate ? convertRate(r.max, activeUnit) : r.max,
        samples: r.samples,
      })),
    [series, isRate, activeUnit]
  );

  /**
   * A metric that sat still (W2-4, charts-21): the value never moved, or it
   * only jumped between at most three values. Eight tiles, a heatmap, a
   * histogram and a correlation list about one number were the clutter the
   * audit counted; the page says it in one sentence and keeps the rest behind
   * "Rozbor". Decided on what the chart draws: the server's count for raw
   * samples, the drawn points on a daily rollup, where the days must have been
   * still inside as well. Averages of 0 were a server with five players on it
   * one evening. At least two samples per value, so three lone samples read as
   * "little data", not as "constant".
   */
  const levels = React.useMemo(() => {
    const seen = new Set<number>();
    for (const p of points) if (p.v != null) seen.add(Math.round(p.v * 100) / 100);
    return [...seen].sort((a, b) => a - b);
  }, [points]);
  const drawnCount = points.filter((p) => p.v != null).length;
  const distinct =
    series?.resolution !== 'daily' && typeof series?.distinctValues === 'number'
      ? series.distinctValues
      : levels.length;
  const movedWithinADay = dayRanges?.some((d) => d.min !== d.max) ?? false;
  const constant = distinct >= 1 && distinct <= 3 && drawnCount > distinct * 2 && !movedWithinADay;

  /**
   * The heatmap from the first day with a sample (W2-4, charts-25): the grid
   * stays dense over 30 days on the server, and a metric added last week used
   * to open on three weeks of dashed "no sample" rows that read as silence.
   * null first day (nothing measured) or an older server: the grid as sent.
   */
  const heatmapShown = React.useMemo(() => {
    const first = heatmap?.firstSampleDay;
    if (!heatmap || !first) return null;
    return { ...heatmap, days: heatmap.days.filter((d) => d.day >= first) };
  }, [heatmap]);
  const heatmapSince =
    heatmap?.firstSampleDay && heatmap.days.length > 0 && heatmap.days[0].day < heatmap.firstSampleDay
      ? formatCoverageDay(heatmap.firstSampleDay, lang)
      : null;
  /**
   * "load5 moves with load1" is not a finding (charts-29). The server leaves
   * the subject's own family out; this guard keeps an older answer from
   * listing it anyway.
   */
  const corrShown = React.useMemo(() => {
    const own = corr?.family;
    if (!corr || !own) return null;
    return { ...corr, correlations: corr.correlations.filter((row) => row.family !== own) };
  }, [corr]);

  /**
   * The same metric one period earlier, laid over the current window.
   *
   * "Is this normal for a Tuesday?" had no answer in the app: there was no way
   * to put a second series on a chart at all. The comparison is its own
   * request and its timestamps are shifted forward by exactly one window, so
   * the two curves line up hour for hour. Drawn dotted and dimmed, because it
   * is another day's measurement and must never be read as this window's.
   */
  const [compare, setCompare] = React.useState(false);
  // "Rozbor" of a constant metric: its panels mount only once it is opened.
  const [analysisOpen, setAnalysisOpen] = React.useState(false);
  /**
   * The comparison is keyed by the question it answers. A plain state slot
   * would keep last week's curve on screen for a moment after the period or
   * the metric changes, shifted by the wrong offset - a wrong picture, not a
   * late one.
   */
  const [compareState, setCompareState] = React.useState<{
    key: string;
    series: MetricSeriesResponse;
  } | null>(null);
  // Fetched whether or not the overlay is on: the "Aktuální" tile's trend
  // compares with this window, and used to appear only after somebody pressed
  // the toggle (C-3, app-core request).
  const comparable = periodLengthMs(range) != null;
  React.useEffect(() => {
    if (!comparable) return;
    let active = true;
    httpMetricsSource
      .getMetricSeries(monId, metric, range, true)
      .then((s) => {
        if (active) setCompareState({ key: question, series: s });
      })
      .catch(() => {
        // No comparable window is a legitimate answer - a monitor added
        // yesterday has no last week - and the overlay simply stays away.
      });
    return () => {
      active = false;
    };
  }, [comparable, question, monId, metric, range]);

  /** The previous window in this window's units - what the trend reads, overlay or not. */
  const previousPoints = React.useMemo(() => {
    const raw = compareState?.key === question ? compareState.series.points : null;
    if (!raw?.length) return null;
    return raw.map(([, v]) => (isRate ? convertRate(v, activeUnit) : v));
  }, [compareState, question, isRate, activeUnit]);

  const comparisonSeries = React.useMemo(() => {
    const points = compareState?.key === question ? compareState.series.points : null;
    if (!compare || !points?.length) return null;
    const shift = periodLengthMs(range);
    if (shift == null) return null;
    return {
      key: `${metric}-previous`,
      label: t('metric.compare_label', 'Předchozí období'),
      unit,
      tone,
      past: true,
      points: insertGaps(
        points.map(([ts, v]) => ({
          t: ts * 1000 + shift,
          v: isRate ? convertRate(v, activeUnit) : v,
        }))
      ),
    };
  }, [compare, compareState, question, range, metric, unit, tone, isRate, activeUnit, t]);

  /**
   * The capacity forecast as a line: from the last measurement to the day the
   * metric would reach 100 %. The number has been on the card badge since the
   * server started returning it, but the chart - the place where a trend is
   * read - showed nothing.
   */
  const forecastSeries = React.useMemo(() => {
    const days = series?.daysToFull;
    const last = [...points].reverse().find((p) => p.v != null);
    if (typeof days !== 'number' || days <= 0 || !last || last.v == null) return null;
    const full = last.t + days * 86_400_000;
    // The axis is pinned to the window (C-5), so a "full" day weeks away used
    // to stretch it (charts-24). The line now stops at the window's edge, at
    // the value it has there, and its legend says where it is heading.
    const edge = seriesAt != null ? windowFor(range, seriesAt).to : null;
    const clipped = edge != null && full > edge;
    const endT = clipped ? Math.max(last.t, edge) : full;
    const endV = clipped ? last.v + ((100 - last.v) * (endT - last.t)) / (full - last.t) : 100;
    return {
      key: `${metric}-forecast`,
      label: clipped
        ? t('metric.forecast_clipped', { days }, `full in ${days} days →`)
        : t('metric.forecast_label', { days }, `Odhad zaplnění (za ${days} dní)`),
      unit,
      tone,
      predicted: true,
      points: [
        { t: last.t, v: last.v },
        { t: endT, v: Math.round(endV * 10) / 10 },
      ],
    };
  }, [series, points, metric, unit, tone, t, seriesAt, range]);

  // Memoised on its inputs: a fresh object on every render meant a fresh
  // ECharts option and setOption(notMerge), which threw away the zoom the
  // moment the user clicked the chart or typed a note.
  const chartData: ChartData | null = React.useMemo(
    () =>
      detail
        ? {
            id: `${monId}-${metric}`,
            title: detail.metric.label,
            yMax: sourceUnit === '%' ? 100 : null,
            // Percentages are read against their full scale; everything else
            // (latency, temperature, load, negative dBm) gets a derived range.
            yMin: sourceUnit === '%' ? 0 : null,
            // The axis spans the selected period up to the moment the data
            // arrived, so a series that stops early ends in visible silence.
            window: seriesAt != null ? windowFor(range, seriesAt) : undefined,
            series: [
              // A handful of values is drawn as steps: it jumps, it does not glide.
              { key: metric, label: detail.metric.label, unit, tone, points, step: constant },
              // Where this is heading, drawn as a dashed line so it can never
              // be mistaken for a measurement. Only for a metric the server
              // actually projects, and only while the projection is inside the
              // chart's own horizon.
              ...(comparisonSeries ? [comparisonSeries] : []),
              ...(forecastSeries ? [forecastSeries] : []),
            ],
            events: chartEvents(detail.events, daily, t),
            annotations: (anns ?? []).map((a) => ({
              t: a.ts * 1000,
              // The author belongs in the tooltip: a note is a claim and a claim has a claimant.
              label: a.author ? `${a.note} (${a.author})` : a.note,
            })),
            bands: buildBands(detail, sourceUnit, isRate ? activeUnit : null, t),
            // The primary link was down: what is drawn there did not go over
            // it. Whether the backup carried it is what net_lte shows.
            periods: detail.wanDown?.map((p) => ({
              from: p.from,
              to: p.to ?? seriesAt ?? p.from,
              label: t('net.link_period_label', 'Primární linka mimo provoz'),
            })),
            range: dayRanges,
          }
        : null,
    [
      detail,
      monId,
      metric,
      sourceUnit,
      unit,
      tone,
      points,
      anns,
      activeUnit,
      isRate,
      daily,
      dayRanges,
      forecastSeries,
      comparisonSeries,
      seriesAt,
      range,
      constant,
      t,
    ]
  );

  const help = metricHelp(metric, t);
  /**
   * The window the chart is zoomed to, or null for the whole period.
   *
   * The tiles and the histogram described the whole selected period no matter
   * what the chart showed, so zooming into one hour left them talking about
   * the other twenty-three - the chart said one thing and the numbers beside
   * it another.
   */
  const [zoomed, setZoomed] = React.useState<{
    of: MetricSeriesResponse | null;
    window: { from: number; to: number };
  } | null>(null);
  // Kept with the answer it was made over. A new one draws a new chart, which
  // starts with the whole period, also after a return to the same one.
  const zoomWindow = zoomed?.of === series ? (zoomed?.window ?? null) : null;
  const onZoom = React.useCallback(
    (window: { from: number; to: number } | null) => setZoomed(window && { of: series, window }),
    [series]
  );
  const shownPoints = React.useMemo(
    () => (zoomWindow ? points.filter((p) => p.t >= zoomWindow.from && p.t <= zoomWindow.to) : points),
    [points, zoomWindow]
  );
  const shownDays = React.useMemo(
    () => (dayRanges ?? []).filter((d) => !zoomWindow || (d.t >= zoomWindow.from && d.t <= zoomWindow.to)),
    [dayRanges, zoomWindow]
  );
  const stats = computeStats(shownPoints, shownDays);
  // What a tile of a daily window is made of, said under it. The day of a
  // counter is a sum, any other day is an average.
  const daySums = daily && Boolean(detail?.metric.step || detail?.metric.counter);
  const ofDays = daySums
    ? t('metric.per_day', 'za den')
    : daily
      ? t('metric.of_daily_averages', 'z denních průměrů')
      : undefined;
  const direction = betterDirection(metric);
  // Which tail is the bad one depends on the metric: for latency the high end,
  // for signal strength the low one. Labelling both "the worse end" was wrong
  // on every dBm chart in the app.
  const worseTail = direction === 'higher' ? stats.p5 : stats.p95;
  const worstValue = direction === 'higher' ? stats.min : stats.max;
  // A daily rollup's last point is a whole day, and a series that stops early
  // ends at whenever the agent last spoke: neither is how things are now.
  const currentIsFresh =
    !daily &&
    !stopsEarly(
      rawPoints.filter((p) => p.v != null),
      seriesAt
    );
  const current = currentIsFresh ? stats.current : null;
  const signalRating = rateSignalMetric(metric, current);
  /**
   * What to do about an LTE number is decided by all three of them together:
   * a good RSRP with a bad SINR is interference, and "nothing to improve"
   * from the RSRP alone was wrong on exactly that link. The other two come
   * from the monitor's latest report, so the combined advice only speaks for
   * "now" - a zoomed-in past window keeps this number's own advice.
   */
  const signalAdviceKey = (() => {
    if (!signalRating) return null;
    if (zoomWindow || !['lte_rsrp', 'lte_rsrq', 'lte_sinr'].includes(metric)) return signalRating.advice;
    const latestOf = (key: string) =>
      key === metric ? stats.current : (detail?.related.find((r) => r.key === key)?.latest ?? null);
    return lteVerdict(latestOf('lte_rsrp'), latestOf('lte_rsrq'), latestOf('lte_sinr'))?.advice ?? signalRating.advice;
  })();
  /**
   * How many measurements the window stands on. On the 90d/1y rollup a chart
   * point is a whole day, so counting points would report a year of per-minute
   * reporting as "365 measurements"; the daily rows carry the real count.
   */
  const sampleCount = React.useMemo(() => {
    const daily = series?.dailyRange;
    if (daily && daily.length > 0) {
      return daily.reduce((sum, d) => sum + (Number.isFinite(d.samples) ? d.samples : 0), 0);
    }
    return points.filter((p) => p.v != null).length;
  }, [points, series]);
  const constantSentence = constant
    ? (() => {
        const level = (v: number) => formatMetricValue(v, unit, lang, false);
        const and = t('metric.list_and', ' a ');
        const list = levels.map(level);
        const head =
          list.length === 1
            ? t('metric.constant_one', { value: list[0] }, `The whole period: ${list[0]}`)
            : list.length <= 3
              ? t(
                  'metric.constant_few',
                  { values: `${list.slice(0, -1).join(', ')}${and}${list[list.length - 1]}` },
                  'The whole period only {values}'
                )
              : t(
                  'metric.constant_range',
                  { min: list[0], max: list[list.length - 1] },
                  `The whole period between ${list[0]} and ${list[list.length - 1]}`
                );
        const samplesForm = pluralForm(lang, sampleCount);
        const samples =
          samplesForm === 'one'
            ? t('metric.samples_one', { n: sampleCount }, `${sampleCount} sample`)
            : samplesForm === 'few'
              ? t('metric.samples_few', { n: sampleCount }, `${sampleCount} samples`)
              : t('metric.samples_other', { n: sampleCount }, `${sampleCount} samples`);
        const gaps =
          gapCount === null
            ? null
            : pluralForm(lang, gapCount) === 'one'
              ? t('metric.gaps_one', { n: gapCount }, `${gapCount} break`)
              : t('metric.gaps_other', { n: gapCount }, `${gapCount} breaks`);
        return [head, samples, gaps].filter(Boolean).join(' · ');
      })()
    : null;
  const verdict = metricVerdict({
    metricKey: metric,
    current,
    values: points.map((p) => p.v).filter((v): v is number => v != null),
    thresholds: detail?.thresholds ?? { warning: null, critical: null },
  });
  const against = formatMetricValue(verdict?.against, unit, lang, false);
  // Against the same window one period earlier, loaded with the page (not
  // only with the overlay). The old head-vs-tail quarter compared a night with
  // an evening (charts-07); no comparison is better than that one.
  const delta = trendDelta({
    metricKey: metric,
    unit,
    current: points.map((p) => p.v),
    previous: previousPoints,
    thresholds: detail?.thresholds,
  });

  const backTo = detailId ? devicePath(detailId, range) : '/infrastructure';

  const protocolSplit = (detail?.related ?? []).filter((r) => r.key === 'net_ipv4' || r.key === 'net_ipv6');

  // The header names the metric (the route alone says only "Detail metriky").
  usePageChrome({ title: detail ? `${detail.metric.label} · ${detail.monitor.name}` : undefined, parent: backTo });

  if (error && !detail) {
    return (
      <div className="space-y-4">
        <Link
          to={backTo}
          className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-xs"
        >
          <ArrowLeft className="size-3.5" /> {t('metric.back', 'Zpět na zařízení')}
        </Link>
        <ErrorState
          message={
            <>
              {t('metric.load_failed', 'Metriku se nepodařilo načíst')}
              <p className="text-muted-foreground mt-1 font-normal">{error}</p>
            </>
          }
          onRetry={() => setDetailAttempt((n) => n + 1)}
        />
      </div>
    );
  }

  const drawnWindow = chartData?.window;
  const eventsShown = (detail?.events ?? []).filter(
    (e) => !drawnWindow || (e.t >= drawnWindow.from && e.t <= drawnWindow.to)
  ).length;

  // The 8 closest first (W2-4): metrics of the same subsystem, then the rest
  // in the server's order. A router reports sixty; a wall of chips is how
  // the one worth clicking got lost.
  const ownSubsystem = metricSubsystem(metric);
  const relatedSorted = [...(detail?.related ?? [])].sort(
    (a, b) => Number(metricSubsystem(b.key) === ownSubsystem) - Number(metricSubsystem(a.key) === ownSubsystem)
  );
  const relatedShown = relatedAllFor === subject ? relatedSorted : relatedSorted.slice(0, RELATED_SHOWN);

  // Built once, drawn either in place or inside "Rozbor" (W2-4).
  const analysis = (
    <>
      {!linesReplaceCharts && (
        <>
          {/* Daily rhythm - its own 30-day window on purpose, see the effect above. */}
          <Panel icon={LayoutGrid} title={t('metric.heatmap_title', 'Denní rytmus (30 dní)')} bodyClassName="space-y-3">
            {heatmap !== null ? (
              <HeatmapPanel
                data={heatmapShown ?? heatmap}
                tone={tone}
                unit={unit}
                convert={isRate ? (v) => convertRate(v, activeUnit) : undefined}
              />
            ) : heatmapFailed ? (
              <ErrorState
                message={t('metric.heatmap_failed', 'Denní rytmus se nepodařilo načíst.')}
                onRetry={() => setHeatmapAttempt((n) => n + 1)}
              />
            ) : (
              <LoadingState label={t('metric.loading', 'Načítám měření…')} />
            )}
            {heatmapSince && (
              <p className="text-muted-foreground text-2xs" data-testid="heatmap-since">
                {t(
                  'metric.heatmap_since',
                  { date: heatmapSince },
                  `Measured since ${heatmapSince}, the days before are left out of the grid.`
                )}
              </p>
            )}
            <p className="text-muted-foreground text-2xs leading-relaxed">
              {t(
                'metric.heatmap_note',
                'Jedno pole je průměr jedné hodiny (u počítadel přírůstek za hodinu). Barevná škála jde od nejnižší po nejvyšší naměřenou hodnotu (viz čísla u legendy), ne od nuly - jinak by se u metriky kolísající v úzkém pásmu žádný rytmus neukázal. Okno je vždy posledních 30 dní bez ohledu na zvolené období grafu - starší syrová měření se mažou.'
              )}
            </p>
          </Panel>

          {/* What else moved with this metric. Hidden entirely when the metric is
            out of scope (response_time is not stored with the agent's rows) -
            an empty card would suggest "nothing correlates", which is a claim
            nobody measured. */}
          {hasCorrelations && (
            <Panel
              icon={GitCompareArrows}
              title={t('corr.title', 'Co se hýbalo spolu s touto metrikou')}
              bodyClassName="space-y-3"
            >
              {corr && (
                <CorrelationPanel
                  data={corrShown ?? corr}
                  detailId={detailId ?? monId}
                  monitorId={monId}
                  range={range}
                  showingAll={corrAll}
                  onShowAll={() => setCorrAllFor(question)}
                />
              )}
              {corrError ? (
                <ErrorState message={corrError} onRetry={() => setCorrAttempt((n) => n + 1)} />
              ) : (
                !corr && <LoadingState label={t('metric.loading', 'Načítám měření…')} size="inline" />
              )}
            </Panel>
          )}
        </>
      )}

      {/* Value distribution - the average of a bimodal load lies, the histogram does not. */}
      <Panel icon={BarChart3} title={t('metric.hist_title', 'Rozložení hodnot')} bodyClassName="space-y-3">
        <HistogramPanel points={shownPoints} unit={unit} tone={tone} />
        <p className="text-muted-foreground text-2xs leading-relaxed">
          {t(
            'metric.hist_note',
            'Kolik měření zvoleného období padlo do jednotlivých pásem hodnot. Dva vrcholy znamenají střídání dvou režimů - to průměr v grafu nahoře neukáže.'
          )}
        </p>
      </Panel>
    </>
  );

  return (
    <div className="space-y-6">
      {/* The header card: where the metric sits, what it is and on what,
          and the controls that scope everything below it. */}
      <Panel bodyClassName="flex flex-col gap-4">
        <Breadcrumb
          items={[
            { label: t('nav.infrastructure', 'Infrastruktura'), to: '/infrastructure' },
            { label: detail?.monitor.name ?? '…', to: backTo },
            { label: detail?.metric.label ?? metric },
          ]}
        />

        <div className="flex flex-wrap items-end justify-between gap-3">
          <div className="min-w-0">
            <h1 className="flex items-center gap-2 text-2xl font-semibold tracking-tight">
              {detail?.metric.label ?? metric}
              <MetricHelpIcon metric={metric} className="size-4" />
            </h1>
            <p className="text-muted-foreground text-sm">{detail?.monitor.name}</p>
            {/* What is measured, on what, and from where - visible, not hidden in
              a tooltip. "6 ms" says nothing until the page names the target and
              the vantage point, and "disk usage" until it names the partition. */}
            {help && (
              <p className="text-muted-foreground mt-1 max-w-2xl text-2xs leading-relaxed">
                {help.what} <span className="text-foreground/80">{help.how}</span>{' '}
                {detail && monitorAddress(detail.monitor) && (
                  <>
                    {t('common.target', 'Cíl')}: <span className="font-mono">{monitorAddress(detail.monitor)}</span>
                    .{' '}
                  </>
                )}
                {detail?.monitor.checkedFrom
                  ? t(
                      'metric.measured_from',
                      { place: detail.monitor.checkedFrom },
                      `Měřeno z: ${detail.monitor.checkedFrom}.`
                    )
                  : help.source}
                {help.caveat && <span className="text-foreground/80"> {help.caveat}</span>}
              </p>
            )}
          </div>
          <div className="flex flex-wrap items-center gap-3">
            {isRate && <UnitPicker value={activeUnit} onChange={setRateUnit} />}
            {/* Two curves on one chart: this window and the one before it, laid
              on top of each other so "is this normal for a Tuesday?" can be
              answered by looking. Not over a window nobody measured, as for a
              monitor added this morning: the button did nothing there. */}
            {previousPoints !== null && (
              <Button
                size="sm"
                variant={compare ? 'primary' : 'outline'}
                aria-pressed={compare}
                onClick={() => setCompare((v) => !v)}
                className="text-xs"
              >
                {t('metric.compare_toggle', 'Porovnat s předchozím obdobím')}
              </Button>
            )}
            <RangePills
              value={range}
              options={RANGES}
              onChange={setRange}
              label={t('asset.time_range', 'Časový rozsah')}
            />
          </div>
        </div>
      </Panel>

      {zoomWindow && (
        <p className="text-muted-foreground text-2xs">
          {t(
            'metric.zoom_window',
            {
              from: new Date(zoomWindow.from).toLocaleString(locale),
              to: new Date(zoomWindow.to).toLocaleString(locale),
            },
            `Čísla níž popisují přiblížený výsek: ${new Date(zoomWindow.from).toLocaleString(locale)} až ${new Date(zoomWindow.to).toLocaleString(locale)}.`
          )}
        </p>
      )}

      {/* Layer 1 - what is happening. Numbers before the chart, not after it.
          A metric that sat still gets one sentence instead of eight equal tiles (W2-4). */}
      {constantSentence ? (
        <Panel padding="sm" data-testid="metric-constant">
          <p className="figure text-sm font-semibold">{constantSentence}</p>
        </Panel>
      ) : (
        <Panel icon={Sigma} title={t('metric.stats_title', 'Za zvolené období')}>
          <div className="grid grid-cols-2 gap-3 *:min-w-0 lg:grid-cols-4">
            <StatTile
              label={t('metric.current', 'Aktuální')}
              value={current}
              unit={unit}
              delta={currentIsFresh ? delta : undefined}
              hint={
                currentIsFresh
                  ? undefined
                  : daily
                    ? t('metric.not_in_days', 'v denním souhrnu není')
                    : t('metric.no_fresh_value', 'bez čerstvého měření')
              }
            />
            <StatTile label={t('metric.typical', 'Obvykle (medián)')} value={stats.p50} unit={unit} hint={ofDays} />
            {/* Which tail is the bad one follows the metric. On a dBm scale p95 is
                the BEST five percent, so calling it "the worse end" - as this page
                did - was backwards. */}
            {/* Traffic and headcounts have no bad end - the direction module exists
                to refuse that judgement, so the labels must not sneak it back in. */}
            <StatTile
              label={
                direction === 'neutral'
                  ? t('metric.p95_neutral', 'Horní pásmo (p95)')
                  : direction === 'higher'
                    ? t('metric.worse_end_low', 'Horší konec (p5)')
                    : t('metric.worse_end_high', 'Horší konec (p95)')
              }
              value={direction === 'higher' ? worseTail : stats.p95}
              unit={unit}
              hint={ofDays}
            />
            <StatTile
              label={
                direction === 'neutral'
                  ? t('metric.peak_neutral', 'Špička')
                  : direction === 'higher'
                    ? t('metric.worst_low', 'Nejhorší')
                    : t('metric.worst_high', 'Nejhorší (špička)')
              }
              value={worstValue}
              unit={unit}
              hint={stats.realExtremes ? undefined : ofDays}
            />
            <StatTile
              label={
                detail?.metric.step ? t('metric.average_step', 'Průměrný přírůstek') : t('metric.average', 'Průměr')
              }
              value={stats.avg}
              unit={unit}
              hint={daySums ? ofDays : undefined}
            />
            <StatTile
              label={direction === 'neutral' ? t('metric.min_neutral', 'Minimum') : t('metric.best_high', 'Nejlepší')}
              value={direction === 'higher' ? stats.max : stats.min}
              unit={unit}
              hint={stats.realExtremes ? undefined : ofDays}
            />
            {/* A window with holes must say so - the chart shows breaks, the number
                says how many, and both come from the same points. */}
            <StatTile label={t('metric.gaps', 'Přerušení měření')} value={gapCount} unit={t('metric.gaps_unit', 'x')} />
            {/* Zero samples is "nothing was measured", which StatTile already
                renders as a dash - it must not read as a measured zero. */}
            <StatTile
              label={t('metric.samples', 'Měření v období')}
              value={sampleCount > 0 ? sampleCount : null}
              unit=""
            />
          </div>
        </Panel>
      )}

      {/* Is that good? Answered against a threshold somebody set, against the
          metric's own physical scale, or against this window - and it says
          which of the three, because they are not the same claim. */}
      {(signalRating || (verdict && verdict.kind !== 'none')) && (
        <Panel padding="sm" bodyClassName="flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs">
          <span className="font-semibold">{t('metric.is_it_good', 'Je to v pořádku?')}</span>
          {signalRating ? (
            <>
              <Pill tone={signalTone(signalRating.level)}>{signalLevelLabel(t, signalRating.level)}</Pill>
              <span className="text-muted-foreground">
                {signalAdvice(t, signalAdviceKey ?? signalRating.advice) ||
                  t('signal.nothing_to_do', 'Není co zlepšovat.')}
              </span>
            </>
          ) : (
            verdict && (
              <>
                <Pill tone={verdict.tone === 'neutral' ? 'info' : verdict.tone}>
                  {
                    {
                      threshold_ok: t('metric.verdict_threshold_ok', 'pod nastaveným prahem'),
                      threshold_warning: t('metric.verdict_threshold_warning', 'nad varovným prahem'),
                      threshold_critical: t('metric.verdict_threshold_critical', 'nad kritickým prahem'),
                      usual: t('metric.verdict_usual', 'v obvyklém rozmezí'),
                      unusual: t('metric.verdict_unusual', 'na horším konci období'),
                      none: t('metric.verdict_none', 'bez měřítka'),
                    }[verdict.kind]
                  }
                </Pill>
                <span className="text-muted-foreground">
                  {/* Each wording names the number it actually compared with. The
                      warning band is derived from the configured limit, and the
                      "unusual" verdict compares with the tail, not the median -
                      calling either "the usual value" stated a figure that was
                      by construction not that. */}
                  {verdict.against == null
                    ? t('metric.verdict_no_yardstick', 'Pro tuhle metriku není nastavený práh ani pevná stupnice.')
                    : verdict.kind === 'threshold_critical'
                      ? t(
                          'metric.verdict_against_limit',
                          { value: against },
                          `Porovnáno s limitem nastaveným u monitoru (${against}).`
                        )
                      : verdict.kind.startsWith('threshold')
                        ? t(
                            'metric.verdict_against_band',
                            {
                              band: against,
                              limit: formatMetricValue(verdict.configured ?? verdict.against, unit, lang, false),
                            },
                            'Porovnáno s varovným pásmem, které leží pod nastaveným limitem.'
                          )
                        : verdict.kind === 'unusual'
                          ? t(
                              'metric.verdict_against_tail',
                              { value: against },
                              `Horší konec období je ${against} a aktuální hodnota je za ním.`
                            )
                          : t(
                              'metric.verdict_against_window',
                              { value: against },
                              `Porovnáno se zvoleným obdobím, kde obvyklá hodnota je ${against}.`
                            )}
                </span>
              </>
            )
          )}
        </Panel>
      )}

      {/* Layer 2 - why. */}
      <Panel
        icon={LineChart}
        title={t('metric.chart_title', 'Průběh')}
        hint={detail ? `${detail.metric.label} · ${detail.monitor.name}` : undefined}
        bodyClassName="space-y-3"
      >
        {isAdmin && points.length > 0 && (
          <div className="flex items-center justify-end gap-2">
            {annMode && !annDraftTs && (
              <span className="text-muted-foreground text-2xs">
                {t('ann.mode_hint', 'Klikněte do grafu na okamžik, ke kterému poznámka patří')}
              </span>
            )}
            <Button
              size="sm"
              variant={annMode ? 'primary' : 'outline'}
              aria-pressed={annMode}
              onClick={() => {
                setAnnMode((m) => !m);
                setAnnDraft(null);
                setAnnError(null);
              }}
              className="gap-1.5 text-xs"
            >
              <PenLine className="size-3.5" />
              {annMode ? t('ann.mode_cancel', 'Zrušit režim poznámky') : t('ann.add', 'Přidat poznámku')}
            </Button>
          </div>
        )}

        {chartData && points.length > 0 ? (
          <div className={cn(annMode && 'cursor-crosshair')}>
            <MetricChart
              data={chartData}
              height={340}
              minimap={!['15m', '1h', '6h'].includes(range)}
              onZoom={onZoom}
              onPickTime={(ms) => {
                const at = Math.round(ms / 1000);
                if (annMode) {
                  // Another moment keeps what was typed, another metric does not.
                  if (annDraftTs === null) setAnnText('');
                  setAnnDraft({ of: subject, ts: at });
                  setAnnError(null);
                } else {
                  setPicked({ of: question, at });
                }
              }}
            />
          </div>
        ) : (
          <div className="text-muted-foreground grid h-[340px] place-items-center text-center text-xs">
            {seriesFailed ? (
              <ErrorState
                message={t('metric.series_failed', 'Měření se nepodařilo načíst.')}
                onRetry={() => setSeriesAttempt((n) => n + 1)}
              />
            ) : series === null ? (
              t('metric.loading', 'Načítám měření…')
            ) : (
              t('metric.no_data', 'Pro tuto metriku a období nejsou naměřená data')
            )}
          </div>
        )}

        {annDraftTs !== null && (
          <form
            className="space-y-2 rounded-lg border border-border p-3"
            onSubmit={(e) => {
              e.preventDefault();
              const note = annText.trim();
              if (!note || annBusy) return;
              setAnnBusy(true);
              setAnnError(null);
              appApi
                .saveAnnotation({
                  monitor_id: monId,
                  metric_key: metric,
                  timestamp: new Date(annDraftTs * 1000).toISOString(),
                  note,
                })
                .then(() => {
                  setAnnDraft(null);
                  setAnnText('');
                  setAnnMode(false);
                  loadAnnotations();
                })
                .catch((err: unknown) => {
                  setAnnError(
                    err instanceof Error ? err.message : t('ann.save_failed', 'Poznámku se nepodařilo uložit.')
                  );
                })
                .finally(() => setAnnBusy(false));
            }}
          >
            <p className="text-xs">
              {t('ann.at', 'Poznámka k okamžiku')}{' '}
              <span className="font-semibold tabular-nums">{new Date(annDraftTs * 1000).toLocaleString(locale)}</span>
            </p>
            <input
              autoFocus
              value={annText}
              onChange={(e) => setAnnText(e.target.value)}
              maxLength={500}
              placeholder={t('ann.placeholder', 'Co se v tu chvíli stalo (deploy, výměna disku, změna konfigurace…)')}
              className="w-full rounded-md border border-border bg-background px-2.5 py-1.5 text-xs max-sm:min-h-11 max-sm:text-base"
            />
            {annError && <ErrorState size="inline" message={annError} />}
            <div className="flex gap-2">
              <Button type="submit" size="sm" disabled={!annText.trim() || annBusy} className="text-xs">
                {annBusy ? t('common.saving', 'Ukládám…') : t('ann.save', 'Uložit poznámku')}
              </Button>
              <Button
                type="button"
                size="sm"
                variant="outline"
                className="text-xs"
                onClick={() => {
                  setAnnDraft(null);
                  setAnnError(null);
                }}
              >
                {t('common.cancel', 'Zrušit')}
              </Button>
            </div>
          </form>
        )}

        {/* The marks of the last month are there, those before it are not. */}
        {error && !eventsHere && (
          <ErrorState tone="warning" message={error} onRetry={() => setDetailAttempt((n) => n + 1)} />
        )}

        <div className="text-muted-foreground space-y-1 text-2xs">
          {/* A step series is stored as the increment itself (X8), so a
              bucket is a SUM. Said here, because the tiles and the daily
              points would otherwise read as averages of a level. */}
          {detail?.metric.step ? (
            <p>
              {t(
                'metric.step_note',
                'Jde o přírůstek od minulého hlášení - bod v grafu je součet za dané období, ne průměrná hodnota.'
              )}
            </p>
          ) : (
            detail?.metric.counter && (
              <p>
                {t(
                  'metric.counter_note',
                  'Jde o počítadlo - graf ukazuje přírůstek mezi měřeními, ne celkovou hodnotu. Po restartu zařízení se bod přeskočí, aby nevznikla špička, která se nestala.'
                )}
              </p>
            )
          )}
          {series?.resolution === 'daily' && dailyCoverage && (
            <p data-testid="metric-coverage">
              {t(
                'metric.daily_since',
                { period: range, date: dailyCoverage },
                `${range}: data od ${dailyCoverage}. Starší dny nejsou změřené, graf začíná až tam.`
              )}
            </p>
          )}
          {series?.resolution === 'daily' && (
            <p>
              {daySums
                ? t(
                    'metric.daily_note_step',
                    'Pro období delší než 30 dní je jeden bod denní součet - syrová měření se po 30 dnech mažou.'
                  )
                : t(
                    'metric.daily_note',
                    'Pro období delší než 30 dní je jeden bod denní průměr - syrová měření se po 30 dnech mažou.'
                  )}
            </p>
          )}
          {/* Counted inside the drawn window (charts-25): "12 za 30 dní" under a
              24-hour chart that shows one of them sent the reader looking for eleven. */}
          {eventsHere && eventsShown > 0 && (
            <p>
              {t(
                'metric.events_in_window',
                { count: eventsShown },
                `Vertical lines are events (${eventsShown} in the period shown). Hover to see which.`
              )}
            </p>
          )}
        </div>
      </Panel>

      {isResponse && <RegionsPanel key={monId} monitorId={monId} />}

      {/* Chart notes, or why they are not here. */}
      {((anns !== null && anns.length > 0) || annsError !== null) && (
        <Panel icon={StickyNote} title={t('ann.list_title', 'Poznámky v grafu')} bodyClassName="space-y-3">
          {annsError !== null && (
            <ErrorState message={annsError} onRetry={anns === null ? loadAnnotations : undefined} />
          )}
          <ul className="space-y-2 empty:hidden">
            {anns?.map((a) => (
              <li
                key={a.id}
                className="bg-inset flex items-start gap-3 rounded-lg border border-border px-3 py-2 text-xs"
              >
                <span className="text-muted-foreground shrink-0 tabular-nums">
                  {new Date(a.ts * 1000).toLocaleString(locale)}
                </span>
                <span className="min-w-0 flex-1 break-words">{a.note}</span>
                {a.author && <span className="text-muted-foreground shrink-0">{a.author}</span>}
                {isAdmin && (
                  <button
                    type="button"
                    aria-label={t('ann.delete', 'Smazat poznámku')}
                    title={t('ann.delete', 'Smazat poznámku')}
                    className="text-muted-foreground hover:text-destructive shrink-0 transition-colors"
                    onClick={() => {
                      setAnnsError(null);
                      appApi
                        .deleteAnnotation(a.id)
                        .then(loadAnnotations)
                        .catch((e: unknown) => setAnnsError(reasonOf(e)));
                    }}
                  >
                    <Trash2 className="size-3.5" />
                  </button>
                )}
              </li>
            ))}
          </ul>
          {anns !== null && anns.length > 0 && (
            <p className="text-muted-foreground text-2xs">
              {t(
                'ann.legend_note',
                'Poznámka má v grafu vlastní barvu. Výpadky a varování jsou plné červené čáry, ostatní události tečkované.'
              )}
            </p>
          )}
        </Panel>
      )}

      {(linesReplaceCharts || logLines === 'failed') && (
        <Panel
          data-testid="log-lines-card"
          icon={ScrollText}
          title={t('metric.log_lines_title', 'Chybové řádky z posledního hlášení')}
        >
          {logLines === 'failed' ? (
            <ErrorState
              message={t('metric.log_lines_failed', 'Řádky z logu se nepodařilo načíst.')}
              onRetry={loadLogLines}
            />
          ) : (
            logLines !== null && <LogErrorLines view={logLines} open />
          )}
        </Panel>
      )}

      {/* Rhythm, correlations and distribution. For a metric that sat still
          they add nothing, so they wait behind "Rozbor" with the reason. */}
      {constant ? (
        <details
          className="bg-card shadow-card panel-sheen rounded-xl border border-border px-5 py-3"
          data-testid="metric-analysis"
          onToggle={(e) => setAnalysisOpen(e.currentTarget.open)}
        >
          <summary className="cursor-pointer text-sm font-semibold">{t('metric.analysis', 'Rozbor')}</summary>
          <p className="text-muted-foreground mt-1 text-2xs leading-relaxed">
            {distinct === 1
              ? t(
                  'metric.analysis_constant',
                  'Hodnota se za celé období nezměnila: denní rytmus, rozložení ani souvislosti s jinými metrikami z ní nic nevyčtou.'
                )
              : t(
                  'metric.analysis_few',
                  { n: distinct },
                  `Only ${distinct} different values: the daily rhythm, the distribution and the correlations add little to the sentence above.`
                )}
          </p>
          {analysisOpen && <div className="mt-3 space-y-5">{analysis}</div>}
        </details>
      ) : (
        analysis
      )}

      {/* The "why" layer proper: a chart shows that CPU hit 90 % at 19:40 and
          nothing about what caused it. Only offered for metrics where a
          process can be the culprit. */}
      {(metric === 'cpu' || metric === 'ram') && detail && (
        <Panel icon={Crosshair} title={t('culprits.title', 'Co v tu chvíli běželo')} bodyClassName="space-y-3">
          {(pickedAt !== null || peakAt !== null) && (
            <p className="text-muted-foreground text-2xs">
              {pickedAt
                ? t(
                    'culprits.at_picked_when',
                    { when: new Date(pickedAt * 1000).toLocaleString(locale) },
                    `Okamžik vybraný v grafu: ${new Date(pickedAt * 1000).toLocaleString(locale)}. Klikněte jinam pro jiný.`
                  )
                : peakAt &&
                  t(
                    'culprits.at_peak_when',
                    { when: new Date(peakAt * 1000).toLocaleString(locale) },
                    `Špička zvoleného období: ${new Date(peakAt * 1000).toLocaleString(locale)}. Kliknutím do grafu se podíváte jinam.`
                  )}
            </p>
          )}
          {/* The question is "what caused that peak", so the peak is where this
              starts. It used to render nothing until the user discovered that
              the chart is clickable. */}
          <ProcessCulprits monitorId={monId} kind={metric === 'ram' ? 'ram' : 'cpu'} at={pickedAt ?? peakAt} />
        </Panel>
      )}

      {/* Protocol split. Deliberately its own block with a warning: `net` is
          measured on the WAN interface only, while the IPv4/IPv6 counters come
          from /proc/net/netstat and cover every interface including the LAN.
          Presenting them as parts of one number would show a sum that does not
          add up. */}
      {metric === 'net' && detail && protocolSplit.length > 0 && (
        <Panel icon={Network} title={t('metric.protocol_split', 'Podle protokolu')} bodyClassName="space-y-3">
          <div className="flex flex-wrap gap-2">
            {protocolSplit.map((r) => (
              <Link
                key={r.key}
                to={metricPath(detailId ?? monId, monId, r.key, range)}
                className="bg-inset hover:bg-raised focus-visible:ring-ring rounded-lg border border-border px-3 py-2 text-xs transition-colors focus-visible:ring-2 focus-visible:outline-none"
              >
                <span className="font-medium">{r.key === 'net_ipv4' ? 'IPv4' : 'IPv6'}</span>
                <span className="text-muted-foreground figure ml-2">{formatRate(r.latest, activeUnit, lang)}</span>
              </Link>
            ))}
          </div>
          <p className="text-muted-foreground text-2xs leading-relaxed">
            {t(
              'metric.protocol_split_note',
              'Tenhle graf měří provoz na WAN rozhraní, zatímco počty podle protokolu jdou přes všechna rozhraní včetně LAN. Součet IPv4 a IPv6 proto bývá vyšší a není to chyba měření.'
            )}
          </p>
        </Panel>
      )}

      {/* Layer 3 - what to do. Only metrics this device actually reports. */}
      {detail && detail.related.length > 0 && (
        <Panel icon={Activity} title={t('metric.related', 'Další metriky tohoto zařízení')} bodyClassName="space-y-3">
          <div className="flex flex-wrap gap-2">
            {relatedShown.map((r) => (
              <Link
                key={r.key}
                to={metricPath(detailId ?? monId, monId, r.key, range)}
                className="bg-inset hover:bg-raised focus-visible:ring-ring rounded-lg border border-border px-3 py-2 text-xs transition-colors focus-visible:ring-2 focus-visible:outline-none"
              >
                <span className="font-medium">{r.label}</span>
                <span className="text-muted-foreground figure ml-2">{formatMetricValue(r.latest, r.unit, lang)}</span>
              </Link>
            ))}
          </div>
          {relatedSorted.length > relatedShown.length && (
            <Button size="sm" variant="outline" className="text-xs" onClick={() => setRelatedAllFor(subject)}>
              {t('metric.related_all', { n: relatedSorted.length }, `All metrics (${relatedSorted.length})`)}
            </Button>
          )}
        </Panel>
      )}
    </div>
  );
}

/** A page-level StatBlock; unmeasured is a dash, never a zero. */
function StatTile({
  label,
  value,
  unit,
  delta,
  hint,
}: {
  label: string;
  value: number | null;
  unit: string;
  delta?: React.ComponentProps<typeof StatBlock>['delta'];
  hint?: string;
}) {
  const { lang } = useLanguage();
  // Through Intl (C-5): a raw number printed "Průměr 22.04 %" on a Czech page.
  return (
    <StatBlock
      label={label}
      value={value == null ? null : formatNumber(value, lang, 2)}
      secondary={unit || undefined}
      delta={delta}
      hint={hint}
    />
  );
}

/** Whether the measurements end well before the moment they were fetched. */
function stopsEarly(measured: Parameters<typeof medianStep>[0], at: number | null): boolean {
  if (at == null || measured.length === 0) return false;
  const step = medianStep(measured);
  // A lone sample has no rhythm to fall behind, so it says nothing about being late.
  return step != null && at - measured[measured.length - 1].t > holeAfter(step);
}

function UnitPicker({ value, onChange }: { value: RateUnit; onChange: (u: RateUnit) => void }) {
  const { t } = useLanguage();
  return (
    <label className="text-muted-foreground flex items-center gap-1.5 text-xs">
      {t('metric.unit', 'Jednotka')}
      <select
        value={value}
        onChange={(e) => onChange(e.target.value as RateUnit)}
        className="rounded-md border border-border bg-background px-2 py-1 text-xs max-sm:min-h-11 max-sm:text-base"
      >
        {RATE_UNITS.map((u) => (
          <option key={u} value={u}>
            {u}
          </option>
        ))}
      </select>
    </label>
  );
}

/** Related metrics listed before "Všechny metriky". */
const RELATED_SHOWN = 8;

const RANGES: MetricRange[] = ['15m', '1h', '6h', '24h', '7d', '30d', '90d', '1y'];

/**
 * How long a period lasts, in milliseconds - the offset that lays the previous
 * window over the current one. The long ranges are daily rollups whose windows
 * are not a fixed number of days, so they get no comparison rather than a
 * misaligned one. Nor does a month: what was measured is deleted after thirty
 * days, and the few hours left of the month before said nothing about it.
 */
function periodLengthMs(range: MetricRange): number | null {
  const minutes: Record<string, number> = { '15m': 15, '1h': 60, '6h': 360, '24h': 1440, '7d': 10080 };
  const m = minutes[range];
  return m == null ? null : m * 60_000;
}

/** What the server said about a request that failed. */
const reasonOf = (e: unknown) => (e instanceof Error ? e.message : String(e));

/**
 * The marks of what happened. The name and the weight of an event come from
 * its type: with a change of state the server records its reason alone, or
 * nothing, and the mark of a recovery read "status_changed_up".
 *
 * In a chart of days the events of one kind and one day are one mark, with
 * their count. An unsteady line made a fence of them.
 */
function chartEvents(
  events: MetricDetail['events'],
  daily: boolean,
  t: Parameters<typeof timelineTitle>[1]
): ChartEvent[] {
  const marks = new Map<string, ChartEvent & { n: number; name: string }>();
  events.forEach((e, i) => {
    const kind = daily ? `${new Date(e.t).toDateString()}|${e.type}` : String(i);
    const seen = marks.get(kind);
    if (seen) {
      seen.n += 1;
      seen.t = Math.min(seen.t, e.t);
      return;
    }
    const name = timelineTitle(e.type, t);
    marks.set(kind, {
      n: 1,
      name,
      t: e.t,
      label: e.label === e.type ? name : e.type.startsWith('status_changed_') ? `${name}: ${e.label}` : e.label,
      severity: ['down', 'warning'].includes(timelineSeverity(e.type)) ? 'alert' : 'info',
    });
  });
  return [...marks.values()].map(({ n, name, ...mark }) => (n > 1 ? { ...mark, label: `${n}× ${name}` } : mark));
}

/** A period from the address is user input: anything unknown falls back. */
function isKnownRange(value: string | null): value is MetricRange {
  return value !== null && (RANGES as string[]).includes(value);
}

/**
 * How far back to ask for chart notes so every note visible in the chart's
 * window is also in the list. Sub-day ranges still ask for a full day -
 * a note from this morning is worth seeing next to a 15-minute view.
 */
const RANGE_HOURS: Record<MetricRange, number> = {
  '15m': 24,
  '1h': 24,
  '6h': 24,
  '24h': 24,
  '7d': 7 * 24,
  '30d': 30 * 24,
  '90d': 90 * 24,
  '1y': 365 * 24,
};

/**
 * Stats are computed from the very points the chart draws - never another
 * window. Where a point is a day's average, the lowest and the highest number
 * come from the band the chart draws around it, and the average weighs each
 * day by how many times it was measured.
 */
function computeStats(
  points: { t: number; v: number | null }[],
  days: { t: number; min: number | null; max: number | null; samples: number }[]
): {
  current: number | null;
  avg: number | null;
  min: number | null;
  max: number | null;
  p50: number | null;
  p95: number | null;
  p99: number | null;
  p5: number | null;
  /** Whether min and max are readings, not the extremes of daily averages. */
  realExtremes: boolean;
} {
  const values = points.map((p) => p.v).filter((v): v is number => v != null);
  const drawn = extentOf(values);
  if (drawn === null) {
    return {
      current: null,
      avg: null,
      min: null,
      max: null,
      p50: null,
      p95: null,
      p99: null,
      p5: null,
      realExtremes: false,
    };
  }
  const band = extentOf(days.flatMap((d) => (d.min == null || d.max == null ? [] : [d.min, d.max])));
  const range = band ?? drawn;
  const times = new Map(days.map((d) => [d.t, d.samples]));
  let sum = 0;
  let weight = 0;
  for (const p of points) {
    if (p.v == null) continue;
    const n = times.get(p.t) || 1;
    sum += p.v * n;
    weight += n;
  }
  const round = (n: number) => Math.round(n * 100) / 100;
  const pct = (p: number) => {
    const v = percentile(values, p);
    return v == null ? null : round(v);
  };
  return {
    current: round(values[values.length - 1]),
    avg: round(sum / weight),
    min: round(range.min),
    max: round(range.max),
    // Percentiles from the SAME array as the tiles above, so a chart and its
    // numbers can never disagree. Average plus peak was the least informative
    // pair available for latency: one timeout owns the peak, the average hides
    // the tail.
    p50: pct(50),
    p95: pct(95),
    p99: pct(99),
    // The bad tail of a metric where MORE is better (signal strength, free
    // memory): there p95 is the good end and p5 is the one that hurts.
    p5: pct(5),
    realExtremes: band !== null,
  };
}

/**
 * Threshold bands. Drawn only when a threshold is actually set - otherwise a
 * coloured zone would pretend a limit nobody ever defined.
 */
function buildBands(
  detail: MetricDetail,
  sourceUnit: string,
  displayUnit: RateUnit | null,
  t: (key: string, fallback?: string) => string
): ChartData['bands'] {
  const { warning, critical } = detail.thresholds;
  if (critical === null) return undefined;

  // Thresholds are stored in the metric's own unit. When the chart is drawn in
  // a converted unit, the bands have to move with it - otherwise a 90 KB/s
  // limit would be painted at 90 Mb/s, marking a healthy link as critical.
  const scale = (v: number) => (displayUnit ? (convertRate(v, displayUnit) ?? v) : v);
  const crit = scale(critical);
  const top = sourceUnit === '%' ? 100 : crit * 2;
  const bands: NonNullable<ChartData['bands']> = [
    { from: crit, to: top, tone: 'critical', label: t('common.critical', 'Kritické') },
  ];
  if (warning !== null && warning < critical) {
    bands.unshift({ from: scale(warning), to: crit, tone: 'warning', label: t('common.warning', 'Varování') });
  }
  return bands;
}
