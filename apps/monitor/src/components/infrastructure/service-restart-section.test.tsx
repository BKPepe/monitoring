// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { setCsrfToken } from '@/api/app-api';
import type { ServiceRestart, ServiceRestarts } from '@/api/types';
import { LanguageProvider } from '@/context/language-context';
import { AskDialog } from '@/components/ask-dialog';
import { DownServices, ServiceRestartSection } from './service-restart-section';

/**
 * The services a server lets be restarted: only those it offers, each with
 * the state its agent reported, and a restart that says how far it got. An
 * agent that is silent must not look like one that will come for it.
 */
const minutesAgo = (n: number) => new Date(Date.now() - n * 60_000).toISOString();
const restarted = (extra: Partial<ServiceRestart> = {}): ServiceRestart => ({
  service: 'teamspeak',
  automatic: false,
  at: minutesAgo(5),
  stage: 'done',
  message: null,
  ...extra,
});
const server = (extra: Partial<ServiceRestarts> = {}, seenAt: string | null = minutesAgo(2)): ServiceRestarts => ({
  agent: { monitorId: 7, name: 'Donald', seenAt },
  services: [
    { name: 'teamspeak', state: 'failed' },
    { name: 'nginx', state: 'active' },
  ],
  rule: null,
  restarts: [],
  ...extra,
});
const nothing: ServiceRestarts = { agent: null, services: [], rule: null, restarts: [] };

type Answer = { status?: number; body: unknown };
/** Answers each action from its own queue, the last one for good, and keeps what was asked and posted. */
function stubApi(answers: Record<string, Answer[]>) {
  const asked: string[] = [];
  const posted: [string, unknown][] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const action = /action=(\w+)/.exec(String(input))?.[1] ?? '';
      if (init?.method === 'POST') posted.push([action, JSON.parse(String(init.body))]);
      else asked.push(String(input).replace(/.*\?/, ''));
      const queue = answers[action];
      if (!queue) return Promise.reject(new Error(`unexpected ${action}`));
      const { status = 200, body } = queue.length > 1 ? queue.shift()! : queue[0];
      return Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve(body) } as Response);
    })
  );
  return { asked, posted };
}

const section = (type = 'teamspeak', hasAgent = true) =>
  render(
    <LanguageProvider>
      <ServiceRestartSection monitorId={42} type={type} hasAgent={hasAgent} />
      <AskDialog />
    </LanguageProvider>
  );
const button = (service: string) =>
  screen.getByRole('button', { name: `Restartovat službu ${service}` }) as HTMLButtonElement;
const rule = () => screen.getByLabelText('Když je tenhle monitor dole, restartovat') as HTMLSelectElement;
const lines = () => screen.getAllByRole('listitem').map((item) => item.textContent);
const answer = async (name: string) =>
  fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name }));
const settled = () => act(() => new Promise((resolve) => setTimeout(resolve, 0)));

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  setCsrfToken('token');
});

afterEach(() => {
  cleanup();
  setCsrfToken(null);
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('služby v nastavení monitoru', () => {
  it('server, který nic nepovolil: řekne, co přidat do agent.cfg, a nic nenabízí', async () => {
    const { asked } = stubApi({ service_restart: [{ body: nothing }] });
    const { container } = section();
    expect(await screen.findByText(/Tenhle zatím žádnou nepovolil/)).toBeTruthy();
    // Without the middle line the agent would let the server be rebooted too.
    expect(container.querySelector('pre')?.textContent).toBe(
      'REMOTE_ACTIONS_ENABLED="1"\nALLOWED_ACTIONS="restart_service"\nRESTART_SERVICES="teamspeak, nginx"'
    );
    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.queryByRole('combobox')).toBeNull();
    expect(asked).toEqual(['action=service_restart&monitor_id=42']);
  });

  it('monitor bez agenta nemá nic, dokud agent jeho zařízení něco nenabídne', async () => {
    stubApi({ service_restart: [{ body: nothing }] });
    const { container } = section('web', false);
    await settled();
    expect(container.textContent).toBe('');
    cleanup();
    stubApi({ service_restart: [{ body: server() }] });
    section('web', false);
    expect(await screen.findByText('Restart služeb')).toBeTruthy();
    expect(button('nginx').disabled).toBe(false);
  });

  it.each([
    ['active', 'běží', 'text-up'],
    ['reloading', 'běží, načítá si nastavení', 'text-up'],
    ['activating', 'právě startuje', 'text-warning'],
    ['deactivating', 'právě se zastavuje', 'text-warning'],
    ['exited', 'systemd u ní nevidí žádný běžící proces', 'text-warning'],
    ['inactive', 'neběží', 'text-down'],
    ['failed', 'spadla', 'text-down'],
    ['masked', 'je na serveru zakázaná, nejde spustit', 'text-warning'],
    ['missing', 'server takovou službu nemá', 'text-warning'],
    [null, 'stav nejde zjistit', 'text-muted-foreground'],
  ] as const)('stav %s řekne slovy a barvou', async (state, words, tone) => {
    stubApi({ service_restart: [{ body: server({ services: [{ name: 'teamspeak', state }] }) }] });
    section();
    expect((await screen.findByText(words)).className).toContain(tone);
    expect(screen.getByText('Podle hlášení agenta před 2 min.')).toBeTruthy();
    // What the server cannot start has no button.
    expect(screen.queryAllByRole('button')).toHaveLength(state === 'masked' || state === 'missing' ? 0 : 1);
  });

  it('restart se nejdřív zeptá, pošle jednu službu a do konce ji podruhé nepustí', async () => {
    const waiting = server({ restarts: [restarted({ stage: 'waiting', at: minutesAgo(0) })] });
    const { posted } = stubApi({ service_restart: [{ body: server() }], service_restart_now: [{ body: waiting }] });
    section();
    await screen.findByText('spadla');
    fireEvent.click(button('teamspeak'));
    await answer('Zrušit');
    expect(posted).toEqual([]);
    fireEvent.click(button('teamspeak'));
    await screen.findByRole('alertdialog', { name: 'Restartovat službu teamspeak?' });
    await answer('Restartovat');
    await waitFor(() => expect(button('teamspeak').disabled).toBe(true));
    await waitFor(() => expect(button('nginx').disabled).toBe(false));
    expect(posted).toEqual([['service_restart_now', { monitor_id: 42, service: 'teamspeak' }]]);
    expect(lines().at(-1)).toMatch(
      /^teamspeak, před \d+ s, správce: čeká na další hlášení agenta, obvykle do pěti minut$/
    );
    expect([button('teamspeak').disabled, button('nginx').disabled]).toEqual([true, false]);
  });

  it('dokud restart nedoběhne, ptá se dál, a potom už ne', async () => {
    vi.useFakeTimers();
    const { asked } = stubApi({
      service_restart: [
        { body: server({ restarts: [restarted({ stage: 'waiting' })] }) },
        { body: server({ restarts: [restarted({ stage: 'running' })] }) },
        { body: server({ restarts: [restarted({ message: "Služba 'teamspeak' byla restartována a běží" })] }) },
      ],
    });
    section();
    const said: (string | null)[] = [];
    for (const wait of [0, 30_000, 30_000, 120_000]) {
      await act(() => vi.advanceTimersByTimeAsync(wait));
      said.push(screen.getByRole('status').textContent);
    }
    expect(said).toEqual([
      'teamspeak: čeká na další hlášení agenta, obvykle do pěti minut',
      'teamspeak: agent ji právě restartuje',
      'teamspeak: restart proběhl',
      'teamspeak: restart proběhl',
    ]);
    expect(asked).toHaveLength(3);
  });

  it.each([
    [restarted(), 'teamspeak, před 5 min, správce: restart proběhl'],
    [
      restarted({ automatic: true, stage: 'failed', message: "Restart služby 'teamspeak' nedoběhl do dvou minut" }),
      "teamspeak, před 5 min, monitoring: restart se nepovedlRestart služby 'teamspeak' nedoběhl do dvou minut",
    ],
    [restarted({ stage: 'silent' }), 'teamspeak, před 5 min, správce: agent na pokyn neodpověděl'],
  ])('restart %o řekne, čí byl a jak dopadl', async (last, words) => {
    stubApi({ service_restart: [{ body: server({ restarts: [last] }) }] });
    section();
    await screen.findByText('Poslední restarty');
    expect(lines().at(-1)).toBe(words);
    expect(button('teamspeak').disabled).toBe(false);
  });

  it.each([
    [minutesAgo(20), /naposledy ozval před 20 min/],
    [null, /naposledy ozval \?/],
  ])('agent, který mlčí (%s), pokyn nedostane a je u toho proč', async (seenAt, words) => {
    stubApi({ service_restart: [{ body: server({}, seenAt) }] });
    section();
    expect(await screen.findByText(words)).toBeTruthy();
    expect([button('teamspeak').disabled, button('nginx').disabled]).toEqual([true, true]);
    expect(screen.getByText('běží').className).not.toContain('text-up');
    // What is restarted by itself can be set at any time.
    expect(rule().disabled).toBe(false);
  });

  it('automatický restart: vybraná služba platí, až ji potvrdí server', async () => {
    const { posted } = stubApi({
      service_restart: [{ body: server() }],
      service_restart_rule: [
        { body: server({ rule: 'teamspeak' }) },
        { status: 403, body: { error: 'Zadejte znovu heslo.', code: 'reauth_required' } },
        { body: server() },
      ],
    });
    section();
    await screen.findByText('spadla');
    expect(Array.from(rule().options, (o) => o.text)).toEqual(['nic', 'teamspeak', 'nginx']);
    expect(rule().value).toBe('');
    fireEvent.change(rule(), { target: { value: 'teamspeak' } });
    await waitFor(() => expect(rule().value).toBe('teamspeak'));
    await waitFor(() => expect(rule().disabled).toBe(false));
    fireEvent.change(rule(), { target: { value: 'nginx' } });
    expect((await screen.findByRole('alert')).textContent).toContain('Zadejte znovu heslo.');
    expect(rule().value).toBe('teamspeak');
    fireEvent.change(rule(), { target: { value: '' } });
    await waitFor(() => expect(rule().value).toBe(''));
    expect(screen.queryByRole('alert')).toBeNull();
    expect(posted.map(([, body]) => body)).toEqual([
      { monitor_id: 42, service: 'teamspeak' },
      { monitor_id: 42, service: 'nginx' },
      { monitor_id: 42, service: '' },
    ]);
  });

  it('služba, kterou server přestal nabízet, zůstane vidět a jde vypnout', async () => {
    stubApi({ service_restart: [{ body: { ...nothing, rule: 'mumble' } }] });
    section('port', false);
    expect(await screen.findByText(/Tenhle zatím žádnou nepovolil/)).toBeTruthy();
    expect(Array.from(rule().options, (o) => o.text)).toEqual(['nic', 'mumble (server ji teď nenabízí)']);
    expect(rule().value).toBe('mumble');
  });

  it('u monitoru celého serveru řekne, kdy kvůli službě vůbec spadne', async () => {
    stubApi({ service_restart: [{ body: server() }] });
    section('vps');
    expect(await screen.findByText(/máte její proces ve Sledovaných procesech/)).toBeTruthy();
    cleanup();
    section('teamspeak');
    await screen.findByText('spadla');
    expect(screen.queryByText(/máte její proces ve Sledovaných procesech/)).toBeNull();
  });

  it('nenačtené služby nejsou „žádné služby“ a jdou načíst znovu', async () => {
    stubApi({ service_restart: [{ status: 500, body: { error: 'Chyba databáze' } }, { body: server() }] });
    section('web', false);
    expect((await screen.findByRole('alert')).textContent).toContain('Chyba databáze');
    expect(screen.queryByText(/Tenhle zatím žádnou nepovolil/)).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    expect(await screen.findByText('spadla')).toBeTruthy();
    expect(screen.queryByRole('alert')).toBeNull();
  });
});

describe('na stránce monitoru ve výpadku', () => {
  const page = (serverId: number | null = null) =>
    render(
      <LanguageProvider>
        <MemoryRouter>
          <DownServices monitorId={42} serverId={serverId} />
        </MemoryRouter>
        <AskDialog />
      </LanguageProvider>
    );

  it('server, který nic nenabízí, tu nemá nic', async () => {
    stubApi({ service_restart: [{ body: nothing }] });
    const { container } = page();
    await settled();
    expect(container.textContent).toBe('');
  });

  it('kde by restart pomohl a server ho nepovolil, vede odkaz tam, kde se povoluje', async () => {
    stubApi({ service_restart: [{ body: nothing }] });
    const { container } = page(7);
    // Before the server has answered nobody knows.
    expect(container.textContent).toBe('');
    const link = await screen.findByRole('link', { name: 'Jak to povolit' });
    expect(link.getAttribute('href')).toBe('/infrastructure?edit=7&tab=advanced');
    cleanup();
    stubApi({ service_restart: [{ body: server() }] });
    page(7);
    expect(await screen.findByText('Restart služeb')).toBeTruthy();
    expect(screen.queryByRole('link')).toBeNull();
  });

  it('služby, jejich stav a restart, bez nastavení', async () => {
    const { posted } = stubApi({
      service_restart: [{ body: server() }],
      service_restart_now: [{ status: 409, body: { error: 'Restart téhle služby už běží nebo čeká na agenta.' } }],
    });
    page();
    expect(await screen.findByText('Restart služeb')).toBeTruthy();
    expect(screen.queryByRole('combobox')).toBeNull();
    fireEvent.click(button('teamspeak'));
    await answer('Restartovat');
    expect((await screen.findByRole('alert')).textContent).toContain('už běží nebo čeká na agenta');
    expect(posted).toEqual([['service_restart_now', { monitor_id: 42, service: 'teamspeak' }]]);
    expect(screen.getByText('spadla')).toBeTruthy();
  });

  it('když se služby nenačtou, je to vidět', async () => {
    stubApi({ service_restart: [{ status: 500, body: { error: 'Chyba databáze' } }] });
    page();
    expect((await screen.findByRole('alert')).textContent).toContain('Chyba databáze');
  });
});
