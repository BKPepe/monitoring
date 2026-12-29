// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { Header } from '@/components/layout/header';
import { ShellProvider, useShellChrome } from '@/components/layout/shell-context';
import { WebsitesPage } from './websites';

/**
 * W2-10 (honest-14): the card prints the HTTP code the latest check recorded,
 * "—" when it recorded none, and its own label for every state. It used to
 * print "200 OK" for anything that was not down.
 */
const json = (body: unknown, status = 200) =>
  ({
    ok: status >= 200 && status < 300,
    status,
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  }) as Response;

const web = (id: number, name: string, status: string, extra: Record<string, unknown> = {}) => ({
  id,
  name,
  type: 'web',
  target: `https://${name.toLowerCase()}.example.test`,
  status,
  lastCheck: '2026-09-23 10:00:00',
  responseMs: 120,
  details: {},
  ...extra,
});

const WEBS = [
  web(1, 'Eshop', 'up'),
  web(2, 'Blog', 'maintenance'),
  web(3, 'Forum', 'down', { responseMs: null }),
  web(4, 'Novy', 'unknown', { lastCheck: null, responseMs: null }),
];

function stubApi(overview: Response, monitors: unknown[] = WEBS) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('action=session'))
        return Promise.resolve(
          json({ authenticated: true, user: { id: 1, username: 'a', role: 'admin' }, csrfToken: 't' })
        );
      if (url.includes('action=monitors')) return Promise.resolve(json({ monitors }));
      if (url.includes('action=websites_overview')) return Promise.resolve(overview);
      return Promise.resolve(json({}));
    })
  );
}

function renderPage() {
  return render(
    <LanguageProvider>
      <MemoryRouter>
        <WebsitesPage />
      </MemoryRouter>
    </LanguageProvider>
  );
}

const card = (name: string) => screen.getByRole('heading', { name }).closest('.bg-card') as HTMLElement;

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Weby: HTTP kód a stav bez výmyslů (W2-10)', () => {
  it('ukáže zaznamenaný kód, pomlčku bez kódu a vlastní popisek každého stavu', async () => {
    stubApi(
      json({
        slaGoal: 99.9,
        sslAlertDays: 14,
        monitors: {
          1: { sla7: 100, sla30: 100, sla365: null, measuredSince: null, httpStatusCode: 200, httpCheckedAt: null },
          2: { sla7: null, sla30: null, sla365: null, measuredSince: null, httpStatusCode: null, httpCheckedAt: null },
          3: { sla7: 90, sla30: 95, sla365: null, measuredSince: null, httpStatusCode: 503, httpCheckedAt: null },
        },
      })
    );
    renderPage();
    await screen.findByRole('heading', { name: 'Eshop' }, { timeout: 3000 });

    const shop = card('Eshop');
    expect(within(shop).getByText('Online')).toBeTruthy();
    expect(await within(shop).findByText('200')).toBeTruthy();

    // Maintenance is maintenance - not "Online", not "200 OK".
    const blog = card('Blog');
    expect(within(blog).getByText('Údržba')).toBeTruthy();
    expect(blog.textContent).not.toContain('200 OK');
    expect(within(blog).getByTitle('Poslední kontrola žádný kód nezaznamenala').textContent).toBe('—');

    const forum = card('Forum');
    expect(within(forum).getByText('Výpadek')).toBeTruthy();
    expect(within(forum).getByText('503').className).toContain('text-down');

    expect(within(card('Novy')).getByText('Čeká na data')).toBeTruthy();
    expect(document.body.textContent).not.toContain('OFFLINE');
  });

  it('podnadpis neslibuje cPanel statistiky a dostupnost počítá jen změřené weby', async () => {
    stubApi(json({ slaGoal: 99.9, monitors: {} }));
    renderPage();
    await screen.findByRole('heading', { name: 'Eshop' }, { timeout: 3000 });
    expect(screen.getByRole('heading', { level: 1 }).textContent).not.toContain('cPanel');
    expect(document.body.textContent).not.toContain('cPanel statistik');
    // Eshop up, Forum down; Blog (maintenance) and Novy (no data) are not a verdict.
    expect(screen.getByText('1 z 2 dostupných právě teď')).toBeTruthy();
  });

  it('certifikát, přes který prohlížeč nepustí, není „Platný“, a neověřovaný to řekne', async () => {
    const days = (name: string, id: number, state: string, host: string | null) =>
      web(id, name, 'up', { details: { ssl_days_remaining: 60, cert_state: state, cert_host: host } });
    stubApi(json({ slaGoal: 99.9, sslAlertDays: 14, monitors: {} }), [
      days('Eshop', 1, 'ok', null),
      days('Blog', 2, 'name', 'www.blog.example.test'),
      days('Forum', 3, 'off', null),
    ]);
    renderPage();
    await screen.findByRole('heading', { name: 'Eshop' }, { timeout: 3000 });
    expect(card('Eshop').textContent).toContain('Platný — vyprší za 60 dní');
    const bad = within(card('Blog')).getByText(/Je vystavený na jiné jméno \(www\.blog\.example\.test\)/);
    expect(bad.className).toContain('text-warning');
    expect(card('Blog').textContent).not.toContain('Platný');
    expect(card('Forum').textContent).toContain('Neověřuje se — vyprší za 60 dní');
    expect(screen.getByText('Certifikáty, které neprošly ověřením').parentElement?.textContent).toContain('1/3');
  });

  it('poslední den certifikát ještě platí, vypršelý je až ten po něm', async () => {
    stubApi(
      json({ slaGoal: 99.9, sslAlertDays: 14, monitors: {} }),
      [-1, 0, 1].map((days, i) => web(i + 1, `Web${days + 2}`, 'up', { details: { ssl_days_remaining: days } }))
    );
    renderPage();
    await screen.findByRole('heading', { name: 'Web1' }, { timeout: 3000 });
    const says = (name: string, words: string) => within(card(name)).getByText(words).className;
    expect(says('Web1', 'Vypršel!')).toContain('text-down');
    expect(says('Web2', 'Vyprší do 24 hodin')).toContain('text-warning');
    expect(card('Web3').textContent).toContain('Platný — vyprší za 1 den');
  });

  it('když selže sám seznam webů, dlaždice ukážou pomlčky, ne vymyšlené nuly (V-06)', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        const url = String(input);
        if (url.includes('action=session'))
          return Promise.resolve(json({ authenticated: true, user: { id: 1, username: 'a', role: 'admin' } }));
        if (url.includes('action=monitors')) return Promise.resolve(json({ error: 'db' }, 500));
        return Promise.resolve(json({ error: 'db', message: 'Databáze neodpovídá' }, 500));
      })
    );
    renderPage();
    expect(await screen.findByText('Seznam webů se nepodařilo načíst.', {}, { timeout: 3000 })).toBeTruthy();
    const text = document.body.textContent ?? '';
    expect(text).not.toContain('0 z 0 dostupných');
    expect(text).not.toContain('Z 0 odpovídajících');
    expect(text).not.toContain('Stav webů níže je aktuální');
    const tiles = Array.from(document.querySelectorAll('[data-slot="stat-block"]'));
    expect(tiles.length).toBe(4);
    for (const tile of tiles) expect(tile.textContent).toContain('—');
  });

  it('selhání přehledu je nahlas vidět, ne tichá prázdná SLA', async () => {
    stubApi(json({ error: 'db', message: 'Databáze neodpovídá' }, 500));
    renderPage();
    expect(
      await screen.findByText(/SLA a HTTP kódy se nepodařilo načíst \(Databáze neodpovídá\)/, {}, { timeout: 3000 })
    ).toBeTruthy();
  });
});

/**
 * The code came with a request asked once: a repaired website stood beside a
 * red 500, and one that fell beside a green 200, whatever was pressed.
 */
describe('Weby: stav a kód se čtou spolu', () => {
  let state: string;
  let code: number;
  let overviewOk: boolean;
  /** The list waits for this one. */
  let held: Promise<unknown>;
  const asked = (action: string) =>
    vi.mocked(fetch).mock.calls.filter(([url]) => String(url).includes(`action=${action}`)).length;

  function Shell() {
    const { onRefresh } = useShellChrome();
    return (
      <>
        <Header onRefresh={onRefresh} />
        <WebsitesPage />
      </>
    );
  }

  const open = async () => {
    vi.stubGlobal(
      'matchMedia',
      vi.fn(() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
    );
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        const url = String(input);
        if (url.includes('action=monitors')) return held.then(() => json({ monitors: [web(1, 'Eshop', state)] }));
        if (url.includes('action=websites_overview'))
          return Promise.resolve(
            overviewOk
              ? json({
                  slaGoal: 99.9,
                  monitors: { 1: { sla7: 98.7, sla30: 99.1, sla365: null, httpStatusCode: code } },
                })
              : json({ error: 'Databáze neodpovídá' }, 500)
          );
        return Promise.resolve(json({}));
      })
    );
    render(
      <LanguageProvider>
        <MemoryRouter>
          <ShellProvider>
            <Shell />
          </ShellProvider>
        </MemoryRouter>
      </LanguageProvider>
    );
    await waitFor(() => expect(card('Eshop').textContent).toContain(String(code)));
  };

  beforeEach(() => {
    state = 'up';
    code = 200;
    overviewOk = true;
    held = Promise.resolve();
    vi.useFakeTimers({ shouldAdvanceTime: true });
  });
  afterEach(() => vi.useRealTimers());

  it('každou minutu samy, a seznam přitom neproblikne', async () => {
    await open();
    [state, code] = ['down', 500];
    let arrive: (v: unknown) => void = () => {};
    held = new Promise((resolve) => (arrive = resolve));
    await act(() => vi.advanceTimersByTimeAsync(60_000).then(() => {}));
    expect(screen.queryByText('Načítám seznam webů...')).toBeNull();
    expect(card('Eshop')).toBeTruthy();
    await act(async () => arrive(null));
    expect(await within(card('Eshop')).findByText('Výpadek')).toBeTruthy();
    expect(card('Eshop').textContent).toContain('500');
    expect(card('Eshop').textContent).not.toContain('200');
  });

  it('i tlačítkem v hlavičce, a po selhání nestojí starý kód vedle nového stavu', async () => {
    await open();
    overviewOk = false;
    fireEvent.click(screen.getByRole('button', { name: 'Obnovit data' }));
    expect(await screen.findByText(/SLA a HTTP kódy se nepodařilo načíst/)).toBeTruthy();
    expect(card('Eshop').textContent).not.toMatch(/200|98[,.]7/);
    overviewOk = true;
    code = 204;
    fireEvent.click(screen.getByRole('button', { name: 'Obnovit data' }));
    await waitFor(() => expect(card('Eshop').textContent).toContain('204'));
    expect(screen.queryByText(/SLA a HTTP kódy se nepodařilo načíst/)).toBeNull();
    expect([asked('monitors'), asked('websites_overview'), asked('domains')]).toEqual([3, 3, 3]);
  });
});

describe('Weby: nový web a veřejná stránka', () => {
  /** Opens the form, fills it in and gives the body of the request that saves it. */
  async function saveSite(hide: boolean) {
    const bodies: Record<string, unknown>[] = [];
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input);
        if (url.includes('action=session'))
          return Promise.resolve(
            json({ authenticated: true, user: { id: 1, username: 'a', role: 'admin' }, csrfToken: 't' })
          );
        if (url.includes('action=save_monitor')) {
          bodies.push(JSON.parse(String(init?.body)));
          return Promise.resolve(json({ success: true, id: 9 }));
        }
        if (url.includes('action=monitors')) return Promise.resolve(json({ monitors: WEBS }));
        return Promise.resolve(json({}));
      })
    );
    renderPage();
    fireEvent.click(await screen.findByRole('button', { name: 'Přidat nový web' }));
    fireEvent.change(screen.getByLabelText('Název webu / služby'), { target: { value: 'Obchod' } });
    fireEvent.change(screen.getByLabelText('URL Adresa (HTTP/HTTPS)'), { target: { value: 'obchod.example.test' } });
    // Everybody sees a new website, so the form says it before the save.
    const shown = screen.getByRole('checkbox', { name: 'Zobrazit na veřejné stavové stránce' }) as HTMLInputElement;
    expect(shown.checked).toBe(true);
    if (hide) fireEvent.click(shown);
    fireEvent.click(screen.getByRole('button', { name: 'Uložit a spustit monitoring' }));
    await waitFor(() => expect(bodies).toHaveLength(1));
    return bodies[0];
  }

  it('bez zásahu platí výchozí volba typu', async () => {
    expect(await saveSite(false)).toEqual({
      id: 0,
      name: 'Obchod',
      type: 'web',
      target: 'https://obchod.example.test',
    });
  });

  it('odškrtnutý se na veřejnou stránku nedostane', async () => {
    expect(await saveSite(true)).toMatchObject({ name: 'Obchod', is_public: false });
    // The choice was about that one, the next one starts as every other.
    await waitFor(() => expect(screen.queryByLabelText('Název webu / služby')).toBeNull());
    fireEvent.click(screen.getByRole('button', { name: 'Přidat nový web' }));
    expect((screen.getByRole('checkbox', { name: /veřejné stavové/ }) as HTMLInputElement).checked).toBe(true);
  });
});
