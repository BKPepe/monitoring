// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import type { ApiMonitor } from '@/api/app-api';
import { LanguageProvider } from '@/context/language-context';
import { MonitorsPanel } from './monitor-table';

function monitor(id: number, name: string, extra: Partial<ApiMonitor>): ApiMonitor {
  return {
    id,
    name,
    type: 'web',
    target: 'https://example.test',
    status: 'up',
    category: null,
    assetId: id,
    assetName: name,
    lastCheck: null,
    lastStatusChange: null,
    responseMs: null,
    cpu: null,
    ram: null,
    hdd: null,
    uptimeSeconds: null,
    agentLastSeen: null,
    hostname: null,
    os: null,
    ...extra,
  };
}

const SERVER = monitor(1, 'web01', {
  type: 'vps',
  target: '',
  isServer: true,
  details: { top_cpu_processes: [{ name: 'nginx', cpu: 3, ram_mb: 45.6 }], top_ram_processes: [] },
});
const NGINX = monitor(2, 'Portál', {
  type: 'agent_service',
  target: 'nginx',
  server: { id: 1, name: 'web01', type: 'vps', state: 'up', since: null, heardAt: null },
});

function renderPanel(monitors: ApiMonitor[]) {
  const counts = { up: 0, warning: 0, down: 0, paused: 0, maintenance: 0, unknown: 0 };
  for (const m of monitors) counts[m.status] += 1;
  return render(
    <LanguageProvider>
      <MemoryRouter>
        <MonitorsPanel monitors={monitors} counts={counts} loading={false} error={null} refreshKey={0} />
      </MemoryRouter>
    </LanguageProvider>
  );
}

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  vi.stubGlobal(
    'fetch',
    vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({}) }))
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Tabulka monitorů', () => {
  const tabs = () => screen.getAllByRole('tab').map((tab) => tab.textContent);
  const rows = () => within(screen.getByRole('table')).getAllByRole('row').slice(1);

  it('monitor v údržbě má záložku, takže počty dají dohromady všechny', () => {
    renderPanel([SERVER, monitor(3, 'E-shop', { status: 'maintenance' })]);
    expect(tabs()).toEqual(['Vše (2)', 'Online (1)', 'Varování (0)', 'Výpadek (0)', 'Pozastaveno (0)', 'Údržba (1)']);
    fireEvent.mouseDown(screen.getByRole('tab', { name: 'Údržba (1)' }));
    expect(rows().map((row) => within(row).getByRole('link').textContent)).toEqual(['E-shop']);
    cleanup();

    renderPanel([SERVER]);
    expect(tabs()).not.toContain('Údržba (0)');
  });

  it('procesor a paměť služby zůstanou, i když hledání schová její server', () => {
    renderPanel([SERVER, NGINX]);
    fireEvent.change(screen.getByLabelText('Hledat monitory…'), { target: { value: 'nginx' } });
    expect(rows()).toHaveLength(1);
    expect(rows()[0]!.textContent).toContain('45,6 MB');
    // The card of the same service on a phone.
    expect(screen.getAllByRole('link', { name: /Portál/ })[0]!.textContent).toContain('45,6 MB');
  });

  it.each(['portal', 'NGINX', 'agent_serv'])('hledá podle jména bez háčků, adresy i typu: %s', (value) => {
    renderPanel([SERVER, NGINX]);
    fireEvent.change(screen.getByLabelText('Hledat monitory…'), { target: { value } });
    expect(rows().map((row) => within(row).getByRole('link').textContent)).toEqual(['Portál']);
  });

  it('pod jménem je typ s adresou i portem, a bez adresy jen typ', () => {
    renderPanel([SERVER, NGINX, monitor(4, 'SSH', { type: 'port', target: 'example.test', port: 22 })]);
    const table = within(screen.getByRole('table'));
    expect(
      ['vps', 'agent_service · nginx', 'port · example.test:22'].map((s) => table.queryAllByText(s).length)
    ).toEqual([1, 1, 1]);
  });
});
