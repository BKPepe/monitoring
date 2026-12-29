// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { StatusPagesPage } from './status-pages';

/**
 * R4: the public page lists the public set only (scope=public). The editor
 * offered every monitor, so a page of two VPS (private by default) showed no
 * service and read "all online" while both machines were down.
 */
const mocks = vi.hoisted(() => ({ role: 'admin' }));
vi.mock('@/api/use-session', () => ({
  useSession: () => ({ session: { authenticated: true, user: { role: mocks.role } }, loading: false, error: null }),
}));

const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const monitor = (id: number, name: string, type: string, isPublic: boolean | undefined) => ({
  id,
  name,
  type,
  target: 'example.com',
  status: 'up',
  isPublic,
});

const MONITORS = {
  monitors: [
    monitor(1, 'E-shop', 'web', true),
    monitor(2, 'VPS Praha', 'vps', false),
    monitor(3, 'VPS Brno', 'vps', false),
    monitor(4, 'Starý server', 'web', undefined),
  ],
};
let pages: () => Response;
let monitors: () => Response | Promise<Response>;
let saved: Record<string, unknown> | null;
const withMonitors = (...lists: number[][]) =>
  json({
    pages: lists.map((monitorIds, i) => ({
      id: i + 1,
      title: `Stránka ${i + 1}`,
      slug: `s${i + 1}`,
      description: null,
      isPublic: true,
      monitorIds,
    })),
  });
const show = () =>
  render(
    <LanguageProvider>
      <MemoryRouter>
        <StatusPagesPage />
      </MemoryRouter>
    </LanguageProvider>
  );

beforeEach(() => {
  mocks.role = 'admin';
  pages = () => withMonitors([3]);
  monitors = () => json(MONITORS);
  saved = null;
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.includes('action=status_pages')) return pages();
      if (url.includes('action=public_subscribers')) return json({ subscribers: [] });
      if (url.includes('action=monitors')) return monitors();
      if (url.includes('action=save_status_page')) saved = JSON.parse(String(init?.body));
      return json({ success: true });
    })
  );
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Editor stavové stránky nabízí jen to, co veřejná stránka ukáže (R4)', () => {
  it('neveřejný monitor nejde vybrat a je označený; už vybraný jde odškrtnout; nápověda říká „veřejné“', async () => {
    show();
    fireEvent.click(await screen.findByRole('button', { name: 'Upravit' }));

    const pick = (name: RegExp) => screen.getByRole('checkbox', { name }) as HTMLInputElement;
    await screen.findByRole('checkbox', { name: /VPS Praha/ });
    expect(pick(/E-shop/).disabled).toBe(false);
    expect(pick(/VPS Praha/).disabled).toBe(true);
    // Already on the page: ticked and still changeable, so it can be removed.
    expect(pick(/VPS Brno/).checked).toBe(true);
    expect(pick(/VPS Brno/).disabled).toBe(false);
    // An older server without isPublic: nothing is known, nothing is refused.
    expect(pick(/Starý server/).disabled).toBe(false);
    expect(screen.getAllByText('neveřejný · vps')).toHaveLength(2);
    expect(screen.getByText(/stránka ukáže všechny veřejné monitory/)).toBeTruthy();

    fireEvent.click(pick(/VPS Brno/));
    expect(pick(/VPS Brno/).checked).toBe(false);
    expect(pick(/VPS Brno/).disabled).toBe(true);
  });
});

describe('Vybraný monitor, který už v seznamu není', () => {
  const edit = async () => fireEvent.click(await screen.findByRole('button', { name: 'Upravit' }));
  const save = async () => {
    fireEvent.click(screen.getByRole('button', { name: /^Uložit/ }));
    await waitFor(() => expect(saved).not.toBeNull());
    return saved!.monitorIds;
  };

  it('má svůj řádek a jde odškrtnout', async () => {
    pages = () => withMonitors([1, 12]);
    show();
    await edit();
    const gone = await screen.findByRole('checkbox', { name: /#12.*smazaný nebo v archivu/ });
    expect((gone as HTMLInputElement).checked).toBe(true);
    fireEvent.click(gone);
    expect(await save()).toEqual([1]);
  });

  it('sám se neztratí, z archivu se může vrátit', async () => {
    pages = () => withMonitors([1, 12]);
    show();
    await edit();
    await screen.findByRole('checkbox', { name: /#12/ });
    expect(await save()).toEqual([1, 12]);
  });

  it('nenačtený seznam nikoho za smazaného neprohlásí, řekne se a jde načíst znovu', async () => {
    let fail = true;
    monitors = () => (fail ? json({ error: 'DB' }, 500) : json(MONITORS));
    show();
    await edit();
    const dialog = within(screen.getByRole('dialog'));
    expect((await dialog.findByRole('alert')).textContent).toContain('Seznam monitorů se nepodařilo načíst.');
    expect(dialog.queryByText(/#3/)).toBeNull();
    fail = false;
    fireEvent.click(dialog.getByRole('button', { name: 'Zkusit znovu' }));
    expect(((await dialog.findByRole('checkbox', { name: /VPS Brno/ })) as HTMLInputElement).checked).toBe(true);
    expect(dialog.queryByRole('alert')).toBeNull();
  });

  it('než seznam dorazí, okno říká, že se načítá', async () => {
    monitors = () => new Promise<Response>(() => {});
    show();
    await edit();
    expect(within(screen.getByRole('dialog')).getByText('Načítám monitory…')).toBeTruthy();
    expect(screen.queryByText(/#3/)).toBeNull();
  });
});

describe('Karta stránky říká, kolik z vybraných monitorů je na ní vidět', () => {
  const lines = async () => {
    await screen.findByText('Stránka 1');
    return screen.getAllByText(/^(Vybrán|Na stránce|Zobrazuje)/).map((p) => p.textContent);
  };

  it('neveřejný, smazaný ani archivovaný tam není', async () => {
    pages = () => withMonitors([1, 4], [1, 2, 12], [3], []);
    show();
    await waitFor(async () =>
      expect(await lines()).toEqual([
        'Vybrány 2 monitory',
        'Na stránce je vidět 1 z 3 vybraných monitorů.',
        'Na stránce je vidět 0 z 1 vybraných monitorů.',
        'Zobrazuje všechny veřejné monitory',
      ])
    );
    // A page that shows nothing is a problem now, one that shows a part need not be.
    expect(screen.getByText(/vidět 0 z 1/).className).toContain('text-warning');
    for (const fine of [/vidět 1 z 3/, /^Zobrazuje všechny/]) {
      expect(screen.getByText(fine).className).not.toContain('text-warning');
    }
  });

  it('kdo všechny monitory nevidí, nebo je nenačetl, tomu se to netvrdí', async () => {
    mocks.role = 'user';
    show();
    expect(await lines()).toEqual(['Vybrán 1 monitor']);
    cleanup();
    mocks.role = 'admin';
    monitors = () => json({ error: 'DB' }, 500);
    show();
    expect(await lines()).toEqual(['Vybrán 1 monitor']);
  });
});

it.each([
  ['chyba serveru', json({ error: 'DB' }, 500)],
  ['odpověď bez seznamu', json({ ok: true })],
])('nenačtené stránky (%s): chyba a nový pokus místo věčného „Načítám…“', async (_, bad) => {
  let fail = true;
  pages = () => (fail ? bad : withMonitors([1]));
  show();
  expect((await screen.findByRole('alert')).textContent).toContain('Stavové stránky se nepodařilo načíst.');
  expect(screen.queryByText('Načítám…')).toBeNull();
  fail = false;
  fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
  expect(await screen.findByText('Stránka 1')).toBeTruthy();
  expect(screen.queryByRole('alert')).toBeNull();
});
