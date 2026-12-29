// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { ProfilePage } from './profile';

const json = (body: unknown, status = 200) =>
  Promise.resolve({
    ok: status < 400,
    status,
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  } as Response);

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

it('nenačtený profil jde zkusit znovu a chyba pak zmizí', async () => {
  let broken = true;
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('action=session')) {
        return json({
          authenticated: true,
          user: { id: 1, username: 'admin', email: 'ja@example.com', role: 'admin' },
          csrfToken: 't',
          loginUrl: '',
        });
      }
      if (url.includes('action=my_profile')) {
        return broken
          ? json({}, 500)
          : json({
              username: 'admin',
              email: 'ja@example.com',
              phone: null,
              whatsappApikeySet: false,
              smsNotifications: false,
              whatsappNotifications: false,
              emailLang: null,
              totpEnabled: false,
              oauthProvider: null,
            });
      }
      return json({ subscriptions: [] });
    })
  );
  render(
    <LanguageProvider>
      <MemoryRouter>
        <ProfilePage />
      </MemoryRouter>
    </LanguageProvider>
  );
  expect(await screen.findByText('Profil se nepodařilo načíst.')).toBeTruthy();

  broken = false;
  fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
  expect(await screen.findByDisplayValue('ja@example.com')).toBeTruthy();
  expect(screen.queryByText('Profil se nepodařilo načíst.')).toBeNull();
});
