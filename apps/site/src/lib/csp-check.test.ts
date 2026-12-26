import { experimental_AstroContainer as AstroContainer } from 'astro/container';
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import config from '../../astro.config.mjs';
import ThemeScript from '../components/ThemeScript.astro';
import { inlinedFontProblems, metaCsp, pageCspProblems, sha256Source } from './csp-check.js';

const csp = config.security?.csp;
const policy = typeof csp === 'object' ? csp : {};
const hashes = (policy.scriptDirective?.hashes ?? []).map((h) => (typeof h === 'string' ? h : h.hash));

async function renderedThemeScript() {
  const container = await AstroContainer.create();
  const html = await container.renderToString(ThemeScript);
  const m = /<script\b([^>]*)>([\s\S]*?)<\/script>/.exec(html);
  if (!m) throw new Error(`ThemeScript rendered no <script>: ${html}`);
  return { attrs: m[1], body: m[2] };
}

describe('CSP webu', () => {
  it('hash skriptu, který nastavuje tmavý režim, je v CSP (jinak je pod Rocket Loaderem vše světlé)', async () => {
    const { body } = await renderedThemeScript();
    expect(body).toContain("classList.add('dark')");
    expect(hashes).toContain(sha256Source(body));
  });

  it('Rocket Loader skript tématu nechá být a ten poběží hned v <head>', async () => {
    const { attrs } = await renderedThemeScript();
    expect(attrs).toMatch(/\bdata-cfasync="false"/);
  });

  // R123: the pages are served as /docs/, never as /docs.html, so a /*.html
  // rule matched nothing and only looked like a cache policy for HTML.
  it('_headers has no rule for paths the site never serves', () => {
    const headers = readFileSync(new URL('../../public/_headers', import.meta.url), 'utf8');
    expect(headers).not.toMatch(/^\/\*\.html$/m);
  });

  // R231: Chrome logs "Unrecognized feature: 'interest-cohort'" on every
  // page; FLoC is gone and the feature with it.
  it('Permissions-Policy names no feature the browser does not know', () => {
    const headers = readFileSync(new URL('../../public/_headers', import.meta.url), 'utf8');
    expect(headers).toContain('Permissions-Policy:');
    expect(headers).not.toContain('interest-cohort');
  });

  it('frame-ancestors neleží v <meta> CSP, posílá ho hlavička z public/_headers', () => {
    const directives = (policy.directives ?? []).map((d) => d.split(/\s+/)[0]);
    expect(directives).not.toContain('frame-ancestors');
    const headers = readFileSync(new URL('../../public/_headers', import.meta.url), 'utf8');
    const all = /^\/\*\n((?: {2}.+\n)+)/m.exec(headers)?.[1] ?? '';
    expect(all).toContain("  Content-Security-Policy: frame-ancestors 'none'\n");
  });

  it('fonty Vite nevkládá do CSS jako data: URL, font-src je nepustí', () => {
    const limit = config.vite?.build?.assetsInlineLimit;
    expect(typeof limit).toBe('function');
    if (typeof limit !== 'function') return;
    const bytes = Buffer.alloc(2028);
    expect(limit('/x/jetbrains-mono-cyrillic-ext-wght-normal.woff2', bytes)).toBe(false);
    expect(limit('/x/icon.svg', bytes)).toBeUndefined();
  });
});

const PAGE = (policyText: string, body: string) =>
  `<html><head><meta http-equiv="content-security-policy" content="${policyText}"></head><body>${body}</body></html>`;

describe('kontrola sestaveného webu proti CSP', () => {
  it('inline skript bez hashe v CSP je chyba, s hashem projde', () => {
    const js = 'document.documentElement.classList.add("dark")';
    const without = PAGE("default-src 'none'; script-src 'self'", `<script>${js}</script>`);
    expect(pageCspProblems(without)).toHaveLength(1);
    expect(pageCspProblems(without)[0]).toMatch(/inline <script> .* is not allowed by the CSP/);
    const withHash = PAGE(`default-src 'none'; script-src 'self' '${sha256Source(js)}'`, `<script>${js}</script>`);
    expect(pageCspProblems(withHash)).toEqual([]);
  });

  it('datový blok JSON hash nepotřebuje, script-src chybí = platí default-src', () => {
    const html = PAGE("default-src 'none'", '<script type="application/ld+json">{"a":1}</script>');
    expect(pageCspProblems(html)).toEqual([]);
    expect(pageCspProblems(PAGE("default-src 'none'", '<script>x()</script>'))).toHaveLength(1);
  });

  // A refused file leaves the page looking fine, only the console says so.
  it('soubor se skriptem musí CSP pustit: vlastní přes self, cizí jménem', () => {
    const own = '<script type="module" src="/_astro/a.js"></script>';
    const outside = '<script type="module" src="https://static.example.com/beacon.js"></script>';
    const refused = (sources: string, body: string) =>
      pageCspProblems(PAGE(`default-src 'none'; script-src ${sources}`, body));
    expect(refused("'self'", own)).toEqual([]);
    expect(refused("'self'", outside)).toEqual([
      '<script src="https://static.example.com/beacon.js"> is not allowed by the CSP',
    ]);
    expect(refused('https://static.example.com/beacon.js', outside)).toEqual([]);
    expect(refused('https://static.example.com', outside)).toEqual([]);
    expect(refused('https://static.example.com/other.js', outside)).toHaveLength(1);
    // Astro drops its own 'self' as soon as the config names a source.
    expect(refused('https://static.example.com/beacon.js', own)).toEqual([
      '<script src="/_astro/a.js"> is not allowed by the CSP',
    ]);
    expect(pageCspProblems(PAGE("default-src 'none'", own))).toHaveLength(1);
  });

  it('inline <style> bez hashe ve style-src je chyba', () => {
    const html = PAGE("default-src 'none'; style-src 'self'", '<style>p{color:red}</style>');
    expect(pageCspProblems(html)).toEqual([expect.stringMatching(/inline <style>/)]);
  });

  it('frame-ancestors, report-uri a sandbox v <meta> jsou chyba, stránka bez CSP taky', () => {
    const html = PAGE("default-src 'none'; frame-ancestors 'none'; sandbox; report-uri /r", '');
    expect(pageCspProblems(html)).toHaveLength(3);
    expect(pageCspProblems('<html><head></head></html>')).toEqual(['no <meta> content-security-policy']);
    expect(metaCsp(html)?.get('frame-ancestors')).toEqual(["'none'"]);
  });

  it('font vložený jako data: URL je chyba, dokud font-src nepovolí data:', () => {
    const css = '@font-face{src:url(data:font/woff2;base64,AAAA) format("woff2")}';
    expect(inlinedFontProblems(css, ["'self'"])).toEqual(['1 font(s) inlined as data: URLs, which font-src blocks']);
    expect(inlinedFontProblems(css, ["'self'", 'data:'])).toEqual([]);
    expect(inlinedFontProblems('@font-face{src:url(/_astro/a.woff2)}', ["'self'"])).toEqual([]);
  });
});
