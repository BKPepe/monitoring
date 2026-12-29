import { describe, expect, it } from 'vitest';
import { smartVerdict } from './smart-verdict';

const tone = (smart: string, more: object = {}) => smartVerdict({ smart, ...more })?.tone;

describe('smartVerdict', () => {
  it('selhávající disk je červený', () => {
    expect(tone('WARNING (Disk /dev/sdb selhal v SMART)')).toBe('down');
    expect(tone('WARNING (Disk ST2000 hlasi stav Unhealthy)')).toBe('down');
  });
  it('přehřátý disk selhávající není, ale vedle selhávajícího ho nezakryje', () => {
    expect(tone('WARNING (Disk /dev/nvme0n1 hlásí teplotu mimo své meze)')).toBe('warning');
    expect(tone('WARNING (Disk /dev/nvme0n1 hlásí teplotu mimo své meze, /dev/sda selhal v SMART)')).toBe('down');
  });
  it('zdravé disky jsou zelené a slovo, které aplikace nezná, ne', () => {
    expect(tone('OK')).toBe('up');
    expect(tone('OK (2 disky v pořádku)')).toBe('up');
    expect(tone('STANDBY')).toBe('warning');
  });
  it('bez disku není co říct', () => {
    for (const smart of [
      '',
      'N/A',
      'N/A (Nebyly detekovány fyzické disky)',
      'OK (Nebyly detekovány fyzické disky)',
      null,
      7,
    ]) {
      expect(smartVerdict({ smart }), String(smart)).toBeNull();
    }
    expect(smartVerdict({})).toBeNull();
  });
  it('rada k instalaci jen u chybějícího nástroje na skutečném stroji', () => {
    expect(smartVerdict({ smart: 'N/A (smartctl chybí)' })).toEqual({
      text: 'N/A (smartctl chybí)',
      tone: null,
      install: true,
    });
    expect(smartVerdict({ smart: 'N/A (SMART neodpověděl pro /dev/sda)' })?.install).toBe(false);
    expect(smartVerdict({ smart: 'N/A (smartctl chybí)', virtualization: 'openvz' })).toBeNull();
    expect(tone('WARNING (Disk /dev/sdb selhal v SMART)', { virtualization: 'kvm' })).toBe('down');
  });
});
