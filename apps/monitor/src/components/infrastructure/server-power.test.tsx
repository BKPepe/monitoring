// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { setCsrfToken } from '@/api/app-api';
import type { ServerPower, ServerPowerStart } from '@/api/types';
import { LanguageProvider } from '@/context/language-context';
import { ServerPowerBox } from './server-power';

/**
 * The box of a user who may switch a rented server on. What it offers is what
 * the server says a command would come to now, never a guess of the page, and
 * a refusal is told by the state that caused it.
 */
const minutesAgo = (n: number) => new Date(Date.now() - n * 60_000).toISOString();
const power = (extra: Partial<ServerPower> = {}): ServerPower => ({
  state: null,
  error: null,
  checkedAt: null,
  next: 'start',
  nextAt: null,
  starts: [],
  ...extra,
});
const sent = (extra: Partial<ServerPowerStart> = {}): ServerPowerStart => ({
  at: minutesAgo(5),
  by: 'you',
  error: null,
  backAt: null,
  ...extra,
});

type Answer = { status?: number; body: unknown };
const says = (extra: Partial<ServerPower> = {}): Answer => ({ body: { link: power(extra) } });
const unknown: Answer = { status: 404, body: { error: 'Zařízení nenalezeno.' } };
/** Answers each action from its own queue, the last one for good. Returns the actions as they came. */
function stubApi(answers: Record<string, Answer[]>) {
  const asked: string[] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const action = /action=(\w+)/.exec(String(input))?.[1] ?? '';
      asked.push(init?.method === 'POST' ? `${action} ${String(init.body)}` : action);
      const queue = answers[action] ?? [];
      const { status = 200, body } = queue.length > 1 ? queue.shift()! : queue[0];
      return Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve(body) } as Response);
    })
  );
  return asked;
}

const onBack = vi.fn();
const open = () =>
  render(
    <LanguageProvider>
      <ServerPowerBox assetId={42} onBack={onBack} />
    </LanguageProvider>
  );
const button = () => screen.queryByRole('button', { name: 'Zapnout server' }) as HTMLButtonElement | null;
const told = () => screen.getByRole('status').textContent;
/** Lets the answers that are already on their way arrive. */
const settle = () => act(() => vi.advanceTimersByTimeAsync(0));
const halfMinute = () => act(() => vi.advanceTimersByTimeAsync(30_000));

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'setTimeout', 'clearTimeout', 'Date'] });
  vi.setSystemTime(new Date(2026, 11, 25, 18, 30));
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  setCsrfToken('token');
  onBack.mockClear();
});

afterEach(() => {
  cleanup();
  setCsrfToken(null);
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

describe('Zapnutí serveru uživatelem', () => {
  it.each<[Partial<ServerPower>, RegExp, boolean]>([
    [{ next: 'start' }, /zeptá se panelu hostingu, jestli je opravdu vypnutý/, true],
    [
      { next: 'wait', nextAt: new Date(2026, 11, 25, 18, 45).toISOString() },
      /^Další příkaz půjde poslat v 18:45\.$/,
      false,
    ],
    [
      { next: 'gave_up', nextAt: new Date(2026, 11, 26, 9, 5).toISOString() },
      /nejvýš třikrát za 24 hodin\. Další příkaz půjde poslat 26\. 12\. 9:05, správce/,
      false,
    ],
    [{ next: 'answers' }, /ještě něco ozvalo/, false],
    [{ next: 'maintenance' }, /má server v údržbě/, false],
    [{ next: 'fine' }, /žádnou potíž nevidí/, false],
  ])('stav %o řekne slovy, tlačítko jen když by příkaz odešel', async (state, words, clickable) => {
    stubApi({ server_power: [says(state)] });
    open();
    await settle();
    expect(screen.getByText(words)).toBeTruthy();
    expect(button() !== null).toBe(clickable);
  });

  it.each<[Partial<ServerPower>, RegExp, string]>([
    [{ state: 'offline' }, /^Server je podle panelu vypnutý\.$/, 'text-down'],
    [{ state: 'online' }, /server běží, takže zapnutí nepomůže/, 'text-warning'],
    [{ state: 'disabled' }, /zablokoval poskytovatel/, 'text-down'],
    [{ error: 'unavailable' }, /teď stav serveru neřekl/, 'text-warning'],
  ])('co řekl panel (%o), řekne slovy, barvou a kdy to bylo', async (said, words, tone) => {
    stubApi({ server_power: [says({ ...said, checkedAt: minutesAgo(3) })] });
    open();
    await settle();
    expect(screen.getByText(words).className).toContain(tone);
    expect(screen.getByText('Panelu se monitoring ptal před 3 min.')).toBeTruthy();
    expect(button()).not.toBeNull();
  });

  it('klik pošle jediný příkaz a ukáže, co z něj bylo', async () => {
    const asked = stubApi({
      server_power: [says()],
      server_power_on: [
        says({
          next: 'wait',
          nextAt: new Date(2026, 11, 25, 18, 45).toISOString(),
          starts: [sent({ at: minutesAgo(0) }), sent({ at: minutesAgo(600), by: 'user', error: 'unavailable' })],
        }),
      ],
    });
    open();
    await settle();
    fireEvent.click(button()!);
    expect(screen.getByText('Ptám se panelu…')).toBeTruthy();
    expect(button()?.disabled).toBe(true);
    await settle();
    expect(told()).toBe(
      'Panel příkaz přijal. Server by se měl ozvat během pár minut.Další příkaz půjde poslat v 18:45.'
    );
    expect(screen.getByText('před 0 s, vy: panel příkaz přijal, server se zatím neozval')).toBeTruthy();
    expect(screen.getByText('před 10 h, jiný uživatel: příkaz neprošel')).toBeTruthy();
    expect(button()).toBeNull();
    expect(asked).toEqual(['server_power', 'server_power_on {"asset_id":42}']);
  });

  /** What the server says, how many minutes ago the command was sent, whether it went wrong, and when the server was back. */
  it.each<[string, Partial<ServerPower>, [number, 'unavailable' | null, number?], RegExp, boolean]>([
    ['panel ho hlásí zapnutý', { state: 'online' }, [5, null], /^Panel příkaz přijal\./, false],
    ['panel ho hlásí pořád vypnutý', { state: 'offline' }, [5, null], /^Server je podle panelu vypnutý\./, true],
    ['panel neodpověděl', { error: 'unavailable' }, [5, null], /^Panel příkaz přijal\./, false],
    ['neprošel', { state: 'offline' }, [5, 'unavailable'], /^Příkaz neprošel\. Proč, to vidí správce\./, false],
    ['neprošel, a je to čtvrt hodiny', { state: 'offline', next: 'start' }, [16, 'unavailable'], /vypnutý\.$/, true],
    ['čtvrt hodiny ticho', { next: 'start' }, [16, null], /^Ze serveru se nic neozývá\./, false],
    ['vrátil se a zase spadl', {}, [9, null, 6], /^Další příkaz půjde poslat v/, false],
  ])('po příkazu: %s', async (_, extra, [minutes, error, back], words, asked) => {
    const checkedAt = extra.state || extra.error ? minutesAgo(1) : null;
    const start = sent({ at: minutesAgo(minutes), error, backAt: back ? minutesAgo(back) : null });
    stubApi({
      server_power: [says({ next: 'wait', checkedAt, starts: [start], ...extra })],
    });
    open();
    await settle();
    expect(told()).toMatch(words);
    expect(screen.queryByText(/^Panelu se monitoring ptal/) !== null).toBe(asked);
  });

  it('po zapnutí se ozvala jen část serveru: řekne to a stránka se načte hned, ne až bude všechno', async () => {
    stubApi({
      server_power: [
        says({ next: 'wait', starts: [sent()] }),
        says({ next: 'answers', starts: [sent()] }),
        says({ next: 'answers', starts: [sent({ backAt: minutesAgo(1) })] }),
        says({ next: 'fine', starts: [sent({ backAt: minutesAgo(1) })] }),
      ],
    });
    open();
    await settle();
    expect(onBack).not.toHaveBeenCalled();
    for (const times of [1, 1]) {
      await halfMinute();
      expect(told()).toBe('Server se po zapnutí ozval, některá služba na něm ale ještě neběží.');
      expect(onBack).toHaveBeenCalledTimes(times);
    }
    await halfMinute();
    expect(told()).toMatch(/žádnou potíž nevidí/);
    expect(onBack).toHaveBeenCalledTimes(2);
  });

  it.each([
    ['admin', 'správce'],
    ['cron', 'monitoring'],
  ] as const)('u příkazu, který poslal %s, je %s', async (by, who) => {
    stubApi({ server_power: [says({ starts: [sent({ by, backAt: minutesAgo(3) })] })] });
    open();
    await settle();
    expect(screen.getByText(`před 5 min, ${who}: server se ozval po 2 min`)).toBeTruthy();
  });

  it('odmítnutý klik řekne proč novým stavem, ne českou větou serveru', async () => {
    const asked = stubApi({
      server_power: [says(), says({ next: 'maintenance' })],
      server_power_on: [{ status: 409, body: { error: 'Server je v údržbě, teď ho zapnout nejde.' } }],
    });
    open();
    await settle();
    fireEvent.click(button()!);
    await settle();
    expect(screen.getByText('Správce má server v údržbě, zatím ho zapnout nejde.')).toBeTruthy();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(asked.map((action) => action.split(' ')[0])).toEqual(['server_power', 'server_power_on', 'server_power']);
  });

  it('kdo povolení nemá, neuvidí nic a dál se nikoho neptá', async () => {
    const asked = stubApi({ server_power: [unknown] });
    const { container } = open();
    await settle();
    await halfMinute();
    expect(container.textContent).toBe('');
    expect(asked).toHaveLength(1);
  });

  it('komu ho správce mezitím vzal, ten se to po kliknutí dozví', async () => {
    stubApi({ server_power: [says()], server_power_on: [unknown] });
    open();
    await settle();
    fireEvent.click(button()!);
    await settle();
    expect(screen.getByText('Tenhle server už zapnout nemůžete. Povolení dává správce.')).toBeTruthy();
    expect(button()).toBeNull();
  });

  it('chyba serveru se přizná a stav zůstane, bez stavu jde načíst znovu', async () => {
    const broken: Answer = { status: 500, body: { message: 'Stav serveru se nepodařilo načíst.' } };
    stubApi({ server_power: [broken, says({ state: 'offline' })], server_power_on: [broken] });
    open();
    await settle();
    expect(screen.getByRole('alert').textContent).toContain('Stav serveru se nepodařilo načíst.');
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    await settle();
    expect(screen.queryByRole('alert')).toBeNull();
    fireEvent.click(button()!);
    await settle();
    expect(screen.getByRole('alert').textContent).toBe('Stav serveru se nepodařilo načíst.');
    expect(screen.getByText('Server je podle panelu vypnutý.')).toBeTruthy();
    expect(button()?.disabled).toBe(false);
  });

  it('za výpadku se stav obnovuje sám, po návratu serveru to stránka jednou zjistí a dotazy skončí', async () => {
    const asked = stubApi({
      server_power: [
        says({ next: 'answers' }),
        says(),
        says({ next: 'fine', starts: [sent()] }),
        says({ next: 'fine', starts: [sent({ backAt: minutesAgo(2) })] }),
      ],
    });
    open();
    await settle();
    expect(button()).toBeNull();
    await halfMinute();
    expect(button()).not.toBeNull();
    expect(onBack).not.toHaveBeenCalled();
    // Back, but cron has not written it down yet.
    await halfMinute();
    expect(screen.getByText(/žádnou potíž nevidí/)).toBeTruthy();
    expect(screen.getByText(/server se zatím neozval/)).toBeTruthy();
    await halfMinute();
    expect(screen.getByText(/server se ozval po \d min/)).toBeTruthy();
    await halfMinute();
    await halfMinute();
    expect(asked).toHaveLength(4);
    expect(onBack).toHaveBeenCalledTimes(1);
  });

  it('server, kterému nic není, se sleduje jen zvolna a starý příkaz se neukazuje', async () => {
    const asked = stubApi({
      server_power: [says({ next: 'fine', starts: [sent({ at: minutesAgo(61) })] }), says({ next: 'start' })],
    });
    open();
    await settle();
    for (let i = 0; i < 3; i++) await halfMinute();
    expect(asked).toHaveLength(1);
    expect(screen.queryByText('Poslední pokusy o zapnutí')).toBeNull();
    expect(onBack).not.toHaveBeenCalled();
    // It has gone off meanwhile, and whoever sits over the page may switch it on.
    await halfMinute();
    expect(asked).toHaveLength(2);
    expect(button()).not.toBeNull();
  });

  it('během kliknutí se na stav nikdo neptá', async () => {
    let answer: (value: Response) => void = () => {};
    const asked: string[] = [];
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        asked.push(/action=(\w+)/.exec(String(input))?.[1] ?? '');
        return asked.length === 1
          ? Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(says().body) } as Response)
          : new Promise<Response>((resolve) => (answer = resolve));
      })
    );
    open();
    await settle();
    fireEvent.click(button()!);
    await halfMinute();
    expect(asked).toEqual(['server_power', 'server_power_on']);
    answer({ ok: true, status: 200, json: () => Promise.resolve(says({ next: 'answers' }).body) } as Response);
    await settle();
    expect(screen.getByText(/ještě něco ozvalo/)).toBeTruthy();
  });
});
