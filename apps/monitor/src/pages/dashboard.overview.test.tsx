// @vitest-environment jsdom
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Outlet, Route, Routes, useLocation } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { DashboardPage } from './dashboard';

/**
 * The summary is the first thing everybody sees, so every state it can be in
 * has to be honest: no zeros before the first answer, no all-clear from a
 * list that failed, and a missing history that says it is missing.
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const CHECKED = '2026-12-25T02:00:00+01:00';
const MONITORS = [
  { id: 1, name: 'Hlavní web', type: 'web', status: 'up', target: 'https://example.test', responseMs: 107 },
  {
    id: 2,
    name: 'Blog',
    type: 'web',
    status: 'down',
    target: 'https://blog.example.test',
    responseMs: null,
    lastStatusChange: '2026-12-25T01:35:00+01:00',
    sinceStatusChangeSeconds: 1500,
  },
  { id: 3, name: 'VPS db01', type: 'vps', status: 'up', target: 'db01', responseMs: 29, hdd: 92, assetName: 'Sklep' },
].map((m) => ({ lastCheck: CHECKED, ...m }));

const day = (n: number, over: object = {}) => ({
  date: `${n}. 12.`,
  day: `2026-12-${String(n).padStart(2, '0')}`,
  status: 'up',
  uptimePct: 100,
  avgMs: 50,
  ...over,
});
const SERIES = {
  1: [day(24), day(25)],
  2: [day(24), day(25, { status: 'down', uptimePct: 98.2, avgMs: null, detail: 'Výpadek 25 min' })],
  3: [day(24), day(25)],
};
const WINDOWS = {
  windows: {
    1: { d30: 100, since: '2026-11-01' },
    2: { d30: 99.996, since: '2026-11-01' },
    3: { d30: 99.97, since: '2026-12-22' },
  },
  windowStart: { d30: '2026-11-26' },
};

// The role alone. One stable object: the page loads its list again when the session changes.
const signedIn = vi.hoisted(() => ({ session: { authenticated: true }, isAdmin: true, loading: false }));
vi.mock('@/api/use-session', () => ({ useSession: () => signedIn }));

type Handler = (url: string) => Promise<Response>;
const never: Handler = () => new Promise(() => {});
const fail: Handler = () => Promise.resolve(json({ error: 'database_unavailable' }, 500));

function api(overrides: Record<string, Handler> = {}) {
  return vi.fn((input: RequestInfo | URL): Promise<Response> => {
    const url = String(input);
    const answer = (body: unknown) => Promise.resolve(json(body));
    for (const [action, handler] of Object.entries(overrides)) {
      if (url.includes(`action=${action}`)) return handler(url);
    }
    if (url.includes('action=monitors')) return answer({ monitors: MONITORS });
    if (url.includes('action=dashboard_layout')) return answer({ catalog: [], tiles: [] });
    if (url.includes('action=public_status'))
      return answer({ totalMonitors: 3, downMonitors: 1, uptimePercent: 99.95, avgLatencyMs: 68, nodes: [] });
    if (url.includes('action=daily_uptime')) return answer({ series: SERIES });
    if (url.includes('action=uptime_windows')) return answer(WINDOWS);
    return answer({});
  });
}
const calls = (fetchMock: ReturnType<typeof api>, action: string) =>
  fetchMock.mock.calls.filter(([url]) => String(url).includes(`action=${action}`)).length;

// The other two views load on demand. Warm, they do not count into a test's time.
beforeAll(async () => {
  await Promise.all([import('./dashboard-panels'), import('@/components/monitor-table')]);
}, 30_000);

let clock = Date.UTC(2026, 11, 25, 1, 0, 0);
let wide = true;
/** What the browser remembers between two visits. The test environment has no storage of its own. */
const stored = new Map<string, string>();
beforeEach(() => {
  // usePublicStatus shares answers for ten seconds at module level.
  clock += 60 * 60_000;
  wide = true;
  signedIn.isAdmin = true;
  stored.clear();
  vi.stubGlobal('localStorage', {
    getItem: (key: string) => stored.get(key) ?? null,
    setItem: (key: string, value: string) => void stored.set(key, value),
  });
  vi.spyOn(Date, 'now').mockImplementation(() => clock);
  vi.stubGlobal(
    'matchMedia',
    vi.fn((query: string) => ({
      matches: query.includes('min-width: 1280px') && wide,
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
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

function Address() {
  const { pathname, search } = useLocation();
  return <output data-testid="address">{pathname + search}</output>;
}

/** @param alerts What the shell's bell counts, null = not known. */
const pageAt = (entry: string, alerts: number | null) => (
  <LanguageProvider>
    <MemoryRouter initialEntries={[entry]}>
      <Routes>
        <Route element={<Outlet context={alerts} />}>
          <Route path="*" element={<DashboardPage />} />
        </Route>
      </Routes>
      <Address />
    </MemoryRouter>
  </LanguageProvider>
);
const renderPage = (entry = '/', alerts: number | null = 0) => render(pageAt(entry, alerts));

const tile = (label: string) =>
  screen.getByText(label, { selector: 'span' }).closest('[data-slot="stat-block"]') as HTMLElement;
const figure = (label: string) => tile(label).querySelector('p > span.figure')?.textContent;
const services = () => [...document.querySelectorAll<HTMLElement>('[data-service]')];
const service = (name: string) => services().find((el) => el.textContent?.includes(name)) as HTMLElement;
const findService = (name: string) =>
  waitFor(() => {
    const el = service(name);
    if (!el) throw new Error(`no service ${name}`);
    return el;
  });
const problem = () => screen.queryByRole('region', { name: 'Nejzávažnější problém' });
const pick = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

describe('Souhrn: běžný den', () => {
  it('říká, co běží, co je nejhorší, a řadí služby od nejhorší', async () => {
    vi.stubGlobal('fetch', api());
    renderPage();
    await waitFor(() => expect(within(service('Blog')).getByText(/^99,99.%$/)).toBeTruthy());

    expect(figure('Služby online')).toBe('2 / 3');
    // The full disk is the warning: the list shows it amber, so the sentence must not call the fleet clear.
    expect(within(tile('Služby online')).getByText('1 výpadek, 1 varování')).toBeTruthy();
    expect(figure('Dostupnost · 30 dní')).toBe('99,95 %');
    expect(figure('Průměrná odezva')).toBe('68 ms');

    expect(services().map((el) => el.dataset.service)).toEqual(['2', '3', '1']);
    expect(problem()?.textContent).toMatch(/^Blog · Služba je nedostupnáOd 25\. 12\. 2026 .*· 25 min/);
    expect(within(problem()!).getByRole('link').getAttribute('href')).toBe('/infrastructure/2');
  });

  it('zaplněný disk: u služby není zelené Online, ale oranžové i s důvodem', async () => {
    vi.stubGlobal('fetch', api());
    renderPage();
    const row = await findService('VPS db01');
    expect(within(row).getByText('Online').closest('[data-slot="pill"]')?.getAttribute('data-tone')).toBe('warning');
    expect(within(row).getByText('Disk na 92 %')).toBeTruthy();
    expect(within(row).getByText('Server s agentem · Sklep')).toBeTruthy();
    // Watched since the 22nd: the figure covers three days, not thirty.
    await waitFor(() => expect(within(row).getByText('od 22. 12.')).toBeTruthy());
    expect(within(service('Hlavní web')).queryByText(/^od /)).toBeNull();
  });

  it('dostupnost se nezaokrouhlí na 100 %, když služba výpadek měla', async () => {
    vi.stubGlobal('fetch', api());
    renderPage();
    await waitFor(() => expect(within(service('Hlavní web')).getByText(/^100,00.%$/)).toBeTruthy());
    expect(within(service('Blog')).getByText(/^99,99.%$/)).toBeTruthy();
  });

  it('„Zobrazit všechny (2)“ nechá v seznamu právě dvě služby a dá se vrátit', async () => {
    vi.stubGlobal('fetch', api());
    renderPage();
    // A search left in the field must not hide one of the two the button promises.
    fireEvent.change(await screen.findByLabelText('Hledat službu…'), { target: { value: 'blog' } });
    fireEvent.click(await screen.findByRole('button', { name: 'Zobrazit všechny (2)' }));
    expect(services().map((el) => el.dataset.service)).toEqual(['2', '3']);
    expect(screen.getByText('Zobrazeno 2 z 3 monitorovaných služeb').getAttribute('role')).toBe('status');

    fireEvent.change(screen.getByLabelText('Hledat službu…'), { target: { value: 'nic takového' } });
    expect(screen.getByText('Žádná služba neodpovídá filtru.')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Zobrazit všechny služby' }));
    expect(services()).toHaveLength(3);
  });

  it('řadí podle dostupnosti a hledá i podle druhu služby', async () => {
    vi.stubGlobal('fetch', api());
    renderPage();
    await waitFor(() => expect(services()).toHaveLength(3));
    await waitFor(() => expect(document.querySelectorAll('[data-slot="skeleton"]')).toHaveLength(0));
    pick('Řazení', 'uptime');
    expect(services().map((el) => el.dataset.service)).toEqual(['3', '2', '1']);
    pick('Řazení', 'response');
    expect(services().map((el) => el.dataset.service)).toEqual(['1', '3', '2']);
    fireEvent.change(screen.getByLabelText('Hledat službu…'), { target: { value: 'server s agentem' } });
    expect(services().map((el) => el.dataset.service)).toEqual(['3']);
  });

  it('prošlý certifikát je horší než zpomalení: pruh jmenuje jeho a seznam jím začíná', async () => {
    const monitors = [
      { ...MONITORS[0], id: 5, name: 'Pomalý web', status: 'warning', sinceStatusChangeSeconds: 9000 },
      { ...MONITORS[0], id: 6, name: 'Obchod', details: { ssl_days_remaining: -1 } },
    ];
    vi.stubGlobal('fetch', api({ monitors: () => Promise.resolve(json({ monitors })) }));
    renderPage();
    await waitFor(() => expect(services().map((el) => el.dataset.service)).toEqual(['6', '5']));
    expect(problem()?.dataset.tone).toBe('down');
    expect(problem()?.textContent).toMatch(/^Obchod · SSL certifikát/);
    // Nobody measured when it ran out, so no "since" is made up.
    expect(problem()?.textContent).not.toMatch(/Od \d/);
  });

  describe('server a co na něm běží', () => {
    const web01 = { id: 4, name: 'web01', type: 'vps', state: 'down', since: null, heardAt: null };
    const fallen = [
      // Checked from outside, so it fell first. The server is down once its agent has been silent long enough.
      { ...MONITORS[1], id: 5, name: 'Hlas', type: 'teamspeak', sinceStatusChangeSeconds: 3480, server: web01 },
      { ...MONITORS[1], id: 6, name: 'Broker', type: 'agent_service', sinceStatusChangeSeconds: 600, server: web01 },
    ].map((m) => ({ ...m, advice: 'out' }));
    const machine = { ...MONITORS[1], id: 4, name: 'web01', type: 'vps', sinceStatusChangeSeconds: 600 };
    const show = (monitors: unknown[]) => {
      vi.stubGlobal('fetch', api({ monitors: () => Promise.resolve(json({ monitors })) }));
      renderPage();
    };

    it('první je server, ne služba, která spadla s ním, a u té stojí, kde běží', async () => {
      show([...fallen, machine]);
      await waitFor(() => expect(services().map((el) => el.dataset.service)).toEqual(['4', '5', '6']));
      expect(problem()?.textContent).toMatch(/^web01 · Server se neozývá/);
      expect(within(service('Hlas')).getByText('na serveru web01 · TeamSpeak server')).toBeTruthy();
      // The search finds the services by their server too.
      fireEvent.change(screen.getByLabelText('Hledat službu…'), { target: { value: 'web01' } });
      expect(services()).toHaveLength(3);
    });

    it('u serveru a routeru řekne, co s nimi je, službou nejsou', async () => {
      const says = async (over: object) => {
        show([{ ...machine, ...over }]);
        await waitFor(() => expect(problem()).toBeTruthy());
        const text = problem()?.textContent;
        cleanup();
        return text;
      };
      expect(await says({ type: 'openwrt', name: 'Omnia' })).toMatch(/^Omnia · Router se neozývá/);
      // The agent reports, only one of the watched processes is gone.
      expect(await says({ advice: 'process' })).toMatch(/^web01 · Běží, ale chybí mu hlídaný proces/);
      // Something on it answers, so it is not the server that is silent.
      expect(await says({ advice: 'agent' })).toMatch(/^web01 · Agent přestal hlásit data/);
    });

    it('na telefonu je server pod názvem služby', async () => {
      wide = false;
      show([...fallen, machine]);
      expect(within(await findService('Broker')).getByText('na serveru web01')).toBeTruthy();
      expect(within(services()[0]).queryByText(/^na serveru/)).toBeNull();
    });

    it('spadla jen služba: v pruhu stojí, že její server běží, a když se to neví, tak ne', async () => {
      const says = async (over: object) => {
        show([{ ...fallen[1], ...over }]);
        await waitFor(() => expect(problem()).toBeTruthy());
        const text = problem()?.textContent;
        cleanup();
        return text;
      };
      expect(await says({ advice: 'runs' })).toMatch(/^Broker · Nedostupná, i když web01 běží/);
      // The one the agent reports into has no server to name, and some may not see its name.
      expect(await says({ advice: 'runs', server: null })).toMatch(/^Broker · Nedostupná, i když její server běží/);
      expect(await says({ advice: 'closed' })).toMatch(/^Broker · Neodpovídá zvenku, i když na web01 běží/);
      expect(await says({ advice: 'closed', server: null })).toMatch(
        /^Broker · Neodpovídá zvenku, i když na svém serveru běží/
      );
      // By something else that answers nobody knows it, and that is not about its agent either.
      for (const advice of ['unheard', 'likely', 'agent']) {
        expect(await says({ advice })).toMatch(/^Broker · Služba je nedostupná/);
      }
    });

    it('kdo vidí jen službu, má u ní důvod', async () => {
      show([fallen[1]]);
      await waitFor(() => expect(problem()?.textContent).toMatch(/^Broker · Nedostupná, protože web01 má výpadek/));
      cleanup();
      show([{ ...fallen[1], server: null }]);
      await waitFor(() =>
        expect(problem()?.textContent).toMatch(/^Broker · Nedostupná, protože její server má výpadek/)
      );
    });
  });

  it('služba v údržbě není nejhorší problém, i když její kontrola selhává', async () => {
    const monitors = [
      MONITORS[0],
      { ...MONITORS[1], maintenance: true, maintenanceStart: '2026-12-25T01:58:00+01:00' },
    ];
    vi.stubGlobal('fetch', api({ monitors: () => Promise.resolve(json({ monitors })) }));
    renderPage();
    const row = await findService('Blog');
    expect(within(row).getByText('Údržba').closest('[data-slot="pill"]')?.getAttribute('data-tone')).toBe('info');
    expect(problem()).toBeNull();
    expect(figure('Služby online')).toBe('1 / 2');
    expect(within(tile('Služby online')).getByText(/1 v údržbě/)).toBeTruthy();
    expect(screen.queryByRole('option', { name: /K řešení/ })).toBeNull();
  });

  it('vše v pořádku: žádný pruh s problémem', async () => {
    const monitors = [MONITORS[0]];
    vi.stubGlobal('fetch', api({ monitors: () => Promise.resolve(json({ monitors })) }));
    renderPage();
    await waitFor(() => expect(services()).toHaveLength(1));
    expect(within(tile('Služby online')).getByText('Žádný výpadek ani varování')).toBeTruthy();
    expect(problem()).toBeNull();
  });

  // Every monitor is up, and the server knows of a failing disk.
  it.each([
    [2, 'Žádný výpadek. Upozornění k řešení: 2'],
    [null, 'Žádný výpadek'],
  ])('zvonek má %s: věta varování nepopírá', async (alerts, sentence) => {
    vi.stubGlobal('fetch', api({ monitors: () => Promise.resolve(json({ monitors: [MONITORS[0]] })) }));
    renderPage('/', alerts);
    await waitFor(() => expect(services()).toHaveLength(1));
    expect(within(tile('Služby online')).getByText(sentence)).toBeTruthy();
  });
});

describe('Souhrn: co našel jen server', () => {
  const WEB = MONITORS[0];
  const DB = { ...MONITORS[2], hdd: 40 };
  const finding = (monitorId: number, source: string, severity: string, title: string) => ({
    key: `${source}:${monitorId}:${title}`,
    source,
    kind: 'k',
    severity,
    monitorId,
    monitorName: monitorId === 3 ? 'VPS db01' : 'Hlavní web',
    monitorType: 'vps',
    title,
    detail: null,
    action: null,
    since: null,
  });
  const SMART = 'SMART hlásí varování - disk může selhávat, zálohujte data a naplánujte jeho výměnu.';
  const FOUND = [
    finding(3, 'tip', 'critical', SMART),
    finding(3, 'tip', 'warning', 'Systemd hlásí selhání: backup.service. Důvod ukáže systemctl status.'),
    finding(1, 'domain', 'info', 'Doména example.test se prodlouží sama'),
  ];
  const found = (findings: unknown[]) => Promise.resolve(json({ findings, total: findings.length }));
  const upOnly = { monitors: () => Promise.resolve(json({ monitors: [WEB, DB] })) };
  const pill = (name: string) => within(service(name)).getByText('Online').closest('[data-slot="pill"]');

  it('běžící server s vadným diskem je červený, je v pruhu i mezi těmi k řešení', async () => {
    vi.stubGlobal('fetch', api({ ...upOnly, findings: () => found(FOUND) }));
    renderPage('/', 2);
    await waitFor(() =>
      expect(problem()?.textContent).toMatch(/^VPS db01 · SMART hlásí varování - disk může selhávat/)
    );
    expect(problem()?.dataset.tone).toBe('down');
    // Nobody measured since when, so none is made up.
    expect(problem()?.textContent).not.toMatch(/Od \d/);

    expect(pill('VPS db01')?.getAttribute('data-tone')).toBe('down');
    const row = within(service('VPS db01'));
    expect(row.getByText(SMART)).toBeTruthy();
    // The rest is counted. All of it is on the page of the server.
    expect(row.getByText('+1')).toBeTruthy();
    expect(row.getByText('a další (1)')).toBeTruthy();
    expect(row.queryByText(/Systemd/)).toBeNull();
    expect(service('VPS db01').querySelector('[title^="Systemd hlásí selhání"]')).not.toBeNull();

    // A note about a domain that renews itself needs nobody.
    expect(pill('Hlavní web')?.getAttribute('data-tone')).toBe('up');
    expect(screen.getByRole('option', { name: 'K řešení (1)' })).toBeTruthy();
    expect(within(tile('Služby online')).getByText('1 varování')).toBeTruthy();
    expect(figure('Služby online')).toBe('2 / 2');
  });

  it('když zjištění nepřijdou, řádky zůstanou podle seznamu a počet řekne věta nahoře', async () => {
    const fetchMock = api({ ...upOnly, findings: fail });
    vi.stubGlobal('fetch', fetchMock);
    renderPage('/', 2);
    await waitFor(() => expect(calls(fetchMock, 'findings')).toBe(1));
    await findService('VPS db01');
    expect(pill('VPS db01')?.getAttribute('data-tone')).toBe('up');
    expect(problem()).toBeNull();
    expect(within(tile('Služby online')).getByText('Žádný výpadek. Upozornění k řešení: 2')).toBeTruthy();
  });

  it('ptá se, jen když zvonek něco počítá, a znovu až při změně počtu', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true, toFake: ['setInterval', 'clearInterval'] });
    const fetchMock = api({ ...upOnly, findings: () => found(FOUND) });
    vi.stubGlobal('fetch', fetchMock);
    const asked = () => calls(fetchMock, 'findings');
    const page = renderPage('/', null);
    await findService('VPS db01');
    expect(asked()).toBe(0);

    page.rerender(pageAt('/', 2));
    await waitFor(() => expect(problem()).not.toBeNull());
    expect(asked()).toBe(1);
    await act(async () => {
      clock += 60_000;
      await vi.advanceTimersByTimeAsync(60_000);
    });
    expect([calls(fetchMock, 'monitors'), asked()]).toEqual([2, 1]);

    page.rerender(pageAt('/', 1));
    await waitFor(() => expect(asked()).toBe(2));
    // Nothing to resolve any more: the last answer goes at once.
    page.rerender(pageAt('/', 0));
    expect(problem()).toBeNull();
    expect(pill('VPS db01')?.getAttribute('data-tone')).toBe('up');
    expect(asked()).toBe(2);
  });
});

describe('Souhrn: co neví, to neříká', () => {
  it('před první odpovědí jsou místo čísel zástupné pruhy', async () => {
    vi.stubGlobal('fetch', api({ monitors: never, public_status: never }));
    renderPage();
    await waitFor(() => expect(screen.getAllByTestId('stat-block-skeleton')).toHaveLength(3));
    expect(screen.getByText('Načítám monitory…')).toBeTruthy();
    expect(document.body.textContent).not.toMatch(/Žádný výpadek|\(0\)|Zobrazeno 0/);
    expect(problem()).toBeNull();
  });

  it('seznam vrací 500: pomlčka, chyba, a po opakování skutečná čísla', async () => {
    let healthy = false;
    vi.stubGlobal(
      'fetch',
      api({ monitors: (url) => (healthy ? Promise.resolve(json({ monitors: MONITORS })) : fail(url)) })
    );
    renderPage();
    const error = await screen.findByText('Seznam monitorů se nepodařilo načíst.');
    expect(figure('Služby online')).toBe('—');
    expect(within(tile('Služby online')).getByText('Stav nelze zjistit')).toBeTruthy();
    expect(document.body.textContent).not.toMatch(/Žádný výpadek|\(0\)|Zobrazeno 0/);
    // The summary comes from another request and stays.
    expect(figure('Průměrná odezva')).toBe('68 ms');

    healthy = true;
    fireEvent.click(within(error.closest('[role="alert"]') as HTMLElement).getByRole('button'));
    await waitFor(() => expect(figure('Služby online')).toBe('2 / 3'));
    expect(screen.queryByText('Seznam monitorů se nepodařilo načíst.')).toBeNull();
  });

  it('souhrn vrací 500: pomlčky a „Stav nelze zjistit“, ne „zatím žádná data“', async () => {
    vi.stubGlobal('fetch', api({ public_status: fail }));
    renderPage();
    await waitFor(() => expect(within(tile('Dostupnost · 30 dní')).getByText('Stav nelze zjistit')).toBeTruthy());
    expect(figure('Dostupnost · 30 dní')).toBe('—');
    expect(figure('Průměrná odezva')).toBe('—');
    expect(figure('Služby online')).toBe('2 / 3');
  });

  it('nic nezměřeno: pomlčky se svým důvodem, ne chyba', async () => {
    vi.stubGlobal(
      'fetch',
      api({
        public_status: () => Promise.resolve(json({ totalMonitors: 3, uptimePercent: null, avgLatencyMs: null })),
        daily_uptime: () => Promise.resolve(json({ series: {} })),
        uptime_windows: () => Promise.resolve(json({ windows: {}, windowStart: {} })),
      })
    );
    renderPage();
    await waitFor(() => expect(screen.getAllByText('Zatím bez historie')).toHaveLength(3));
    expect(within(tile('Dostupnost · 30 dní')).getByText('Zatím žádná data za 30 dní')).toBeTruthy();
    expect(within(tile('Průměrná odezva')).getByText('Za poslední hodinu nic nezměřeno')).toBeTruthy();
    expect(document.body.textContent).not.toContain('100,00');
  });

  it('historie vrací 500: stavy platí, chybí jen pruhy, a dá se to zkusit znovu', async () => {
    let healthy = false;
    vi.stubGlobal(
      'fetch',
      api({ daily_uptime: (url) => (healthy ? Promise.resolve(json({ series: SERIES })) : fail(url)) })
    );
    renderPage();
    const warning = await screen.findByText('Historii se nepodařilo načíst. Stav a odezva v seznamu platí.');
    expect(within(service('Blog')).getByText('Výpadek')).toBeTruthy();
    expect(document.querySelector('[data-day-status]')).toBeNull();
    // Nobody knows whether there is a history, so no row says there is none.
    expect(screen.queryByText('Zatím bez historie')).toBeNull();

    healthy = true;
    fireEvent.click(within(warning.closest('[role="alert"]') as HTMLElement).getByRole('button'));
    await waitFor(() => expect(document.querySelectorAll('[data-day-status]').length).toBe(6));
    expect(screen.queryByText(/Historii se nepodařilo/)).toBeNull();
  });

  it('dostupnost vrací 500: pomlčka místo procent, pruhy zůstanou', async () => {
    vi.stubGlobal('fetch', api({ uptime_windows: fail }));
    renderPage();
    await screen.findByText('Historii se nepodařilo načíst. Stav a odezva v seznamu platí.');
    await waitFor(() => expect(document.querySelectorAll('[data-day-status]').length).toBe(6));
    expect(within(service('Blog')).queryByText(/99,99/)).toBeNull();
  });

  it('nová služba bez jediné kontroly čeká na data a není výpadek', async () => {
    const monitors = [
      ...MONITORS.slice(0, 1),
      { id: 9, name: 'Nová', type: 'web', status: 'unknown', target: 'x', lastCheck: null, agentLastSeen: null },
    ];
    vi.stubGlobal('fetch', api({ monitors: () => Promise.resolve(json({ monitors })) }));
    renderPage();
    const row = await findService('Nová');
    expect(within(row).getByText('Čeká na data').closest('[data-slot="pill"]')?.getAttribute('data-tone')).toBe(
      'neutral'
    );
    expect(problem()).toBeNull();
  });
});

describe('Souhrn: obnovení po minutě', () => {
  const minute = () =>
    act(async () => {
      clock += 60_000;
      await vi.advanceTimersByTimeAsync(60_000);
    });

  it('selhané obnovení nechá seznam i poslední známý výpadek a řekne, že jsou staré', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true, toFake: ['setInterval', 'clearInterval'] });
    let healthy = true;
    vi.stubGlobal(
      'fetch',
      api({ monitors: (url) => (healthy ? Promise.resolve(json({ monitors: MONITORS })) : fail(url)) })
    );
    renderPage();
    await waitFor(() => expect(services()).toHaveLength(3));

    healthy = false;
    await minute();
    expect(screen.getByText(/Obnovení selhalo, data mohou být zastaralá/)).toBeTruthy();
    expect(services()).toHaveLength(3);
    expect(problem()?.textContent).toContain('Blog');
    // The count is a claim about now, and now nobody knows.
    expect(figure('Služby online')).toBe('—');
    expect(within(tile('Služby online')).getByText('Stav nelze zjistit')).toBeTruthy();
  });

  it('historii načte znovu, jen když některá služba změní stav', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true, toFake: ['setInterval', 'clearInterval'] });
    let monitors = MONITORS;
    const fetchMock = api({ monitors: () => Promise.resolve(json({ monitors })) });
    vi.stubGlobal('fetch', fetchMock);
    renderPage();
    await waitFor(() => expect(services()).toHaveLength(3));
    expect([calls(fetchMock, 'daily_uptime'), calls(fetchMock, 'uptime_windows')]).toEqual([1, 1]);

    await minute();
    expect(calls(fetchMock, 'monitors')).toBe(2);
    expect([calls(fetchMock, 'daily_uptime'), calls(fetchMock, 'uptime_windows')]).toEqual([1, 1]);

    monitors = MONITORS.map((m) => (m.name === 'Blog' ? { ...m, status: 'up' } : m));
    await minute();
    expect([calls(fetchMock, 'daily_uptime'), calls(fetchMock, 'uptime_windows')]).toEqual([2, 2]);
  });
});

describe('Přepínání pohledů', () => {
  it('Metriky a Vlastní panely se otevřou, zapamatují a vrátí na Souhrn', async () => {
    vi.stubGlobal('fetch', api());
    const first = renderPage();
    await waitFor(() => expect(services()).toHaveLength(3));

    fireEvent.click(screen.getByRole('button', { name: 'Metriky' }));
    expect(await screen.findByRole('heading', { name: /Sledované monitory/ })).toBeTruthy();
    expect(screen.getByTestId('address').textContent).toBe('/?view=metrics');
    // The top stays: an outage is as loud here as in the summary.
    expect(problem()).not.toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Vlastní panely' }));
    expect(await screen.findByRole('heading', { name: /^Vyžaduje pozornost/ })).toBeTruthy();
    expect(screen.getByRole('heading', { level: 1 }).textContent).toBe('Vlastní panely');

    // The next visit opens what was chosen, and the switch leads back.
    first.unmount();
    renderPage();
    expect(await screen.findByRole('heading', { name: /^Vyžaduje pozornost/ })).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Souhrn' }));
    await waitFor(() => expect(services()).toHaveLength(3));
    expect(screen.getByTestId('address').textContent).toBe('/');
    expect(stored.get('bk_dashboard_view')).toBe('summary');
    // Four views one after another, over five seconds on a busy machine.
  }, 20_000);

  it('odkaz s pohledem ho otevře, ale nikomu nezmění, co se mu otvírá příště', async () => {
    vi.stubGlobal('fetch', api());
    renderPage('/?view=metrics');
    expect(await screen.findByRole('heading', { name: /Sledované monitory/ })).toBeTruthy();
    expect(stored.has('bk_dashboard_view')).toBe(false);
  });

  it('„Zobrazit všechny“ v Metrikách přejde do Souhrnu a rovnou filtruje', async () => {
    vi.stubGlobal('fetch', api());
    renderPage('/?view=metrics');
    fireEvent.click(await screen.findByRole('button', { name: 'Zobrazit všechny (2)' }));
    await waitFor(() => expect(services().map((el) => el.dataset.service)).toEqual(['2', '3']));
    // The reader asked for the troubled ones, not for another opening view.
    expect(stored.has('bk_dashboard_view')).toBe(false);
  });

  it('monitor přidává jen správce', async () => {
    vi.stubGlobal('fetch', api());
    const page = renderPage();
    await findService('Blog');
    expect(screen.getByRole('link', { name: 'Přidat monitor' }).getAttribute('href')).toBe('/infrastructure?add=1');

    page.unmount();
    signedIn.isAdmin = false;
    renderPage();
    await findService('Blog');
    expect(screen.queryByRole('link', { name: 'Přidat monitor' })).toBeNull();
  });

  it.each([true, false])('bez monitorů: první kroky, žádný přepínač ani nuly (správce: %s)', async (isAdmin) => {
    signedIn.isAdmin = isAdmin;
    vi.stubGlobal('fetch', api({ monitors: () => Promise.resolve(json({ monitors: [] })) }));
    renderPage();
    const card = await screen.findByTestId('dashboard-first-run');
    expect(screen.queryByRole('button', { name: 'Souhrn' })).toBeNull();
    expect(screen.queryByText('Služby online')).toBeNull();
    // Both steps lead to pages for administrators, nobody else is sent there.
    expect(within(card).queryAllByRole('link').length).toBe(isAdmin ? 2 : 0);
    expect(card.textContent?.includes('Které monitory uvidíte, nastaví správce.')).toBe(!isAdmin);
  });
});

describe('Souhrn na telefonu', () => {
  it('karty místo tabulky, pruh dnů je mimo odkaz a řekne den po klepnutí', async () => {
    wide = false;
    vi.stubGlobal('fetch', api());
    renderPage();
    await waitFor(() => expect(document.querySelectorAll('[data-day-status]').length).toBe(6));
    expect(screen.queryByRole('table')).toBeNull();

    const card = service('Blog');
    expect(card.tagName).toBe('LI');
    const cell = card.querySelector('[data-day-status="down"]') as HTMLElement;
    // A tap inside a link would open the detail instead of naming the day.
    expect(cell.closest('a')).toBeNull();
    fireEvent.click(cell);
    expect(within(card).getByText(/25\. 12\. · Výpadek · 98,2 % · Výpadek 25 min/)).toBeTruthy();
    // The icon alone says the kind here, so it has a name.
    expect(within(card).getByRole('img', { name: 'Web (HTTP/S)' })).toBeTruthy();
  });
});
