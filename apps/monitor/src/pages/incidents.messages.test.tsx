// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { requestSessionRecheck } from '@/api/session-recheck';
import { ShellProvider, useShellUnsaved } from '@/components/layout/shell-context';
import { LanguageProvider } from '@/context/language-context';
import { IncidentsPage } from './incidents';

/** What an administrator tells the visitors about an incident, and what goes to the server. */
const json = (body: unknown) => ({ ok: true, status: 200, json: () => Promise.resolve(body) }) as Response;

const SENTENCES = [
  { key: 'looking', status: 'investigating', runs: false, cs: 'Hledáme příčinu.', en: 'Looking for the cause.' },
  { key: 'known', status: 'identified', runs: false, cs: 'Příčinu známe.', en: 'We know the cause.' },
  { key: 'watching', status: 'monitoring', runs: true, cs: 'Služba zase běží.', en: 'It is running again.' },
  { key: 'solved', status: 'resolved', runs: true, cs: 'Vyřešeno, běží.', en: 'Resolved, it is running.' },
];

/** The hosting is told about by hand, the router is down and its first record is closed. */
const HOSTING = {
  id: 5,
  title: 'Výpadek hostingu',
  status: 'identified',
  monitorId: null,
  onStatusPage: true,
  acknowledgedBy: null,
  createdAt: '26.12.2026 08:41:06',
  durationSecs: 7200,
  updates: [
    {
      status: 'identified',
      message: '[admin] Příčinu známe.',
      messageEn: '[admin] We know the cause.',
      automatic: false,
      at: '26.12.2026 08:45:00',
    },
  ],
};
const ROUTER = {
  id: 6,
  title: 'Výpadek: Router',
  status: 'investigating',
  monitorId: 7,
  onStatusPage: false,
  acknowledgedBy: 'kolega',
  createdAt: '26.12.2026 09:00:00',
  durationSecs: 60,
  updates: [],
};
const CLOSED = {
  id: 4,
  title: 'Výpadek: E-shop',
  status: 'resolved',
  monitorId: 8,
  onStatusPage: true,
  acknowledgedBy: 'admin',
  createdAt: '25.12.2026 08:00:00',
  resolvedAt: '25.12.2026 09:00:00',
  durationSecs: 3600,
  updates: [{ status: 'resolved', message: 'Monitor je opět dostupný.', automatic: true, at: '25.12.2026 09:00:00' }],
};
const DOWN = {
  id: 900,
  incidentId: 6,
  acknowledgedBy: 'kolega',
  monitor_id: 7,
  monitor_name: 'Router',
  target: 'router',
  type: 'OPENWRT',
  severity: 'down',
  reason: null,
  started_at: '26.12.2026 09:00:00',
  duration_secs: 60,
};

/** Whether the shell would ask before the page goes. */
const Unsaved = () => <output>{useShellUnsaved() ? 'rozepsané' : 'nic'}</output>;
const unsaved = () => screen.getByRole('status').textContent;

let recheckAt = Date.now();

function open({
  role = 'admin',
  lang = 'cs',
  announcements = [],
  hosting = {},
  closed = {},
  refuse = '',
}: {
  role?: 'admin' | 'user';
  lang?: 'cs' | 'en';
  announcements?: unknown[];
  /** What is different about the incident of the hosting. */
  hosting?: Partial<typeof HOSTING> | { acknowledgedBy: string };
  /** And about the closed one. */
  closed?: { onStatusPage?: boolean };
  /** The error every action is answered with. */
  refuse?: string;
} = {}) {
  vi.stubGlobal('localStorage', {
    getItem: (key: string) => (key === 'bk_lang' ? lang : null),
    setItem: () => {},
    removeItem: () => {},
  });
  const sent: { action: string; body: Record<string, unknown> }[] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const action = /action=([a-z_]+)/.exec(String(input))?.[1] ?? '';
      if (init?.method === 'POST') {
        sent.push({ action, body: JSON.parse(String(init.body)) });
        return Promise.resolve(json(refuse ? { error: refuse } : { success: true }));
      }
      if (action === 'session') {
        return Promise.resolve(json({ authenticated: true, user: { id: 1, username: 'admin', role }, csrfToken: 't' }));
      }
      if (action === 'incidents') {
        return Promise.resolve(
          json({
            incidents: [DOWN],
            manualIncidents: [{ ...HOSTING, ...hosting }, ROUTER, { ...CLOSED, ...closed }],
            announcements,
            ...(role === 'admin' && { sentences: SENTENCES }),
          })
        );
      }
      if (action === 'monitors') {
        const router = { id: 7, name: 'Router', type: 'openwrt', status: 'down', target: 'x', isPublic: false };
        return Promise.resolve(json({ monitors: [router] }));
      }
      return Promise.resolve(json(action === 'regions' ? { regions: [] } : {}));
    })
  );
  render(
    <LanguageProvider>
      <MemoryRouter>
        <ShellProvider>
          <IncidentsPage />
          <Unsaved />
        </ShellProvider>
      </MemoryRouter>
    </LanguageProvider>
  );
  // The session is one for the whole app, so it is still the previous test's.
  // Asked again it is only once in five seconds, hence a clock that runs ahead.
  recheckAt += 10_000;
  requestSessionRecheck(recheckAt);
  return sent;
}

const announced = () => ({
  id: 3,
  message: 'V neděli stěhujeme server.',
  kind: 'info',
  createdAtIso: new Date(Date.now() - 86_400_000).toISOString(),
  endsAtIso: new Date(Date.now() + 86_400_000).toISOString(),
  createdBy: 'admin',
});

/** Opens the incident of that name and gives its card. */
async function card(name: string, button: string) {
  const heading = await screen.findByRole('heading', { name });
  const found = heading.closest('[data-slot="incident-card"]') as HTMLElement;
  fireEvent.click(await within(found).findByRole('button', { name: button }));
  return within(found);
}

const field = (scope: ReturnType<typeof within>) =>
  scope.getByRole('textbox', { name: /Text zprávy|Text of the message/ }) as HTMLTextAreaElement;
const ready = (scope: ReturnType<typeof within>) =>
  within(scope.getByRole('group', { name: /Hotové věty|Ready sentences/ }))
    .getAllByRole('button')
    .map((b) => b.firstElementChild?.lastElementChild?.textContent);

describe('Zpráva k incidentu', () => {
  afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
  });

  it('jedním kliknutím vyplní větu, řekne její anglické znění a pošle, která to je', async () => {
    const sent = open();
    const inc = await card('Výpadek hostingu', 'Zprávy a akce');
    expect(ready(inc)).toEqual(['Hledáme příčinu.', 'Příčinu známe.', 'Služba zase běží.', 'Vyřešeno, běží.']);
    expect(inc.getByRole('button', { name: 'Zveřejnit' })).toHaveProperty('disabled', true);
    // The summary comes after the end, here it was a second empty field.
    expect(inc.queryByRole('textbox', { name: 'Postmortem' })).toBeNull();

    fireEvent.click(inc.getByRole('button', { name: /Služba zase běží/ }));
    expect(field(inc).value).toBe('Služba zase běží.');
    expect(inc.getByText(/v angličtině jako „It is running again.“ Incident tím zároveň převezmete/)).toBeTruthy();
    // "We are watching it" and closed at once would be a contradiction.
    expect(inc.queryByRole('button', { name: /uzavřít incident/i })).toBeNull();

    fireEvent.click(inc.getByRole('button', { name: 'Zveřejnit' }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]).toEqual({
      action: 'incident_action',
      body: { id: 5, op: 'note', sentence: 'watching', message: 'Služba zase běží.' },
    });
    // Sent, so the field is empty again.
    await waitFor(() => expect(field(inc).value).toBe(''));
  });

  it('přepsaná věta si nechá stav, vyprázdněná ho ztratí a vlastní slova se neztratí', async () => {
    const sent = open();
    const inc = await card('Výpadek hostingu', 'Zprávy a akce');
    const known = () => inc.getByRole('button', { name: /Příčinu známe/ });
    fireEvent.change(field(inc), { target: { value: 'Měníme disk.' } });
    fireEvent.click(known());
    expect(field(inc).value).toBe('Příčinu známe.');
    fireEvent.click(known());
    expect(field(inc).value).toBe('Měníme disk.');

    fireEvent.click(known());
    fireEvent.change(field(inc), { target: { value: 'Příčinu známe, měníme disk.' } });
    expect(known().getAttribute('aria-pressed')).toBe('true');
    expect(inc.getByText(/přesně tak, jak to napíšete/)).toBeTruthy();
    fireEvent.click(inc.getByRole('button', { name: 'Zveřejnit' }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].body).toEqual({ id: 5, op: 'note', sentence: 'known', message: 'Příčinu známe, měníme disk.' });

    fireEvent.click(known());
    fireEvent.change(field(inc), { target: { value: '' } });
    expect(known().getAttribute('aria-pressed')).toBe('false');
  });

  it('uzavřít jde větou „vyřešeno“, vlastními slovy i beze slova', async () => {
    const sent = open();
    const inc = await card('Výpadek hostingu', 'Zprávy a akce');
    fireEvent.click(inc.getByRole('button', { name: 'Uzavřít incident' }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].body).toEqual({ id: 5, op: 'resolve' });

    await waitFor(() =>
      expect(inc.getByRole('button', { name: 'Uzavřít incident' })).toHaveProperty('disabled', false)
    );
    fireEvent.change(field(inc), { target: { value: 'Disk je vyměněný.' } });
    fireEvent.click(inc.getByRole('button', { name: 'Zveřejnit a uzavřít incident' }));
    await waitFor(() => expect(sent).toHaveLength(2));
    expect(sent[1].body).toEqual({ id: 5, op: 'resolve', note: 'Disk je vyměněný.' });

    await waitFor(() => expect(field(inc).value).toBe(''));
    fireEvent.click(inc.getByRole('button', { name: /Vyřešeno, běží/ }));
    expect(inc.queryByRole('button', { name: 'Zveřejnit' })).toBeNull();
    fireEvent.click(inc.getByRole('button', { name: 'Zveřejnit a uzavřít incident' }));
    await waitFor(() => expect(sent).toHaveLength(3));
    expect(sent[2].body).toEqual({ id: 5, op: 'resolve', sentence: 'solved', note: 'Vyřešeno, běží.' });
  });

  it('u monitoru, který neběží a na stavové stránce není, neříká ani jedno', async () => {
    open();
    const inc = await card('Router', 'Zprávy a akce');
    expect(ready(inc)).toEqual(['Hledáme příčinu.', 'Příčinu známe.']);
    expect(inc.getByText('Zpráva k incidentu')).toBeTruthy();
    expect(inc.getByText(/Zprávu uvidí jen přihlášení, kteří ji mají přiřazenou\.$/)).toBeTruthy();
    expect(inc.getByRole('button', { name: 'Uložit zprávu' })).toBeTruthy();
    expect(inc.queryByText(/Zpráva pro návštěvníky|Uvidí to každý/)).toBeNull();
  });

  it('převzít jde jedním tlačítkem na kartě, a co se nepovede, řekne ta karta', async () => {
    const sent = open({ refuse: 'Databáze neodpovídá.' });
    const heading = await screen.findByRole('heading', { name: 'Výpadek hostingu' });
    const hosting = within(heading.closest('[data-slot="incident-card"]') as HTMLElement);
    fireEvent.click(await hosting.findByRole('button', { name: 'Převzít incident' }));
    expect(await screen.findByText('Databáze neodpovídá.')).toBeTruthy();
    expect(hosting.getByText('Databáze neodpovídá.')).toBeTruthy();
    expect(sent).toEqual([{ action: 'incident_action', body: { id: 5, op: 'ack' } }]);
    // Opened, the card starts without the old failure and still has one button.
    fireEvent.click(hosting.getByRole('button', { name: 'Zprávy a akce' }));
    expect(hosting.queryByText('Databáze neodpovídá.')).toBeNull();
    expect(hosting.getAllByRole('button', { name: 'Převzít incident' })).toHaveLength(1);
    // Somebody has the router already.
    expect(screen.getAllByRole('button', { name: 'Převzít incident' })).toHaveLength(1);
  });

  it('co má někdo převzaté, se znovu převzít nenabízí', async () => {
    open({ hosting: { acknowledgedBy: 'kolega' } });
    const inc = await card('Výpadek hostingu', 'Zprávy a akce');
    expect(inc.getByText('Převzal: kolega')).toBeTruthy();
    expect(inc.queryByText(/zároveň převezmete/)).toBeNull();
    expect(screen.queryByRole('button', { name: 'Převzít incident' })).toBeNull();
  });

  it('nový incident začne větou, která neříká, že služba běží', async () => {
    const sent = open();
    fireEvent.click(await screen.findByRole('button', { name: 'Nahlásit nový incident' }));
    const form = within(document.querySelector('form') as HTMLFormElement);
    await form.findByRole('option', { name: /Router/ });
    expect(ready(form)).toEqual(['Hledáme příčinu.', 'Příčinu známe.']);
    // Who reads it depends on the service picked above.
    expect(form.getByText(/Uvidí to každý na stavové stránce/)).toBeTruthy();
    fireEvent.change(form.getByRole('combobox'), { target: { value: '7' } });
    expect(form.getByText(/na stavové stránce není/)).toBeTruthy();
    fireEvent.change(form.getByRole('combobox'), { target: { value: 'all' } });

    fireEvent.change(form.getByRole('textbox', { name: 'Název incidentu' }), { target: { value: 'Porucha' } });
    fireEvent.click(form.getByRole('button', { name: /Příčinu známe/ }));
    fireEvent.click(form.getByRole('button', { name: 'Uložit incident' }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]).toEqual({
      action: 'create_incident',
      body: { title: 'Porucha', message: 'Příčinu známe.', sentence: 'known', impact: 'minor' },
    });
  });

  it('uzavřený incident jde rozbalit a dopsat k němu postmortem', async () => {
    const sent = open();
    const inc = await card('Výpadek: E-shop', 'Průběh');
    expect(inc.getByText('Monitor je opět dostupný.')).toBeTruthy();
    expect(inc.queryByRole('textbox', { name: 'Text zprávy' })).toBeNull();
    fireEvent.change(inc.getByRole('textbox', { name: 'Postmortem' }), { target: { value: 'Vadný disk' } });
    fireEvent.click(inc.getByRole('button', { name: 'Uložit postmortem' }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].body).toEqual({ id: 4, op: 'postmortem', postmortem: 'Vadný disk' });
  });

  it.each([
    ['veřejné služby', true, /^Uvidí to každý na stavové stránce/],
    ['skryté služby', false, /^Tahle služba na stavové stránce není/],
  ])('než se postmortem %s uloží, je u něj, kdo ho uvidí', async (_, onStatusPage, who) => {
    open({ closed: { onStatusPage } });
    const inc = await card('Výpadek: E-shop', 'Průběh');
    expect(inc.getByText(who)).toBeTruthy();
  });

  it('o rozepsaném textu aplikace ví, o odeslaném, vráceném ani zrušeném ne', async () => {
    open();
    const hosting = await card('Výpadek hostingu', 'Zprávy a akce');
    expect(unsaved()).toBe('nic');
    fireEvent.change(field(hosting), { target: { value: 'Měníme disk.' } });
    expect(unsaved()).toBe('rozepsané');
    fireEvent.click(hosting.getByRole('button', { name: 'Zveřejnit' }));
    await waitFor(() => expect(unsaved()).toBe('nic'));

    const eshop = await card('Výpadek: E-shop', 'Průběh');
    const postmortem = eshop.getByRole('textbox', { name: 'Postmortem' });
    fireEvent.change(postmortem, { target: { value: 'Vadný disk' } });
    expect(unsaved()).toBe('rozepsané');
    fireEvent.change(postmortem, { target: { value: '' } });
    expect(unsaved()).toBe('nic');

    fireEvent.click(screen.getByRole('button', { name: 'Nahlásit nový incident' }));
    expect(unsaved()).toBe('nic');
    fireEvent.change(screen.getByRole('textbox', { name: 'Název incidentu' }), { target: { value: 'Porucha' } });
    expect(unsaved()).toBe('rozepsané');
    fireEvent.click(screen.getByRole('button', { name: 'Zrušit' }));
    expect(unsaved()).toBe('nic');
  });

  it('oznámení je na stránce první, správce ho odsud napíše i upraví', async () => {
    const running = announced();
    open({
      announcements: [running, { ...running, id: 2, message: 'Už skončilo.', endsAtIso: running.createdAtIso }],
    });
    const text = await screen.findByText('V neděli stěhujeme server.');
    const outages = screen.getByRole('heading', { name: /Probíhající výpadky/ });
    expect(text.compareDocumentPosition(outages) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.queryByText('Už skončilo.')).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Upravit' }));
    expect(screen.getByLabelText('Text oznámení')).toHaveProperty('value', 'V neděli stěhujeme server.');
    fireEvent.click(screen.getByRole('button', { name: 'Nové oznámení' }));
    expect(screen.getByLabelText('Text oznámení')).toHaveProperty('value', '');
    fireEvent.click(screen.getByRole('button', { name: 'Zrušit' }));
    expect(screen.queryByLabelText('Text oznámení')).toBeNull();
  });

  it('anglicky čte anglické znění a běžný uživatel jen čte', async () => {
    open({ role: 'user', lang: 'en', announcements: [announced()] });
    const inc = await card('Výpadek hostingu', 'Timeline');
    expect(inc.getByText('[admin] We know the cause.')).toBeTruthy();
    expect(inc.getAllByText('Identified').length).toBeGreaterThan(0);
    expect(inc.queryByRole('textbox')).toBeNull();
    expect(screen.getByRole('heading', { name: 'Outage: E-shop' })).toBeTruthy();
    expect(screen.getByText('V neděli stěhujeme server.')).toBeTruthy();
    expect(screen.queryByRole('button', { name: /New announcement|Edit|End it now|Acknowledge/ })).toBeNull();
  });
});
