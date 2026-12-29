// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { Header } from '@/components/layout/header';
import { ShellProvider } from '@/components/layout/shell-context';

// jsdom has no canvas 2D context and the real chart throws inside setOption.
vi.mock('@/components/charts/metric-chart', () => ({
  MetricChart: () => <div data-testid="chart" />,
}));

const mocks = vi.hoisted(() => ({
  session: {
    session: { authenticated: true, user: { id: 7, username: 'maro', role: 'user' }, csrfToken: 't' },
    loading: false,
    error: null,
    isAdmin: false,
  },
}));

vi.mock('@/api/use-session', () => ({
  useSession: () => mocks.session,
  useLogout: () => ({ logout: () => {}, pending: false, failed: false }),
}));

import { AssetDetailPage } from './asset-detail';

/**
 * The page of a device was read once, when it opened. Whoever left it open to
 * see when a server comes back, or that it stays up, looked at the state of
 * that moment for hours, beside a "Před 2 min" that never grew.
 */
const json = (body: unknown, status = 200) =>
  ({
    ok: status >= 200 && status < 300,
    status,
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  }) as Response;

const NOW = Date.UTC(2026, 8, 25, 10, 0, 0);
const iso = (minutesAgo: number) => new Date(NOW - minutesAgo * 60_000).toISOString();

/** What the server says, changed by a test while the page is open. */
let shop: Record<string, unknown>;
let down: Set<string>;

const answers: Record<string, () => unknown> = {
  events: () => ({
    events: [],
    statusChange: {
      changedAtIso: shop.lastStatusChange,
      status: shop.status,
      fromStatus: null,
      errorMsg: shop.status === 'down' ? 'Spojení odmítnuto' : 'Změna před týdnem',
    },
  }),
  monitor_insights: () => ({
    summary: 'x',
    statusSentence: shop.status === 'down' ? 'E-shop je nedostupný.' : 'E-shop běží bez potíží.',
    advice: shop.advice ? `Rada: ${shop.advice}.` : null,
    tips: [],
    timeline: [],
  }),
  metric_series_batch: () => ({
    times: [],
    series: {
      response_time: {
        unit: 'ms',
        label: 'Odezva',
        times: [300, 240, 180, 120, 60].map((s) => NOW / 1000 - s),
        values: [50, 52, 51, 53, 50],
      },
    },
  }),
};

function api(input: RequestInfo | URL): Promise<Response> {
  const url = String(input);
  const action = new URL(url, 'http://x').searchParams.get('action') ?? '';
  if (down.has(action)) return Promise.resolve(json({ error: 'database_unavailable' }, 500));
  if (url.includes('archived=1')) return Promise.resolve(json({ monitors: shop.archived ? [shop] : [] }));
  if (action === 'monitors') return Promise.resolve(json({ monitors: shop.archived ? [] : [shop] }));
  return Promise.resolve(json(answers[action]?.() ?? {}));
}

beforeEach(() => {
  shop = {
    id: 2,
    assetId: 2,
    name: 'E-shop',
    type: 'web',
    target: 'https://shop.example.test',
    status: 'up',
    category: 'Weby',
    lastCheck: iso(2),
    lastStatusChange: iso(7 * 1440),
    responseMs: 120,
    cpu: null,
    ram: null,
    hdd: null,
    details: {},
  };
  down = new Set();
  vi.useFakeTimers({ shouldAdvanceTime: true });
  vi.setSystemTime(NOW);
  vi.stubGlobal('fetch', vi.fn(api));
  vi.stubGlobal(
    'matchMedia',
    vi.fn((query: string) => ({
      matches: false,
      media: query,
      addEventListener: () => {},
      removeEventListener: () => {},
    }))
  );
  vi.stubGlobal(
    'ResizeObserver',
    class {
      observe() {}
      unobserve() {}
      disconnect() {}
    }
  );
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

/** One at a time: act() draws the page only at its end, so ten minutes in one would be one turn. */
const minutes = async (n: number) => {
  for (let i = 0; i < n; i++) await act(() => vi.advanceTimersByTimeAsync(60_000).then(() => {}));
};
/** How many times the page asked. The bell in the header reads events of its own. */
const asked = (action: string) =>
  vi
    .mocked(fetch)
    .mock.calls.filter(
      ([url]) =>
        String(url).includes(`action=${action}`) &&
        !String(url).includes('limit=20&') &&
        !String(url).endsWith('limit=20')
    ).length;

async function open() {
  const { container } = render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter initialEntries={['/infrastructure/2']}>
          <ShellProvider>
            <Header />
            <main>
              <Routes>
                <Route path="/infrastructure/:id" element={<AssetDetailPage />} />
              </Routes>
            </main>
          </ShellProvider>
        </MemoryRouter>
      </TooltipProvider>
    </LanguageProvider>
  );
  await act(() => vi.advanceTimersByTimeAsync(1_000).then(() => {}));
  const page = container.querySelector('main') as HTMLElement;
  return {
    page,
    /** The words of the page, without the header. */
    text: () => page.textContent ?? '',
    pill: () => container.querySelector('header [data-slot="pill"][data-state]')?.getAttribute('data-state'),
  };
}

describe('Otevřená stránka zařízení', () => {
  it('do minuty ukáže výpadek i s důvodem, verdiktem a událostmi k němu', async () => {
    const { text } = await open();
    expect(text()).toContain('E-shop běží bez potíží.');
    expect(text()).toContain('Před 2 min');

    shop = { ...shop, status: 'down', lastCheck: iso(-1), lastStatusChange: iso(-1) };
    await minutes(1);

    expect(text()).toContain('E-shop je nedostupný.');
    expect(text()).toContain('Spojení odmítnuto');
    expect(text()).not.toContain('E-shop běží bez potíží.');
    expect(text()).not.toContain('Změna před týdnem');
    expect(asked('metric_series_batch')).toBe(2);
  });

  it('když se pod službou, která je dole, změní stav serveru, změní se do minuty i rada', async () => {
    shop = { ...shop, status: 'down', advice: 'runs' };
    const { text } = await open();
    expect(text()).toContain('Rada: runs.');

    shop = { ...shop, advice: 'out' };
    await minutes(1);
    expect(text()).toContain('Rada: out.');
    expect(text()).not.toContain('Rada: runs.');
  });

  it('každou minutu se ptá jen na stav, na události, verdikt a grafy po deseti minutách', async () => {
    await open();
    const first = asked('monitors');
    await minutes(8);
    expect(asked('monitors')).toBe(first + 8);
    expect([asked('events'), asked('monitor_insights'), asked('metric_series_batch')]).toEqual([1, 1, 1]);
    await minutes(2);
    expect([asked('events'), asked('monitor_insights'), asked('metric_series_batch')]).toEqual([2, 2, 2]);
  });

  it('když se obnovení nepovede, stránka zůstane, stárne dál a hlavička to řekne', async () => {
    const { text, pill } = await open();
    expect(pill()).toBe('fresh');
    const graphs = screen.getAllByTestId('chart').length;

    down = new Set(['monitors', 'events', 'monitor_insights', 'metric_series_batch']);
    await minutes(12);

    expect(pill()).toBe('failed');
    expect(text()).toContain('Před 14 min');
    expect(text()).not.toContain('Před 2 min');
    expect(text()).toContain('E-shop běží bez potíží.');
    expect(screen.getAllByTestId('chart')).toHaveLength(graphs);
    expect(screen.queryByText('Grafy se nepodařilo načíst')).toBeNull();

    down = new Set();
    shop = { ...shop, lastCheck: iso(-12) };
    await minutes(1);
    expect(pill()).toBe('fresh');
  });

  it('verdikt o stavu před výpadkem nezůstane, ani když ten nový nepřijde, a za minutu se zeptá znovu', async () => {
    const { text } = await open();

    shop = { ...shop, status: 'down', lastCheck: iso(-1), lastStatusChange: iso(-1) };
    down = new Set(['monitor_insights', 'events']);
    await minutes(1);
    expect(text()).toContain('Souhrn stavu se nepodařilo načíst.');
    expect(text()).not.toContain('E-shop běží bez potíží.');
    expect(text()).not.toContain('Změna před týdnem');

    down = new Set();
    await minutes(1);
    expect(text()).toContain('E-shop je nedostupný.');
    expect(text()).toContain('Spojení odmítnuto');
  });

  it('nad událostmi z dřívějška řekne, že ty nové nepřišly', async () => {
    await open();
    fireEvent.mouseDown(screen.getByRole('tab', { name: /Události/ }));
    expect(screen.queryByText('Poslední události se nepodařilo načíst.')).toBeNull();
    down = new Set(['monitor_insights']);
    await minutes(10);
    expect(screen.getByText('Poslední události se nepodařilo načíst.')).toBeTruthy();
    down = new Set();
    await minutes(1);
    expect(screen.queryByText('Poslední události se nepodařilo načíst.')).toBeNull();
  });

  it('stránka, která se nenačetla, to zkouší dál sama', async () => {
    down = new Set(['monitors']);
    const { page, text } = await open();
    const alert = within(page).getByRole('alert');
    await minutes(2);
    // The same message, not one that comes and goes.
    expect(within(page).getByRole('alert')).toBe(alert);

    down = new Set();
    await minutes(1);
    expect(text()).toContain('E-shop běží bez potíží.');
  });

  it('na archivovaný monitor se znovu neptá', async () => {
    shop = { ...shop, archived: true, archivedAt: iso(1440), status: 'paused' };
    await open();
    const first = asked('monitors');
    await minutes(12);
    expect([asked('monitors'), asked('events')]).toEqual([first, 1]);
  });
});
