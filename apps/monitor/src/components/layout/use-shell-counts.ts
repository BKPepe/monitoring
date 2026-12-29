import * as React from 'react';
import { everyWhileVisible } from '@/lib/every-while-visible';
import { ongoingIncidentCount } from '@/lib/ongoing-incidents';

/**
 * The counts the shell shows on every page: open incidents (the Incidenty
 * badge) and the findings that need attention (the bell, the Upozornění badge
 * and its phone tab).
 *
 * Both keep the last known number through a failed refresh - a badge that
 * vanishes on a network blip reads as "all fixed" - but they are marked not
 * known, and the bell may only say "all OK" after fresh, complete answers
 * (W1-A). The findings come from `action=findings&summary=1`: counts only,
 * kept 60 s per viewer on the server, so polling it from every page costs one
 * cached read (N-3).
 */
export interface FindingCounts {
  critical: number;
  warning: number;
  info: number;
}

/**
 * Where a count stands: not answered yet, answered, answered with a failed
 * source (the count is a floor, not the truth), or the call failed.
 */
export type CountState = 'loading' | 'ok' | 'incomplete' | 'failed';

export interface ShellCounts {
  /** Open incident records; null until the first answer. */
  openIncidents: number | null;
  incidentsState: CountState;
  findings: FindingCounts | null;
  findingsState: CountState;
  /** The server said that cron does not run: what the counts are about is the last known state. */
  collectionStopped: boolean;
  refresh: () => Promise<void>;
}

const POLL_MS = 60_000;

/** A summary we can trust: a number total and three number counts. Anything else is "unknown". */
export function readFindingsSummary(
  data: unknown
): { counts: FindingCounts; incomplete: boolean; collectionStopped: boolean } | null {
  if (typeof data !== 'object' || data === null) return null;
  const d = data as { total?: unknown; counts?: unknown; sourceErrors?: unknown; collectionFresh?: unknown };
  if (typeof d.total !== 'number' || typeof d.counts !== 'object' || d.counts === null) return null;
  const c = d.counts as Record<string, unknown>;
  // After a valid total, a severity the server left out had no finding: 0.
  const n = (v: unknown) => (typeof v === 'number' && Number.isFinite(v) && v > 0 ? v : 0);
  return {
    counts: { critical: n(c.critical), warning: n(c.warning), info: n(c.info) },
    incomplete: Array.isArray(d.sourceErrors) && d.sourceErrors.length > 0,
    collectionStopped: d.collectionFresh === false,
  };
}

async function getJson(url: string): Promise<unknown> {
  const r = await fetch(url, { credentials: 'include' });
  if (!r.ok) throw new Error(String(r.status));
  return r.json();
}

/** @param enabled false until somebody is signed in: before that every answer is a refusal. */
export function useShellCounts(enabled = true): ShellCounts {
  const [openIncidents, setOpenIncidents] = React.useState<number | null>(null);
  const [incidentsState, setIncidentsState] = React.useState<CountState>('loading');
  const [findings, setFindings] = React.useState<FindingCounts | null>(null);
  const [findingsState, setFindingsState] = React.useState<CountState>('loading');
  const [collectionStopped, setCollectionStopped] = React.useState(false);
  const alive = React.useRef(true);
  const asked = React.useRef(0);
  const shown = React.useRef({ incidents: 0, findings: 0 });

  const refresh = React.useCallback(async () => {
    const turn = ++asked.current;
    // An answer that comes after the one to a later question is old news. One
    // that is only slow counts, or a slow server would never get a word in.
    const counts = (source: 'incidents' | 'findings') => {
      if (!alive.current || turn < shown.current[source]) return false;
      shown.current[source] = turn;
      return true;
    };
    await Promise.all([
      // The Incidents badge counts THE SAME thing the incidents page shows. Only
      // the outages were counted: an announced incident with no outage read as
      // nothing on the badge and "Vše OK" on the bell, under a page saying 1.
      getJson('/status/api.php?action=incidents')
        .then((data) => {
          if (!counts('incidents')) return;
          const { incidents: live, manualIncidents: records } = (data ?? {}) as {
            incidents?: unknown;
            manualIncidents?: unknown;
          };
          if (Array.isArray(live) && Array.isArray(records)) {
            setOpenIncidents(ongoingIncidentCount(live, records));
            setIncidentsState('ok');
          } else {
            setIncidentsState('failed');
          }
        })
        .catch(() => {
          if (counts('incidents')) setIncidentsState('failed');
        }),
      getJson('/status/api.php?action=findings&summary=1')
        .then((data) => {
          if (!counts('findings')) return;
          const summary = readFindingsSummary(data);
          if (summary) {
            setFindings(summary.counts);
            setFindingsState(summary.incomplete ? 'incomplete' : 'ok');
            setCollectionStopped(summary.collectionStopped);
          } else {
            setFindingsState('failed');
          }
        })
        .catch(() => {
          if (counts('findings')) setFindingsState('failed');
        }),
    ]);
  }, []);

  React.useEffect(() => {
    if (!enabled) return;
    alive.current = true;
    void refresh();
    const stop = everyWhileVisible(() => void refresh(), POLL_MS);
    return () => {
      alive.current = false;
      stop();
    };
  }, [enabled, refresh]);

  return { openIncidents, incidentsState, findings, findingsState, collectionStopped, refresh };
}

/** The findings that ask for action: critical and warning. Info is not an alert. */
export function attentionCount(findings: FindingCounts | null): number | null {
  return findings ? findings.critical + findings.warning : null;
}

/**
 * The same count for a page that speaks about the whole fleet (the shell
 * hands it over as the context of its Outlet). 0 only after a fresh and
 * complete answer about states somebody still checks, like the bell's
 * "all OK", otherwise null: not known.
 */
export function knownAttention({
  findings,
  findingsState,
  collectionStopped,
}: Pick<ShellCounts, 'findings' | 'findingsState' | 'collectionStopped'>) {
  const count = attentionCount(findings);
  return count === 0 && (findingsState !== 'ok' || collectionStopped) ? null : count;
}
