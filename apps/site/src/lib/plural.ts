/**
 * A number with its word. `forms` are the words for one, for two to four
 * (Czech counts them on their own) and for the rest: "1 uzel", "3 uzly",
 * "5 uzlů". English has the same word in the last two.
 */
export function counted(
  lang: 'en' | 'cs',
  n: number,
  [one, few, other]: readonly [one: string, few: string, other: string]
): string {
  const form = new Intl.PluralRules(lang).select(n);
  return `${n} ${form === 'one' ? one : form === 'few' ? few : other}`;
}
