// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { SetPasswordPage } from './set-password';

/**
 * An invitation is valid for 48 hours. Opened later it said "ask for a new one"
 * and gave no way to ask, although the form for a forgotten password sends one.
 */
const json = (status: number, body: unknown) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

async function save(answer: Response) {
  vi.stubGlobal('fetch', vi.fn().mockResolvedValue(answer));
  render(
    <LanguageProvider>
      <MemoryRouter initialEntries={['/set-password?token=abc']}>
        <SetPasswordPage />
      </MemoryRouter>
    </LanguageProvider>
  );
  fireEvent.change(screen.getByLabelText('Nové heslo'), { target: { value: 'dlouhe-heslo-1' } });
  fireEvent.change(screen.getByLabelText('Heslo znovu'), { target: { value: 'dlouhe-heslo-1' } });
  fireEvent.click(screen.getByRole('button', { name: 'Nastavit heslo' }));
}

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Nastavení hesla z odkazu', () => {
  it('odmítnutý odkaz řekne proč a vede k novému', async () => {
    await save(json(400, { error: 'Odkaz je neplatný nebo už vypršel. Požádejte o nový.', code: 'link_refused' }));
    expect(await screen.findByText('Odkaz je neplatný nebo už vypršel. Požádejte o nový.')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Poslat nový odkaz' }).getAttribute('href')).toBe('/setup?forgot=1');
    // The form would only be refused again.
    expect(screen.queryByLabelText('Nové heslo')).toBeNull();
  });

  it('jiná chyba nechá rozepsané heslo i formulář', async () => {
    await save(json(500, { error: 'Heslo se nepodařilo nastavit.' }));
    expect(await screen.findByText('Heslo se nepodařilo nastavit.')).toBeTruthy();
    expect((screen.getByLabelText('Nové heslo') as HTMLInputElement).value).toBe('dlouhe-heslo-1');
    expect(screen.queryByRole('link', { name: 'Poslat nový odkaz' })).toBeNull();
  });
});
