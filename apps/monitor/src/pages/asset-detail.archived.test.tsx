// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';

// jsdom has no canvas 2D context and the real chart throws inside setOption.
vi.mock('@/components/charts/metric-chart', () => ({ MetricChart: () => <div data-testid="chart" /> }));
vi.mock('@/api/use-session', async (original) => {
  const real = await original<typeof import('@/api/use-session')>();
  return { ...real, useSession: () => ({ ...real.useSession(), isAdmin: true }) };
});

import { AssetDetailPage } from './asset-detail';

/**
 * Nobody checks an archived monitor. It keeps the state it had on the day it
 * was put away, and its page repeated that state as the present one: "Online"
 * beside "Archivováno", "Výpadek trvá 40 d", a verdict, tips and a live Discord.
 */
const json = (body: unknown) =>
  ({
    ok: true,
    status: 200,
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  }) as Response;

const base = {
  id: 9,
  assetId: 4,
  name: 'Vyřazené',
  target: 'stary.example.test',
  category: 'Servery',
  lastCheck: '2026-11-20T10:00:00+01:00',
  lastStatusChange: '2026-11-18T08:00:00+01:00',
  archivedAt: '2026-11-20T10:01:00+01:00',
  sinceStatusChangeSeconds: 3_456_000,
  responseMs: 900,
  latencyThresholdMs: 250,
  cpu: 97,
  ram: 40,
  hdd: 99,
  agentLastSeen: null,
  maintenance: true,
  canStartServer: true,
  os: null,
};
const heard = { agentLastSeen: 1_795_000_000 };

/** By type: what it is like, and what stands on its third tab. */
const TYPES: [string, object, { tab: string | null; says: string[]; hides: string[] }][] = [
  [
    'web',
    {
      details: { ssl_days_remaining: 60, cert_state: 'name', cert_host: 'jine.example.test', ssl_issuer: 'Vydavatel' },
    },
    { tab: 'Web a certifikát', says: ['Neověřuje se', 'Vyda'], hides: ['Platný', 'jiné jméno'] },
  ],
  ['port', { details: {} }, { tab: null, says: [], hides: [] }],
  [
    'discord',
    { details: { name: 'Parta', presence_count: 42 } },
    { tab: 'Discord server', says: ['Poslední známé údaje, nejpozději z'], hides: ['Živý stav'] },
  ],
  [
    'minecraft',
    { details: { players_online: 3, players_max: 32 } },
    { tab: 'Minecraft server', says: ['Poslední známé údaje, nejpozději z'], hides: [] },
  ],
  [
    'teamspeak',
    { details: { clients_online: 12, clients_max: 32 } },
    { tab: 'TeamSpeak server', says: ['Poslední známé údaje, nejpozději z'], hides: [] },
  ],
  [
    'heartbeat',
    { details: {} },
    {
      tab: 'Heartbeat',
      says: ['Poslední signál'],
      hides: ['Úloha ohlásila selhání', 'Neozvala se', 'curl', 'Nový token'],
    },
  ],
  [
    'vps',
    { ...heard, details: { filesystems: [{ mount: '/', device: '/dev/sda1', used_pct: 50 }], ports: [22] } },
    { tab: 'Úložiště', says: ['/dev/sda1'], hides: [] },
  ],
  [
    'openwrt',
    { ...heard, details: { agent_type: 'openwrt', wan_up: true, storage_disks: [] } },
    { tab: 'Úložiště', says: [], hides: [] },
  ],
];

let monitor: Record<string, unknown>;
let asked: string[];

const answers: Record<string, () => unknown> = {
  events: () => ({ events: [{ id: 1, time: '20.11.2026 10:00', rawStatus: 'up', responseTime: 212, errorMsg: '' }] }),
  // An older server still judges it.
  monitor_insights: () => ({
    summary: 'Vyřazené běží bez potíží.',
    statusSentence: 'Vyřazené běží bez potíží.',
    advice: 'Zapněte server.',
    tips: [{ severity: 'critical', text: 'Dochází místo na disku.' }],
    health: { score: 40, grade: 'poor', components: [], deductions: [{ kind: 'status_down', points: 60 }] },
    timeline: [
      { type: 'status_changed_down', description: 'Přestal odpovídat', at: '2026-11-18 08:00:00', relative: 'x' },
    ],
  }),
  uptime_windows: () => ({
    windows: { 9: { d1: null, d7: 81.25, d30: 97.5, d90: 99.1, since: null } },
    windowStart: {},
  }),
  check_stages: () => ({ stages: { service: { clients_online: 12 } }, checkedAt: '2026-11-20 10:00:00' }),
  heartbeat_info: () => ({
    monitorId: 9,
    name: 'Vyřazené',
    token: 't',
    url: 'https://example.test/status/heartbeat.php?token=t',
    intervalSecs: 3600,
    graceSecs: 300,
    lastSignalAt: '2026-11-20 02:00',
    lastResult: 'fail',
    lastMessage: 'Disk je plný',
    state: 'down',
    stateReason: 'Neozvala se včas.',
    ageSecs: 1,
  }),
  router_recommendations: () => ({
    monitorId: 9,
    applicable: true,
    reason: null,
    items: [{ key: 'x', severity: 'critical', title: 'Aktualizujte agenta', area: 'storage' }],
    muted: [],
  }),
};

beforeEach(() => {
  asked = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = new URL(String(input), 'https://example.test');
      const action = url.searchParams.get('action') ?? '';
      asked.push(url.search);
      if (action === 'monitors') {
        return Promise.resolve(json({ monitors: url.searchParams.get('archived') === '1' ? [monitor] : [] }));
      }
      return Promise.resolve(json(answers[action]?.() ?? {}));
    })
  );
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
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

async function show() {
  const { container } = render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter initialEntries={['/infrastructure/9']}>
          <Routes>
            <Route path="/infrastructure/:id" element={<AssetDetailPage />} />
          </Routes>
        </MemoryRouter>
      </TooltipProvider>
    </LanguageProvider>
  );
  await screen.findByText('Dostupnost', undefined, { timeout: 5000 });
  return () => container.textContent ?? '';
}

describe.each(['up', 'down'])('Archivovaný monitor uložený jako „%s“', (status) => {
  it.each(TYPES)('%s: stránka neříká, jak na tom je teď', async (type, more, third) => {
    monitor = { ...base, ...more, type, status };
    const text = await show();

    // Its one state is that it is put away. What else has one says that it is an old one.
    const pills = [...document.querySelectorAll('[data-slot="pill"]')].map((pill) => pill.textContent ?? '');
    expect(pills.filter((words) => !words.startsWith('Naposledy: '))).toEqual(['Archivováno']);
    for (const words of [
      'Online nepřetržitě',
      'Výpadek trvá',
      'Souhrn stavu',
      'běží bez potíží',
      'Zapněte server.',
      'Dochází místo na disku.',
      'Co ubírá body',
      'Skóre zdraví',
      'Údržba',
      'Zapnutí serveru',
      'Aktualizujte agenta',
      'Nalezené služby a porty',
      'Nejvytíženější procesy',
      '97 %',
      'limit 250 ms',
    ]) {
      expect(text(), words).not.toContain(words);
    }
    const actions = asked.map((search) => new URLSearchParams(search).get('action'));
    for (const action of ['router_recommendations', 'server_power', 'findings']) {
      expect(actions, action).not.toContain(action);
    }

    // The time of the last report, which is nothing to warn about here.
    const heard = screen.getByText(/Poslední hlášení, není to živý stav/).closest('p') as HTMLElement;
    expect(heard.className).not.toContain('text-warning');
    expect(heard.querySelector('svg')).toBeNull();

    // Its history is what the page is for.
    expect(text()).toContain('Poslední kontrola');
    expect(text()).toContain('81,25 %');
    expect(asked).toContain('?action=uptime_windows&monitor_id=9');
    expect(asked.some((search) => /metric_series_batch.*30d/.test(search))).toBe(true);

    // No agent will bring them any more.
    expect(screen.queryByRole('tab', { name: 'Procesy' })).toBeNull();
    const tab = screen.queryByRole('tab', { name: third.tab ?? /Úložiště|certifikát|server|Heartbeat/ });
    expect(tab === null).toBe(third.tab === null);
    if (tab === null) return;
    fireEvent.mouseDown(tab);
    await waitFor(() => expect(tab.getAttribute('aria-selected')).toBe('true'));
    for (const words of third.says) await waitFor(() => expect(text()).toContain(words));
    for (const words of third.hides) expect(text(), words).not.toContain(words);
  });
});

it.each([
  [{}, 'Certifikát zatím nebyl načten'],
  [{ ssl_days_remaining: -5, cert_state: 'expired', ssl_issuer: 'Vydavatel' }, 'Neověřuje se'],
  [{ ssl_days_remaining: 3, ssl_issuer: 'Vydavatel' }, 'Neověřuje se'],
])('Certifikát archivovaného webu s údaji %j: „%s“', async (details, words) => {
  monitor = { ...base, type: 'web', status: 'up', details };
  const text = await show();
  fireEvent.mouseDown(screen.getByRole('tab', { name: 'Web a certifikát' }));
  const line = await screen.findByText(words);
  expect(line.className).not.toMatch(/text-(up|warning|down)/);
  for (const other of ['při příštím HTTPS testu', 'vypršel', 'vyprší']) expect(text(), other).not.toContain(other);
});

it('Co bylo známo naposledy, má čas výpadku, a když do archivu šel běžící, čas archivace', async () => {
  monitor = { ...base, type: 'minecraft', status: 'down', details: { players_online: 3 } };
  await show();
  fireEvent.mouseDown(screen.getByRole('tab', { name: 'Minecraft server' }));
  expect((await screen.findByRole('note')).textContent).toContain('18. 11. 2026');
  cleanup();
  monitor = { ...monitor, status: 'up' };
  await show();
  fireEvent.mouseDown(screen.getByRole('tab', { name: 'Minecraft server' }));
  expect((await screen.findByRole('note')).textContent).toContain('20. 11. 2026');
});
