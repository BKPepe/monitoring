/** The releases GitHub has, as the worker reads them, and their notes as HTML. */
import { readOn } from './release';
import { askWorker } from './worker';

export interface Release {
  tag: string;
  title: string;
  /** The day it was published (YYYY-MM-DD, UTC); the page formats it. */
  date: string | null;
  body: string;
  url: string;
}

/** The releases, and the day the list was read when GitHub refuses the worker now. */
export async function fetchReleases(): Promise<{ releases: Release[]; readOn: string | null }> {
  const res = await askWorker('/api/changelog');
  if (!res.ok) throw new Error(`/api/changelog failed: HTTP ${res.status}`);
  return { releases: await res.json(), readOn: readOn(res) };
}

/**
 * Escapování před vložením do innerHTML.
 *
 * Release notes píší lidé a GitHub je vrací jako syrový Markdown včetně
 * případného HTML. Bez escapování by se vložená značka vyrenderovala.
 * CSP sice zablokuje spuštění skriptu, ale defacement stránky ne.
 */
export function escapeHtml(value: unknown): string {
  return String(value ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');
}

/** A web address in escaped text. It ends before the full stop or the bracket of the sentence it stands in. */
const ADDRESS = /https:\/\/(?:[^\s<&]|&amp;)*(?:[^\s<&.,:;!?)*]|&amp;)/g;

/**
 * Release notes use three marks inside a line: a command in backticks, bold
 * (GitHub's own "**Full Changelog**") and a bare address.
 */
const inline = (text: string): string =>
  escapeHtml(text)
    .replace(/`([^`]+)`/g, '<code>$1</code>')
    .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
    .replace(ADDRESS, '<a href="$&" rel="noopener">$&</a>');

/**
 * Minimální Markdown → HTML pro těla releasů.
 *
 * Pořadí je zásadní: nejdřív se všechno zaescapuje, teprve pak se přidají
 * naše vlastní značky. Opačně by escapování zahodilo i to, co jsme přidali.
 */
export function renderReleaseBody(markdown: string, emptyText: string): string {
  if (!markdown?.trim()) return `<p>${escapeHtml(emptyText)}</p>`;

  const blocks: string[] = [];
  let listItems: string[] = [];

  const flushList = () => {
    if (listItems.length) {
      blocks.push(`<ul>${listItems.join('')}</ul>`);
      listItems = [];
    }
  };

  for (const rawLine of markdown.replace(/\r\n/g, '\n').split('\n')) {
    const line = rawLine.trim();

    if (!line) {
      flushList();
      continue;
    }

    // A list item has a space after its mark. "**Full Changelog**" has none
    // and became an item that began with a lone asterisk.
    const item = /^[-*]\s+(.*)$/.exec(line);
    if (item) {
      listItems.push(`<li>${inline(item[1])}</li>`);
      continue;
    }

    flushList();

    if (line.startsWith('#')) {
      const level = Math.min(6, (line.match(/^#+/)?.[0].length ?? 1) + 2);
      blocks.push(`<h${level}>${inline(line.replace(/^#+/, '').trim())}</h${level}>`);
      continue;
    }

    blocks.push(`<p>${inline(line)}</p>`);
  }

  flushList();
  return blocks.join('');
}
