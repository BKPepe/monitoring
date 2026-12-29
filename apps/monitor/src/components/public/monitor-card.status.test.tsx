// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { PublicMonitorCard, type PublicMonitor } from './monitor-card';

/**
 * W2-5 / C-11 on the public row: the state speaks the shared status
 * vocabulary - maintenance blue, "waiting for the first data" a dashed ring
 * rather than the amber of an agent gone silent. The state is a word with a
 * dot beside it, the colour only repeats it.
 */
const base: PublicMonitor = {
  id: 2,
  name: 'E-shop',
  type: 'web',
  status: 'up',
  category: null,
  responseMs: 120,
  lastCheck: '2026-09-23T10:00:00+02:00',
  lastStatusChange: null,
  details: null,
  assetId: null,
  cpu: null,
  ram: null,
  hdd: null,
};

function renderCard(monitor: Partial<PublicMonitor>) {
  vi.stubGlobal(
    'fetch',
    vi.fn(() =>
      Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ authenticated: false }) } as Response)
    )
  );
  return render(
    <LanguageProvider>
      <MemoryRouter>
        <ul>
          <PublicMonitorCard now={0} monitor={{ ...base, ...monitor }} uptime={[]} uptimePct={100} windows={null} />
        </ul>
      </MemoryRouter>
    </LanguageProvider>
  );
}

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

/** The state of the row: the word with its tone, the dot beside it. */
function rowState(word: string): { word: HTMLElement; dot: HTMLElement } {
  const el = screen.getByText(word, { selector: '[data-slot="state"]' });
  return { word: el, dot: el.querySelector('span') as HTMLElement };
}

describe('Veřejný řádek: stav mluví sdíleným slovníkem (PUB-11)', () => {
  it('údržba modře a jednou, výpadek červeně', () => {
    renderCard({ status: 'maintenance', statusKey: 'maintenance' });
    expect(rowState('Údržba').word.getAttribute('data-tone')).toBe('info');
    expect(rowState('Údržba').word.className).toContain('text-info');
    // One fact once: no second word about the maintenance beside the state.
    expect(screen.getAllByText('Údržba')).toHaveLength(1);
    cleanup();

    renderCard({ status: 'down', statusKey: 'down' });
    expect(rowState('Výpadek').word.getAttribute('data-tone')).toBe('down');
    expect(rowState('Výpadek').word.className).toContain('text-down');
  });

  it('co běží, má tiché slovo a jen zelenou tečku', () => {
    renderCard({ status: 'up', statusKey: 'up' });
    expect(rowState('Online').word.className).not.toMatch(/text-up|font-semibold/);
    expect(rowState('Online').dot.className).toContain('text-up');
  });

  it('první data čekají: šedá přerušovaná tečka, žádná žlutá', () => {
    renderCard({ status: 'unknown', lastCheck: null, statusKey: 'unknown_new' });
    const waiting = rowState('Čeká na data');
    expect(waiting.dot.className).toContain('border-dashed');
    expect(waiting.word.getAttribute('data-tone')).toBe('neutral');
    expect(waiting.word.className).not.toContain('text-warning');
  });

  it('agent mlčí: žlutě u toho, co vidí jen on, a starší server bez klíče se dopočítá', () => {
    renderCard({ status: 'unknown', statusKey: 'unknown_stale' });
    expect(rowState('Agent mlčí').word.getAttribute('data-tone')).toBe('warning');
    expect(screen.queryByText('Online')).toBeNull();
    cleanup();

    // No statusKey (older server) and never checked: waiting, not silent.
    renderCard({ status: 'unknown', lastCheck: null });
    expect(rowState('Čeká na data').word).toBeTruthy();
  });

  it('jak dlouho to trvá, říká jen u toho, co není v pořádku', () => {
    renderCard({ status: 'down', statusKey: 'down', sinceStatusChangeSeconds: 8400 });
    expect(rowState('Výpadek').word.textContent).toBe('Výpadek2 hodiny 20 minut');
    cleanup();
    renderCard({ status: 'up', statusKey: 'up', sinceStatusChangeSeconds: 8400 });
    expect(rowState('Online').word.textContent).toBe('Online');
  });
});

describe('PublicMonitorCard: odezva poslední kontroly', () => {
  it('je v detailu, a co nemá žádnou, nemá ani řádek', () => {
    renderCard({ responseMs: 1240 });
    expect(screen.queryByText('Odezva')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Rozbalit detail' }));
    expect(screen.getByText('Odezva').parentElement?.textContent).toMatch(/^Odezva1\s240 ms$/);
    cleanup();

    // The server sends none for a service that is down.
    renderCard({ status: 'down', statusKey: 'down', responseMs: null });
    fireEvent.click(screen.getByRole('button', { name: 'Rozbalit detail' }));
    expect(screen.getByText('Poslední kontrola')).toBeTruthy();
    expect(screen.queryByText('Odezva')).toBeNull();
  });
});

describe('PublicMonitorCard: limity hostingu v jazyce stránky (R305)', () => {
  it('anglická stránka nemá „Přenos“ ani „Inody“', () => {
    vi.stubGlobal('localStorage', { getItem: (k: string) => (k === 'bk_lang' ? 'en' : null), setItem: () => {} });
    renderCard({
      details: {
        cpanel_stats: {
          bandwidth: { percent: 12, formatted: '1 GB / 100 GB' },
          inodes: { percent: 30, formatted: '30 000 / 100 000' },
        },
      },
    });
    fireEvent.click(screen.getByRole('button', { name: /Expand|Show detail|detail/i }));
    expect(screen.getByText('Bandwidth')).toBeTruthy();
    expect(screen.getByText('Inodes')).toBeTruthy();
    expect(screen.queryByText('Přenos')).toBeNull();
  });

  it('kolik je zabráno, píše česky s čárkou', () => {
    renderCard({
      details: {
        cpanel_stats: {
          disk: { percent: 2.9, used: 1.45 * 1024 ** 3, limit: 50 * 1024 ** 3, formatted: '1.45 GB / 50 GB' },
          inodes: { percent: 30, formatted: '30 000 / 100 000' },
        },
      },
    });
    fireEvent.click(screen.getByRole('button', { name: 'Rozbalit detail' }));
    expect(screen.getByText('1,45 GB / 50 GB').getAttribute('title')).toBe('1,45 GB / 50 GB');
    expect(screen.getByText('30 000 / 100 000')).toBeTruthy();
  });
});
