// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';

// ECharts needs a canvas 2D context, jsdom has none: one stub per chart card.
vi.mock('@/components/charts/metric-chart', () => ({
  MetricChart: () => <div data-testid="chart" />,
}));

const role = vi.hoisted(() => ({ isAdmin: false }));
vi.mock('@/api/use-session', async (original) => {
  const real = await original<typeof import('@/api/use-session')>();
  return { ...real, useSession: () => ({ ...real.useSession(), isAdmin: role.isAdmin }) };
});

import { AssetDetailPage } from './asset-detail';

/**
 * W2-2: the router overview stops being a wall - at most six cards chosen by
 * type, a flat line as one sentence, the WAN and LTE charts only inside the
 * combined one, identity-only parameters, one status sentence and the
 * findings once.
 */
const router = {
  id: 6,
  name: 'Router',
  type: 'openwrt',
  target: 'router.example.test',
  status: 'up',
  category: 'Routery',
  assetId: 6,
  lastCheck: '2026-09-23T11:59:00Z',
  lastStatusChange: '2026-09-22T12:00:00Z',
  responseMs: 3,
  cpu: 41.2,
  ram: 38,
  hdd: 12,
  uptimeSeconds: 86_400,
  sinceStatusChangeSeconds: 86_400,
  agentLastSeen: 1,
  os: 'OpenWrt',
  details: { model: 'Turris Omnia', kernel: '5.15', net: 1234.5, tcp_retrans: 17, uptime: 1_209_600 },
};

/** The first render pays for loading the page module; under a full parallel run that is over a second. */
const SLOW = { timeout: 5000 };

const json = (body: unknown, status = 200) =>
  ({
    ok: status >= 200 && status < 300,
    status,
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  }) as Response;

/** Six five-minute points ending now, inside the chart window. */
const pts = (values: number[]) => {
  const end = Math.floor(Date.now() / 1000);
  return values.map((v, i) => [end - (values.length - i) * 300, v]);
};
const series = (label: string, unit: string, values: number[]) => ({ label, unit, points: pts(values) });

const BATCH = {
  series: {
    response_time: series('Doba odezvy', 'ms', [3, 5, 9, 4, 3, 6]),
    cpu: series('Využití CPU', '%', [10, 40, 25, 60, 30, 20]),
    ram: series('Využití paměti', '%', [30, 45, 38, 50, 41, 39]),
    hdd: series('Zaplnění disku', '%', [12, 12, 12, 12, 12, 12]),
    net: series('Síťový provoz na WAN', 'KB/s', [100, 900, 400, 1200, 300, 800]),
    net_lte: series('Síťový provoz na LTE záloze', 'KB/s', [0, 0, 300, 0, 0, 0]),
    temperature_c: series('Teplota CPU (°C)', '°C', [50, 58, 63, 55, 60, 52]),
    iowait: series('Čekání na I/O', '%', [0.3, 0.6, 0.4, 0.5, 0.3, 0.4]),
    load5: series('Load Average (5 min)', '', [0.2, 0.9, 0.5, 0.4, 0.3, 0.6]),
    ram_used_mb: series('Obsazená paměť', 'MB', [200, 260, 230, 250, 240, 220]),
    wifi_clients: series('Wi-Fi klienti', '', [3, 9, 5, 7, 4, 6]),
  },
};

let insights: () => Response = () =>
  json({
    summary: 'Router je v pořádku. WireGuard protějšek neodpovídá.',
    statusSentence: 'Router je v pořádku.',
    tips: [],
    insights: [{ text: 'WireGuard protějšek neodpovídá.' }],
    timeline: [],
  });

const FINDINGS = {
  findings: [
    {
      key: 'insight:6:network',
      source: 'insight',
      kind: 'network',
      severity: 'warning',
      monitorId: 6,
      monitorName: 'Router',
      monitorType: 'openwrt',
      title: 'WireGuard protějšek neodpovídá.',
      detail: null,
      action: null,
      since: null,
    },
  ],
  total: 1,
  offset: 0,
  counts: { critical: 0, warning: 1, info: 0 },
  devices: [],
  monitorsChecked: 1,
  muted: [],
  canMute: false,
  sourceErrors: [],
  insightsCachedAt: null,
  generatedAt: '2026-09-23T12:00:00Z',
};

const api = (url: string): Response => {
  if (url.includes('action=monitors')) return json({ monitors: [router] });
  if (url.includes('action=metric_series_batch')) return json(BATCH);
  if (url.includes('action=monitor_insights')) return insights();
  if (url.includes('action=findings')) return json(FINDINGS);
  if (url.includes('action=router_recommendations'))
    return json({ monitorId: 6, applicable: true, reason: null, items: [], muted: [] });
  return json({});
};

beforeEach(() => {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => Promise.resolve(api(String(input))))
  );
  vi.stubGlobal(
    'ResizeObserver',
    class {
      observe() {}
      unobserve() {}
      disconnect() {}
    }
  );
  vi.stubGlobal(
    'matchMedia',
    vi.fn((query: string) => ({
      matches: false,
      media: query,
      addEventListener: () => {},
      removeEventListener: () => {},
    }))
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  insights = () =>
    json({
      summary: 'Router je v pořádku. WireGuard protějšek neodpovídá.',
      statusSentence: 'Router je v pořádku.',
      tips: [],
      insights: [{ text: 'WireGuard protějšek neodpovídá.' }],
      timeline: [],
    });
});

function renderDetail() {
  return render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter initialEntries={['/infrastructure/6']}>
          <Routes>
            <Route path="/infrastructure/:id" element={<AssetDetailPage />} />
          </Routes>
        </MemoryRouter>
      </TooltipProvider>
    </LanguageProvider>
  );
}

describe('Přehled routeru bez zdi grafů (W2-2, charts-08)', () => {
  it('nejvýš šest karet podle typu; WAN a LTE jen ve společném grafu; rovný disk jedním řádkem', async () => {
    renderDetail();
    expect(await screen.findByText('Provoz po linkách (WAN + LTE)', undefined, SLOW)).toBeTruthy();
    // CPU, RAM, WAN + LTE, temperature, latency - the flat disk is not a card.
    expect(screen.getAllByTestId('chart')).toHaveLength(5);
    expect(screen.queryByText('Síťový provoz na LTE záloze')).toBeNull();

    const flat = screen.getByRole('list', { name: 'Beze změny v tomto období' });
    expect(within(flat).getByText('Zaplnění disku')).toBeTruthy();
    expect(within(flat).getByText('12 %, beze změny')).toBeTruthy();
  });

  it('odkaz z grafu otevře metriku za stejné období', async () => {
    const metrics = () =>
      screen
        .getAllByRole('link')
        .map((a) => a.getAttribute('href') ?? '')
        .filter((href) => href.includes('/metric/'));
    renderDetail();
    await screen.findByText('Provoz po linkách (WAN + LTE)', undefined, SLOW);
    expect(metrics().length).toBeGreaterThan(3);
    expect(metrics().filter((href) => !href.endsWith('?range=24h'))).toEqual([]);
    fireEvent.click(screen.getByRole('button', { name: '30d' }));
    await waitFor(() => expect(metrics().length).toBeGreaterThan(3), SLOW);
    expect(metrics().filter((href) => !href.endsWith('?range=30d'))).toEqual([]);
  });

  it('dlaždice se obarví jen po překročení limitu a píše česká čísla (CR-8, C-1)', async () => {
    const full = { ...router, hdd: 97 };
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        const url = String(input);
        return Promise.resolve(url.includes('action=monitors') ? json({ monitors: [full] }) : api(url));
      })
    );
    renderDetail();
    const disk = await screen.findByText('97 %', undefined, SLOW);
    expect(disk.closest('[data-tone]')?.getAttribute('data-tone')).toBe('down');
    const cpu = screen.getByText('41,2 %');
    expect(cpu.closest('[data-tone]')).toBeNull();
  });

  it('odznak Události počítá, co karta ukazuje, a běh má skutečné časy (V-15)', async () => {
    insights = () =>
      json({
        summary: 'Router je v pořádku.',
        statusSentence: 'Router je v pořádku.',
        tips: [],
        insights: [],
        timeline: [
          { type: 'status_changed_down', description: null, at: '2026-09-21 10:40:00', relative: 'před 3 dny' },
          { type: 'status_changed_down', description: null, at: '2026-09-21 10:00:00', relative: 'před 3 dny' },
          { type: 'status_changed_up', description: null, at: '2026-09-21 09:00:00', relative: 'před 3 dny' },
        ],
      });
    renderDetail();
    const tab = await screen.findByRole('tab', { name: /Události/ }, SLOW);
    await waitFor(() => expect(tab.textContent).toBe('Události2'));
  });

  it('skupiny metrik bez přepočtů RAM v MB a load5/15', async () => {
    renderDetail();
    await screen.findByText('Provoz po linkách (WAN + LTE)', undefined, SLOW);
    expect(screen.getByText('Čekání na I/O')).toBeTruthy();
    expect(screen.getByText('Wi-Fi klienti')).toBeTruthy();
    expect(screen.queryByText('Obsazená paměť')).toBeNull();
    expect(screen.queryByText('Load Average (5 min)')).toBeNull();
  });
});

describe('Každý fakt jednou (W2-2, clutter-03/17, honest-21)', () => {
  it('Parametry drží jen identitu, ne čísla z dlaždic a grafů', async () => {
    renderDetail();
    // The identity panel - a labelled region, main's "Parametry" card under its short name.
    const params = await screen.findByRole('region', { name: 'Parametry' }, SLOW);
    expect(within(params).getByText('Turris Omnia')).toBeTruthy();
    for (const gone of ['Odezva', 'Síťový průtok (Rx/Tx)', 'TCP Retransmissions (/proc/net/snmp)']) {
      expect(within(params).queryByText(gone), gone).toBeNull();
    }
  });

  it('„Online nepřetržitě“ a „Uptime zařízení“ jsou dvě různé dlaždice', async () => {
    renderDetail();
    expect(await screen.findByText('Online nepřetržitě', undefined, SLOW)).toBeTruthy();
    const device = screen.getByText('Uptime zařízení').closest('[data-slot="stat-block"]') as HTMLElement;
    expect(within(device).getByText('14 d')).toBeTruthy();
  });

  it('souhrn: věta o stavu, zjištění jednou, žádná žárovka ani čip „Typ“', async () => {
    renderDetail();
    expect(await screen.findByText('Router je v pořádku.', undefined, SLOW)).toBeTruthy();
    expect(await screen.findAllByText('WireGuard protějšek neodpovídá.')).toHaveLength(1);
    expect(screen.queryByText(/💡/)).toBeNull();
    expect(screen.queryByText(/^Typ: /)).toBeNull();
    expect(screen.queryByText('Všechny testy OK')).toBeNull();
  });

  it('selhání souhrnu je hlasité, ne prázdná karta', async () => {
    insights = () => json({ error: 'database_unavailable' }, 500);
    renderDetail();
    expect(await screen.findByText('Souhrn stavu se nepodařilo načíst.', undefined, SLOW)).toBeTruthy();
  });

  it.each([true, false])(
    'upravit monitor nabídne jen správci (%s), ostatním ani prázdné menu na telefonu',
    async (isAdmin) => {
      role.isAdmin = isAdmin;
      renderDetail();
      await screen.findByText('Souhrn stavu', {}, SLOW);
      expect(screen.queryByRole('button', { name: 'Upravit monitor' }) !== null).toBe(isAdmin);
      expect(screen.queryByRole('button', { name: 'Akce zařízení' }) !== null).toBe(isAdmin);
      role.isAdmin = false;
    }
  );

  it('záložky mají krátké názvy, které se nezalomí', async () => {
    renderDetail();
    const tablist = await screen.findByRole('tablist', undefined, SLOW);
    expect(tablist.className).toContain('*:whitespace-nowrap');
    const names = within(tablist)
      .getAllByRole('tab')
      .map((tab) => tab.textContent);
    expect(names).toEqual(['Přehled', 'Procesy', 'Události']);
  });
});

describe('Aktualizace systému: každý fakt jednou', () => {
  const server = (details: Record<string, unknown>) => ({
    ...router,
    name: 'Server',
    type: 'vps',
    os: 'Debian GNU/Linux 13',
    details: { kernel: '6.12', ...details },
  });
  const finding = (kind: string, title: string) => ({
    ...FINDINGS.findings[0],
    key: `update:6:${kind}`,
    source: 'update',
    kind,
    severity: 'info',
    title,
  });
  const show = (monitor: unknown, findings: unknown[]) => {
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        const url = String(input);
        if (url.includes('action=monitors')) return Promise.resolve(json({ monitors: [monitor] }));
        if (url.includes('action=findings')) return Promise.resolve(json({ ...FINDINGS, findings }));
        return Promise.resolve(api(url));
      })
    );
    renderDetail();
  };

  it('server čekající na restart to má v nálezech, ne ještě ve štítku', async () => {
    show(server({ reboot_required: true }), [finding('reboot_pending', 'Server čeká na restart')]);
    expect(await screen.findByText('Server čeká na restart', undefined, SLOW)).toBeTruthy();
    expect(screen.queryAllByText(/restart/)).toHaveLength(1);
  });

  it.each([
    ['samy, s počtem', { auto: true, pending: 4 }, 'instalují se samy, čeká 4'],
    ['samy, nic nečeká', { auto: true, pending: 0 }, 'instalují se samy, čeká 0'],
    ['samy, počet neznámý', { auto: true, pending: null }, 'instalují se samy'],
    ['ručně: počet je v nálezu', { auto: false, pending: 12 }, 'ručně'],
    ['neví se jak, počet ano', { auto: null, pending: 7 }, 'čeká 7'],
  ])('řádek v parametrech: %s', async (_name, updates, text) => {
    show(server({ updates }), []);
    const params = await screen.findByRole('region', { name: 'Parametry' }, SLOW);
    expect(within(params).getByText('Aktualizace systému')).toBeTruthy();
    expect(within(params).getByText(text)).toBeTruthy();
  });

  it.each([
    ['agent blok neposílá', {}],
    ['neví se nic', { updates: { auto: null, pending: null } }],
  ])('bez údaje řádek není: %s', async (_name, details) => {
    show(server(details), []);
    const params = await screen.findByRole('region', { name: 'Parametry' }, SLOW);
    expect(within(params).getByText('6.12')).toBeTruthy();
    expect(within(params).queryByText('Aktualizace systému')).toBeNull();
  });
});

describe('Server, který nejde', () => {
  const server = { ...router, id: 6, name: 'Donald', type: 'teamspeak', assetId: 31, details: {} };
  const link = {
    panel: 'https://panel.example.org',
    state: 'offline',
    error: null,
    detail: null,
    checkedAt: new Date().toISOString(),
    autoStart: false,
    people: [],
    starts: [],
  };
  const services = {
    agent: { monitorId: 6, name: 'Donald', seenAt: new Date().toISOString() },
    services: [{ name: 'teamspeak', state: 'failed' }],
    rule: null,
    restarts: [],
  };
  const power = { state: null, error: null, checkedAt: null, next: 'start', nextAt: null, starts: [] as object[] };
  let powerNow = power;
  /** Opens the page and returns whose services and links it asked for. */
  const open = async (isAdmin: boolean, status: string, more: object = {}) => {
    role.isAdmin = isAdmin;
    const asked: string[] = [];
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        const url = String(input);
        if (/action=(hosting_link|service_restart|server_power)/.test(url)) asked.push(url.replace(/.*action=/, ''));
        if (url.includes('action=monitors')) {
          return Promise.resolve(json({ monitors: [{ ...server, status, ...more }] }));
        }
        if (url.includes('action=service_restart')) return Promise.resolve(json(services));
        if (url.includes('action=server_power')) return Promise.resolve(json({ link: powerNow }));
        return Promise.resolve(url.includes('action=hosting_link') ? json({ link }) : api(url));
      })
    );
    renderDetail();
    await screen.findByText('Router je v pořádku.', undefined, SLOW);
    return asked;
  };
  afterEach(() => {
    role.isAdmin = false;
    powerNow = power;
    vi.useRealTimers();
  });

  it('správci ve výpadku nabídne restart služby i zapnutí serveru', async () => {
    const asked = await open(true, 'down');
    expect(await screen.findByRole('button', { name: 'Zapnout server' })).toBeTruthy();
    expect(await screen.findByRole('button', { name: 'Restartovat službu teamspeak' })).toBeTruthy();
    expect(asked.sort()).toEqual(['hosting_link&asset_id=31', 'service_restart&monitor_id=6']);
  });

  it.each([
    [true, 'up'],
    [false, 'down'],
  ])('správce %s, stav %s: na panel ani na služby se stránka neptá', async (isAdmin, status) => {
    expect(await open(isAdmin, status)).toEqual([]);
    expect(screen.queryByRole('button', { name: /Zapnout server|Restartovat službu/ })).toBeNull();
  });

  // The trouble may be on another monitor of the same server, so this one's state does not matter.
  it.each(['down', 'up'])('uživatel s povolením má tlačítko i ve stavu %s, restart služby ne', async (status) => {
    const asked = await open(false, status, { canStartServer: true });
    expect(await screen.findByRole('button', { name: 'Zapnout server' })).toBeTruthy();
    expect(screen.queryByRole('button', { name: /Restartovat službu/ })).toBeNull();
    expect(asked).toEqual(['server_power&asset_id=31']);
  });

  it('až se server ozve, načte se znovu stav, souhrn i události, ne jen rámeček', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    await open(false, 'down', { canStartServer: true });
    await screen.findByRole('button', { name: 'Zapnout server' });
    const loaded = () =>
      ['action=monitors', 'action=monitor_insights', 'action=events'].map(
        (action) => vi.mocked(fetch).mock.calls.filter(([url]) => String(url).includes(action)).length
      );
    expect(loaded()).toEqual([1, 1, 1]);
    powerNow = { ...power, next: 'fine' };
    await act(() => vi.advanceTimersByTimeAsync(30_000));
    expect(await screen.findByText(/žádnou potíž nevidí/)).toBeTruthy();
    await waitFor(() => expect(loaded()).toEqual([2, 2, 2]));
  });
});
