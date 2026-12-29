// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';

// ECharts needs a canvas 2D context, jsdom has none.
vi.mock('@/components/charts/metric-chart', () => ({ MetricChart: () => <div data-testid="chart" /> }));
vi.mock('@/components/charts/heatmap-panel', () => ({ HeatmapPanel: () => <div /> }));
vi.mock('@/components/charts/histogram-panel', () => ({ HistogramPanel: () => <div /> }));
vi.mock('@/components/charts/correlation-panel', () => ({ CorrelationPanel: () => <div /> }));

import { MetricDetailPage } from './metric-detail';

/**
 * On 90 days and a year a point is a day's average, and the chart draws the
 * lowest and the highest reading of the day around it. The tiles were made of
 * the averages alone: a job that takes the processor to 97 % once a day made
 * a peak of 4,57 %, and a server with five players one evening was "the whole
 * period only 0 and 0,42".
 */
type Day = { avg: number; min?: number | null; max?: number | null; samples?: number };

const midnight = (back: number) => {
  const now = new Date();
  return new Date(now.getFullYear(), now.getMonth(), now.getDate() - back).getTime() / 1000;
};

function show(metric: string, unit: string, days: Day[], over: { counter?: boolean } = {}) {
  const at = (i: number) => midnight(days.length - 1 - i);
  const answers: Record<string, unknown> = {
    metric_detail: {
      monitor: { id: 3, name: 'Server', type: 'vps', target: null, port: null, checkedFrom: null, assetId: 3 },
      metric: { key: metric, label: 'Metrika', unit, counter: false, step: false, ...over },
      thresholds: { warning: null, critical: null },
      related: [],
      events: [],
    },
    metric_series: {
      label: 'Metrika',
      unit,
      resolution: 'daily',
      points: days.map((d, i) => [at(i), d.avg]),
      // A counter has no extremes of a day, its point is the sum of it.
      dailyRange: over.counter
        ? []
        : days.map((d, i) => ({ ts: at(i), min: d.min ?? null, max: d.max ?? null, samples: d.samples ?? 1440 })),
    },
    annotations: { annotations: [] },
  };
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const body = answers[/action=(\w+)/.exec(String(input))?.[1] ?? ''] ?? {};
      return Promise.resolve(new Response(JSON.stringify(body), { status: 200 }));
    })
  );
  render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter initialEntries={[`/infrastructure/3/metric/3/${metric}?range=90d`]}>
          <Routes>
            <Route path="/infrastructure/:id/metric/:monitorId/:metricKey" element={<MetricDetailPage />} />
          </Routes>
        </MemoryRouter>
      </TooltipProvider>
    </LanguageProvider>
  );
}

/** A tile as it reads, its name, the number and the line under it. */
const tile = async (label: string) =>
  (await screen.findByText(label)).closest('[data-slot="stat-block"]')?.textContent?.replace(label, '').trim();

beforeEach(() => {
  vi.stubGlobal('matchMedia', (media: string) => ({
    matches: false,
    media,
    addEventListener: () => {},
    removeEventListener: () => {},
  }));
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Metrika: čísla vedle grafu za 90 dní a rok', () => {
  it('špička a nejlepší hodnota jsou skutečná měření, medián a p95 řeknou, že jsou z denních průměrů', async () => {
    show(
      'cpu',
      '%',
      Array.from({ length: 60 }, (_, i) => ({ avg: 3.3 + (i % 10) / 10, min: 3, max: 97 }))
    );
    expect(await tile('Nejhorší (špička)')).toBe('97 %');
    expect(await tile('Nejlepší')).toBe('3 %');
    expect(await tile('Obvykle (medián)')).toMatch(/^3,\d %z denních průměrů$/);
    expect(await tile('Horší konec (p95)')).toMatch(/^4,\d %z denních průměrů$/);
  });

  it('průměr váží dny podle počtu měření, den s deseti měřeními ho nepřetáhne', async () => {
    show('cpu', '%', [
      ...Array.from({ length: 9 }, () => ({ avg: 10, min: 9, max: 11 })),
      { avg: 90, min: 80, max: 95, samples: 10 },
    ]);
    // 9 × 1440 readings of 10 and ten readings of 90.
    expect(await tile('Průměr')).toBe('10,06 %');
  });

  it('dny, ve kterých se hodnota hýbala, nejsou „celé období jen 0 a 0,42“', async () => {
    show(
      'mc_players',
      '',
      Array.from({ length: 30 }, (_, i) => (i === 20 ? { avg: 0.42, min: 0, max: 5 } : { avg: 0, min: 0, max: 0 }))
    );
    expect(await tile('Špička')).toBe('5');
    expect(screen.queryByTestId('metric-constant')).toBeNull();
  });

  it('hodnota, která se nepohnula ani uvnitř dne, zůstane jednou větou', async () => {
    show(
      'mc_players',
      '',
      Array.from({ length: 30 }, () => ({ avg: 8, min: 8, max: 8 }))
    );
    expect((await screen.findByTestId('metric-constant')).textContent).toContain('Celé období 8');
  });

  it('bez denních extrémů se i špička přizná, že je z průměrů', async () => {
    show(
      'response_time',
      'ms',
      Array.from({ length: 30 }, (_, i) => ({ avg: 100 + i }))
    );
    expect(await tile('Nejhorší (špička)')).toBe('129 msz denních průměrů');
  });

  it('počítadlo má bod za den součtem, a tak to u čísel stojí', async () => {
    show(
      'net_rx_total',
      '',
      Array.from({ length: 30 }, (_, i) => ({ avg: 100 + i })),
      { counter: true }
    );
    expect(await tile('Průměr')).toMatch(/za den$/);
    expect(await tile('Obvykle (medián)')).toMatch(/za den$/);
  });
});
