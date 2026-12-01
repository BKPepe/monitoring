/**
 * The password prompt of the sensitive actions (R356).
 *
 * The server answers such an action with 403 and code reauth_required when
 * the password is older than ten minutes. The fetch wrapper asks here and the
 * dialog in the app shell answers: true once action=reauth took the password,
 * false when the person closed the dialog. Requests that hit the prompt at
 * the same time share one dialog.
 */
type Asker = () => Promise<boolean>;

let asker: Asker | null = null;
let pending: Promise<boolean> | null = null;

/** The dialog registers itself here while it is mounted. */
export function setReauthAsker(fn: Asker | null): void {
  asker = fn;
}

/** Asks for the password. Without a mounted dialog there is nobody to ask. */
export function requestReauth(): Promise<boolean> {
  if (!asker) return Promise.resolve(false);
  pending ??= asker().finally(() => {
    pending = null;
  });
  return pending;
}

/** Whether a response body is the server asking for the password. */
export function isReauthRequired(body: unknown): boolean {
  return typeof body === 'object' && body !== null && (body as { code?: unknown }).code === 'reauth_required';
}
