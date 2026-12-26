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

afterEach(cleanup);

describe('Místa měření (R136)', () => {
  it('ukáže všechna místa naráz, žádné další tlačítko', () => {
    render(
      <LanguageProvider>
        <ProbeLocations regions={places(12)} />
      </LanguageProvider>
    );
    expect(screen.getAllByRole('listitem')).toHaveLength(12);
    expect(screen.queryByRole('button')).toBeNull();
  });

  it('jedna ztracená kontrola z dvaceti tisíc není 100 %, neznámý podíl je pomlčka', () => {
    render(
      <LanguageProvider>
        <ProbeLocations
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
});
