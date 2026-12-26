/**
 * The head of the public status page, the one page of the app meant for search
 * engines (owner decision 2026-09-22, W1-G4).
 *
 * public.html ships the static head, which is what a crawler without
 * JavaScript sees. A build for one known address (scripts/public-head.ts) puts
 * its name and canonical URL there. The published package cannot know the
 * address it will run on, so there the page fills them in from where it is
 * open and from the settings. Naming bloodkings.eu in every copy sent search
 * engines from other people's status pages to ours.
 */

/** The path every installation serves the public page under. */
const PUBLIC_PATH = '/app/public';

/**
 * Points the canonical link and og:url at the page shown.
 *
 * A custom status page keeps its slug, since it lists other monitors than the
 * main page (the root sitemap lists it under exactly this URL, see
 * root/lib.mjs). Anything else - ?lang=en, tracking params - folds into the
 * main address.
 *
 * React would add a second <link rel="canonical"> next to a static one, and two
 * canonicals that disagree make search engines ignore both - so the existing
 * tags are updated in place. Opened from inside the app (index.html, noindex)
 * the page needs no canonical, and none is added.
 */
export function syncPublicCanonical(doc: Document, slug: string | null): void {
  let link = doc.querySelector<HTMLLinkElement>('link[rel="canonical"]');
  if (!link) {
    if (doc.querySelector('meta[name="robots"]')) return;
    link = doc.createElement('link');
    link.rel = 'canonical';
    link.href = doc.location.origin + PUBLIC_PATH;
    doc.head.append(link);
  }
  const url = new URL(link.href);
  url.search = slug ? `page=${encodeURIComponent(slug)}` : '';
  link.href = url.href;
  doc.querySelector('meta[property="og:url"]')?.setAttribute('content', url.href);
}

/**
 * The tab title: the page, then whose it is. The static head names the site
 * when the build knew it, otherwise it is the title from the settings.
 */
export function publicDocTitle(doc: Document, page: string, siteTitle: string | undefined): string {
  const site = doc.querySelector<HTMLMetaElement>('meta[property="og:site_name"]')?.content || siteTitle;
  return site ? `${page} | ${site}` : page;
}
