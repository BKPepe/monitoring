// @vitest-environment jsdom
import { createElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render } from '@testing-library/react';
import * as echarts from 'echarts';

/** What the panel hands to ECharts. */
const handed: { option?: Record<string, any>; summary?: string } = {};
vi.mock('./chart', () => ({
  Chart: (props: { option: Record<string, any>; summary: string }) => {
    Object.assign(handed, props);
    return null;
  },
}));

import { LanguageProvider } from '@/context/language-context';
import { buildHistogram, HistogramPanel } from './histogram-panel';

afterEach(cleanup);

/** R304: the bin edges had no locale, "0.5–1" on a Czech page. */
describe('buildHistogram', () => {
  const values = [0.2, 0.4, 0.6, 0.9, 1.3, 1.7, 2.2];

  it('writes the bin edges in the page number format', () => {
    expect(buildHistogram(values, 'cs-CZ').labels).toContain('0,5–1');
    expect(buildHistogram(values, 'en-GB').labels).toContain('0.5–1');
  });

  it('a whole number stays whole', () => {
    expect(buildHistogram([3, 3], 'cs-CZ').labels).toEqual(['3']);
  });
});

/**
 * Below the chart stands "two peaks mean two modes". Half of the bins of a
 * calm sensor used to be empty or doubled, so it had peaks nobody measured:
 * a bin was narrower than the step of the data, and 10.1 fell into the bin of
 * 10.0 because of the last digit of a division.
 */
describe('buildHistogram draws no peaks that are not in the data', () => {
  /** Each value from `from` to `to` measured `times` times. */
  const evenly = (from: number, to: number, step: number, times: number) =>
    Array.from({ length: Math.round((to - from) / step) + 1 }, (_, i) => Number((from + i * step).toFixed(3))).flatMap(
      (v) => new Array<number>(times).fill(v)
    );

  it('tenths of a per cent measured equally often give equal bins', () => {
    const { labels, counts } = buildHistogram(evenly(10, 12, 0.1, 68), 'cs-CZ');
    expect(counts).toEqual(new Array(21).fill(68));
    expect(labels.slice(0, 3)).toEqual(['10', '10,1', '10,2']);
    expect(labels.at(-1)).toBe('12');
  });

  it('whole degrees have a bin each and none between them', () => {
    const { labels, counts } = buildHistogram(evenly(54, 59, 1, 240), 'cs-CZ');
    expect(labels).toEqual(['54', '55', '56', '57', '58', '59']);
    expect(counts).toEqual(new Array(6).fill(240));
  });

  it('so do negative ones', () => {
    const { labels, counts } = buildHistogram(evenly(-101, -95, 1, 100), 'en-GB');
    expect(labels).toEqual(['-101', '-100', '-99', '-98', '-97', '-96', '-95']);
    expect(counts).toEqual(new Array(7).fill(100));
  });

  it('a wider bin holds as many values as the next, and the highest one has a bin of its own', () => {
    const { labels, counts } = buildHistogram(evenly(40, 100, 1, 20), 'cs-CZ');
    expect(labels.slice(-2)).toEqual(['95–100', '100']);
    expect(counts).toEqual([...new Array(12).fill(100), 20]);
  });

  it('two real modes stay two', () => {
    const { labels, counts } = buildHistogram([...evenly(3, 7, 0.1, 9), ...evenly(92, 96, 0.1, 9)], 'cs-CZ');
    const busy = labels.filter((_, i) => counts[i] > 0);
    expect(busy).toEqual(['0–5', '5–10', '90–95', '95–100']);
    expect(labels).toHaveLength(20);
  });

  it('the mark of a percentile stands in the bin of its value', () => {
    const { labels, binOf } = buildHistogram(evenly(10, 12, 0.1, 68), 'en-GB');
    for (const value of [10, 10.1, 10.6, 11.9, 12]) expect(labels[binOf(value)]).toBe(String(value));
  });

  it('a very narrow range keeps its decimals', () => {
    const { labels } = buildHistogram([12.341, 12.342, 12.344, 12.345], 'en-GB');
    expect(labels).toEqual(['12.341', '12.342', '12.343', '12.344', '12.345']);
  });
});

function draw(values: number[]) {
  window.matchMedia = (() => ({ matches: false, addEventListener() {}, removeEventListener() {} })) as never;
  const points = values.map((v, i) => ({ t: i * 60_000, v }));
  render(
    createElement(LanguageProvider, null, createElement(HistogramPanel, { points, unit: '%', tone: 'cpu' as const }))
  );
}

it('a Czech page writes its numbers with a comma, in the box under the pointer and in the spoken summary', () => {
  draw([...new Array<number>(7).fill(1.5), 2.5]);
  expect(handed.option?.tooltip.formatter({ dataIndex: 0 })).toContain('7 (87,5 %)');
  expect(handed.summary).toContain('p95 2,5 %, p99 2,5 %');
});

describe('the marks of p95 and p99', () => {
  /** Where each mark is written on a phone: its text with the left and the right edge, six pixels a character. */
  const written = (values: number[]) => {
    draw(values);
    const phone = echarts.init(null, null, { renderer: 'svg', ssr: true, width: 320, height: 180 });
    phone.setOption({ ...handed.option, animation: false });
    const found = [
      ...phone.renderToSVGString().matchAll(/text-anchor="(\w+)"[^>]*translate\(([\d.]+) [^>]*>(p9[^<]*)</g),
    ];
    phone.dispose();
    return found.map(([, anchor, x, text]) => {
      const wide = text.length * 6;
      const left = Number(x) - (anchor === 'end' ? wide : anchor === 'middle' ? wide / 2 : 0);
      return { text, left, right: left + wide };
    });
  };
  const evenly = Array.from({ length: 1000 }, (_, i) => i % 24);

  it('both on the last bin fit into the chart', () => {
    const marks = written([...evenly, ...new Array<number>(200).fill(24)]);
    expect(marks.map((m) => m.text)).toEqual(['p95 · p99']);
    expect(marks[0].right).toBeLessThanOrEqual(320);
  });

  it('two on neighbouring bins are not printed over each other', () => {
    const marks = written([...evenly, ...new Array<number>(30).fill(24)]).sort((a, b) => a.left - b.left);
    expect(marks.map((m) => m.text)).toEqual(['p95', 'p99']);
    expect(marks[0].right).toBeLessThanOrEqual(marks[1].left);
  });
});
