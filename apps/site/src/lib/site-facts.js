// What only the owner of this site can fill in, read at build time: the
// repository variables SITE_OPERATOR, SITE_CONTACT and SITE_ANALYTICS_TOKEN
// (deploy.yml passes them on). A name and a contact need not stay in the git
// history that way. Plain JS, because astro.config.mjs needs it for the CSP
// as well as the pages do. To look at a filled-in build:
//   SITE_OPERATOR='Jan Novák' SITE_CONTACT=jan@example.com npm run build -w apps/site
const env = globalThis.process?.env ?? {};
/** @param {string} name */
const read = (name) => (env[name] ?? '').trim();

/**
 * Who answers for the data on this site. While either is empty there is no
 * privacy page, no link to it and nothing in the sitemap: a page that names
 * nobody is worse than none.
 */
export const OPERATOR = { name: read('SITE_OPERATOR'), contact: read('SITE_CONTACT') };
export const HAS_PRIVACY_PAGE = OPERATOR.name !== '' && OPERATOR.contact !== '';

/**
 * The site token of Cloudflare Web Analytics. It is public, every page would
 * carry it. Empty = no script, nothing in the CSP, and the pages may say that
 * they load nothing from third parties. In the Cloudflare dashboard the site
 * has to be set to "Enable with JS Snippet installation": the automatic
 * set-up puts the script on the whole zone, bloodkings.eu/app included.
 */
export const ANALYTICS_TOKEN = read('SITE_ANALYTICS_TOKEN');

if (/[\s<>"{}]/.test(ANALYTICS_TOKEN)) {
  throw new Error('SITE_ANALYTICS_TOKEN is the token alone, not the whole snippet Cloudflare shows.');
}
if (ANALYTICS_TOKEN !== '' && !HAS_PRIVACY_PAGE) {
  throw new Error(
    'The visit counter needs the privacy page that names it: set SITE_OPERATOR and SITE_CONTACT first (site-facts.js).'
  );
}

export const BEACON_SCRIPT = 'https://static.cloudflareinsights.com/beacon.min.js';
/** Where the script sends its numbers when it is put in by hand. */
export const BEACON_ORIGIN = 'https://cloudflareinsights.com';
