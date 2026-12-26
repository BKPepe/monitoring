import * as React from 'react';

/**
 * Whether a media query matches, and again whenever that changes.
 *
 * For a list whose phone and desktop forms differ too much for CSS. Drawing
 * both and hiding one is fine for a few rows, but thirty day cells per
 * service would be in the page twice.
 */
export function useMediaQuery(query: string): boolean {
  const subscribe = React.useCallback(
    (notify: () => void) => {
      const list = window.matchMedia(query);
      list.addEventListener('change', notify);
      return () => list.removeEventListener('change', notify);
    },
    [query]
  );
  return React.useSyncExternalStore(subscribe, () => window.matchMedia(query).matches);
}
