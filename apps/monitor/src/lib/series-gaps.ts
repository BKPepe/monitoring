import type { MetricPoint } from '@/api/types';

/**
 * Makes a hole in the data visible as a hole.
 *
 * Both metric endpoints select only rows that HAVE a value (`AND <col> IS NOT
 * NULL`), so a three-hour agent outage arrives as two neighbouring points and
 * the chart draws one straight line across it - a measurement nobody made.
 * This inserts an explicit `null` sample into every suspicious hole, which is
 * what `connectNulls: false` needs in order to break the line.
 *
 * The expected cadence is taken from the data itself (the median step), so it
 * works for a per-minute check and for a daily rollup alike, and a chart is
 * never torn by ordinary scheduler jitter.
 */
/** No gap is ever declared below this many milliseconds. */
const FLOOR_MS = 90_000;

/** How many steps on each side define the local cadence. */
const LOCAL_WINDOW = 5;

/** A series of days. The day the clocks go forward has 23 hours. */
export const isDaily = (step: number) => step >= 23 * 3_600_000;

/**
 * How far apart two samples have to be for a hole between them, at a given
 * cadence. Reports are late now and then, so it takes two and a half steps.
 * Days never are, the change of time moves one by an hour. One day without a
 * report makes a step of two and used to pass for the ordinary cadence.
 */
export function holeAfter(step: number): number {
  return isDaily(step) ? step * 1.5 : Math.max(step * 2.5, FLOOR_MS);
}

/** Median step between consecutive samples; null when there is nothing to measure. */
export function medianStep(points: MetricPoint[]): number | null {
  if (points.length < 2) return null;
  const steps: number[] = [];
  for (let i = 1; i < points.length; i++) {
    const step = points[i].t - points[i - 1].t;
    if (step > 0) steps.push(step);
  }
  return medianOf(steps);
}

/**
 * @returns The same points with a `{ v: null }` marker inserted inside every
 *   hole (holeAfter). The original samples are never moved, dropped or
 *   altered - the only thing added says "nothing here".
 */
export function insertGaps(points: MetricPoint[]): MetricPoint[] {
  const steps: number[] = [];
  for (let i = 1; i < points.length; i++) {
    steps.push(points[i].t - points[i - 1].t);
  }
  const global = medianStep(points);
  if (global == null) return points;

  const out: MetricPoint[] = [];
  for (let i = 0; i < points.length; i++) {
    const point = points[i];
    const prev = points[i - 1];
    // A step within the floor is a gap at no cadence. Nearly all of them are,
    // and looking for the cadence around each took a month of a device seconds.
    if (prev && prev.v != null && point.v != null && point.t - prev.t > FLOOR_MS) {
      // The cadence is measured LOCALLY: when the schedule changes inside the
      // window - the cron was retimed, the agent's interval edited - a single
      // global median makes every ordinary step of the slower era look like an
      // outage and shreds the chart into hundreds of false breaks.
      const local = medianOf(neighbourSteps(steps, i - 1, LOCAL_WINDOW)) ?? global;
      if (point.t - prev.t > holeAfter(local)) {
        out.push({ t: prev.t + local, v: null });
      }
    }
    out.push(point);
  }
  return out;
}

/**
 * Brings series that are drawn on top of each other onto one list of times.
 *
 * ECharts adds the n-th point of the upper one to the n-th point of the lower
 * one and never looks at the time. After an hour without the backup modem a
 * download of the main line was drawn an hour later, as if the backup had
 * carried it.
 *
 * What one of them did not measure is null in that one only. A hole is marked
 * where none of them has anything, so a link that is away tears its own band
 * and leaves the other one whole.
 */
export function onOneTimeline(series: MetricPoint[][]): MetricPoint[][] {
  const measured = series.map((points) => new Map(points.filter((p) => p.v != null).map((p) => [p.t, p.v])));
  const times = [...new Set(measured.flatMap((values) => [...values.keys()]))].sort((a, b) => a - b);
  const marked = insertGaps(times.map((t) => ({ t, v: 0 })));
  return measured.map((values) => marked.map(({ t }) => ({ t, v: values.get(t) ?? null })));
}

/** Steps around index `at`, used to judge one hole against its own era. */
function neighbourSteps(steps: number[], at: number, window: number): number[] {
  const from = Math.max(0, at - window);
  const to = Math.min(steps.length, at + window + 1);
  return steps.slice(from, to).filter((s) => s > 0);
}

function medianOf(values: number[]): number | null {
  if (values.length === 0) return null;
  const sorted = [...values].sort((a, b) => a - b);
  const mid = Math.floor(sorted.length / 2);
  return sorted.length % 2 === 1 ? sorted[mid] : (sorted[mid - 1] + sorted[mid]) / 2;
}
