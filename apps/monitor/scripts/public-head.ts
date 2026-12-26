import { readFileSync } from 'node:fs';
import type { Plugin } from 'vite';

/**
 * The head of public.html for one known address.
 *
 * The published package is installed on other people's domains, so the head in
 * public.html names no site. A build for one address says which head to use:
 *
 *   PUBLIC_HEAD=heads/bloodkings.html npm run build:monitor
 *
 * A crawler that runs no JavaScript then finds the canonical URL, the name and
 * the preview picture in the file itself.
 */
const START = '<!-- head -->';
const END = '<!-- /head -->';

export function swapHead(page: string, head: string): string {
  const from = page.indexOf(START);
  const to = page.indexOf(END);
  if (from < 0 || to < from) throw new Error('public-head: public.html has lost the marks around its head');
  return page.slice(0, from) + head.trim() + page.slice(to + END.length);
}

export function publicHead(file: string | undefined): Plugin {
  return {
    name: 'public-head',
    transformIndexHtml: {
      order: 'pre',
      handler(html, ctx) {
        if (!file || !ctx.path.endsWith('/public.html')) return html;
        return swapHead(html, readFileSync(new URL(`../${file}`, import.meta.url), 'utf8'));
      },
    },
  };
}
