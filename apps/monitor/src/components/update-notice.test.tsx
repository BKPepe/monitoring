// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import type { UpdateStatus } from '@/api/types';
import { LanguageProvider } from '@/context/language-context';
import { UpdateLink, UpdatePanel } from './update-notice';

// Times without a zone are local ones, so the texts are the same everywhere.
const status = (over: Partial<UpdateStatus> = {}): UpdateStatus => ({
  running: 'v0.1.7-alpha',
  build: null,
  watched: true,
  newer: null,
  askedAt: '2026-12-28T09:05:00',
  answeredAt: '2026-12-28T09:05:00',
  problem: null,
  ...over,
});

let language: 'cs' | 'en';
beforeEach(() => {
  language = 'cs';
  vi.stubGlobal('localStorage', { getItem: () => language, setItem: () => {} });
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

function serve(body: unknown, code = 200) {
  vi.stubGlobal(
    'fetch',
    vi.fn(() =>
      Promise.resolve({ ok: code < 400, status: code, json: () => Promise.resolve(body) } as unknown as Response)
    )
  );
}

async function panel(body: unknown, code = 200) {
  serve(body, code);
  render(
    <LanguageProvider>
      <MemoryRouter>
        <UpdatePanel reveal={false} setReveal={() => {}}>
          <p>PŘEPÍNAČ</p>
        </UpdatePanel>
      </MemoryRouter>
    </LanguageProvider>
  );
  const shown = await screen.findByRole('region', {
    name: language === 'cs' ? 'Verze monitoringu' : 'Version of the monitoring',
  });
  await vi.waitFor(() => expect(shown.textContent).not.toContain('Zjišťuji'));
  return (shown.textContent ?? '').replaceAll('\u00a0', ' ').replaceAll('\u202f', ' ');
}

const link = (name: string) => screen.queryByRole('link', { name })?.getAttribute('href') ?? null;

describe('Verze monitoringu v Nastavení', () => {
  it('nová verze: která, co v ní je, odkud ji stáhnout a jak ji nahrát', async () => {
    const text = await panel(status({ newer: 'v0.1.8-alpha' }));
    expect(text).toContain('Vyšla verze v0.1.8-alpha');
    expect(text).toContain('Na serveru běží v0.1.7-alpha.');
    expect(text).not.toContain('Novější vydání není');
    expect(text).toContain('Zazálohujte databázi, stáhněte nový ZIP a složky status/ a app/ nahrajte přes ty staré.');
    expect(link('Co je v ní nového')).toBe('https://github.com/BKPepe/monitoring/releases/tag/v0.1.8-alpha');
    expect(link('Stáhnout ZIP')).toBe(
      'https://github.com/BKPepe/monitoring/releases/download/v0.1.8-alpha/bloodkings-monitoring.zip'
    );
    expect(text).toContain('PŘEPÍNAČ');
  });

  it('totéž anglicky', async () => {
    language = 'en';
    const text = await panel(status({ newer: 'v0.1.8-alpha' }));
    expect(text).toContain('Version v0.1.8-alpha is out');
    expect(text).toContain('The server runs v0.1.7-alpha.');
    expect(text).toContain('Back up the database, download the new ZIP and upload the folders status/ and app/');
    expect(text).toMatch(/GitHub last answered on 28 December 2026|GitHub last answered on .*2026/);
    expect(link('What is new in it')).toContain('/releases/tag/v0.1.8-alpha');
    expect(link('Download the ZIP')).toContain('/releases/download/v0.1.8-alpha/');
  });

  it('nejnovější verze: řekne to a kdy GitHub naposledy odpověděl, bez návodu', async () => {
    const text = await panel(status());
    expect(text).toContain('Na serveru běží v0.1.7-alpha. Novější vydání není.');
    expect(text).toContain('GitHub naposledy odpověděl 28. 12. 2026 9:05.');
    expect(text).not.toContain('Zazálohujte');
    expect(link('Stáhnout ZIP')).toBeNull();
  });

  it.each([
    ['refused', 'Poslední dotaz (28. 12. 2026 9:05) GitHub odmítl'],
    ['no_package', 'U nejnovějšího vydání zatím nebyl ZIP (28. 12. 2026 9:05).'],
    ['no_answer', 'Na poslední dotaz (28. 12. 2026 9:05) GitHub neodpověděl.'],
    // A reason of a newer server than the open page.
    ['something_new', 'Na poslední dotaz (28. 12. 2026 9:05) GitHub neodpověděl.'],
  ])('dotaz, který nevyšel (%s), není zpráva, že nic nového není', async (problem, expected) => {
    const text = await panel(status({ problem, answeredAt: '2026-12-27T09:05:00' }));
    expect(text).toContain(expected);
    expect(text).toContain('Na serveru běží v0.1.7-alpha.');
    expect(text).not.toContain('Novější vydání není');
  });

  it('o verzi, kterou už zná, řekne i po dotazu, který nevyšel', async () => {
    const text = await panel(status({ newer: 'v0.1.8-alpha', problem: 'refused' }));
    expect(text).toContain('Vyšla verze v0.1.8-alpha');
    expect(text).toContain('GitHub odmítl');
  });

  it('po instalaci, než se cron poprvé zeptá, neví nic', async () => {
    const text = await panel(status({ askedAt: null, answeredAt: null }));
    expect(text).toContain('Na nová vydání se server zeptá při příštím běhu cronu.');
    expect(text).not.toContain('Novější vydání není');
  });

  it('vypnuté: řekne, že se neptá, a přepínač zůstane', async () => {
    const text = await panel(status({ watched: false }));
    expect(text).toContain('Na nová vydání se server neptá.');
    expect(text).not.toContain('Novější vydání není');
    expect(text).toContain('PŘEPÍNAČ');
  });

  it('kopie ze zdrojového kódu: neptá se, takže ani nenabízí přepínač', async () => {
    const text = await panel(status({ running: null, build: '2026-12-28 · 43d78af', watched: false, askedAt: null }));
    expect(text).toContain('Na serveru běží kopie nahraná ze zdrojového kódu, na nová vydání se neptá.');
    expect(text).toContain('2026-12-28 · 43d78af');
    expect(text).not.toContain('PŘEPÍNAČ');
  });

  it.each([
    ['chyba serveru', {}, 500],
    ['odpověď jiného tvaru', { error: 'x' }, 200],
  ])('%s: řekne, že verzi nenačetla', async (_name, body, code) => {
    expect(await panel(body, code)).toContain('Verzi serveru se nepodařilo načíst.');
  });
});

describe('Řádek o nové verzi v postranním panelu', () => {
  const line = (newer: string | null, collapsed = false) =>
    render(
      <LanguageProvider>
        <MemoryRouter>
          <UpdateLink newer={newer} collapsed={collapsed} />
        </MemoryRouter>
      </LanguageProvider>
    );

  it('vede do Nastavení, na úzké liště má text v názvu', () => {
    line('v0.1.8-alpha');
    const wide = screen.getByRole('link', { name: 'Vyšla verze v0.1.8-alpha' });
    expect(wide.getAttribute('href')).toBe('/settings#update');
    expect(wide.textContent).toBe('Vyšla verze v0.1.8-alpha');
    cleanup();

    line('v0.1.8-alpha', true);
    const narrow = screen.getByRole('link', { name: 'Vyšla verze v0.1.8-alpha' });
    expect(narrow.textContent).toBe('');
    expect(narrow.getAttribute('title')).toBe('Vyšla verze v0.1.8-alpha');
  });

  it('bez nové verze tam není nic', () => {
    expect(line(null).container.textContent).toBe('');
    expect(screen.queryByRole('link')).toBeNull();
  });
});
