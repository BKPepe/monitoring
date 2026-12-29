/** A text as it is compared in a search: small letters, no accents, so "sit" finds "Síť". */
export function plainText(text: string): string {
  return text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}
