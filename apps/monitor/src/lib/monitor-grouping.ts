import type { ApiMonitor } from '@/api/app-api';
import { servicesOn } from './monitor-server';
import { reportIsOld } from './monitor-type';

/**
 * Orders monitors so that the services of a server stand right after it, as
 * its children. A group stands where the first of it would: the rows come with
 * the troubled ones first, and a crashed service must not sink with a server
 * that runs. Which server a service runs on decides the API (monitor_server.php).
 */
export function nestUnderServers(rows: ApiMonitor[]): { row: ApiMonitor; child: boolean }[] {
  const listed = new Set(rows.map((m) => m.id));
  const groups = new Map<number, ApiMonitor[]>();
  for (const m of rows) {
    // The server may be left out by a filter, or not the viewer's to see.
    const head = m.server && listed.has(m.server.id) ? m.server.id : m.id;
    const group = groups.get(head) ?? [];
    if (m.id === head) group.unshift(m);
    else group.push(m);
    groups.set(head, group);
  }
  return [...groups].flatMap(([head, group]) => group.map((row) => ({ row, child: row.id !== head })));
}

/** An outage that goes on, and what is down because of it. */
export interface OutageGroup<T> {
  outage: T;
  /** The outages of the services on that server. Each has an incident of its own. */
  services: T[];
  /** What only the server's agent looks after. Nothing measured these down, so they have no outage to list. */
  agentServices: ApiMonitor[];
}

/**
 * Puts the outage of a service under the one of its server when the server is
 * why the service is down. That is the API's to say (`advice` is 'out'): two
 * outages at one time are not enough, a server's monitor is also down for a
 * process it misses.
 *
 * A group stands where the first of it would, as above. An outage whose server
 * has none in the list stands by itself, so nothing is left out.
 */
export function groupOutages<T extends { monitor_id: number }>(
  outages: readonly T[],
  monitors: readonly ApiMonitor[]
): OutageGroup<T>[] {
  const listed = new Map(monitors.map((m) => [m.id, m]));
  const down = new Set(outages.map((o) => o.monitor_id));
  const groups = new Map<number, T[]>();
  for (const outage of outages) {
    const monitor = listed.get(outage.monitor_id);
    const server = monitor?.advice === 'out' ? monitor.server?.id : undefined;
    const head = server !== undefined && down.has(server) ? server : outage.monitor_id;
    const group = groups.get(head) ?? [];
    if (outage.monitor_id === head) group.unshift(outage);
    else group.push(outage);
    groups.set(head, group);
  }
  return [...groups].map(([head, [outage, ...services]]) => ({
    outage,
    services,
    agentServices: servicesOn(head, monitors).filter((m) => m.downWithServer),
  }));
}

/** CPU/RAM of an agent-side check's process from the rankings of its server's agent, while that one still reports. */
export function processUsage(row: ApiMonitor, rows: ApiMonitor[]): { cpu: number | null; ram: number | null } {
  if ((row.type || '').toLowerCase() !== 'agent_service') return { cpu: row.cpu, ram: row.ram };
  const server = rows.find((m) => m.id === row.server?.id);
  const proc = (row.target || '').toLowerCase();
  if (!server || !proc || reportIsOld(server)) return { cpu: null, ram: null };
  const findIn = (list: unknown): any =>
    Array.isArray(list) ? list.find((p: any) => String(p?.name ?? '').toLowerCase() === proc) : undefined;
  const cpuHit = findIn(server.details?.top_cpu_processes);
  const ramHit = findIn(server.details?.top_ram_processes) ?? cpuHit;
  return {
    cpu: cpuHit && cpuHit.cpu != null ? Number(cpuHit.cpu) : null,
    ram: ramHit && ramHit.ram_mb != null ? Number(ramHit.ram_mb) : null,
  };
}
