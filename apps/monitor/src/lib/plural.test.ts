import { describe, expect, it } from 'vitest';
import { pluralForm, withCountedWords } from './plural';

describe('pluralForm', () => {
  it('gives Czech its three forms for whole counts', () => {
    expect([0, 1, 2, 4, 5, 11, 22].map((n) => pluralForm('cs', n))).toEqual([
      'other',
      'one',
      'few',
      'few',
      'other',
      'other',
      'other',
    ]);
  });

  it('gives English one and other', () => {
    expect([0, 1, 2, 5].map((n) => pluralForm('en', n))).toEqual(['other', 'one', 'other', 'other']);
  });
});

describe('withCountedWords', () => {
  const czech = 'za {days} {days:den|dny|dní}';
  const say = (lang: string, text: string, days: number | string) =>
    withCountedWords(lang, text, { days }).replace('{days}', String(days));

  it('puts the Czech word in the form its count takes', () => {
    expect([1, 2, 4, 5, 14, 22].map((n) => say('cs', czech, n))).toEqual([
      'za 1 den',
      'za 2 dny',
      'za 4 dny',
      'za 5 dní',
      'za 14 dní',
      'za 22 dní',
    ]);
  });

  it('takes two words as the English pair', () => {
    expect([0, 1, 2].map((n) => say('en', 'in {days} {days:day|days}', n))).toEqual([
      'in 0 days',
      'in 1 day',
      'in 2 days',
    ]);
  });

  it('changes the words around the count as well', () => {
    const text = '{n:Vybrán|Vybrány|Vybráno} {n:monitor|monitory|monitorů}';
    expect([1, 3, 7].map((n) => withCountedWords('cs', text, { n }))).toEqual([
      'Vybrán monitor',
      'Vybrány monitory',
      'Vybráno monitorů',
    ]);
  });

  it('never leaves the braces in the sentence', () => {
    expect(withCountedWords('cs', czech, {})).toBe('za {days} dní');
    expect(say('cs', czech, '—')).toBe('za — dní');
    expect(withCountedWords('cs', 'bez počtu {name}', { name: 'A|B' })).toBe('bez počtu {name}');
  });
});
