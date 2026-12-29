// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, useLocation } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { ADMIN_NAV, PRIMARY_NAV } from './nav-config';
import { SearchCommand } from './search-command';

/**
 * The search knew the monitors from the moment the app was opened, days ago
 * sometimes. A new one was not found, and a list that did not load read as
 * „Nic nenalezeno.“ too.
 */
const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;
const monitor = (id: number, name: string) => ({ id, name, type: 'web', target: `m${id}.example.test` });

const NOTHING = 'Nic nenalezeno.';
const FAILED = 'Seznam monitorů se nepodařilo načíst.';
const LOADING = 'Načítám monitory…';

let monitors: () => Response | Promise<Response>;
beforeEach(() => {
  monitors = () => json({ monitors: [monitor(1, 'Síť v kanceláři')] });
  vi.stubGlobal(
    'fetch',
    vi.fn(() => Promise.resolve(monitors()))
  );
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

function Where() {
  return <output data-testid="where">{useLocation().pathname}</output>;
}
const start = (isAdmin = true) =>
  render(
    <LanguageProvider>
      <MemoryRouter>
        <SearchCommand isAdmin={isAdmin} />
        <Where />
      </MemoryRouter>
    </LanguageProvider>
  );
const openSearch = () => {
  fireEvent.click(screen.getByRole('button', { name: 'Hledat monitory, stránky…' }));
  return screen.getByRole('dialog');
};
const type = (value: string) => fireEvent.change(screen.getByRole('textbox'), { target: { value } });
const close = async () => {
  fireEvent.keyDown(screen.getByRole('textbox'), { key: 'Escape' });
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
};
/** The rows of the list, each with its name and the address on the right. */
const rows = () =>
  within(screen.getByRole('dialog'))
    .getAllByRole('button')
    .map((row) => row.textContent);

describe('Hledání', () => {
  it('na monitory se ptá při každém otevření, takže najde i ten nově přidaný', async () => {
    start();
    expect(fetch).not.toHaveBeenCalled();
    openSearch();
    await screen.findByText('Síť v kanceláři');
    await close();
    monitors = () => json({ monitors: [monitor(1, 'Síť v kanceláři'), monitor(2, 'Nový e-shop')] });
    openSearch();
    fireEvent.click(await screen.findByText('Nový e-shop'));
    expect(screen.getByTestId('where').textContent).toBe('/infrastructure/2');
  });

  it('seznam, který se nenačetl, není „nic nenalezeno“', async () => {
    let answer: (r: Response) => void = () => {};
    monitors = () => new Promise((resolve) => (answer = resolve));
    start();
    openSearch();
    type('xyz');
    expect(screen.getByText(LOADING)).toBeTruthy();
    expect(screen.queryByText(NOTHING)).toBeNull();
    answer(json({ error: 'x' }, 500));
    expect(await screen.findByText(FAILED)).toBeTruthy();
    expect(screen.queryByText(LOADING)).toBeNull();
    expect(screen.queryByText(NOTHING)).toBeNull();
    // Pages need no server.
    type('incidenty');
    expect(rows()).toEqual(['Incidenty/incidents']);

    await close();
    monitors = () => json({ monitors: [] });
    openSearch();
    type('xyz');
    expect(await screen.findByText(NOTHING)).toBeTruthy();
    expect(screen.queryByText(FAILED)).toBeNull();
  });

  it('najde i bez háčků a čárek a bez ohledu na velikost písmen', async () => {
    start();
    openSearch();
    await screen.findByText('Síť v kanceláři');
    type('SIT v kancelari');
    expect(rows()).toEqual(['Síť v kancelářim1.example.test']);
    type('sítě');
    expect(screen.getByText(NOTHING)).toBeTruthy();
  });

  it.each([true, false])('stránky jsou ty z menu, protokol kontrol a účet (správce: %s)', (isAdmin) => {
    monitors = () => new Promise(() => {});
    start(isAdmin);
    openSearch();
    const menu = [...PRIMARY_NAV, ...(isAdmin ? ADMIN_NAV : [])].map((item) => item.fallback + item.to);
    expect(rows()).toEqual([...menu, 'Protokol kontrol/incidents/checks', 'Můj účet/profile']);
  });

  it('šipky a Enter fungují, i když seznam přibyl až po stisku', async () => {
    let answer: (r: Response) => void = () => {};
    monitors = () => new Promise((resolve) => (answer = resolve));
    start();
    openSearch();
    type('kancel');
    fireEvent.keyDown(screen.getByRole('textbox'), { key: 'ArrowDown' });
    answer(json({ monitors: [monitor(1, 'Síť v kanceláři')] }));
    await screen.findByText('Síť v kanceláři');
    fireEvent.keyDown(screen.getByRole('textbox'), { key: 'Enter' });
    expect(screen.getByTestId('where').textContent).toBe('/infrastructure/1');
  });
});
