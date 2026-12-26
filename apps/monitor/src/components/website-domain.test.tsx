// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { setCsrfToken } from '@/api/app-api';
import type { Domain, DomainsResponse } from '@/api/types';
import { LanguageProvider } from '@/context/language-context';
import { DomainsFailed, useDomains, WebsiteDomain } from './website-domain';

/**
 * When the registration of a website's domain ends. Its registry says it, or
 * an administrator types it in, and an end nobody knows must not read as one
 * that is far away.
 */
const domain = (extra: Partial<Domain> = {}): Domain => ({
  name: 'example.cz',
  monitorIds: [1, 2],
  state: 'ok',
  endsOn: '2027-04-10',
  daysLeft: 106,
  watched: true,
  yearly: false,
  registry: 'ok',
  ...extra,
});
const answer = (domains: Domain[], alertDays = 30): DomainsResponse => ({ alertDays, domains });

type Reply = { status?: number; body: unknown };
/** Answers each action from its own queue, the last one for good, and keeps what was asked and posted. */
function stubApi(replies: Record<string, Reply[]>) {
  const asked: string[] = [];
  const posted: [string, unknown][] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const action = /action=(\w+)/.exec(String(input))?.[1] ?? '';
      if (init?.method === 'POST') posted.push([action, JSON.parse(String(init.body))]);
      else asked.push(action);
      const queue = replies[action];
      if (!queue) return Promise.reject(new Error(`unexpected ${action}`));
      const { status = 200, body } = queue.length > 1 ? queue.shift()! : queue[0];
      return Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve(body) } as Response);
    })
  );
  return { asked, posted };
}

/** Three websites as the page has them: 1 and 2 share a domain, 3 is on an IP address. */
function Page({ isAdmin = true, signedIn = true }) {
  const domains = useDomains(signedIn);
  return (
    <LanguageProvider>
      <DomainsFailed domains={domains} />
      {[1, 2, 3].map((id) => (
        <section key={id} aria-label={`web ${id}`}>
          <WebsiteDomain monitorId={id} domains={domains} isAdmin={isAdmin} />
        </section>
      ))}
    </LanguageProvider>
  );
}
// Hidden from readers while the dialog is open, there all the same.
const web = (id: number) => screen.getByRole('region', { name: `web ${id}`, hidden: true });
const line = (id: number) => web(id).textContent ?? '';

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  setCsrfToken('t');
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Konec registrace domény', () => {
  it.each([
    ['daleko', domain(), 'registrace končí 10. 4. 2027, zbývá dní: 106', 'text-muted-foreground'],
    [
      'blízko',
      domain({ state: 'ending', endsOn: '2026-12-25', daysLeft: 0 }),
      'registrace končí 25. 12. 2026, zbývá dní: 0',
      'text-warning',
    ],
    [
      'po konci, který nikdo nepotvrdil',
      domain({ state: 'ended', endsOn: '2026-12-24', daysLeft: -1, registry: 'no_answer' }),
      'registrace měla skončit 24. 12. 2026',
      'text-warning',
    ],
    [
      'po konci podle registru',
      domain({ state: 'expired', endsOn: '2026-12-24', daysLeft: -1 }),
      'registrace skončila 24. 12. 2026',
      'text-down',
    ],
    [
      'prodloužená jen registrem',
      domain({ state: 'renewing', endsOn: '2026-12-24', daysLeft: -1, registry: 'renewing' }),
      'registrace skončila 24. 12. 2026 a registr ji zatím sám prodloužil',
      'text-muted-foreground',
    ],
    [
      'zrušená v registru',
      domain({ state: 'deleted', endsOn: null, daysLeft: null, registry: 'deleted' }),
      'v registru je zrušená',
      'text-down',
    ],
    [
      'která už není v DNS',
      domain({ state: 'gone', endsOn: '2027-04-10', daysLeft: 106, registry: 'gone' }),
      'zmizela z DNS, registrace je zrušená nebo pozastavená',
      'text-down',
    ],
    [
      'nová',
      domain({ state: 'unknown', endsOn: null, daysLeft: null, registry: null }),
      'konec registrace se zjišťuje',
      'text-muted-foreground',
    ],
    [
      'bez data',
      domain({ state: 'unknown', endsOn: null, daysLeft: null, registry: 'no_service' }),
      'konec registrace není známý',
      'text-muted-foreground',
    ],
    [
      'nehlídaná',
      domain({ state: 'off', watched: false }),
      'registrace končí 10. 4. 2027, zbývá dní: 106, nehlídá se',
      'text-muted-foreground',
    ],
    [
      'nehlídaná a bez data',
      domain({ state: 'off', endsOn: null, daysLeft: null, registry: null }),
      'konec registrace není známý, nehlídá se',
      'text-muted-foreground',
    ],
  ])('%s: řekne to slovy a barvu má jen to, co hoří', async (_, given, words, tone) => {
    stubApi({ domains: [{ body: answer([given]) }] });
    render(<Page isAdmin={false} />);
    const text = await within(web(1)).findByText(words);
    expect(text.className.split(' ').filter((name) => name.startsWith('text-'))).toEqual([tone]);
    expect(line(1)).toBe(`Doménaexample.cz${words}`.replace('Doména', ' Doména'));
    // Its second website says the same, the one on an IP address nothing.
    expect(line(2)).toBe(line(1));
    expect(line(3)).toBe('');
    expect(screen.queryByRole('button')).toBeNull();
  });

  it('co registr neřekne, správce zadá a oba weby to hned ukážou', async () => {
    const saved = domain({ state: 'ending', endsOn: '2027-01-10', daysLeft: 16, registry: 'no_service' });
    const { asked, posted } = stubApi({
      domains: [{ body: answer([domain({ ...saved, state: 'unknown', endsOn: null, daysLeft: null })]) }],
      domain_save: [{ body: answer([saved]) }],
    });
    render(<Page />);
    const button = await within(web(2)).findByRole('button', { name: 'Konec registrace domény example.cz' });
    expect(button.textContent).toBe('Zadat datum');
    fireEvent.click(button);
    const dialog = screen.getByRole('dialog', { name: 'Doména example.cz' });
    expect(dialog.textContent).toContain('Správci dostanou zprávu 30 dní předem');
    const field = within(dialog).getByLabelText('Registrace končí') as HTMLInputElement;
    expect([field.type, field.value]).toEqual(['date', '']);
    expect((within(dialog).getByRole('checkbox') as HTMLInputElement).checked).toBe(true);
    fireEvent.change(field, { target: { value: '2027-01-10' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'Uložit změny' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(posted).toEqual([['domain_save', { name: 'example.cz', endsOn: '2027-01-10', watched: true }]]);
    expect(line(1)).toContain('registrace končí 10. 1. 2027, zbývá dní: 16');
    expect(line(2)).toBe(line(1));
    expect(within(web(1)).getByRole('button').textContent).toBe('Nastavit');
    // The answer of the save is the list, nothing is read again.
    expect(asked).toEqual(['domains']);
  });

  it('datum z registru se nezadává a uložení ho neposílá', async () => {
    const { posted } = stubApi({
      domains: [{ body: answer([domain()]) }],
      domain_save: [{ body: answer([domain({ state: 'off', watched: false })]) }],
    });
    render(<Page />);
    const button = await within(web(1)).findByRole('button');
    expect(button.textContent).toBe('Nastavit');
    fireEvent.click(button);
    const dialog = screen.getByRole('dialog');
    expect(dialog.textContent).toContain('Na konec registrace se monitoring jednou denně ptá registru domény.');
    expect(within(dialog).queryByLabelText('Registrace končí')).toBeNull();
    fireEvent.click(within(dialog).getByRole('checkbox'));
    fireEvent.click(within(dialog).getByRole('button', { name: 'Uložit změny' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(posted).toEqual([['domain_save', { name: 'example.cz', watched: false }]]);
    expect(line(1)).toContain('nehlídá se');
  });

  const unknown = { endsOn: null, daysLeft: null } as const;
  it.each([
    [
      'ještě neptaný registr',
      { state: 'unknown', registry: null, ...unknown },
      'Registru domény se monitoring teprve zeptá.',
      true,
    ],
    ['mlčící registr', { state: 'unknown', registry: 'no_answer', ...unknown }, 'Registr domény datum neřekl.', true],
    [
      'koncovka bez registru',
      { state: 'unknown', registry: 'no_service', ...unknown },
      'Registr domény datum neřekl.',
      true,
    ],
    [
      'koncovka, která se prodlužuje sama',
      { state: 'unknown', registry: 'no_service', yearly: true, ...unknown },
      'Když doména po tom dni v registru zůstane, datum se samo posune o rok.',
      true,
    ],
    [
      'táž koncovka, dokud se registru nikdo nezeptal',
      { state: 'unknown', registry: null, yearly: true, ...unknown },
      'Registru domény se monitoring teprve zeptá.',
      true,
    ],
    [
      'prodloužená registrem',
      { state: 'renewing', registry: 'renewing' },
      'Až bude prodloužení zaplacené, zadejte nové datum.',
      true,
    ],
    [
      'která už není v DNS',
      { state: 'gone', registry: 'gone', yearly: true },
      'Když ji zaregistrujete znovu, zadejte nové datum.',
      true,
    ],
    [
      'rušená registrem',
      { state: 'deleted', registry: 'deleted' },
      'Na konec registrace se monitoring jednou denně ptá',
      false,
    ],
    ['nehlídaná', { state: 'off', watched: false }, 'Dokud se doména nehlídá, monitoring se registru neptá.', false],
    [
      'nehlídaná bez data',
      { state: 'off', watched: false, registry: null, ...unknown },
      'Dokud se doména nehlídá',
      true,
    ],
  ] as [string, Partial<Domain>, string, boolean][])(
    'okénko, %s: řekne, odkud datum je',
    async (_, given, words, typed) => {
      stubApi({ domains: [{ body: answer([domain(given)]) }] });
      render(<Page />);
      fireEvent.click(await within(web(1)).findByRole('button'));
      const dialog = screen.getByRole('dialog');
      expect(dialog.textContent).toContain(words);
      const field = within(dialog).queryByLabelText('Registrace končí');
      expect(field !== null).toBe(typed);
      if (field)
        expect(document.getElementById(field.getAttribute('aria-describedby') ?? '')?.textContent).toContain(words);
    }
  );

  it('odmítnuté datum řekne proč, okénko zůstane a oprava projde', async () => {
    const { posted } = stubApi({
      domains: [{ body: answer([domain({ registry: 'no_service' })]) }],
      domain_save: [
        { status: 400, body: { error: 'Tohle datum už uplynulo.' } },
        { body: answer([domain({ state: 'off', watched: false })]) },
      ],
    });
    render(<Page />);
    fireEvent.click(await within(web(1)).findByRole('button'));
    const dialog = screen.getByRole('dialog');
    const field = within(dialog).getByLabelText('Registrace končí') as HTMLInputElement;
    expect(field.value).toBe('2027-04-10');
    fireEvent.change(field, { target: { value: '2026-01-01' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'Uložit změny' }));
    expect((await within(dialog).findByRole('alert')).textContent).toBe('Tohle datum už uplynulo.');
    expect(line(1)).toContain('registrace končí 10. 4. 2027');
    fireEvent.change(field, { target: { value: '2027-04-10' } });
    fireEvent.click(within(dialog).getByRole('checkbox'));
    fireEvent.click(within(dialog).getByRole('button', { name: 'Uložit změny' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(posted[1]).toEqual(['domain_save', { name: 'example.cz', endsOn: '2027-04-10', watched: false }]);
    expect(line(1)).toContain('nehlídá se');
  });

  it('když je hlídání vypnuté v nastavení, okénko to řekne', async () => {
    stubApi({ domains: [{ body: answer([domain({ state: 'off' })], 0) }] });
    render(<Page />);
    fireEvent.click(await within(web(1)).findByRole('button'));
    const box = within(screen.getByRole('dialog')).getByRole('checkbox');
    expect(document.getElementById(box.getAttribute('aria-describedby') ?? '')?.textContent).toBe(
      'Upozornění na konec domén jsou teď vypnutá v nastavení, je tam 0 dní.'
    );
  });

  it('cizí odpověď s kódem 200 není seznam bez domén', async () => {
    stubApi({ domains: [{ body: {} }] });
    render(<Page />);
    expect((await screen.findByRole('alert')).textContent).toContain('se nepodařilo načíst (invalid answer)');
  });

  it('když se nenačtou, řekne to jednou a zkusí to znovu', async () => {
    stubApi({ domains: [{ status: 500, body: { error: 'domains_failed' } }, { body: answer([domain()]) }] });
    render(<Page />);
    expect((await screen.findByRole('alert')).textContent).toContain(
      'Konec registrace domén se nepodařilo načíst (domains_failed).'
    );
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    expect(await within(web(1)).findByText('example.cz')).toBeTruthy();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('nepřihlášený se na domény neptá', () => {
    const { asked } = stubApi({});
    render(<Page signedIn={false} />);
    expect(asked).toEqual([]);
    expect(line(1)).toBe('');
  });
});
