// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { SettingsPage } from './settings';

/**
 * The session re-check on every focus of the tab hands out a new session
 * object, and the form reloaded from the server on each one: an SMTP
 * password fetched from a password manager in another window, and back on
 * the tab every unsaved edit was gone. Here every render gets a new object,
 * as every re-check did.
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

describe('Nastavení po návratu do okna', () => {
  it('neuložená úprava zůstane a nastavení se znovu nenačítá', async () => {
    const fetchMock = vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('action=get_settings'))
        return Promise.resolve({
          ok: true,
          status: 200,
          json: () => Promise.resolve({ settings: { site_title: 'Uloženo' }, envLocked: [] }),
        } as Response);
      return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({}) } as Response);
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
    const input = (await screen.findByDisplayValue('Uloženo')) as HTMLInputElement;
    fireEvent.change(input, { target: { value: 'Neuloženo' } });
    // Each change re-renders with a fresh session object; give a reload time to land.
    await new Promise((r) => setTimeout(r, 50));
    expect(input.value).toBe('Neuloženo');
    expect(fetchMock.mock.calls.filter(([u]) => String(u).includes('action=get_settings'))).toHaveLength(1);
  });
});
