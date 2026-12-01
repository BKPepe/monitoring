import { getCsrfToken, setCsrfToken } from './app-api';
import { requestSessionRecheck } from './session-recheck';
import { isReauthRequired, requestReauth } from './reauth';

/**
 * Actions whose 401 is an answer about credentials (a wrong password, an
 * expired e-mail link), not a sign that the signed-in session is gone.
 */
const AUTH_ACTIONS = /action=(session|login|login_2fa|logout|setup|set_password|forgot_password|totp_[a-z_]+)\b/;

/**
 * Global fetch wrapper: every POST to api.php carries the session's CSRF
 * token in X-CSRF-Token.
 *
 * The server enforces the token on all state-changing actions (write guard
 * in api.php). appApi.mutate() always sent the header, but 26 call sites
 * across the app talk to api.php with a raw fetch() - patching each one and
 * hoping no future call site forgets the header is exactly the kind of
 * convention that silently rots. One wrapper covers them all, including code
 * that does not exist yet.
 *
 * Requests that predate a token (login, setup, set-password from an e-mail
 * link) are CSRF-exempt server-side, so a missing token here is not an
 * error - the wrapper just sends what it has.
 */
export function installCsrfFetch(): void {
  const origFetch = window.fetch.bind(window);

  window.fetch = async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
    const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;
    const method = (init?.method ?? (input instanceof Request ? input.method : 'GET')).toUpperCase();

    if (method === 'POST' && url.includes('/api.php')) {
      let token = getCsrfToken();
      // The public subscription actions are CSRF-exempt server-side (no
      // session to protect) - priming a token for them would just add an
      // extra round-trip before every anonymous submit.
      if (
        !token &&
        !/action=(login|setup|set_password|forgot_password|public_subscribe|public_subscribe_confirm|public_unsubscribe)/.test(
          url
        )
      ) {
        // First write before any session fetch (deep link straight to a
        // form): prime the token once from the session endpoint.
        try {
          const res = await origFetch('/status/api.php?action=session', { credentials: 'include' });
          const data = (await res.json()) as { csrfToken?: string | null };
          token = data.csrfToken ?? null;
          setCsrfToken(token);
        } catch {
          // The request goes out even without a token - the server answers with an
          // intelligible 403, which is better diagnostics than a silent fail here.
        }
      }
      if (token) {
        const headers = new Headers(init?.headers ?? (input instanceof Request ? input.headers : undefined));
        headers.set('X-CSRF-Token', token);
        init = { ...init, headers };
      }
    }

    const res = await origFetch(input as RequestInfo, init);
    // A sensitive action with a password older than ten minutes (R356): the
    // dialog asks for it, and the request goes once more. Only the server's
    // code counts, because a missing CSRF token is a 403 too. A Request
    // object has spent its body, so only a URL is sent again.
    if (res.status === 403 && method === 'POST' && url.includes('/api.php') && !(input instanceof Request)) {
      const body: unknown = await Promise.resolve()
        .then(() => res.clone().json())
        .catch(() => null);
      if (isReauthRequired(body) && (await requestReauth())) {
        return origFetch(input, init);
      }
    }
    // Any api.php call answered 401 while the app thinks someone is signed in:
    // the session expired or was deleted. Ask once who is signed in, so the
    // shell goes to the login instead of rendering anonymous answers (W1-A7).
    if (res.status === 401 && url.includes('/api.php') && !AUTH_ACTIONS.test(url)) {
      requestSessionRecheck();
    }
    return res;
  };
}
