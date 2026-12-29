// @vitest-environment jsdom
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Outlet, Route, Routes } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { DashboardPage } from './dashboard';
import { withNewTiles } from '@/components/dashboard-layout';

/**
 * A saved layout used to lose the router and server cards for good: they were
 * neither in the catalogue nor among the sections a layout can draw. Layouts
 * saved before the catalogue offered them get them back, and one that turned
 * them off keeps them off.
 */
const json = (body: unknown) => ({ ok: true, status: 200, json: () => Promise.resolve(body) }) as Response;

const catalog = [
  { key: 'alerts', label: 'Výstrahy', kind: 'panel', available: true, samples: null },
  { key: 'devices', label: 'Routery a servery', kind: 'panel', available: true, samples: null },
  { key: 'metric_cpu', label: 'CPU', kind: 'metric', available: true, samples: 5 },
];

let offered: unknown[] = catalog;
let tiles: unknown[] = [];
/** What the server says about the saved layout instead of the layout, null = the layout. */
let refused: Response | null = null;
const DONALD = [{ id: 2, name: 'Donald', type: 'vps', status: 'up', target: 'donald', lastCheck: null }];
let monitors: unknown[] = DONALD;
function api(input: RequestInfo | URL): Promise<Response> {
  const url = String(input);
  if (url.includes('action=monitors')) return Promise.resolve(json({ monitors }));
  if (url.includes('action=dashboard_layout')) return Promise.resolve(refused ?? json({ catalog: offered, tiles }));
  if (url.includes('action=public_status'))
    return Promise.resolve(
      json({ totalMonitors: 1, downMonitors: 0, uptimePercent: 100, avgLatencyMs: 5.4, nodes: [] })
    );
  if (url.includes('action=daily_uptime')) return Promise.resolve(json({ series: {} }));
  return Promise.resolve(json({}));
}

beforeAll(async () => {
  await Promise.all([
    import('@/components/findings-list'),
    import('@/components/uptime-heatmap'),
    import('@/components/regions-panel'),
    import('@/components/dashboard-layout-editor'),
    import('./dashboard-traffic'),
    import('./dashboard-panels'),
  ]);
}, 30_000);

beforeEach(() => {
  monitors = DONALD;
  refused = null;
  offered = catalog;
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
  vi.unstubAllGlobals();
});

/** @param alerts What the shell's bell counts, null = not known. */
const show = (alerts: number | null = 0) =>
  render(
    <LanguageProvider>
      <MemoryRouter initialEntries={['/?view=panels']}>
        <Routes>
          <Route element={<Outlet context={alerts} />}>
            <Route path="*" element={<DashboardPage />} />
          </Route>
        </Routes>
      </MemoryRouter>
    </LanguageProvider>
  );

describe('Dashboard: karty routerů a serverů ve vlastním rozložení', () => {
  it('rozložení uložené dřív o ně nepřijde', async () => {
    tiles = [{ key: 'alerts', visible: true, size: 'normal' }];
    show();
    expect(await screen.findByText('Routery a servery')).toBeTruthy();
    expect(await screen.findByText('Průměrná odezva 5,4 ms')).toBeTruthy();
  });

  it('rozložení, které je vypnulo, je neukáže', async () => {
    tiles = [
      { key: 'alerts', visible: true, size: 'normal' },
      { key: 'devices', visible: false, size: 'wide' },
    ];
    show();
    await waitFor(() => expect(screen.getAllByText(/Aktivní výstrahy/).length).toBeGreaterThan(0));
    expect(screen.queryByText('Routery a servery')).toBeNull();
  });
});

describe('Dashboard: uložené rozložení, které nepřišlo', () => {
  const FAILED = 'Rozložení se nepodařilo načíst.';

  it.each([
    ['server odmítne', { ok: false, status: 500, json: () => Promise.resolve({ error: 'nope' }) } as Response],
    ['odpověď rozložení nemá', json({ catalog })],
  ])('%s: stránka to řekne a po opakování ho má', async (_case, answer) => {
    tiles = [{ key: 'alerts', visible: true, size: 'normal' }];
    refused = answer;
    show();
    const note = (await screen.findByText(FAILED)).closest('[role="alert"]') as HTMLElement;
    // The default page meanwhile, which has no such panel.
    expect(await screen.findByRole('heading', { name: /Vyžaduje pozornost/ })).toBeTruthy();
    expect(screen.queryByRole('heading', { name: /Aktivní výstrahy/ })).toBeNull();

    refused = null;
    fireEvent.click(within(note).getByRole('button', { name: 'Zkusit znovu' }));
    expect(await screen.findByRole('heading', { name: /Aktivní výstrahy/ })).toBeTruthy();
    expect(screen.queryByText(FAILED)).toBeNull();
  });

  it('uložením nového rozložení je po poznámce', async () => {
    tiles = [{ key: 'alerts', visible: true, size: 'normal' }];
    refused = { ok: false, status: 500, json: () => Promise.resolve({ error: 'nope' }) } as Response;
    show();
    await screen.findByText(FAILED);
    refused = null;
    fireEvent.click(await screen.findByRole('button', { name: 'Upravit rozložení' }));
    fireEvent.click((await screen.findAllByTitle('Přepnout šířku dlaždice'))[0]);
    fireEvent.click(screen.getByRole('button', { name: 'Uložit rozložení' }));
    expect(await screen.findByRole('heading', { name: /Aktivní výstrahy/ })).toBeTruthy();
    expect(screen.queryByText(FAILED)).toBeNull();
  });

  it('kdo si rozložení neuložil, o něm nečte', async () => {
    tiles = [];
    show();
    expect(await screen.findByText('Routery a servery')).toBeTruthy();
    expect(screen.queryByText(FAILED)).toBeNull();
  });
});

it('Aktivní výstrahy: adresa je i s portem a router bez adresy má jen svůj typ', async () => {
  tiles = [{ key: 'alerts', visible: true, size: 'normal' }];
  monitors = [
    { id: 1, name: 'Databáze', type: 'port', status: 'down', target: 'db.example.test', port: 3306 },
    { id: 2, name: 'Router', type: 'openwrt', status: 'warning', target: '' },
  ];
  show();
  expect(await screen.findByText('Offline · port · db.example.test:3306')).toBeTruthy();
  expect(screen.getByText('Varování · openwrt')).toBeTruthy();
});

describe('Aktivní výstrahy: všechny služby běží, ale zvonek něco počítá', () => {
  const allClear = /Žádné aktivní výstrahy/;

  it('místo „žádné výstrahy“ vede na upozornění', async () => {
    tiles = [{ key: 'alerts', visible: true, size: 'normal' }];
    show(2);
    const link = await screen.findByRole('link', { name: /Upozornění k řešení: 2/ });
    expect(link.getAttribute('href')).toBe('/insights');
    expect(screen.queryByText(allClear)).toBeNull();
  });

  it('klid ohlásí jen tehdy, když se ví, že nic není', async () => {
    tiles = [{ key: 'alerts', visible: true, size: 'normal' }];
    const page = show(null);
    // Once in the sentence over the health ring, once in this card.
    expect(await screen.findAllByText('Žádný výpadek')).toHaveLength(2);
    expect(screen.queryByText(allClear)).toBeNull();
    page.unmount();
    show(0);
    expect(await screen.findByText(allClear)).toBeTruthy();
  });
});

/** The panel under a heading. */
const panel = async (name: RegExp) =>
  (await screen.findByRole('heading', { name })).closest('[data-slot="panel"]') as HTMLElement;

it('editor nabízí nenastavenou stránku v tom pořadí, v jakém ji člověk vidí', async () => {
  const entry = (key: string, label: string) => ({ key, label, kind: 'panel', available: true, samples: null });
  const PANELS = [
    entry('health', 'Stavy monitorů'),
    entry('monitors', 'Sledované monitory a služby'),
    entry('uptime_history', 'Historie dostupnosti'),
    entry('devices', 'Routery a servery'),
    entry('attention', 'Vyžaduje pozornost'),
  ];
  offered = PANELS;
  tiles = [];
  show();
  await screen.findByText('Routery a servery');
  const headings = screen.getAllByRole('heading', { level: 2 }).map((h) => h.textContent ?? '');
  const onPage = headings.flatMap((text) => PANELS.filter(({ label }) => text.startsWith(label)).map((p) => p.label));

  fireEvent.click(screen.getByRole('button', { name: 'Upravit rozložení' }));
  const dialog = within(await screen.findByRole('dialog'));
  const rows = await dialog.findAllByRole('listitem');
  const switchedOn = rows.filter((row) => within(row).queryByTitle('Skrýt'));
  expect(switchedOn.map((row) => row.querySelector('.font-semibold')?.textContent)).toEqual(onPage);
  expect(onPage).toHaveLength(4);
});

describe('Aktivní výstrahy: klid, ale ne všechno běží', () => {
  it.each(['maintenance', 'paused'])('stav %s není „všechny služby jsou online“', async (status) => {
    tiles = [{ key: 'alerts', visible: true, size: 'normal' }];
    monitors = [...DONALD, { id: 3, name: 'Wiki', type: 'web', status, target: 'https://wiki.example.test' }];
    show(0);
    const card = within(await panel(/Aktivní výstrahy/));
    expect(await card.findByText('Žádný výpadek ani varování')).toBeTruthy();
    expect(card.queryByText(/všechny sledované služby jsou online/)).toBeNull();
  });
});

describe('Stavy monitorů: slova a barvy jako všude jinde', () => {
  const fresh = (id: number) => ({ id, name: `Nový ${id}`, type: 'web', status: 'unknown', statusKey: 'unknown_new' });

  it('nový monitor čeká na data, zmlklý agent mlčí, a oba vedou na seznam', async () => {
    tiles = [{ key: 'health', visible: true, size: 'normal' }];
    monitors = [
      ...DONALD,
      fresh(3),
      { id: 4, name: 'Router', type: 'openwrt', status: 'unknown', statusKey: 'unknown_stale' },
    ];
    show();
    const card = within(await panel(/Stavy monitorů/));
    expect((await card.findByRole('img')).getAttribute('aria-label')).toBe('1 Online, 1 Agent mlčí, 1 Čeká na data');
    for (const state of [/^Čeká na data1/, /^Agent mlčí1/]) {
      expect(card.getByRole('link', { name: state }).getAttribute('href')).toBe('/infrastructure?status=unknown');
    }
    expect(card.queryByText('Neznámý')).toBeNull();
  });

  it('dokud nikdo nic nezměřil, není zdravých 0 %', async () => {
    tiles = [{ key: 'health', visible: true, size: 'normal' }];
    monitors = [fresh(3), fresh(4)];
    show();
    const card = within(await panel(/Stavy monitorů/));
    await card.findByRole('img');
    expect(card.getByText('Zdravých').previousElementSibling?.textContent).toBe('—');
    expect(screen.queryByText('0 %')).toBeNull();
  });
});

describe('withNewTiles', () => {
  it('přidá jen neznámé dlaždice, panel zapnutý, metriku vypnutou', () => {
    const merged = withNewTiles([{ key: 'alerts', visible: false, size: 'normal' }], catalog as never);
    expect(merged).toEqual([
      { key: 'alerts', visible: false, size: 'normal' },
      { key: 'devices', visible: true, size: 'wide' },
      { key: 'metric_cpu', visible: false, size: 'normal' },
    ]);
  });
});
