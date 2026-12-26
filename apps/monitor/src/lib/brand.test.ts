import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { BRAND_ICON, LOGO_ON_DARK, LOGO_ON_LIGHT } from './brand';

/**
 * The marks are files of apps/status and the site keeps its own copy, so
 * nothing but this test sees a link to a missing file or two different marks.
 */
const read = (rel: string) => readFileSync(new URL(`../../../${rel}`, import.meta.url));
const text = (rel: string) => read(rel).toString('utf8');
const shapes = (drawing: string) =>
  [...drawing.matchAll(/<path fill="([^"]+)" d="([^"]+)"/g)].map(([, fill, d]) => `${fill} ${d}`);

describe('Značka Blood Kings', () => {
  it('každá adresa vede na soubor, který v /status/assets opravdu je', () => {
    for (const url of [BRAND_ICON, LOGO_ON_LIGHT, LOGO_ON_DARK]) {
      const file = url.replace(/\?v=\d+$/, '').replace(/^\//, '');
      expect(shapes(text(file)).length, url).toBeGreaterThan(1);
    }
  });

  it('aplikace, veřejná stránka i health.php mají v záložce tutéž verzi ikony', () => {
    const icon = `<link rel="icon" type="image/svg+xml" href="${BRAND_ICON}"`;
    const version = BRAND_ICON.split('?')[1];
    for (const head of ['monitor/index.html', 'monitor/public.html']) {
      expect(text(head), head).toContain(icon);
      expect(text(head), head).toContain(`href="/status/assets/favicon.png?${version}"`);
    }
    expect(text('status/health.php')).toContain(`href="assets/favicon.png?${version}"`);
  });

  it('favicon.png je opravdu PNG o straně 48 bodů', () => {
    const png = read('status/assets/favicon.png');
    expect(png.toString('latin1', 1, 4)).toBe('PNG');
    expect([png.readUInt32BE(16), png.readUInt32BE(20)]).toEqual([48, 48]);
  });

  it('web má tutéž kresbu jako aplikace, v souboru i v hlavičce stránky', () => {
    const mark = shapes(text('status/assets/bk-mark.svg'));
    expect(mark).toHaveLength(3);
    expect(shapes(text('site/public/favicon.svg'))).toEqual(mark);
    expect(shapes(text('site/src/components/Logo.astro'))).toEqual(mark);
  });
});
