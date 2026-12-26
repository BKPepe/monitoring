// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { LanguageProvider } from '@/context/language-context';
import { BRAND_ICON } from '@/lib/brand';
import { PublicHeader, PublicThemeLink } from './public-header';

// The language and the theme chosen in one test must not reach the next one.
beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const header = (logoUrl = '') =>
  render(
    <MemoryRouter basename="/app" initialEntries={['/app/public']}>
      <LanguageProvider>
        <PublicHeader siteTitle="Moje služby" logoUrl={logoUrl} portalUrl="" />
      </LanguageProvider>
    </MemoryRouter>
  );
const logo = (logoUrl: string) => header(logoUrl).container.querySelector('img')!;

describe('Hlavička veřejné stránky', () => {
  it('bez vlastního loga ukáže naši ikonu bez rámečku, podklad má svůj', () => {
    const img = logo('');
    expect(img.getAttribute('src')).toBe(BRAND_ICON);
    expect(img.closest('.bg-inset')).toBeNull();
  });

  it('vlastní logo z nastavení má přednost a stojí v rámečku', () => {
    const img = logo('/status/uploads/logo.png');
    expect(img.getAttribute('src')).toBe('/status/uploads/logo.png');
    expect(img.closest('.bg-inset')).not.toBeNull();
  });

  it('vede k přihlášení, tedy do aplikace', () => {
    header();
    expect(screen.getByRole('link', { name: 'Přihlásit se' }).getAttribute('href')).toBe('/app');
  });

  // A phone used to show only the other language, and "EN" could mean either.
  it('oba jazyky jsou vidět i na telefonu a ten, ve kterém stránka je, je stisknutý', () => {
    header();
    const [cs, en] = ['CS', 'EN'].map((name) => screen.getByRole('button', { name }));
    expect([cs, en].map((b) => b.getAttribute('aria-pressed'))).toEqual(['true', 'false']);
    for (const b of [cs, en]) expect(b.className).not.toContain('hidden');
    fireEvent.click(en);
    expect([cs, en].map((b) => b.getAttribute('aria-pressed'))).toEqual(['false', 'true']);
  });

  it('motiv je na telefonu v patičce slovy, jinde v hlavičce ikonou, a je to jeden a týž', () => {
    render(
      <MemoryRouter basename="/app" initialEntries={['/app/public']}>
        <LanguageProvider>
          <PublicHeader siteTitle="Moje služby" logoUrl="" portalUrl="" />
          <PublicThemeLink />
        </LanguageProvider>
      </MemoryRouter>
    );
    const both = () => screen.getAllByRole('button', { name: /Přepnout na/ });
    const [icon, words] = both();
    expect([icon, words].map((b) => /(^| )(max-)?sm:hidden( |$)/.exec(b.className)?.[0].trim())).toEqual([
      'max-sm:hidden',
      'sm:hidden',
    ]);
    const before = words.textContent;
    fireEvent.click(words);
    expect(both().map((b) => b.getAttribute('aria-label') ?? b.textContent)).toEqual([
      words.textContent,
      words.textContent,
    ]);
    expect(words.textContent).not.toBe(before);
  });
});
