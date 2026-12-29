// @vitest-environment jsdom
import * as React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { appApi } from '@/api/app-api';
import type { OwnTelegram, TelegramAnswer } from '@/api/types';
import { LanguageProvider } from '@/context/language-context';
import { TelegramCard } from './telegram-card';

/**
 * Linking a chat has two halves: a link the app gets, and Start pressed in
 * Telegram, which only the server can learn of. The card asks it while the
 * code waits, says what is wrong with the bot, and never lets a message that
 * did not get through look like silence.
 */
const mocks = vi.hoisted(() => ({ turn: null as (() => void) | null, qr: vi.fn() }));

// The clock of the questions stands still until a test moves it.
vi.mock('@/lib/every-while-visible', () => ({
  everyWhileVisible: (run: () => void) => {
    mocks.turn = run;
    return () => {
      mocks.turn = null;
    };
  },
}));
vi.mock('qrcode', () => ({ toDataURL: mocks.qr }));

const URL = 'https://t.me/example_bot?start=0123456789abcdef0123456789abcdef';
const SOON = new Date(Date.now() + 900_000).toISOString();

const chat = (changes: Partial<OwnTelegram> = {}): OwnTelegram => ({
  bot: true,
  name: null,
  linkedAt: null,
  notifications: true,
  waitsUntil: null,
  shared: false,
  last: null,
  ...changes,
});
const linked = (changes: Partial<OwnTelegram> = {}) =>
  chat({ name: 'Jana (@jana_n)', linkedAt: '2026-12-20T10:00:00Z', ...changes });
const answer = (telegram: OwnTelegram, rest: Partial<TelegramAnswer> = {}): TelegramAnswer => ({
  telegram,
  url: null,
  problem: null,
  ...rest,
});

function show(telegram: OwnTelegram, isAdmin = false) {
  function Host() {
    const [state, setState] = React.useState(telegram);
    return <TelegramCard telegram={state} isAdmin={isAdmin} onChange={setState} />;
  }
  render(
    <LanguageProvider>
      <MemoryRouter>
        <Host />
      </MemoryRouter>
    </LanguageProvider>
  );
}

const button = (name: string) => screen.getByRole('button', { name });
/** The next question to the server, as the clock would ask it. */
const nextTurn = () => act(async () => mocks.turn?.());

beforeEach(() => {
  mocks.qr.mockResolvedValue('data:image/png;base64,QR');
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('TelegramCard', () => {
  it('offers no link without a bot and tells whose job it is', () => {
    show(chat({ bot: false }));
    expect(screen.getByText(/Správce tu zatím nenastavil bota/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Propojit Telegram' })).toBeNull();
    expect(screen.queryByRole('link')).toBeNull();
    cleanup();
    show(chat({ bot: false }), true);
    expect(screen.getByText(/Nejdřív uložte v Nastavení token bota/)).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Otevřít Nastavení' }).getAttribute('href')).toBe('/settings#telegram');
  });

  it('opens the bot, asks until Start came and then stops asking', async () => {
    vi.spyOn(appApi, 'startTelegramLink').mockResolvedValue(answer(chat({ waitsUntil: SOON }), { url: URL }));
    const check = vi.spyOn(appApi, 'checkTelegramLink').mockResolvedValue(answer(chat({ waitsUntil: SOON })));
    show(chat());
    fireEvent.click(button('Propojit Telegram'));

    const open = await screen.findByRole('link', { name: 'Otevřít Telegram' });
    expect(open.getAttribute('href')).toBe(URL);
    expect((await screen.findByRole('img', { name: /QR kód/ })).getAttribute('src')).toBe('data:image/png;base64,QR');
    expect(mocks.qr.mock.calls[0][0]).toBe(URL);
    expect(screen.getByText(/Čeká se na Start v Telegramu/)).toBeTruthy();

    check.mockResolvedValue(answer(linked()));
    await nextTurn();
    expect(await screen.findByText(/Telegram je propojený/)).toBeTruthy();
    expect(screen.getByText(/Jana \(@jana_n\)/)).toBeTruthy();
    expect(screen.queryByRole('link', { name: 'Otevřít Telegram' })).toBeNull();
    expect(mocks.turn).toBeNull();
  });

  it('keeps the link when the QR code cannot be drawn', async () => {
    mocks.qr.mockRejectedValue(new Error('gone'));
    vi.spyOn(appApi, 'startTelegramLink').mockResolvedValue(answer(chat({ waitsUntil: SOON }), { url: URL }));
    vi.spyOn(appApi, 'checkTelegramLink').mockResolvedValue(answer(chat({ waitsUntil: SOON })));
    show(chat());
    fireEvent.click(button('Propojit Telegram'));
    expect((await screen.findByRole('link', { name: 'Otevřít Telegram' })).getAttribute('href')).toBe(URL);
    await waitFor(() => expect(mocks.qr).toHaveBeenCalled());
    expect(screen.queryByRole('img')).toBeNull();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('asks at once when the page came back while a code waits', async () => {
    // A phone threw the page away when Telegram opened. Start was pressed there.
    vi.spyOn(appApi, 'checkTelegramLink').mockResolvedValue(answer(linked()));
    show(chat({ waitsUntil: SOON }));
    expect(await screen.findByText(/Telegram je propojený/)).toBeTruthy();
    expect(appApi.checkTelegramLink).toHaveBeenCalledTimes(1);
  });

  it('offers a new link to a page that does not know the one that waits', async () => {
    vi.spyOn(appApi, 'checkTelegramLink').mockResolvedValue(answer(chat({ waitsUntil: SOON })));
    vi.spyOn(appApi, 'startTelegramLink').mockResolvedValue(answer(chat({ waitsUntil: SOON }), { url: URL }));
    show(chat({ waitsUntil: SOON }));
    fireEvent.click(await screen.findByRole('button', { name: 'Vytvořit nový odkaz' }));
    expect((await screen.findByRole('link', { name: 'Otevřít Telegram' })).getAttribute('href')).toBe(URL);
  });

  it('says that nobody pressed Start in time', async () => {
    vi.spyOn(appApi, 'checkTelegramLink').mockResolvedValue(answer(chat()));
    show(chat({ waitsUntil: SOON }));
    expect(await screen.findByText(/Start nikdo nestiskl včas/)).toBeTruthy();
    expect(button('Propojit Telegram')).toBeTruthy();
  });

  it.each([
    ['token', /token bota nezná/],
    ['taken', /čte někdo jiný/],
    ['no_answer', /teď neodpovídá/],
  ] as const)('says why the bot is no use (%s) in place of a link', async (problem, text) => {
    vi.spyOn(appApi, 'startTelegramLink').mockResolvedValue(answer(chat(), { problem }));
    show(chat());
    fireEvent.click(button('Propojit Telegram'));
    expect((await screen.findByRole('alert')).textContent).toMatch(text);
    expect(screen.queryByRole('link', { name: 'Otevřít Telegram' })).toBeNull();
  });

  it('goes on asking after a question that failed and says so meanwhile', async () => {
    const check = vi.spyOn(appApi, 'checkTelegramLink').mockRejectedValue(new Error('HTTP 502'));
    show(chat({ waitsUntil: SOON }));
    expect((await screen.findByRole('alert')).textContent).toContain('HTTP 502');
    check.mockResolvedValue(answer(chat({ waitsUntil: SOON })));
    await nextTurn();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.getByText(/Čeká se na Start v Telegramu/)).toBeTruthy();
  });

  it('switches the messages off and back', async () => {
    const set = vi
      .spyOn(appApi, 'setTelegramSwitch')
      .mockImplementation((notifications) => Promise.resolve(answer(linked({ notifications }))));
    show(linked());
    const box = screen.getByLabelText<HTMLInputElement>('Posílat mi zprávy do Telegramu');
    expect(screen.getByText('Propojeno')).toBeTruthy();
    fireEvent.click(box);
    expect(await screen.findByText('Vypnuto')).toBeTruthy();
    expect(box.checked).toBe(false);
    fireEvent.click(box);
    await waitFor(() => expect(box.checked).toBe(true));
    expect(set.mock.calls).toEqual([[false], [true]]);
  });

  it('leaves the switch as it was when the server refused', async () => {
    vi.spyOn(appApi, 'setTelegramSwitch').mockRejectedValue(new Error('HTTP 500'));
    show(linked());
    const box = screen.getByLabelText<HTMLInputElement>('Posílat mi zprávy do Telegramu');
    fireEvent.click(box);
    expect((await screen.findByRole('alert')).textContent).toContain('HTTP 500');
    expect(box.checked).toBe(true);
  });

  it('praises a test message only when Telegram took it', async () => {
    const at = '2026-12-29T00:00:00Z';
    const test = vi
      .spyOn(appApi, 'testTelegram')
      .mockResolvedValue(answer(linked({ last: { result: 'sent', at, reason: null } })));
    show(linked());
    fireEvent.click(button('Poslat zkušební zprávu'));
    expect(await screen.findByText(/Podívejte se do chatu/)).toBeTruthy();

    test.mockResolvedValue(
      answer(linked({ last: { result: 'failed', at, reason: 'Forbidden: bot was blocked by the user' } }))
    );
    fireEvent.click(button('Poslat zkušební zprávu'));
    expect((await screen.findByRole('alert')).textContent).toContain('bot was blocked by the user');
    expect(screen.queryByText(/Podívejte se do chatu/)).toBeNull();
    expect(screen.getByText('Nedochází')).toBeTruthy();
  });

  it.each([
    ['Forbidden: bot was blocked by the user', /Odblokujte ho/, false],
    ['Bad Request: chat not found', /Propojte chat znovu/, true],
    ["Forbidden: bot can't initiate conversation with a user", /Propojte chat znovu/, true],
    ['Unauthorized', /token bota nezná/, false],
    ['Too Many Requests: retry after 5', /ukáže zkušební zpráva/, false],
  ])('says what to do about "%s"', (reason, advice, relink) => {
    show(linked({ last: { result: 'failed', at: '2026-12-28T10:00:00Z', reason } }));
    const alert = screen.getByRole('alert');
    expect(alert.textContent).toContain(reason);
    expect(alert.textContent).toMatch(advice);
    expect(screen.queryByRole('button', { name: 'Propojit znovu' }) !== null).toBe(relink);
  });

  it('does not say that a message without an answer arrived', () => {
    show(linked({ last: { result: 'unknown', at: '2026-12-28T10:00:00Z', reason: 'Operation timed out' } }));
    expect(screen.getByRole('alert').textContent).toMatch(/není jisté, jestli přišla/);
  });

  it('says that nothing comes when the bot is gone from the settings', () => {
    show(linked({ bot: false }), true);
    expect(screen.getByRole('alert').textContent).toMatch(/nic nechodí/);
    expect(screen.queryByRole('button', { name: 'Poslat zkušební zprávu' })).toBeNull();
    expect(button('Odpojit')).toBeTruthy();
  });

  it('explains a chat that is the shared one too', () => {
    show(linked({ shared: true }));
    expect(screen.getByText(/zároveň společný chat z Nastavení/)).toBeTruthy();
  });

  it('forgets the chat', async () => {
    vi.spyOn(appApi, 'unlinkTelegram').mockResolvedValue(answer(chat()));
    show(linked());
    fireEvent.click(button('Odpojit'));
    expect(await screen.findByRole('button', { name: 'Propojit Telegram' })).toBeTruthy();
    expect(screen.getByText('Nepropojeno')).toBeTruthy();
  });
});
