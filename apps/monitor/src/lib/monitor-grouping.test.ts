import { describe, expect, it } from 'vitest';
import type { ApiMonitor, MonitorServer } from '@/api/app-api';
import { groupOutages, nestUnderServers, processUsage } from './monitor-grouping';

/**
 * Tests for nesting services under their server and reading process consumption.
 *
 * Both functions came from real complaints: services showed as standalone
 * rows instead of the server's subcategory, and process consumption was
 * being invented (20 % / 0 MB for everything).
 */

const mon = (over: Partial<ApiMonitor>): ApiMonitor =>
  ({
    id: 0,
    name: 'x',
    target: '',
    type: 'web',
    status: 'up',
    cpu: null,
    ram: null,
    hdd: null,
    ...over,
  }) as ApiMonitor;
/** What the API says of a service that runs on the monitor with this id. */
const on = (id: number): { server: MonitorServer } => ({
  server: { id, name: 'web01', type: 'vps', state: 'up', since: null, heardAt: '2026-12-27T16:00:00+01:00' },
});

describe('nestUnderServers', () => {
  const nested = (rows: ApiMonitor[]) => nestUnderServers(rows).map(({ row, child }) => [row.id, child]);

  it('řadí služby hned za jejich server, i když je v seznamu až za nimi', () => {
    const rows = [
      mon({ id: 1 }),
      mon({ id: 3, type: 'agent_service', ...on(2) }),
      mon({ id: 4 }),
      mon({ id: 2, type: 'openwrt' }),
      mon({ id: 5, type: 'teamspeak', ...on(2) }),
    ];
    expect(nested(rows)).toEqual([
      [1, false],
      [2, false],
      [3, true],
      [5, true],
      [4, false],
    ]);
  });

  it('spadlá služba nesklouzne dolů za svým zdravým serverem', () => {
    const rows = [
      mon({ id: 8, status: 'down', type: 'agent_service', ...on(7) }),
      mon({ id: 1, status: 'warning' }),
      mon({ id: 7, type: 'vps' }),
    ];
    expect(nested(rows)).toEqual([
      [7, false],
      [8, true],
      [1, false],
    ]);
  });

  it('o tom, co na čem běží, rozhoduje server, ne společné zařízení', () => {
    const rows = [mon({ id: 1, type: 'vps', assetId: 5 }), mon({ id: 2, assetId: 5, server: null })];
    expect(nested(rows)).toEqual([
      [1, false],
      [2, false],
    ]);
  });

  it('služba serveru, který v seznamu není, stojí sama', () => {
    expect(nested([mon({ id: 3, type: 'agent_service', ...on(2) })])).toEqual([[3, false]]);
  });
});

describe('groupOutages', () => {
  const outage = (id: number) => ({ monitor_id: id });
  const grouped = (ids: number[], monitors: ApiMonitor[]) =>
    groupOutages(ids.map(outage), monitors).map((g) => [g.outage.monitor_id, g.services.map((s) => s.monitor_id)]);
  const out = (id: number, over: Partial<ApiMonitor> = {}): ApiMonitor =>
    mon({ id, status: 'down', advice: 'out', ...on(2), ...over });
  const server = mon({ id: 2, type: 'vps', status: 'down', advice: 'silent' });

  it('výpadek služby jde pod výpadek jejího serveru a skupina stojí tam, kde první z ní', () => {
    expect(grouped([5, 1, 3, 2], [server, out(5), out(3), mon({ id: 1, status: 'down' })])).toEqual([
      [2, [5, 3]],
      [1, []],
    ]);
  });

  it('dva výpadky najednou nestačí, API musí říct, že za to může server', () => {
    // The server misses a process, and the service on it is down for a reason of its own.
    expect(grouped([2, 3, 4], [server, out(3, { advice: 'runs' }), out(4, { advice: null })])).toEqual([
      [2, []],
      [3, []],
      [4, []],
    ]);
  });

  it('žádný výpadek se neztratí', () => {
    // Its server has no outage in the list, is not the viewer's to see, or the list of monitors does not know it.
    expect(grouped([3, 4, 5, 9], [out(3), out(4), out(5, { server: null })])).toEqual([
      [3, []],
      [4, []],
      [5, []],
      [9, []],
    ]);
    // A server runs on no other one. An answer that says so still leaves nothing out.
    expect(grouped([3, 4, 5], [out(3, on(4)), out(4, on(5)), mon({ id: 5 })])).toEqual([
      [3, []],
      [5, [4]],
    ]);
  });

  it('co hlídá jen agent, výpadek nemá a jde k serveru zvlášť', () => {
    const byAgent = (id: number, name: string, over: Partial<ApiMonitor> = {}) =>
      out(id, { type: 'agent_service', name, downWithServer: true, ...over });
    const monitors = [
      server,
      byAgent(11, 'web'),
      byAgent(12, 'databáze'),
      byAgent(13, 'na jiném serveru', on(8)),
      out(14, { type: 'agent_service', name: 'spadla sama', downWithServer: false }),
    ];
    const names = groupOutages([outage(1), outage(2)], monitors).map((g) => g.agentServices.map((m) => m.name));
    expect(names).toEqual([[], ['databáze', 'web']]);
  });
});

describe('processUsage', () => {
  const server = mon({
    id: 2,
    type: 'vps',
    details: {
      top_cpu_processes: [{ name: 'kresd', cpu: 3.5, ram_mb: 42 }],
      top_ram_processes: [{ name: 'mysqld', cpu: 1.0, ram_mb: 512 }],
    },
  });
  const service = mon({ id: 3, type: 'agent_service', target: 'kresd', ...on(2) });

  it('bere CPU i RAM z žebříčků agenta svého serveru podle názvu procesu', () => {
    const other = mon({ ...server, id: 1, details: { top_cpu_processes: [{ name: 'kresd', cpu: 99, ram_mb: 9 }] } });
    expect(processUsage(service, [other, server, service])).toEqual({ cpu: 3.5, ram: 42 });
  });

  it('žebříčky agenta, který přestal hlásit, nejsou současná spotřeba', () => {
    expect(processUsage(service, [{ ...server, reportOld: true }, service])).toEqual({ cpu: null, ram: null });
    // A server that does not send the field yet still says that the agent is silent.
    expect(processUsage(service, [{ ...server, agentSilent: true }, service])).toEqual({ cpu: null, ram: null });
    expect(processUsage(service, [{ ...server, agentSilent: false, reportOld: false }, service])).toEqual({
      cpu: 3.5,
      ram: 42,
    });
  });

  it('proces mimo žebříčky = null, žádné vymyšlené nuly', () => {
    const unknown = { ...service, target: 'neznamy-proces' };
    expect(processUsage(unknown, [server, unknown])).toEqual({ cpu: null, ram: null });
  });

  it('bez serveru, nebo když v seznamu není, = null', () => {
    expect(processUsage(service, [service])).toEqual({ cpu: null, ram: null });
    const alone = { ...service, server: null };
    expect(processUsage(alone, [server, alone])).toEqual({ cpu: null, ram: null });
  });

  it('běžný monitor vrací vlastní naměřené hodnoty beze změny', () => {
    const vps = mon({ id: 5, type: 'vps', cpu: 12.5, ram: 60 });
    expect(processUsage(vps, [vps])).toEqual({ cpu: 12.5, ram: 60 });
  });
});
