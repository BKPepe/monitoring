// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { LanguageProvider, useLanguage } from './language-context';

/**
 * The production build fetches the English half of the dictionary when it is
 * asked for. Until it is here the page stays Czech, and when it did not come
 * the click on EN did nothing and only the console knew why.
 */
let stored: Map<string, string>;
let arrive: () => Promise<void>;
let fail: () => Promise<void>;
/** English on its way, as in the build. In the source both halves are here. */
const prepare = vi.fn((lang: 'cs' | 'en'): Promise<void> | null =>
  lang === 'cs'
    ? null
    : new Promise((resolve, reject) => {
        arrive = () => act(async () => resolve());
        fail = () => act(async () => reject(new Error('404')));
      })
);

beforeEach(() => {
  stored = new Map([['bk_lang', 'cs']]);
  vi.stubGlobal('localStorage', {
    getItem: (k: string) => stored.get(k) ?? null,
    setItem: (k: string, v: string) => void stored.set(k, v),
  });
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

function Page() {
  const { lang, setLang } = useLanguage();
  return (
    <>
      <output data-testid="lang">{lang}</output>
      <button onClick={() => setLang('cs')}>CS</button>
      <button onClick={() => setLang('en')}>EN</button>
    </>
  );
}
const start = (noEnglish?: boolean) =>
  render(
    <LanguageProvider prepare={prepare} noEnglish={noEnglish}>
      <Page />
    </LanguageProvider>
  );
const click = (name: string) => fireEvent.click(screen.getByRole('button', { name }));
const shown = () => screen.getByTestId('lang').textContent;

describe('Přepnutí do angličtiny, která se teprve stahuje', () => {
  it('stránka zůstane česká, dokud angličtina nedorazí', async () => {
    start();
    click('EN');
    expect(shown()).toBe('cs');
    await arrive();
    expect(shown()).toBe('en');
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('kdo si to mezitím rozmyslel, zůstane u češtiny', async () => {
    start();
    click('EN');
    click('CS');
    await arrive();
    expect([shown(), stored.get('bk_lang')]).toEqual(['cs', 'cs']);
  });

  it('volba se uloží hned, takže po novém načtení aplikace platí', () => {
    start();
    click('EN');
    expect(stored.get('bk_lang')).toBe('en');
  });

  it('když nedorazí, stránka to řekne anglicky a po chvíli zpráva zmizí', async () => {
    vi.useFakeTimers();
    start();
    click('EN');
    await fail();
    expect(shown()).toBe('cs');
    const said = screen.getByRole('alert');
    expect(said.textContent).toBe('English did not load. Check the connection and try again.');
    expect(said.lang).toBe('en');
    await act(() => vi.advanceTimersByTimeAsync(10_000));
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('nový pokus zprávu smaže a neúspěch opuštěné volby nikoho nezajímá', async () => {
    start();
    click('EN');
    await fail();
    click('EN');
    expect(screen.queryByRole('alert')).toBeNull();
    click('CS');
    await fail();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('když se stránka kvůli chybějícímu souboru právě načítá znovu, mlčí', async () => {
    const { reloadOncePerBuild } = await import('@/lib/stale-build');
    start();
    click('EN');
    reloadOncePerBuild('x', { getItem: () => null, setItem: () => {} }, () => {});
    await fail();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('start bez angličtiny je český i s přepínačem, ne napůl anglický, a řekne proč', async () => {
    stored.set('bk_lang', 'en');
    start(true);
    expect(shown()).toBe('cs');
    expect(screen.getByRole('alert').textContent).toContain('English did not load.');
    click('EN');
    await arrive();
    expect(shown()).toBe('en');
    expect(screen.queryByRole('alert')).toBeNull();
  });
});
