import { describe, expect, it } from 'vitest';
import { insertGaps, medianStep, onOneTimeline } from './series-gaps';

/** How many gap markers insertGaps added. */
const countGaps = (points: Parameters<typeof insertGaps>[0]) => insertGaps(points).length - points.length;

const minute = 60_000;
const at = (minutes: number, v: number | null = 1) => ({ t: minutes * minute, v });

describe('medianStep', () => {
  it('reads the cadence from the data', () => {
    expect(medianStep([at(0), at(1), at(2), at(3)])).toBe(minute);
  });

  it('has no cadence to report for a single point', () => {
    expect(medianStep([at(0)])).toBeNull();
    expect(medianStep([])).toBeNull();
  });

  it('ignores duplicate timestamps rather than dividing by a zero step', () => {
    expect(medianStep([at(0), at(0), at(1), at(2)])).toBe(minute);
  });
});

describe('insertGaps', () => {
  it('leaves an evenly sampled series untouched', () => {
    const points = [at(0), at(1), at(2), at(3)];
    expect(insertGaps(points)).toHaveLength(4);
  });

  // The rule this whole module exists for: a hole must not be drawn as a line.
  it('marks a hole with an explicit null', () => {
    const points = [at(0), at(1), at(2), at(180), at(181)];
    const out = insertGaps(points);
    expect(out).toHaveLength(6);
    const marker = out[3];
    expect(marker.v).toBeNull();
    expect(marker.t).toBe(3 * minute);
  });

  it('never moves, drops or rewrites a measured sample', () => {
    const points = [at(0, 10), at(1, 11), at(240, 12)];
    const measured = insertGaps(points).filter((p) => p.v != null);
    expect(measured).toEqual(points);
  });

  // A per-minute check that arrives a few seconds late is not an outage.
  it('does not tear on scheduler jitter', () => {
    const points = [
      { t: 0, v: 1 },
      { t: 61_000, v: 1 },
      { t: 118_000, v: 1 },
      { t: 185_000, v: 1 },
    ];
    expect(countGaps(points)).toBe(0);
  });

  // A check every ten seconds that skips a minute was late, not away.
  it('calls nothing under a minute and a half a hole, however dense the series is', () => {
    const dense = [0, 10, 20, 30, 40, 100, 110, 120, 220, 230, 240].map((s) => ({ t: s * 1000, v: 1 }));
    expect(
      insertGaps(dense)
        .filter((p) => p.v == null)
        .map((p) => p.t / 1000)
    ).toEqual([130]);
  });

  // A daily rollup steps by 24 hours; that must not read as a gap.
  it('scales to a daily series', () => {
    const day = 86_400_000;
    const daily = [0, 1, 2, 3, 4].map((d) => ({ t: d * day, v: 5 }));
    expect(countGaps(daily)).toBe(0);
    const withHole = [...daily, { t: 10 * day, v: 5 }];
    expect(countGaps(withHole)).toBe(1);
  });

  // The server sends no row for a day nobody reported on, and two and a half
  // steps let the line run straight over it.
  it('one missing day is a hole, on the day that is missing', () => {
    const day = 86_400_000;
    const days = [0, 1, 2, 4, 5, 6].map((d) => ({ t: d * day, v: 5 }));
    expect(insertGaps(days).filter((p) => p.v == null)).toEqual([{ t: 3 * day, v: null }]);
  });

  it('the change of time makes no hole between days', () => {
    // Local midnights around the last Sunday of March and of October.
    const hours = [0, 24, 47, 71, 95, 120, 144];
    expect(countGaps(hours.map((h) => ({ t: h * 60 * minute, v: 5 })))).toBe(0);
  });

  it('does not mark a hole that already ends in a null', () => {
    const points = [at(0), at(1), { t: 300 * minute, v: null }, at(301)];
    expect(countGaps(points)).toBe(0);
  });

  // A cron retimed inside the window used to shred the chart: the global median
  // was the fast era's step, so every ordinary slow step read as an outage.
  it('follows a cadence change instead of calling it a run of outages', () => {
    const fast = Array.from({ length: 30 }, (_, i) => ({ t: i * minute, v: 1 }));
    const slowStart = 30 * minute;
    const slow = Array.from({ length: 30 }, (_, i) => ({ t: slowStart + i * 10 * minute, v: 1 }));
    const out = insertGaps([...fast, ...slow]);
    // At most the one break where the cadence actually changed - not thirty.
    expect(out.length - 60).toBeLessThanOrEqual(1);
  });

  it('still marks a real outage inside a slow cadence', () => {
    const slow = [0, 10, 20, 30, 200, 210].map((m) => ({ t: m * minute, v: 1 }));
    expect(countGaps(slow)).toBe(1);
  });

  it('has nothing to do without a cadence', () => {
    expect(insertGaps([at(0)])).toHaveLength(1);
    expect(insertGaps([])).toHaveLength(0);
  });
});

describe('onOneTimeline', () => {
  const minutes = (from: number, to: number, v: number) => Array.from({ length: to - from }, (_, i) => at(from + i, v));

  it('gives every series the same times, with null where it measured nothing', () => {
    const wan = minutes(0, 10, 40);
    const lte = [...minutes(0, 3, 1), ...minutes(8, 10, 1)];
    const [a, b] = onOneTimeline([wan, lte]);
    expect(a).toEqual(wan);
    expect(b.map((p) => p.t)).toEqual(a.map((p) => p.t));
    expect(b.map((p) => p.v)).toEqual([1, 1, 1, null, null, null, null, null, 1, 1]);
  });

  // The source marks a hole of one series near its last sample. The other one
  // was measured around that moment and must not be torn there.
  it('a marker of one series tears no hole into the other', () => {
    const wan = minutes(0, 60, 40);
    const lte = [...minutes(0, 10, 1), at(9.5, null), ...minutes(41, 60, 1)];
    expect(onOneTimeline([wan, lte])[0]).toEqual(wan);
  });

  it('marks a hole of all of them once, at the same place', () => {
    const both = [...minutes(0, 10, 5), ...minutes(100, 110, 5)];
    const [a, b] = onOneTimeline([both, both.slice(0, -1)]);
    expect(a.filter((p) => p.v === null)).toEqual([at(10, null)]);
    expect(b.filter((p) => p.v === null)).toEqual([at(10, null), at(109, null)]);
  });

  it('has nothing to do for series without a value', () => {
    expect(onOneTimeline([[], [at(0, null)]])).toEqual([[], []]);
  });
});
