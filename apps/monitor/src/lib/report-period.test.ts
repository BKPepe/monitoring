import { afterEach, describe, expect, it, vi } from 'vitest';
import { capitalize, fullDay, monthName, reportMonths } from './report-period';

afterEach(() => {
  vi.unstubAllEnvs();
});

describe('reportMonths', () => {
  it('od běžícího měsíce zpět k prvnímu s daty', () => {
    expect(reportMonths('2026-08', '2026-11')).toEqual(['2026-11', '2026-10', '2026-09', '2026-08']);
    expect(reportMonths('2026-12', '2026-12')).toEqual(['2026-12']);
  });

  it('přes Nový rok nic nevynechá ani nezdvojí', () => {
    expect(reportMonths('2025-11', '2026-02')).toEqual(['2026-02', '2026-01', '2025-12', '2025-11']);
    const years = reportMonths('2024-12', '2027-01');
    expect(years).toHaveLength(26);
    expect(new Set(years).size).toBe(26);
  });

  it('co nejsou dva měsíce po sobě, nenabídne nic', () => {
    expect(reportMonths(undefined, undefined)).toEqual([]);
    expect(reportMonths('2026-08', null)).toEqual([]);
    expect(reportMonths('2026-08', '2026-13')).toEqual([]);
    expect(reportMonths('2026-00', '2026-12')).toEqual([]);
    expect(reportMonths('2026-08-01', '2026-12')).toEqual([]);
    expect(reportMonths('2027-01', '2026-12')).toEqual([]);
  });
});

describe('jména', () => {
  it('měsíc se jmenuje stejně v každém časovém pásmu', () => {
    for (const zone of ['America/Los_Angeles', 'Europe/Prague', 'Pacific/Auckland']) {
      vi.stubEnv('TZ', zone);
      expect(monthName('2026-01', 'cs')).toBe('leden 2026');
      expect(monthName('2026-11', 'en')).toBe('November 2026');
      expect(fullDay('2026-11-01', 'cs').replace(/\s/g, ' ')).toBe('1. 11. 2026');
    }
  });

  it('na začátku věty velké písmeno', () => {
    expect(capitalize('říjen 2026')).toBe('Říjen 2026');
    expect(capitalize('')).toBe('');
  });
});
