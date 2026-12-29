// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

/**
 * What was typed in Settings and in the account was gone after a click in the
 * menu, Back or the arrow in the header, and nothing asked. The whole shell is
 * here with its real session, because a sign-in that ended has to lead away
 * from a half filled form without a question.
 */
const json = (body: unknown, status = 200) => {
  const res = { ok: status < 300, status, json: () => Promise.resolve(body), clone: () => res } as unknown as Response;
  return res;
};
const SIGNED_IN = { authenticated: true, user: { id: 1, username: 'pepe', role: 'admin' }, csrfToken: 't' };
const PROFILE = {
  username: 'pepe',
  email: 'pepe@example.test',
  phone: null,
  whatsappApikeySet: false,
  smsNotifications: false,
  whatsappNotifications: false,
  emailLang: null,
  totpEnabled: false,
  oauthProvider: null,
};
const MONITOR = { id: 1, name: 'E-shop', email: 1, sms: 0, whatsapp: 0 };

let answers: Record<string, () => Response>;
let asked: string[];
let router: { state: { location: { pathname: string; search: string } }; navigate: (to: number) => Promise<void> };

// Every test loads the whole app anew, which takes seconds on a busy computer.
const LATE = { timeout: 15_000 };

beforeEach(() => {
  vi.resetModules();
  asked = [];
  let title = 'Hlídač';
  answers = {
    session: () => json(SIGNED_IN),
    get_settings: () => json({ settings: { site_title: title }, envLocked: [] }),
    save_settings: () => json({ success: true }),
    my_profile: () => json(PROFILE),
    update_profile: () => json({ success: true }),
    get_subscriptions: () => json({ subscriptions: [MONITOR] }),
    save_subscriptions: () => json({ success: true }),
    monitors: () => json({ monitors: [] }),
    incidents: () => json({ incidents: [], manualIncidents: [] }),
  };
  vi.stubGlobal('__APP_VERSION__', '0.0.0-test');
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  vi.stubGlobal(
    'matchMedia',
    vi.fn((media: string) => ({ matches: false, media, addEventListener: () => {}, removeEventListener: () => {} }))
  );
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const action = /action=(\w+)/.exec(String(input))?.[1] ?? '';
      asked.push(action);
      if (action === 'save_settings') title = JSON.parse(String(init?.body)).settings.site_title ?? title;
      return Promise.resolve((answers[action] ?? (() => json({})))());
    })
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

async function open(...visited: string[]) {
  const { createMemoryRouter, RouterProvider } = await import('react-router');
  const { LanguageProvider } = await import('@/context/language-context');
  const { AppShell } = await import('@/components/layout/app-shell');
  const { SettingsPage } = await import('./settings');
  const { ProfilePage } = await import('./profile');
  const { installCsrfFetch } = await import('@/api/csrf-fetch');
  installCsrfFetch();
  const created = createMemoryRouter(
    [
      {
        path: '/',
        element: <AppShell />,
        children: [
          { path: 'settings', element: <SettingsPage /> },
          { path: 'profile', element: <ProfilePage /> },
          { path: '*', element: <p>JINÁ STRÁNKA</p> },
        ],
      },
      { path: '/setup', element: <p>PŘIHLÁŠENÍ</p> },
    ],
    { initialEntries: visited }
  );
  router = created;
  render(
    <LanguageProvider>
      <RouterProvider router={created} />
    </LanguageProvider>
  );
}

const where = () => router.state.location.pathname;
const field = (label: string) => screen.findByLabelText<HTMLInputElement>(label, {}, LATE);
const press = (name: string | RegExp) => fireEvent.click(screen.getByRole('button', { name }));
const menu = (name: string) => fireEvent.click(screen.getAllByRole('link', { name })[0]);
const question = () => screen.findByRole('alertdialog', { name: 'Zahodit neuložené změny?' }, LATE);
const elsewhere = () => screen.findByText('JINÁ STRÁNKA', {}, LATE);
const settle = () => act(() => new Promise<void>((resolve) => setTimeout(resolve, 0)));

async function typeInSettings() {
  await open('/infrastructure', '/settings');
  fireEvent.change(await field('Název stavové stránky'), { target: { value: 'Rozepsaný název' } });
  await settle();
}

describe('Neuložené změny', { timeout: 40_000 }, () => {
  it('odkaz v menu se zeptá, Zrušit nechá stránku i s tím, co je v ní', async () => {
    await typeInSettings();
    menu('Incidenty');
    await question();
    press('Zrušit');
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    expect([where(), (await field('Název stavové stránky')).value]).toEqual(['/settings', 'Rozepsaný název']);

    menu('Incidenty');
    await question();
    press('Zahodit změny');
    expect(await elsewhere()).toBeTruthy();
    expect(where()).toBe('/incidents');
  });

  it('kliknutí hned po Zrušit se zeptá znovu', async () => {
    await typeInSettings();
    menu('Incidenty');
    await question();
    press('Zrušit');
    // The answer is in, but the page was not drawn again yet.
    for (let i = 0; i < 10; i++) await Promise.resolve();
    menu('Incidenty');
    await question();
    expect(where()).toBe('/settings');
  });

  it('zeptá se i při návratu zpět, a jen jednou', async () => {
    await typeInSettings();
    await act(() => router.navigate(-1));
    await question();
    await act(() => router.navigate(-1));
    press('Zahodit změny');
    expect(await elsewhere()).toBeTruthy();
    expect([where(), screen.queryByRole('alertdialog')]).toEqual(['/infrastructure', null]);
  });

  it('šipka v záhlaví načte stránku znovu až po souhlasu', async () => {
    await typeInSettings();
    press(/^Obnovit/);
    await question();
    press('Zrušit');
    await settle();
    expect((await field('Název stavové stránky')).value).toBe('Rozepsaný název');
    press(/^Obnovit/);
    await question();
    press('Zahodit změny');
    await waitFor(async () => expect((await field('Název stavové stránky')).value).toBe('Hlídač'));
  });

  it('po uložení ani na nedotčené stránce se neptá', async () => {
    await typeInSettings();
    // The values come back late, the save counts at once.
    answers.get_settings = () => ({ ...json({}), json: () => new Promise(() => {}) }) as Response;
    press('Uložit všechna nastavení');
    await waitFor(() => expect(asked.filter((a) => a === 'get_settings')).toHaveLength(2));
    await settle();
    menu('Incidenty');
    expect(await elsewhere()).toBeTruthy();

    cleanup();
    await open('/profile');
    await field('Telefon (SMS)');
    menu('Incidenty');
    expect(await elsewhere()).toBeTruthy();
  });

  it('platí i pro údaje účtu a pro odběry', async () => {
    await open('/profile');
    fireEvent.change(await field('Telefon (SMS)'), { target: { value: '+420 777' } });
    await settle();
    menu('Incidenty');
    await question();
    press('Zrušit');
    press('Uložit profil');
    await screen.findByText('Profil uložen.', {}, LATE);
    await settle();
    menu('Incidenty');
    expect(await elsewhere()).toBeTruthy();

    cleanup();
    await open('/profile');
    fireEvent.click((await screen.findByText('E-shop', {}, LATE)).parentElement!.querySelector('input')!);
    await settle();
    menu('Incidenty');
    await question();
  });

  it('když přihlášení skončilo, odmítnuté uložení vede rovnou na přihlášení, bez otázky', async () => {
    await typeInSettings();
    answers.save_settings = () => json({ error: 'Chybí nebo nesouhlasí CSRF token.' }, 403);
    answers.session = () => json({ authenticated: false, user: null, csrfToken: null });
    press('Uložit všechna nastavení');
    expect(await screen.findByText('PŘIHLÁŠENÍ', {}, LATE)).toBeTruthy();
    expect(router.state.location.search).toBe('?next=%2Fsettings&ended=1');
    expect(screen.queryByRole('alertdialog')).toBeNull();
  });
});
