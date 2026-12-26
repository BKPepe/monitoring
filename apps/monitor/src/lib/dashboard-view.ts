import * as React from 'react';
import { useSearchParams } from 'react-router';

/** The overview's three views: the service list, the same list with metrics, and the user's own panels. */
export type DashboardView = 'summary' | 'metrics' | 'panels';

/** What this browser chose last. Named on the privacy page (pages/privacy-text.ts). */
const KEY = 'bk_dashboard_view';

const isView = (value: unknown): value is DashboardView =>
  value === 'summary' || value === 'metrics' || value === 'panels';

function remembered(): DashboardView {
  try {
    const stored = localStorage.getItem(KEY);
    return isView(stored) ? stored : 'summary';
  } catch {
    return 'summary';
  }
}

/**
 * The view in the address wins, then the one this browser chose last, then
 * the summary. Only the choice itself is remembered: a link somebody sent
 * opens its view once and changes nobody's default, and neither does a button
 * that needs another view to show its answer (`remember` false).
 *
 * The switch replaces the history entry. With an entry of its own, "back"
 * would lead to an address without a view, which shows the remembered one,
 * the page the reader is already on.
 */
export function useDashboardView(): [DashboardView, (view: DashboardView, remember?: boolean) => void] {
  const [params, setParams] = useSearchParams();
  const [stored, setStored] = React.useState(remembered);
  const asked = params.get('view');

  const choose = React.useCallback(
    (view: DashboardView, remember = true) => {
      if (remember) {
        setStored(view);
        try {
          localStorage.setItem(KEY, view);
        } catch {
          // Blocked storage: the view lasts for this visit.
        }
      }
      setParams(
        (current) => {
          const next = new URLSearchParams(current);
          // An address without a view opens the remembered one.
          if (view === 'summary' && remember) next.delete('view');
          else next.set('view', view);
          return next;
        },
        { replace: true }
      );
    },
    [setParams]
  );

  return [isView(asked) ? asked : stored, choose];
}
