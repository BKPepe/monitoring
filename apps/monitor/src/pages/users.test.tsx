// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { UsersPage } from './users';

/** The accounts and what each of them may see. A list that did not load is said and can be asked for again. */
vi.mock('@/api/use-session', () => ({
  useSession: () => ({
    session: { authenticated: true, user: { id: 1, role: 'admin' }, csrfToken: 't' },
    loading: false,
    isAdmin: true,
  }),
}));

const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const USER = { id: 2, username: 'marek', email: 'marek@example.test', phone: '', role: 'user', monitorIds: [1, 9] };
const MONITORS = [
  { id: 1, name: 'Hra', type: 'minecraft', target: 'mc.example.test', port: 25570, status: 'up' },
  { id: 2, name: 'Web', type: 'web', target: 'https://www.example.test', status: 'up' },
];
let users: () => Response;
let monitors: () => Response | Promise<Response>;

beforeEach(() => {
  users = () => json({ users: [USER] });
  monitors = () => json({ monitors: MONITORS });
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('action=users')) return users();
      if (url.includes('action=monitors')) return monitors();
      return json({ entries: [] });
    })
  );
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const show = () =>
  render(
    <LanguageProvider>
      <MemoryRouter>
        <UsersPage />
      </MemoryRouter>
    </LanguageProvider>
  );
const edit = async () => {
  fireEvent.click((await screen.findAllByRole('button', { name: 'Upravit marek' }))[0]);
  return within(await screen.findByRole('dialog'));
};

describe('Uživatelé', () => {
  it('nenačtený seznam účtů: chyba a nový pokus, po kterém zmizí', async () => {
    let fail = true;
    users = () => (fail ? json({ error: 'Databáze neodpovídá.' }, 500) : json({ users: [USER] }));
    show();
    const failed = await screen.findByText('Databáze neodpovídá.');
    expect(screen.queryByText('Načítám…')).toBeNull();
    fail = false;
    fireEvent.click(
      within(failed.closest('[role=alert]') as HTMLElement).getByRole('button', { name: 'Zkusit znovu' })
    );
    expect((await screen.findAllByText('marek')).length).toBeGreaterThan(0);
    expect(screen.queryByText('Databáze neodpovídá.')).toBeNull();
  });

  it('počet přiřazených monitorů počítá jen ty, které jsou v seznamu, a adresa je s portem', async () => {
    show();
    const dialog = await edit();
    // The other one is in the archive. The access to it stays, nobody sees it meanwhile.
    expect(await dialog.findByText('1 přiřazeno')).toBeTruthy();
    expect(dialog.getByText('mc.example.test:25570')).toBeTruthy();
    fireEvent.click(dialog.getByRole('checkbox', { name: /Web/ }));
    expect(dialog.getByText('2 přiřazeno')).toBeTruthy();
  });

  it('dokud seznam monitorů není, žádný počet se netvrdí, a nenačtený jde zkusit znovu', async () => {
    let fail = true;
    monitors = () => (fail ? json({ error: 'DB' }, 500) : json({ monitors: MONITORS }));
    show();
    const dialog = await edit();
    expect((await dialog.findByRole('alert')).textContent).toContain('Seznam monitorů se nepodařilo načíst.');
    expect(dialog.queryByText(/přiřazeno/)).toBeNull();
    fail = false;
    fireEvent.click(dialog.getByRole('button', { name: 'Zkusit znovu' }));
    expect(((await dialog.findByRole('checkbox', { name: /Hra/ })) as HTMLInputElement).checked).toBe(true);
    expect(dialog.queryByRole('alert')).toBeNull();
  });
});
