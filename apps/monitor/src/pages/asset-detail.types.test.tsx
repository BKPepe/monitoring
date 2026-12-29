// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';

// Same ECharts stub as asset-detail.router.test.tsx: jsdom has no canvas 2D
// context and the real chart throws inside setOption.
vi.mock('@/components/charts/metric-chart', () => ({
  MetricChart: () => <div data-testid="chart" />,
}));

import { AssetDetailPage } from './asset-detail';

/**
 * The overview built ONE page for every monitor type: five hero tiles, a
 * chart frame and a process card, whatever the monitor was. On the owner's
 * screenshot of an `agent_service` four of the five tiles read "—", the chart
 * frame announced an empty database and the process card said no agent is
 * connected - about a service that runs under one.
 *
 * lib/monitor-type.ts decides what a type can ever report; this file proves
 * the page follows it, per type, through the real component.
 */
const jsonResponse = (body: unknown) =>
  ({
    ok: true,
    status: 200,
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  }) as Response;

const base = {
  id: 9,
  status: 'up',
  category: 'Servery',
  assetId: 4,
  assetName: 'vps-prague-01',
  lastCheck: '2026-09-21T00:16:08Z',
  lastStatusChange: '2026-08-12T00:16:08Z',
  responseMs: null,
  cpu: null,
  ram: null,
  hdd: null,
  uptimeSeconds: 3_456_000,
  agentLastSeen: null,
  os: null,
  details: {},
};

/** The parent agent, with mariadbd in both of its rankings. */
const parent = {
  ...base,
  id: 4,
  name: 'vps-prague-01',
  type: 'vps',
  target: 'vps-prague-01',
  os: 'Debian 13',
  cpu: 34,
  ram: 63,
  hdd: 71,
  details: {
    top_cpu_processes: [{ name: 'mariadbd', cpu: 18.4 }],
    top_ram_processes: [{ name: 'mariadbd', ram_mb: 3120.5 }],
  },
};

/** What the API says of a service on that server. */
const onParent = { server: { id: 4, name: 'vps-prague-01', type: 'vps', state: 'up', since: null, heardAt: null } };
const service = { ...base, ...onParent, name: 'mariadb', type: 'agent_service', target: 'mariadbd' };
const web = { ...base, id: 9, name: 'E-shop', type: 'web', target: 'https://shop.example.test', responseMs: 316 };
const heartbeat = { ...base, id: 9, name: 'Noční záloha DB', type: 'heartbeat', target: 'backup-nightly' };

function api(url: string, monitors: unknown[]): Response {
  if (url.includes('action=monitors')) return jsonResponse({ monitors });
  if (url.includes('action=router_recommendations'))
    return jsonResponse({ monitorId: 9, applicable: false, reason: 'not_a_router', items: [], muted: [] });
  // api.php always sends `series` (an empty map encodes as []); a body without
  // it is a broken answer and the charts now say so instead of "no data".
  if (url.includes('action=metric_series_batch')) return jsonResponse({ series: [] });
  return jsonResponse({});
}

function renderDetail() {
  return render(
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
}

describe('asset detail per monitor type', () => {
  beforeEach(() => {
    vi.stubGlobal(
      'matchMedia',
      vi.fn((query: string) => ({
        matches: false,
        media: query,
        addEventListener: () => {},
        removeEventListener: () => {},
        addListener: () => {},
        removeListener: () => {},
        dispatchEvent: () => false,
        onchange: null,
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
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  const stubFetch = (monitors: unknown[]) =>
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => Promise.resolve(api(String(input), monitors)))
    );

  it.each([
    ['up', '12 / 32 uživatelů'],
    ['down', '—'],
    ['maintenance', '—'],
  ])('TeamSpeak ve stavu %s: počet lidí jen dokud server odpovídá', async (status, expected) => {
    const teamspeak = { ...base, name: 'TeamSpeak', type: 'teamspeak', target: 'ts.example.test', status };
    stubFetch([{ ...teamspeak, details: { clients_online: 12, clients_max: 32 } }]);
    renderDetail();
    const label = await screen.findByText('Připojení klienti TS3');
    expect(label.closest('[data-slot="stat-block"]')?.textContent).toContain(expected);
  });

  it('names the address with its port, and the category only when somebody chose one', async () => {
    const ssh = { ...base, name: 'SSH', type: 'port', target: 'example.test', port: 22 };
    for (const category of [null, 'Ostatní', 'Doma']) {
      stubFetch([{ ...ssh, category }]);
      renderDetail();
      const own = category === 'Doma' ? 'Doma' : 'Ostatní';
      expect(await screen.findByText(`example.test:22 · ${own}`)).toBeTruthy();
      expect(screen.getAllByText(own)).toHaveLength(1);
      cleanup();
    }
  });

  it('leaves out the tiles an agent_service can never fill', async () => {
    stubFetch([service, parent]);
    renderDetail();
    // Time since the last status change, named for what it is (honest-21).
    expect(await screen.findByText('Online nepřetržitě')).toBeTruthy();
    // bk_apply_agent_service_result() logs response_time NULL on every row,
    // and a watched process has no filesystem of its own.
    expect(screen.queryByText('Odezva')).toBeNull();
    expect(screen.queryByText('Využití disku')).toBeNull();
  });

  it('fills its CPU and memory from the parent agent, in megabytes', async () => {
    stubFetch([service, parent]);
    renderDetail();
    // The dashboard has read the process rankings all along; the detail page
    // showed two dashes next to them.
    // Czech number format (C-5): a decimal comma, and whole megabytes grouped.
    expect(await screen.findByText('18,4 %')).toBeTruthy();
    expect(screen.getByText(/^3\s121 MB$/)).toBeTruthy();
  });

  it('sends the reader to the parent server for the process list', async () => {
    stubFetch([service, parent]);
    renderDetail();
    expect(await screen.findByText('Procesy sbírá agent na serveru, pod kterým tato služba běží.')).toBeTruthy();
    expect(screen.queryByText('Zatím není připojen agent pro výpis procesů.')).toBeNull();
    const link = screen.getByText('Otevřít vps-prague-01');
    expect(link.getAttribute('href')).toBe('/infrastructure/4');
  });

  it('shows the processes of the agent on the machine of a game server, with the time of its report', async () => {
    // The hosting checked the server a minute ago, the agent has been silent
    // for two days: "a minute ago" stood over its processes.
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(2026, 8, 23, 12, 0));
    const ago = (mins: number) => new Date(Date.now() - mins * 60_000).toISOString();
    const voice = {
      ...parent,
      id: 9,
      name: 'Hlasový server',
      type: 'teamspeak',
      lastCheck: ago(1),
      agentLastSeen: Math.floor(Date.parse(ago(2 * 1440)) / 1000),
    };
    stubFetch([voice]);
    renderDetail();
    expect((await screen.findByText(/^Data z posledního hlášení/)).textContent).toContain('Před 2 dny');
    expect((await screen.findAllByText('mariadbd')).length).toBeGreaterThan(0);
    cleanup();
    stubFetch([{ ...voice, agentLastSeen: null, details: {} }]);
    renderDetail();
    expect((await screen.findByText(/^Data z posledního hlášení/)).textContent).toContain('Před 1 min');
    expect(screen.queryByText('Nejvytíženější procesy')).toBeNull();
  });

  it('finds the parent of a watched process among the monitors of a game server', async () => {
    const voice = { ...parent, type: 'teamspeak', agentLastSeen: 1_790_000_000 };
    stubFetch([service, { ...web, id: 3 }, voice]);
    renderDetail();
    expect((await screen.findByText('Otevřít vps-prague-01')).getAttribute('href')).toBe('/infrastructure/4');
    expect(screen.getByText('18,4 %')).toBeTruthy();
  });

  it('says the type keeps no history instead of announcing an empty database', async () => {
    stubFetch([service, parent]);
    renderDetail();
    expect(
      await screen.findByText('Tento typ monitoru neukládá časové řady - sleduje se jen dostupnost.')
    ).toBeTruthy();
    expect(screen.queryByText('Data pro tento monitor nejsou v databázi k dispozici')).toBeNull();
  });

  it.each([
    ['ok', 60, 'Platný (vyprší za 60 dní)', 'text-up'],
    ['name', 60, 'Je vystavený na jiné jméno (www.shop.example.test)', 'text-warning'],
    ['off', 60, 'Neověřuje se', 'text-foreground'],
    ['ok', 0, 'Vyprší do 24 hodin', 'text-warning'],
    ['expired', -1, 'SSL certifikát vypršel!', 'text-down'],
  ])('a website whose certificate is "%s" with %i days left reads „%s“', async (state, days, words, colour) => {
    const details = { ssl_days_remaining: days, cert_state: state, cert_host: 'www.shop.example.test' };
    stubFetch([{ ...web, details }]);
    renderDetail();
    fireEvent.mouseDown(await screen.findByRole('tab', { name: 'Web a certifikát' }));
    const line = await screen.findByText(words);
    expect(line.className).toContain(colour);
  });

  const disks = { filesystems: [{ mount: '/', device: '/dev/sda1', fstype: 'ext4', used_pct: 50 }] };
  it.each([
    ['web', {}, 'Web a certifikát'],
    ['port', {}, null],
    ['dns', {}, null],
    ['agent_service', {}, null],
    ['teamspeak', {}, 'TeamSpeak server'],
    ['minecraft', {}, 'Minecraft server'],
    ['discord', {}, 'Discord server'],
    ['heartbeat', {}, 'Heartbeat'],
    // Nothing has come from its agent, or nothing about its disks.
    ['vps', {}, null],
    ['vps', { top_cpu_processes: [], smart: 'N/A (Nebyly detekovány fyzické disky)' }, null],
    ['vps', disks, 'Úložiště'],
    ['vps', { smart: 'OK' }, 'Úložiště'],
    ['openwrt', { storage_disks: null }, 'Úložiště'],
    // An agent on the machine behind it. A game server keeps the name of its card.
    ['port', disks, 'Úložiště'],
    ['teamspeak', disks, 'TeamSpeak server'],
  ])('a %s with %j has the third tab „%s“', async (type, details, expected) => {
    stubFetch([{ ...base, name: 'Něco', type, target: 'x.example.test', details }]);
    renderDetail();
    const names = (await screen.findAllByRole('tab')).map((tab) => (tab.textContent ?? '').replace(/\d+$/, ''));
    expect(names.filter((name) => !['Přehled', 'Procesy', 'Síť', 'Události'].includes(name))).toEqual(
      expected === null ? [] : [expected]
    );
    expect(names.includes('Procesy')).toBe(type === 'vps' || type === 'openwrt');
  });

  it.each([
    [{}, false],
    [{ cpanel_stats: { cpu: { formatted: '3 %' } } }, true],
    // Set up and failing: the tab is where it says so.
    [{ cpanel_stats_error: { error: 'HTTP 403' } }, true],
  ])('a website with %j from its hosting has the tab of processes: %s', async (details, expected) => {
    stubFetch([{ ...web, details }]);
    renderDetail();
    expect(await screen.findByRole('tab', { name: 'Web a certifikát' })).toBeTruthy();
    expect(screen.queryByRole('tab', { name: 'Procesy' }) !== null).toBe(expected);
  });

  it('what the hosting uses has Czech names and a decimal comma', async () => {
    const figures = {
      disk: { used: 1.45 * 1024 ** 3, limit: 50 * 1024 ** 3, formatted: '1.45 GB / 50 GB' },
      bandwidth: { used: 12.5 * 1024 ** 3, limit: -1, formatted: '12.5 GB / Bez limitu' },
      processes: { used: 3, limit: 100, formatted: '3 / 100' },
      database: null,
      postgresql: null,
    };
    stubFetch([{ ...web, details: { cpanel_stats: figures } }]);
    renderDetail();
    fireEvent.mouseDown(await screen.findByRole('tab', { name: 'Procesy' }));
    const shown = (await screen.findByText('1,45 GB / 50 GB')).parentElement!.parentElement!;
    expect(Array.from(shown.children, (card) => Array.from(card.children, (el) => el.textContent))).toEqual([
      ['Disk', '1,45 GB / 50 GB'],
      ['Přenos', '12,5 GB / bez limitu'],
      ['Procesy', '3 / 100'],
      ['MySQL', '—'],
      ['PostgreSQL', '—'],
    ]);
  });

  it.each([
    [undefined, 'down'],
    [98, 'warning'],
  ])('colours a disk full to 92 %% by the limit of its monitor (%s): %s', async (hdd, colour) => {
    const fill = (name: string) => /bg-(warning|down)/.exec(screen.getByRole('meter', { name }).innerHTML)?.[1] ?? null;
    const full = { mount: '/srv', device: '/dev/sda1', fstype: 'ext4', used_pct: 92 };
    const details = {
      filesystems: [full, { ...full, mount: '/mnt/nas', device: 'nas:/data', fstype: 'nfs' }],
      storage_disks: [{ name: 'sda', partitions: [{ ...full, name: 'sda1' }] }],
    };
    stubFetch([{ ...parent, id: 9, effectiveThresholds: { hdd }, details }]);
    renderDetail();
    // In the overview, then the disk and what is mounted from elsewhere on its own tab.
    await screen.findByRole('meter', { name: 'Zaplnění' });
    expect(fill('Zaplnění')).toBe(colour);
    fireEvent.mouseDown(screen.getByRole('tab', { name: 'Úložiště' }));
    await screen.findByText('/mnt/nas');
    expect([fill('/srv'), fill('/mnt/nas')]).toEqual([colour, colour]);
  });

  it('asks for the speed of the line only where a router`s agent measures it', async () => {
    const open = async (details: object) => {
      stubFetch([{ ...parent, id: 9, details: { ...details, ...disks } }]);
      renderDetail();
      fireEvent.mouseDown(await screen.findByRole('tab', { name: 'Úložiště' }));
      await screen.findByText('/dev/sda1 · ext4');
      const asked = vi.mocked(fetch).mock.calls.some(([url]) => String(url).includes('action=speedtest_history'));
      cleanup();
      return asked;
    };
    expect(await open({})).toBe(false);
    expect(await open({ agent_type: 'openwrt' })).toBe(true);
  });

  it('a website over plain http has no certificate, and one nobody has asked yet does not know', async () => {
    const open = async (details: object) => {
      stubFetch([{ ...web, details }]);
      renderDetail();
      fireEvent.mouseDown(await screen.findByRole('tab', { name: 'Web a certifikát' }));
    };
    await open({ scheme: 'HTTP', ssl_days_remaining: null });
    expect(await screen.findByText('Web odpovídá po nešifrovaném HTTP, certifikát proto nemá.')).toBeTruthy();
    cleanup();
    await open({});
    expect(await screen.findByText('Certifikát zatím nebyl načten')).toBeTruthy();
    expect(screen.queryByText('Web odpovídá po nešifrovaném HTTP, certifikát proto nemá.')).toBeNull();
  });

  it('shows the disk verdict a server sends in one line', async () => {
    const open = async (details: object) => {
      stubFetch([{ ...parent, id: 9, details: { ...details, ...disks } }]);
      renderDetail();
      fireEvent.mouseDown(await screen.findByRole('tab', { name: 'Úložiště' }));
      return screen.findByText('/dev/sda1 · ext4');
    };
    await open({ smart: 'WARNING (Disk /dev/sdb selhal v SMART)' });
    expect(screen.getByText('WARNING (Disk /dev/sdb selhal v SMART)').className).toContain('text-down');
    expect(screen.queryByText(/smartmontools/)).toBeNull();
    cleanup();
    await open({ smart: 'N/A (smartctl chybí)' });
    expect(screen.getByText(/smartmontools/)).toBeTruthy();
    cleanup();
    // A router lists its disks one by one.
    await open({ smart: 'OK', storage_disks: [] });
    expect(screen.queryByText('Zdraví disků (SMART)')).toBeNull();
  });

  it.each(['discord', 'minecraft'])('a %s nobody has checked yet has no last known state', async (type) => {
    const open = async (lastCheck: string | null, details: object | null = null) => {
      stubFetch([{ ...base, name: 'Herní', type, target: 'x', status: 'unknown', lastCheck, details }]);
      renderDetail();
      fireEvent.mouseDown(await screen.findByRole('tab', { name: / server$/ }));
      const panel = await screen.findByRole('tabpanel');
      return panel.textContent;
    };
    expect(await open(null)).toBe('Zatím neproběhla žádná kontrola.');
    cleanup();
    expect(await open(base.lastCheck, { presence_count: 4, players_online: 4 })).toContain('Poslední známé údaje');
    cleanup();
    // Checked, and it has not answered once.
    expect(await open(base.lastCheck)).not.toContain('Poslední známé údaje');
  });

  it('looks for ports only where an agent does', async () => {
    stubFetch([web]);
    renderDetail();
    expect(await screen.findByText('Posledních 5 měření')).toBeTruthy();
    expect(screen.queryByText('Nalezené služby a porty')).toBeNull();
    cleanup();
    stubFetch([{ ...parent, id: 9 }]);
    renderDetail();
    expect(await screen.findByText('Nalezené služby a porty')).toBeTruthy();
  });

  it('lists everything that costs points when it says how many there are', async () => {
    const deductions = Array.from({ length: 7 }, (_, i) => ({ kind: `k${i}`, label: `Důvod ${i}`, points: 7 - i }));
    const health = { score: 72, grade: 'fair', components: [], deductions };
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) =>
        Promise.resolve(
          String(input).includes('action=monitor_insights')
            ? jsonResponse({ summary: 'Běží.', tips: [], timeline: [], health })
            : api(String(input), [{ ...parent, id: 9 }])
        )
      )
    );
    renderDetail();
    expect(await screen.findByText('Co ubírá body: 7 · Důvod 0')).toBeTruthy();
    expect(within(screen.getByRole('list', { name: 'Co ubírá body' })).getAllByRole('listitem')).toHaveLength(7);
  });

  it('prints a human type instead of the stored enum', async () => {
    stubFetch([service, parent]);
    renderDetail();
    const row = (await screen.findByText('Typ protokolu')).parentElement as HTMLElement;
    expect(row.textContent).toContain('Služba pod agentem');
    expect(screen.queryByText(/AGENT_SERVICE/)).toBeNull();
    // Said once (clutter-17): the "Typ: …" chip in the summary repeated this row.
    expect(screen.queryByText(/^Typ: /)).toBeNull();
    // `os` merely echoed the type in the parameter list.
    expect(screen.queryByText('Operační systém')).toBeNull();
  });

  it('leaves out the response of a server, which nobody measures', async () => {
    stubFetch([{ ...parent, id: 9, latencyThresholdMs: 250 }]);
    renderDetail();
    expect(await screen.findByText('Online nepřetržitě')).toBeTruthy();
    expect(screen.queryByText('Odezva')).toBeNull();
    expect(screen.queryByText('limit 250 ms')).toBeNull();
  });

  it('draws no limit into the history of a web that became a server', async () => {
    const points = Array.from({ length: 6 }, (_, i) => [1_789_000_000 + i * 600, 40 + i]);
    const show = (type: string) => {
      vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL) =>
          Promise.resolve(
            String(input).includes('action=metric_series_batch')
              ? jsonResponse({ series: { response_time: { label: 'Odezva', unit: 'ms', points } } })
              : api(String(input), [{ ...parent, id: 9, type, latencyThresholdMs: 250 }])
          )
        )
      );
      renderDetail();
      return screen.findByText('poslední měření', {}, { timeout: 3000 });
    };
    expect(await show('vps')).toBeTruthy();
    expect(screen.queryByText('limit 250 ms')).toBeNull();
    cleanup();
    void show('web').catch(() => undefined);
    expect(await screen.findByText('limit 250 ms', {}, { timeout: 3000 })).toBeTruthy();
  });

  it('gives a web monitor its latency and none of a machine', async () => {
    stubFetch([web]);
    renderDetail();
    expect((await screen.findAllByText('316 ms')).length).toBeGreaterThan(0);
    for (const label of ['Využití CPU', 'Využití RAM', 'Využití disku']) {
      expect(screen.queryByText(label), label).toBeNull();
    }
    // A web check DOES store a latency history, so an empty answer is news.
    expect(await screen.findByText('Data pro tento monitor nejsou v databázi k dispozici')).toBeTruthy();
  });

  it('titles a check skipped for maintenance as maintenance, with no latency', async () => {
    // cron logs a row every minute of a maintenance window. It fell through to
    // "Kontrola proběhla v pořádku" and, with response_time stored as 0, read
    // "0 ms" - a passed, lightning-fast check that never ran.
    const events = [
      {
        id: 2,
        time: '29.10.2026 10:01',
        rawStatus: 'maintenance',
        isDown: false,
        isRecovery: false,
        errorMsg: 'Plánovaná údržba',
        responseTime: null,
        location: null,
        type: 'WEB',
      },
      {
        id: 1,
        time: '29.10.2026 10:00',
        rawStatus: 'up',
        isDown: false,
        isRecovery: false,
        errorMsg: '',
        responseTime: 212,
        location: null,
        type: 'WEB',
      },
    ];
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        const url = String(input);
        return Promise.resolve(
          url.includes('action=events') ? jsonResponse({ events, statusChange: null }) : api(url, [web])
        );
      })
    );
    renderDetail();
    const panel = await screen.findByRole('region', { name: 'Posledních 5 měření' });
    const rows = await within(panel).findAllByRole('listitem');
    expect(rows).toHaveLength(2);
    expect(rows[0].textContent).toContain('Údržba');
    expect(rows[0].textContent).toContain('—');
    expect(rows[0].textContent).not.toContain('Kontrola proběhla v pořádku');
    expect(rows[1].textContent).toContain('Kontrola proběhla v pořádku');
  });

  it('leaves a heartbeat without a single measurement tile or an empty chart frame', async () => {
    stubFetch([heartbeat]);
    renderDetail();
    // Awaited first: the charts settle last, and the absence below would pass
    // while the skeleton is still on screen.
    expect(
      await screen.findByText('Tento typ monitoru neukládá časové řady - sleduje se jen dostupnost.')
    ).toBeTruthy();
    expect(screen.getByText('Online nepřetržitě')).toBeTruthy();
    for (const label of ['Odezva', 'Využití CPU', 'Využití RAM', 'Využití disku']) {
      expect(screen.queryByText(label), label).toBeNull();
    }
    expect(screen.queryByText('Data pro tento monitor nejsou v databázi k dispozici')).toBeNull();
    // Nobody collects processes for a job that reports itself - no card at all.
    expect(screen.queryByText('Nejvytíženější procesy')).toBeNull();
  });

  it('never cuts a date in half in the parameter list', async () => {
    // The label counts from now: pinned, or it reads "Před 2 měsíci" once the
    // fixture's status change is two months old and the match below fails.
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(2026, 8, 23, 12, 0));
    stubFetch([service, parent]);
    renderDetail();
    // "Před 1 měsícem (12. 8. 2026 0:27:52)" was clipped to "(12. 8. 2026 0:…"
    // by a `truncate` span in a narrow column. Seconds gone, wrapping allowed.
    const row = await screen.findByText(/Před 1 měsícem \(12\. 8\. 2026 \d{2}:\d{2}\)$/);
    expect(row.className).not.toContain('truncate');
  });
});
