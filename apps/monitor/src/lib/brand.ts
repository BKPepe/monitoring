/**
 * The marks of Blood Kings, shown wherever an installation has no logo of its
 * own. /status lets a browser keep pictures for a month (apps/status/.htaccess),
 * so a new drawing needs a higher number here and in the heads of index.html,
 * public.html and health.php.
 */
const VERSION = 2;
const asset = (name: string) => `/status/assets/${name}?v=${VERSION}`;

/** BK on red, for small places. It brings its own ground, so it needs no frame. */
export const BRAND_ICON = asset('bk-mark.svg');
/** The whole logo for the light theme and for paper. */
export const LOGO_ON_LIGHT = asset('bk-logo.svg');
/** The whole logo for the dark theme. */
export const LOGO_ON_DARK = asset('bk-logo-white.svg');
