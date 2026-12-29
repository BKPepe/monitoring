import { describe, expect, it } from 'vitest';
import type { ApiMonitor } from '@/api/app-api';
import type { DayUptime } from '@/data/model';
import { buildNeedsAttention } from './attention';
import { filterServices, fleetDays, serviceRows, sortServices } from './service-rows';

const monitor = (id: number, name: string, over: Partial<ApiMonitor> = {}) =>
  ({
    id,
    name,
    type: 'web',
    target: `https://${id}.example.test`,
    status: 'up',
    lastCheck: '2026-12-25T02:00:00+01:00',
    responseMs: null,
    ...over,
  }) as ApiMonitor;

const labels = {
  down: () => 'down',
  warning: 'warning',
  silent: 'silent',
  unreachable: 'unreachable',
  sslExpired: 'expired',
  sslExpiring: (days: number) => `ssl ${days}`,
  sslInvalid: 'certificate',
  agentUpdate: (version: string) => `update ${version}`,
  metricHigh: (metric: string, value: number) => `${metric} ${value}`,
};
const rowsOf = (monitors: ApiMonitor[]) => serviceRows(monitors, buildNeedsAttention(monitors, labels));
const names = (rows: { monitor: ApiMonitor }[]) => rows.map((r) => r.monitor.name);
const nothing = () => null;

describe('serviceRows', () => {
  it('gives an online service with a full disk the warning colour and names the disk', () => {
    const [row] = rowsOf([monitor(1, 'db01', { type: 'vps', hdd: 92 })]);
    expect(row).toMatchObject({ key: 'up', tone: 'warning', problem: { text: 'Disk 92' } });
    expect(row.findings.map((f) => f.text)).toEqual(['Disk 92']);
  });

  it('turns red for a certificate that ran out, although the service answers', () => {
    const [row] = rowsOf([monitor(1, 'Shop', { hdd: 92, details: { ssl_days_remaining: -1 } })]);
    expect(row.tone).toBe('down');
    expect(row.findings.map((f) => f.text)).toEqual(['expired', 'Disk 92']);
  });

  it('keeps an outage out of the findings, the state already says it', () => {
    const [row] = rowsOf([monitor(1, 'Blog', { status: 'down' })]);
    expect(row).toMatchObject({ key: 'down', tone: 'down', findings: [], problem: { text: 'down' } });
  });

  it('names the outage before the full disk and the waiting update of the same service', () => {
    const [row] = rowsOf([monitor(1, 'Donald', { status: 'down', hdd: 92, agentUpdateAvailable: '0.1.16' })]);
    expect(row.problem?.text).toBe('down');
    expect(row.findings.map((f) => f.text)).toEqual(['Disk 92']);
  });

  it('names a finding that is worse than the state', () => {
    const [row] = rowsOf([monitor(1, 'Shop', { status: 'warning', details: { ssl_days_remaining: -1 } })]);
    expect(row).toMatchObject({ key: 'warning', tone: 'warning', problem: { text: 'expired', severity: 'down' } });
  });

  it('leaves an agent update alone: nothing is wrong', () => {
    const [row] = rowsOf([monitor(1, 'Router', { type: 'openwrt', agentUpdateAvailable: '0.1.16' })]);
    expect(row).toMatchObject({ key: 'up', tone: 'up', findings: [], problem: null });
  });

  it('tells a silent agent from a monitor nobody has checked yet', () => {
    const rows = rowsOf([
      monitor(1, 'Silent', { status: 'unknown', agentLastSeen: 1 }),
      monitor(2, 'New', { status: 'unknown', lastCheck: null, agentLastSeen: null }),
    ]);
    expect(rows.map((r) => [r.key, r.problem?.text])).toEqual([
      ['unknown_stale', 'silent'],
      ['unknown_new', undefined],
    ]);
  });
});

describe('serviceRows: quiet on purpose', () => {
  const now = Date.parse('2026-12-25T02:00:00+01:00');
  const rowOf = (over: Partial<ApiMonitor>) => {
    const monitors = [monitor(1, 'Donald', { hdd: 92, details: { ssl_days_remaining: -1 }, ...over })];
    return serviceRows(monitors, buildNeedsAttention(monitors, labels, { now }), now)[0];
  };

  it('calls a service in maintenance that from the click, whatever its last check said', () => {
    const row = rowOf({ status: 'down', maintenance: true, maintenanceStart: '2026-12-25T01:59:30+01:00' });
    expect(row).toMatchObject({ key: 'maintenance', tone: 'info', findings: [], problem: null });
  });

  it('keeps an outage before a window that has not begun', () => {
    const row = rowOf({ status: 'down', maintenance: true, maintenanceStart: '2026-12-26T01:00:00+01:00' });
    expect(row).toMatchObject({ key: 'down', problem: { text: 'down' } });
  });

  it('asks nobody to look at a paused service', () => {
    expect(rowOf({ status: 'paused' })).toMatchObject({ key: 'paused', findings: [], problem: null });
  });
});

describe('sortServices', () => {
  const fleet = rowsOf([
    monitor(1, 'Web B'),
    monitor(2, 'Paused', { status: 'paused' }),
    monitor(3, 'db01', { type: 'vps', hdd: 92 }),
    monitor(4, 'Short outage', { status: 'down', sinceStatusChangeSeconds: 60 }),
    monitor(5, 'Long outage', { status: 'down', sinceStatusChangeSeconds: 9000 }),
    monitor(6, 'Web A'),
    monitor(7, 'Slow', { status: 'warning', responseMs: 900 }),
  ]);

  it('puts outages first, the longest on top, and findings before what is fine', () => {
    expect(names(sortServices(fleet, 'state', nothing))).toEqual([
      'Long outage',
      'Short outage',
      'Slow',
      'db01',
      'Paused',
      'Web A',
      'Web B',
    ]);
  });

  it('puts nothing amber above something red', () => {
    const rows = rowsOf([
      monitor(1, 'Slow', { status: 'warning', sinceStatusChangeSeconds: 90_000 }),
      monitor(2, 'Silent', { status: 'unknown', agentLastSeen: 1 }),
      monitor(3, 'Expired', { details: { ssl_days_remaining: -1 } }),
      monitor(4, 'Down', { status: 'down' }),
    ]);
    const sorted = sortServices(rows, 'state', nothing);
    expect(names(sorted)).toEqual(['Down', 'Expired', 'Silent', 'Slow']);
    expect(sorted.map((r) => r.problem?.severity)).toEqual(['down', 'down', 'warning', 'warning']);
  });

  it('puts an unmeasured value last in both directions', () => {
    const rows = rowsOf([
      monitor(1, 'A', { responseMs: null }),
      monitor(2, 'B', { responseMs: 20 }),
      monitor(3, 'C', { responseMs: 300 }),
    ]);
    expect(names(sortServices(rows, 'response', nothing))).toEqual(['C', 'B', 'A']);
    const uptime: Record<number, number | null> = { 1: null, 2: 100, 3: 98 };
    expect(names(sortServices(rows, 'uptime', (id) => uptime[id]))).toEqual(['C', 'B', 'A']);
  });
});

describe('filterServices', () => {
  const rows = rowsOf([
    monitor(1, 'Blog', { status: 'down' }),
    monitor(2, 'db01', { type: 'vps', hdd: 92 }),
    monitor(3, 'Hlavní web'),
  ]);
  const words = () => 'Server s agentem';

  it('shows outages and findings together under "attention"', () => {
    expect(names(filterServices(rows, { state: 'attention', query: '' }, words))).toEqual(['Blog', 'db01']);
  });

  it('filters by the state itself, a finding does not change it', () => {
    expect(names(filterServices(rows, { state: 'up', query: '' }, words))).toEqual(['db01', 'Hlavní web']);
  });

  it('searches the name, the address and the words of the row', () => {
    expect(names(filterServices(rows, { state: 'all', query: ' HLAVNÍ ' }, words))).toEqual(['Hlavní web']);
    expect(names(filterServices(rows, { state: 'all', query: 'hlavni' }, words))).toEqual(['Hlavní web']);
    expect(names(filterServices(rows, { state: 'all', query: '1.example' }, words))).toEqual(['Blog']);
    expect(filterServices(rows, { state: 'all', query: 's agentem' }, words)).toHaveLength(3);
  });
});

describe('fleetDays', () => {
  const day = (date: string, uptimePct: number | null, avgMs: number | null): DayUptime => ({
    date,
    day: date,
    status: uptimePct === null ? 'nodata' : 'up',
    uptimePct,
    avgMs,
  });

  it('averages the measured services and leaves a gap where nobody measured', () => {
    const series = {
      1: [day('2026-12-01', 100, 100), day('2026-12-02', null, null), day('2026-12-03', 90, 200)],
      2: [day('2026-12-01', 98, null), day('2026-12-02', null, null), day('2026-12-03', null, null)],
      // Not on the page: an archived monitor must not pull the line.
      9: [day('2026-12-01', 0, 5000)],
    };
    const { uptime, response } = fleetDays(series, [1, 2, 3]);
    expect(uptime.map((p) => p.v)).toEqual([99, null, 90]);
    expect(response.map((p) => p.v)).toEqual([100, null, 200]);
    expect(uptime[0].t).toBe(Date.UTC(2026, 11, 1));
  });
});
