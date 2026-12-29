import { describe, expect, it } from 'vitest';
import type { ApiMonitor } from '@/api/app-api';
import type { Finding, FindingsResponse } from '@/api/types';
import type { AttentionItem } from './attention';
import { devicesWithoutFindings, findingsFrom, groupByDevice, withServerFindings } from './findings';

const f = (key: string, monitorId: number, severity: Finding['severity'], source: Finding['source']): Finding => ({
  key,
  source,
  kind: 'k',
  severity,
  monitorId,
  monitorName: `Zařízení ${monitorId}`,
  monitorType: 'vps',
  title: key,
  detail: null,
  action: null,
  since: null,
});

const response = (findings: Finding[], extra: Partial<FindingsResponse> = {}): FindingsResponse => ({
  findings,
  total: findings.length,
  offset: 0,
  counts: { critical: 0, warning: 0, info: 0 },
  devices: [],
  monitorsChecked: 5,
  muted: [],
  canMute: false,
  sourceErrors: [],
  insightsCachedAt: null,
  generatedAt: '2026-09-23T10:00:00+02:00',
  ...extra,
});

const device = (monitorId: number, worst: Finding['severity']) => ({
  monitorId,
  monitorName: `Zařízení ${monitorId}`,
  monitorType: 'vps',
  worst,
  critical: 0,
  warning: 0,
  info: 0,
  total: 1,
});

describe('findingsFrom', () => {
  it('filtr zdrojů zachová pořadí ze serveru', () => {
    const data = response([
      f('a', 1, 'critical', 'status'),
      f('b', 2, 'warning', 'router'),
      f('c', 1, 'info', 'insight'),
    ]);
    expect(findingsFrom(data, ['insight', 'router']).map((x) => x.key)).toEqual(['b', 'c']);
  });

  it('bez odpovědi vrátí prázdný seznam, ne chybu', () => {
    expect(findingsFrom(null)).toEqual([]);
  });
});

describe('withServerFindings', () => {
  const NOW = Date.UTC(2026, 11, 28, 10, 0, 0);
  const monitor = (id: number, over: Partial<ApiMonitor> = {}) =>
    ({ id, name: `Zařízení ${id}`, type: 'vps', status: 'up', target: 'x', ...over }) as ApiMonitor;
  const item = (key: string, monitorId: number, severity: AttentionItem['severity']): AttentionItem => ({
    key,
    monitorId,
    name: `Zařízení ${monitorId}`,
    severity,
    text: key,
  });
  const merged = (items: AttentionItem[], findings: Finding[], monitors = [1, 2, 3].map((id) => monitor(id))) =>
    withServerFindings(items, findings, monitors, NOW).map((i) => i.key);

  it('přidá, co zná jen server, a nejhorší je první', () => {
    const list = withServerFindings(
      [item('Disk-1', 1, 'warning')],
      [f('smart', 1, 'critical', 'tip'), f('wan', 2, 'warning', 'insight'), f('doména', 3, 'critical', 'domain')],
      [1, 2, 3].map((id) => monitor(id)),
      NOW
    );
    expect(list.map((i) => [i.key, i.monitorId, i.severity])).toEqual([
      ['smart', 1, 'down'],
      ['doména', 3, 'down'],
      ['Disk-1', 1, 'warning'],
      ['wan', 2, 'warning'],
    ]);
  });

  it('co říká už seznam v prohlížeči, neřekne podruhé, a informaci nepočítá', () => {
    const findings = [
      f('stav', 1, 'critical', 'status'),
      f('certifikát', 1, 'warning', 'certificate'),
      f('zátěž', 1, 'warning', 'metric'),
      f('balíčky', 1, 'info', 'router'),
      { ...f('cíl', 1, 'warning', 'check'), kind: 'unreachable' },
      { ...f('služba', 1, 'warning', 'check'), kind: 'service_restart_broken' },
    ];
    expect(merged([], findings)).toEqual(['služba']);
  });

  it('stáří hlášení agenta řekne, jen když o něm nestojí, že mlčí', () => {
    const old = { ...f('staré', 1, 'warning', 'tip'), kind: 'knowledge_tip_agent_old' };
    expect(merged([], [old])).toEqual(['staré']);
    expect(merged([item('agent-silent-1', 1, 'warning')], [old])).toEqual(['agent-silent-1']);
  });

  it('koho někdo vypnul nebo má v údržbě, toho nechá být', () => {
    const findings = [1, 2, 3].map((id) => f(`disk ${id}`, id, 'critical', 'tip'));
    const monitors = [
      monitor(1, { status: 'paused' }),
      monitor(2, { maintenance: true, maintenanceStart: new Date(NOW - 60_000).toISOString() }),
      monitor(3),
    ];
    expect(merged([], findings, monitors)).toEqual(['disk 3']);
  });

  it('bez odpovědi serveru zůstane seznam, jaký byl', () => {
    expect(merged([item('down-2', 2, 'down'), item('RAM-1', 1, 'warning')], [])).toEqual(['down-2', 'RAM-1']);
  });
});

describe('groupByDevice', () => {
  it('seskupí podle zařízení v pořadí od nejhoršího, jak ho poslal server', () => {
    const data = response(
      [f('a', 2, 'critical', 'status'), f('b', 1, 'warning', 'metric'), f('c', 2, 'info', 'insight')],
      {
        devices: [device(2, 'critical'), device(1, 'warning')],
      }
    );
    const groups = groupByDevice(data);
    expect(groups.map((g) => g.device.monitorId)).toEqual([2, 1]);
    expect(groups[0].findings.map((x) => x.key)).toEqual(['a', 'c']);
  });

  it('zařízení bez nálezu na této stránce vynechá, nález bez zařízení v seznamu ukáže', () => {
    const data = response([f('a', 3, 'warning', 'router')], { devices: [device(1, 'critical')] });
    const groups = groupByDevice(data);
    expect(groups).toHaveLength(1);
    expect(groups[0].device.monitorId).toBe(3);
    expect(groups[0].device.warning).toBe(1);
  });
});

describe('devicesWithoutFindings', () => {
  it('počítá zkontrolovaná zařízení, která nic nehlásí', () => {
    expect(devicesWithoutFindings(response([], { monitorsChecked: 12, devices: [device(1, 'info')] }))).toBe(11);
  });

  it('když neběží sběr dat, nikdo se nedíval a není co počítat', () => {
    expect(devicesWithoutFindings(response([], { monitorsChecked: 12, collectionFresh: true }))).toBe(12);
    expect(devicesWithoutFindings(response([], { monitorsChecked: 12, collectionFresh: false }))).toBe(0);
  });

  it('nikdy nejde pod nulu', () => {
    expect(devicesWithoutFindings(response([], { monitorsChecked: 0, devices: [device(1, 'info')] }))).toBe(0);
    expect(devicesWithoutFindings(null)).toBe(0);
  });
});
