// @vitest-environment jsdom
import type * as React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

/**
 * W1-A7: a session call that fails is not a logout.
 *
 * The session store is module state shared by every useSession(), so each
 * test imports a fresh copy of the app (vi.resetModules) - otherwise the
 * answer one test got would be the answer the next one starts from.
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const SIGNED_IN = { authenticated: true, user: { id: 1, username: 'pepe', role: 'admin' }, csrfToken: 't' };
const SIGNED_OUT = { authenticated: false, user: null, csrfToken: null, loginUrl: '/app/setup' };

let sessionAnswer: () => Promise<Response>;
/** Where the shell is, for the address of the sign-in. */
let at: () => string;
/** What `action=findings&summary=1` says. An empty answer is none. */
let findingsAnswer: unknown = {};
let monitorsAnswer: unknown[] = [];
/** What `action=update_status` says, to an administrator only. */
let updateAnswer: unknown = {};

// Every test imports a fresh app (vi.resetModules), so every first render is
// cold. Under the full parallel suite that took longer than findBy's 1 s
// default while the answer was right; the slow case is load, not a bug.
const FIRST_RENDER = { timeout: 5000 };

beforeEach(() => {
  vi.resetModules();
  findingsAnswer = {};
  monitorsAnswer = [];
  updateAnswer = {};
  vi.stubGlobal('__APP_VERSION__', '0.0.0-test');
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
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
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('action=session')) return sessionAnswer();
      if (url.includes('action=monitors')) return Promise.resolve(json({ monitors: monitorsAnswer }));
      if (url.includes('action=incidents')) return Promise.resolve(json({ incidents: [], manualIncidents: [] }));
      if (url.includes('action=findings')) return Promise.resolve(json(findingsAnswer));
      if (url.includes('action=update_status')) return Promise.resolve(json(updateAnswer));
      if (url.includes('action=public_status'))
        return Promise.resolve(json({ totalMonitors: 0, uptimePercent: null, avgLatencyMs: null, nodes: [] }));
      return Promise.resolve(json({}));
    })
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

async function renderShell() {
  const { createMemoryRouter, RouterProvider, useOutletContext } = await import('react-router');
  const { LanguageProvider } = await import('@/context/language-context');
  const { AppShell } = await import('./app-shell');
  function Page() {
    const alerts = useOutletContext<number | null>();
    return (
      <>
        <p>OBSAH APLIKACE</p>
        <output data-testid="alerts">{String(alerts)}</output>
      </>
    );
  }
  // A data router, as in production (routes.tsx createBrowserRouter): the
  // shell reads the route handles (useMatches) to tell an unknown address
  // from a page that needs a login (W1-F5).
  const router = createMemoryRouter(
    [
      { path: '/', element: <AppShell />, children: [{ index: true, element: <Page /> }] },
      { path: '/setup', element: <p>PŘIHLAŠOVACÍ FORMULÁŘ</p> },
    ],
    { initialEntries: ['/'] }
  );
  at = () => router.state.location.pathname + router.state.location.search;
  const tree: React.ReactElement = (
    <LanguageProvider>
      <RouterProvider router={router} />
    </LanguageProvider>
  );
  return render(tree);
}

describe('Selhané ověření relace není odhlášení (W1-A7)', () => {
  it('session vrací 503: „Služba je dočasně nedostupná“, žádný přihlašovací formulář', async () => {
    sessionAnswer = () => Promise.resolve(json({ error: 'database_unavailable' }, 503));
    await renderShell();

    expect(await screen.findByText('Služba je dočasně nedostupná', {}, FIRST_RENDER)).toBeTruthy();
    expect(screen.queryByText('PŘIHLAŠOVACÍ FORMULÁŘ')).toBeNull();
  });

  it('výpadek sítě i odpověď, která není JSON API: také nedostupnost, ne odhlášení', async () => {
    sessionAnswer = () => Promise.reject(new TypeError('Failed to fetch'));
    await renderShell();
    expect(await screen.findByText('Služba je dočasně nedostupná', {}, FIRST_RENDER)).toBeTruthy();
    cleanup();

    vi.resetModules();
    sessionAnswer = () =>
      Promise.resolve({ ok: true, status: 200, json: () => Promise.reject(new SyntaxError('<html>')) } as Response);
    await renderShell();
    expect(await screen.findByText('Služba je dočasně nedostupná', {}, FIRST_RENDER)).toBeTruthy();
    expect(screen.queryByText('PŘIHLAŠOVACÍ FORMULÁŘ')).toBeNull();
  });

  it('selhání se neukládá: „Zkusit znovu“ se zeptá znovu a pustí dovnitř', async () => {
    sessionAnswer = () => Promise.resolve(json({ error: 'x' }, 500));
    await renderShell();
    await screen.findByText('Služba je dočasně nedostupná', {}, FIRST_RENDER);

    sessionAnswer = () => Promise.resolve(json(SIGNED_IN));
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    expect(await screen.findByText('OBSAH APLIKACE', {}, FIRST_RENDER)).toBeTruthy();
  });

  it('jen skutečné authenticated:false vede na přihlášení, a první návštěva netvrdí, že nějaké skončilo', async () => {
    sessionAnswer = () => Promise.resolve(json(SIGNED_OUT));
    await renderShell();
    expect(await screen.findByText('PŘIHLAŠOVACÍ FORMULÁŘ', {}, FIRST_RENDER)).toBeTruthy();
    expect(at()).toBe('/setup');
  });

  it('401 z action=session je také odpověď „nepřihlášen“', async () => {
    sessionAnswer = () => Promise.resolve(json({ error: 'Unauthorized' }, 401));
    await renderShell();
    expect(await screen.findByText('PŘIHLAŠOVACÍ FORMULÁŘ', {}, FIRST_RENDER)).toBeTruthy();
  });

  it('smazaná relace v otevřené záložce: při dalším zaměření okna přihlášení', async () => {
    sessionAnswer = () => Promise.resolve(json(SIGNED_IN));
    await renderShell();
    await screen.findByText('OBSAH APLIKACE', {}, FIRST_RENDER);

    sessionAnswer = () => Promise.resolve(json(SIGNED_OUT));
    await act(async () => {
      window.dispatchEvent(new Event('focus'));
    });
    expect(await screen.findByText('PŘIHLAŠOVACÍ FORMULÁŘ', {}, FIRST_RENDER)).toBeTruthy();
    expect(at()).toBe('/setup?ended=1');
  });

  it('zaměření okna při výpadku API nechá přihlášeného uvnitř', async () => {
    sessionAnswer = () => Promise.resolve(json(SIGNED_IN));
    await renderShell();
    await screen.findByText('OBSAH APLIKACE', {}, FIRST_RENDER);

    sessionAnswer = () => Promise.resolve(json({ error: 'database_unavailable' }, 503));
    await act(async () => {
      window.dispatchEvent(new Event('focus'));
    });
    expect(screen.getByText('OBSAH APLIKACE')).toBeTruthy();
    expect(screen.queryByText('PŘIHLAŠOVACÍ FORMULÁŘ')).toBeNull();
  });
});

describe('Co se ptá serveru, když se neví, kdo je přihlášen', () => {
  const asked = (what: string) =>
    vi.mocked(fetch).mock.calls.filter(([url]) => String(url).includes(`action=${what}`)).length;

  it('monitory, incidenty ani nálezy se nenačítají, dokud server neodpoví, kdo to je', async () => {
    let answer: (r: Response) => void = () => {};
    sessionAnswer = () => new Promise((resolve) => (answer = resolve));
    await renderShell();
    await waitFor(() => expect(asked('session')).toBe(1), FIRST_RENDER);
    expect([asked('monitors'), asked('incidents'), asked('findings')]).toEqual([0, 0, 0]);

    await act(async () => answer(json(SIGNED_IN)));
    await screen.findByText('OBSAH APLIKACE', {}, FIRST_RENDER);
    // The list of monitors is for the search, which asks when it opens.
    expect([asked('monitors'), asked('incidents'), asked('findings')]).toEqual([0, 1, 1]);
  });

  it('návštěvník bez účtu se nezeptá na nic', async () => {
    sessionAnswer = () => Promise.resolve(json(SIGNED_OUT));
    await renderShell();
    await screen.findByText('PŘIHLAŠOVACÍ FORMULÁŘ', {}, FIRST_RENDER);
    expect([asked('monitors'), asked('incidents'), asked('findings')]).toEqual([0, 0, 0]);
  });
});

describe('Stránky jen pro správce', () => {
  it.each([
    ['admin', true],
    ['user', false],
  ])('účet s rolí %s je v menu, v nápovědě a ve hledání najde: %s', async (role, expected) => {
    sessionAnswer = () => Promise.resolve(json({ ...SIGNED_IN, user: { ...SIGNED_IN.user, role } }));
    await renderShell();
    await screen.findByText('OBSAH APLIKACE', {}, FIRST_RENDER);
    expect(screen.queryByRole('link', { name: 'Nastavení' }) !== null).toBe(expected);
    // The help under every page has a link to one of them too.
    fireEvent.click(screen.getByRole('button', { name: 'Dokumentace' }));
    const help = await screen.findByRole('dialog');
    expect(within(help).queryByRole('link', { name: 'API a agenti' }) !== null).toBe(expected);
    fireEvent.click(within(help).getByRole('button', { name: 'Zavřít dokumentaci' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    fireEvent.click(screen.getByRole('button', { name: 'Hledat monitory, stránky…' }));
    const found = (await screen.findByRole('dialog')).textContent;
    expect(found).toContain('Infrastruktura');
    for (const page of ['Nastavení', 'API a agenti']) expect(found?.includes(page)).toBe(expected);
  });
});

it('hledání ukáže u monitoru adresu i s portem', async () => {
  sessionAnswer = () => Promise.resolve(json(SIGNED_IN));
  monitorsAnswer = [{ id: 7, name: 'Databáze', type: 'port', target: 'db.example.test', port: 3306, status: 'up' }];
  await renderShell();
  await screen.findByText('OBSAH APLIKACE', {}, FIRST_RENDER);
  fireEvent.click(screen.getByRole('button', { name: 'Hledat monitory, stránky…' }));
  expect(await screen.findByText('db.example.test:3306')).toBeTruthy();
});

it('otočený tablet: zásuvka, která už není vidět, nedrží stránku', async () => {
  let wide = false;
  const listeners = new Set<() => void>();
  vi.stubGlobal('matchMedia', (query: string) => ({
    get matches() {
      return wide && query === '(min-width: 1024px)';
    },
    media: query,
    addEventListener: (_: string, listener: () => void) => listeners.add(listener),
    removeEventListener: (_: string, listener: () => void) => listeners.delete(listener),
  }));
  sessionAnswer = () => Promise.resolve(json(SIGNED_IN));
  await renderShell();
  await screen.findByText('OBSAH APLIKACE', {}, FIRST_RENDER);
  fireEvent.click(screen.getByRole('button', { name: 'Více' }));
  expect(screen.getByRole('dialog', { name: 'Navigace' })).toBeTruthy();
  expect(document.documentElement.style.overflow).toBe('hidden');

  wide = true;
  act(() => listeners.forEach((listener) => listener()));
  expect(screen.queryByRole('dialog', { name: 'Navigace' })).toBeNull();
  expect(document.documentElement.style.overflow).toBe('');
});

describe('Nová verze monitoringu', () => {
  const LINE = { name: 'Vyšla verze v0.1.8-alpha' };
  const asked = () =>
    vi.mocked(fetch).mock.calls.filter(([url]) => String(url).includes('action=update_status')).length;

  it('správce o ní má v postranním panelu řádek do Nastavení', async () => {
    updateAnswer = { running: 'v0.1.7-alpha', newer: 'v0.1.8-alpha' };
    sessionAnswer = () => Promise.resolve(json(SIGNED_IN));
    await renderShell();
    expect((await screen.findByRole('link', LINE, FIRST_RENDER)).getAttribute('href')).toBe('/settings#update');
  });

  it('jiný účet se na ni ani nezeptá', async () => {
    updateAnswer = { running: 'v0.1.7-alpha', newer: 'v0.1.8-alpha' };
    sessionAnswer = () => Promise.resolve(json({ ...SIGNED_IN, user: { ...SIGNED_IN.user, role: 'user' } }));
    await renderShell();
    await screen.findByText('OBSAH APLIKACE', {}, FIRST_RENDER);
    expect(asked()).toBe(0);
    expect(screen.queryByRole('link', LINE)).toBeNull();
  });

  it('dotaz, který se nepovedl, není na každé stránce, řekne to Nastavení', async () => {
    updateAnswer = { error: 'x' };
    sessionAnswer = () => Promise.resolve(json(SIGNED_IN));
    await renderShell();
    await screen.findByText('OBSAH APLIKACE', {}, FIRST_RENDER);
    await waitFor(() => expect(asked()).toBe(1));
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
    expect(document.body.textContent).not.toContain('Vyšla verze');
    expect(document.body.textContent).not.toContain('Verzi serveru se nepodařilo načíst');
  });
});

describe('Kdy se relace ověřuje znovu (W1-A7)', () => {
  it('401 z libovolného volání api.php požádá o nové ověření, 401 z přihlášení ne', async () => {
    const { installCsrfFetch } = await import('@/api/csrf-fetch');
    const { onSessionRecheck } = await import('@/api/session-recheck');
    vi.stubGlobal(
      'fetch',
      vi.fn(() => Promise.resolve(json({ error: 'Unauthorized' }, 401)))
    );
    installCsrfFetch();
    const heard = vi.fn();
    onSessionRecheck(heard);

    await fetch('/status/api.php?action=login', { method: 'GET' });
    // A wrong 2FA code of a pending sign-in is about the code, not the session.
    await fetch('/status/api.php?action=login_2fa', { method: 'GET' });
    expect(heard).not.toHaveBeenCalled();
    await fetch('/status/api.php?action=monitors');
    expect(heard).toHaveBeenCalledTimes(1);
  });

  // The write guard refuses a write without a session for its CSRF token, and
  // an action of administrators for the role. Neither says who is signed in.
  it.each([
    ['odmítnutý zápis požádá o nové ověření', 'save_settings', { error: 'Chybí nebo nesouhlasí CSRF token.' }, 1],
    ['žádost o heslo ne, ta relaci zná', 'save_user', { error: 'Zadejte znovu heslo.', code: 'reauth_required' }, 0],
    ['odmítnuté přihlášení také ne', 'login', { error: 'Účet je zamčený.' }, 0],
  ])('403: %s', async (_name, action, body, times) => {
    const { installCsrfFetch } = await import('@/api/csrf-fetch');
    const { onSessionRecheck } = await import('@/api/session-recheck');
    const refused = { ...json(body, 403), clone: () => refused } as Response;
    vi.stubGlobal(
      'fetch',
      vi.fn(() => Promise.resolve(refused))
    );
    installCsrfFetch();
    const heard = vi.fn();
    onSessionRecheck(heard);
    expect((await fetch(`/status/api.php?action=${action}`, { method: 'POST' })).status).toBe(403);
    expect(heard).toHaveBeenCalledTimes(times);
  });

  it('seznam monitorů bez jediného cíle (veřejný pohled) v přihlášené aplikaci požádá o nové ověření', async () => {
    const { appApi } = await import('@/api/app-api');
    const { onSessionRecheck } = await import('@/api/session-recheck');
    vi.stubGlobal(
      'fetch',
      vi.fn(() => Promise.resolve(json({ monitors: [{ id: 1, name: 'E-shop', target: null }] })))
    );
    const heard = vi.fn();
    onSessionRecheck(heard);

    await appApi.getMonitors();
    expect(heard).toHaveBeenCalledTimes(1);
  });
});

describe('Čerstvá instalace (site W1-5)', () => {
  it('503 needs_setup vede na instalátor, ne na „Služba je nedostupná“', async () => {
    sessionAnswer = () =>
      Promise.resolve(json({ error: 'needs_setup', reason: 'config_missing', setupUrl: '/app/setup' }, 503));
    await renderShell();

    expect(await screen.findByText('PŘIHLAŠOVACÍ FORMULÁŘ', {}, FIRST_RENDER)).toBeTruthy();
    expect(screen.queryByText('Služba je dočasně nedostupná')).toBeNull();
  });
});

describe('Stránka mluví o celé flotile podle zvonku', () => {
  it.each([
    [
      'co našel server, dostane číslem',
      { total: 3, counts: { critical: 1, warning: 1, info: 1 }, sourceErrors: [] },
      '2',
    ],
    ['nulu jen z úplné odpovědi', { total: 1, counts: { info: 1 }, sourceErrors: [] }, '0'],
    ['jinak že to nikdo neví', { total: 0, counts: {}, sourceErrors: ['router'] }, 'null'],
    ['ani když sběr dat stojí', { total: 0, counts: {}, sourceErrors: [], collectionFresh: false }, 'null'],
  ])('%s', async (_name, answer, expected) => {
    sessionAnswer = () => Promise.resolve(json(SIGNED_IN));
    findingsAnswer = answer;
    await renderShell();
    await screen.findByText('OBSAH APLIKACE', {}, FIRST_RENDER);
    const asked = () => vi.mocked(fetch).mock.calls.some(([url]) => String(url).includes('action=findings'));
    await waitFor(() => expect(asked()).toBe(true));
    // Until the answer is read: "nobody knows" is what stands there before it, too.
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
    expect(screen.getByTestId('alerts').textContent).toBe(expected);
  });

  it('že sběr dat stojí, se dozví na každé stránce i účet, který není správcem', async () => {
    sessionAnswer = () => Promise.resolve(json({ ...SIGNED_IN, user: { ...SIGNED_IN.user, role: 'user' } }));
    findingsAnswer = { total: 0, counts: {}, sourceErrors: [], collectionFresh: false };
    await renderShell();
    await screen.findByText('OBSAH APLIKACE', {}, FIRST_RENDER);
    expect((await screen.findByRole('alert')).textContent).toContain('Sběr dat neběží');
    const asked = vi.mocked(fetch).mock.calls.map(([url]) => String(url));
    expect(asked.filter((url) => url.includes('collection_health'))).toEqual([]);
  });
});
