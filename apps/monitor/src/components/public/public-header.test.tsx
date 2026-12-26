// @vitest-environment jsdom
import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { LanguageProvider } from '@/context/language-context';
import { BRAND_ICON } from '@/lib/brand';
import { PublicHeader } from './public-header';

const logo = (logoUrl: string) => {
  const { container } = render(
    <LanguageProvider>
      <PublicHeader siteTitle="Moje služby" logoUrl={logoUrl} portalUrl="" />
    </LanguageProvider>
  );
  return container.querySelector('img')!;
};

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
});
