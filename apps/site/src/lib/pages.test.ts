import { existsSync, readFileSync } from 'node:fs';
import { experimental_AstroContainer as AstroContainer } from 'astro/container';
import { JSDOM } from 'jsdom';
import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import { dicts } from '../i18n';

/**
 * Every page of the site as a visitor gets it, in both languages. The words
 * are in a dictionary, so a missing one leaves an empty heading and nothing
 * fails. The addresses are what people have saved, so they keep working.
 */
const MODULES = import.meta.glob<{ default: Parameters<AstroContainer['renderToString']>[0] }>('../pages/**/*.astro');
const pages = new Map<string, Document>();

/** ../pages/cs/[privacy].astro is /cs/privacy/. */
const address = (file: string) =>
  file
    .replace('../pages', '')
    .replace(/\[(\w+)\]/, '$1')
    .replace(/(index)?\.astro$/, '')
    .replace(/([^/])$/, '$1/');

beforeAll(async () => {
  // Without an operator there is no privacy page (site-facts.js).
  vi.resetModules();
  vi.stubEnv('SITE_OPERATOR', 'Jan Novák');
  vi.stubEnv('SITE_CONTACT', 'jan@example.com');
  const container = await AstroContainer.create();
  for (const [file, load] of Object.entries(MODULES)) {
    const path = address(file);
    const request = new Request(`https://monitoring.bloodkings.eu${path}`);
    const html = await container.renderToString((await load()).default, { partial: false, request });
    pages.set(path, new JSDOM(html).window.document);
  }
});

afterAll(() => {
  vi.unstubAllEnvs();
  vi.resetModules();
});

const all = (selector: string) =>
  [...pages].flatMap(([path, doc]) => [...doc.querySelectorAll(selector)].map((el) => ({ path, el })));
const text = (el: Element | null) => (el?.textContent ?? '').replace(/\s+/g, ' ').trim();

/** Where a link leads inside the site, null when it is fine or leads elsewhere. */
function broken(href: string, from: string): string | null {
  const url = new URL(href, `https://monitoring.bloodkings.eu${from}`);
  if (url.host !== 'monitoring.bloodkings.eu' || !url.protocol.startsWith('http')) return null;
  if (url.pathname === '/.well-known/security.txt') return null;
  const page = pages.get(url.pathname);
  if (!page) return `${from}: ${href} is no page`;
  if (url.hash && !page.getElementById(url.hash.slice(1))) return `${from}: ${href} is no place on that page`;
  return null;
}

describe('každá stránka v obou jazycích', () => {
  // The list of releases comes by a script. Without one the page said "loading" for ever.
  it('stránka změn bez JavaScriptu neslibuje, že se něco načítá', () => {
    for (const lang of ['en', 'cs'] as const) {
      const list = pages.get(lang === 'cs' ? '/cs/changelog/' : '/changelog/')?.getElementById('release-list') ?? null;
      const { noScript, waiting } = dicts[lang].changelog.releases;
      expect(text(list)).toBe(noScript.replace(/\s+/g, ' '));
      expect(list?.dataset.waiting).toBe(waiting);
    }
  });

  it('je tu všech čtrnáct a mluví svým jazykem', () => {
    expect(pages.size).toBe(14);
    for (const [path, doc] of pages) {
      expect(doc.documentElement.lang, path).toBe(path.startsWith('/cs/') ? 'cs' : 'en');
    }
  });

  it('nic, co má něco říkat, není prázdné', () => {
    const speaks = 'h1, h2, h3, h4, a, button, summary, dt, dd, li, th, td, p, figcaption, label';
    const silent = all(speaks).filter(({ el }) => !text(el) && !el.getAttribute('aria-label'));
    expect(silent.map(({ path, el }) => `${path}: ${el.outerHTML.slice(0, 120)}`)).toEqual([]);
    expect(all('img').filter(({ el }) => !el.getAttribute('alt'))).toEqual([]);
    expect(all('main').filter(({ el }) => /undefined|\[object|\bNaN\b/.test(text(el)))).toEqual([]);
  });

  // A name between backticks that did not go through Words.astro shows them.
  it('značky pro kód nejsou v textu ani v atributech', () => {
    const marked = [...pages].flatMap(([path, doc]) =>
      [...doc.querySelectorAll('*')]
        .filter((el) => !el.closest('pre, style, script:not([type="application/ld+json"])'))
        .flatMap((el) => [
          ...[...el.attributes].map((attribute) => `${attribute.name}: ${attribute.value}`),
          ...[...el.childNodes].filter((node) => node.nodeType === 3).map((node) => node.textContent ?? ''),
        ])
        .filter((part) => part.includes('`'))
        .map((part) => `${path}: ${part.trim()}`)
    );
    expect(marked).toEqual([]);
    expect(pages.get('/cs/download/')?.querySelector('#manual p code')?.textContent).toBe('status/schema.sql');
  });

  it('nadpisy jdou po stupních a hlavní je jeden', () => {
    for (const [path, doc] of pages) {
      const levels = [...doc.querySelectorAll('h1, h2, h3, h4, h5, h6')].map((h) => Number(h.tagName[1]));
      expect(
        levels.filter((level) => level === 1),
        path
      ).toEqual([1]);
      expect(levels[0], path).toBe(1);
      levels.forEach((level, i) =>
        expect(level, `${path}: nadpis ${i + 1}`).toBeLessThanOrEqual((levels[i - 1] ?? 0) + 1)
      );
    }
  });

  it('id jsou na stránce jednou a co na ně ukazuje, je najde', () => {
    for (const [path, doc] of pages) {
      const ids = [...doc.querySelectorAll('[id]')].map((el) => el.id);
      expect(
        ids.filter((id, i) => ids.indexOf(id) !== i),
        path
      ).toEqual([]);
      for (const name of ['aria-labelledby', 'aria-controls']) {
        for (const el of doc.querySelectorAll(`[${name}]`)) expect(ids, path).toContain(el.getAttribute(name));
      }
    }
  });

  it('každý odkaz uvnitř webu vede na stránku a místo, které existují', () => {
    const links = all('a[href]').map(({ path, el }) => broken(el.getAttribute('href') ?? '', path));
    expect(links.length).toBeGreaterThan(200);
    expect(links.filter(Boolean)).toEqual([]);
  });

  it('obrázek pro sdílení odkazu existuje, je ve správném jazyce a má slíbenou velikost', () => {
    const meta = (doc: Document, name: string) =>
      doc.querySelector(`meta[property="${name}"]`)?.getAttribute('content');
    for (const [path, doc] of pages) {
      const name = path.startsWith('/cs/') ? 'og-image-cs.png' : 'og-image.png';
      expect(meta(doc, 'og:image'), path).toBe(`https://monitoring.bloodkings.eu/${name}`);
      // The size stands at bytes 16 and 20 of a PNG.
      const png = readFileSync(`public/${name}`);
      expect([png.readUInt32BE(16), png.readUInt32BE(20)].map(String), path).toEqual([
        meta(doc, 'og:image:width'),
        meta(doc, 'og:image:height'),
      ]);
    }
  });

  it('odkaz na druhý jazyk vede na tutéž stránku', () => {
    for (const [path, doc] of pages) {
      const twin = path.startsWith('/cs/') ? path.slice(3) : `/cs${path}`;
      expect(doc.querySelector('.lang-link')?.getAttribute('href'), path).toBe(twin);
    }
  });
});

describe('uložené adresy', () => {
  const PLACES: Record<string, string[]> = {
    '/': ['routers', 'install'],
    '/download/': ['server', 'agents', 'agent-register', 'agent-trouble'],
    '/changelog/': ['roadmap'],
    '/docs/': [
      'quickstart',
      'requirements',
      'architecture',
      'server-config',
      'server-env',
      'server-status',
      'heartbeat',
      'watchdog',
      'alerts',
      'domains',
      'repairs',
      'agent-install',
      'agent-config',
      'agent-trouble',
    ],
  };

  it('kotvy z dřívějších odkazů na stránkách zůstaly', () => {
    for (const [path, ids] of Object.entries(PLACES)) {
      for (const page of [path, `/cs${path}`]) {
        expect(
          ids.filter((id) => !pages.get(page)?.getElementById(id)),
          page
        ).toEqual([]);
      }
    }
  });

  // Cloudflare Pages reads this file. A splat would answer for a page that
  // does not exist, and that has to be a 404 (root/deploy.mjs checks it).
  it('zrušené stránky se přesměrují, s lomítkem i bez něj', () => {
    const lines = readFileSync('public/_redirects', 'utf8')
      .split('\n')
      .filter((line) => line && !line.startsWith('#'))
      .map((line) => line.split(' '));
    expect(lines.map(([from]) => from).sort()).toEqual(
      ['/about', '/about/', '/cs/about', '/cs/about/', '/cs/roadmap', '/cs/roadmap/', '/roadmap', '/roadmap/'].sort()
    );
    for (const [from, to, status, ...rest] of lines) {
      expect([status, ...rest], from).toEqual(['301']);
      expect(`${from}${to}`).not.toMatch(/[*:]/);
      expect(pages.has(from.endsWith('/') ? from : `${from}/`), from).toBe(false);
      expect(broken(to, from)).toBeNull();
      expect(to.startsWith('/cs/'), from).toBe(from.startsWith('/cs/'));
    }
  });
});

describe('co web musí říct', () => {
  // R317: PHPMailer is LGPL-2.1, the page once called everything MIT.
  it('u instalace je licence i to, že PHPMailer má jinou', () => {
    expect(existsSync('../../THIRD_PARTY_NOTICES.md')).toBe(true);
    for (const path of ['/download/', '/cs/download/']) {
      const part = pages.get(path)?.querySelector('[aria-labelledby="licence-title"]') ?? null;
      expect(text(part), path).toMatch(/MIT.*LGPL-2\.1/);
      expect(part?.querySelector('a[href$="THIRD_PARTY_NOTICES.md"]'), path).not.toBeNull();
    }
  });

  it('obrázky aplikace přiznávají ukázková data', () => {
    for (const path of ['/', '/cs/']) {
      const figures = [...(pages.get(path)?.querySelectorAll('main > section figure') ?? [])].filter(
        (figure) => !figure.parentElement?.closest('figure')
      );
      expect(figures.length, path).toBe(3);
      for (const figure of figures) expect(text(figure), path).toMatch(/example data|ukázkovými daty/);
    }
  });

  it('co vyšlo a co se teprve chystá, se neplete', () => {
    for (const path of ['/features/', '/cs/features/']) {
      expect(text(pages.get(path)?.querySelector('main') ?? null), path).toMatch(
        /only in tests, not on a real server|jen v testech, ne na skutečném serveru/
      );
    }
  });
});
