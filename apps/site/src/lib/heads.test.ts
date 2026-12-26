import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { dicts } from '../i18n';

/**
 * What a search result shows of a page. The part of the title before the
 * brand has to fit in about 60 characters and the description in about 165,
 * the rest is cut off. Two pages with the same title compete with each other.
 */
const PAGES = fileURLToPath(new URL('../pages/', import.meta.url));

interface Head {
  page: string;
  title: string;
  description: string;
}

function headsOf(dir: string): Head[] {
  return readdirSync(PAGES + dir, { withFileTypes: true })
    .filter((entry) => entry.isFile() && entry.name.endsWith('.astro') && entry.name !== 'index.astro')
    .map((entry) => {
      const page = dir + entry.name;
      const found = /<Layout\s+title="([^"]+)"\s+description="([^"]+)"/.exec(readFileSync(PAGES + page, 'utf8'));
      if (!found) throw new Error(`${page} has no title and description`);
      return { page, title: found[1], description: found[2] };
    });
}

const heads: Head[] = [
  { page: 'index.astro', title: dicts.en.front.title, description: dicts.en.front.description },
  { page: 'cs/index.astro', title: dicts.cs.front.title, description: dicts.cs.front.description },
  ...headsOf(''),
  ...headsOf('cs/'),
];

describe('titulky a popisy pro vyhledávače', () => {
  it('najde stránky v obou jazycích', () => {
    const english = heads.filter((h) => !h.page.startsWith('cs/')).map((h) => `cs/${h.page}`);
    expect(english.sort()).toEqual(
      heads
        .filter((h) => h.page.startsWith('cs/'))
        .map((h) => h.page)
        .sort()
    );
    // A page that comes or goes needs a look at the menu and public/_redirects.
    const names = ['404', '[privacy]', 'changelog', 'docs', 'download', 'features', 'index'];
    expect(
      heads
        .map((h) => h.page)
        .filter((page) => !page.startsWith('cs/'))
        .sort()
    ).toEqual(names.map((name) => `${name}.astro`));
  });

  it('titulek se vejde a končí jménem projektu', () => {
    for (const { page, title } of heads) {
      const [topic, brand] = title.split(' | ');
      expect(topic.length, `${page}: ${topic}`).toBeLessThanOrEqual(60);
      expect(brand, page).toMatch(/^Blood Kings( Monitoring)?$/);
    }
  });

  it('popis se vejde a něco říká', () => {
    for (const { page, description } of heads.filter((h) => !h.page.endsWith('404.astro'))) {
      expect(description.length, `${page}: ${description}`).toBeGreaterThanOrEqual(60);
      expect(description.length, `${page}: ${description}`).toBeLessThanOrEqual(165);
    }
  });

  it('žádné dvě stránky nemají stejný titulek ani popis', () => {
    expect(new Set(heads.map((h) => h.title)).size).toBe(heads.length);
    expect(new Set(heads.map((h) => h.description)).size).toBe(heads.length);
  });
});
