import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import {
  DICTIONARY_HEAD,
  ENGLISH_ID,
  otherSources,
  saidByCode,
  splitDictionary,
  type DictionarySplit,
} from '../../scripts/i18n-split';
import { addEnglish } from './english-half';

/**
 * The production build splits the dictionary by language (PA-5). These tests
 * run the split on the real language-context.tsx, so a change to its layout
 * fails here and not in a build nobody looked at.
 */
const file = join(__dirname, 'language-context.tsx');
const source = readFileSync(file, 'utf8');

/** The dictionary as the app starts with it, and its source text. */
function czechOf(split: DictionarySplit) {
  const head = split.code.indexOf(DICTIONARY_HEAD) + DICTIONARY_HEAD.length;
  const dictionary = split.code.slice(head, split.code.indexOf(';\n', head));
  return { dictionary, czech: new Function(`return ${dictionary}`)() as Record<string, { cs: string }> };
}

describe('rozdělení slovníku podle jazyka při buildu (PA-5)', () => {
  it('česká půlka zůstane v modulu, anglická jde do vlastního chunku, žádný klíč se neztratí', () => {
    const split = splitDictionary(source);
    const { dictionary, czech } = czechOf(split);
    const english = JSON.parse(split.english) as Record<string, string>;
    expect(Object.keys(czech)).toEqual(Object.keys(english));
    expect(split.keys).toBeGreaterThan(2000);
    expect(czech['nav.dashboard']).toEqual({ cs: 'Přehled' });
    expect(english['nav.dashboard']).toBe('Dashboard');
    expect(Object.values(czech).every((entry) => !('en' in entry))).toBe(true);
    // Written flat: the object around every text would be 15 kB to download.
    expect(dictionary).toContain('"nav.dashboard":"Přehled"');
    // The loader imports the English chunk; nothing else of the module changes.
    expect(split.code).toContain(`import('${ENGLISH_ID}')`);
    expect(split.code).not.toContain('bk-i18n-split: the build puts');
    expect(split.code).toContain('export function prepareLanguage');
    // Entry by entry it would leave Czech what the Czech half does not have.
    expect(split.code).toContain('addEnglish(translations, english);');
    expect(split.code.length).toBeLessThan(source.length * 0.75);
  });

  it('větu, kterou kód říká sám, slovník neopakuje, a t() vrátí pořád totéž', () => {
    const others = otherSources(file);
    const full = czechOf(splitDictionary(source)).czech;
    const split = splitDictionary(source, others);
    const { czech } = czechOf(split);
    expect(others.length).toBeGreaterThan(200);
    expect(Object.keys(JSON.parse(split.english) as object)).toEqual(Object.keys(full));

    // What t() falls back to at every place that names a key without a text.
    expect(Object.keys(full).filter((key) => !czech[key]).length).toBeGreaterThan(2000);
    const text = `'(?:[^'\\\\\\n]|\\\\.)*'|"(?:[^"\\\\\\n]|\\\\.)*"`;
    const places = others.join('\n').matchAll(new RegExp(`'([\\w.-]+)'(?=(?:\\s*,\\s*(${text}))?)`, 'g'));
    const lost = Array.from(places)
      .filter(([, key]) => full[key] && !czech[key])
      .filter(([, key, said]) => !said || new Function(`return ${said}`)() !== full[key].cs)
      .map(([, key]) => key);
    expect(lost).toEqual([]);
    expect(Object.entries(czech).filter(([key, entry]) => entry.cs !== full[key].cs)).toEqual([]);
  });

  it.each([
    ['tatáž věta na jednom místě', `t('a.b', 'Věta')`, true],
    ['tatáž věta na dvou místech', `t('a.b', 'Věta') + t(\n  'a.b',\n  "Věta"\n)`, true],
    ['jiná věta', `t('a.b', 'Jiná věta')`, false],
    ['jednou stejná, podruhé jiná', `t('a.b', 'Věta') + t('a.b', 'Jiná věta')`, false],
    ['bez věty', `t('a.b')`, false],
    ['jednou s větou, podruhé bez ní', `t('a.b', 'Věta') + t('a.b')`, false],
    ['s čísly', `t('a.b', { n: 1 }, 'Věta')`, false],
    ['klíč v tabulce popisků', `t('a.b', 'Věta') + t(item.labelKey) // { labelKey: 'a.b' }`, false],
    ['klíč v uvozovkách tabulky', `t('a.b', 'Věta') + t(item["a.b"])`, false],
    ['klíč, který nikdo nejmenuje', `t('a.c', 'Věta')`, false],
  ])('%s', (_, code, left) => {
    expect(saidByCode([code], { 'a.b': 'Věta' }).has('a.b')).toBe(left);
  });

  it('anglická půlka přidá i klíč, který česká vynechala', () => {
    const dictionary = { 'a.b': { cs: 'Věta', en: '' } };
    addEnglish(dictionary, { 'a.b': 'Sentence', 'a.c': 'Another' });
    expect(dictionary).toEqual({ 'a.b': { cs: 'Věta', en: 'Sentence' }, 'a.c': { en: 'Another' } });
  });

  it('nečekaný tvar souboru build zastaví, ne tiše pokazí', () => {
    expect(() => splitDictionary(source.replace(DICTIONARY_HEAD, 'const dictionary = '))).toThrow(/header/);
    expect(() =>
      splitDictionary(
        source.replace("'nav.dashboard': { cs: 'Přehled', en: 'Dashboard' },", "'nav.dashboard': { cs: 'Přehled' },")
      )
    ).toThrow(/nav\.dashboard/);
    expect(() => splitDictionary(source.replace('// bk-i18n-split: the build puts', '// moved'))).toThrow(/stub/);
  });
});
