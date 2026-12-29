import * as React from 'react';
import type { EChartsCoreOption } from 'echarts/core';
import { Chart } from './chart';
import { withAlpha } from './color';
import { tooltipBase, tooltipHeader, tooltipRow, valueAxis } from './chart-style';
import { useChartTheme, usePrefersReducedMotion } from './use-chart-theme';
import type { MetricPoint, MetricTone } from '@/api/types';
import { useLanguage } from '@/context/language-context';
import { extentOf } from '@/lib/extent';
import { formatMetricValue, formatNumber } from '@/lib/metric-format';
import { percentile } from '@/lib/percentiles';

/**
 * Value histogram of the currently selected period.
 *
 * The line chart's average hides bimodality - a CPU that alternates between
 * 5 % idle and 95 % load averages to a calm-looking 50 %. The distribution
 * shows both humps. Computed client-side from the very points the line chart
 * draws (after unit conversion), so the two can never describe different data.
 *
 * Nulls are excluded, not counted as zero: an unmeasured moment has no value
 * to have a frequency.
 */
export function HistogramPanel({ points, unit, tone }: { points: MetricPoint[]; unit: string; tone: MetricTone }) {
  const theme = useChartTheme();
  const reducedMotion = usePrefersReducedMotion();
  const { t, lang } = useLanguage();
  const locale = lang === 'cs' ? 'cs-CZ' : 'en-GB';

  const histogram = React.useMemo(() => {
    const values = points.map((p) => p.v).filter((v): v is number => v != null);
    return values.length >= 2 ? buildHistogram(values, locale) : null;
  }, [points, locale]);

  // p95/p99 marked on the bars themselves: the shape shows where the mass is,
  // the markers show where the tail starts. Both come from the same values, so
  // they cannot disagree with the tiles above the chart.
  const marks = React.useMemo(() => {
    if (!histogram) return [];
    const values = points.map((p) => p.v).filter((v): v is number => v != null);
    return ([95, 99] as const)
      .map((p) => ({ p, value: percentile(values, p) }))
      .filter((m): m is { p: 95 | 99; value: number } => m.value != null)
      .map((m) => ({ p: m.p, value: m.value, bin: histogram.binOf(m.value) }));
  }, [histogram, points]);

  const option = React.useMemo<EChartsCoreOption | null>(() => {
    if (!histogram) return null;
    const color = theme.series[tone];
    const total = histogram.counts.reduce((s, c) => s + c, 0);

    const axisText = { color: theme.textMuted, fontSize: 10, fontFamily: theme.fontMono };

    return {
      animation: !reducedMotion,
      animationDuration: 300,
      grid: { top: 24, right: 12, bottom: 24, left: 44 },
      tooltip: {
        ...tooltipBase(theme),
        // The column is the target - no crosshair on a bar chart.
        trigger: 'item',
        formatter: (params: { dataIndex: number }) => {
          const count = histogram.counts[params.dataIndex];
          const share = formatMetricValue(total > 0 ? (count / total) * 100 : 0, '%', lang);
          return (
            tooltipHeader(theme, `${histogram.labels[params.dataIndex]} ${unit}`) +
            tooltipRow(theme, color, t('metric.hist_measurements', 'měření'), `${formatNumber(count, lang)} (${share})`)
          );
        },
      },
      xAxis: {
        type: 'category',
        data: histogram.labels,
        axisLine: { lineStyle: { color: theme.grid } },
        axisTick: { show: false },
        axisLabel: { ...axisText, hideOverlap: true },
      },
      // A count: measured from zero, no unit on the axis.
      yAxis: valueAxis(theme, { unit: '', locale }),
      series: [
        {
          type: 'bar' as const,
          data: histogram.counts,
          // Neighbouring bins touch in a histogram; a narrow gap keeps them
          // readable as separate bins without a stroke drawn around each.
          barCategoryGap: '12%',
          barMaxWidth: 24,
          itemStyle: {
            borderRadius: [4, 4, 0, 0],
            color: {
              type: 'linear' as const,
              x: 0,
              y: 0,
              x2: 0,
              y2: 1,
              colorStops: [
                { offset: 0, color },
                { offset: 1, color: withAlpha(color, 0.4) },
              ],
            },
          },
          emphasis: { itemStyle: { color } },
          markLine: marks.length
            ? {
                symbol: 'none' as const,
                silent: true,
                // Solid hairline: a dashed rule reads as a threshold or a projection.
                lineStyle: { color: theme.textMuted, type: 'solid' as const, width: 1, opacity: 0.7 },
                label: {
                  show: true,
                  formatter: '{b}',
                  ...axisText,
                  // Above the rule, level: rotated along it the label was clipped by the plot edge.
                  position: 'end' as const,
                },
                // Percentiles that fall into the same bin share one rule and one
                // label ("p95 · p99"); two labels on one rule printed over each other.
                data: [...new Set(marks.map((m) => m.bin))].map((bin) => {
                  const here = marks.filter((m) => m.bin === bin).map((m) => `p${m.p}`);
                  // p95 leaves the space above its rule to p99 in the next bin,
                  // and both on the last one would run out of the chart.
                  const left = here.length === 1 ? here[0] === 'p95' : bin > histogram.labels.length / 2;
                  return {
                    xAxis: bin,
                    name: here.join(' · '),
                    label: { align: left ? ('right' as const) : undefined },
                  };
                }),
              }
            : undefined,
        },
      ],
    };
  }, [histogram, marks, theme, reducedMotion, unit, t, tone, locale, lang]);

  if (!histogram || !option) {
    return (
      <p className="text-muted-foreground grid h-32 place-items-center text-xs">
        {t('metric.hist_empty', 'Pro histogram je ve zvoleném období příliš málo měření')}
      </p>
    );
  }

  return (
    <Chart
      key={theme.key}
      option={option}
      height={180}
      ariaLabel={t('metric.hist_aria', 'Histogram naměřených hodnot')}
      summary={describeHistogram(histogram, unit, marks, lang, t)}
      table={{
        columns: [unit, t('metric.hist_measurements', 'měření')],
        rows: histogram.labels.map((label, i) => [label, String(histogram.counts[i])]),
      }}
    />
  );
}

interface Histogram {
  labels: string[];
  counts: number[];
  /** Index of the bar a value falls into - used to place the percentile marks. */
  binOf: (value: number) => number;
}

/** What measurements come in, from whole numbers down to thousandths. */
const GRIDS = [1, 0.5, 0.1, 0.05, 0.01, 0.001];

/** How far off a whole number a division may end: 10.1 / 0.1 is 100.99999999999999. */
const NEARLY = 1e-6;

const isWhole = (x: number) => Math.abs(x - Math.round(x)) < NEARLY;

/**
 * Bins with a "nice" width (1/2/5 × 10^k), edges aligned to it. Rounded bin
 * counts read better than mathematically optimal ones - "40–45" beats
 * "41.3–46.7" on an axis.
 *
 * Never narrower than the step of the measurement itself. A sensor of whole
 * degrees cannot fill a bin half a degree wide, so every other one stood empty
 * and a calm temperature looked like one that jumps between two modes.
 */
export function buildHistogram(values: number[], locale: string): Histogram {
  // The bin edges in the page's number format: "0,5–1" on a Czech page.
  const format = (v: number, digits: number) =>
    new Intl.NumberFormat(locale, { maximumFractionDigits: digits, useGrouping: false }).format(v);
  const { min, max } = extentOf(values) ?? { min: 0, max: 0 };

  if (min === max) {
    // Every measurement identical - one bar says so honestly.
    return { labels: [format(min, 2)], counts: [values.length], binOf: () => 0 };
  }

  const targetBins = Math.max(6, Math.min(24, Math.ceil(Math.sqrt(values.length))));
  const grid = GRIDS.find((g) => values.every((v) => isWhole(v / g))) ?? 0;
  const width = Math.max((max - min) / targetBins, grid) * (1 - NEARLY);
  const mag = 10 ** Math.floor(Math.log10(width));
  const step = [1, 2, 5, 10].map((m) => m * mag).find((s) => s >= width) ?? 10 * mag;

  const at = (value: number) => Math.floor(value / step + NEARLY);
  const first = at(min);
  const last = at(max) - first;
  const counts = new Array<number>(last + 1).fill(0);
  for (const v of values) counts[at(v) - first] += 1;

  const digits = Math.max(0, Math.ceil(-Math.log10(step)));
  // A bin that can hold one value only is named by it: each of them when the
  // step is that of the data, and the last one when the highest value stands
  // on its edge, which would otherwise read "100–105 %".
  const single = values.every((v) => isWhole(v / step));
  const labels = counts.map((_, i) => {
    const from = format((first + i) * step, digits);
    const alone = single || (i === last && isWhole(max / step));
    return alone ? from : `${from}–${format((first + i + 1) * step, digits)}`;
  });

  return { labels, counts, binOf: (value: number) => Math.min(last, Math.max(0, at(value) - first)) };
}

/** Text alternative - the canvas is invisible to a screen reader. */
function describeHistogram(
  h: Histogram,
  unit: string,
  marks: { p: number; value: number }[],
  lang: string,
  t: (key: string, params?: Record<string, string | number> | string, fallback?: string) => string
): string {
  const top = h.counts.indexOf(Math.max(...h.counts));
  const main = t(
    'metric.hist_summary',
    { band: h.labels[top], unit, count: h.counts[top] },
    `Histogram: nejčastější pásmo ${h.labels[top]} ${unit} (${h.counts[top]}×).`
  );
  const tail = marks.map((m) => `p${m.p} ${formatMetricValue(m.value, unit, lang, false)}`).join(', ');
  return tail ? `${main} ${tail}.` : main;
}
