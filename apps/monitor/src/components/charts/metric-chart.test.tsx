// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import * as echarts from 'echarts';
import type { ChartData } from '@/api/types';

/**
 * What MetricChart hands to ECharts, captured at the boundary: the canvas
 * itself cannot be inspected in jsdom, but every honesty rule is decided in
 * the option - so that is what is checked.
 */
const captured: { option: Record<string, any>; summary?: string }[] = [];
vi.mock('./chart', () => ({
  Chart: (props: { option: Record<string, any>; summary?: string }) => {
    captured.push({ option: props.option, summary: props.summary });
    return null;
  },
}));

const { MetricChart } = await import('./metric-chart');
const { LanguageProvider } = await import('@/context/language-context');

const NOW = Date.UTC(2026, 8, 25, 12, 0, 0);
const MIN = 60_000;
const DAY = 24 * 60 * MIN;

beforeEach(() => {
  captured.length = 0;
  vi.useFakeTimers({ now: NOW, toFake: ['Date'] });
  window.matchMedia = ((q: string) => ({
    matches: false,
    media: q,
    addEventListener: () => {},
    removeEventListener: () => {},
  })) as unknown as typeof window.matchMedia;
  // The chart reads its colours from the CSS tokens, as in the browser.
  const root = document.documentElement.style;
  root.setProperty('--chart-cpu', '#123456');
  root.setProperty('--chart-memory', '#654321');
  root.setProperty('--card', '#f7f8fa');
  root.setProperty('--chart-glow', '0');
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

function chart(points: { t: number; v: number | null }[], extra: Partial<ChartData> = {}): ChartData {
  return {
    id: 'cpu',
    title: 'CPU',
    yMax: 100,
    yMin: 0,
    series: [{ key: 'cpu', label: 'CPU', unit: '%', tone: 'cpu', points }],
    ...extra,
  };
}

function draw(data: ChartData, extra: { minimap?: boolean } = {}) {
  render(
    <LanguageProvider>
      <MetricChart data={data} {...extra} />
    </LanguageProvider>
  );
  return captured[captured.length - 1];
}

const minutes = (n: number, v: (i: number) => number | null, end = NOW) =>
  Array.from({ length: n }, (_, i) => ({ t: end - (n - 1 - i) * MIN, v: v(i) }));

describe('MetricChart option', () => {
  it('series colours are the CSS tokens, not constants', () => {
    const { option } = draw(
      chart(
        minutes(10, (i) => i),
        {
          series: [
            { key: 'a', label: 'A', unit: '%', tone: 'cpu', points: minutes(10, (i) => i) },
            { key: 'b', label: 'B', unit: '%', tone: 'memory', points: minutes(10, (i) => i) },
          ],
        }
      )
    );
    const lines = option.series.filter((s: { type: string }) => s.type === 'line');
    expect(lines.map((s: { lineStyle: { color: string } }) => s.lineStyle.color)).toEqual(['#123456', '#654321']);
  });

  it('draws one y-axis, even with two series', () => {
    const { option } = draw(
      chart([], {
        series: [
          { key: 'a', label: 'A', unit: 'Mbit/s', tone: 'network', points: minutes(10, (i) => i * 100) },
          { key: 'b', label: 'B', unit: 'Mbit/s', tone: 'memory', points: minutes(10, (i) => i) },
        ],
      })
    );
    expect(Array.isArray(option.yAxis)).toBe(false);
  });

  it('keeps a null as a gap and prints it as a dash in the tooltip', () => {
    const points = minutes(10, (i) => (i === 5 ? null : 20 + i));
    const { option } = draw(chart(points));
    const line = option.series.find((s: { name: string }) => s.name === 'CPU');
    expect(line.data[5]).toEqual([points[5].t, null]);
    expect(line.connectNulls).toBe(false);

    const html: string = option.tooltip.formatter([
      { seriesName: 'CPU', value: [points[5].t, null], axisValue: points[5].t },
    ]);
    expect(html).toContain('—');
    expect(html).not.toMatch(/>0 %</);
  });

  it('marks the newest sample only while it is fresh', () => {
    const fresh = draw(chart(minutes(10, (i) => i)));
    expect(fresh.option.series.find((s: { name: string }) => s.name === 'CPU').markPoint).toBeDefined();

    cleanup();
    // The agent stopped three hours ago: the last value is history, not "now".
    const stale = draw(chart(minutes(10, (i) => i, NOW - 3 * 60 * MIN)));
    expect(stale.option.series.find((s: { name: string }) => s.name === 'CPU').markPoint).toBeUndefined();
  });

  it('the screen-reader summary counts only measured points and says when nothing was measured', () => {
    const { summary } = draw(
      chart([], {
        series: [
          { key: 'a', label: 'A', unit: '%', tone: 'cpu', points: minutes(4, (i) => [10, null, 30, null][i]) },
          { key: 'b', label: 'B', unit: '%', tone: 'memory', points: minutes(3, () => null) },
        ],
      })
    );
    expect(summary).toContain('minimum 10 %');
    expect(summary).toContain('průměr 20 %');
    expect(summary).toContain('B: žádná data');
  });
});

describe('two links in one stack', () => {
  /** What ECharts makes of it: the top of the backup's band at each time, and where the band stands. */
  function backupBand(wan: (number | null)[], lte: (number | null)[]) {
    // As the server sends them: a report without a value of one link leaves it out.
    const points = (values: (number | null)[]) =>
      values.flatMap((v, i) => (v === null ? [] : [{ t: NOW - (values.length - i) * MIN, v }]));
    const { option } = draw(
      chart([], {
        yMax: null,
        stacked: true,
        series: [
          { key: 'net', label: 'WAN', unit: 'B', tone: 'cpu', points: points(wan) },
          { key: 'net_lte', label: 'LTE', unit: 'B', tone: 'memory', points: points(lte) },
        ],
      })
    );
    const real = echarts.init(null, null, { renderer: 'svg', ssr: true, width: 600, height: 200 }) as any;
    real.setOption({ ...option, animation: false });
    const band = real.getModel().getSeriesByIndex(1).getData();
    const dims = ['stackResultDimension', 'stackedOverDimension'].map((d) => band.getCalculationInfo(d));
    const byTime = new Map<number, (number | null)[]>();
    for (let i = 0; i < band.count(); i++) {
      byTime.set(
        band.get(band.mapDimension('x'), i),
        dims.map((d) => (Number.isNaN(band.get(d, i)) ? null : band.get(d, i)))
      );
    }
    real.dispose();
    return wan.map((_, i) => byTime.get(NOW - (wan.length - i) * MIN));
  }

  // ECharts adds the n-th point to the n-th point. Without the modem for three
  // reports a download of the main line was drawn on the backup's band later.
  it('the backup stands on what the main line carried at the same moment', () => {
    const wan = [40, 40, 40, 40, 40, 900, 900, 40, 40, 40];
    const lte = [1, null, null, null, 1, 1, 1, 1, 1, 1];
    expect(backupBand(wan, lte)).toEqual([
      [41, 40],
      [null, null],
      [null, null],
      [null, null],
      [41, 40],
      [901, 900],
      [901, 900],
      [41, 40],
      [41, 40],
      [41, 40],
    ]);
  });

  it('what the backup carried stays in sight while the main line has no value', () => {
    expect(backupBand([40, null, null, null, 40], [1, 300, 310, 320, 1])).toEqual([
      [41, 40],
      [300, null],
      [310, null],
      [320, null],
      [41, 40],
    ]);
  });
});

type Line = Record<string, any>;
const firstLine = (option: Record<string, any>): Line =>
  option.series.find((s: Line) => s.type === 'line' && !String(s.name).startsWith('__range'));

describe('MetricChart: co graf smí tvrdit (C-5)', () => {
  it('osu x připne na zvolené okno a ticho na konci vystínuje „bez dat od“ (charts-02)', () => {
    const window = { from: NOW - 24 * 60 * MIN, to: NOW };
    // The agent's last report is three hours old; the axis still ends now.
    const { option } = draw(
      chart(
        minutes(10, (i) => i, NOW - 3 * 60 * MIN),
        { window }
      )
    );
    expect(option.xAxis.min).toBe(window.from);
    expect(option.xAxis.max).toBe(window.to);
    const tail = firstLine(option).markArea.data.find((d: Line[]) => String(d[0].name).startsWith('bez dat od'));
    expect(tail?.[0].label.show).toBe(true);
  });

  /** What the grey end says, null when there is none. */
  const silence = (points: { t: number; v: number }[], days: number) => {
    const { option } = draw(chart(points, { window: { from: NOW - days * DAY, to: NOW } }));
    const areas = (firstLine(option).markArea?.data ?? []) as Line[][];
    return areas.find((d) => String(d[0].name).startsWith('bez dat od'))?.[0] ?? null;
  };
  const local = (month: number, day: number, hour = 0) => new Date(2026, month - 1, day, hour).getTime();

  it('ticho z jiného dne má v popisku i ten den, dnešní jen hodinu', () => {
    const until = (end: number) => Array.from({ length: 10 }, (_, i) => ({ t: end - (9 - i) * MIN, v: i }));
    expect(silence(until(local(9, 22, 14)), 7)?.name).toBe('bez dat od 22. 9. 14:00');
    cleanup();
    expect(silence(until(local(9, 25, 8)), 7)?.name).toBe('bez dat od 8:00');
  });

  it('za denním bodem začíná ticho až dalším dnem a popisek je den', () => {
    const days = Array.from({ length: 20 }, (_, i) => ({ t: local(9, 1 + i), v: i }));
    const tail = silence(days, 90);
    expect(tail?.name).toBe('bez dat od 21. 9.');
    expect(tail?.xAxis).toBe(local(9, 21));
  });

  it('popisek krátkého ticha se vejde do grafu i na telefonu', () => {
    const days = Array.from({ length: 88 }, (_, i) => ({ t: local(6, 28 + i), v: i }));
    const { option } = draw(chart(days, { window: { from: NOW - 90 * DAY, to: NOW } }));
    const phone = echarts.init(null, null, { renderer: 'svg', ssr: true, width: 320, height: 260 });
    phone.setOption({ ...option, animation: false } as echarts.EChartsCoreOption);
    const caption = phone
      .renderToSVGString()
      .match(/text-anchor="(\w+)"[^>]*translate\(([\d.]+) [^>]*>(bez dat od[^<]*)</);
    phone.dispose();
    const [, anchor, x, text] = caption ?? [];
    // Five pixels a character, the font has ten.
    const wide = text.length * 5;
    const right = Number(x) + (anchor === 'end' ? 0 : anchor === 'middle' ? wide / 2 : wide);
    expect(text).toBe('bez dat od 24. 9.');
    expect(right).toBeLessThanOrEqual(320);
    expect(right - wide).toBeGreaterThanOrEqual(0);
  });

  describe('posuvník pod grafem kreslí první řadu přes celou svou šířku', () => {
    const window = { from: NOW - 7 * DAY, to: NOW };
    const ends = (points: { t: number; v: number | null }[]) => {
      const { data } = draw(chart(points, { window }), { minimap: true }).option.series[0];
      return [data[0], data[data.length - 1]];
    };

    it('tichý začátek a konec okna v ní proto jsou', () => {
      expect(ends(minutes(100, (i) => i % 9, NOW - 3 * DAY))).toEqual([
        [window.from, null],
        [window.to, null],
      ]);
      // Of a long series it draws every few points only, on a phone one in thirty.
      const month = minutes(6000, (i) => i % 9, NOW - 3 * DAY);
      const { data } = draw(chart(month, { window }), { minimap: true }).option.series[0];
      const after = data.filter(([t]: [number]) => t > NOW - 3 * DAY);
      expect(after.length).toBeGreaterThanOrEqual(6000 / 200);
      expect(after.every(([, v]: [number, number | null]) => v === null)).toBe(true);
      const times = data.map(([t]: [number]) => t);
      expect(times).toEqual([...times].sort((a, b) => a - b));
    });

    it('běžné čekání na další hlášení ticho není', () => {
      const all = minutes(7 * 24 * 60, (i) => i % 9, NOW - 40_000);
      expect(ends(all)).toEqual([
        [all[0].t, 0],
        [NOW - 40_000, (all.length - 1) % 9],
      ]);
    });

    it('za 90 dní je to čára průměru, ne nejnižší hodnota dne', () => {
      const days = Array.from({ length: 90 }, (_, i) => ({ t: local(6, 28 + i), v: i }));
      const range = days.map((p) => ({ t: p.t, min: 0, max: 100 }));
      const { option } = draw(chart(days, { range, window: { from: NOW - 90 * DAY, to: NOW } }), { minimap: true });
      expect(option.series[0].name).toBe('CPU');
      const band = option.series.filter((s: Line) => String(s.name).startsWith('__range'));
      expect(band).toHaveLength(2);
    });
  });

  it('po jediném měření nic nešedne', () => {
    expect(silence([{ t: NOW - 30 * MIN, v: 5 }], 1)).toBeNull();
  });

  it('nemá toolbox na plátně; PNG, CSV a reset jsou v menu „⋯“ (charts-11)', () => {
    const { option } = draw(chart(minutes(10, (i) => i)));
    expect(option).not.toHaveProperty('toolbox');
    expect(screen.getByRole('button', { name: 'Akce grafu' })).toBeTruthy();
  });

  it('řídkou řadu kreslí s tečkami, hustou bez nich', () => {
    expect(firstLine(draw(chart(minutes(10, (i) => i))).option).showSymbol).toBe(true);
    cleanup();
    expect(firstLine(draw(chart(minutes(120, (i) => i % 7))).option).showSymbol).toBe(false);
  });

  it('počty bez jednotky kreslí schodovitě a nevyhlazuje je, procenta vyhlazuje', () => {
    const players = draw(
      chart([], {
        yMax: null,
        series: [{ key: 'mc', label: 'Hráči', unit: '', tone: 'memory', points: minutes(8, (i) => i % 3) }],
      })
    );
    expect(firstLine(players.option).step).toBe('end');
    expect(firstLine(players.option).smooth).toBe(false);
    cleanup();
    expect(firstLine(draw(chart(minutes(8, (i) => i))).option).step).toBeUndefined();
  });

  it('plochu kreslí jen nad osou od nuly - dBm plochu nemá (charts-13)', () => {
    expect(firstLine(draw(chart(minutes(8, (i) => i))).option).areaStyle).toBeDefined();
    cleanup();
    const dbm = draw(
      chart([], {
        yMin: null,
        yMax: null,
        series: [
          { key: 'rsrp', label: 'RSRP', unit: 'dBm', tone: 'latency', points: minutes(8, (i) => -98 + (i % 2)) },
        ],
      })
    );
    expect(firstLine(dbm.option).areaStyle).toBeUndefined();
  });

  it('názvy pásem nepíše do grafu, ale pod něj (charts-20)', () => {
    const bands: ChartData['bands'] = [
      { from: 65, to: 80, tone: 'warning', label: 'Varování' },
      { from: 80, to: 100, tone: 'critical', label: 'Kritické' },
    ];
    const { option } = draw(
      chart(
        minutes(8, (i) => i),
        { bands }
      )
    );
    const areas = firstLine(option).markArea.data as Line[][];
    expect(areas.filter((d) => d[0].yAxis != null).every((d) => d[0].label?.show === false)).toBe(true);
    expect(screen.getByText('Varování od 65 % · Kritické od 80 %')).toBeTruthy();
  });

  it('dvě řady téhož odstínu (WAN a LTE) dostanou různé barvy (C-2)', () => {
    const { option } = draw(
      chart([], {
        yMax: null,
        series: [
          { key: 'net', label: 'WAN', unit: 'KB/s', tone: 'network', points: minutes(8, (i) => i) },
          { key: 'net_lte', label: 'LTE', unit: 'KB/s', tone: 'network', points: minutes(8, (i) => i) },
        ],
      })
    );
    const colors = option.series.filter((s: Line) => s.type === 'line').map((s: Line) => s.lineStyle.color);
    expect(colors[0]).not.toBe(colors[1]);
  });

  describe('pod ukazatelem jsou obě období (srovnání)', () => {
    const compared = (now: { t: number; v: number }[], before: { t: number; v: number }[]) =>
      draw(
        chart([], {
          series: [
            { key: 'cpu', label: 'CPU', unit: '%', tone: 'cpu', points: now },
            { key: 'cpu-previous', label: 'Předchozí období', unit: '%', tone: 'cpu', past: true, points: before },
          ],
        })
      ).option;
    /** ECharts names only the series with a sample at exactly this moment. */
    const box = (option: Record<string, any>, at: number) => {
      const html: string = option.tooltip.formatter([{ seriesName: 'CPU', value: [at, 0], axisValue: at }]);
      return [...html.matchAll(/<b[^>]*>([^<]*)<\/b><span[^>]*>([^<]*)</g)].map((m) => `${m[2]}: ${m[1]}`);
    };
    const now = minutes(12, (i) => 10 + i) as { t: number; v: number }[];
    // Reports never come at the same second of a minute as a day before.
    const before = now.map((p, i) => ({ t: p.t + (i % 2 ? 17_000 : -12_000), v: 50 + i }));

    it('i když hlášení nepřišla ve stejnou vteřinu', () => {
      const option = compared(now, before);
      expect(box(option, now[3].t)).toEqual(['CPU: 13 %', 'Předchozí období: 53 %']);
      expect(box(option, before[4].t)).toEqual(['CPU: 14 %', 'Předchozí období: 54 %']);
      for (const p of [...now, ...before]) expect(box(option, p.t).join()).not.toContain('—');
    });

    it('v díře jednoho z nich je u něj pomlčka, ne hodnota odjinud', () => {
      const option = compared(
        now,
        before.filter((_, i) => i < 3 || i > 8)
      );
      expect(box(option, now[6].t)).toEqual(['CPU: 16 %', 'Předchozí období: —']);
      expect(box(option, now[1].t)).toEqual(['CPU: 11 %', 'Předchozí období: 51 %']);
    });

    it('předpověď se jmenuje jen tam, kde má její čára bod', () => {
      const last = now[now.length - 1];
      const { option } = draw(
        chart([], {
          series: [
            { key: 'disk', label: 'Disk', unit: '%', tone: 'disk', points: now },
            {
              key: 'disk-forecast',
              label: 'plno za 3 dny →',
              unit: '%',
              tone: 'disk',
              predicted: true,
              points: [last, { t: last.t + 3 * DAY, v: 100 }],
            },
          ],
        })
      );
      expect(box(option, now[5].t)).toEqual(['Disk: 15 %']);
      expect(box(option, last.t + 3 * DAY)).toEqual(['Disk: —', 'plno za 3 dny →: 100 %']);
    });
  });

  describe('bod po dnech je celý den', () => {
    const midnight = new Date(2026, 8, 20).getTime();
    const days = Array.from({ length: 5 }, (_, i) => ({ t: midnight + i * DAY, v: 20 + i }));
    const events = [
      { t: midnight + DAY + 60_000, label: 'těsně po půlnoci', severity: 'info' as const },
      { t: midnight + DAY + 20 * 60 * MIN, label: 'večer', severity: 'info' as const },
      { t: midnight + 2 * DAY + MIN, label: 'další den', severity: 'info' as const },
    ];
    const tooltip = (points: { t: number; v: number }[], at: number): string =>
      draw(chart(points, { events })).option.tooltip.formatter([{ seriesName: 'CPU', value: [at, 21], axisValue: at }]);

    it('popisek má datum bez hodiny a události toho dne, i ty večerní', () => {
      const html = tooltip(days, days[1].t);
      expect(html).toContain('21. 9. 2026');
      expect(html).not.toContain('0:00');
      expect(html).toContain('těsně po půlnoci');
      expect(html).toContain('večer');
      expect(html).not.toContain('další den');
    });

    it('měření po minutách má o půlnoci hodinu a jen to, co se stalo vedle něj', () => {
      const html = tooltip(
        minutes(20, (i) => i, midnight + DAY + 10 * MIN) as { t: number; v: number }[],
        midnight + DAY
      );
      expect(html).toContain('0:00');
      expect(html).not.toContain('večer');
    });
  });

  it('čísla v popisku píše česky s desetinnou čárkou (V-11)', () => {
    const points = minutes(8, (i) => 12.5 + i);
    const { option } = draw(chart(points));
    const html: string = option.tooltip.formatter([
      { seriesName: 'CPU', value: [points[0].t, 12.5], axisValue: points[0].t },
    ]);
    expect(html).toContain('12,5 %');
  });
});
