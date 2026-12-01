// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest';
import { accentVariants, applyAccent, contrast, parseHex } from './accent-color';

const WHITE: [number, number, number] = [255, 255, 255];
const onWhite = (hex: string) => contrast(parseHex(hex)!, WHITE);

describe('accentVariants (R119)', () => {
  it('keeps a colour that already holds AA against the white button text', () => {
    expect(accentVariants('#a30d18')?.light).toBe('#a30d18');
  });

  it.each(['#ffeb3b', '#00e5ff', '#b00020', '#7c4dff', '#888', '#ffffff'])('fits %s to AA in both themes', (hex) => {
    const v = accentVariants(hex)!;
    expect(onWhite(v.light)).toBeGreaterThanOrEqual(4.5);
    expect(onWhite(v.dark)).toBeGreaterThanOrEqual(4.5);
  });

  it('gives the dark theme the lightest shade that still holds AA', () => {
    const v = accentVariants('#0d47a1')!;
    expect(v.light).toBe('#0d47a1');
    expect(onWhite(v.dark)).toBeLessThan(onWhite(v.light));
    expect(onWhite(v.dark)).toBeLessThan(4.7);
  });

  it('says null for anything that is no colour', () => {
    for (const bad of ['', 'red', '#12345', '#ggg', 'url(x)', '#a30d18; }']) expect(accentVariants(bad)).toBeNull();
  });
});

describe('applyAccent', () => {
  afterEach(() => document.getElementById('bk-accent')?.remove());

  it('writes one stylesheet with both themes and print, and removes it for null', () => {
    applyAccent('#ffeb3b');
    applyAccent('#ffeb3b');
    const styles = document.head.querySelectorAll('#bk-accent');
    expect(styles.length).toBe(1);
    const css = styles[0].textContent ?? '';
    expect(css).toMatch(/^:root \{ --primary: #[0-9a-f]{6}; --ring: #[0-9a-f]{6}; \}$/m);
    expect(css).toMatch(/^\.dark \{ --primary: #[0-9a-f]{6}; --ring: #[0-9a-f]{6}; \}$/m);
    expect(css).toContain('@media print { .dark {');
    applyAccent(null);
    expect(document.getElementById('bk-accent')).toBeNull();
  });

  it('writes nothing for what is no colour', () => {
    applyAccent('red; } body { display: none');
    expect(document.getElementById('bk-accent')).toBeNull();
  });
});
