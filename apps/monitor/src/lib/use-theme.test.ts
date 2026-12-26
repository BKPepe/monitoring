// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, renderHook } from '@testing-library/react';

/**
 * What the browser keeps of the theme: the visitor's own pick, nothing else.
 *
 * The hook wrote the theme on the first render, so a look at the public page,
 * which opens dark, stored dark for /app as well, and the privacy page could
 * not say that nothing is stored for somebody who only looks.
 */
const stored = new Map<string, string>();

beforeEach(() => {
  stored.clear();
  vi.stubGlobal('localStorage', {
    getItem: (key: string) => stored.get(key) ?? null,
    setItem: (key: string, value: string) => void stored.set(key, value),
  });
  // The system asks for the light theme.
  vi.stubGlobal(
    'matchMedia',
    vi.fn(() => ({ matches: true, addEventListener: () => {}, removeEventListener: () => {} }))
  );
  // The theme lives in the module, one for the page: every test is a new page.
  vi.resetModules();
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  window.history.replaceState(null, '', '/');
});

async function open(path: string) {
  window.history.replaceState(null, '', path);
  const { useTheme } = await import('./use-theme');
  return renderHook(() => useTheme());
}

describe('useTheme', () => {
  it('pouhé otevření stránky nic neuloží', async () => {
    const { result } = await open('/app/public');
    expect(result.current.theme).toBe('dark');
    expect(document.documentElement.classList.contains('dark')).toBe(true);
    expect(stored.size).toBe(0);
  });

  it('přepnutí se uloží a platí i na další stránce', async () => {
    const { result } = await open('/app/public');
    act(() => result.current.toggle());
    expect(result.current.theme).toBe('light');
    expect(document.documentElement.classList.contains('dark')).toBe(false);
    expect([...stored]).toEqual([['bk-theme', 'light']]);

    vi.resetModules();
    const next = await open('/app/public');
    expect(next.result.current.theme).toBe('light');
  });

  it('návštěva veřejné stránky neurčí vzhled aplikace, tam rozhoduje systém', async () => {
    await open('/app/public');
    vi.resetModules();
    const { result } = await open('/app/');
    expect(result.current.theme).toBe('light');
  });

  it('se zakázaným úložištěm se vzhled přepne také', async () => {
    vi.stubGlobal('localStorage', {
      getItem: () => {
        throw new Error('blocked');
      },
      setItem: () => {
        throw new Error('blocked');
      },
    });
    const { result } = await open('/app/public');
    act(() => result.current.toggle());
    expect(result.current.theme).toBe('light');
  });
});
