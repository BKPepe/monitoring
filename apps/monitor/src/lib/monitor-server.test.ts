import { describe, expect, it } from 'vitest';
import type { ApiMonitor, MonitorServer } from '@/api/app-api';
import { SERVER_TONE, atServerText, onServerText, serverStateText, servicesOn, servicesTitle } from './monitor-server';

/**
 * The words about the server of a service. They speak of the machine and must
 * not contradict its own page: one whose agent reports is not "down" here,
 * even when its monitor is because of a missing process.
 */
const NOW = Date.parse('2026-12-27T18:00:00+01:00');
const server = (over: Partial<MonitorServer> = {}): MonitorServer => ({
  id: 1,
  name: 'web01',
  type: 'vps',
  state: 'up',
  since: null,
  heardAt: '2026-12-27T17:57:00+01:00',
  ...over,
});
/** The Czech words of the calls, with their values. */
const cs = (_key: string, params?: Record<string, string | number> | string, fallback?: string) =>
  fallback ?? String(params);

describe('slova o serveru, na kterém služba běží', () => {
  it.each<[MonitorServer['state'], Partial<MonitorServer>, string, string]>([
    ['up', {}, 'ozval se před 3 min', 'up'],
    ['agent_silent', {}, 'něco na něm odpovídá, ale jeho agent mlčí', 'warning'],
    ['quiet', { heardAt: '2026-12-27T17:35:00+01:00' }, 'neozval se už 25 min', 'warning'],
    ['down', { heardAt: null, since: '2026-12-27T16:00:00+01:00' }, 'má výpadek už 2 h', 'down'],
    ['maintenance', {}, 'má údržbu', 'info'],
    ['paused', {}, 'jeho sledování je pozastavené', 'paused'],
    ['new', { heardAt: null }, 'zatím se neohlásil', 'neutral'],
  ])('stav %s', (state, over, words, tone) => {
    expect(serverStateText(server({ state, ...over }), 'cs', NOW, cs)).toBe(words);
    expect(SERVER_TONE[state]).toBe(tone);
  });

  it('router je router, všechno ostatní server', () => {
    const words = (type: string) => [
      onServerText(server({ type }), cs),
      atServerText(server({ type }), cs),
      servicesTitle(type, cs),
    ];
    expect(words('openwrt')).toEqual(['Na routeru', 'na routeru web01', 'Služby na tomto routeru']);
    // An agent may report into a TeamSpeak's monitor, and the page hands its type over in capitals.
    expect(words('teamspeak')).toEqual(['Na serveru', 'na serveru web01', 'Služby na tomto serveru']);
    expect(servicesTitle('OPENWRT', cs)).toBe('Služby na tomto routeru');
  });
});

describe('servicesOn', () => {
  it('jen služby toho serveru, napřed ty, které potřebují pohled', () => {
    const mon = (id: number, name: string, status: string, on: number | null) =>
      ({ id, name, status, server: on === null ? null : server({ id: on }) }) as ApiMonitor;
    const monitors = [
      mon(1, 'web01', 'up', null),
      mon(2, 'nginx', 'up', 1),
      mon(3, 'broker', 'down', 1),
      mon(4, 'cizí', 'down', 9),
      mon(5, 'databáze', 'up', 1),
      mon(6, 'záloha', 'unknown', 1),
    ];
    expect(servicesOn(1, monitors).map((m) => m.name)).toEqual(['broker', 'záloha', 'databáze', 'nginx']);
    expect(servicesOn(2, monitors)).toEqual([]);
  });
});
