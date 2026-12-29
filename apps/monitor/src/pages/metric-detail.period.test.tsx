// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { ChartData } from '@/api/types';

// ECharts needs a canvas, so the mock keeps what the page handed over and has
// a button for what a person does in the chart.
const chart: { data: ChartData | null } = { data: null };
vi.mock('@/components/charts/metric-chart', () => ({
  MetricChart: (props: {
    data: ChartData;
    onZoom: (window: { from: number; to: number } | null) => void;
    onPickTime: (ms: number) => void;
  }) => {
    chart.data = props.data;
    const { from, to } = props.data.window!;
    return (
      <div data-testid="chart">
        <button onClick={() => props.onZoom({ from: from + (to - from) / 2, to })}>přiblížit</button>
        <button onClick={() => props.onPickTime(to - 600_000)}>ukázat</button>
      </div>
    );
  },
}));
vi.mock('@/components/charts/heatmap-panel', () => ({ HeatmapPanel: () => <div /> }));
vi.mock('@/components/charts/histogram-panel', () => ({ HistogramPanel: () => <div /> }));
vi.mock('@/components/process-culprits', () => ({ ProcessCulprits: () => <div /> }));

import { MetricDetailPage } from './metric-detail';
import { ShellProvider, useShellChrome } from '@/components/layout/shell-context';
import { setCsrfToken } from '@/api/app-api';
import { useSession } from '@/api/use-session';

vi.mock('@/api/use-session', () => ({ useSession: vi.fn() }));

/** What the page shows belongs to the period and the metric that are chosen, and nothing fails in silence. */
const NOW = Math.floor(Date.now() / 1000);
const DAY = 86400;
type Answer = unknown | (() => unknown);

let answers: Record<string, Answer>;
let asked: string[];

const detail = (over: Record<string, unknown> = {}) => ({
  monitor: { id: 6, name: 'Router', type: 'openwrt', target: null, port: null, checkedFrom: null, assetId: 6 },
  metric: { key: 'cpu', label: 'Procesor', unit: '%', counter: false, step: false },
  thresholds: { warning: null, critical: null },
  related: [{ key: 'ram', label: 'Paměť', unit: '%', latest: 40 }],
  events: [],
  ...over,
});
/** One sample a minute for two hours: the first half around 10, the second around 60. */
const samples = () => Array.from({ length: 120 }, (_, i) => [NOW - (119 - i) * 60, (i < 60 ? 10 : 60) + (i % 7)]);
const correlations = (keys: string[], total: number) => ({
  metric: 'cpu',
  label: 'Procesor',
  samples: 120,
  total,
  correlations: keys.map((key) => ({ key, label: `Souvislost ${key}`, r: 0.5, pairs: 100 })),
});
const refused = (status: number, body: unknown) => () => new Response(JSON.stringify(body), { status });

function show(
  path = '/infrastructure/6/metric/6/cpu?range=24h',
  around: (page: React.ReactElement) => React.ReactElement = (page) => page
) {
  render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter initialEntries={[path]}>
          <Routes>
            <Route path="/infrastructure/:id/metric/:monitorId/:metricKey" element={around(<MetricDetailPage />)} />
          </Routes>
        </MemoryRouter>
      </TooltipProvider>
    </LanguageProvider>
  );
}
const period = (name: string) => fireEvent.click(screen.getByRole('button', { name }));
const askedFor = (action: string) => asked.filter((url) => url.includes(`action=${action}&`));
const tile = async (label: string) =>
  (await screen.findByText(label)).closest('[data-slot="stat-block"]')?.textContent?.replace(label, '').trim();

beforeEach(() => {
  asked = [];
  chart.data = null;
  setCsrfToken('x');
  vi.mocked(useSession).mockReturnValue({ isAdmin: true } as ReturnType<typeof useSession>);
  answers = {
    metric_detail: detail(),
    metric_series: { label: 'Procesor', unit: '%', points: samples(), distinctValues: 14 },
    metric_correlations: correlations(['iowait', 'load1'], 2),
    metric_heatmap: { days: [], unit: '%' },
    annotations: { annotations: [] },
  };
  vi.stubGlobal('matchMedia', (media: string) => ({
    matches: false,
    media,
    addEventListener: () => {},
    removeEventListener: () => {},
  }));
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      asked.push(url);
      const name = /action=(\w+)/.exec(url)?.[1] ?? '';
      // The previous window is a question of its own, empty unless a test fills it.
      const answer = url.includes('previous=1')
        ? (answers.previous ?? { points: [], unit: '%', label: '' })
        : answers[name];
      const body = await (typeof answer === 'function' ? answer(url) : answer);
      return body instanceof Response ? body : new Response(JSON.stringify(body ?? {}), { status: 200 });
    })
  );
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Metrika: co se měří', () => {
  it.each([
    ['teamspeak', 'ts.example.test:9988', 10011, 'Cíl: ts.example.test:9988.'],
    ['port', 'example.test', 22, 'Cíl: example.test:22.'],
    ['agent_service', null, 51820, 'Cíl: port 51820.'],
  ])('%s: adresa s portem, na který jde kontrola', async (type, target, port, said) => {
    const monitor = { id: 6, name: 'Monitor', type, target, port, checkedFrom: null, assetId: 6 };
    answers.metric_detail = detail({ monitor });
    show();
    expect((await screen.findByText(/^Cíl:|Cíl:/)).textContent).toContain(said);
  });

  it('router bez adresy žádnou nemá', async () => {
    show();
    await screen.findByText('přiblížit');
    expect(screen.queryByText(/Cíl:/)).toBeNull();
  });
});

describe('Metrika: odezva z jiných míst', () => {
  const regions = [
    { location: 'Praha, CZ', checks: 6, downChecks: 0, successRate: 100, avgResponseMs: 45, monitors: 1 },
    { location: 'Tokio, JP', checks: 3, downChecks: 1, successRate: 66.7, avgResponseMs: 300, monitors: 1 },
  ];

  it('u odezvy stojí pod grafem i ostatní místa', async () => {
    answers.regions = { monitorId: 6, regions };
    show('/infrastructure/6/metric/6/response_time?range=24h');
    const panel = await screen.findByRole('region', { name: 'Měřicí místa' });
    expect(panel.textContent).toContain('Tokio, JP');
    expect(screen.getByTestId('chart').compareDocumentPosition(panel)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(askedFor('regions')).toEqual(['/status/api.php?action=regions&days=7&monitor_id=6']);
  });

  it('na co měří agent u sebe, se jiná místa neptají', async () => {
    answers.regions = { monitorId: 6, regions };
    show();
    await screen.findByText('přiblížit');
    expect(askedFor('regions')).toEqual([]);
  });
});

describe('Metrika: přiblížení patří grafu, ve kterém vzniklo', () => {
  it('po změně období platí čísla zase pro celé období, i po návratu zpátky', async () => {
    show();
    fireEvent.click(await screen.findByText('přiblížit'));
    expect(screen.getByText(/Čísla níž popisují přiblížený výsek/)).toBeTruthy();
    period('7d');
    await screen.findByText('přiblížit');
    expect(screen.queryByText(/Čísla níž popisují přiblížený výsek/)).toBeNull();
    expect(await tile('Nejlepší')).toBe('10 %');
    period('24h');
    await screen.findByText('přiblížit');
    // The chart is a new one and shows the whole day.
    expect(screen.queryByText(/Čísla níž popisují přiblížený výsek/)).toBeNull();
  });
});

describe('Metrika: rozepsaná poznámka a ukázaný okamžik', () => {
  const draft = async () => {
    fireEvent.click(await screen.findByRole('button', { name: 'Přidat poznámku' }));
    fireEvent.click(screen.getByText('ukázat'));
    fireEvent.change(screen.getByPlaceholderText(/Co se v tu chvíli stalo/), { target: { value: 'deploy' } });
  };

  it('poznámka rozepsaná u jedné metriky se neuloží k jiné', async () => {
    show();
    await draft();
    fireEvent.click(screen.getByRole('link', { name: /Paměť/ }));
    await waitFor(() => expect(askedFor('metric_series').at(-1)).toContain('metric=ram'));
    await screen.findByTestId('chart');
    expect(screen.queryByPlaceholderText(/Co se v tu chvíli stalo/)).toBeNull();
    // And the next one starts empty.
    fireEvent.click(screen.getByText('ukázat'));
    expect((screen.getByPlaceholderText(/Co se v tu chvíli stalo/) as HTMLInputElement).value).toBe('');
  });

  it('jiné období té samé metriky rozepsanou poznámku nezahodí', async () => {
    show();
    await draft();
    period('7d');
    await screen.findByTestId('chart');
    expect((screen.getByPlaceholderText(/Co se v tu chvíli stalo/) as HTMLInputElement).value).toBe('deploy');
  });

  it('ukázaný okamžik patří období, ve kterém byl ukázán', async () => {
    show();
    fireEvent.click(await screen.findByText('ukázat'));
    expect(screen.getByText(/Okamžik vybraný v grafu/)).toBeTruthy();
    period('7d');
    await screen.findByTestId('chart');
    expect(screen.queryByText(/Okamžik vybraný v grafu/)).toBeNull();
    expect(screen.getByText(/Špička zvoleného období/)).toBeTruthy();
  });
});

describe('Metrika: srovnání s předchozím obdobím', () => {
  const toggle = () => screen.queryByRole('button', { name: 'Porovnat s předchozím obdobím' });

  it('nabídne se, jen když předchozí okno má měření', async () => {
    show();
    await screen.findByTestId('chart');
    await waitFor(() => expect(asked.some((url) => url.includes('previous=1'))).toBe(true));
    expect(toggle()).toBeNull();
    cleanup();
    answers.previous = { points: samples().map(([t, v]) => [t - DAY, v]), unit: '%', label: 'Procesor' };
    show();
    await waitFor(() => expect(toggle()).toBeTruthy());
  });

  it('za 30 dní se na předchozí měsíc neptá, jeho měření se mažou', async () => {
    answers.previous = { points: samples().map(([t, v]) => [t - 30 * DAY, v * 9]), unit: '%', label: 'Procesor' };
    show('/infrastructure/6/metric/6/cpu?range=30d');
    await screen.findByTestId('chart');
    expect(asked.some((url) => url.includes('previous=1'))).toBe(false);
    expect(toggle()).toBeNull();
  });
});

describe('Metrika: události celého období', () => {
  const event = (daysAgo: number, type: string, label: string) => ({ t: (NOW - daysAgo * DAY) * 1000, type, label });
  const labels = () => (chart.data?.events ?? []).map((e) => e.label);
  /** 90 days as the server's daily summary sends them. */
  const daily = () => ({
    label: 'Procesor',
    unit: '%',
    resolution: 'daily',
    points: Array.from({ length: 90 }, (_, i) => [NOW - (89 - i) * DAY, 10 + (i % 9)]),
    dailyRange: Array.from({ length: 90 }, (_, i) => ({ ts: NOW - (89 - i) * DAY, min: 5, max: 90, samples: 1440 })),
  });

  it('graf za 90 dní si řekne o události za 90 dní a stránka při tom nezmizí', async () => {
    answers.metric_detail = (url: string) =>
      detail({
        events: url.includes('days=90')
          ? [event(60, 'wan_lost', 'WAN mimo provoz'), event(1, 'wan_restored', 'WAN jede')]
          : [event(1, 'wan_restored', 'WAN jede')],
      });
    answers.metric_series = (url: string) =>
      url.includes('period=90d') ? daily() : { label: 'Procesor', unit: '%', points: samples(), distinctValues: 14 };
    show();
    await screen.findByTestId('chart');
    period('90d');
    expect(screen.getByRole('heading', { level: 1 }).textContent).toContain('Procesor');
    await waitFor(() => expect(labels()).toEqual(['WAN mimo provoz', 'WAN jede']));
    expect(askedFor('metric_detail')).toHaveLength(2);
    // Back to a day: what is there covers it.
    period('24h');
    await screen.findByTestId('chart');
    expect(askedFor('metric_detail')).toHaveLength(2);
  });

  it('když starší události nepřijdou, stránka zůstane a řekne to', async () => {
    answers.metric_detail = (url: string) =>
      url.includes('days=90')
        ? refused(500, { error: 'Údaje o metrice a její události se nepodařilo načíst.' })()
        : detail({ events: [event(0.5, 'config_change', 'Změnila se adresa')] });
    answers.metric_series = (url: string) =>
      url.includes('period=90d') ? daily() : { label: 'Procesor', unit: '%', points: samples(), distinctValues: 14 };
    show();
    await screen.findByTestId('chart');
    expect(screen.getByText(/1 v zobrazeném období/)).toBeTruthy();
    period('90d');
    expect((await screen.findByRole('alert')).textContent).toContain(
      'Údaje o metrice a její události se nepodařilo načíst.'
    );
    expect(screen.getByRole('heading', { level: 1 }).textContent).toContain('Procesor');
    // The count would be of a third of the period.
    expect(screen.queryByText(/v zobrazeném období/)).toBeNull();
    answers.metric_detail = detail({ events: [event(60, 'wan_lost', 'WAN mimo provoz')] });
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    await waitFor(() => expect(labels()).toEqual(['WAN mimo provoz']));
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('událost má jméno, ne kód, a výpadek je k důvodu výpadkem', async () => {
    answers.metric_detail = detail({
      events: [
        event(0.02, 'status_changed_up', 'status_changed_up'),
        event(0.03, 'status_changed_down', 'HTTP 500'),
        event(0.04, 'config_change', 'Změnila se adresa'),
      ],
    });
    show();
    await screen.findByTestId('chart');
    expect(labels()).toEqual(['Obnovení provozu', 'Výpadek služby: HTTP 500', 'Změnila se adresa']);
    expect(chart.data?.events?.map((e) => e.severity)).toEqual(['info', 'alert', 'alert']);
  });

  it('v grafu po dnech je opakovaná událost jednoho dne jednou, s počtem', async () => {
    const noon = new Date(NOW * 1000);
    noon.setHours(12, 0, 0, 0);
    const at = (daysAgo: number, minutes: number) => noon.getTime() - daysAgo * DAY * 1000 + minutes * 60_000;
    answers.metric_detail = detail({
      events: [
        { t: at(3, 10), type: 'wan_lost', label: 'WAN mimo provoz' },
        { t: at(3, 0), type: 'wan_lost', label: 'WAN mimo provoz' },
        { t: at(3, 20), type: 'wan_restored', label: 'WAN jede' },
        { t: at(5, 0), type: 'wan_lost', label: 'WAN mimo provoz' },
      ],
    });
    answers.metric_series = daily();
    show('/infrastructure/6/metric/6/cpu?range=90d');
    await screen.findByTestId('chart');
    expect([...labels()].sort()).toEqual(['2× Výpadek primárního připojení (WAN)', 'WAN jede', 'WAN mimo provoz']);
    expect(chart.data?.events?.find((e) => e.label.startsWith('2×'))?.t).toBe(at(3, 0));
    expect(screen.getByText(/4 v zobrazeném období/)).toBeTruthy();
  });

  it('výpadky primární linky vyznačí za celé období', async () => {
    const from = (NOW - 60 * DAY) * 1000;
    answers.metric_detail = detail({
      metric: { key: 'net', label: 'Síťový provoz', unit: 'KB/s', counter: false, step: false },
      wanDown: [
        { from, to: from + 3_600_000 },
        { from: (NOW - 600) * 1000, to: null },
      ],
    });
    answers.metric_series = { ...daily(), unit: 'KB/s' };
    show('/infrastructure/6/metric/6/net?range=90d');
    await screen.findByTestId('chart');
    const periods = chart.data?.periods ?? [];
    expect(periods.map((p) => p.label)).toEqual(Array(2).fill('Primární linka mimo provoz'));
    expect(periods[0]).toMatchObject({ from, to: from + 3_600_000 });
    // It lasts, so it reaches the end of the chart.
    expect(periods[1].to).toBe(chart.data?.window?.to);
  });
});

describe('Metrika: denní souhrn', () => {
  const sums = { counter: true, step: false };

  it('počítadlo má v bodu součet dne, a tak to stojí i pod grafem', async () => {
    answers.metric_detail = detail({ metric: { key: 'fw_dropped', label: 'Zahozeno', unit: '', ...sums } });
    answers.metric_series = {
      label: 'Zahozeno',
      unit: '',
      resolution: 'daily',
      points: Array.from({ length: 60 }, (_, i) => [NOW - (59 - i) * DAY, 100 + i]),
    };
    show('/infrastructure/6/metric/6/fw_dropped?range=90d');
    expect(await screen.findByText(/jeden bod denní součet/)).toBeTruthy();
    expect(screen.queryByText(/jeden bod denní průměr/)).toBeNull();
  });
});

describe('Metrika: poznámky', () => {
  const note = (id: number, text: string) => ({ id, ts: NOW - 3600, note: text, author: null });

  it('poznámka, která se nesmazala, to řekne slovy serveru', async () => {
    answers.annotations = { annotations: [note(1, 'deploy')] };
    answers.delete_annotation = refused(403, { error: 'Platnost přihlášení vypršela.' });
    show();
    fireEvent.click(await screen.findByRole('button', { name: 'Smazat poznámku' }));
    expect((await screen.findByRole('alert')).textContent).toContain('Platnost přihlášení vypršela.');
    expect(screen.getByText('deploy')).toBeTruthy();
    answers.delete_annotation = { success: true };
    answers.annotations = { annotations: [] };
    fireEvent.click(screen.getByRole('button', { name: 'Smazat poznámku' }));
    await waitFor(() => expect(screen.queryByText('deploy')).toBeNull());
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('poznámky, které se nenačetly, nejsou žádné poznámky', async () => {
    answers.annotations = refused(500, { error: 'annotations_unavailable', message: 'Databáze neodpověděla.' });
    show();
    expect((await screen.findByRole('alert')).textContent).toContain('Databáze neodpověděla.');
    answers.annotations = { annotations: [note(1, 'deploy')] };
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    expect(await screen.findByText('deploy')).toBeTruthy();
  });

  it('pozdní odpověď předchozího období nepřepíše poznámky toho nového', async () => {
    let late: (body: unknown) => void = () => {};
    answers.annotations = (url: string) =>
      url.includes('hours=24') ? new Promise((done) => (late = done)) : { annotations: [note(1, 'z týdne')] };
    show();
    await screen.findByTestId('chart');
    period('7d');
    expect(await screen.findByText('z týdne')).toBeTruthy();
    await act(async () => late({ annotations: [note(2, 'ze dne')] }));
    expect(screen.queryByText('ze dne')).toBeNull();
    expect(screen.getByText('z týdne')).toBeTruthy();
  });
});

describe('Metrika: souvislosti', () => {
  it('když se nenačtou všechny, krátký seznam zůstane a stránka to řekne', async () => {
    answers.metric_correlations = (url: string) =>
      url.includes('all=1')
        ? refused(500, { error: 'metric_correlations_unavailable', message: 'Korelace se nepodařilo spočítat.' })()
        : correlations(['iowait'], 9);
    show();
    fireEvent.click(await screen.findByRole('button', { name: 'Zobrazit všechny' }));
    expect((await screen.findByRole('alert')).textContent).toContain('Korelace se nepodařilo spočítat.');
    expect(screen.getByText('Souvislost iowait')).toBeTruthy();
    answers.metric_correlations = correlations(['iowait', 'load1'], 2);
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    expect(await screen.findByText('Souvislost load1')).toBeTruthy();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('nenačtený seznam nezmizí beze slova', async () => {
    answers.metric_correlations = refused(500, { error: 'x', message: 'Korelace se nepodařilo spočítat.' });
    show();
    expect(await screen.findByText('Co se hýbalo spolu s touto metrikou')).toBeTruthy();
    expect((await screen.findByRole('alert')).textContent).toContain('Korelace se nepodařilo spočítat.');
  });

  it('odezva souvislosti nemá, a tak se na ně nikdo neptá', async () => {
    answers.metric_detail = detail({
      metric: { key: 'response_time', label: 'Odezva', unit: 'ms', counter: false, step: false },
    });
    show('/infrastructure/6/metric/6/response_time?range=24h');
    await screen.findByTestId('chart');
    expect(askedFor('metric_correlations')).toEqual([]);
    expect(screen.queryByText('Co se hýbalo spolu s touto metrikou')).toBeNull();
  });
});

describe('Metrika: denní rytmus', () => {
  it('když se nenačte, jde to zkusit znovu', async () => {
    answers.metric_heatmap = refused(500, { error: 'database_unavailable' });
    show();
    const alert = await screen.findByRole('alert');
    expect(alert.textContent).toContain('Denní rytmus se nepodařilo načíst.');
    answers.metric_heatmap = { days: [], unit: '%' };
    fireEvent.click(within(alert).getByRole('button', { name: 'Zkusit znovu' }));
    await waitFor(() => expect(screen.queryByRole('alert')).toBeNull());
    expect(askedFor('metric_heatmap')).toHaveLength(2);
  });
});

describe('Metrika: stránka, která se nenačetla', () => {
  it('nabídne další pokus', async () => {
    answers.metric_detail = refused(500, { error: 'Údaje o metrice a její události se nepodařilo načíst.' });
    show();
    const alert = await screen.findByRole('alert');
    expect(alert.textContent).toContain('Metriku se nepodařilo načíst');
    expect(alert.textContent).toContain('Údaje o metrice a její události se nepodařilo načíst.');
    expect(alert.textContent).not.toContain('api.php');
    answers.metric_detail = detail();
    fireEvent.click(within(alert).getByRole('button', { name: 'Zkusit znovu' }));
    expect(await screen.findByTestId('chart')).toBeTruthy();
  });

  it('selhaná měření nejsou selhaná stránka, ani než přijde zbytek', async () => {
    let rest: (body: unknown) => void = () => {};
    answers.metric_detail = () => new Promise((done) => (rest = done));
    answers.metric_series = refused(500, { error: 'database_unavailable' });
    show();
    await screen.findByText('Měření se nepodařilo načíst.');
    expect(screen.queryByText('Metriku se nepodařilo načíst')).toBeNull();
    await act(async () => rest(detail()));
    expect(screen.getByRole('heading', { level: 1 }).textContent).toContain('Procesor');
  });
});

describe('Metrika: jiná metrika je jiná stránka', () => {
  it('než se načte, nestojí nad ní jméno a události té předchozí', async () => {
    show();
    await screen.findByTestId('chart');
    answers.metric_detail = () => new Promise(() => {});
    fireEvent.click(screen.getByRole('link', { name: /Paměť/ }));
    await waitFor(() => expect(askedFor('metric_detail')).toHaveLength(2));
    expect(screen.getByRole('heading', { level: 1 }).textContent).not.toContain('Procesor');
    expect(screen.queryByTestId('chart')).toBeNull();
  });
});

describe('Metrika: zvolené období jde s odkazem dál', () => {
  const href = (name: RegExp) => screen.getByRole('link', { name }).getAttribute('href');

  it('i šipka v hlavičce', async () => {
    const seen: (string | undefined)[] = [];
    function Probe() {
      seen.push(useShellChrome().parent);
      return null;
    }
    show('/infrastructure/6/metric/6/cpu?range=7d', (page) => (
      <ShellProvider>
        <Probe />
        {page}
      </ShellProvider>
    ));
    await screen.findByTestId('chart');
    expect(seen.at(-1)).toBe('/infrastructure/6?range=7d');
    period('30d');
    await waitFor(() => expect(seen.at(-1)).toBe('/infrastructure/6?range=30d'));
  });

  it('podle protokolu', async () => {
    answers.metric_detail = detail({
      metric: { key: 'net', label: 'Síťový provoz', unit: 'KB/s', counter: false, step: false },
      related: [{ key: 'net_ipv4', label: 'IPv4', unit: 'KB/s', latest: 40.25 }],
    });
    show('/infrastructure/6/metric/6/net?range=7d');
    const chips = await screen.findAllByRole('link', { name: /^IPv4/ });
    expect(chips.map((a) => a.getAttribute('href'))).toEqual(
      Array(2).fill('/infrastructure/6/metric/6/net_ipv4?range=7d')
    );
    expect(chips.map((a) => a.textContent)).toEqual(Array(2).fill('IPv440,3 KB/s'));
  });

  it.each([
    ['7d', '7d'],
    // The page of a device knows a day, a week and a month.
    ['1h', '24h'],
    ['90d', '30d'],
  ])('%s: další metrika ho má celé, zařízení nejbližší své', async (range, back) => {
    show(`/infrastructure/6/metric/6/cpu?range=${range}`);
    await screen.findByText('Souvislost iowait');
    expect(href(/^Paměť/)).toBe(`/infrastructure/6/metric/6/ram?range=${range}`);
    expect(href(/^Souvislost iowait/)).toBe(`/infrastructure/6/metric/6/iowait?range=${range}`);
    expect(href(/^Router$/)).toBe(`/infrastructure/6?range=${back}`);
  });
});
