/**
 * The releases on /changelog/: one line each, the newest open and the older
 * ones closed. The words come from the page (src/i18n, changelog.releases),
 * the notes are English on both pages, so their part says it is English.
 * Everything GitHub sent is escaped before it gets into the HTML.
 */
import { escapeHtml, renderReleaseBody, type Release } from './github';
import { formatReleaseDate, type Lang } from './release';

export interface ChangelogWords {
  /** The list is an older one, {date} is the day it was read. */
  old: string;
  none: string;
  error: string;
  /** A release without notes. */
  empty: string;
  /** The link to one release. */
  one: string;
}

function releaseHtml(release: Release, open: boolean, words: ChangelogWords, lang: Lang): string {
  const date = formatReleaseDate(release.date ?? '', lang);
  // The tag says something only when the release has a name of its own.
  const facts = [release.title === release.tag ? null : release.tag, date].filter((fact) => fact !== null);
  // Escaping keeps an address inside its attribute, but "javascript:" needs no
  // quotes. Anything that is not a web address gets no link.
  const link = /^https:\/\//.test(release.url)
    ? `<a class="more" href="${escapeHtml(release.url)}" rel="noopener">${escapeHtml(words.one)}</a>`
    : '';
  return `
    <details class="fold"${open ? ' open' : ''}>
      <summary><h3>${escapeHtml(release.title)}</h3><span>${escapeHtml(facts.join(' · '))}</span></summary>
      <div class="fold-body">
        <div class="text"${release.body?.trim() ? ' lang="en"' : ''}>${renderReleaseBody(release.body, words.empty)}</div>
        ${link}
      </div>
    </details>`;
}

/** null is a list that did not come. No release yet is another answer, and neither invents a version. */
export function changelogHtml(
  answer: { releases: Release[]; readOn: string | null } | null,
  words: ChangelogWords,
  lang: Lang
): string {
  if (answer === null) return `<p role="alert">${escapeHtml(words.error)}</p>`;
  if (answer.releases.length === 0) return `<p>${escapeHtml(words.none)}</p>`;
  const day = answer.readOn && (formatReleaseDate(answer.readOn, lang) ?? answer.readOn);
  const age = day ? `<p class="age">${escapeHtml(words.old.replace('{date}', day))}</p>` : '';
  return age + answer.releases.map((release, i) => releaseHtml(release, i === 0, words, lang)).join('');
}
