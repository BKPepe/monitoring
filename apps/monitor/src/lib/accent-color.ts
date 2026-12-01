/**
 * The accent colour from the settings (custom_color_theme, R119), fitted to
 * each theme. It becomes --primary and --ring, the colour of the buttons, the
 * active navigation and the focus ring. The text on a button
 * (--primary-foreground) is white in both themes, so a colour too light for
 * WCAG AA (4.5:1) against it is darkened in steps of lightness until it is.
 * In the dark theme the shade is the lightest one that still is, as the
 * design's own red is lighter there, so it stands out from the dark ground.
 * The hue and the saturation stay the owner's.
 */

type Rgb = [number, number, number];

const AA = 4.5;
const WHITE: Rgb = [255, 255, 255];

/** '#abc' or '#aabbcc' as RGB; anything else null (the server checks it as well). */
export function parseHex(hex: string): Rgb | null {
  const m = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(hex.trim());
  if (!m) return null;
  const h = m[1].length === 3 ? [...m[1]].map((c) => c + c).join('') : m[1];
  return [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16)) as Rgb;
}

function luminance([r, g, b]: Rgb): number {
  const lin = (c: number) => {
    const s = c / 255;
    return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b);
}

export function contrast(a: Rgb, b: Rgb): number {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (hi + 0.05) / (lo + 0.05);
}

function toHsl([r, g, b]: Rgb): [number, number, number] {
  const [rn, gn, bn] = [r / 255, g / 255, b / 255];
  const max = Math.max(rn, gn, bn);
  const min = Math.min(rn, gn, bn);
  const l = (max + min) / 2;
  if (max === min) return [0, 0, l];
  const d = max - min;
  const s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
  const h =
    max === rn
      ? ((gn - bn) / d + (gn < bn ? 6 : 0)) / 6
      : max === gn
        ? ((bn - rn) / d + 2) / 6
        : ((rn - gn) / d + 4) / 6;
  return [h, s, l];
}

function fromHsl(h: number, s: number, l: number): Rgb {
  if (s === 0) {
    const v = Math.round(l * 255);
    return [v, v, v];
  }
  const q = l < 0.5 ? l * (1 + s) : l + s - l * s;
  const p = 2 * l - q;
  const ch = (t: number) => {
    const tt = t < 0 ? t + 1 : t > 1 ? t - 1 : t;
    if (tt < 1 / 6) return p + (q - p) * 6 * tt;
    if (tt < 1 / 2) return q;
    if (tt < 2 / 3) return p + (q - p) * (2 / 3 - tt) * 6;
    return p;
  };
  return [ch(h + 1 / 3), ch(h), ch(h - 1 / 3)].map((v) => Math.round(v * 255)) as Rgb;
}

function toHex(rgb: Rgb): string {
  return '#' + rgb.map((v) => v.toString(16).padStart(2, '0')).join('');
}

/** The colour at the highest lightness, from `start` down, that keeps AA against white. */
function lightestAa(h: number, s: number, start: number): Rgb {
  for (let l = start; l > 0; l -= 0.005) {
    const rgb = fromHsl(h, s, l);
    if (contrast(rgb, WHITE) >= AA) return rgb;
  }
  return [0, 0, 0];
}

/** The light and the dark theme's shade of an accent, or null for no valid colour. */
export function accentVariants(hex: string): { light: string; dark: string } | null {
  const rgb = parseHex(hex);
  if (!rgb) return null;
  const [h, s, l] = toHsl(rgb);
  const light = contrast(rgb, WHITE) >= AA ? rgb : lightestAa(h, s, l);
  return { light: toHex(light), dark: toHex(lightestAa(h, s, 1)) };
}

const STYLE_ID = 'bk-accent';

/**
 * Applies the accent (ui_config.accentColor) over theme.css, or removes it for
 * null and for anything that is no colour: the design's own red then stays.
 * Print returns the dark theme to the light shade, as theme.css does.
 */
export function applyAccent(hex: unknown, doc: Document = document): void {
  const variants = typeof hex === 'string' ? accentVariants(hex) : null;
  doc.getElementById(STYLE_ID)?.remove();
  if (!variants) return;
  const { light, dark } = variants;
  const style = doc.createElement('style');
  style.id = STYLE_ID;
  style.textContent =
    `:root { --primary: ${light}; --ring: ${light}; }\n` +
    `.dark { --primary: ${dark}; --ring: ${dark}; }\n` +
    `@media print { .dark { --primary: ${light}; --ring: ${light}; } }\n`;
  doc.head.appendChild(style);
}
