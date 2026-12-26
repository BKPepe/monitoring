import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { timelineSeverity, timelineTitle } from './timeline-events';

const t = (key: string, params?: Record<string, string | number> | string, fallback?: string) =>
  typeof params === 'string' ? params : (fallback ?? key);

/** The ten statuses release 0.1.7 adds (contract X14 / alert sheet 2.2). */
const RELEASE_TYPES = [
  'wan_link_degraded',
  'wan_link_restored',
  'conntrack_full',
  'conntrack_normal',
  'firewall_disabled',
  'firewall_restored',
  'dns_resolver_failed',
  'dns_resolver_restored',
  'router_rebooted',
  'oom_kill',
];

describe('timelineTitle', () => {
  it('reads every new status of the release', () => {
    for (const type of RELEASE_TYPES) {
      // A type missing from the map falls back to its raw key - which is
      // exactly what the user used to see for half the server's event types.
      expect(timelineTitle(type, t), type).not.toBe(type);
    }
  });

  it('words the three timeline-only types, which reach the user nowhere else', () => {
    expect(timelineTitle('router_rebooted', t)).toBe('Router se restartoval');
    expect(timelineTitle('conntrack_normal', t)).toBe('Tabulka spojení má zase místo');
    expect(timelineTitle('oom_kill', t)).toBe('Došla paměť, systém ukončil proces');
  });

  it('keeps the older types it inherited from the page', () => {
    expect(timelineTitle('wan_lost', t)).toBe('Výpadek primárního připojení (WAN)');
    expect(timelineTitle('service_discovered', t)).toBe('Objevena běžící služba');
  });

  it('shows the raw key of a type nobody mapped, instead of an empty row', () => {
    expect(timelineTitle('something_new', t)).toBe('something_new');
  });

  it('has a cs/en pair in the dictionary for each of them', () => {
    const dictionary = readFileSync(join(__dirname, '../context/language-context.tsx'), 'utf8');
    for (const type of RELEASE_TYPES) {
      expect(dictionary.includes(`'asset.tl_${type}':`), type).toBe(true);
    }
  });
});

describe('public address events', () => {
  const ADDRESS_TYPES = [
    'public_ipv4_lost',
    'public_ipv4_restored',
    'wan_ipv6_lost',
    'wan_ipv6_restored',
    'ipv6_prefix_changed',
  ];

  it('reads every one of them, with a cs/en pair in the dictionary', () => {
    const dictionary = readFileSync(join(__dirname, '../context/language-context.tsx'), 'utf8');
    for (const type of ADDRESS_TYPES) {
      expect(timelineTitle(type, t), type).not.toBe(type);
      expect(dictionary.includes(`'asset.tl_${type}':`), type).toBe(true);
    }
  });

  it('tones a lost address as a warning, its return as up and a new prefix as a note', () => {
    expect(['public_ipv4_lost', 'wan_ipv6_lost'].map((type) => timelineSeverity(type))).toEqual(['warning', 'warning']);
    expect(['public_ipv4_restored', 'wan_ipv6_restored'].map((type) => timelineSeverity(type))).toEqual(['up', 'up']);
    expect(timelineSeverity('ipv6_prefix_changed')).toBe('info');
  });
});

describe('events of the hosting panel', () => {
  const HOSTING = { server_start: 'info', server_start_failed: 'warning', server_back: 'up', server_online: 'info' };

  it('reads every one of them, with a cs/en pair in the dictionary and its tone', () => {
    const dictionary = readFileSync(join(__dirname, '../context/language-context.tsx'), 'utf8');
    for (const [type, tone] of Object.entries(HOSTING)) {
      expect(timelineTitle(type, t), type).not.toBe(type);
      expect(dictionary.includes(`'asset.tl_${type}':`), type).toBe(true);
      expect(timelineSeverity(type), type).toBe(tone);
    }
  });
});

describe('what a machine says of itself, and its disks', () => {
  const TONES: Record<string, 'down' | 'warning' | 'up' | 'info'> = {
    server_rebooted: 'info',
    oom_kill_host: 'info',
    service_failed: 'down',
    service_restored: 'up',
    unit_failed: 'warning',
    unit_restored: 'up',
    ups_on_battery: 'warning',
    ups_power_back: 'up',
    disk_smart_failed: 'down',
    disk_smart_ok: 'up',
    disk_errors_growing: 'warning',
    disk_wear_high: 'warning',
    disk_emmc_eol: 'down',
    disk_temp_critical: 'warning',
    disk_temp_normal: 'up',
    disk_replaced: 'info',
    fs_full: 'warning',
    fs_freed: 'up',
    fs_readonly: 'down',
    fs_writable: 'up',
  };

  it('has words in both languages and a tone for each', () => {
    const dictionary = readFileSync(join(__dirname, '../context/language-context.tsx'), 'utf8');
    for (const [type, tone] of Object.entries(TONES)) {
      expect(timelineTitle(type, t), type).not.toBe(type);
      expect(dictionary.includes(`'asset.tl_${type}':`), type).toBe(true);
      expect(timelineSeverity(type), type).toBe(tone);
    }
  });
});

describe('timelineSeverity', () => {
  it('tones the four notifying failures as warnings', () => {
    // Alert sheet 2.2: their colour class is warn, not down - the monitor
    // itself keeps answering while the router loses a guard.
    for (const type of ['wan_link_degraded', 'conntrack_full', 'firewall_disabled', 'dns_resolver_failed']) {
      expect(timelineSeverity(type), type).toBe('warning');
    }
  });

  it('tones every recovery as up', () => {
    for (const type of ['wan_link_restored', 'conntrack_normal', 'firewall_restored', 'dns_resolver_restored']) {
      expect(timelineSeverity(type), type).toBe('up');
    }
  });

  it('keeps a reboot informational and an OOM kill a warning', () => {
    // A router that loses power every few days would paint the timeline red.
    expect(timelineSeverity('router_rebooted')).toBe('info');
    expect(timelineSeverity('oom_kill')).toBe('warning');
  });

  it('still judges the older types as the page did', () => {
    expect(timelineSeverity('wan_lost')).toBe('down');
    expect(timelineSeverity('status_changed_up')).toBe('up');
    expect(timelineSeverity('status_changed_unknown')).toBe('warning');
    expect(timelineSeverity('monitor_added')).toBe('info');
  });
});
