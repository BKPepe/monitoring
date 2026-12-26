// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { PublicMonitorCard, type PublicMonitor } from './monitor-card';

/**
 * A Discord server on the public page: how many people are online and how many
 * voice channels are in use. The server sends numbers only, so the card must
 * not wait for the member list it used to count (it held 15 names at most and
 * said "15" next to a badge with 37).
 */
const DISCORD: PublicMonitor = {
  id: 22,
  name: 'Discord komunita',
  type: 'discord',
  status: 'up',
  category: null,
  responseMs: 140,
  lastCheck: null,
  lastStatusChange: null,
  details: { presence_count: 37, voice_channels_used: 2 },
  assetId: null,
  cpu: null,
  ram: null,
  hdd: null,
};

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Veřejná karta: Discord', () => {
  it('ukáže počet lidí online a obsazené hlasové kanály', () => {
    vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
    vi.stubGlobal(
      'fetch',
      vi.fn(() =>
        Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ authenticated: false }) } as Response)
      )
    );
    render(
      <LanguageProvider>
        <MemoryRouter>
          <ul>
            <PublicMonitorCard now={0} monitor={DISCORD} uptime={[]} uptimePct={null} windows={null} />
          </ul>
        </MemoryRouter>
      </LanguageProvider>
    );
    expect(screen.getByText('37 online')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Rozbalit detail' }));
    expect(screen.getByText('Obsazené hlasové kanály').parentElement?.textContent).toContain('2');
  });
});
