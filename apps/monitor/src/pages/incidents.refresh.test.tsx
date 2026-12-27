// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { IncidentsPage } from './incidents';

/**
 * The page asked once. An outage that began later was counted by the menu
 * beside a green sentence saying that everything runs.
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;
const FAILED = () => json({ error: 'database_unavailable' }, 500);

const NOW = Date.UTC(2026, 11, 27, 12, 0, 0);
const ALL_OK = /běží v pořádku bez výpadků/;

const router = { id: 7, name: 'Router', type: 'openwrt', status: 'up', target: 'x' };
const down = {
  id: 900,
  incidentId: 6,
  monitor_id: 7,
  monitor_name: 'Router',
  target: 'x',
  type: 'OPENWRT',
  severity: 'down',
};
const incident = (id: number, status: string) => ({
  id,
  title: `Výpadek: Služba ${id}`,
  status,
  monitorId: id === 6 ? 7 : null,
  acknowledgedBy: 'admin',
  createdAt: '27.12.2026 12:00:00',
  updates: [{ status, message: 'Zpráva.', automatic: true, at: '27.12.2026 12:00:00' }],
});

const nothing = () => json({ incidents: [], manualIncidents: [] });
const outage = () => json({ incidents: [down], manualIncidents: [incident(6, 'investigating')] });
const ended = () => json({ incidents: [], manualIncidents: [incident(6, 'resolved')] });

let answers: Record<string, () => Response | Promise<Response>>;

beforeEach(() => {
  vi.useFakeTimers({ shouldAdvanceTime: true });
  vi.setSystemTime(NOW);
  answers = {
    session: () => json({ authenticated: true, user: { id: 1, username: 'admin', role: 'admin' }, csrfToken: 't' }),
    incidents: nothing,
    monitors: () => json({ monitors: [router] }),
    regions: () => json({ regions: [] }),
  };
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) =>
      Promise.resolve(answers[/action=([a-z_]+)/.exec(String(input))?.[1] ?? '']?.() ?? json({ success: true }))
    )
  );
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

const open = () =>
  render(
    <LanguageProvider>
      <MemoryRouter>
        <IncidentsPage />
      </MemoryRouter>
    </LanguageProvider>
  );
const minute = () => act(() => vi.advanceTimersByTimeAsync(60_000).then(() => {}));
const asked = (action: string) =>
  vi.mocked(fetch).mock.calls.filter(([url]) => String(url).includes(`action=${action}`)).length;

describe('Otevřené Incidenty se ptají každou minutu', () => {
  it('výpadek, který začne až potom, se objeví sám a zelená věta zmizí', async () => {
    open();
    expect(await screen.findByText(ALL_OK)).toBeTruthy();
    answers.incidents = outage;
    await minute();
    expect(await screen.findByRole('heading', { name: 'Router' })).toBeTruthy();
    expect(screen.queryByText(ALL_OK)).toBeNull();
    expect([asked('incidents'), asked('monitors'), asked('regions')]).toEqual([2, 2, 2]);
  });

  it('rozepsaná zpráva počká, i když výpadek mezitím skončí', async () => {
    answers.incidents = outage;
    open();
    const card = (await screen.findByRole('heading', { name: 'Router' })).closest('[data-slot="incident-card"]');
    fireEvent.click(await within(card as HTMLElement).findByRole('button', { name: 'Zprávy a akce' }));
    const field = () => screen.queryByRole<HTMLTextAreaElement>('textbox', { name: 'Text zprávy' });
    fireEvent.change(field()!, { target: { value: 'Vyměňujeme zdr' } });
    answers.incidents = ended;
    await minute();
    expect(field()?.value).toBe('Vyměňujeme zdr');
    fireEvent.change(field()!, { target: { value: '' } });
    await minute();
    await waitFor(() => expect(screen.queryByRole('heading', { name: 'Router' })).toBeNull());
    expect(field()).toBeNull();
  });

  it('otevřený řádek historie nezmizí, když před něj přijde další', async () => {
    const closed = (ids: number[]) => () =>
      json({ incidents: [], manualIncidents: ids.map((id) => incident(id, 'resolved')) });
    answers.incidents = closed([15, 14, 13, 12, 11, 10]);
    open();
    const row = (await screen.findByRole('heading', { name: 'Výpadek: Služba 11' })).closest('li') as HTMLElement;
    fireEvent.click(within(row).getByRole('button', { name: 'Průběh' }));
    fireEvent.change(screen.getByRole('textbox', { name: 'Postmortem' }), { target: { value: 'Disk byl pl' } });
    answers.incidents = closed([16, 15, 14, 13, 12, 11, 10]);
    await minute();
    expect(await screen.findByRole('heading', { name: 'Výpadek: Služba 16' })).toBeTruthy();
    expect(screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Postmortem' }).value).toBe('Disk byl pl');
    expect(screen.getByRole('button', { name: 'Zobrazit dalších 1' })).toBeTruthy();
  });

  it('starší pomalá odpověď nepřepíše novější', async () => {
    let late: (r: Response) => void = () => {};
    open();
    await screen.findByText(ALL_OK);
    answers.incidents = () => new Promise((resolve) => (late = resolve));
    await minute();
    answers.incidents = outage;
    await minute();
    expect(await screen.findByRole('heading', { name: 'Router' })).toBeTruthy();
    await act(async () => late(nothing()));
    expect(screen.getByRole('heading', { name: 'Router' })).toBeTruthy();
    expect(screen.queryByText(ALL_OK)).toBeNull();
  });

  it('místa měření po selhání nezůstanou stát jako ta, co měří', async () => {
    const place = { location: 'Praha', successRate: 100, avgResponseMs: 20, lastSeen: '2026-12-27 12:59:00' };
    answers.regions = () => json({ regions: [place], cachedAt: '2026-12-27T13:00:00+01:00' });
    open();
    expect(await screen.findByText('před 1 min')).toBeTruthy();
    await minute();
    expect(await screen.findByText('před 2 min')).toBeTruthy();
    answers.regions = FAILED;
    await minute();
    expect(await screen.findByText('Místa měření se nepodařilo načíst.')).toBeTruthy();
    expect(screen.queryByText('Praha')).toBeNull();
  });
});

describe('Zelená věta jen s odpovědí o monitorech', () => {
  const nothingGreen = () => {
    expect(screen.queryByText(ALL_OK)).toBeNull();
    expect(screen.queryByText('Všechny služby OK')).toBeNull();
  };

  it('seznam monitorů se nenačetl', async () => {
    answers.monitors = FAILED;
    open();
    expect(await screen.findByText(/Seznam monitorů se ale nepodařilo načíst/)).toBeTruthy();
    expect(screen.getByText('Stav nelze zjistit')).toBeTruthy();
    nothingGreen();
  });

  it('seznam se nenačetl až při obnovení, a pak zase ano', async () => {
    open();
    await screen.findByText(ALL_OK);
    answers.monitors = FAILED;
    await minute();
    expect(await screen.findByText(/Seznam monitorů se ale nepodařilo načíst/)).toBeTruthy();
    nothingGreen();
    answers.monitors = () => json({ monitors: [router] });
    await minute();
    expect(await screen.findByText(ALL_OK)).toBeTruthy();
  });

  it('sběr dat stojí', async () => {
    answers.monitors = () => json({ monitors: [router], collectionFresh: false });
    open();
    expect(await screen.findByText('Sběr dat neběží, stav služeb nelze ověřit.')).toBeTruthy();
    expect(screen.getByText('Stav služeb nelze ověřit')).toBeTruthy();
    nothingGreen();
  });
});
