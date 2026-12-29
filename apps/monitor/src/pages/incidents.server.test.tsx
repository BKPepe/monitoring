// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { IncidentsPage } from './incidents';

/**
 * A server down with four things on it filled the page with outages that all
 * looked alike. What is down because of the server stands under it, and
 * everybody still takes over and closes one incident at a time.
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const server = { id: 4, name: 'Donald', type: 'vps', state: 'down', since: null, heardAt: null };
const monitor = (id: number, name: string, type: string, over = {}) => ({ id, name, type, target: 'x', ...over });
const out = { status: 'down', advice: 'out', server };
const MONITORS = [
  monitor(4, 'Donald', 'vps', { status: 'down', advice: 'silent', isServer: true, server: null }),
  monitor(9, 'TeamSpeak', 'teamspeak', out),
  monitor(6, 'Obchod', 'web', { status: 'down', advice: null, server: null }),
  monitor(11, 'Databáze', 'agent_service', { ...out, downWithServer: true }),
];
const outage = (monitor_id: number, monitor_name: string, incidentId: number, acknowledgedBy: string | null) => ({
  id: 900 + monitor_id,
  incidentId,
  monitor_id,
  monitor_name,
  type: 'X',
  severity: 'down',
  reason: `Důvod: ${monitor_name}`,
  acknowledgedBy,
});
const incident = (id: number, monitorId: number) => ({
  id,
  title: 'Výpadek',
  status: 'investigating',
  monitorId,
  updates: [{ status: 'investigating', message: `Zpráva ${id}`, automatic: true, at: '29.12.2026 12:00:00' }],
});
const OUTAGES = [outage(9, 'TeamSpeak', 41, null), outage(6, 'Obchod', 42, null), outage(4, 'Donald', 43, 'admin')];
const answer = (outages: typeof OUTAGES) =>
  json({ incidents: outages, manualIncidents: [incident(43, 4), incident(42, 6), incident(41, 9)], sentences: [] });

let answers: Record<string, () => Response | Promise<Response>>;

beforeEach(() => {
  vi.useFakeTimers({ shouldAdvanceTime: true });
  answers = {
    session: () => json({ authenticated: true, user: { id: 1, username: 'admin', role: 'admin' }, csrfToken: 't' }),
    incidents: () => answer(OUTAGES),
    monitors: () => json({ monitors: MONITORS }),
    regions: () => json({ regions: [] }),
  };
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, _init?: RequestInit) =>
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
const heading = (name: string, level: number) => screen.findByRole('heading', { name, level });
const itemOf = async (name: string) => (await heading(name, 3)).closest('li') as HTMLElement;
const cardOf = (title: HTMLElement) => title.closest('[data-slot="incident-card"]') as HTMLElement;
const tops = () => screen.queryAllByRole('heading', { level: 3 }).map((h) => h.textContent);

describe('Výpadek serveru a jeho služeb', () => {
  it('služba, která nejde kvůli serveru, stojí pod ním, a cizí výpadek vedle něj', async () => {
    open();
    const service = await heading('TeamSpeak', 4);
    const donald = await itemOf('Donald');
    expect(donald.contains(service)).toBe(true);
    // Under the server's card, not in it: each has its own reason and buttons.
    expect(cardOf(service)).not.toBe(cardOf(await heading('Donald', 3)));
    expect(within(cardOf(service)).getByText('Důvod: TeamSpeak')).toBeTruthy();
    expect(donald.contains(await heading('Obchod', 3))).toBe(false);
    expect(within(donald).getByText('Kvůli tomu nejde')).toBeTruthy();
    expect(within(await itemOf('Obchod')).queryByText('Kvůli tomu nejde')).toBeNull();
  });

  it('co hlídá jen agent, výpadek nemá, ale je tam jménem a odkazem', async () => {
    open();
    const link = within(await itemOf('Donald')).findByRole('link', { name: /^Databáze/ });
    expect((await link).getAttribute('href')).toBe('/infrastructure/11');
    // Nobody opened an incident for it, so it adds to no count.
    const count = (word: string) =>
      screen.getAllByText(word).find((el) => el.classList.contains('micro-label'))?.previousElementSibling?.textContent;
    expect([count('Probíhá'), count('Nepřevzato')]).toEqual(['3', '2']);
  });

  it.each([
    ['jen to, co hlídá agent', [OUTAGES[2]], MONITORS, ['Databáze']],
    ['jen služby s vlastním výpadkem', OUTAGES, MONITORS.slice(0, 3), ['TeamSpeak']],
  ])('pod serverem není prázdný seznam: %s', async (_, outages, monitors, names) => {
    answers.incidents = () => answer(outages);
    answers.monitors = () => json({ monitors });
    open();
    const donald = await itemOf('Donald');
    const lists = await within(donald).findAllByRole('list', { name: 'Kvůli tomu nejde' });
    expect(lists).toHaveLength(1);
    const rows = within(lists[0]).getAllByRole('listitem');
    expect(rows.map((row) => names.find((name) => row.textContent?.includes(name)))).toEqual(names);
  });

  it('čára vede k další položce, a za poslední žádná není', async () => {
    answers.incidents = () => answer([OUTAGES[1], OUTAGES[0], OUTAGES[2]]);
    open();
    await heading('TeamSpeak', 4);
    const line = (item: HTMLElement) => item.querySelector(':scope > [aria-hidden] > .w-px');
    expect([line(await itemOf('Obchod')), line(await itemOf('Donald'))]).toEqual([expect.anything(), null]);
  });

  it('převzetí i zprávy jsou té služby, ne serveru', async () => {
    open();
    const card = cardOf(await heading('TeamSpeak', 4));
    fireEvent.click(within(card).getByRole('button', { name: 'Zprávy a akce' }));
    expect(within(card).getByRole('textbox', { name: 'Text zprávy' })).toBeTruthy();
    expect(screen.getAllByRole('textbox')).toHaveLength(1);
    fireEvent.click(within(card).getByRole('button', { name: 'Převzít incident' }));
    await waitFor(() => {
      const sent = vi.mocked(fetch).mock.calls.find(([url]) => String(url).includes('action=incident_action'));
      expect(JSON.parse(String(sent?.[1]?.body))).toEqual({ id: 41, op: 'ack' });
    });
  });

  it('obnovení po minutě nechá kartu i fokus na místě', async () => {
    open();
    const button = within(cardOf(await heading('TeamSpeak', 4))).getByRole('button', { name: 'Zprávy a akce' });
    button.focus();
    // The next run of the checks: an outage carries the number of the newest failed one.
    answers.incidents = () => answer(OUTAGES.map((o) => ({ ...o, id: o.id + 100, reason: 'Nová kontrola' })));
    await act(() => vi.advanceTimersByTimeAsync(60_000).then(() => {}));
    expect(await screen.findAllByText('Nová kontrola')).toHaveLength(3);
    expect(document.activeElement).toBe(button);
  });

  it.each<[string, () => Response | Promise<Response>, typeof OUTAGES]>([
    ['seznam monitorů ještě nepřišel', () => new Promise(() => {}), OUTAGES],
    ['server není pro toho, kdo se dívá', () => json({ monitors: [{ ...MONITORS[1], server: null }] }), OUTAGES],
    ['server svůj výpadek v seznamu nemá', () => json({ monitors: MONITORS }), OUTAGES.slice(0, 2)],
  ])('každý výpadek stojí sám: %s', async (_, monitors, outages) => {
    answers.monitors = monitors;
    answers.incidents = () => answer(outages);
    open();
    await heading('TeamSpeak', 3);
    await act(() => vi.advanceTimersByTimeAsync(100).then(() => {}));
    expect(tops().slice(0, outages.length)).toEqual(outages.map((o) => o.monitor_name));
    expect(screen.queryByText('Kvůli tomu nejde')).toBeNull();
  });

  it('podle seznamu, který se neobnovil, se nic neřadí', async () => {
    open();
    await heading('TeamSpeak', 4);
    answers.monitors = () => json({ error: 'database_unavailable' }, 500);
    await act(() => vi.advanceTimersByTimeAsync(60_000).then(() => {}));
    expect(await heading('TeamSpeak', 3)).toBeTruthy();
    expect(screen.queryByRole('link', { name: /^Databáze/ })).toBeNull();
  });
});
