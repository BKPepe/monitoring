/**
 * The plural form a count takes, for choosing between enumerated translations.
 *
 * Czech has three forms that matter for whole counts - 1 výpadek, 2 výpadky,
 * 5 výpadků - and a label with only one form printed "3 Active Outage".
 * Fractions fall under "other"; nothing here counts halves.
 */
export type PluralForm = 'one' | 'few' | 'other';

export function pluralForm(lang: string, count: number): PluralForm {
  const rule = new Intl.PluralRules(lang === 'en' ? 'en' : 'cs').select(count);
  return rule === 'one' || rule === 'few' ? rule : 'other';
}

/** "{days:den|dny|dní}" - the word that goes with the count called days. */
const COUNTED_WORD = /\{(\w+):([^{}|]*)\|([^{}|]*)(?:\|([^{}|]*))?\}/g;

/**
 * Puts the right word next to a count: "za {days} {days:den|dny|dní}" reads
 * "za 1 den", "za 3 dny" and "za 14 dní". Two words are the English pair,
 * "{days:day|days}". A name without a number behind it takes the last word,
 * so a reader never sees the braces.
 */
export function withCountedWords(lang: string, text: string, values: Record<string, string | number>): string {
  return text.replace(COUNTED_WORD, (_, name: string, one: string, second: string, third?: string) => {
    const form = pluralForm(lang, Number(values[name]));
    if (form === 'one') return one;
    return form === 'few' || third === undefined ? second : third;
  });
}
