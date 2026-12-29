// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { SetupPage } from './setup';

/**
 * W1-H2, app half: no known default login.
 *
 * The repo is public, so a login form that arrives with "admin" filled in is
 * half of the published default. And the forgotten-password form reported
 * success on a 500 or with the server down, so nobody knew to try again.
 */
const json = (status: number, body: unknown) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

function serve(forgot: () => Promise<Response>) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('action=forgot_password')) return forgot();
      if (url.includes('action=session')) return Promise.resolve(json(200, { installed: true, authenticated: false }));
      return Promise.resolve(json(200, {}));
    })
  );
}

function renderLogin() {
  // The page applies the stored or the system theme; jsdom has neither
  // matchMedia nor, under this Node, a working localStorage.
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
  render(
    <LanguageProvider>
      <SetupPage />
    </LanguageProvider>
  );
}

/**
 * jsdom goes nowhere, so this remembers where the page wanted to go by itself.
 * Only replace() is right: a sign-in page left in the history is where Back
 * would lead somebody who is signed in.
 */
function watchLeaving(search = ''): string[] {
  const went: string[] = [];
  const { pathname, origin } = window.location;
  vi.stubGlobal('location', {
    search,
    pathname,
    origin,
    replace(to: string) {
      went.push(to);
    },
    set href(to: string) {
      went.push(`a new entry in the history: ${to}`);
    },
  });
  return went;
}

async function askForReset() {
  // The form appears once install_status has answered (an older server's {} = installed).
  fireEvent.click(await screen.findByText('Zapomenuté heslo?'));
  fireEvent.change(screen.getByPlaceholderText('Váš e-mail'), { target: { value: 'nekdo@example.test' } });
  fireEvent.click(screen.getByRole('button', { name: 'Odeslat' }));
}

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Přihlášení bez známého výchozího účtu (W1-H2)', () => {
  it('pole uživatelského jména začíná prázdné, ne „admin“', async () => {
    serve(() => Promise.resolve(json(200, { success: true })));
    renderLogin();
    const name = (await screen.findByPlaceholderText('Např. admin')) as HTMLInputElement;
    expect(name.value).toBe('');
  });

  it('z odmítnuté pozvánky je žádost o nový odkaz rovnou otevřená a pole čeká na e-mail', async () => {
    window.history.replaceState(null, '', '/app/setup?forgot=1');
    try {
      serve(() => Promise.resolve(json(200, { success: true })));
      renderLogin();
      const email = await screen.findByPlaceholderText('Váš e-mail');
      expect(document.activeElement).toBe(email);
    } finally {
      window.history.replaceState(null, '', '/');
    }
  });

  it('že přihlášení skončilo, řekne jen tomu, koho sem poslala aplikace', async () => {
    serve(() => Promise.resolve(json(200, {})));
    renderLogin();
    await screen.findByPlaceholderText('Např. admin');
    expect(screen.queryByText(/^Přihlášení mezitím skončilo/)).toBeNull();
    cleanup();
    window.history.replaceState(null, '', '/app/setup?next=%2Fsettings&ended=1');
    try {
      renderLogin();
      expect(await screen.findByText(/^Přihlášení mezitím skončilo/)).toBeTruthy();
    } finally {
      window.history.replaceState(null, '', '/');
    }
  });

  it('obnova hesla po 2xx ukáže obecné potvrzení, které neprozradí, zda účet existuje', async () => {
    serve(() => Promise.resolve(json(200, { success: true })));
    renderLogin();
    await askForReset();
    expect(await screen.findByText(/byla zpracována\. Pokud účet existuje/)).toBeTruthy();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('obnova hesla po chybě serveru hlásí chybu, ne úspěch', async () => {
    serve(() => Promise.resolve(json(500, { error: 'boom' })));
    renderLogin();
    await askForReset();
    const alert = await screen.findByRole('alert');
    expect(alert.textContent).toContain('HTTP 500');
    expect(screen.queryByText(/byla zpracována/)).toBeNull();
    // The form stays, so the reader can try again.
    expect(screen.getByRole('button', { name: 'Odeslat' })).toBeTruthy();
  });

  it('obnova hesla bez spojení se serverem hlásí chybu, ne „instrukce odeslány“', async () => {
    serve(() => Promise.reject(new TypeError('Failed to fetch')));
    renderLogin();
    await askForReset();
    const alert = await screen.findByRole('alert');
    expect(alert.textContent).toContain('server je nedostupný');
    expect(screen.queryByText(/odeslány instrukce|byla zpracována/)).toBeNull();
  });
});

/**
 * M2: OAuth starts in api.php and ends in /app. An account with 2FA comes
 * back to this page with the session waiting for its code (pending2fa), and
 * a round trip that did not sign in names its reason in the query.
 */
function serveSession(session: Record<string, unknown>, login2fa?: (body: unknown) => Promise<Response>) {
  const calls: { url: string; body: unknown }[] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      calls.push({ url, body: init?.body ? JSON.parse(String(init.body)) : null });
      if (url.includes('action=session'))
        return Promise.resolve(json(200, { installed: true, authenticated: false, ...session }));
      if (url.includes('action=login_2fa') && login2fa) return login2fa(calls[calls.length - 1].body);
      return Promise.resolve(json(200, {}));
    })
  );
  return calls;
}

describe('OAuth a čekající 2FA na přihlašovací stránce', () => {
  afterEach(() => window.history.pushState({}, '', '/'));

  it('tlačítka poskytovatelů vedou na api.php, ne na admin.php', async () => {
    serveSession({ oauthProviders: ['github', 'gitlab'] });
    renderLogin();
    const github = (await screen.findByText('Přihlásit se přes GitHub')).closest('a') as HTMLAnchorElement;
    const gitlab = screen.getByText('Přihlásit se přes GitLab').closest('a') as HTMLAnchorElement;
    expect(github.getAttribute('href')).toBe('/status/api.php?action=oauth_start&provider=github');
    expect(gitlab.getAttribute('href')).toBe('/status/api.php?action=oauth_start&provider=gitlab');
  });

  it('čekající přihlášení chce jen kód, pošle ho na login_2fa a jde dál samo', async () => {
    const went = watchLeaving();
    const calls = serveSession({ pending2fa: true, oauthProviders: [] }, () =>
      Promise.resolve(json(200, { success: true, authenticated: true, recoveryCodesRemaining: null }))
    );
    renderLogin();
    expect(await screen.findByText(/Přihlášení čeká na kód dvoufázového ověření/)).toBeTruthy();
    expect(screen.queryByPlaceholderText('Zadejte heslo')).toBeNull();
    const code = screen.getByPlaceholderText('123456') as HTMLInputElement;
    // A recovery code has letters: no numeric keypad.
    expect(code.getAttribute('inputmode')).toBeNull();
    fireEvent.change(code, { target: { value: 'abcde-12345' } });
    fireEvent.click(screen.getByRole('button', { name: 'Potvrdit 2FA kód a přihlásit se' }));
    expect(await screen.findByText(/Přihlášení úspěšné/)).toBeTruthy();
    const sent = calls.find((c) => c.url.includes('action=login_2fa'));
    expect(sent?.body).toEqual({ totp_code: 'abcde-12345' });
    await waitFor(() => expect(went).toEqual(['/app/']), { timeout: 2000 });
  });

  it.each([
    [3, 'Zbývají 3 záložní kódy.', false],
    [0, 'Zbývá 0 záložních kódů.', true],
  ])('po přihlášení záložním kódem řekne, kolik jich zbývá, a počká (%i)', async (left, said, cutOff) => {
    const went = watchLeaving('?next=/reports');
    serveSession({ pending2fa: true }, () =>
      Promise.resolve(json(200, { success: true, authenticated: true, recoveryCodesRemaining: left }))
    );
    renderLogin();
    fireEvent.change(await screen.findByPlaceholderText('123456'), { target: { value: 'abcde-12345' } });
    fireEvent.click(screen.getByRole('button', { name: 'Potvrdit 2FA kód a přihlásit se' }));

    const notice = await screen.findByText(new RegExp(said));
    expect(/ztráta telefonu odřízne/.test(notice.textContent ?? '')).toBe(cutOff);
    expect(screen.queryByText(/Přesměrovávám/)).toBeNull();
    // The code is spent, so there is nothing left to fill in.
    expect(screen.queryByPlaceholderText('123456')).toBeNull();
    expect(screen.getByRole('link', { name: 'Pokračovat' }).getAttribute('href')).toBe('/app/reports');
    expect(screen.getByRole('link', { name: 'Můj účet' }).getAttribute('href')).toBe('/app/profile');

    await new Promise((resolve) => setTimeout(resolve, 900));
    expect(went).toEqual([]);

    // Neither on the return to the tab, the number of codes is what it waits for.
    serveSession({ authenticated: true });
    fireEvent(document, new Event('visibilitychange'));
    await new Promise((resolve) => setTimeout(resolve, 20));
    expect(went).toEqual([]);
    expect(screen.getByRole('link', { name: 'Pokračovat' })).toBeTruthy();
  });

  it('i když záložní kód přišel spolu se jménem a heslem', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input);
        if (url.includes('action=login') && !url.includes('login_2fa')) {
          const { totp_code: code } = JSON.parse(String(init?.body));
          return Promise.resolve(
            code
              ? json(200, { success: true, authenticated: true, recoveryCodesRemaining: 5 })
              : json(200, { success: true, requires2fa: true })
          );
        }
        return Promise.resolve(json(200, { installed: true, authenticated: false }));
      })
    );
    renderLogin();
    fireEvent.change(await screen.findByPlaceholderText('Např. admin'), { target: { value: 'nekdo' } });
    fireEvent.change(screen.getByPlaceholderText('Zadejte heslo'), { target: { value: 'tajne' } });
    fireEvent.click(screen.getByRole('button', { name: 'Přihlásit se' }));
    fireEvent.change(await screen.findByPlaceholderText('123456'), { target: { value: 'abcde-12345' } });
    fireEvent.click(screen.getByRole('button', { name: 'Potvrdit 2FA kód a přihlásit se' }));

    expect(await screen.findByText(/Zbývá 5 záložních kódů\./)).toBeTruthy();
    expect(screen.queryByPlaceholderText('Zadejte heslo')).toBeNull();
  });

  /** Sends a code for a waiting sign-in, answers what the server said to it. */
  async function sendCode(answer: Response) {
    serveSession({ pending2fa: true }, () => Promise.resolve(answer));
    renderLogin();
    fireEvent.change(await screen.findByPlaceholderText('123456'), { target: { value: '111222' } });
    fireEvent.click(screen.getByRole('button', { name: 'Potvrdit 2FA kód a přihlásit se' }));
    return (await screen.findByRole('alert')).textContent ?? '';
  }
  const codeField = () => screen.getByPlaceholderText('123456') as HTMLInputElement;

  it('špatný kód nechá krok s kódem a řekne to česky, ne anglickou větou serveru', async () => {
    const said = await sendCode(json(401, { success: false, message: 'Invalid 2FA code.', code: 'bad_code' }));
    expect(said).toContain('Kód nesedí');
    expect(said).not.toContain('Invalid');
    expect(screen.queryByText(/Přihlášení úspěšné/)).toBeNull();
    // Still there: one digit may be the only thing wrong with it.
    expect(codeField().value).toBe('111222');
  });

  it('kód, který už jednou přihlásil, se nehlásí jako špatný a pole čeká na další', async () => {
    const said = await sendCode(json(401, { success: false, message: 'Used.', code: 'totp_used' }));
    expect(said).toContain('už jednou přihlásil');
    expect(said).toContain('Počkejte na další');
    expect(codeField().value).toBe('');
  });

  it('zamčený účet řekne, za kolik minut to jde znovu', async () => {
    const said = await sendCode(json(429, { success: false, message: 'Locked.', code: 'locked', retryMins: 7 }));
    expect(said).toContain('Zkuste to znovu za 7 min.');
  });

  it('když už na kód nic nečeká, vrátí se jméno a heslo bez pole na kód', async () => {
    const said = await sendCode(json(401, { success: false, message: 'Nothing.', code: 'no_pending' }));
    expect(said).toContain('Začněte prosím znovu');
    expect(screen.getByPlaceholderText('Zadejte heslo')).toBeTruthy();
    expect(screen.queryByPlaceholderText('123456')).toBeNull();
  });

  it('důvod, který stránka nezná, řekne slovy serveru', async () => {
    expect(await sendCode(json(401, { success: false, message: 'Něco nového.', code: 'novinka' }))).toContain(
      'Něco nového.'
    );
  });

  it('špatné heslo řekne česky a kód k němu pošle prázdný', async () => {
    const calls: { url: string; body: unknown }[] = [];
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input);
        if (url.includes('action=session'))
          return Promise.resolve(json(200, { installed: true, authenticated: false }));
        if (url.endsWith('action=login')) {
          calls.push({ url, body: JSON.parse(String(init?.body)) });
          const refused = { success: false, message: 'Invalid username or password.', code: 'bad_credentials' };
          return Promise.resolve(json(401, refused));
        }
        return Promise.resolve(json(200, {}));
      })
    );
    renderLogin();
    fireEvent.change(await screen.findByPlaceholderText('Např. admin'), { target: { value: 'nekdo' } });
    fireEvent.change(screen.getByPlaceholderText('Zadejte heslo'), { target: { value: 'spatne' } });
    fireEvent.click(screen.getByRole('button', { name: 'Přihlásit se' }));
    expect((await screen.findByRole('alert')).textContent).toBe('Nesprávné uživatelské jméno nebo heslo.');
    expect(calls.map((c) => c.body)).toEqual([{ username: 'nekdo', password: 'spatne', totp_code: '' }]);
  });

  it('„Přihlásit se jinak“ vrátí formulář se jménem a heslem', async () => {
    serveSession({ pending2fa: true });
    renderLogin();
    fireEvent.click(await screen.findByText('Přihlásit se jinak'));
    expect(screen.getByPlaceholderText('Zadejte heslo')).toBeTruthy();
  });

  it('kdo už přihlášený je, jde dál a formulář neuvidí', async () => {
    const went = watchLeaving('?next=/reports%3Fdays%3D7');
    let answer = (_: Response) => {};
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) =>
        String(input).includes('action=session')
          ? new Promise<Response>((resolve) => (answer = resolve))
          : Promise.resolve(json(200, {}))
      )
    );
    renderLogin();
    // Before the server says who is here, there is no form to fill in.
    expect(await screen.findByText('Načítám…')).toBeTruthy();
    expect(screen.queryByPlaceholderText('Zadejte heslo')).toBeNull();
    answer(json(200, { installed: true, authenticated: true, oauthProviders: ['github'] }));
    await waitFor(() => expect(went).toEqual(['/app/reports?days=7']));
    expect(screen.queryByPlaceholderText('Zadejte heslo')).toBeNull();
    expect(screen.getByRole('status').textContent).toBe('Načítám…');
  });

  it('kdo se mezitím přihlásil v jiné záložce, jde dál po návratu do téhle', async () => {
    const went = watchLeaving('?next=/reports');
    const session = { authenticated: false };
    serveSession(session);
    renderLogin();
    await screen.findByPlaceholderText('Zadejte heslo');
    serveSession({ authenticated: true });
    expect(went).toEqual([]);
    fireEvent(document, new Event('visibilitychange'));
    await waitFor(() => expect(went).toEqual(['/app/reports']));
  });

  it('návrat do záložky nechá rozepsaný formulář být, i když server mezitím čeká na kód', async () => {
    watchLeaving();
    serveSession({ authenticated: false });
    renderLogin();
    fireEvent.change(await screen.findByPlaceholderText('Zadejte heslo'), { target: { value: 'tajne' } });
    const calls = serveSession({ authenticated: false, pending2fa: true });
    fireEvent(document, new Event('visibilitychange'));
    await waitFor(() => expect(calls.length).toBe(1));
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect((screen.getByPlaceholderText('Zadejte heslo') as HTMLInputElement).value).toBe('tajne');
  });

  /** The first question fails, the next one gets the answer given. */
  async function askAgain(then: Record<string, unknown>) {
    let broken = true;
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        if (!String(input).includes('action=session')) return Promise.resolve(json(200, {}));
        return Promise.resolve(
          broken
            ? json(500, { error: 'session_failed', message: 'Databáze neodpovídá.' })
            : json(200, { installed: true, authenticated: false, ...then })
        );
      })
    );
    renderLogin();
    const alert = await screen.findByRole('alert');
    expect(alert.textContent).toContain('Stav serveru se nepodařilo zjistit (Databáze neodpovídá.).');
    expect(screen.getByPlaceholderText('Zadejte heslo')).toBeTruthy();
    // Nobody said which providers work here.
    expect(screen.queryByText(/^Přihlásit se přes/)).toBeNull();
    broken = false;
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
  }

  it('když se stav přihlášení nezjistí, řekne to a heslo jde zadat, nový pokus hlášku sundá', async () => {
    await askAgain({ oauthProviders: ['github'] });
    expect(await screen.findByText('Přihlásit se přes GitHub')).toBeTruthy();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.getByPlaceholderText('Zadejte heslo')).toBeTruthy();
  });

  it('a najde i přihlášení, které čeká na kód', async () => {
    await askAgain({ pending2fa: true });
    expect(await screen.findByText(/Přihlášení čeká na kód dvoufázového ověření/)).toBeTruthy();
  });

  it('tlačítka poskytovatelů nesou stránku, na kterou se má po přihlášení jít', async () => {
    window.history.pushState({}, '', '/app/setup?next=%2Fincidents%2F12%3Ftab%3Dkroky&ended=1');
    serveSession({ oauthProviders: ['github'] });
    renderLogin();
    const github = (await screen.findByText('Přihlásit se přes GitHub')).closest('a') as HTMLAnchorElement;
    expect(github.getAttribute('href')).toBe(
      '/status/api.php?action=oauth_start&provider=github&next=%2Fincidents%2F12%3Ftab%3Dkroky'
    );
  });

  it.each([
    'https://jinde.example/',
    '//jinde.example/',
    '/\\jinde.example/',
    '/x?to=https://jinde.example/',
    '/../status/admin.php?action=logout',
    '/%2e%2E/status/',
    '/x/.%2e#a',
    '/.\t./status/',
  ])('adresu mimo aplikaci nenesou (%s)', async (next) => {
    window.history.pushState({}, '', `/app/setup?next=${encodeURIComponent(next)}`);
    serveSession({ oauthProviders: ['github'] });
    renderLogin();
    const github = (await screen.findByText('Přihlásit se přes GitHub')).closest('a') as HTMLAnchorElement;
    expect(github.getAttribute('href')).toBe('/status/api.php?action=oauth_start&provider=github');
  });

  it('tečky, které z aplikace nevedou, nevadí', async () => {
    const next = '/x/v1.2/...?file=/../a';
    const went = watchLeaving(`?next=${encodeURIComponent(next)}`);
    serveSession({ authenticated: true });
    renderLogin();
    await waitFor(() => expect(went).toEqual([`/app${next}`]));
  });

  it('OAuth, které nepřihlásilo, řekne proč', async () => {
    window.history.pushState({}, '', '/app/setup?oauth_error=not_linked&provider=github');
    serveSession({ oauthProviders: ['github'] });
    renderLogin();
    expect((await screen.findByRole('alert')).textContent).toContain(
      'Tenhle účet GitHub není propojený s žádným uživatelem'
    );
  });
});
