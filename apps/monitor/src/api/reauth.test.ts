// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { installCsrfFetch } from './csrf-fetch';
import { setCsrfToken } from './app-api';
import { isReauthRequired, requestReauth, setReauthAsker } from './reauth';

/**
 * R356: a sensitive action with a password older than ten minutes comes back
 * as 403 with code reauth_required. The fetch wrapper asks the dialog for the
 * password and sends the request once more. Any other 403 (a missing CSRF
 * token) goes back to the caller untouched.
 */
const answer = (body: unknown, status: number) =>
  new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

let calls: string[];

function stubServer(first: Response) {
  let n = 0;
  calls = [];
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      calls.push(String(input));
      n += 1;
      return Promise.resolve(n === 1 ? first : answer({ success: true }, 200));
    })
  );
  installCsrfFetch();
}

beforeEach(() => setCsrfToken('token'));

afterEach(() => {
  setReauthAsker(null);
  vi.unstubAllGlobals();
});

describe('Heslo pro citlivé akce (R356)', () => {
  it('pozná jen odpověď se svým kódem', () => {
    expect(isReauthRequired({ code: 'reauth_required', error: 'x' })).toBe(true);
    expect(isReauthRequired({ error: 'Neplatný CSRF token' })).toBe(false);
    expect(isReauthRequired(null)).toBe(false);
  });

  it('bez dialogu se nikoho neptá', async () => {
    await expect(requestReauth()).resolves.toBe(false);
  });

  it('po zadaném hesle pošle požadavek ještě jednou', async () => {
    const asker = vi.fn(() => Promise.resolve(true));
    setReauthAsker(asker);
    stubServer(answer({ error: 'Potvrďte prosím své heslo.', code: 'reauth_required' }, 403));
    const res = await fetch('/status/api.php?action=save_user', { method: 'POST', body: '{"id":1}' });
    expect(res.status).toBe(200);
    expect(asker).toHaveBeenCalledOnce();
    expect(calls).toEqual(['/status/api.php?action=save_user&lang=cs', '/status/api.php?action=save_user&lang=cs']);
  });

  it('zavřený dialog vrátí původní odpověď a nic znovu neposílá', async () => {
    setReauthAsker(() => Promise.resolve(false));
    stubServer(answer({ error: 'Potvrďte prosím své heslo.', code: 'reauth_required' }, 403));
    const res = await fetch('/status/api.php?action=delete_user', { method: 'POST', body: '{"id":2}' });
    expect(res.status).toBe(403);
    expect(((await res.json()) as { code?: string }).code).toBe('reauth_required');
    expect(calls).toHaveLength(1);
  });

  it('jiná 403 dialog neotevře', async () => {
    const asker = vi.fn(() => Promise.resolve(true));
    setReauthAsker(asker);
    stubServer(answer({ error: 'Neplatný CSRF token' }, 403));
    const res = await fetch('/status/api.php?action=save_settings', { method: 'POST', body: '{}' });
    expect(res.status).toBe(403);
    expect(asker).not.toHaveBeenCalled();
    expect(calls).toHaveLength(1);
  });

  it('dva požadavky naráz sdílí jeden dialog', async () => {
    let release: (ok: boolean) => void = () => {};
    const asker = vi.fn(() => new Promise<boolean>((resolve) => (release = resolve)));
    setReauthAsker(asker);
    const first = requestReauth();
    const second = requestReauth();
    release(true);
    await expect(Promise.all([first, second])).resolves.toEqual([true, true]);
    expect(asker).toHaveBeenCalledOnce();
  });
});
