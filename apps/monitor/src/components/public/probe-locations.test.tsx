// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { ProbeLocations } from './probe-locations';

/**
 * R136: the panel counted every place and listed the first nine, silently.
 * The list is behind a closed line now, so opening it shows them all.
 */
const places = (n: number) =>
  Array.from({ length: n }, (_, i) => ({ location: `Místo ${i + 1}`, country: null, successRate: 100 }));

const now = Date.UTC(2026, 11, 29, 12);

afterEach(cleanup);

describe('Místa měření (R136)', () => {
  it('ukáže všechna místa naráz, žádné další tlačítko', () => {
    render(
      <LanguageProvider>
        <ProbeLocations now={now} regions={places(12)} />
      </LanguageProvider>
    );
    expect(screen.getAllByRole('listitem')).toHaveLength(12);
    expect(screen.queryByRole('button')).toBeNull();
  });

  it('jedna ztracená kontrola z dvaceti tisíc není 100 %, neznámý podíl je pomlčka', () => {
    render(
      <LanguageProvider>
        <ProbeLocations
          now={now}
          regions={[
            { location: 'Praha', country: 'CZ', successRate: 99.995 },
            { location: 'Brno', country: 'CZ', successRate: null },
          ]}
        />
      </LanguageProvider>
    );
    const [prague, brno] = screen.getAllByRole('listitem').map((li) => li.textContent);
    expect(prague).toContain('99,99 %');
    expect(brno).toContain('—');
  });

  it('místo, které přes hodinu neměřilo, řekne, kdy naposledy, ostatní o tom mlčí', () => {
    const ago = (minutes: number) => new Date(now - minutes * 60_000).toISOString();
    const at = { country: null, successRate: 100 };
    render(
      <LanguageProvider>
        <ProbeLocations
          now={now}
          regions={[
            { ...at, location: 'Praha (Hosting)', lastSeenIso: ago(21 * 24 * 60) },
            { ...at, location: 'Brno', lastSeenIso: ago(3 * 60) },
            { ...at, location: 'Plzeň (Hosting)', lastSeenIso: ago(59) },
            { ...at, location: 'Zlín', lastSeenIso: null },
            // What a server without the field sends.
            { ...at, location: 'Most' },
          ]}
        />
      </LanguageProvider>
    );
    expect(screen.getAllByRole('listitem').map((li) => li.textContent?.replace(/Úspěšné.*/, ''))).toEqual([
      'Prahanaposledy před 21 dny · Hosting',
      'Brnonaposledy před 3 hodinami',
      'PlzeňHosting',
      'Zlín',
      'Most',
    ]);
  });
});
