/**
 * The one way the pages ask for data: through our own worker, never
 * api.github.com. The worker has the token and the cache, and GitHub does not
 * see the visitor. `connect-src` of the CSP allows nothing else.
 *
 * The worker gives up on GitHub after 10 seconds, so an answer that is not here
 * in 15 will not come, and the page says so instead of loading for ever. A
 * browser without AbortSignal.timeout asks without the limit.
 */
import { API_ORIGIN } from '../config';

export function askWorker(path: string): Promise<Response> {
  return fetch(`${API_ORIGIN}${path}`, { signal: AbortSignal.timeout?.(15_000) });
}
