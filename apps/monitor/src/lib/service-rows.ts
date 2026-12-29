import type { ApiMonitor } from '@/api/app-api';
import type { DayUptime } from '@/data/model';
import { isStateItem, type AttentionItem } from '@/lib/attention';
import { maintenanceState } from '@/lib/maintenance';
import { plainText } from '@/lib/plain-text';
import type { SparkSample } from '@/lib/sparkline-segments';
import { monitorStatusKey, statusMeta, type StatusKey, type StatusMeta } from '@/lib/status';

/**
 * The rows of the service overview: a monitor, its state, and what else is
 * wrong with it.
 *
 * An online service can still need a person, because its disk is nearly full
 * or its certificate runs out. A plain green "Online" on such a row
 * contradicts the strip above the list that names the very same service.
 */
export interface ServiceRow {
  monitor: ApiMonitor;
  key: StatusKey;
  /** The colour of the state: amber or red for an online service with a finding. */
  tone: StatusMeta['variant'];
  /** What is wrong beyond the state itself, worst first. */
  findings: AttentionItem[];
  /**
   * The worst of it all: the state itself, unless a finding is worse. The
   * strip above the list names it and the "K řešení" filter goes by it. Null
   * when nobody needs to look.
   */
  problem: AttentionItem | null;
}

/** `attention` is sorted (sortAttention), so a monitor's own items come worst first. */
export function serviceRows(
  monitors: readonly ApiMonitor[],
  attention: readonly AttentionItem[],
  now = Date.now()
): ServiceRow[] {
  const items = new Map<number, AttentionItem[]>();
  for (const item of attention) {
    // An agent update is worth knowing, nothing is wrong.
    if (item.severity !== 'info') items.set(item.monitorId, [...(items.get(item.monitorId) ?? []), item]);
  }
  return monitors.map((monitor) => {
    // From the click, not from the next run of the checks: until then the state is still the old one.
    const key = maintenanceState(monitor, now) === 'active' ? 'maintenance' : monitorStatusKey(monitor);
    const own = items.get(monitor.id) ?? [];
    // An outage is the state itself and the pill already says it.
    const state = own.find(isStateItem) ?? null;
    const findings = own.filter((item) => item !== state);
    const worse = state?.severity !== 'down' && findings[0]?.severity === 'down';
    return {
      monitor,
      key,
      tone: key === 'up' && findings.length > 0 ? (worse ? 'down' : 'warning') : statusMeta(key).variant,
      findings,
      problem: (worse ? null : state) ?? findings[0] ?? null,
    };
  });
}

/** Broken first, fine last, and nothing amber above something red. What went down with its server follows the servers. */
function rank(row: ServiceRow): number {
  if (row.key === 'down') return row.monitor.advice === 'out' ? 0.5 : 0;
  if (row.problem?.severity === 'down') return 1;
  if (row.key === 'unknown_stale') return 2;
  if (row.key === 'warning') return 3;
  if (row.problem) return 4;
  return { unknown_new: 5, maintenance: 6, paused: 7, up: 8 }[row.key];
}

export type ServiceSort = 'state' | 'name' | 'uptime' | 'response';

/** What the list shows: the services in one state, and of them those the search finds. */
export interface ServiceFilter {
  state: 'all' | 'attention' | StatusKey;
  query: string;
}

export const EVERY_SERVICE: ServiceFilter = { state: 'all', query: '' };

const byName = (a: ServiceRow, b: ServiceRow) => a.monitor.name.localeCompare(b.monitor.name);

/** An unmeasured value goes last whichever way the list is sorted: it is unknown, not the best. */
function byValue(a: number | null, b: number | null, order: 1 | -1): number {
  if (a == null || b == null) return Number(a == null) - Number(b == null);
  return (a - b) * order;
}

/** Sorted copy. `uptimeOf` gives a monitor's 30-day availability, null when nothing was measured. */
export function sortServices(
  rows: readonly ServiceRow[],
  sort: ServiceSort,
  uptimeOf: (id: number) => number | null
): ServiceRow[] {
  return [...rows].sort((a, b) => {
    if (sort === 'uptime') {
      return byValue(uptimeOf(a.monitor.id), uptimeOf(b.monitor.id), 1) || byName(a, b);
    }
    if (sort === 'response') {
      return byValue(a.monitor.responseMs, b.monitor.responseMs, -1) || byName(a, b);
    }
    if (sort === 'state') {
      const order = rank(a) - rank(b);
      if (order !== 0) return order;
      // Two states of the same kind: the longer one first. A finding has no start to compare.
      if (a.problem && b.problem && isStateItem(a.problem) && isStateItem(b.problem)) {
        const since = (b.monitor.sinceStatusChangeSeconds ?? 0) - (a.monitor.sinceStatusChangeSeconds ?? 0);
        if (since !== 0) return since;
      }
    }
    return byName(a, b);
  });
}

/** `words` is what a row is searched by beyond its name and target, e.g. its type in the page's language. */
export function filterServices(
  rows: readonly ServiceRow[],
  { state, query }: ServiceFilter,
  words: (row: ServiceRow) => string
): ServiceRow[] {
  const needle = plainText(query.trim());
  return rows.filter((row) => {
    if (state === 'attention' ? !row.problem : state !== 'all' && row.key !== state) return false;
    return plainText(`${row.monitor.name} ${row.monitor.target ?? ''} ${words(row)}`).includes(needle);
  });
}

/**
 * The fleet day by day, for the two traces beside the headline figures: the
 * mean over the services measured that day. A day nobody measured is null, so
 * the trace has a gap there and not a zero.
 */
export function fleetDays(
  series: Readonly<Record<string, readonly DayUptime[]>>,
  ids: readonly number[]
): { uptime: SparkSample[]; response: SparkSample[] } {
  const days = new Map<number, { uptime: number[]; response: number[] }>();
  for (const id of ids) {
    for (const day of series[id] ?? []) {
      const at = day.day ? Date.parse(day.day) : NaN;
      if (Number.isNaN(at)) continue;
      const sums = days.get(at) ?? { uptime: [], response: [] };
      if (day.uptimePct != null) sums.uptime.push(day.uptimePct);
      if (day.avgMs != null) sums.response.push(day.avgMs);
      days.set(at, sums);
    }
  }
  const mean = (values: number[]) =>
    values.length === 0 ? null : values.reduce((sum, value) => sum + value, 0) / values.length;
  const sorted = [...days].sort(([a], [b]) => a - b);
  return {
    uptime: sorted.map(([t, sums]) => ({ t, v: mean(sums.uptime) })),
    response: sorted.map(([t, sums]) => ({ t, v: mean(sums.response) })),
  };
}
