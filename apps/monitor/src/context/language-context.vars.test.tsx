// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { LanguageProvider, useLanguage } from './language-context';

function Probe({ value }: { value: string | number }) {
  const { t } = useLanguage();
  return <p>{t('test.vars_probe', { name: value }, 'Ahoj {name}!')}</p>;
}

describe('t() a hodnoty proměnných', () => {
  afterEach(cleanup);

  it('dosadí hodnotu doslova, i se znaky $& $$ $1', () => {
    render(
      <LanguageProvider>
        <Probe value="A$&B $$ $1 $`" />
      </LanguageProvider>
    );
    expect(screen.getByText(/^Ahoj/).textContent).toBe('Ahoj A$&B $$ $1 $`!');
  });

  it('číslo má v češtině desetinnou čárku, celé číslo a text zůstanou, jak jsou', () => {
    const said = (value: string | number) => {
      const { container, unmount } = render(
        <LanguageProvider>
          <Probe value={value} />
        </LanguageProvider>
      );
      const text = container.textContent;
      unmount();
      return text;
    };
    expect([9.5, -0.25, 2026, 65536, '0.1.18'].map(said)).toEqual([
      'Ahoj 9,5!',
      'Ahoj -0,25!',
      'Ahoj 2026!',
      'Ahoj 65536!',
      'Ahoj 0.1.18!',
    ]);
  });
});
