/**
 * Sdílená konfigurace klientských volání.
 *
 * Origin API je na jednom místě (dřív byl čtyřikrát zaduplikovaný v
 * komponentách) a jde přebít proměnnou prostředí pro lokální vývoj:
 *
 *   PUBLIC_API_ORIGIN=http://localhost:8787 npm run dev:site
 *
 * Hodnota musí sedět s `connect-src` v CSP (astro.config.mjs) — jiná origin
 * se v prohlížeči neprovolá.
 */
export const API_ORIGIN: string = import.meta.env.PUBLIC_API_ORIGIN ?? 'https://api.bloodkings.eu';

/** The project's repository. */
export const GITHUB_REPO_URL = 'https://github.com/BKPepe/monitoring';

/** The home of Blood Kings, whose name stands in the footer. */
export const PORTAL_URL = 'https://bloodkings.eu/';

/** Where the agent scripts are developed, for reading. */
export const AGENTS_SOURCE_URL = 'https://github.com/BKPepe/monitoring-agent/blob/main/vps-agent';

/** The same files as they are, for the download step. /api/agents reads the versions from here too. */
export const AGENTS_RAW_URL = 'https://raw.githubusercontent.com/BKPepe/monitoring-agent/main/vps-agent';

/**
 * The live demo: the author's own public status page in the app. ?lang asks
 * the app for the page's language on the first visit (the app ignores the
 * browser's language on purpose), so an English page does not open Czech.
 */
export function demoUrl(lang: 'en' | 'cs'): string {
  return `https://bloodkings.eu/app/public?lang=${lang}`;
}

/**
 * The installable package. .github/workflows/release.yml attaches it under
 * this fixed name to every v* release, so the "latest" URL never changes.
 * Before the first release it answers 404, and the page says so
 * (lib/release.ts).
 */
export const RELEASE_ZIP_URL = `${GITHUB_REPO_URL}/releases/latest/download/bloodkings-monitoring.zip`;
export const RELEASE_SUMS_URL = `${GITHUB_REPO_URL}/releases/latest/download/SHA256SUMS`;
