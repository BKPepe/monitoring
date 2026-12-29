// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { PublicStatusPage } from './public-status';

/**
 * W2-5: the public page says each fact once. The headline names the one
 * service that is down, an open incident stays on the page however many
 * resolved ones are newer, the failed checks of the outage it covers leave
 * the event list, a custom page shows only its own incidents and events, and
 * the day sentences come in the page language. usePublicStatus caches
 * answers at module level, so every test moves the clock on.
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const monitor = (id: number, name: string, status: string) => ({
  id,
  name,
  type: 'web',
  status,
  category: 'Weby',
  responseMs: 120,
  lastCheck: '2026-09-23T10:00:00+02:00',
  lastStatusChange: null,
  details: null,
  assetId: id,
  cpu: null,
  ram: null,
  hdd: null,
});

const event = (
  id: number,
  monitorId: number,
  monitorName: string,
  minute: number,
  opts: { isDown?: boolean; outageEnd?: string | null; errorMsg?: string } = {}
) => {
  const isDown = opts.isDown ?? true;
  const hhmm = `09:${String(minute).padStart(2, '0')}`;
  return {
    id,
    time: `23.09.2026 ${hhmm}:00`,
    timeIso: `2026-09-23T${hhmm}:00+02:00`,
    monitorId,
    monitorName,
    isDown,
    rawStatus: isDown ? 'down' : 'warning',
    errorMsg: opts.errorMsg ?? 'Služba neodpovídá',
    location: null,
    type: 'WEB',
    responseTime: null,
    outageEnd: opts.outageEnd ?? null,
    outageDurationSec: opts.outageEnd ? 300 : null,
  };
};

const incident = (
  id: number,
  title: string,
  status: string,
  monitorId: number | null,
  extra: Record<string, unknown> = {}
) => ({
  id,
  title,
  status,
  impact: 'major',
  monitorId,
  createdAt: '23.09.2026 09:00:12',
  resolvedAt: status === 'resolved' ? '23.09.2026 09:30:00' : null,
  durationSecs: status === 'resolved' ? 1800 : null,
  // What the lifecycle writes into every incident it opens.
  updates: [update('Automaticky detekován výpadek.', { automatic: true })],
  postmortem: null,
  ...extra,
});

function update(
  message: string,
  extra: { automatic?: boolean; status?: string; at?: string; messageEn?: string | null } = {}
) {
  return { status: 'investigating', message, automatic: false, at: '23.09.2026 09:20:00', ...extra };
}

function answering(
  monitors: unknown[],
  extra: {
    incidents?: unknown[];
    announcements?: unknown[];
    events?: unknown[];
    page?: { monitorIds: number[]; showIncidents?: boolean };
  } = {}
) {
  const urls: string[] = [];
  const api = (url: string): Response => {
    urls.push(url);
    if (url.includes('action=monitors')) return json({ monitors, collectionFresh: true });
    if (url.includes('action=public_status'))
      return json({
        status: (monitors as { status: string }[]).some((m) => m.status === 'down') ? 'down' : 'healthy',
        totalMonitors: monitors.length,
        downMonitors: (monitors as { status: string }[]).filter((m) => m.status === 'down').length,
        uptimePercent: 99.9,
        avgLatencyMs: 100,
        nodes: [],
      });
    if (url.includes('action=status_page'))
      return json({
        title: 'Herní servery',
        monitorIds: extra.page?.monitorIds ?? [],
        ...(extra.page?.showIncidents === false && {
          displayOptions: {
            showRegions: true,
            showEvents: true,
            showIncidents: false,
            showUptime: true,
            detailLevel: 'full',
          },
        }),
      });
    if (url.includes('action=regions')) return json({ regions: [] });
    if (url.includes('action=events')) return json({ events: extra.events ?? [] });
    // The API orders by id DESC, newest first.
    if (url.includes('action=incidents'))
      return json({ incidents: [], manualIncidents: extra.incidents ?? [], announcements: extra.announcements });
    if (url.includes('action=daily_uptime'))
      return json({
        series: {
          1: [{ date: '22. 9.', day: '2026-09-22', status: 'partial', uptimePct: 100, avgMs: 110, coveragePct: 58 }],
        },
      });
    if (url.includes('action=uptime_windows')) return json({ windows: {} });
    if (url.includes('action=ui_config')) return json({ siteTitle: '', customNavLinks: [] });
    return json({});
  };
  return { api, urls };
}

let clock = Date.UTC(2026, 8, 25, 8, 0, 0);
beforeEach(() => {
  clock += 60 * 60_000;
  vi.spyOn(Date, 'now').mockImplementation(() => clock);
  vi.stubGlobal('__APP_VERSION__', '0.0.0-test');
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  vi.stubGlobal(
    'matchMedia',
    vi.fn(() => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }))
  );
});
afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

function renderPage(stub: ReturnType<typeof answering>, path = '/public') {
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => stub.api(String(input)))
  );
  return render(
    <LanguageProvider>
      <MemoryRouter initialEntries={[path]}>
        <PublicStatusPage />
      </MemoryRouter>
    </LanguageProvider>
  );
}

const before = (a: Node, b: Node) => (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;

describe('Veřejná stránka: každý fakt jednou (W2-5)', () => {
  describe('„řešíme“ jen když incident někdo převzal nebo k němu něco napsal', () => {
    const taken = { acknowledgedAt: '23.09.2026 09:15:00' };
    /** E-shop is down, Wiki too when an incident of its own is given. */
    const show = async (incidents: unknown[], headline: string) => {
      const wiki = (incidents as { monitorId: number }[]).some((i) => i.monitorId === 2) ? 'down' : 'up';
      renderPage(answering([monitor(1, 'E-shop', 'down'), monitor(2, 'Wiki', wiki)], { incidents }));
      expect(await screen.findByText(headline)).toBeTruthy();
      // The list comes with the incidents, so from here on both are on the page.
      await screen.findByRole('region', { name: 'Služby' });
    };

    it('výpadek si incident otevře sám, to ještě nikdo nic neřeší', async () => {
      await show([incident(3, 'Výpadek: E-shop', 'investigating', 1)], 'E-shop mimo provoz');
      expect(screen.queryByText(/řešíme/i)).toBeNull();
      expect(screen.queryByText(/Automaticky detekován/)).toBeNull();
    });

    it('převzatý incident: v nadpisu i odkdy', async () => {
      await show([incident(3, 'Výpadek: E-shop', 'investigating', 1, taken)], 'E-shop mimo provoz – řešíme');
      expect(screen.getByText('Řešíme to od 23. 9. 9:15.')).toBeTruthy();
    });

    it('napsaná zpráva: v nadpisu i její text', async () => {
      const written = { updates: [update('Vyměňujeme disk.', { status: 'identified' })] };
      await show([incident(3, 'Výpadek: E-shop', 'identified', 1, written)], 'E-shop mimo provoz – řešíme');
      expect(screen.getByText('Příčina nalezena:').parentElement?.textContent).toContain('Vyměňujeme disk.');
    });

    it('server neřekl, kdo zprávu napsal: stránka z ní nic neslibuje', async () => {
      const unknown = { updates: [{ status: 'investigating', message: 'Neznámý původ', at: '23.09.2026 09:20:00' }] };
      await show([incident(3, 'Výpadek: E-shop', 'investigating', 1, unknown)], 'E-shop mimo provoz');
      expect(screen.queryByText(/Neznámý původ/)).toBeNull();
    });

    it('dvě služby mimo provoz: slib platí, až když někdo převzal obě', async () => {
      const both = (wiki = {}) => [
        incident(4, 'Výpadek: Wiki', 'investigating', 2, wiki),
        incident(3, 'Výpadek: E-shop', 'open', 1, taken),
      ];
      await show(both(), '2 služby mimo provoz');
      cleanup();
      clock += 60 * 60_000;
      await show(both(taken), '2 služby mimo provoz – řešíme');
    });
  });

  it('poslední zpráva je celá, starší až po rozkliknutí, automatické věty nikde', async () => {
    renderPage(
      answering([monitor(1, 'E-shop', 'down'), monitor(2, 'Wiki', 'up')], {
        incidents: [
          incident(3, 'Výpadek: E-shop', 'monitoring', 1, {
            updates: [
              update('Automaticky detekován výpadek.', { automatic: true }),
              update('Hledáme příčinu.', { at: '23.09.2026 09:10:00' }),
              update('Incident převzat.', { automatic: true }),
              update('Disk je vyměněný.', { status: 'monitoring', at: '23.09.2026 10:40:00' }),
            ],
          }),
        ],
      })
    );
    const last = await screen.findByText('Sledujeme:');
    expect(last.parentElement?.textContent).toBe('Sledujeme: Disk je vyměněný. 23. 9. 10:40');
    expect(last.closest('details')).toBeNull();
    const earlier = screen.getByText('Předchozí zprávy (1)').closest('details') as HTMLDetailsElement;
    expect(earlier.open).toBe(false);
    expect(within(earlier).getByText('Vyšetřuje se:').parentElement?.textContent).toContain('Hledáme příčinu.');
    expect(screen.queryByText(/Automaticky detekován|Incident převzat/)).toBeNull();
  });

  it('hotovou větu čte anglický návštěvník anglicky, vlastní slova tak, jak byla napsaná', async () => {
    const past = incident(2, 'Výpadek: Wiki', 'resolved', 2, {
      updates: [
        update('Vyřešeno, služba běží.', { status: 'resolved', messageEn: 'Resolved, the service is running.' }),
      ],
    });
    const now = incident(3, 'Výpadek: E-shop', 'identified', 1, {
      updates: [
        update('Volali jsme na podporu.', { messageEn: null }),
        update('Příčinu známe.', { status: 'identified', messageEn: 'We know the cause.' }),
      ],
    });
    renderPage(
      answering([monitor(1, 'E-shop', 'down'), monitor(2, 'Wiki', 'up')], { incidents: [now, past] }),
      '/public?lang=en'
    );
    expect((await screen.findByText('Identified:')).parentElement?.textContent).toContain('We know the cause.');
    expect(screen.getByText('Investigating:').parentElement?.textContent).toContain('Volali jsme na podporu.');
    expect(screen.getByText('Resolved: Resolved, the service is running.')).toBeTruthy();
    expect(screen.queryByText(/Příčinu známe|Vyřešeno/)).toBeNull();
  });

  describe('oznámení, které samo skončí', () => {
    const inMinutes = (n: number) => new Date(clock + n * 60_000).toISOString();
    const announced = (extra: Record<string, unknown> = {}) => ({
      id: 1,
      message: 'V neděli stěhujeme server.',
      messageEn: 'We are moving the server on Sunday.',
      kind: 'info',
      createdAtIso: inMinutes(-30),
      endsAtIso: inMinutes(30),
      ...extra,
    });

    it('stojí celé nad tím, co se právě děje, a na verdiktu nic nemění', async () => {
      const long = 'Dlouhé oznámení '.repeat(30).trim();
      renderPage(
        answering([monitor(1, 'E-shop', 'up')], {
          incidents: [incident(4, 'Výpadek hostingu', 'investigating', null)],
          announcements: [announced({ kind: 'warning' }), announced({ id: 2, message: long, messageEn: null })],
        })
      );
      const warning = await screen.findByText('Upozornění:');
      expect(warning.parentElement?.textContent).toContain('V neděli stěhujeme server.');
      expect(screen.getByText('Oznámení:').parentElement?.textContent).toContain(long);
      expect(before(screen.getByText('Oznámení:'), screen.getByText('Výpadek hostingu'))).toBe(true);
      cleanup();
      clock += 60_000;
      renderPage(answering([monitor(1, 'E-shop', 'up')], { announcements: [announced({ kind: 'warning' })] }));
      expect(await screen.findByText('Upozornění:')).toBeTruthy();
      expect(screen.getByText('Všechny systémy jsou online')).toBeTruthy();
    });

    it('výpadek pod oznámením má svoje jméno, „Trvá 14 minut“ by patřilo oznámení', async () => {
      const down = { ...monitor(1, 'E-shop', 'down'), lastStatusChange: inMinutes(-14) };
      const { unmount } = renderPage(answering([down]));
      expect(await screen.findByText(/^Trvá 14 minut, od /)).toBeTruthy();
      unmount();
      clock += 60_000;
      renderPage(answering([{ ...down, lastStatusChange: inMinutes(-14) }], { announcements: [announced()] }));
      const said = await screen.findByText('Oznámení:');
      const lasts = screen.getByText(/^14 minut, od /);
      expect(lasts.parentElement?.textContent).toMatch(/^E-shopVýpadek14 minut/);
      expect(before(said, lasts)).toBe(true);
      expect(screen.queryByText(/^Trvá /)).toBeNull();
    });

    it('anglicky anglicky, a bez anglického znění první text', async () => {
      const only = announced({ id: 2, kind: 'warning', message: 'Jen česky.', messageEn: null });
      renderPage(answering([monitor(1, 'E-shop', 'up')], { announcements: [announced(), only] }), '/public?lang=en');
      expect((await screen.findByText('Announcement:')).parentElement?.textContent).toContain(
        'We are moving the server on Sunday.'
      );
      expect(screen.getByText('Notice:').parentElement?.textContent).toContain('Jen česky.');
    });

    it('na otevřené stránce zmizí po svém konci, i když se ji nepodaří obnovit', async () => {
      vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
      try {
        let failing = false;
        const { api } = answering([monitor(1, 'E-shop', 'up')], { announcements: [announced()] });
        vi.stubGlobal(
          'fetch',
          vi.fn(async (input: RequestInfo | URL) => (failing ? json({}, 500) : api(String(input))))
        );
        render(
          <LanguageProvider>
            <MemoryRouter initialEntries={['/public']}>
              <PublicStatusPage />
            </MemoryRouter>
          </LanguageProvider>
        );
        expect(await screen.findByText('Oznámení:')).toBeTruthy();
        failing = true;
        clock += 29 * 60_000;
        act(() => vi.advanceTimersByTime(60_000));
        expect(screen.getByText('Oznámení:')).toBeTruthy();
        clock += 60_000;
        act(() => vi.advanceTimersByTime(60_000));
        expect(screen.queryByText('Oznámení:')).toBeNull();
      } finally {
        vi.useRealTimers();
      }
    });

    it('vlastní stránka ho ukáže s incidenty, a bez nich ne', async () => {
      const page = { monitorIds: [1] };
      renderPage(answering([monitor(1, 'E-shop', 'up')], { announcements: [announced()], page }), '/public?page=herni');
      expect(await screen.findByText('Oznámení:')).toBeTruthy();
      cleanup();
      clock += 60_000;
      renderPage(
        answering([monitor(1, 'E-shop', 'up')], {
          announcements: [announced()],
          page: { ...page, showIncidents: false },
        }),
        '/public?page=herni'
      );
      await screen.findByRole('region', { name: 'Služby' });
      expect(screen.queryByText('Oznámení:')).toBeNull();
    });
  });

  describe('problém nahlášený ručně, který kontroly nevidí', () => {
    const headline = async (status: string, extra: Record<string, unknown> = {}, monitorId: number | null = null) => {
      cleanup();
      clock += 60_000;
      const reported = incident(4, 'Pomalé stahování', status, monitorId, { updates: [update('Víme o tom.')] });
      renderPage(
        answering([monitor(1, 'E-shop', 'up'), monitor(2, 'Wiki', 'up')], { incidents: [reported], ...extra }),
        extra.page ? '/public?page=herni' : '/public'
      );
      await screen.findByRole('region', { name: 'Služby' });
      return document.querySelector('.public-display')?.textContent;
    };

    it('nad ním nestojí „Všechny systémy jsou online“, dokud služba zase neběží', async () => {
      for (const status of ['investigating', 'identified']) {
        expect(await headline(status)).toBe('Provoz je částečně omezen');
        // No service reports anything, so there is none to count.
        expect(screen.queryByText(/hlásí zhoršení/)).toBeNull();
        expect(screen.getByText('Pomalé stahování')).toBeTruthy();
      }
      expect(await headline('identified', {}, 1)).toBe('Provoz je částečně omezen');
      expect(await headline('monitoring')).toBe('Všechny systémy jsou online');
      expect(screen.getByText('Pomalé stahování')).toBeTruthy();
      expect(await headline('resolved')).toBe('Všechny systémy jsou online');
    });

    it('vlastní stránka se řídí jen tím, co sama ukazuje', async () => {
      const page = { monitorIds: [1] };
      expect(await headline('investigating', { page })).toBe('Provoz je částečně omezen');
      expect(await headline('investigating', { page }, 2)).toBe('Všechny systémy jsou online');
      expect(await headline('investigating', { page: { ...page, showIncidents: false } })).toBe(
        'Všechny systémy jsou online'
      );
    });

    it('zelený nadpis počká na incidenty, aby ho stránka nemusela vzít zpátky', async () => {
      let answer: (r: Response) => void = () => {};
      const { api } = answering([monitor(1, 'E-shop', 'up')]);
      vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL) =>
          String(input).includes('action=incidents')
            ? new Promise<Response>((resolve) => (answer = resolve))
            : Promise.resolve(api(String(input)))
        )
      );
      render(
        <LanguageProvider>
          <MemoryRouter initialEntries={['/public']}>
            <PublicStatusPage />
          </MemoryRouter>
        </LanguageProvider>
      );
      // Every other answer is in by now.
      await act(async () => new Promise((resolve) => setTimeout(resolve, 100)));
      expect(screen.getByText('Zjišťuji stav…')).toBeTruthy();
      expect(screen.queryByText('Všechny systémy jsou online')).toBeNull();
      await act(async () =>
        answer(json({ incidents: [], manualIncidents: [incident(4, 'Pomalé stahování', 'investigating', null)] }))
      );
      expect(await screen.findByText('Provoz je částečně omezen')).toBeTruthy();
    });
  });

  it('otevřený incident starší než deset vyřešených zůstane nad službami (PUB-04)', async () => {
    // Ids DESC as the API sends them: eleven newer resolved ones, then the open one.
    const resolved = Array.from({ length: 11 }, (_, i) => incident(20 - i, `Vyřešený ${20 - i}`, 'resolved', 2));
    renderPage(
      answering([monitor(1, 'E-shop', 'down'), monitor(2, 'Wiki', 'up')], {
        incidents: [...resolved, incident(1, 'Dlouhý výpadek E-shopu', 'investigating', 1)],
      })
    );
    // A title somebody gave the incident is shown beside the service's name.
    const open = await screen.findByText('Dlouhý výpadek E-shopu');
    const service = await screen.findByText('E-shop', { selector: 'span' });
    expect(before(open, service)).toBe(true);
    // The resolved history keeps its cap of ten: the oldest of the eleven goes.
    expect(screen.getByText('Vyřešený 20')).toBeTruthy();
    expect(screen.getByText('Vyřešený 11')).toBeTruthy();
    expect(screen.queryByText('Vyřešený 10')).toBeNull();
  });

  it('co někdo napsal, je nahoře vždycky; vynechají se jen služby, ke kterým nikdo nic nenapsal', async () => {
    const services = Array.from({ length: 8 }, (_, i) => monitor(i + 1, `Služba ${i + 1}`, 'down'));
    const automatic = services.slice(0, 7).map((m) => incident(m.id, `Výpadek: ${m.name}`, 'investigating', m.id));
    renderPage(
      answering(services, {
        incidents: [
          ...automatic,
          incident(8, 'Výpadek: Služba 8', 'identified', 8, { updates: [update('Tady měníme disk.')] }),
          incident(9, 'Výpadek sítě u poskytovatele', 'investigating', null, {
            updates: [update('Poskytovatel na tom pracuje.')],
          }),
        ],
      })
    );
    expect(await screen.findByText('8 služeb mimo provoz')).toBeTruthy();
    const rest = await screen.findByText('Další v seznamu níže: 3.');
    const rows = [...(rest.previousElementSibling as HTMLElement).children].map((li) => li.textContent ?? '');
    // Eight services and the announcement for everybody, which explains them.
    expect(rows).toHaveLength(6);
    expect(rows[0]).toMatch(/^Výpadek sítě u poskytovatele.*Poskytovatel na tom pracuje\./);
    expect(rows.slice(1, 5).map((row) => row.slice(0, 8))).toEqual(['Služba 1', 'Služba 2', 'Služba 3', 'Služba 4']);
    expect(rows[5]).toMatch(/^Služba 8.*Tady měníme disk\./);
  });

  it('kontroly běžícího výpadku, za který mluví otevřený incident, se neopakují; skončený výpadek zůstává', async () => {
    const events = [
      event(10, 1, 'E-shop', 30, { errorMsg: 'Běžící výpadek' }),
      event(9, 2, 'Wiki', 25, { isDown: false, errorMsg: 'Pomalá odezva' }),
      event(8, 1, 'E-shop', 20, { errorMsg: 'Běžící výpadek' }),
      // An earlier outage of the same service, already over: another fact.
      event(7, 1, 'E-shop', 5, { outageEnd: '23.09.2026 09:10:00', errorMsg: 'Ranní výpadek' }),
    ];
    renderPage(
      answering([monitor(1, 'E-shop', 'down'), monitor(2, 'Wiki', 'warning')], {
        incidents: [incident(3, 'Výpadek: E-shop', 'investigating', 1)],
        events,
      })
    );

    const card = await screen.findByRole('region', { name: 'Poslední události' });
    await waitFor(() => expect(within(card).getByText(/^Pomalá odezva/)).toBeTruthy());
    expect(within(card).queryByText(/^Běžící výpadek/)).toBeNull();
    expect(within(card).getByText(/^Ranní výpadek/)).toBeTruthy();
    // The line under the verdict says since when, the event list does not say it again.
    const now = screen.getByText(/, od 23\. 9\. 9:00$/).closest('li') as HTMLElement;
    expect(now.textContent).toMatch(/^E-shopVýpadek/);
    expect(screen.queryByText('Probíhá')).toBeNull();
  });

  it('co skončilo, je v zavřeném řádku podle konce, bez barvy a s tím, jak je to dávno', async () => {
    const DAY = 24 * 60 * 60_000;
    const ended = (id: number, title: string, daysAgo: number, extra = {}) =>
      incident(id, title, 'resolved', 1, {
        resolvedAtIso: new Date(clock - daysAgo * DAY).toISOString(),
        durationSecs: 1800,
        ...extra,
      });
    renderPage(
      answering([monitor(1, 'E-shop', 'up')], {
        // Ids DESC as the API sends them, not the order in which they ended.
        incidents: [
          ended(9, 'Výpadek: E-shop', 5),
          ended(8, 'Stěhování serveru', 1, { postmortem: 'Trvalo déle, než jsme čekali.' }),
        ],
      })
    );
    expect(await screen.findByText('Všechny systémy jsou online')).toBeTruthy();
    const past = await screen.findByRole('region', { name: 'Dřívější výpadky' });
    const line = past.querySelector('summary') as HTMLElement;
    expect((past.querySelector('details') as HTMLDetailsElement).open).toBe(false);
    expect(line.textContent).toBe('Dřívější výpadkyposlední skončil včera');
    const rows = [...past.querySelectorAll('li')].map((li) => li.textContent ?? '');
    expect(rows[0]).toMatch(/^Stěhování serveru.*trval 30 min.*včera/);
    expect(rows[0]).toContain('Trvalo déle, než jsme čekali.');
    // "Výpadek:" is what the heading says already.
    expect(rows[1]).toMatch(/^E-shop.*před 5 dny/);
    // Everything inside takes its colours from .public-past, which has none.
    expect(past.querySelector('.public-past ul')).not.toBeNull();
    expect(past.querySelector('.text-down, .text-up, .bg-down, .bg-up')).toBeNull();
  });

  it('údržba je pod nadpisem oknem od kdy do kdy, jak byla ohlášená', async () => {
    renderPage(
      answering([
        {
          ...monitor(1, 'E-shop', 'maintenance'),
          maintenance: true,
          maintenanceStart: '2026-09-28T10:00:00',
          maintenanceEnd: '2026-09-28T12:00:00',
          maintenanceDescription: 'Přecházíme na nový disk.',
          // The check noticed it a few minutes after the start.
          lastStatusChange: '2026-09-28T10:04:00',
          sinceStatusChangeSeconds: 600,
        },
        monitor(2, 'Wiki', 'up'),
      ])
    );
    expect(await screen.findByText('1 služba v plánované údržbě')).toBeTruthy();
    expect(await screen.findByText('28. 9. 10:00 – 12:00, Přecházíme na nový disk.')).toBeTruthy();
  });

  it('opakování se složí do řádku s druhem a dobou, dva výpadky tři dny od sebe zůstanou dva (PUB-08, V-01)', async () => {
    const earlier = (id: number, minute: number) => ({
      ...event(id, 1, 'E-shop', minute, { outageEnd: '20.09.2026 09:40:00', errorMsg: 'Starší výpadek' }),
      time: `20.09.2026 09:${String(minute).padStart(2, '0')}:00`,
      timeIso: `2026-09-20T09:${String(minute).padStart(2, '0')}:00+02:00`,
    });
    const events = [
      event(20, 2, 'Wiki', 25, { isDown: false, errorMsg: 'Pomalá odezva' }),
      event(19, 2, 'Wiki', 24, { isDown: false, errorMsg: 'Pomalá odezva' }),
      event(18, 2, 'Wiki', 23, { isDown: false, errorMsg: 'Pomalá odezva' }),
      event(17, 1, 'E-shop', 10, { errorMsg: 'Nový výpadek' }),
      event(16, 1, 'E-shop', 9, { errorMsg: 'Nový výpadek' }),
      earlier(15, 35),
      earlier(14, 34),
    ];
    renderPage(answering([monitor(1, 'E-shop', 'down'), monitor(2, 'Wiki', 'warning')], { events }));

    const card = await screen.findByRole('region', { name: 'Poslední události' });
    const runs = await waitFor(() => {
      const found = [...card.querySelectorAll<HTMLElement>('[data-run]')];
      if (found.length < 3) throw new Error('runs not rendered yet');
      return found;
    });
    // Wiki's three slow checks, the running E-shop outage, the older one.
    expect(runs.map((r) => r.getAttribute('data-run'))).toEqual(['3', '2', '2']);
    expect(runs[0].querySelector('summary')?.textContent).toMatch(/^Wiki · Zhoršení · 23\. 9\. \d+:23 – \d+:25$/);
    expect(runs[1].textContent).toContain('Výpadek');
    // Only the running outage says "Probíhá", once, on its run line.
    expect(within(runs[1]).getAllByText('Probíhá')).toHaveLength(1);
    expect(within(runs[2]).queryByText('Probíhá')).toBeNull();
  });

  it('výpadky, které šly naráz, jsou každý jeden řádek, i se začátkem dlouhého výpadku', async () => {
    const eshop = { outageEnd: '23.09.2026 09:46:00', errorMsg: 'E-shop neodpovídá' };
    const wiki = { outageEnd: '23.09.2026 09:45:00', errorMsg: 'Wiki neodpovídá' };
    const stub = answering([monitor(1, 'E-shop', 'up'), monitor(2, 'Wiki', 'up'), monitor(3, 'Hra', 'up')], {
      events: [
        event(90, 1, 'E-shop', 44, eshop),
        event(89, 2, 'Wiki', 44, wiki),
        event(88, 1, 'E-shop', 43, eshop),
        event(87, 2, 'Wiki', 43, wiki),
        // Hra failed while E-shop was down. The server adds E-shop's first failed check behind it.
        event(40, 3, 'Hra', 20, { outageEnd: '23.09.2026 09:21:00', errorMsg: 'Hra neodpovídá' }),
        event(10, 1, 'E-shop', 5, eshop),
      ],
    });
    renderPage(stub);
    const card = await screen.findByRole('region', { name: 'Poslední události' });
    const rows = await waitFor(() => {
      const found = [...card.querySelectorAll<HTMLElement>('ol')][0]?.children;
      if (!found) throw new Error('no rows yet');
      return [...found].map((li) => li.querySelector('summary')?.textContent ?? li.textContent ?? '');
    });
    expect(rows).toHaveLength(3);
    expect(rows[0]).toMatch(/^E-shop · Výpadek · 23\. 9\. \d+:05 – \d+:44$/);
    expect(rows[1]).toMatch(/^Wiki · Výpadek · 23\. 9\. \d+:43 – \d+:44$/);
    expect(rows[2]).toMatch(/^Hra.*Hra neodpovídá/);
    expect(stub.urls.find((u) => u.includes('action=events'))).toContain('starts=1');
  });

  it('„Zobrazit další“ počítá řádky, které návštěvník vidí, ne složené kontroly (PUB-08)', async () => {
    // Twelve single failures of different services, then a run of five.
    const singles = Array.from({ length: 12 }, (_, i) =>
      event(100 - i, 10 + i, `Služba ${i + 1}`, 50 - i, {
        outageEnd: '23.09.2026 09:55:00',
        errorMsg: `Chyba ${i + 1}`,
      })
    );
    const run = Array.from({ length: 5 }, (_, i) =>
      event(50 - i, 2, 'Wiki', 30 - i, { isDown: false, errorMsg: 'Pomalá odezva' })
    );
    renderPage(answering([monitor(2, 'Wiki', 'warning')], { events: [...singles, ...run] }));

    const card = await screen.findByRole('region', { name: 'Poslední události' });
    // 13 rows on screen once folded: 10 shown, 3 more - not 7 (17 checks - 10).
    expect(await within(card).findByRole('button', { name: 'Zobrazit další (3)' })).toBeTruthy();
    fireEvent.click(within(card).getByRole('button', { name: 'Zobrazit další (3)' }));
    await waitFor(() => expect(card.querySelector('[data-run="5"]')).not.toBeNull());
    expect(within(card).queryByRole('button', { name: /Zobrazit další/ })).toBeNull();
  });

  it('vlastní stránka ukáže jen incidenty a události svého výběru a ty ohlášené pro všechny (PUB-05)', async () => {
    renderPage(
      answering([monitor(1, 'E-shop', 'down'), monitor(2, 'Minecraft', 'up')], {
        page: { monitorIds: [2] },
        incidents: [
          incident(5, 'Výpadek: E-shop', 'investigating', 1),
          incident(4, 'Plánovaná migrace datacentra', 'investigating', null),
          incident(3, 'Lag na Minecraftu', 'resolved', 2),
        ],
        events: [
          event(10, 1, 'E-shop', 30, { errorMsg: 'E-shop neodpovídá' }),
          event(9, 2, 'Minecraft', 25, { outageEnd: '23.09.2026 09:27:00', errorMsg: 'Minecraft neodpovídá' }),
        ],
      }),
      '/public?page=herni'
    );

    expect(await screen.findByText('Plánovaná migrace datacentra')).toBeTruthy();
    expect(await screen.findByText('Lag na Minecraftu')).toBeTruthy();
    const card = await screen.findByRole('region', { name: 'Poslední události' });
    await waitFor(() => expect(within(card).getByText(/^Minecraft neodpovídá/)).toBeTruthy());
    expect(screen.queryByText('Výpadek: E-shop')).toBeNull();
    expect(within(card).queryByText(/^E-shop neodpovídá/)).toBeNull();
    // The verdict describes the selection, which is up.
    expect(screen.queryByText(/mimo provoz/)).toBeNull();
  });

  it('karta drží řádek pásu, dokud historie nedorazí; selhání historie stránka řekne (PUB-19)', async () => {
    const stub = answering([monitor(1, 'E-shop', 'up')]);
    let answerStrips: (r: Response) => void = () => {};
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        const url = String(input);
        if (url.includes('action=daily_uptime')) return new Promise<Response>((res) => (answerStrips = res));
        return Promise.resolve(stub.api(url));
      })
    );
    const { container } = render(
      <LanguageProvider>
        <MemoryRouter initialEntries={['/public']}>
          <PublicStatusPage />
        </MemoryRouter>
      </LanguageProvider>
    );
    await screen.findByText('E-shop', { selector: 'span' });
    expect(container.querySelector('[data-strip-pending]')).not.toBeNull();

    answerStrips(json({ error: 'database_unavailable' }, 500));
    expect(await screen.findByText('Denní historii dostupnosti se nepodařilo načíst.')).toBeTruthy();
    expect(container.querySelector('[data-strip-pending]')).toBeNull();
  });

  it('denní věty pásů se ptají v jazyce stránky a po přepnutí jazyka znovu; pásy mají jednu legendu (PUB-10, PUB-09)', async () => {
    const stub = answering([monitor(1, 'E-shop', 'up')]);
    renderPage(stub);

    // One legend for every strip. It names only the kinds of days that are on the page.
    expect(await screen.findByText('Měřeno jen zčásti')).toBeTruthy();
    expect(screen.getAllByText(/^Sloupek je jeden den/)).toHaveLength(1);
    expect(screen.queryByText('Bez měření')).toBeNull();

    // The day strips, and the reasons of the outages.
    const asked = (action: string, lang: string) =>
      stub.urls.some((u) => u.includes(`action=${action}`) && u.includes(`lang=${lang}`));
    await waitFor(() => expect([asked('daily_uptime', 'cs'), asked('events', 'cs')]).toEqual([true, true]));

    fireEvent.click(screen.getByRole('button', { name: 'EN' }));
    await waitFor(() => expect([asked('daily_uptime', 'en'), asked('events', 'en')]).toEqual([true, true]));
  });
});
