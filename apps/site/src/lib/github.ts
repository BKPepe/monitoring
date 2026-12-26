/**
 * Klientský přístup k datům z GitHubu.
 *
 * Všechno jde přes vlastní worker, nikdy přímo na api.github.com — worker
 * drží token, cachuje na hodinu a hlavně: IP návštěvníka neodchází třetí
 * straně. `connect-src` v CSP proto povoluje jen API_ORIGIN.
 */
import { API_ORIGIN } from '../config';
import { counted } from './plural';
import { readOn } from './release';

export interface Contributor {
  login: string;
  contributions: number;
  url: string;
}

export interface Release {
  tag: string;
  title: string;
  /** The day it was published (YYYY-MM-DD, UTC); the page formats it. */
  date: string | null;
  body: string;
  url: string;
  author: { name: string; url: string };
}

async function get(path: string): Promise<Response> {
  const res = await fetch(`${API_ORIGIN}${path}`);
  if (!res.ok) throw new Error(`${path} failed: HTTP ${res.status}`);
  return res;
}

export async function fetchContributors(): Promise<Contributor[]> {
  return (await get('/api/contributors')).json();
}

/** The releases, and the day the list was read when GitHub refuses the worker now. */
export async function fetchReleases(): Promise<{ releases: Release[]; readOn: string | null }> {
  const res = await get('/api/changelog');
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

/** Bold is the one mark inside a line that release notes use (GitHub's own "**Full Changelog**"). */
const inline = (text: string): string => escapeHtml(text).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');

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

/** Monogram místo avataru z GitHubu — obrázek by byl další third-party request. */
export function initials(login: string): string {
  return login.slice(0, 2).toUpperCase();
}

/** "3 příspěvky": the commits GitHub counts for one person. */
export function contributionsText(lang: 'en' | 'cs', n: number): string {
  return counted(
    lang,
    n,
    lang === 'cs' ? ['příspěvek', 'příspěvky', 'příspěvků'] : ['contribution', 'contributions', 'contributions']
  );
}

const CONTRIBUTORS_URL = 'https://github.com/BKPepe/monitoring/graphs/contributors';

/**
 * What the contributors grid says when it has no list: why, and where the list
 * is. It used to put in one hardcoded card for the author, so a GitHub rate
 * limit read as a project with a single contributor.
 */
export function contributorsUnavailableHtml(lang: 'en' | 'cs', failed: boolean): string {
  const text =
    lang === 'cs'
      ? failed
        ? 'Seznam přispěvatelů se teď nepodařilo načíst.'
        : 'GitHub teď nevrátil žádné přispěvatele.'
      : failed
        ? 'The list of contributors could not be loaded right now.'
        : 'GitHub returned no contributors right now.';
  const link = lang === 'cs' ? 'Přispěvatelé na GitHubu' : 'Contributors on GitHub';
  return `<p class="contributors-unavailable">${escapeHtml(text)} <a href="${CONTRIBUTORS_URL}" target="_blank" rel="noopener">${escapeHtml(link)}</a></p>`;
}
