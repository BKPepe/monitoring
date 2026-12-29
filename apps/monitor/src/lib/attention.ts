import type { ApiMonitor } from '@/api/app-api';
import { certificateProblem } from '@/lib/certificate';
import { maintenanceState } from '@/lib/maintenance';
import { monitorStatusKey } from '@/lib/status';

export interface AttentionItem {
  key: string;
  /** monitors.id - the /infrastructure/:id segment, never an asset_id (W1-D2). */
  monitorId: number;
  name: string;
  /**
   * 'info' = worth knowing, nothing is wrong (an agent update) - the same
   * scale the server's findings feed uses (bk_attention_reasons), so the
   * dashboard list and the feed never disagree on how bad a row is (CR-5).
   */
  severity: 'down' | 'warning' | 'info';
  text: string;
}

/**
 * The item says what the monitor's own state is (down, warning, a silent
 * agent) and not a finding beside it. Only such an item has a start the server
 * measured: a full disk or an expiring certificate gets no invented "since".
 */
export function isStateItem(item: Pick<AttentionItem, 'key'>): boolean {
  return /^(down|warn|silent)-/.test(item.key);
}

/** Message translation - the dashboard passes t(), tests a simple stand-in. */
export interface AttentionLabels {
  /** Of one that is down with its server the server is what to look at, and a server is no service. */
  down: (m: ApiMonitor) => string;
  warning: string;
  /** An agent that reported and went quiet (unknown_stale, decision 5.10). */
  silent: string;
  unreachable: string;
  sslExpired: string;
  sslExpiring: (days: number) => string;
  /** The certificate does not pass, whatever its days say. */
  sslInvalid: string;
  agentUpdate: (version: string) => string;
  metricHigh: (metric: string, value: number) => string;
}

/**
 * The limits where a monitor carries none: nobody set one, or an older server
 * did not send them. The same as the server's BK_DEFAULT_THRESHOLDS, so what
 * the app calls a problem is what the alert goes by. Where the admin
 * configured a limit, that limit decides.
 */
export const DEFAULT_THRESHOLDS = { cpu: 90, ram: 95, hdd: 90 };

/**
 * Where a value sits against its limit: at or above it is critical, within the
 * warning band below it is a warning. The band is fifteen points, the same one
 * the server derives for its own thresholds, so the app and the alert agree.
 *
 * Three different ladders lived in the UI (90/75 on one tile, 80/60 in the
 * table, a flat 90 in this file) and none of them read the limit the admin set.
 */
export function metricSeverity(value: number | null | undefined, limit: number): 'up' | 'warning' | 'down' | null {
  if (typeof value !== 'number' || !Number.isFinite(value)) return null;
  if (value >= limit) return 'down';
  return value >= limit - 15 ? 'warning' : 'up';
}

/**
 * The limit a metric is judged against: the effective one the server resolved
 * (preset first, then the monitor's own), and the default only without one.
 *
 * Deliberately NOT the raw cpuThreshold/ramThreshold/hddThreshold fields: the
 * server fills those with a default and they ignore a preset, so a monitor
 * whose preset says "warn at 70" was coloured against 90.
 */
export function thresholdFor(m: ApiMonitor, metric: 'cpu' | 'ram' | 'hdd'): number {
  const effective = m.effectiveThresholds?.[metric];
  return typeof effective === 'number' && effective > 0 ? effective : DEFAULT_THRESHOLDS[metric];
}

/**
 * How many days before certificate expiry alerts start when the caller does
 * not know the server's `ssl_alert_days` - the server's own default.
 */
export const SSL_ATTENTION_DAYS = 14;

export interface AttentionOptions {
  /**
   * The server's ssl_alert_days (websites_overview.sslAlertDays). A fixed 14
   * here while cron alerted at 30 meant a mail about a certificate the
   * dashboard still called fine (CR-5).
   */
  sslAlertDays?: number | null;
  /** The time maintenance windows are judged by, for tests. */
  now?: number;
}

const SEVERITY_RANK: Record<AttentionItem['severity'], number> = { down: 0, warning: 1, info: 2 };

/**
 * Nobody is called to such a monitor: whoever switched it off knows, and the
 * server's daily report leaves it out too. The flag counts from the click, the
 * state follows with the next run of the checks.
 */
export function isQuiet(m: ApiMonitor, now: number): boolean {
  return m.status === 'paused' || maintenanceState(m, now) === 'active';
}

/**
 * Outages first, then warnings, then information. Within a severity by name,
 * and what went down with its server follows the servers. The items of one
 * monitor that are equally bad keep their order.
 */
export function sortAttention(items: readonly AttentionItem[], monitors: readonly ApiMonitor[]): AttentionItem[] {
  const withServer = new Set(monitors.filter((m) => m.advice === 'out').map((m) => m.id));
  const rank = (item: AttentionItem) =>
    SEVERITY_RANK[item.severity] + (item.severity === 'down' && withServer.has(item.monitorId) ? 0.5 : 0);
  return [...items].sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name));
}

/**
 * Builds the list for the "Needs attention" section.
 *
 * Returns ONLY real, currently valid problems derived from measured data -
 * no padding. An empty list is good news, not an error.
 *
 * One monitor can contribute several items (it runs, but the disk is filling
 * and its certificate expires too) - by design, every problem needs
 * its own row.
 */
export function buildNeedsAttention(
  monitors: ApiMonitor[],
  labels: AttentionLabels,
  options: AttentionOptions = {}
): AttentionItem[] {
  const items: AttentionItem[] = [];
  const sslLimit =
    typeof options.sslAlertDays === 'number' && options.sslAlertDays > 0 ? options.sslAlertDays : SSL_ATTENTION_DAYS;

  for (const m of monitors) {
    if (isQuiet(m, options.now ?? Date.now())) continue;

    if (m.status === 'down') {
      items.push({
        key: `down-${m.id}`,
        monitorId: m.id,
        name: m.name,
        severity: 'down',
        // The outage and its reason are one line. While the whole server is down, that is the reason.
        text: m.unreachableTarget && m.advice !== 'out' ? labels.unreachable : labels.down(m),
      });
    } else if (m.status === 'warning') {
      items.push({
        key: `warn-${m.id}`,
        monitorId: m.id,
        name: m.name,
        severity: 'warning',
        text: labels.warning,
      });
    } else if (monitorStatusKey(m) === 'unknown_stale') {
      // The verdict above counts a silent agent as a problem; the list that
      // names the problems must name it too, or the first screen says
      // "1 agent mlčí" over "Nic nevyžaduje pozornost".
      items.push({
        key: `silent-${m.id}`,
        monitorId: m.id,
        name: m.name,
        severity: 'warning',
        text: labels.silent,
      });
    }

    // A service checked from outside stays online while the agent on its
    // machine is silent, and nothing the agent measures is judged then. Of a
    // server or a router the state above says it already.
    const isAgent = m.type === 'vps' || m.type === 'openwrt';
    if (m.agentSilent === true && !(isAgent && (m.status === 'down' || m.status === 'unknown'))) {
      items.push({
        key: `agent-silent-${m.id}`,
        monitorId: m.id,
        name: m.name,
        severity: 'warning',
        text: labels.silent,
      });
    }

    if (m.unreachableTarget && m.status !== 'down') {
      items.push({
        key: `unreach-${m.id}`,
        monitorId: m.id,
        name: m.name,
        severity: 'warning',
        text: labels.unreachable,
      });
    }

    const sslDays = m.details?.ssl_days_remaining;
    if (typeof sslDays === 'number' && sslDays <= sslLimit) {
      items.push({
        key: `ssl-${m.id}`,
        monitorId: m.id,
        name: m.name,
        // 0 are the last 24 hours of a certificate that still holds.
        severity: sslDays < 0 ? 'down' : 'warning',
        text: sslDays < 0 ? labels.sslExpired : labels.sslExpiring(sslDays),
      });
    }
    // The expired one is said just above (bk_attention_reasons).
    const certState = m.details?.cert_state;
    const certExpired = certState === 'expired' && typeof sslDays === 'number' && sslDays < 0;
    if (!certExpired && certificateProblem(certState, null, (_key, words) => words) !== null) {
      items.push({
        key: `cert-${m.id}`,
        monitorId: m.id,
        name: m.name,
        severity: 'warning',
        text: labels.sslInvalid,
      });
    }

    if (m.agentUpdateAvailable) {
      // An older agent still measures correctly: worth knowing, not a problem.
      items.push({
        key: `agent-${m.id}`,
        monitorId: m.id,
        name: m.name,
        severity: 'info',
        text: labels.agentUpdate(m.agentUpdateAvailable),
      });
    }

    // The limit the admin set on THIS monitor decides. A single hardcoded 90
    // meant a disk configured to warn at 70 stayed silent until 90, and a
    // monitor deliberately allowed to sit at 95 nagged every minute.
    for (const [metric, value, key] of [
      // The minute of a router's own speed test loads its CPU, and no alert goes by it.
      ['CPU', m.details?.speedtest_active === true ? null : m.cpu, 'cpu'],
      ['RAM', m.ram, 'ram'],
      ['Disk', m.hdd, 'hdd'],
    ] as const) {
      // An unmeasured metric (null) never creates an alert.
      if (typeof value === 'number' && value >= thresholdFor(m, key)) {
        items.push({
          key: `${metric}-${m.id}`,
          monitorId: m.id,
          name: m.name,
          severity: 'warning',
          text: labels.metricHigh(metric, Math.round(value)),
        });
      }
    }
  }

  return sortAttention(items, monitors);
}
