// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import type { Finding, FindingsResponse } from '@/api/types';
import { FindingsList } from './findings-list';

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const finding = (key: string, monitorId: number, source: Finding['source'], extra: Partial<Finding> = {}): Finding => ({
  key,
  source,
  kind: 'k',
  severity: 'warning',
  monitorId,
  monitorName: `Server ${monitorId}`,
  monitorType: 'vps',
  title: `Nález ${key}`,
  detail: null,
  action: null,
  since: null,
  ...extra,
});

const answer = (extra: Partial<FindingsResponse>): FindingsResponse => ({
  findings: [],
  total: 0,
  offset: 0,
  counts: { critical: 0, warning: 0, info: 0 },
  devices: [],
  monitorsChecked: 0,
  muted: [],
  canMute: false,
  sourceErrors: [],
  insightsCachedAt: null,
  generatedAt: '2026-09-23T10:00:00+02:00',
  ...extra,
});

const serve = (body: unknown, status = 200) =>
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => ({ ok: status < 400, status, json: async () => body }) as Response)
  );

const renderList = (ui: React.ReactElement) =>
  render(
    <LanguageProvider>
      <MemoryRouter>{ui}</MemoryRouter>
    </LanguageProvider>
  );

describe('FindingsList (C-12)', () => {
  it('„top“ ukáže jen to, co zná jen server, nejvýš limit, a odkaz na všechna zjištění', async () => {
    serve(
      answer({
        total: 8,
        findings: [
          finding('stav', 1, 'status', { severity: 'critical' }),
          finding('disk', 1, 'tip', { severity: 'critical' }),
          finding('doména', 2, 'domain', { severity: 'critical' }),
          finding('zátěž', 1, 'metric'),
          finding('cíl', 2, 'check', { kind: 'unreachable' }),
          finding('restart', 3, 'check', { kind: 'service_restart_broken' }),
          finding('trend', 3, 'insight'),
          finding('rada', 4, 'router'),
        ],
      })
    );
    renderList(<FindingsList density="top" limit={4} />);
    expect(await screen.findByText('Nález disk')).toBeTruthy();
    expect(screen.getAllByText(/^Nález/).map((el) => el.textContent)).toEqual([
      'Nález disk',
      'Nález doména',
      'Nález restart',
      'Nález trend',
    ]);
    expect(screen.getByRole('link', { name: 'Všechna upozornění (8) →' }).getAttribute('href')).toBe('/insights');
  });

  it('nový klíč se zeptá znovu a starý seznam zůstane, dokud nepřijde nový', async () => {
    serve(answer({ total: 1, findings: [finding('a', 1, 'insight')] }));
    const at = (refreshKey: number) => (
      <LanguageProvider>
        <MemoryRouter>
          <FindingsList density="top" refreshKey={refreshKey} />
        </MemoryRouter>
      </LanguageProvider>
    );
    const { rerender } = render(at(0));
    await screen.findByText('Nález a');
    serve(answer({ total: 1, findings: [finding('b', 1, 'insight')] }));
    rerender(at(1));
    expect(screen.getByText('Nález a')).toBeTruthy();
    expect(await screen.findByText('Nález b')).toBeTruthy();
    expect(screen.queryByText('Nález a')).toBeNull();
  });

  it('„top“ bez nálezu nezabírá místo', async () => {
    serve(answer({}));
    const { container } = renderList(<FindingsList density="top" />);
    await waitFor(() => expect(vi.mocked(fetch)).toHaveBeenCalled());
    expect(container.textContent).toBe('');
  });

  it('chyba serveru je hlasitá, nikdy „nic k řešení“', async () => {
    serve({ error: 'findings_unavailable' }, 500);
    renderList(<FindingsList density="all" />);
    expect(await screen.findByText(/Zjištění se nepodařilo načíst/)).toBeTruthy();
    expect(screen.queryByText(/Nic k řešení/)).toBeNull();
  });

  it('když sběr dat stojí, neříká „nic k řešení“ ani kolik zařízení je bez nálezu', async () => {
    serve(answer({ monitorsChecked: 5, collectionFresh: false }));
    renderList(<FindingsList density="all" />);
    expect(await screen.findByText('Sběr dat neběží, stav služeb nelze ověřit.')).toBeTruthy();
    expect(screen.queryByText(/Nic k řešení|bez nálezů/)).toBeNull();
  });

  it('selhaný zdroj pojmenuje, i když seznam jinak přišel', async () => {
    serve(
      answer({ sourceErrors: [{ source: 'router', monitorId: null, error: 'router_recommendations_unavailable' }] })
    );
    renderList(<FindingsList density="all" />);
    expect(await screen.findByText(/Seznam není úplný: doporučení pro routery/)).toBeTruthy();
  });

  it('selhané tipy pojmenuje jako tipy, ne jako stav zařízení (CR-9b)', async () => {
    serve(answer({ sourceErrors: [{ source: 'tip', monitorId: 7, error: 'tips_unavailable' }] }));
    renderList(<FindingsList density="all" />);
    expect(await screen.findByText(/Seznam není úplný: tipy ze znalostní báze/)).toBeTruthy();
    expect(screen.queryByText(/stav zařízení/)).toBeNull();
  });

  it('selhaný zdroj a žádné zjištění: žádné „nic k řešení“ vedle „seznam není úplný“ (CR-12)', async () => {
    serve(
      answer({
        findings: [],
        total: 0,
        sourceErrors: [{ source: 'router', monitorId: null, error: 'router_recommendations_unavailable' }],
      })
    );
    renderList(<FindingsList density="device" monitorId={7} />);
    expect(await screen.findByText(/Seznam není úplný/)).toBeTruthy();
    expect(screen.queryByText(/Nic k řešení/)).toBeNull();
  });

  it('co stránka vynechá, protože to říká jinde, není „nic k řešení“', async () => {
    serve(answer({ total: 1, findings: [finding('dole', 7, 'status', { severity: 'critical' })] }));
    const { container } = renderList(<FindingsList density="device" monitorId={7} sources={['metric', 'insight']} />);
    await waitFor(() => expect(container.textContent).toBe(''));
    expect(vi.mocked(fetch)).toHaveBeenCalled();
  });

  it('i vedle vynechaného nálezu řekne, že seznam není úplný', async () => {
    serve(
      answer({
        total: 1,
        findings: [finding('dole', 7, 'status', { severity: 'critical' })],
        sourceErrors: [{ source: 'insight', monitorId: 7, error: 'insights_unavailable' }],
      })
    );
    renderList(<FindingsList density="device" monitorId={7} sources={['metric', 'insight']} />);
    expect(await screen.findByText(/Seznam není úplný: trendy a odchylky/)).toBeTruthy();
    expect(screen.queryByText(/Nic k řešení/)).toBeNull();
  });

  it('zařízení bez jediného nálezu řekne, že není co řešit', async () => {
    serve(answer({}));
    renderList(<FindingsList density="device" monitorId={7} sources={['metric', 'insight']} />);
    expect(await screen.findByText('Nic k řešení - žádné zjištění.')).toBeTruthy();
  });

  it('„all“ seskupí podle zařízení, ztlumit jde jen doporučení routeru a zbytek zařízení shrne jednou větou', async () => {
    const rec = { key: 'wifi_noise', command: 'opkg install iw' } as Finding['rec'];
    serve(
      answer({
        canMute: true,
        monitorsChecked: 9,
        findings: [finding('r', 7, 'router', { rec, action: 'Přesuňte kanál' }), finding('m', 8, 'metric')],
        devices: [
          {
            monitorId: 7,
            monitorName: 'Server 7',
            monitorType: 'openwrt',
            worst: 'warning',
            critical: 0,
            warning: 1,
            info: 0,
            total: 1,
          },
          {
            monitorId: 8,
            monitorName: 'Server 8',
            monitorType: 'vps',
            worst: 'warning',
            critical: 0,
            warning: 1,
            info: 0,
            total: 1,
          },
        ],
      })
    );
    renderList(<FindingsList density="all" />);
    expect(await screen.findByRole('region', { name: 'Server 7' })).toBeTruthy();
    expect(screen.getAllByRole('button', { name: /Ztlumit/ })).toHaveLength(1);
    expect(screen.getByText('opkg install iw')).toBeTruthy();
    expect(screen.getByText('Ostatní zařízení bez nálezů (7)')).toBeTruthy();
  });
});
