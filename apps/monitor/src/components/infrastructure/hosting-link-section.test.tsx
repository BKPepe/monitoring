// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { setCsrfToken } from '@/api/app-api';
import type { HostingLink, HostingStart } from '@/api/types';
import { LanguageProvider } from '@/context/language-context';
import { AskDialog } from '@/components/ask-dialog';
import { HostingLinkSection, HostingPower } from './hosting-link-section';

/**
 * The link to the hosting's panel: set up, tested and removed without touching
 * the monitor's form around it. What the panel answered is said in words, and
 * an answer that is no state must never read as "switched off".
 */
const PANEL = 'https://panel.example.org:5656';
const link = (extra: Partial<HostingLink> = {}): HostingLink => ({
  panel: PANEL,
  state: null,
  error: null,
  detail: null,
  checkedAt: null,
  autoStart: false,
  people: [],
  starts: [],
  ...extra,
});
const minutesAgo = (n: number) => new Date(Date.now() - n * 60_000).toISOString();
const attempt = (extra: Partial<HostingStart> = {}): HostingStart => ({
  at: minutesAgo(5),
  by: 'cron',
  user: null,
  error: null,
  detail: null,
  backAt: null,
  ...extra,
});
const tested = (extra: Partial<HostingLink>) => link({ checkedAt: new Date().toISOString(), ...extra });

type Answer = { status?: number; body: unknown };
/** Answers each action from its own queue, the last one for good, and keeps what was posted. */
function stubApi(answers: Record<string, Answer[]>) {
  const posted: [string, unknown][] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const action = /action=(\w+)/.exec(String(input))?.[1] ?? '';
      if (init?.method === 'POST') posted.push([action, JSON.parse(String(init.body))]);
      const queue = answers[action];
      if (!queue) return Promise.reject(new Error(`unexpected ${action}`));
      const { status = 200, body } = queue.length > 1 ? queue.shift()! : queue[0];
      return Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve(body) } as Response);
    })
  );
  return posted;
}

const outerSubmit = vi.fn((e: React.FormEvent) => e.preventDefault());
const renderSection = () =>
  render(
    <LanguageProvider>
      <form onSubmit={outerSubmit}>
        <HostingLinkSection assetId={42} />
        <button type="submit">Uložit monitor</button>
      </form>
      <AskDialog />
    </LanguageProvider>
  );
const type = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const click = (name: string) => fireEvent.click(screen.getByRole('button', { name }));

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  setCsrfToken('token');
  outerSubmit.mockClear();
});

afterEach(() => {
  cleanup();
  setCsrfToken(null);
  vi.unstubAllGlobals();
});

describe('Panel hostingu', () => {
  it('bez propojení nabídne jen tlačítko, uloží zadané a hned se zeptá panelu', async () => {
    const posted = stubApi({
      hosting_link: [{ body: { link: null } }],
      hosting_link_save: [{ body: { link: link() } }],
      hosting_link_test: [{ body: { link: tested({ state: 'online' }) } }],
    });
    renderSection();
    await screen.findByRole('button', { name: 'Propojit s panelem' });
    expect(screen.queryByLabelText('Adresa panelu')).toBeNull();
    click('Propojit s panelem');
    type('Adresa panelu', PANEL);
    type('API klíč', 'klic');
    type('API hash', 'hash');
    click('Uložit a vyzkoušet');
    expect(await screen.findByText('Server je podle panelu zapnutý.')).toBeTruthy();
    expect(posted).toEqual([
      ['hosting_link_save', { asset_id: 42, panel: PANEL, key: 'klic', hash: 'hash' }],
      ['hosting_link_test', { asset_id: 42 }],
    ]);
    expect(screen.getByText(PANEL)).toBeTruthy();
    expect(screen.queryByLabelText('API klíč')).toBeNull();
  });

  it('klíč a hash prohlížeč nepředvyplní heslem uloženým pro tenhle web', async () => {
    stubApi({ hosting_link: [{ body: { link: null } }] });
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Propojit s panelem' }));
    for (const label of ['API klíč', 'API hash']) {
      const input = screen.getByLabelText(label) as HTMLInputElement;
      expect([input.type, input.autocomplete]).toEqual(['password', 'new-password']);
    }
  });

  it.each([
    [link(), /zatím nikdo nevyzkoušel/, 'text-muted-foreground'],
    [tested({ state: 'online' }), /je podle panelu zapnutý/, 'text-up'],
    [tested({ state: 'offline' }), /je podle panelu vypnutý/, 'text-down'],
    [tested({ state: 'disabled' }), /zablokoval poskytovatel/, 'text-down'],
    [tested({ error: 'unreachable', detail: 'Connection timed out' }), /nejde připojit/, 'text-warning'],
    [tested({ error: 'certificate', detail: 'no alternative name' }), /Klíč se proto neodeslal/, 'text-warning'],
    [tested({ error: 'http', detail: 'HTTP 404' }), /přišla chyba/, 'text-warning'],
    [tested({ error: 'not_solusvm' }), /neodpovídá panel SolusVM/, 'text-warning'],
    [tested({ error: 'refused', detail: 'Invalid key' }), /Panel dotaz odmítl/, 'text-warning'],
    [tested({ error: 'unexpected', detail: 'suspended' }), /čemu monitoring nerozumí/, 'text-warning'],
  ])('odpověď %o řekne slovy a barvou', async (stored, words, tone) => {
    stubApi({ hosting_link: [{ body: { link: stored } }] });
    renderSection();
    const said = await screen.findByText(words);
    expect(said.className).toContain(tone);
    // The panel's own words are what the owner can look up or send on.
    expect(screen.queryByText(`Podrobnosti: ${stored.detail}`) !== null).toBe(stored.detail !== null);
    expect(screen.queryByText(/^Zjištěno před/) !== null).toBe(stored.checkedAt !== null);
  });

  it('chybné pole označí u něj a panelu se neptá', async () => {
    const posted = stubApi({
      hosting_link: [{ body: { link: null } }],
      hosting_link_save: [{ status: 400, body: { error: 'Neplatná hodnota: panel', invalidKeys: ['panel'] } }],
    });
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Propojit s panelem' }));
    type('Adresa panelu', 'http://panel.example.org');
    click('Uložit a vyzkoušet');
    const said = await screen.findByText(/začíná https/);
    const panel = screen.getByLabelText('Adresa panelu');
    expect(panel.getAttribute('aria-invalid')).toBe('true');
    expect(panel.getAttribute('aria-describedby')).toBe(said.id);
    expect(screen.getByLabelText('API klíč').getAttribute('aria-invalid')).toBe('false');
    expect((panel as HTMLInputElement).value).toBe('http://panel.example.org');
    expect(posted.map(([action]) => action)).toEqual(['hosting_link_save']);
  });

  it('Enter v poli uloží propojení, ne monitor', async () => {
    const posted = stubApi({
      hosting_link: [{ body: { link: link() } }],
      hosting_link_save: [{ body: { link: link() } }],
      hosting_link_test: [{ body: { link: tested({ state: 'offline' }) } }],
    });
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Upravit' }));
    // fireEvent returns false when the default (submitting the form) was prevented.
    expect(fireEvent.keyDown(screen.getByLabelText('API klíč'), { key: 'Enter' })).toBe(false);
    expect(await screen.findByText(/podle panelu vypnutý/)).toBeTruthy();
    expect(posted[0]).toEqual(['hosting_link_save', { asset_id: 42, panel: PANEL, key: '', hash: '' }]);
    expect(outerSubmit).not.toHaveBeenCalled();
  });

  it('úprava začne uloženou adresou a prázdným klíčem, Zrušit nic neuloží', async () => {
    const posted = stubApi({ hosting_link: [{ body: { link: tested({ state: 'online' }) } }] });
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Upravit' }));
    const values = ['Adresa panelu', 'API klíč', 'API hash'].map(
      (label) => (screen.getByLabelText(label) as HTMLInputElement).value
    );
    expect(values).toEqual([PANEL, '', '']);
    expect(screen.getByText(/Prázdné pole nechá uloženou hodnotu/)).toBeTruthy();
    type('Adresa panelu', 'https://jiny.example.org');
    click('Zrušit');
    expect(screen.getByText(PANEL)).toBeTruthy();
    expect(posted).toEqual([]);
  });

  it('když se po uložení nepodaří zeptat, propojení zůstane a chyba je vidět', async () => {
    stubApi({
      hosting_link: [{ body: { link: null } }],
      hosting_link_save: [{ body: { link: link() } }],
      hosting_link_test: [{ status: 500, body: { error: 'hosting_link_failed', message: 'Nepodařilo se.' } }],
    });
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Propojit s panelem' }));
    click('Uložit a vyzkoušet');
    expect((await screen.findByRole('alert')).textContent).toBe('Nepodařilo se.');
    expect(screen.getByText(/zatím nikdo nevyzkoušel/)).toBeTruthy();
    await waitFor(() =>
      expect((screen.getByRole('button', { name: 'Vyzkoušet spojení' }) as HTMLButtonElement).disabled).toBe(false)
    );
  });

  it('nenačtené propojení není „žádné propojení“ a jde načíst znovu', async () => {
    stubApi({ hosting_link: [{ status: 500, body: { error: 'Chyba databáze' } }, { body: { link: null } }] });
    renderSection();
    expect((await screen.findByRole('alert')).textContent).toContain('Chyba databáze');
    expect(screen.queryByRole('button', { name: 'Propojit s panelem' })).toBeNull();
    click('Zkusit znovu');
    expect(await screen.findByRole('button', { name: 'Propojit s panelem' })).toBeTruthy();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('odebere až po potvrzení', async () => {
    const posted = stubApi({
      hosting_link: [{ body: { link: tested({ state: 'online' }) } }],
      hosting_link_delete: [{ body: { link: null } }],
    });
    const answer = async (name: string) =>
      fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name }));
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Odebrat' }));
    await answer('Zrušit');
    fireEvent.click(await screen.findByRole('button', { name: 'Odebrat' }));
    expect(posted).toEqual([]);
    await answer('Odebrat');
    expect(await screen.findByRole('button', { name: 'Propojit s panelem' })).toBeTruthy();
    expect(posted).toEqual([['hosting_link_delete', { asset_id: 42 }]]);
  });
});

describe('zapnutí serveru', () => {
  const autoBox = () => screen.getByRole('checkbox', { name: 'Zapínat server automaticky' }) as HTMLInputElement;

  it('tlačítko je jen u serveru, který panel hlásí jako vypnutý, a pošle jediný příkaz', async () => {
    const posted = stubApi({
      hosting_link: [{ body: { link: tested({ state: 'online' }) } }],
      hosting_link_test: [{ body: { link: tested({ state: 'offline' }) } }],
      hosting_start: [
        { body: { link: tested({ state: 'offline', starts: [attempt({ by: 'admin', at: minutesAgo(0) })] }) } },
      ],
    });
    renderSection();
    await screen.findByText(/podle panelu zapnutý/);
    expect(screen.queryByRole('button', { name: 'Zapnout server' })).toBeNull();
    click('Vyzkoušet spojení');
    fireEvent.click(await screen.findByRole('button', { name: 'Zapnout server' }));
    expect(await screen.findByText(/^před \d+ s, správce: panel příkaz přijal, server se zatím neozval$/)).toBeTruthy();
    expect(posted).toEqual([
      ['hosting_link_test', { asset_id: 42 }],
      ['hosting_start', { asset_id: 42 }],
    ]);
  });

  it('druhý příkaz příliš brzo: server řekne proč a stav zůstane', async () => {
    stubApi({
      hosting_link: [{ body: { link: tested({ state: 'offline' }) } }],
      hosting_start: [
        { status: 409, body: { error: 'Příkaz k zapnutí odešel před chvílí. Další půjde poslat za minutu.' } },
      ],
    });
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Zapnout server' }));
    expect((await screen.findByRole('alert')).textContent).toContain('Další půjde poslat za minutu.');
    expect(screen.getByText(/podle panelu vypnutý/)).toBeTruthy();
  });

  it.each([
    [attempt({ backAt: minutesAgo(3) }), 'před 5 min, monitoring: server se ozval po 2 min'],
    [attempt({ at: minutesAgo(3), by: 'admin' }), 'před 3 min, správce: panel příkaz přijal, server se zatím neozval'],
    [attempt({ by: 'user', user: 'maro', backAt: minutesAgo(3) }), 'před 5 min, maro: server se ozval po 2 min'],
    [attempt({ by: 'user', error: 'refused' }), 'před 5 min, smazaný účet: příkaz neprošel'],
    [attempt({ at: minutesAgo(120) }), 'před 2 h, monitoring: panel příkaz přijal, server se do hodiny neozval'],
    [attempt({ error: 'refused', detail: 'VPS is locked' }), 'před 5 min, monitoring: příkaz neprošel (VPS is locked)'],
    [attempt({ error: 'unreachable' }), 'před 5 min, monitoring: příkaz neprošel'],
  ])('pokus %o řekne, kdo ho poslal a jak dopadl', async (start, words) => {
    stubApi({ hosting_link: [{ body: { link: tested({ state: 'online', starts: [start] }) } }] });
    renderSection();
    expect(await screen.findByText(words)).toBeTruthy();
  });

  it('automatické zapínání jde povolit až po zkoušce a platí to, co odpověděl server', async () => {
    const posted = stubApi({
      hosting_link: [{ body: { link: link() } }],
      hosting_link_test: [{ body: { link: tested({ state: 'online' }) } }],
      hosting_auto_start: [
        { body: { link: tested({ state: 'online', autoStart: true }) } },
        { status: 500, body: { error: 'Chyba databáze' } },
      ],
    });
    renderSection();
    await screen.findByText(/zatím nikdo nevyzkoušel/);
    expect(autoBox().disabled).toBe(true);
    expect(screen.getByText('Půjde povolit, až projde zkouška spojení.')).toBeTruthy();
    click('Vyzkoušet spojení');
    await screen.findByText(/nejvýš třikrát za 24 hodin/);
    fireEvent.click(autoBox());
    await waitFor(() => expect(autoBox().checked).toBe(true));
    // Not stored, so it must not look switched off.
    fireEvent.click(autoBox());
    expect((await screen.findByRole('alert')).textContent).toContain('Chyba databáze');
    expect(autoBox().checked).toBe(true);
    expect(posted.slice(1)).toEqual([
      ['hosting_auto_start', { asset_id: 42, enabled: true }],
      ['hosting_auto_start', { asset_id: 42, enabled: false }],
    ]);
  });

  it('povolené zapínání jde zakázat i ve chvíli, kdy panel neodpovídá', async () => {
    stubApi({ hosting_link: [{ body: { link: tested({ error: 'unreachable', autoStart: true }) } }] });
    renderSection();
    await screen.findByText(/nejde připojit/);
    expect([autoBox().checked, autoBox().disabled]).toEqual([true, false]);
  });
});

describe('kdo další smí server zapnout', () => {
  const people = [
    { id: 7, name: 'avvi', mayStart: false },
    { id: 9, name: 'maro', mayStart: true },
  ];
  const box = (name: string) => screen.getByRole('checkbox', { name }) as HTMLInputElement;
  const boxes = () => ['avvi', 'maro'].map((name) => [box(name).checked, box(name).disabled]);

  it('povolí i zakáže zaškrtnutím a platí to, co odpověděl server', async () => {
    const posted = stubApi({
      hosting_link: [{ body: { link: tested({ state: 'online', people }) } }],
      hosting_start_allow: [
        { body: { link: tested({ state: 'online', people: people.map((p) => ({ ...p, mayStart: true })) }) } },
        { status: 500, body: { error: 'Chyba databáze' } },
      ],
    });
    renderSection();
    expect(await screen.findByRole('group', { name: 'Kdo další smí server zapnout' })).toBeTruthy();
    expect(screen.getByText(/Vypnout ho nemůže\..*tři pokusy za 24 hodin/)).toBeTruthy();
    expect(boxes()).toEqual([
      [false, false],
      [true, false],
    ]);
    fireEvent.click(box('avvi'));
    await waitFor(() => expect(box('avvi').checked).toBe(true));
    // Not stored, so it must not look forbidden.
    fireEvent.click(box('maro'));
    expect((await screen.findByRole('alert')).textContent).toContain('Chyba databáze');
    expect(box('maro').checked).toBe(true);
    expect(posted).toEqual([
      ['hosting_start_allow', { asset_id: 42, user_id: 7, allowed: true }],
      ['hosting_start_allow', { asset_id: 42, user_id: 9, allowed: false }],
    ]);
  });

  it('dokud propojení nefunguje, jde jen zakazovat', async () => {
    stubApi({ hosting_link: [{ body: { link: tested({ error: 'refused', autoStart: true, people }) } }] });
    renderSection();
    await screen.findByText(/Panel dotaz odmítl/);
    expect(boxes()).toEqual([
      [false, true],
      [true, false],
    ]);
    // Once, for the people. The automatic start is on and can only be switched off.
    expect(screen.getAllByText('Půjde povolit, až projde zkouška spojení.')).toHaveLength(1);
  });

  it('když zařízení nevidí nikdo další, řekne, kde se přístup dává', async () => {
    stubApi({ hosting_link: [{ body: { link: tested({ state: 'online' }) } }] });
    renderSection();
    expect(await screen.findByText(/^Zatím nikdo, zařízení vidí jen správci\./)).toBeTruthy();
    expect(screen.getAllByRole('checkbox')).toHaveLength(1);
  });
});

describe('na stránce zařízení ve výpadku', () => {
  const renderPower = (since: string | null = minutesAgo(10)) =>
    render(
      <LanguageProvider>
        <HostingPower assetId={42} since={since} />
      </LanguageProvider>
    );

  it('zařízení bez propojení nemá nic', async () => {
    stubApi({ hosting_link: [{ body: { link: null } }] });
    const { container } = renderPower();
    await waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(container.textContent).toBe('');
  });

  it('odpověď z doby před výpadkem se neukazuje, tlačítko ano', async () => {
    const posted = stubApi({
      hosting_link: [{ body: { link: { ...tested({ state: 'online' }), checkedAt: minutesAgo(600) } } }],
      hosting_start: [{ body: { link: tested({ state: 'online' }) } }],
    });
    renderPower();
    expect(await screen.findByText('Od začátku výpadku se panelu nikdo neptal.')).toBeTruthy();
    expect(screen.queryByText(/podle panelu zapnutý/)).toBeNull();
    click('Zapnout server');
    expect(await screen.findByText(/podle panelu zapnutý/)).toBeTruthy();
    expect(posted).toEqual([['hosting_start', { asset_id: 42 }]]);
  });

  it('odpověď z výpadku se ukáže i s pokusy', async () => {
    stubApi({
      hosting_link: [
        { body: { link: { ...tested({ state: 'offline', starts: [attempt()] }), checkedAt: minutesAgo(1) } } },
      ],
    });
    renderPower();
    expect(await screen.findByText('Server je podle panelu vypnutý.')).toBeTruthy();
    expect(screen.getByText(/server se zatím neozval/)).toBeTruthy();
  });

  it.each<[string, Partial<HostingLink>, RegExp, RegExp]>([
    ['hned po přijatém příkazu', { checkedAt: minutesAgo(5) }, /^Panel příkaz přijal\. Server by se měl/, /vypnutý/],
    ['když se ho někdo zeptal znovu', { checkedAt: minutesAgo(1) }, /^Server je podle panelu vypnutý/, /Panel příkaz/],
    [
      'po čtvrthodině ticha',
      { checkedAt: minutesAgo(16), starts: [attempt({ at: minutesAgo(16) })] },
      /^Server je podle panelu vypnutý\.Zjištěno před 16 min/,
      /Panel příkaz/,
    ],
    [
      'když se server vrátil a zase spadl',
      { checkedAt: minutesAgo(5), starts: [attempt({ backAt: minutesAgo(3) })] },
      /^Server je podle panelu vypnutý/,
      /Panel příkaz/,
    ],
    [
      'po odmítnutém příkazu',
      { checkedAt: minutesAgo(5), starts: [attempt({ error: 'refused' })] },
      /^Server je podle panelu vypnutý/,
      /Panel příkaz/,
    ],
  ])('„vypnutý“ z doby před příkazem: %s', async (_, extra, says, never) => {
    stubApi({ hosting_link: [{ body: { link: link({ state: 'offline', starts: [attempt()], ...extra }) } }] });
    renderPower(minutesAgo(30));
    const status = await screen.findByRole('status');
    expect(status.textContent).toMatch(says);
    expect(status.textContent).not.toMatch(never);
  });

  it('nenačtené propojení se přizná a jde načíst znovu', async () => {
    stubApi({
      hosting_link: [
        { status: 500, body: { error: 'Chyba databáze' } },
        { body: { link: tested({ state: 'offline' }) } },
      ],
    });
    renderPower();
    expect((await screen.findByRole('alert')).textContent).toContain('Chyba databáze');
    click('Zkusit znovu');
    expect(await screen.findByRole('button', { name: 'Zapnout server' })).toBeTruthy();
  });
});
