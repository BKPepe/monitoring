import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import type { Plugin } from 'vite';

/**
 * Splits the app's dictionary by language at build time (PA-5).
 *
 * src/context/language-context.tsx keeps every key as one { cs, en } pair:
 * the roles that write the app add both languages next to each other, and
 * several tests and scripts/check-dead-i18n.mjs read that file as text. But
 * a visitor reads one language, and the pairs made the dictionary the
 * largest piece of the first download (290 of the 800 kB budget).
 *
 * In the production build this plugin rewrites that one module: the Czech
 * half stays in it, written as { key: text } and put into the shape t() reads
 * when the app starts (an object around each of 3000 texts was 15 kB of the
 * first download), the English half becomes the virtual module
 * `virtual:bk-i18n-en`, which Rollup emits as its own chunk, and the stub
 * loadEnglishHalf() becomes its dynamic import. prepareLanguage() in the same
 * file fetches it before English is first shown, so t() stays synchronous.
 * Tests and the dev server never run this plugin (apply: 'build', and vitest
 * has its own config) and see the source as written.
 *
 * Most Czech texts stand in the code as well: t('key', 'text') falls back to
 * its own. Where every use of a key says the same as the dictionary, the
 * dictionary of the first download leaves it out. That was 160 kB of texts a
 * visitor downloaded for pages they had not opened (saidByCode).
 *
 * Anything unexpected - the dictionary header, its end or the stub not found
 * exactly once, an entry without both languages - fails the build instead of
 * shipping a half-translated app.
 */

export const DICTIONARY_HEAD = 'const translations: Record<string, { cs: string; en: string }> = ';
export const ENGLISH_ID = 'virtual:bk-i18n-en';
const STUB = `  // bk-i18n-split: the build puts the import of the English half here.
  return null;`;
const LOADER = `  return import('${ENGLISH_ID}').then((m) => m.default);`;

export interface DictionarySplit {
  /** The module with the Czech half and the real loader. */
  code: string;
  /** The English half as a JavaScript object literal: { key: text }. */
  english: string;
  keys: number;
}

const TEXT = `'(?:[^'\\\\\\n]|\\\\.)*'|"(?:[^"\\\\\\n]|\\\\.)*"`;
const NAMED = /(['"`])([\w-]+(?:\.[\w-]+)+)\1/g;
const SAID = new RegExp(`\\bt\\(\\s*'([^'\\n]+)'\\s*,\\s*(${TEXT})\\s*,?\\s*\\)`, 'g');

/**
 * The keys whose Czech text the code says itself: every place that names the
 * key is t('key', 'the same text'). One that also stands in a table of labels,
 * takes numbers or has another text somewhere is not among them.
 */
export function saidByCode(sources: string[], czech: Record<string, string>): Set<string> {
  const named = new Map<string, number>();
  const said = new Map<string, number>();
  const count = (counts: Map<string, number>, key: string) => counts.set(key, (counts.get(key) ?? 0) + 1);
  for (const source of sources) {
    for (const match of source.matchAll(NAMED)) count(named, match[2]);
    for (const [, key, text] of source.matchAll(SAID)) {
      if (new Function(`return ${text}`)() === czech[key]) count(said, key);
    }
  }
  return new Set([...said.keys()].filter((key) => said.get(key) === named.get(key)));
}

/** The text of every other module of the app, without the tests. */
export function otherSources(languageContext: string): string[] {
  const src = dirname(dirname(languageContext));
  return readdirSync(src, { recursive: true, encoding: 'utf8' })
    .filter((name) => /\.tsx?$/.test(name) && !/\.test\.tsx?$/.test(name) && !/language-context\.tsx$/.test(name))
    .map((name) => readFileSync(join(src, name), 'utf8'));
}

export function splitDictionary(source: string, others: string[] = []): DictionarySplit {
  const head = source.indexOf(DICTIONARY_HEAD);
  if (head < 0 || source.indexOf(DICTIONARY_HEAD, head + 1) >= 0) {
    throw new Error('i18n-split: the dictionary header is not in language-context.tsx exactly once');
  }
  const start = head + DICTIONARY_HEAD.length;
  const end = source.indexOf('\n};\n', start);
  if (end < 0) throw new Error('i18n-split: the end of the dictionary ("\\n};") was not found');
  const literal = source.slice(start, end + 2);

  // The literal is plain JavaScript (quoted strings and comments), written in
  // this repository and evaluated at build time only.
  const dictionary = new Function(`return (${literal});`)() as Record<string, { cs?: unknown; en?: unknown }>;
  const czech: Record<string, string> = {};
  const english: Record<string, string> = {};
  for (const [key, entry] of Object.entries(dictionary)) {
    if (typeof entry?.cs !== 'string' || typeof entry?.en !== 'string') {
      throw new Error(`i18n-split: "${key}" does not have both a cs and an en string`);
    }
    czech[key] = entry.cs;
    english[key] = entry.en;
  }
  for (const key of saidByCode([source.slice(0, start) + source.slice(end + 3), ...others], czech)) delete czech[key];

  const stubAt = source.indexOf(STUB);
  if (stubAt < end || source.indexOf(STUB, stubAt + 1) >= 0) {
    throw new Error('i18n-split: the loadEnglishHalf() stub is not in language-context.tsx exactly once');
  }
  const code =
    source.slice(0, start) +
    `Object.fromEntries(Object.entries(${JSON.stringify(czech)}).map(([key, cs]) => [key, { cs }]));` +
    source.slice(end + 3, stubAt) +
    LOADER +
    source.slice(stubAt + STUB.length);
  return { code, english: JSON.stringify(english), keys: Object.keys(english).length };
}

export function i18nSplit(): Plugin {
  let english: string | null = null;
  return {
    name: 'bk-i18n-split',
    apply: 'build',
    enforce: 'pre',
    transform(code, id) {
      if (!id.replace(/\\/g, '/').endsWith('/src/context/language-context.tsx')) return null;
      const split = splitDictionary(code, otherSources(id));
      english = split.english;
      return { code: split.code, map: null };
    },
    resolveId(id) {
      return id === ENGLISH_ID ? `\0${ENGLISH_ID}` : null;
    },
    load(id) {
      if (id !== `\0${ENGLISH_ID}`) return null;
      if (english === null) this.error('i18n-split: the English half was asked for before the dictionary was read');
      return `export default ${english};`;
    },
  };
}
