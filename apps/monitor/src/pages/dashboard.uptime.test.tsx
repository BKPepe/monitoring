// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { DashboardPage } from './dashboard';
// The page loads the panels on demand. Imported here, they are ready when it asks.
import './dashboard-panels';

/**
 * Five seconds of outage in 30 days: public_status sends 99.999 and the
 * "Uptime (30 dní)" tile printed it as toFixed(2), "100.00".
 */
const json = (body: unknown) => ({ ok: true, status: 200, json: () => Promise.resolve(body) }) as Response;

function api(input: RequestInfo | URL): Promise<Response> {
  const url = String(input);
  if (url.includes('action=session'))
    return Promise.resolve(json({ authenticated: true, user: { id: 1, username: 'admin', role: 'admin' } }));
  if (url.includes('action=monitors'))
    return Promise.resolve(
      json({ monitors: [{ id: 1, name: 'E-shop', type: 'web', status: 'up', target: 'https://example.test' }] })
    );
  if (url.includes('action=dashboard_layout')) return Promise.resolve(json({ catalog: [], tiles: [] }));
  if (url.includes('action=public_status'))
    return Promise.resolve(
      json({ totalMonitors: 1, downMonitors: 0, uptimePercent: 99.999, avgLatencyMs: 90, nodes: [] })
    );
  if (url.includes('action=daily_uptime')) return Promise.resolve(json({ series: {} }));
  return Promise.resolve(json({}));
}

beforeEach(() => {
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
    'ResizeObserver',
    class {
      observe() {}
      unobserve() {}
      disconnect() {}
    }
  );
  vi.stubGlobal('fetch', vi.fn(api));
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Dashboard: uptime za 30 dní s výpadkem', () => {
  it('99,999 % (pět sekund výpadku) ukáže 99,99, ne 100', async () => {
    render(
      <LanguageProvider>
        <MemoryRouter initialEntries={['/?view=panels']}>
          <DashboardPage />
        </MemoryRouter>
      </LanguageProvider>
    );

    const label = await screen.findByText('Uptime (30 dní)');
    const block = label.closest('[data-slot="stat-block"]') as HTMLElement;
    // The figure in the UI language (cs: decimal comma), the unit after it.
    await waitFor(() => expect(block.querySelector('p > span.figure')?.textContent).toBe('99,99 %'));
  });
});
