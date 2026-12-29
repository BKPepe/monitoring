import * as React from 'react';
import type { MetricRange } from '@/api/types';
import { windowFor } from '@/lib/chart-window';
import type { SparkSample } from '@/lib/sparkline-segments';

/** Small trends by device, and the window they cover. */
export interface Traces {
  /** No entry until a device answered or failed to, null when it never answered. */
  points: Record<number, SparkSample[] | null>;
  window: { from: number; to: number } | null;
}

/**
 * One metric of several devices, one light request for each. Keyed on the ids:
 * the minute refresh brings a new list every time and must not ask for every
 * trend again. `refreshKey` moves when they are worth it, and a device that
 * did not answer then keeps the trend it has.
 */
export function useTraces(ids: number[], metric: string, range: MetricRange, refreshKey: number): Traces {
  const [traces, setTraces] = React.useState<Traces>({ points: {}, window: null });
  const key = ids.join(',');
  React.useEffect(() => {
    if (key === '') return;
    let active = true;
    const asked = key.split(',').map(Number);
    Promise.all(
      asked.map((id) =>
        fetch(`/status/api.php?action=metric_series&monitor_id=${id}&metric=${metric}&period=${range}`, {
          credentials: 'include',
        })
          .then((r) => (r.ok ? r.json() : null))
          .then((data): SparkSample[] | null =>
            // Nulls stay: a stretch nobody measured is a gap, not a line across it.
            Array.isArray(data?.points)
              ? data.points.map(([at, v]: [number, number | null]) => ({
                  t: at * 1000,
                  v: typeof v === 'number' ? v : null,
                }))
              : null
          )
          .catch(() => null)
      )
    ).then((answers) => {
      if (!active) return;
      setTraces((old) => ({
        points: Object.fromEntries(asked.map((id, i) => [id, answers[i] ?? old.points[id] ?? null])),
        window: windowFor(range, Date.now()),
      }));
    });
    return () => {
      active = false;
    };
  }, [key, metric, range, refreshKey]);
  return traces;
}
