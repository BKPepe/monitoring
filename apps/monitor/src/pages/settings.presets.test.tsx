// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { SettingsPage } from './settings';

/**
 * The preset panel lives inside the Settings form. Its buttons had no type,
 * so "Nový preset" submitted the form: every setting was saved and the
 * preset dialog never opened.
 */
vi.mock('@/api/use-session', () => ({
  useSession: () => ({
    session: { authenticated: true, user: { id: 1, username: 'admin', role: 'admin' }, csrfToken: 't' },
    loading: false,
    isAdmin: true,
  }),
  useLogout: () => ({ logout: () => {}, pending: false, failed: false }),
}));

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Presety v Nastavení', () => {
  it('Nový preset otevře dialog a nastavení neuloží', async () => {
    const fetchMock = vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      const body = url.includes('action=get_settings')
        ? { settings: { site_title: 'Web' }, envLocked: [] }
        : url.includes('action=presets')
          ? { presets: [], catalog: {} }
          : {};
      return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) } as Response);
    });
    vi.stubGlobal('fetch', fetchMock);
    vi.stubGlobal(
      'matchMedia',
      vi.fn(() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
    );
    render(
      <LanguageProvider>
        <MemoryRouter>
          <SettingsPage />
        </MemoryRouter>
      </LanguageProvider>
    );
    await screen.findByDisplayValue('Web');
    fireEvent.click(screen.getByRole('button', { name: /Presety/ }));
    fireEvent.click(await screen.findByRole('button', { name: /Nový preset/ }));
    expect(await screen.findByRole('dialog')).toBeTruthy();
    expect(fetchMock.mock.calls.filter(([u]) => String(u).includes('action=save_settings'))).toHaveLength(0);
  });
});
