// @vitest-environment jsdom
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { DashboardPage } from './dashboard';
import { Header } from '@/components/layout/header';
import { ShellProvider } from '@/components/layout/shell-context';

/**
 * The dashboard's live cue is judged from the newest measurement in the
 * list and from whether the last refresh worked: a failed minute refresh
 * keeps the last good list on screen and turns the pill into a warning,
 * never a pulsing "Živě" over data nobody could refresh.
 *
 * The pill lives in the shell's header now (NetPulse shell): the page hands
 * it its freshness through usePageChrome, so the test renders the header
 * with the page, as the app does.
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const NOW = Date.UTC(2026, 8, 25, 10, 0, 0);

let monitorsOk = true;
let summaryOk = true;
let donald = 'up';
/** A router brings the traffic card. */
let router = false;
/** What the monitor list says about cron, an older server says nothing. */
let collectionFresh: boolean | undefined;
function api(input: RequestInfo | URL): Promise<Response> {
  const url = String(input);
  if (url.includes('action=monitors'))
    return Promise.resolve(
      monitorsOk
        ? json({
            collectionFresh,
            monitors: [
              {
                id: 1,
                name: 'BloodKings.eu',
                type: 'web',
                status: 'up',
                target: 'https://bloodkings.eu',
                // The newest check wins: 40 s old, the older one does not decide.
                lastCheck: new Date(NOW - 40_000).toISOString(),
              },
              {
                id: 2,
                name: 'Donald',
                type: 'vps',
                status: donald,
                target: 'donald',
                lastCheck: new Date(NOW - 900_000).toISOString(),
              },
              ...(router ? [{ id: 3, name: 'Turris', type: 'openwrt', status: 'up', target: '' }] : []),
            ],
          })
        : json({ error: 'database_unavailable' }, 500)
    );
  if (url.includes('action=dashboard_layout')) return Promise.resolve(json({ catalog: [], tiles: [] }));
  if (url.includes('action=public_status'))
    return Promise.resolve(
      summaryOk
        ? json({ totalMonitors: 2, downMonitors: 0, uptimePercent: 100, avgLatencyMs: 50, nodes: [] })
        : json({ error: 'database_unavailable' }, 500)
    );
  if (url.includes('action=daily_uptime')) return Promise.resolve(json({ series: {} }));
  return Promise.resolve(json({}));
}

// The dashboard loads four panels lazily (UX wave 2). Their first import is a
// module transform, and inside the timed test on a busy machine it pushed the
// run past the 5 s limit; warming them here keeps the test about the page.
beforeAll(async () => {
  await Promise.all([
    import('@/components/findings-list'),
    import('@/components/uptime-heatmap'),
    import('@/components/regions-panel'),
    import('@/components/dashboard-layout-editor'),
    // The traffic card's chunk brings the chart library.
    import('./dashboard-traffic'),
    import('./dashboard-panels'),
  ]);
}, 30_000);

beforeEach(() => {
  monitorsOk = true;
  summaryOk = true;
  donald = 'up';
  router = false;
  collectionFresh = undefined;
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

function renderAt(path: string) {
  const { container } = render(
    <LanguageProvider>
      <MemoryRouter initialEntries={[path]}>
        <ShellProvider>
          <Header />
          <DashboardPage />
        </ShellProvider>
      </MemoryRouter>
    </LanguageProvider>
  );
  return { container, pill: () => container.querySelector('[data-slot="pill"][data-state]') };
}

const minutes = (n: number) => act(() => vi.advanceTimersByTimeAsync(n * 60_000).then(() => {}));

describe('Otevřený přehled se ptá znovu', () => {
  const FAILED = 'Stav infrastruktury se nepodařilo načíst';
  const asked = (what: string) => vi.mocked(fetch).mock.calls.filter(([url]) => String(url).includes(what)).length;

  // The banner asked by itself and once: a failure at the start stood above
  // live figures for good, and a later one was not said at all.
  it('pruh o selhaném souhrnu odejde s další odpovědí a s dalším selháním přijde', async () => {
    summaryOk = false;
    renderAt('/');
    expect(await screen.findByText(FAILED)).toBeTruthy();
    summaryOk = true;
    await minutes(1);
    await waitFor(() => expect(screen.queryByText(FAILED)).toBeNull());
    summaryOk = false;
    await minutes(1);
    expect(await screen.findByText(FAILED)).toBeTruthy();
  });

  it('panely: historie, zjištění a trendy znovu, když se změní stav nebo uplyne deset minut', async () => {
    renderAt('/?view=panels');
    const all = () => ['=daily_uptime', '=findings', 'monitor_id=2&metric=cpu', 'monitor_id=1&metric=resp'].map(asked);
    await waitFor(() => expect(all()).toEqual([1, 1, 1, 1]));
    await minutes(1);
    expect(all()).toEqual([1, 1, 1, 1]);
    donald = 'down';
    await minutes(1);
    await waitFor(() => expect(all()).toEqual([2, 2, 2, 2]));
    await minutes(8);
    await waitFor(() => expect(all()).toEqual([3, 3, 3, 3]));
  });

  it('panely: provoz routeru každou minutu', async () => {
    router = true;
    renderAt('/?view=panels');
    await waitFor(() => expect(asked('monitor_id=3&metric=net')).toBe(1));
    await minutes(1);
    await waitFor(() => expect(asked('monitor_id=3&metric=net')).toBe(2));
  });
});

describe('Dashboard: pilulka čerstvosti (živě jen z časů měření)', () => {
  // Cron died seconds after its last check: every reading is still fresh by its age.
  it.each([
    ['přehled', '/'],
    ['panely', '/?view=panels'],
  ])('sběr dat stojí, %s: pilulka neříká „Živě“ a věta „žádný výpadek“', async (_name, path) => {
    collectionFresh = false;
    const { container, pill } = renderAt(path);
    await waitFor(() => expect(pill()?.getAttribute('data-state')).toBe('unverified'));
    expect(screen.queryByText('Živě')).toBeNull();
    expect(screen.getAllByText('Stav služeb nelze ověřit').length).toBeGreaterThan(0);
    expect(container.textContent).not.toMatch(/Žádný výpadek|bez výpadku|vše v normálu/);
  });

  it('čerstvý seznam „Živě“ podle nejnovější kontroly; selhané obnovení = varování a seznam zůstane', async () => {
    const { pill } = renderAt('/?view=panels');
    await waitFor(() => expect(pill()?.getAttribute('data-state')).toBe('fresh'));
    expect(pill()?.textContent).toMatch(/Živě· 4\d s/);

    monitorsOk = false;
    await act(async () => {
      await vi.advanceTimersByTimeAsync(60_000);
    });
    await waitFor(() => expect(pill()?.getAttribute('data-state')).toBe('failed'));
    expect(pill()?.textContent).toContain('Obnovení selhalo');
    // The last good list is still there, and says it is stale.
    expect(screen.getAllByText('Donald').length).toBeGreaterThan(0);
    expect(screen.getAllByText(/Obnovení selhalo, data mohou být zastaralá/).length).toBeGreaterThan(0);
  });
});
