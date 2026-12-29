// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { requestReauth } from '@/api/reauth';
import { ReauthDialog } from './reauth-dialog';

/**
 * The dialog behind R356: it opens when a request needs a fresh password,
 * sends the password to action=reauth and tells the request whether to go
 * again. A wrong password keeps it open with the reason.
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

let sent: unknown[];

function stubReauth(...answers: Response[]) {
  sent = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((_input: RequestInfo | URL, init?: RequestInit) => {
      sent.push(JSON.parse(String(init?.body)));
      return Promise.resolve(answers.shift() ?? json({ success: true }));
    })
  );
}

async function openDialog() {
  render(
    <LanguageProvider>
      <ReauthDialog />
    </LanguageProvider>
  );
  let asked!: Promise<boolean>;
  act(() => {
    asked = requestReauth();
  });
  await screen.findByText('Potvrďte heslo');
  const password = document.querySelector('input[type="password"]') as HTMLInputElement;
  return { asked, password };
}

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('ReauthDialog (R356)', () => {
  it('špatné heslo řekne a nechá otevřené, správné pustí požadavek dál', async () => {
    stubReauth(json({ error: 'Nesprávné heslo.' }, 400), json({ success: true }));
    const { asked, password } = await openDialog();
    const submit = screen.getByRole('button', { name: 'Potvrdit' }) as HTMLButtonElement;
    expect(submit.disabled).toBe(true);

    fireEvent.change(password, { target: { value: 'spatne' } });
    fireEvent.click(submit);
    await screen.findByText('Nesprávné heslo.');

    fireEvent.change(password, { target: { value: 'moje-heslo' } });
    fireEvent.click(submit);
    await expect(asked).resolves.toBe(true);
    expect(sent).toEqual([{ password: 'spatne' }, { password: 'moje-heslo' }]);
    await waitFor(() => expect(screen.queryByText('Potvrďte heslo')).toBeNull());
  });

  it('když heslo nejde ověřit, řekne to větou serveru a ne jeho kódem', async () => {
    stubReauth(json({ error: 'reauth', message: 'Databáze teď neodpovídá.' }, 500));
    const { password } = await openDialog();
    fireEvent.change(password, { target: { value: 'moje-heslo' } });
    fireEvent.click(screen.getByRole('button', { name: 'Potvrdit' }));
    expect(await screen.findByText('Databáze teď neodpovídá.')).toBeTruthy();
  });

  it('zrušení požadavek zastaví a heslo nikam nejde', async () => {
    stubReauth();
    const { asked } = await openDialog();
    fireEvent.click(screen.getByRole('button', { name: 'Zrušit' }));
    await expect(asked).resolves.toBe(false);
    expect(sent).toEqual([]);
  });
});
