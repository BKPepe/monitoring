/**
 * Puts the English half of the dictionary, which came later, beside the Czech
 * one. Most of its keys are new there: the production build leaves out a Czech
 * text that the code says itself (scripts/i18n-split.ts).
 */
export function addEnglish(dictionary: Record<string, { cs: string; en: string }>, english: Record<string, string>) {
  for (const [key, en] of Object.entries(english)) dictionary[key] = { ...dictionary[key], en };
}
