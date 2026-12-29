import * as React from 'react';

/**
 * What a page tells the shell's header: a title more specific than the
 * route's, how fresh its data is, and how to refresh it.
 *
 * The header cannot know a page's data, and it must not pretend to: without a
 * page's freshness there is no LIVE pill at all (a fixed "live" light was the
 * dishonest thing main removed), and without a page's refresh the button
 * remounts the page, which refetches everything it shows.
 */
export interface PageFreshness {
  /** Epoch ms of the newest measurement on the page; null = none yet. */
  at: number | null;
  /** The cadence the data is expected at, in seconds. */
  intervalSecs: number;
  /** The last refresh failed: the page shows the last good data. */
  failed?: boolean;
  /** Epoch ms of the last successful fetch. */
  okAt?: number | null;
  /** Nobody confirms that the collector runs, so a recent `at` is not live. */
  unverified?: boolean;
}

export interface PageChrome {
  title?: string;
  /** Where the back arrow leads when the route alone does not know, the period for example. */
  parent?: string;
  freshness?: PageFreshness | null;
  /** Refetches the page's data; a returned promise keeps the button spinning until it settles. */
  onRefresh?: () => unknown;
}

interface ShellState {
  chrome: PageChrome;
  setChrome: (chrome: PageChrome) => void;
  /** How many forms on the page hold input that is not saved. */
  unsaved: number;
  setUnsaved: React.Dispatch<React.SetStateAction<number>>;
}

const ShellContext = React.createContext<ShellState | null>(null);

export function ShellProvider({ children }: { children: React.ReactNode }) {
  const [chrome, setChrome] = React.useState<PageChrome>({});
  const [unsaved, setUnsaved] = React.useState(0);
  const value = React.useMemo(() => ({ chrome, setChrome, unsaved, setUnsaved }), [chrome, unsaved]);
  return <ShellContext.Provider value={value}>{children}</ShellContext.Provider>;
}

/** The header's side: what the current page registered. Empty outside the shell. */
export function useShellChrome(): PageChrome {
  return React.useContext(ShellContext)?.chrome ?? {};
}

/** The shell's side of useUnsaved(). */
export function useShellUnsaved(): boolean {
  return (React.useContext(ShellContext)?.unsaved ?? 0) > 0;
}

/**
 * A form says that it holds input nobody saved, so the shell asks before the
 * page goes. A page may have more such forms, each says it for itself.
 */
export function useUnsaved(unsaved: boolean) {
  const setUnsaved = React.useContext(ShellContext)?.setUnsaved;
  React.useEffect(() => {
    if (!unsaved || !setUnsaved) return;
    setUnsaved((n) => n + 1);
    return () => setUnsaved((n) => n - 1);
  }, [unsaved, setUnsaved]);
}

/**
 * The page's side. Call it on every render with the current values; they are
 * cleared when the page unmounts, so the next page never inherits a LIVE pill
 * or a refresh handler that is not its own. Outside the shell (tests, the
 * public page) it does nothing.
 */
export function usePageChrome({ title, parent, freshness, onRefresh }: PageChrome) {
  const setChrome = React.useContext(ShellContext)?.setChrome;
  // The handler changes identity on every render of most pages; a ref keeps
  // the registration stable while the header still calls the newest one.
  const refreshRef = React.useRef(onRefresh);
  React.useEffect(() => {
    refreshRef.current = onRefresh;
  });
  const hasRefresh = onRefresh != null;
  const at = freshness?.at ?? null;
  const intervalSecs = freshness?.intervalSecs;
  const failed = freshness?.failed ?? false;
  const okAt = freshness?.okAt ?? null;
  const unverified = freshness?.unverified ?? false;
  const hasFreshness = freshness != null;

  React.useEffect(() => {
    if (!setChrome) return;
    setChrome({
      title,
      parent,
      freshness: hasFreshness ? { at, intervalSecs: intervalSecs ?? 60, failed, okAt, unverified } : null,
      onRefresh: hasRefresh ? () => refreshRef.current?.() : undefined,
    });
  }, [setChrome, title, parent, hasFreshness, at, intervalSecs, failed, okAt, unverified, hasRefresh]);

  React.useEffect(() => {
    if (!setChrome) return;
    return () => setChrome({});
  }, [setChrome]);
}
