// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import type { OwnTelegram } from '@/api/types';
import { LanguageProvider } from '@/context/language-context';
import { ProfilePage } from './profile';

/**
 * A chat linked on the profile page brings its column to the subscriptions
 * below, without a reload of the page.
 */
const json = (body: unknown) =>
  Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) } as Response);

const NONE: OwnTelegram = {
  bot: true,
  name: null,
  linkedAt: null,
  notifications: true,
  waitsUntil: null,
  shared: false,
  last: null,
};

/** The server: Start has been pressed by the time it is asked. */
function stubApi(telegram: OwnTelegram | undefined) {
  let now = telegram;
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('action=session')) {
        return json({
          authenticated: true,
          user: { id: 1, username: 'jana', email: 'jana@example.com', role: 'user' },
          csrfToken: 't',
          loginUrl: '',
        });
      }
      if (url.includes('action=my_profile')) {
        return json({
          username: 'jana',
          email: 'jana@example.com',
          phone: null,
          whatsappApikeySet: false,
          smsNotifications: false,
          whatsappNotifications: false,
          emailLang: null,
          totpEnabled: false,
          oauthProvider: null,
          telegram: now,
        });
      }
      if (url.includes('action=telegram_link_start')) {
        now = { ...NONE, waitsUntil: new Date(Date.now() + 900_000).toISOString() };
        return json({ telegram: now, url: 'https://t.me/example_bot?start=0', problem: null });
      }
      if (url.includes('action=telegram_link_check')) {
        now = { ...NONE, name: 'Jana', linkedAt: '2026-12-29T00:00:00Z' };
        return json({ telegram: now, url: null, problem: null });
      }
      if (url.includes('action=telegram_switch')) {
        now = { ...now!, notifications: false };
        return json({ telegram: now, url: null, problem: null });
      }
      if (url.includes('action=get_subscriptions')) {
        const row = { id: 1, name: 'Web', email: 1, sms: 0, whatsapp: 0 };
        return json({ subscriptions: [now?.name ? { ...row, telegram: 1 } : row] });
      }
      return json({});
    })
  );
}

const page = () =>
  render(
    <LanguageProvider>
      <MemoryRouter>
        <ProfilePage />
      </MemoryRouter>
    </LanguageProvider>
  );

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('ProfilePage and Telegram', () => {
  it('links a chat, shows its column and says when its switch is off', async () => {
    stubApi(NONE);
    page();
    expect(await screen.findByLabelText('Web: E-mail')).toBeTruthy();
    expect(screen.queryByLabelText('Web: Telegram')).toBeNull();
    expect(screen.getByText('Jazyk e-mailů')).toBeTruthy();

    fireEvent.click(await screen.findByRole('button', { name: 'Propojit Telegram' }));
    expect((await screen.findByLabelText<HTMLInputElement>('Web: Telegram')).checked).toBe(true);
    expect(screen.getByText('Jazyk e-mailů a zpráv do Telegramu')).toBeTruthy();

    fireEvent.click(screen.getByLabelText('Posílat mi zprávy do Telegramu'));
    expect(await screen.findByText(/Telegram máte v profilu vypnutý/)).toBeTruthy();
  });

  it('has no such card on a server that does not know it', async () => {
    stubApi(undefined);
    page();
    expect(await screen.findByLabelText('Web: E-mail')).toBeTruthy();
    expect(screen.queryByText('Telegram')).toBeNull();
  });
});
