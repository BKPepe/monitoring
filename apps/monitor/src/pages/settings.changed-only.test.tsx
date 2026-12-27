// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { SettingsPage } from './settings';

/**
 * A save sends only what somebody changed on this page. It used to send every
 * key the page had loaded, so a tab open since yesterday took back what another
 * administrator had set in the meantime, without a word.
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

/** What the server holds. A save is merged into it, as save_settings does. */
let server: Record<string, string>;
let saves: Record<string, string>[];

async function openSettings(settings: Record<string, string>) {
  server = { ...settings };
  saves = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.includes('action=save_settings')) {
        const sent = JSON.parse(String(init?.body)).settings as Record<string, string>;
        saves.push(sent);
        server = { ...server, ...sent };
        return Promise.resolve(json({ success: true }));
      }
      if (url.includes('action=upload_logo')) {
        // A new object: the page holds the one it was given.
        server = { ...server, custom_logo_url: '/status/uploads/new.png' };
        return Promise.resolve(json({ success: true, url: '/status/uploads/new.png' }));
      }
      if (url.includes('action=get_settings')) return Promise.resolve(json({ settings: server, envLocked: [] }));
      return Promise.resolve(json({}));
    })
  );
  render(
    <LanguageProvider>
      <MemoryRouter>
        <SettingsPage />
      </MemoryRouter>
    </LanguageProvider>
  );
  await screen.findByRole('button', { name: 'Uložit všechna nastavení' });
}

// The button says "Uloženo!" for a while after a save.
const BUTTON = { name: /^(Uložit všechna nastavení|Uloženo!)$/ };

async function save() {
  const before = saves.length;
  fireEvent.click(screen.getByRole('button', BUTTON));
  await waitFor(() => expect(saves.length).toBe(before + 1));
  // The form comes back with what the server holds now.
  await screen.findByRole('button', BUTTON);
  return saves[before];
}

beforeEach(() => {
  vi.stubGlobal(
    'matchMedia',
    vi.fn(() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Nastavení: uloží se jen to, co se na stránce změnilo', () => {
  it('starší záložka nevrátí, co mezitím změnil někdo jiný', async () => {
    await openSettings({
      site_title: 'Stará stránka',
      quiet_hours_enabled: '0',
      alert_grouping: '1',
      smtp_pass: '••••••abcd',
      cron_key: 'vcera',
    });
    // Another administrator, on another device.
    server = { ...server, quiet_hours_enabled: '1', alert_grouping: '0', cron_key: 'dnes' };

    fireEvent.change(screen.getByLabelText('Název stavové stránky'), { target: { value: 'Nová stránka' } });
    expect(await save()).toEqual({ site_title: 'Nová stránka' });
    expect(server).toEqual({
      site_title: 'Nová stránka',
      quiet_hours_enabled: '1',
      alert_grouping: '0',
      smtp_pass: '••••••abcd',
      cron_key: 'dnes',
    });
  });

  it('vymazané pole se pošle prázdné a po uložení se už znovu neposílá', async () => {
    await openSettings({ site_title: 'Stránka', cron_location: 'Praha' });
    fireEvent.change(screen.getByLabelText('Lokace hlavního serveru'), { target: { value: '' } });
    expect(await save()).toEqual({ cron_location: '' });
    expect(await save()).toEqual({});
  });

  it('nahrané logo už server má, další uložení ho neposílá', async () => {
    await openSettings({ site_title: 'Stránka', custom_logo_url: '' });
    fireEvent.click(screen.getByRole('button', { name: 'Vzhled' }));
    const file = document.querySelector('input[type="file"]') as HTMLInputElement;
    fireEvent.change(file, { target: { files: [new File(['x'], 'logo.png', { type: 'image/png' })] } });
    await waitFor(() => expect(screen.getByDisplayValue('/status/uploads/new.png')).toBeTruthy());
    expect(await save()).toEqual({});
  });
});
