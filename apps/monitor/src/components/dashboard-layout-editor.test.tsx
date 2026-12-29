// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { DashboardLayoutEditor } from './dashboard-layout-editor';

/**
 * Save writes the list on screen. A catalogue that did not load leaves that
 * list empty, and saving it would replace the user's layout with nothing.
 */
const answer = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

const catalog = [{ key: 'monitors', label: 'Monitory', kind: 'panel', available: true, samples: null }];

function open(load: () => Promise<Response>) {
  const posts: unknown[] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((_url: RequestInfo | URL, init?: RequestInit) => {
      if (init?.method === 'POST') {
        posts.push(JSON.parse(String(init.body)));
        return Promise.resolve(answer({ success: true }));
      }
      return load();
    })
  );
  const saved = vi.fn();
  const closed = vi.fn();
  render(
    <LanguageProvider>
      <DashboardLayoutEditor open onClose={closed} onSaved={saved} />
    </LanguageProvider>
  );
  return { posts, saved, closed };
}

const saveButton = () => screen.getByRole('button', { name: /Uložit rozložení/ }) as HTMLButtonElement;

describe('DashboardLayoutEditor', () => {
  afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
  });

  it.each([
    ['a refused request', () => Promise.resolve(answer({ error: 'nope' }, 500))],
    ['a dead network', () => Promise.reject(new Error('offline'))],
    ['an answer with no catalogue', () => Promise.resolve(answer({ tiles: [] }))],
    ['an empty catalogue', () => Promise.resolve(answer({ catalog: [], tiles: [] }))],
  ])('says so and offers no save after %s', async (_name, load) => {
    const { posts } = open(load);
    await screen.findByText(/Rozložení se nepodařilo načíst/);
    expect(saveButton().disabled).toBe(true);
    fireEvent.click(saveButton());
    expect(posts).toEqual([]);
  });

  it('saves what the catalogue offered', async () => {
    const { posts, saved } = open(() =>
      Promise.resolve(answer({ catalog, tiles: [{ key: 'monitors', visible: false, size: 'normal' }] }))
    );
    await waitFor(() => expect(saveButton().disabled).toBe(false));
    fireEvent.click(screen.getByTitle('Zobrazit'));
    fireEvent.click(saveButton());
    await waitFor(() => expect(saved).toHaveBeenCalled());
    expect(posts).toEqual([{ tiles: [{ key: 'monitors', visible: true, size: 'normal' }] }]);
  });

  /** The server's catalogue in the server's order, which is not the order of the page. */
  const panel = (key: string) => ({ key, label: key, kind: 'panel', available: true, samples: null });
  const metric = (key: string) => ({ ...panel(key), kind: 'metric' });
  const all = [
    ...['health', 'attention', 'devices', 'monitors', 'alerts', 'insights', 'uptime_history', 'regions'].map(panel),
    metric('metric_cpu'),
  ];
  const DEFAULT_ON = ['attention', 'insights', 'devices', 'monitors', 'uptime_history'];
  const DEFAULT_OFF = ['health', 'alerts', 'regions', 'metric_cpu'];
  const load = (tiles: unknown[], offered: unknown[] = all) =>
    open(() => Promise.resolve(answer({ catalog: offered, tiles })));
  const rows = async () => {
    await waitFor(() => expect(saveButton().disabled).toBe(false));
    return screen.getAllByRole('listitem');
  };
  /** The names in their order, those switched off in brackets. */
  const list = async () =>
    (await rows()).map((row) => {
      const name = row.querySelector('.font-semibold')?.textContent;
      return within(row).queryByTitle('Skrýt') ? name : `(${name})`;
    });
  const byDefault = [...DEFAULT_ON, ...DEFAULT_OFF.map((key) => `(${key})`)];

  it('starts from the page as it is when nobody arranged it, and saving that writes nothing', async () => {
    const { posts, saved, closed } = load([]);
    expect(await list()).toEqual(byDefault);
    fireEvent.click(saveButton());
    await waitFor(() => expect(closed).toHaveBeenCalled());
    expect(posts).toEqual([]);
    expect(saved).toHaveBeenCalledWith([]);
  });

  it('a saved layout without a change is not written again', async () => {
    const tiles = [...all].reverse().map(({ key }) => ({ key, visible: true, size: 'normal' }));
    const { posts, saved, closed } = load(tiles);
    expect(await list()).toEqual(tiles.map(({ key }) => key));
    fireEvent.click(saveButton());
    await waitFor(() => expect(closed).toHaveBeenCalled());
    expect(posts).toEqual([]);
    expect(saved).toHaveBeenCalledWith(tiles);
  });

  it('the default layout is one click away and is saved as an empty list', async () => {
    const { posts, saved } = load([{ key: 'regions', visible: true, size: 'wide' }]);
    expect((await list())[0]).toBe('regions');
    const reset = screen.getByRole('button', { name: 'Výchozí rozložení' }) as HTMLButtonElement;
    fireEvent.click(reset);
    expect(await list()).toEqual(byDefault);
    // Nothing is written until it is saved, so Cancel still gives the old one back.
    expect(posts).toEqual([]);
    expect(reset.disabled).toBe(true);
    fireEvent.click(saveButton());
    await waitFor(() => expect(saved).toHaveBeenCalledWith([]));
    expect(posts).toEqual([{ tiles: [] }]);
  });

  it('every control of a row says which tile it is for', async () => {
    load([{ key: 'alerts', visible: true, size: 'wide' }], [panel('monitors'), panel('alerts')]);
    const names = (await rows()).map((row) =>
      within(row)
        .getAllByRole('button')
        .map((button) => button.getAttribute('aria-label'))
    );
    expect(names).toEqual([
      ['široká: alerts', 'Skrýt: alerts', 'Posunout výš: alerts', 'Posunout níž: alerts'],
      ['široká: monitors', 'Skrýt: monitors', 'Posunout výš: monitors', 'Posunout níž: monitors'],
    ]);
  });

  it('keeps the tiles of a machine that the catalogue does not name now', async () => {
    const tile = (key: string) => ({ key, visible: true, size: 'normal' });
    const { posts } = load(
      [tile('monitors'), tile('metric_cpu_12'), tile('alerts')],
      [panel('monitors'), panel('alerts')]
    );
    // It is not offered, and moving goes past it.
    expect(await list()).toEqual(['monitors', 'alerts']);
    const [first, last] = await rows();
    const button = (row: HTMLElement, name: string) => within(row).getByTitle(name) as HTMLButtonElement;
    expect(button(first, 'Posunout výš').disabled).toBe(true);
    expect(button(last, 'Posunout níž').disabled).toBe(true);
    fireEvent.click(button(last, 'Posunout výš'));
    expect(await list()).toEqual(['alerts', 'monitors']);
    fireEvent.click(button((await rows())[0], 'Skrýt'));
    expect(await list()).toEqual(['(alerts)', 'monitors']);
    fireEvent.click(saveButton());
    await waitFor(() => expect(posts).toHaveLength(1));
    const hidden = { ...tile('alerts'), visible: false };
    expect(posts).toEqual([{ tiles: [hidden, tile('metric_cpu_12'), tile('monitors')] }]);
  });
});
