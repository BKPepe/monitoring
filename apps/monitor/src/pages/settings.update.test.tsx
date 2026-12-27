// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import type { UpdateStatus } from '@/api/types';
import { LanguageProvider } from '@/context/language-context';
import { SettingsPage } from './settings';

/** The part of Settings about a new version: its switch and the way to it from the side panel. */
vi.mock('@/api/use-session', () => ({
  useSession: () => ({
    session: { authenticated: true, user: { id: 1, username: 'admin', role: 'admin' }, csrfToken: 't' },
    loading: false,
    isAdmin: true,
  }),
  useLogout: () => ({ logout: () => {}, pending: false, failed: false }),
}));

const json = (body: unknown) => ({ ok: true, status: 200, json: () => Promise.resolve(body) }) as Response;

const SWITCH = /Jednou denně se zeptat GitHubu/;
let server: Record<string, string>;
let locked: string[];
let running: string | null;
let saves: Record<string, string>[];
const scrolled = vi.fn();

beforeEach(() => {
  server = {};
  locked = [];
  running = 'v0.1.7-alpha';
  saves = [];
  vi.stubGlobal(
    'matchMedia',
    vi.fn(() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
  );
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
      if (url.includes('action=get_settings')) return Promise.resolve(json({ settings: server, envLocked: locked }));
      if (url.includes('action=update_status')) {
        const watched = running !== null && server.update_notice !== '0';
        const answer: UpdateStatus = {
          running,
          build: null,
          watched,
          newer: watched ? 'v0.1.8-alpha' : null,
          askedAt: null,
          answeredAt: null,
          problem: null,
        };
        return Promise.resolve(json(answer));
      }
      return Promise.resolve(json({}));
    })
  );
  // jsdom has no layout, so it has no scrolling either.
  Element.prototype.scrollIntoView = scrolled;
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  scrolled.mockReset();
  delete (Element.prototype as Partial<Element>).scrollIntoView;
});

function open(address: string) {
  const router = createMemoryRouter([{ path: '/settings', element: <SettingsPage /> }], { initialEntries: [address] });
  render(
    <LanguageProvider>
      <RouterProvider router={router} />
    </LanguageProvider>
  );
  return router;
}

const tab = (name: string) => fireEvent.click(screen.getByRole('button', { name }));

describe('Nastavení: nová verze', () => {
  it('přepínač je zapnutý, dokud ho někdo nevypne, a vypnutí platí hned po uložení', async () => {
    open('/settings');
    const on = await screen.findByRole<HTMLInputElement>('checkbox', { name: SWITCH });
    expect(on.checked).toBe(true);
    expect(screen.getByText('Vyšla verze v0.1.8-alpha')).toBeTruthy();

    fireEvent.click(on);
    fireEvent.click(screen.getByRole('button', { name: 'Uložit všechna nastavení' }));
    await screen.findByText('Na nová vydání se server neptá.');
    expect(saves).toEqual([{ update_notice: '0' }]);
    expect(screen.getByRole<HTMLInputElement>('checkbox', { name: SWITCH }).checked).toBe(false);
    expect(screen.queryByText('Vyšla verze v0.1.8-alpha')).toBeNull();
  });

  it('klíč z config.php je zamčený', async () => {
    locked = ['update_notice'];
    open('/settings');
    expect((await screen.findByRole<HTMLInputElement>('checkbox', { name: SWITCH })).disabled).toBe(true);
  });

  it('kopie ze zdrojového kódu ho nemá', async () => {
    running = null;
    open('/settings');
    await screen.findByText(/kopie nahraná ze zdrojového kódu/);
    expect(screen.queryByRole('checkbox', { name: SWITCH })).toBeNull();
  });

  it('odkaz z postranního panelu otevře první záložku a najede na tu část, další uložení už ne', async () => {
    const router = open('/settings');
    await screen.findByRole('checkbox', { name: SWITCH });
    expect(scrolled).not.toHaveBeenCalled();
    tab('Vzhled');
    expect(document.getElementById('update')).toBeNull();

    // The panel is short until its answer is in, so the page has to go there with it once more.
    const full: boolean[] = [];
    scrolled.mockImplementation(() => full.push(screen.queryByRole('checkbox', { name: SWITCH }) !== null));
    await act(() => router.navigate('/settings#update'));
    await screen.findByRole('checkbox', { name: SWITCH });
    await waitFor(() => expect(full.at(-1)).toBe(true));
    expect(scrolled.mock.contexts.at(-1)).toBe(document.getElementById('update'));

    // The address still ends with #update, and this is a visit to the tab, not to the notice.
    scrolled.mockReset();
    tab('Vzhled');
    tab('Obecné');
    await screen.findByRole('checkbox', { name: SWITCH });
    expect(scrolled).not.toHaveBeenCalled();

    // The same link again is a new visit.
    await act(() => router.navigate('/settings#update'));
    await waitFor(() => expect(scrolled).toHaveBeenCalled());
  });
});
