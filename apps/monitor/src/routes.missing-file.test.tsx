// @vitest-environment jsdom
import type * as React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';

/**
 * A page whose file did not arrive. While the new build was on its way the
 * screen said that a TypeError had happened, and at the second failure that
 * an update had been found, which nobody knew.
 */
const LOADING = 'Načítám stránku…';
const NOT_LOADED = 'Stránku se nepodařilo načíst';
const missing = () => new TypeError('Failed to fetch dynamically imported module: https://x.test/app/assets/a-1.js');

let online: boolean;
const reload = vi.fn();
beforeEach(() => {
  // Whether a reload is on its way is the module's own memory.
  vi.resetModules();
  reload.mockClear();
  online = true;
  const data = new Map<string, string>();
  vi.stubGlobal('__APP_VERSION__', '0.0.0-test');
  vi.stubGlobal('sessionStorage', {
    getItem: (k: string) => data.get(k) ?? null,
    setItem: (k: string, v: string) => void data.set(k, v),
  });
  vi.spyOn(navigator, 'onLine', 'get').mockImplementation(() => online);
  vi.spyOn(console, 'error').mockImplementation(() => {});
});
afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

/** The app with a page that fell on `error`. */
async function open(error: () => Error) {
  const { createMemoryRouter, RouterProvider } = await import('react-router');
  const { LanguageProvider } = await import('@/context/language-context');
  const { GlobalErrorBoundary } = await import('./routes');
  vi.stubGlobal('location', { reload, search: '', href: 'https://x.test/app/', pathname: '/app/' });
  function Page(): React.ReactNode {
    throw error();
  }
  const router = createMemoryRouter([
    {
      path: '/',
      element: (
        <GlobalErrorBoundary>
          <Page />
        </GlobalErrorBoundary>
      ),
    },
  ]);
  cleanup();
  render(
    <LanguageProvider>
      <RouterProvider router={router} />
    </LanguageProvider>
  );
}

describe('Soubor stránky nedorazil', () => {
  it('poprvé se aplikace načte znovu a do té doby říká, že se načítá', async () => {
    await open(missing);
    expect(reload).toHaveBeenCalledTimes(1);
    expect(screen.getByRole('status').textContent).toBe(LOADING);
    expect(screen.queryByRole('heading')).toBeNull();
  });

  it('chyba, kterou po sobě nechá zachycený soubor, není na obrazovce ani na okamžik', async () => {
    const { reloadOncePerBuild } = await import('@/lib/stale-build');
    reloadOncePerBuild('0.0.0-test', sessionStorage, reload);
    await open(() => new TypeError("Cannot read properties of undefined (reading 'SettingsPage')"));
    expect(screen.getByRole('status').textContent).toBe(LOADING);
    expect(document.body.textContent).not.toContain('Cannot read');
  });

  it('bez připojení zůstane aplikace a řekne, že se stránka nenačetla', async () => {
    online = false;
    await open(missing);
    expect(reload).not.toHaveBeenCalled();
    expect(screen.getByRole('heading').textContent).toBe(NOT_LOADED);
    expect(document.body.textContent).toContain('Zkontrolujte připojení a zkuste to znovu.');
    expect(screen.getByRole('button', { name: 'Zkusit znovu' })).toBeTruthy();
  });

  it('podruhé netvrdí žádnou aktualizaci', async () => {
    sessionStorage.setItem('bk-stale-build-reload:0.0.0-test', '1');
    await open(missing);
    expect(reload).not.toHaveBeenCalled();
    expect(screen.getByRole('heading').textContent).toBe(NOT_LOADED);
    expect(document.body.textContent).not.toMatch(/aktualiz/i);
    // The name of the file helps whoever uploaded only half of a release.
    expect(document.body.textContent).toContain('assets/a-1.js');
  });
});
