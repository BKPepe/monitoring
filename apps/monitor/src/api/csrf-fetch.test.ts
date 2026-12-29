// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, setCsrfToken } from './app-api';
import { installCsrfFetch } from './csrf-fetch';
import { setReauthAsker } from './reauth';

/**
 * A request that no server answered. The browser's own words went to the page
 * as they are ("Failed to fetch", "Load failed"), English on a Czech page and
 * different in every browser, and a read could wait for minutes.
 */
const READ = '/status/api.php?action=monitors';
const WRITE = '/status/api.php?action=save_monitor';

let network: ReturnType<typeof vi.fn<(input: RequestInfo | URL, init?: RequestInit) => Promise<Response>>>;

beforeEach(() => {
  setCsrfToken('token');
  network = vi.fn(() => Promise.reject(new TypeError('Failed to fetch')));
  vi.stubGlobal('fetch', network);
  installCsrfFetch();
});

afterEach(() => {
  setReauthAsker(null);
  vi.useRealTimers();
  vi.unstubAllGlobals();
  document.documentElement.lang = 'cs';
});

/** What a page prints for a request that failed. */
const told = (url: string, init?: RequestInit) =>
  fetch(url, init).then(
    () => null,
    (error: unknown) => error
  );
const post = (url: string) => told(url, { method: 'POST', body: '{}' });

describe('Požadavek, na který nikdo neodpověděl', () => {
  it('čtení to řekne jazykem stránky, ne slovy prohlížeče', async () => {
    expect(await told(READ)).toEqual(new ApiError('Server neodpověděl, zkontrolujte připojení', 0));
    document.documentElement.lang = 'en';
    expect(await told(READ)).toEqual(new ApiError('The server did not answer, check the connection', 0));
  });

  it('zápis přizná, že se mohl i provést', async () => {
    const text = 'Server neodpověděl, takže není jisté, že se to provedlo. Zkontrolujte připojení.';
    expect(await post(WRITE)).toEqual(new ApiError(text, 0));
  });

  it('přihlášení nic nemění, takže má větu jako čtení', async () => {
    const text = 'Server neodpověděl, zkontrolujte připojení';
    expect(await post('/status/api.php?action=login')).toEqual(new ApiError(text, 0));
  });

  it('co zrušila sama stránka, projde beze změny', async () => {
    network.mockImplementation((_, init) => {
      const signal = init?.signal as AbortSignal;
      return new Promise((_, reject) => signal.addEventListener('abort', () => reject(signal.reason)));
    });
    const page = new AbortController();
    const asked = told(READ, { signal: page.signal });
    page.abort();
    expect(await asked).toBe(page.signal.reason);
    // Given up on before it was asked: nothing may be read for it either.
    void told(READ, { signal: page.signal });
    expect(network.mock.lastCall?.[1]?.signal?.aborted).toBe(true);
  });

  it('zápis poslaný znovu po zadání hesla mluví stejně', async () => {
    setReauthAsker(() => Promise.resolve(true));
    network.mockResolvedValueOnce(new Response('{"code":"reauth_required"}', { status: 403 }));
    expect(((await post(WRITE)) as Error).message).toMatch(/^Server neodpověděl, takže není jisté/);
    expect(network).toHaveBeenCalledTimes(2);
  });

  describe('čas', () => {
    /** A server that takes the connection and never answers. */
    const silent = (_: unknown, init?: RequestInit) =>
      new Promise<Response>((_, reject) => init?.signal?.addEventListener('abort', () => reject(init.signal?.reason)));

    it('čtení skončí po dvou minutách, zápis čeká, dokud čeká prohlížeč', async () => {
      vi.useFakeTimers();
      network.mockImplementation(silent);
      const ended: string[] = [];
      void told(READ).then((error) => ended.push((error as Error).message));
      void post(WRITE).then(() => ended.push('zápis'));
      await vi.advanceTimersByTimeAsync(119_000);
      expect(ended).toEqual([]);
      await vi.advanceTimersByTimeAsync(2_000);
      expect(ended).toEqual(['Server neodpověděl, zkontrolujte připojení']);
      await vi.advanceTimersByTimeAsync(1_000_000);
      expect(ended).toHaveLength(1);
    });

    it('odpověď, která už přichází, žádný čas nepřeruší', async () => {
      vi.useFakeTimers();
      network.mockResolvedValue(new Response('{}'));
      await fetch(READ);
      await vi.advanceTimersByTimeAsync(1_000_000);
      expect(network.mock.calls[0][1]?.signal?.aborted).toBe(false);
    });
  });
});

/**
 * The server words its refusals in the language it is asked in. Only some
 * requests named one, so an English page read "Název incidentu je povinný."
 */
describe('Jazyk stránky', () => {
  const asked = async (url: string, init?: RequestInit) => {
    network.mockImplementation(() => Promise.resolve(new Response('{}')));
    await fetch(url, init);
    return network.mock.calls.map(([input]) => String(input));
  };

  it('řekne ho každé čtení i zápis', async () => {
    expect(await asked(READ)).toEqual([`${READ}&lang=cs`]);
    network.mockClear();
    document.documentElement.lang = 'en';
    expect(await asked(WRITE, { method: 'POST', body: '{}' })).toEqual([`${WRITE}&lang=en`]);
  });

  it('kdo si jazyk zvolil sám, tomu zůstane', async () => {
    expect(await asked(`${READ}&lang=en`)).toEqual([`${READ}&lang=en`]);
    network.mockClear();
    expect(await asked('/status/api.php?lang=en&action=monitors')).toEqual(['/status/api.php?lang=en&action=monitors']);
  });

  it('parametr, který tak jen končí, se s ním neplete', async () => {
    expect(await asked(`${READ}&email_lang=en`)).toEqual([`${READ}&email_lang=en&lang=cs`]);
  });

  it('adresa bez parametrů dostane první', async () => {
    expect(await asked('/status/api.php')).toEqual(['/status/api.php?lang=cs']);
  });

  it('jinam než do api.php nic nepřidává', async () => {
    expect(await asked('/app/assets/neco.json?x=1')).toEqual(['/app/assets/neco.json?x=1']);
  });

  it('zápis poslaný znovu po zadání hesla ho má taky', async () => {
    setReauthAsker(() => Promise.resolve(true));
    network
      .mockResolvedValueOnce(new Response('{"code":"reauth_required"}', { status: 403 }))
      .mockResolvedValueOnce(new Response('{}'));
    document.documentElement.lang = 'en';
    await fetch(WRITE, { method: 'POST', body: '{}' });
    expect(network.mock.calls.map(([input]) => String(input))).toEqual([`${WRITE}&lang=en`, `${WRITE}&lang=en`]);
  });
});
