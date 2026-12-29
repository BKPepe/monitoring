// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { SettingsPage } from './settings';

/**
 * The command for cron was in the installer's last step alone. Whoever left it
 * for later never saw it again, while Settings had only an address of their
 * own making, without the folder the monitoring may be in.
 */
vi.mock('@/api/use-session', () => ({
  useSession: () => ({
    session: { authenticated: true, user: { id: 1, username: 'admin', role: 'admin' }, csrfToken: 't' },
    loading: false,
    isAdmin: true,
  }),
  useLogout: () => ({ logout: () => {}, pending: false, failed: false }),
}));

const json = (body: unknown) => ({ ok: true, status: 200, json: () => Promise.resolve(body) }) as Response;
const COMMAND = '/usr/bin/php -q /home/x/hlidac/status/cron.php >/dev/null 2>&1';
let server: Record<string, string>;
let user: string | null;
const scrolled = vi.fn();

beforeEach(() => {
  server = { site_url: 'https://jinde.example.test', cron_key: 'stary' };
  user = 'www-data';
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.includes('action=save_settings')) {
        server = { ...server, ...JSON.parse(String(init?.body)).settings };
        return Promise.resolve(json({ success: true }));
      }
      if (url.includes('action=get_settings')) return Promise.resolve(json({ settings: server, envLocked: [] }));
      if (url.includes('action=install_cron')) {
        return Promise.resolve(
          json({
            schedule: '* * * * *',
            command: COMMAND,
            crontabLine: `* * * * * ${COMMAND}`,
            phpBinaryFound: true,
            urlPath: `/hlidac/status/cron.php?key=${server.cron_key}`,
            user,
          })
        );
      }
      return Promise.resolve(json({}));
    })
  );
  Element.prototype.scrollIntoView = scrolled;
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  scrolled.mockReset();
  delete (Element.prototype as Partial<Element>).scrollIntoView;
});

describe('Nastavení: spouštění kontrol', () => {
  it('ukáže příkaz pro cron i po instalaci a odkaz z pruhu k němu dojede', async () => {
    render(
      <LanguageProvider>
        <MemoryRouter initialEntries={['/settings#cron']}>
          <SettingsPage />
        </MemoryRouter>
      </LanguageProvider>
    );
    expect(await screen.findByText(COMMAND)).toBeTruthy();
    expect(scrolled.mock.contexts.map((el) => (el as Element).id)).toEqual(['cron']);
  });

  // Only the user of the website can read config.php, and the output of the line goes nowhere.
  it.each([
    [
      'jméno zná',
      'www-data',
      /^Patří do crontabu uživatele www-data, pod kterým běží web \(sudo crontab -u www-data -e\)/,
    ],
    ['jméno nezná', null, /^Patří do crontabu uživatele, pod kterým běží web\./],
  ])('u řádku pro crontab řekne, komu patří: %s', async (_label, who, text) => {
    user = who;
    render(
      <LanguageProvider>
        <MemoryRouter>
          <SettingsPage />
        </MemoryRouter>
      </LanguageProvider>
    );
    fireEvent.click(await screen.findByRole('tab', { name: 'crontab -e' }));
    expect(screen.getByText(text)).toBeTruthy();
    fireEvent.click(screen.getByRole('tab', { name: 'Příkaz' }));
    expect(screen.queryByText(text)).toBeNull();
  });

  it('adresa je jedna, i s podsložkou, a po uložení nového klíče platí ta nová', async () => {
    const { container } = render(
      <LanguageProvider>
        <MemoryRouter>
          <SettingsPage />
        </MemoryRouter>
      </LanguageProvider>
    );
    fireEvent.click(await screen.findByRole('tab', { name: 'Adresa' }));
    expect(screen.getByText(`${window.location.origin}/hlidac/status/cron.php?key=stary`)).toBeTruthy();
    expect(container.textContent?.match(/cron\.php\?key=/g)).toHaveLength(1);

    fireEvent.change(screen.getByLabelText(/Bezpečnostní klíč cronu/), { target: { value: 'novy' } });
    fireEvent.click(screen.getByRole('button', { name: /Uložit/ }));
    await waitFor(() => expect(server.cron_key).toBe('novy'));
    fireEvent.click(await screen.findByRole('tab', { name: 'Adresa' }));
    expect(screen.getByText(`${window.location.origin}/hlidac/status/cron.php?key=novy`)).toBeTruthy();
  });
});
