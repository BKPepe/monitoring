import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { buildNeedsAttention, DEFAULT_THRESHOLDS, thresholdFor, type AttentionLabels } from './attention';
import type { ApiMonitor } from '@/api/app-api';

/**
 * The "Needs attention" section decides what the admin looks at first.
 * Tested mostly for what burned this project repeatedly: an unmeasured
 * value (null) must never create an alert, and emptiness must stay
 * empty instead of padding.
 */

const labels: AttentionLabels = {
  down: (m) => (m.advice === 'out' ? 'DOWN_WITH_SERVER' : 'DOWN'),
  warning: 'WARN',
  silent: 'SILENT',
  unreachable: 'UNREACHABLE',
  sslExpired: 'SSL_EXPIRED',
  sslExpiring: (d) => `SSL_${d}`,
  sslInvalid: 'SSL_INVALID',
  agentUpdate: (v) => `AGENT_${v}`,
  metricHigh: (m, v) => `${m}_${v}`,
};

const mon = (over: Partial<ApiMonitor>): ApiMonitor =>
  ({ id: 1, name: 'X', target: '', type: 'web', status: 'up', cpu: null, ram: null, hdd: null, ...over }) as ApiMonitor;

describe('buildNeedsAttention', () => {
  it('zdravá infrastruktura nevyrobí ani jednu položku', () => {
    const rows = [mon({ id: 1, status: 'up' }), mon({ id: 2, status: 'paused' })];
    expect(buildNeedsAttention(rows, labels)).toEqual([]);
  });

  it('agent, který hlásil a zmlkl, do seznamu patří; monitor čekající na první data ne (CR-2)', () => {
    const out = buildNeedsAttention(
      [
        mon({ id: 3, status: 'unknown', statusKey: 'unknown_stale', lastStatusChange: '2026-09-24T06:00:00+02:00' }),
        mon({ id: 4, status: 'unknown', statusKey: 'unknown_new' }),
      ],
      labels
    );
    expect(out).toEqual([
      {
        key: 'silent-3',
        monitorId: 3,
        name: 'X',
        severity: 'warning',
        text: 'SILENT',
      },
    ]);
  });

  it('tells an outage of the server from one of the service itself', () => {
    const texts = (advice: ApiMonitor['advice']) =>
      buildNeedsAttention([mon({ status: 'down', advice })], labels).map((i) => i.text);
    expect(texts('out')).toEqual(['DOWN_WITH_SERVER']);
    expect(texts('runs')).toEqual(['DOWN']);
    expect(texts(null)).toEqual(['DOWN']);
  });

  it('says an outage at an address the hosting never gets to once, by its reason', () => {
    const rows = (over: Partial<ApiMonitor>) =>
      buildNeedsAttention([mon({ unreachableTarget: true, ...over })], labels).map((i) => [i.severity, i.text]);
    expect(rows({ status: 'down', advice: 'reach' })).toEqual([['down', 'UNREACHABLE']]);
    expect(rows({ status: 'down', advice: 'out' })).toEqual([['down', 'DOWN_WITH_SERVER']]);
    expect(rows({ status: 'up' })).toEqual([['warning', 'UNREACHABLE']]);
  });

  it('puts the server before what went down with it, and both before the warnings', () => {
    const rows = [
      mon({ id: 1, name: 'Broker', status: 'down', advice: 'out' }),
      mon({ id: 2, name: 'Alfa', status: 'warning' }),
      mon({ id: 3, name: 'Archiv', status: 'down', advice: 'out' }),
      mon({ id: 4, name: 'web01', type: 'vps', status: 'down' }),
      mon({ id: 5, name: 'Hlas', status: 'down', advice: 'runs' }),
    ];
    expect(buildNeedsAttention(rows, labels).map((i) => i.name)).toEqual(['Hlas', 'web01', 'Archiv', 'Broker', 'Alfa']);
  });

  it('names a silent agent beside a service that is online, once, and not where the state says it', () => {
    const keys = (over: Partial<ApiMonitor>) =>
      buildNeedsAttention([mon({ id: 5, agentSilent: true, ...over })], labels).map((i) => [i.key, i.text]);
    const silent = [['agent-silent-5', 'SILENT']];
    expect(keys({ type: 'teamspeak' })).toEqual(silent);
    expect(keys({ type: 'teamspeak', status: 'down' })).toEqual([['down-5', 'DOWN'], ...silent]);
    // Its reports are refused, but the router is there.
    expect(keys({ type: 'openwrt' })).toEqual(silent);
    expect(keys({ type: 'vps', status: 'down' })).toEqual([['down-5', 'DOWN']]);
    expect(keys({ type: 'vps', status: 'unknown', statusKey: 'unknown_stale' })).toEqual([['silent-5', 'SILENT']]);
    expect(keys({ type: 'teamspeak', status: 'paused' })).toEqual([]);
    expect(keys({ type: 'teamspeak', agentSilent: false })).toEqual([]);
    expect(keys({ type: 'teamspeak', agentSilent: null })).toEqual([]);
  });

  it('nezměřené metriky (null) nikdy nezakládají upozornění', () => {
    const rows = [mon({ id: 1, cpu: null, ram: null, hdd: null })];
    expect(buildNeedsAttention(rows, labels)).toEqual([]);
  });

  it('metrika hlásí až od prahu 90 %', () => {
    expect(buildNeedsAttention([mon({ cpu: 89.4 })], labels)).toEqual([]);
    const at90 = buildNeedsAttention([mon({ cpu: 90 })], labels);
    expect(at90).toHaveLength(1);
    expect(at90[0].text).toBe('CPU_90');
  });

  it('leaves the CPU out in the minute of the own speed test, and only the CPU', () => {
    const rows = (active: unknown) =>
      buildNeedsAttention([mon({ cpu: 97, ram: 96, details: { speedtest_active: active } })], labels).map(
        (i) => i.text
      );
    expect(rows(true)).toEqual(['RAM_96']);
    expect(rows(false)).toEqual(['CPU_97', 'RAM_96']);
    expect(rows(null)).toEqual(['CPU_97', 'RAM_96']);
  });

  it('zaokrouhluje procenta, nevypisuje desetinná místa', () => {
    expect(buildNeedsAttention([mon({ ram: 95.7 })], labels)[0].text).toBe('RAM_96');
  });

  it('výpadek má přednost před varováním, jinak se řadí podle jména', () => {
    const rows = [
      mon({ id: 1, name: 'Zeta', status: 'warning' }),
      mon({ id: 2, name: 'Beta', status: 'down' }),
      mon({ id: 3, name: 'Alfa', status: 'warning' }),
    ];
    const out = buildNeedsAttention(rows, labels);
    expect(out.map((i) => i.name)).toEqual(['Beta', 'Alfa', 'Zeta']);
    expect(out[0].severity).toBe('down');
  });

  it('vypršelý certifikát je závažnost down, blížící se expirace warning', () => {
    const cert = (days: number) => buildNeedsAttention([mon({ details: { ssl_days_remaining: days } })], labels)[0];
    expect(cert(-1)).toMatchObject({ severity: 'down', text: 'SSL_EXPIRED' });
    // Dny jsou zaokrouhlené dolů, 0 je posledních 24 hodin platnosti.
    expect(cert(0)).toMatchObject({ severity: 'warning', text: 'SSL_0' });
    expect(cert(5)).toMatchObject({ severity: 'warning', text: 'SSL_5' });
  });

  it('certifikát platný déle než 14 dní se nehlásí', () => {
    expect(buildNeedsAttention([mon({ details: { ssl_days_remaining: 15 } })], labels)).toEqual([]);
  });

  it('certifikát, který neprošel ověřením, je varování, ať platí jakkoli dlouho', () => {
    const items = (details: Record<string, unknown>) =>
      buildNeedsAttention([mon({ details })], labels).map((i) => `${i.severity} ${i.text}`);
    expect(items({ cert_state: 'name', ssl_days_remaining: 60 })).toEqual(['warning SSL_INVALID']);
    expect(items({ cert_state: 'self_signed' })).toEqual(['warning SSL_INVALID']);
    expect(items({ cert_state: 'name', ssl_days_remaining: 5 })).toEqual(['warning SSL_5', 'warning SSL_INVALID']);
    // Vypršelý je jeden problém, ne dva.
    expect(items({ cert_state: 'expired', ssl_days_remaining: -1 })).toEqual(['down SSL_EXPIRED']);
    for (const state of ['ok', 'off', null, 'neco nového']) expect(items({ cert_state: state })).toEqual([]);
  });

  it('mez certifikátu bere ze serverového ssl_alert_days, ne pevných 14 dní (CR-5)', () => {
    const cert = [mon({ details: { ssl_days_remaining: 20 } })];
    expect(buildNeedsAttention(cert, labels, { sslAlertDays: 30 })[0]).toMatchObject({
      severity: 'warning',
      text: 'SSL_20',
    });
    expect(buildNeedsAttention(cert, labels, { sslAlertDays: 7 })).toEqual([]);
    // Nesmyslná hodnota ze serveru nevypne hlídání, platí výchozích 14 dní.
    expect(
      buildNeedsAttention([mon({ details: { ssl_days_remaining: 10 } })], labels, { sslAlertDays: 0 })
    ).toHaveLength(1);
  });

  it('zastaralý agent je informace, ne varování, a řadí se až za problémy (CR-5)', () => {
    const out = buildNeedsAttention(
      [mon({ id: 1, name: 'A', agentUpdateAvailable: '1.8.0' }), mon({ id: 2, name: 'B', status: 'warning' })],
      labels
    );
    expect(out.map((i) => [i.text, i.severity])).toEqual([
      ['WARN', 'warning'],
      ['AGENT_1.8.0', 'info'],
    ]);
  });

  it('jeden monitor může mít víc problémů zároveň a každý dostane vlastní řádek', () => {
    const rows = [
      mon({
        id: 7,
        name: 'Router',
        status: 'up',
        hdd: 95,
        unreachableTarget: true,
        agentUpdateAvailable: '1.8.0',
      }),
    ];
    const out = buildNeedsAttention(rows, labels);
    expect(out.map((i) => i.text).sort()).toEqual(['AGENT_1.8.0', 'Disk_95', 'UNREACHABLE']);
    // Keys must be unique, otherwise React renders just one row.
    expect(new Set(out.map((i) => i.key)).size).toBe(out.length);
  });

  it('každá položka odkazuje na svůj monitor', () => {
    const out = buildNeedsAttention([mon({ id: 42, status: 'down' })], labels);
    expect(out[0].monitorId).toBe(42);
  });
});

describe('thresholdFor', () => {
  const base = { id: 1, name: 'x', status: 'up' } as never;

  it('uses the effective limit the server resolved', () => {
    const eff = (t: Record<string, number | null>) => ({ ...(base as object), effectiveThresholds: t }) as never;
    expect(thresholdFor(eff({ cpu: null, ram: null, hdd: 70 }), 'hdd')).toBe(70);
    expect(thresholdFor(eff({ cpu: 60, ram: null, hdd: null }), 'cpu')).toBe(60);
  });

  // The raw column carries a server-side default and ignores the preset, so
  // reading it would colour a monitor whose preset says 70 against 90.
  it('ignores the raw column when no effective limit was resolved', () => {
    expect(thresholdFor({ ...(base as object), cpuThreshold: 60 } as never, 'cpu')).toBe(90);
  });

  // An older server sends a user no limits. The fallback is stated, not silent.
  it('falls back to the default of the metric when nothing was configured', () => {
    expect(thresholdFor(base, 'ram')).toBe(95);
    expect(
      thresholdFor({ ...(base as object), effectiveThresholds: { cpu: null, ram: null, hdd: null } } as never, 'ram')
    ).toBe(95);
    expect(thresholdFor(base, 'hdd')).toBe(90);
  });

  it('has the defaults of the server, by which it alerts', () => {
    const php = readFileSync(join(__dirname, '../../../status/functions.php'), 'utf8');
    const [, list] = php.match(/\nconst BK_DEFAULT_THRESHOLDS = \[([^\]]+)\];/) ?? [];
    const server = Object.fromEntries(
      [...(list ?? '').matchAll(/'(\w+)' => (\d+)/g)].map(([, k, v]) => [k, Number(v)])
    );
    expect(server).toEqual(DEFAULT_THRESHOLDS);
  });

  it('a RAM the server is content with is no finding for a user either', () => {
    expect(buildNeedsAttention([{ id: 9, name: 'Server', status: 'up', ram: 92 }] as never, labels)).toEqual([]);
  });

  it('alerts against the configured limit, not the default', () => {
    const monitors = [
      { id: 7, name: 'Router', status: 'up', hdd: 75, effectiveThresholds: { cpu: null, ram: null, hdd: 70 } },
    ] as never;
    const items = buildNeedsAttention(monitors, labels);
    expect(items.some((i) => i.text.includes('Disk'))).toBe(true);
  });

  it('stays quiet below a deliberately high limit', () => {
    const monitors = [
      { id: 8, name: 'Build', status: 'up', ram: 93, effectiveThresholds: { cpu: null, ram: 98, hdd: null } },
    ] as never;
    expect(buildNeedsAttention(monitors, labels)).toEqual([]);
  });
});
