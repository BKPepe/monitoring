// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { SettingsPage } from './settings';

/**
 * A server that failed sends a code for the app and a sentence for people. The
 * page showed the code, so a folder that cannot be made read
 * "upload_logo_failed" and the one useful sentence was lost.
 */
vi.mock('@/api/use-session', () => ({
  useSession: () => ({
    session: { authenticated: true, user: { id: 1, username: 'admin', role: 'admin' }, csrfToken: 't' },
    loading: false,
    isAdmin: true,
  }),
  useLogout: () => ({ logout: () => {}, pending: false, failed: false }),
}));

const json = (status: number, body: unknown) =>
  ({ ok: status < 400, status, json: () => Promise.resolve(body) }) as Response;

beforeEach(async () => {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('action=save_settings')) {
        return Promise.resolve(
          json(500, { error: 'save_settings_failed', message: 'Nastavení se nepodařilo uložit.' })
        );
      }
      if (url.includes('action=upload_logo')) {
        return Promise.resolve(
          json(500, {
            error: 'upload_logo_failed',
            message: 'Logo se nepodařilo uložit. Adresář uploads/ nejde vytvořit.',
          })
        );
      }
      if (url.includes('action=get_settings')) {
        return Promise.resolve(json(200, { settings: { site_title: 'Hlídač' }, envLocked: [] }));
      }
      return Promise.resolve(json(200, {}));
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
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Nastavení: nepovedené uložení řekne větu serveru, ne jeho kód', () => {
  it('uložení formuláře', async () => {
    fireEvent.change(screen.getByLabelText('Název stavové stránky'), { target: { value: 'Nový název' } });
    fireEvent.click(screen.getByRole('button', { name: 'Uložit všechna nastavení' }));
    expect(await screen.findByText('Nastavení se nepodařilo uložit.')).toBeTruthy();
    expect(document.body.textContent).not.toContain('save_settings_failed');
  });

  it('nahrání loga', async () => {
    fireEvent.click(screen.getByRole('button', { name: 'Vzhled' }));
    const file = document.querySelector('input[type="file"]') as HTMLInputElement;
    fireEvent.change(file, { target: { files: [new File(['x'], 'logo.png', { type: 'image/png' })] } });
    expect(await screen.findByText('Logo se nepodařilo uložit. Adresář uploads/ nejde vytvořit.')).toBeTruthy();
    expect(document.body.textContent).not.toContain('upload_logo_failed');
  });
});
