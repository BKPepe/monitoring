// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import type { ApiMonitor } from '@/api/app-api';
import type { ScoredHealth } from '@/lib/health';
import { DeviceCards } from './dashboard-devices';

/**
 * CORR-1: a device card's ring is the server's score. "—" means the server
 * had too little data, so it must never stand for "still loading", "the
 * request failed" or "paused".
 */
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const router = {
  id: 5,
  name: 'Router',
  type: 'openwrt',
  target: '',
  status: 'up',
  statusKey: 'up',
  category: 'Síť',
  lastCheck: '2026-09-27 06:00:00',
  lastStatusChange: null,
  responseMs: null,
  cpu: 12,
  ram: 40,
  hdd: null,
  details: {},
} as unknown as ApiMonitor;

const scored = (over: Partial<ScoredHealth>): ScoredHealth =>
  ({
    score: 91,
    grade: 'good',
    formulaVersion: 1,
    measuredWeight: 60,
    measuredComponents: 4,
    components: [],
    deductions: [],
    ...over,
  }) as ScoredHealth;

function renderCards(health: Map<number, ScoredHealth> | null, healthLoading = false, device = router) {
  // The cards fetch a CPU trace each; it never answers here.
  vi.stubGlobal(
    'fetch',
    vi.fn(() => new Promise(() => {}))
  );
  return render(
    <MemoryRouter>
      <LanguageProvider>
        <DeviceCards devices={[device]} health={health} healthLoading={healthLoading} />
      </LanguageProvider>
    </MemoryRouter>
  );
}

describe('Routery a servery: hodnoty z posledního hlášení', () => {
  const reported = (over: Partial<ApiMonitor>) =>
    ({ ...router, details: { temperature: 54, wifi_clients_count: 7, uptime: 3 * 86400 }, ...over }) as ApiMonitor;
  const shown = () => screen.getByRole('listitem').textContent ?? '';

  it('router, který hlásí, ukazuje teplotu, klienty a uptime', () => {
    renderCards(null, false, reported({ agentSilent: false, reportOld: false }));
    expect(shown()).toContain('54');
    expect(shown()).toContain('Wi-Fi klienti7');
    expect(shown()).toContain('Uptime zařízení');
  });

  it.each([
    ['server to řekne', { cpu: null, ram: null, reportOld: true, agentSilent: true }],
    ['hlídání mlčení je vypnuté', { cpu: null, ram: null, reportOld: true, agentSilent: null }],
    ['starší server zná jen mlčení', { cpu: null, ram: null, agentSilent: true }],
  ])('ztichlý router je neukazuje jako současné: %s', (_case, over) => {
    renderCards(null, false, reported({ status: 'down', statusKey: 'down', ...over }));
    expect(shown()).not.toContain('54');
    expect(shown()).toContain('Wi-Fi klienti—');
    expect(shown()).not.toContain('Uptime zařízení');
  });
});

describe('Routery a servery: průběh CPU', () => {
  const FAILED = 'Průběh se nepodařilo načíst.';
  const FEW = 'Málo dat na průběh';
  it.each([
    ['server odmítne', () => Promise.resolve({ ok: false, status: 500, json: () => Promise.resolve({}) }), FAILED],
    ['síť spadne', () => Promise.reject(new Error('offline')), FAILED],
    ['odpověď nemá průběh', () => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({}) }), FAILED],
    [
      'nic se nenaměřilo',
      () => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ points: [] }) }),
      FEW,
    ],
  ])('%s: karta to řekne, a dokud odpověď nepřišla, netvrdí nic', async (_case, answer, words) => {
    let arrive = () => {};
    const wait = new Promise<void>((resolve) => (arrive = resolve));
    vi.stubGlobal(
      'fetch',
      vi.fn(() => wait.then(answer))
    );
    render(
      <MemoryRouter>
        <LanguageProvider>
          <DeviceCards devices={[router]} health={null} />
        </LanguageProvider>
      </MemoryRouter>
    );
    expect(screen.queryByText(FEW)).toBeNull();
    expect(screen.queryByText(FAILED)).toBeNull();
    arrive();
    expect(await screen.findByText(words)).toBeTruthy();
    expect(screen.queryByText(words === FEW ? FAILED : FEW)).toBeNull();
  });

  it('nový klíč se zeptá znovu a zařízení, které neodpoví, si průběh nechá', async () => {
    let ok = true;
    const nowS = Math.floor(Date.now() / 1000);
    const points = [3, 2, 1, 0].map((i) => [nowS - i * 60, 20 + i]);
    const fetchMock = vi.fn(() =>
      Promise.resolve({ ok, status: ok ? 200 : 500, json: () => Promise.resolve({ points }) } as Response)
    );
    vi.stubGlobal('fetch', fetchMock);
    const at = (refreshKey: number) => (
      <MemoryRouter>
        <LanguageProvider>
          <DeviceCards devices={[router]} health={null} refreshKey={refreshKey} />
        </LanguageProvider>
      </MemoryRouter>
    );
    const { container, rerender } = render(at(0));
    await waitFor(() => expect(container.querySelector('polyline')).toBeTruthy());

    ok = false;
    rerender(at(1));
    expect(fetchMock).toHaveBeenCalledTimes(2);
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
    expect(container.querySelector('polyline')).toBeTruthy();
    expect(screen.queryByText(FAILED)).toBeNull();
  });
});

describe('Routery a servery: prstenec zdraví (CORR-1)', () => {
  it('při načítání je místo prstence zástupný tvar, ne „—“', () => {
    const { container } = renderCards(null, true);
    expect(screen.queryByRole('img', { name: /Zdraví: Router/ })).toBeNull();
    expect(container.querySelector('[data-slot="skeleton"], .animate-pulse')).toBeTruthy();
  });

  it('po chybě dotazu karta prstenec nekreslí vůbec', () => {
    renderCards(null, false);
    expect(screen.queryByRole('img', { name: /Zdraví: Router/ })).toBeNull();
    expect(screen.queryByText(/nedostatek dat/)).toBeNull();
  });

  it('pozastavený monitor nemá prstenec', () => {
    renderCards(new Map([[5, scored({ paused: true, score: null, grade: null })]]));
    expect(screen.queryByRole('img', { name: /Zdraví: Router/ })).toBeNull();
  });

  it('skóre ze serveru se vykreslí, „—“ jen když ho server nespočítal', () => {
    renderCards(new Map([[5, scored({})]]));
    expect(screen.getByRole('img', { name: /Zdraví: Router/ }).textContent).toContain('91');
    cleanup();
    renderCards(new Map([[5, scored({ score: null, grade: null })]]));
    expect(screen.getByRole('img', { name: /Zdraví: Router/ }).getAttribute('aria-label')).toContain('nedostatek dat');
  });
});
