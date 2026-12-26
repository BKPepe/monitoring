// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { PublicStatusPage } from './public-status';

/**
 * W1-A1: a failed request is never an all-clear on the public page.
 *
 * usePublicStatus shares answers for ten seconds at module level, so every
 * test moves the clock a minute on - otherwise a success cached by one test
 * would answer the next one.
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const failAll = () => json({ error: 'database_unavailable' }, 500);

const monitor = (id: number, name: string, status: string, extra: Record<string, unknown> = {}) => ({
  id,
  name,
  type: 'web',
  status,
  category: 'Weby',
  responseMs: 120,
  lastCheck: '2026-09-23T10:00:00+02:00',
  lastStatusChange: null,
  details: null,
  assetId: id,
  cpu: null,
  ram: null,
  hdd: null,
  ...extra,
});

/**
 * `collectionFresh` and `status` stand for the server's view of cron; `pageIds` answers a ?page= page;
 * `lastUpdated` is the newest check the server holds (what the freshness pill reads).
 */
function answering(
  monitors: unknown[],
  server: { collectionFresh?: boolean; status?: string; pageIds?: number[]; lastUpdated?: string } = {}
) {
  return (url: string): Response => {
    if (url.includes('action=monitors')) return json({ monitors, collectionFresh: server.collectionFresh ?? true });
    if (url.includes('action=status_page')) return json({ title: 'Weby', monitorIds: server.pageIds ?? [] });
    if (url.includes('action=public_status'))
      return json({
        status:
          server.status ?? ((monitors as { status: string }[]).some((m) => m.status === 'down') ? 'down' : 'healthy'),
        totalMonitors: monitors.length,
        downMonitors: (monitors as { status: string }[]).filter((m) => m.status === 'down').length,
        uptimePercent: 99.9,
        avgLatencyMs: 100,
        nodes: [],
        lastUpdated: server.lastUpdated ?? null,
      });
    if (url.includes('action=regions')) return json({ regions: [{ location: 'prague', successRate: 100 }] });
    if (url.includes('action=health'))
      return json({ network: { score: 87, grade: 'fair', components: [], deductions: [] }, formulaVersion: 1 });
    if (url.includes('action=events')) return json({ events: [] });
    if (url.includes('action=incidents')) return json({ incidents: [], manualIncidents: [] });
    if (url.includes('action=daily_uptime')) return json({ series: {} });
    if (url.includes('action=uptime_windows')) return json({ windows: {} });
    if (url.includes('action=ui_config')) return json({ siteTitle: '', customNavLinks: [] });
    return json({});
  };
}

let clock = Date.UTC(2026, 8, 23, 8, 0, 0);
beforeEach(() => {
  clock += 60 * 60_000;
  vi.spyOn(Date, 'now').mockImplementation(() => clock);
  // Vite defines the build version; the footer prints it.
  vi.stubGlobal('__APP_VERSION__', '0.0.0-test');
  // Node hides jsdom's storage behind a flag, and jsdom has no matchMedia;
  // the theme toggle reads both.
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  vi.stubGlobal(
    'matchMedia',
    vi.fn(() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
  );
});
afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

function renderPage(path = '/public') {
  return render(
    <LanguageProvider>
      <MemoryRouter initialEntries={[path]}>
        <PublicStatusPage />
      </MemoryRouter>
    </LanguageProvider>
  );
}

/** How many services are online, beside the heading of the list. Null = the page claims nothing. */
const onlineCount = () => screen.queryByText(/^\d+ z \d+ online$/)?.textContent ?? null;

/** The closed line named `title`, with the fact it shows without being opened. */
const closedLine = (title: string) => screen.queryByRole('heading', { level: 2, name: title })?.parentElement ?? null;

describe('Veřejná stránka: selhané incidenty a události se nezamlčí (R176)', () => {
  const failing = (what: string, answer: Response = failAll()) => {
    const base = answering([monitor(1, 'Web', 'up')]);
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        const url = String(input);
        return Promise.resolve(url.includes(what) ? answer : base(url));
      })
    );
    renderPage();
  };

  it('incidenty vrátí 500: stránka řekne, že je nezná', async () => {
    failing('action=incidents');
    expect(await screen.findByText(/Incidenty se nepodařilo načíst/)).toBeTruthy();
  });

  it('incidenty bez seznamu: stejně', async () => {
    failing('action=incidents', json({}));
    expect(await screen.findByText(/Incidenty se nepodařilo načíst/)).toBeTruthy();
  });

  it('události vrátí 500: stránka řekne, že je nezná', async () => {
    failing('action=events');
    expect(await screen.findByText('Poslední události se nepodařilo načíst.')).toBeTruthy();
  });

  it('místa měření vrátí 500 nebo odpoví bez seznamu: stránka řekne, že je nezná', async () => {
    failing('action=regions');
    expect(await screen.findByText('Místa měření se nepodařilo načíst.')).toBeTruthy();
    cleanup();
    clock += 60 * 60_000;
    failing('action=regions', json({}));
    expect(await screen.findByText('Místa měření se nepodařilo načíst.')).toBeTruthy();
  });

  it('když všechno odpoví, žádná hláška není', async () => {
    failing('action=nothing');
    await screen.findAllByText('Web');
    await waitFor(() => expect(closedLine('Místa měření')).not.toBeNull());
    expect(screen.queryByText(/nepodařilo načíst/)).toBeNull();
  });
});

describe('Veřejná stránka: selhání není „vše v pořádku“ (W1-A1)', () => {
  it('všechna API vrací 500: nadpis „Stav se nepodařilo zjistit“, žádné „online“, žádná řada dalších hlášek', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => failAll())
    );
    renderPage();

    expect(await screen.findByText('Stav se nepodařilo zjistit')).toBeTruthy();
    expect(await screen.findByText('Seznam služeb se nepodařilo načíst.')).toBeTruthy();
    // No endless spinner either: the list says it failed.
    expect(screen.queryByText('Načítám služby…')).toBeNull();
    expect(screen.queryByText(/online/i)).toBeNull();
    expect(onlineCount()).toBeNull();
    // Said once, by the verdict. The parts further down do not repeat it one by one.
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 0));
    });
    expect(screen.getAllByText(/nepodařilo (načíst|zjistit)/).map((el) => el.textContent)).toEqual([
      'Stav se nepodařilo zjistit',
      'Data se nepodařilo načíst.',
      'Seznam služeb se nepodařilo načíst.',
    ]);
  });

  it('obnovení selže: poslední známý výpadek zůstane se jménem služby, i když ho nadpis už nejmenuje', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    try {
      let failing = false;
      const ok = answering([
        monitor(1, 'E-shop', 'down', { lastStatusChange: '2026-09-23T08:00:00+02:00', sinceStatusChangeSeconds: 7200 }),
        monitor(2, 'Wiki', 'up'),
      ]);
      vi.stubGlobal(
        'fetch',
        vi.fn(async (input: RequestInfo | URL) => (failing ? failAll() : ok(String(input))))
      );
      renderPage();
      // The headline names the service, so the line under it is only the time.
      expect(await screen.findByText('E-shop mimo provoz')).toBeTruthy();
      expect(await screen.findByText(/^Trvá 2 hodiny/)).toBeTruthy();
      expect(onlineCount()).toBe('1 z 2 online');

      failing = true;
      clock += 60 * 60_000;
      act(() => vi.advanceTimersByTime(60_000));
      expect(await screen.findByText('Stav se nepodařilo zjistit')).toBeTruthy();
      expect(screen.getByText('Níže je poslední známý stav. Další pokus proběhne za minutu.')).toBeTruthy();
      expect(screen.queryByText(/^Trvá /)).toBeNull();
      const row = screen.getByText(/^2 hodiny, od /).closest('li');
      expect(row?.textContent).toContain('E-shop');
      expect(row?.textContent).toContain('Výpadek');
      // How many are online is a claim about now.
      expect(onlineCount()).toBeNull();
    } finally {
      vi.useRealTimers();
    }
  });

  it('„Zkusit znovu“ po obnovení API ukáže skutečný stav', async () => {
    let healthy = false;
    const ok = answering([monitor(1, 'E-shop', 'up')]);
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => (healthy ? ok(String(input)) : failAll()))
    );
    renderPage();
    await screen.findByText('Stav se nepodařilo zjistit');
    healthy = true;
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));

    expect(await screen.findByText('Všechny systémy jsou online')).toBeTruthy();
    expect(screen.queryByText('Stav se nepodařilo zjistit')).toBeNull();
    await waitFor(() => expect(onlineCount()).toBe('1 z 1 online'));
  });

  it('zhoršená nebo mlčící služba: „částečně omezen“, nikdy „všechny online“', async () => {
    const api = answering([
      monitor(1, 'E-shop', 'up'),
      monitor(2, 'Web', 'up', { agentSilent: true }),
      monitor(3, 'Discord', 'warning'),
    ]);
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    renderPage();

    expect(await screen.findByText('Provoz je částečně omezen')).toBeTruthy();
    expect(screen.getByText('2 služby hlásí zhoršení nebo neznámý stav')).toBeTruthy();
    expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
  });

  it('výpadek má přednost před zhoršením; jediná služba mimo provoz je v nadpisu jménem', async () => {
    const api = answering([monitor(1, 'E-shop', 'down'), monitor(3, 'Discord', 'warning')]);
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    renderPage();

    expect(await screen.findByText('E-shop mimo provoz')).toBeTruthy();
    expect(screen.queryByText('Provoz je částečně omezen')).toBeNull();
  });

  it('dostupnost za 30 dní a úspěšnost míst měření česky s desetinnou čárkou (PUB-14)', async () => {
    const api = answering([monitor(1, 'E-shop', 'up')]);
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    renderPage();

    await screen.findByText('Všechny systémy jsou online');
    await waitFor(() =>
      expect(closedLine('Skóre a dostupnost')?.textContent).toContain('všechny služby 99,90 % za 30 dní')
    );
    expect(await screen.findByText('100,00 %')).toBeTruthy();
  });

  it('jen neznámý stav (nikdy nehlášeno) také není „všechny online“', async () => {
    const api = answering([monitor(1, 'E-shop', 'up'), monitor(2, 'Nový web', 'unknown')]);
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    renderPage();

    expect(await screen.findByText('Provoz je částečně omezen')).toBeTruthy();
    expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
  });
});

describe('Veřejná stránka: zastavený sběr dat není „vše v pořádku“ (R3)', () => {
  const STALE_DESC = 'Pravidelné kontroly v poslední době neproběhly. Níže je poslední známý stav.';
  const UNKNOWN_DESC = 'Aktuální stav teď nelze ověřit. Níže je poslední známý stav.';
  // An agent report writes last_checked without cron, so the newest check can
  // be seconds old while nothing checks the rest.
  const recent = () => new Date(Date.now() - 30_000).toISOString();
  const pillOf = (c: HTMLElement) => c.querySelector('[data-slot="pill"][data-state]');

  it('cron stojí: server hlásí „unknown“, uložené stavy „up“ - nadpis „nelze ověřit“, nikdy „všechny online“', async () => {
    const api = answering([monitor(1, 'E-shop', 'up'), monitor(2, 'Wiki', 'up')], {
      collectionFresh: false,
      status: 'unknown',
      lastUpdated: recent(),
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    const { container } = renderPage();

    expect(await screen.findByText('Stav služeb nelze ověřit')).toBeTruthy();
    // The cause is known here: the server says cron has not run lately.
    expect(screen.getByText(STALE_DESC)).toBeTruthy();
    expect(screen.queryByText(UNKNOWN_DESC)).toBeNull();
    expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
    // A check seconds old is not "live" while nothing checks the rest.
    expect(pillOf(container)?.getAttribute('data-state')).toBe('unverified');
    expect(pillOf(container)?.textContent).toMatch(/^Neověřeno· 30 s$/);
    expect(pillOf(container)?.textContent).not.toMatch(/Živě/);
  });

  it('serverový verdikt „unknown“ stačí sám, i když seznam tvrdí čerstvý sběr - příčinu ale nevymýšlí', async () => {
    const api = answering([monitor(1, 'E-shop', 'up')], {
      collectionFresh: true,
      status: 'unknown',
      lastUpdated: recent(),
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    const { container } = renderPage();

    expect(await screen.findByText('Stav služeb nelze ověřit')).toBeTruthy();
    expect(screen.getByText(UNKNOWN_DESC)).toBeTruthy();
    expect(screen.queryByText(STALE_DESC)).toBeNull();
    expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
    expect(pillOf(container)?.getAttribute('data-state')).toBe('unverified');
  });

  it('?page=: výběr „up“ při zastaveném sběru je „nelze ověřit“, i když výpadek jinde dělá serverový verdikt „down“', async () => {
    const api = answering([monitor(1, 'E-shop', 'down'), monitor(2, 'Wiki', 'up')], {
      collectionFresh: false,
      pageIds: [2],
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    renderPage('/public?page=weby');

    expect(await screen.findByText('Stav služeb nelze ověřit')).toBeTruthy();
    expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
  });

  it('?page=: čísla celé sady se o výběru netvrdí', async () => {
    const api = answering([monitor(1, 'E-shop', 'up'), monitor(2, 'Wiki', 'up')], { pageIds: [2] });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    renderPage('/public?page=weby');

    await waitFor(() => expect(onlineCount()).toBe('1 z 1 online'));
    expect(screen.queryByText('E-shop')).toBeNull();
    expect(closedLine('Skóre a dostupnost')).toBeNull();
    expect(closedLine('Místa měření')).toBeNull();
  });

  it('bez výběru čísla celé sady zůstanou', async () => {
    const api = answering([monitor(1, 'E-shop', 'up')]);
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    renderPage('/public');

    await waitFor(() => expect(onlineCount()).toBe('1 z 1 online'));
    await waitFor(() => expect(closedLine('Místa měření')?.textContent).toBe('Místa měření1'));
    expect(closedLine('Skóre a dostupnost')).not.toBeNull();
  });

  it('odpověď bez příznaku čerstvosti sběru není „všechny online“ a netvrdí, že cron stojí', async () => {
    // A server without the flag (or one whose status part did not deploy):
    // nobody knows whether cron runs, so the page says neither.
    const api = answering([monitor(1, 'E-shop', 'up')], { lastUpdated: recent() });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) =>
        String(input).includes('action=monitors')
          ? json({ monitors: [monitor(1, 'E-shop', 'up')] })
          : api(String(input))
      )
    );
    const { container } = renderPage();

    expect(await screen.findByText('Stav služeb nelze ověřit')).toBeTruthy();
    expect(screen.getByText(UNKNOWN_DESC)).toBeTruthy();
    expect(screen.queryByText(STALE_DESC)).toBeNull();
    expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
    expect(pillOf(container)?.getAttribute('data-state')).toBe('unverified');
    expect(pillOf(container)?.textContent).not.toMatch(/Živě/);
  });

  it('výpadek při zastaveném sběru: nadpis výpadek, pilulka ale ne „Živě“', async () => {
    const api = answering([monitor(1, 'E-shop', 'down'), monitor(2, 'Wiki', 'up')], {
      collectionFresh: false,
      lastUpdated: recent(),
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    const { container } = renderPage();

    expect(await screen.findByText('E-shop mimo provoz')).toBeTruthy();
    expect(pillOf(container)?.getAttribute('data-state')).toBe('unverified');
    // Nobody checked Wiki lately, so the page does not count it as online.
    await screen.findByText('Wiki');
    expect(onlineCount()).toBeNull();
  });

  it('serverový „unknown“ dorazí dřív než seznam: pilulka hned „Neověřeno“, nikdy „Živě“', async () => {
    // The list hangs (an overloaded database); the server's verdict is in.
    const api = answering([monitor(1, 'E-shop', 'up')], { status: 'unknown', lastUpdated: recent() });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) =>
        String(input).includes('action=monitors') ? new Promise<Response>(() => {}) : api(String(input))
      )
    );
    const { container } = renderPage();

    await waitFor(() => expect(pillOf(container)).not.toBeNull());
    expect(screen.getByText('Zjišťuji stav…')).toBeTruthy();
    expect(pillOf(container)?.getAttribute('data-state')).toBe('unverified');
    expect(pillOf(container)?.textContent).not.toMatch(/Živě/);
  });

  it('seznam ještě nedorazil a server hlásí „healthy“: pilulka zůstává „Živě“, nebliká', async () => {
    const api = answering([monitor(1, 'E-shop', 'up')], { lastUpdated: recent() });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) =>
        String(input).includes('action=monitors') ? new Promise<Response>(() => {}) : api(String(input))
      )
    );
    const { container } = renderPage();

    await waitFor(() => expect(pillOf(container)).not.toBeNull());
    expect(screen.getByText('Zjišťuji stav…')).toBeTruthy();
    expect(pillOf(container)?.getAttribute('data-state')).toBe('fresh');
  });

  it('?page= dokud seznam služeb nedorazil: „Zjišťuji stav…“, nikdy „všechny online“', async () => {
    const api = answering([monitor(1, 'E-shop', 'up')], { pageIds: [1] });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) =>
        String(input).includes('action=monitors') ? new Promise<Response>(() => {}) : api(String(input))
      )
    );
    renderPage('/public?page=weby');

    // The page's title comes with its selection: from then on only the list is missing.
    expect(await screen.findByRole('heading', { level: 1, name: 'Weby' })).toBeTruthy();
    expect(screen.getByText('Zjišťuji stav…')).toBeTruthy();
    expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
  });

  it('čerstvý sběr a čerstvá kontrola: „Živě“ zůstává', async () => {
    const api = answering([monitor(1, 'E-shop', 'up')], { collectionFresh: true, lastUpdated: recent() });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    const { container } = renderPage();

    expect(await screen.findByText('Všechny systémy jsou online')).toBeTruthy();
    expect(pillOf(container)?.getAttribute('data-state')).toBe('fresh');
  });
});

describe('Veřejná stránka: stránka bez veřejné služby není „vše v pořádku“ (R4)', () => {
  it('?page= vybírá jen neveřejné (nebo smazané) monitory: žádná služba, nadpis to řekne, nikdy „všechny online“', async () => {
    const api = answering([monitor(1, 'E-shop', 'up')], { pageIds: [7, 8] });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    renderPage('/public?page=servery');

    expect(await screen.findByText('Na této stránce nejsou žádné veřejné služby')).toBeTruthy();
    expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
    expect(screen.queryByText('E-shop')).toBeNull();
  });

  // The answers that come with the fleet: the list and the summary with the
  // newest check. Before the fix the verdict judged these alone.
  const seen = () => new Date(Date.now() - 30_000).toISOString();
  const fleetIn = async () => {
    await screen.findByText('obnovuje se každou minutu');
    await screen.findAllByText('E-shop');
  };
  // What the page must not say about a selection it does not know.
  const claimsNothing = () => {
    expect(onlineCount()).toBeNull();
    expect(screen.queryByText(/mimo provoz/)).toBeNull();
    expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
    expect(closedLine('Místa měření')).toBeNull();
    expect(closedLine('Skóre a dostupnost')).toBeNull();
  };

  it('?page=: výběr stránky přijde až po ostatních odpovědích - do té doby „Zjišťuji stav…“, ne verdikt celé flotily', async () => {
    let answerPage!: (r: Response) => void;
    const api = answering([monitor(1, 'E-shop', 'up')], { lastUpdated: seen() });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) =>
        String(input).includes('action=status_page')
          ? new Promise<Response>((resolve) => {
              answerPage = resolve;
            })
          : api(String(input))
      )
    );
    renderPage('/public?page=servery');

    await fleetIn();
    expect(screen.getByText('Zjišťuji stav…')).toBeTruthy();
    claimsNothing();

    await act(async () => answerPage(json({ title: 'Servery', monitorIds: [7, 8] })));
    expect(await screen.findByText('Na této stránce nejsou žádné veřejné služby')).toBeTruthy();
    claimsNothing();
    // No list to show, so no heading over an empty one either.
    expect(screen.queryByRole('heading', { name: 'Služby' })).toBeNull();
  });

  it('?page=: selhaný status_page je „nelze ověřit“ bez vymyšlené příčiny a za minutu se zkusí znovu', async () => {
    // Only the page's refresh is faked: Date.now stays the spy, waitFor keeps real timeouts.
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    try {
      let pageCalls = 0;
      const api = answering([monitor(1, 'E-shop', 'up')], {
        pageIds: [7, 8],
        lastUpdated: seen(),
      });
      vi.stubGlobal(
        'fetch',
        vi.fn(async (input: RequestInfo | URL) => {
          const url = String(input);
          if (url.includes('action=status_page') && ++pageCalls === 1)
            return json({ error: 'database_unavailable' }, 500);
          return api(url);
        })
      );
      const { container } = renderPage('/public?page=servery');

      expect(await screen.findByText('Stav služeb nelze ověřit')).toBeTruthy();
      await fleetIn();
      expect(
        screen.getByText('Výběr služeb této stránky se nepodařilo načíst. Další pokus proběhne za minutu.')
      ).toBeTruthy();
      // A 500 does not say the page is missing; only a 404 does.
      expect(screen.queryByText('Stránka nenalezena')).toBeNull();
      expect(screen.queryByText('Tato stavová stránka neexistuje nebo není veřejná.')).toBeNull();
      expect(document.head.querySelector('meta[name="robots"]')).toBeNull();
      claimsNothing();
      expect(container.querySelector('[data-slot="pill"][data-state]')?.getAttribute('data-state')).toBe('unverified');

      act(() => vi.advanceTimersByTime(60_000));
      expect(await screen.findByText('Na této stránce nejsou žádné veřejné služby')).toBeTruthy();
      expect(screen.queryByText('Stav služeb nelze ověřit')).toBeNull();
      expect(pageCalls).toBe(2);
    } finally {
      vi.useRealTimers();
    }
  });

  it('?page=: 404 při obnovení po dobré odpovědi výběr nezahodí - žádné „Stránka nenalezena“ ani „všechny online“', async () => {
    // An api.php older than this SPA answered 404 for a failed query too, so
    // a 404 after the page answered is not proof that the page is gone.
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    try {
      let pageCalls = 0;
      const api = answering([monitor(1, 'E-shop', 'up')], { pageIds: [7, 8] });
      vi.stubGlobal(
        'fetch',
        vi.fn(async (input: RequestInfo | URL) => {
          const url = String(input);
          if (url.includes('action=status_page') && ++pageCalls === 2)
            return json({ error: 'Stránka nenalezena.' }, 404);
          return api(url);
        })
      );
      renderPage('/public?page=servery');

      expect(await screen.findByText('Na této stránce nejsou žádné veřejné služby')).toBeTruthy();
      expect(screen.queryByText('E-shop')).toBeNull();

      act(() => vi.advanceTimersByTime(60_000));
      await waitFor(() => expect(pageCalls).toBe(2));
      // Let the 404 settle before looking.
      await act(async () => {
        await new Promise((resolve) => setTimeout(resolve, 0));
      });
      expect(screen.getByText('Na této stránce nejsou žádné veřejné služby')).toBeTruthy();
      expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
      expect(screen.queryByText('Stránka nenalezena')).toBeNull();
      expect(document.head.querySelector('meta[name="robots"]')).toBeNull();
      expect(screen.queryByText('E-shop')).toBeNull();
    } finally {
      vi.useRealTimers();
    }
  });

  it('?page=: dokud výběr nepřišel, plánovaná údržba patří k seznamu pod ní a počet online se netvrdí', async () => {
    const api = answering(
      [
        monitor(1, 'E-shop', 'up', {
          maintenance: true,
          maintenanceStart: new Date(Date.now() + 24 * 60 * 60_000).toISOString(),
          maintenanceEnd: new Date(Date.now() + 26 * 60 * 60_000).toISOString(),
        }),
      ],
      { lastUpdated: seen() }
    );
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) =>
        String(input).includes('action=status_page') ? failAll() : api(String(input))
      )
    );
    renderPage('/public?page=servery');

    expect(await screen.findByText('Stav služeb nelze ověřit')).toBeTruthy();
    await fleetIn();
    // The card below and the announcement of its window, both.
    await waitFor(() => expect(screen.getAllByText('E-shop')).toHaveLength(2));
    expect(screen.getByRole('heading', { name: 'Plánovaná údržba' })).toBeTruthy();
    claimsNothing();
  });

  it('hlavní stránka bez jediné veřejné služby totéž', async () => {
    const api = answering([], { status: 'unknown' });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => api(String(input)))
    );
    renderPage();

    expect(await screen.findByText('Na této stránce nejsou žádné veřejné služby')).toBeTruthy();
    expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
  });
});
