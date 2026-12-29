import { describe, expect, it } from 'vitest';
import { formatBytes, formatDuration, formatMetricValue, formatNumber, formatRate } from './metric-format';

// Intl groups Czech digits with a no-break space; the tests compare plain text.
const plain = (s: string) => s.replace(/[\u00a0\u202f]/g, ' ');

describe('formatNumber', () => {
  it('seskupuje číslice podle jazyka', () => {
    expect(plain(formatNumber(1204300, 'cs'))).toBe('1 204 300');
    expect(formatNumber(1204300, 'en')).toBe('1,204,300');
  });

  it('píše desetinnou čárku v češtině a tečku v angličtině', () => {
    expect(formatNumber(12.5, 'cs')).toBe('12,5');
    expect(formatNumber(12.5, 'en')).toBe('12.5');
  });
});

describe('formatBytes', () => {
  const GB = 1024 ** 3;

  it('jednotka podle velikosti, desetinné místo jen u malého čísla a po česku s čárkou', () => {
    expect(formatBytes(1.25 * GB, 'cs')).toBe('1,25 GB');
    expect(formatBytes(1.25 * GB, 'en')).toBe('1.25 GB');
    expect(formatBytes(55.3 * GB, 'cs')).toBe('55,3 GB');
    expect(formatBytes(870.4 * 1024 ** 2, 'cs')).toBe('870 MB');
    expect(formatBytes(512, 'cs')).toBe('512 B');
    expect(formatBytes(2 * 1024 ** 5, 'cs')).toBe('2 PB');
  });

  it('naměřená nula je nula, neměřené pomlčka', () => {
    expect(formatBytes(0, 'cs')).toBe('0 B');
    expect(formatBytes(null, 'cs')).toBe('—');
    expect(formatBytes(undefined, 'cs')).toBe('—');
    expect(formatBytes(Number.NaN, 'cs')).toBe('—');
  });
});

describe('formatRate', () => {
  it('drží vybranou jednotku a píše číslo podle jazyka', () => {
    expect(formatRate(410.5, 'Mbit/s', 'cs')).toBe('3,36 Mbit/s');
    expect(formatRate(410.5, 'Mbit/s', 'en')).toBe('3.36 Mbit/s');
    // Gbit/s needs its third decimal.
    expect(formatRate(125000, 'Gbit/s', 'cs')).toBe('1,024 Gbit/s');
    expect(formatRate(null, 'Mbit/s', 'cs')).toBe('—');
  });
});

describe('formatDuration', () => {
  it('ukáže dvě největší jednotky místo sekund', () => {
    expect(formatDuration(1204300, 'cs')).toBe('13 d 22 h');
    expect(formatDuration(5 * 3600 + 3 * 60 + 9, 'cs')).toBe('5 h 3 min');
    expect(formatDuration(42, 'en')).toBe('42 s');
  });

  it('nulovou druhou jednotku vynechá', () => {
    expect(formatDuration(2 * 3600, 'cs')).toBe('2 h');
    expect(formatDuration(0, 'cs')).toBe('0 s');
  });
});

describe('formatMetricValue', () => {
  it('neměřené je pomlčka, ne nula', () => {
    expect(formatMetricValue(null, '%', 'cs')).toBe('—');
    expect(formatMetricValue(undefined, 'ms', 'cs')).toBe('—');
    expect(formatMetricValue(Number.NaN, '', 'cs')).toBe('—');
  });

  it('dobu spojení ukáže jako dny a hodiny', () => {
    expect(formatMetricValue(1204300, 's', 'cs')).toBe('13 d 22 h');
  });

  it('propustnost v KB/s převede na Mbit/s, když je linka vytížená', () => {
    expect(plain(formatMetricValue(125000, 'KB/s', 'cs'))).toBe('1,02 Gbit/s');
    expect(formatMetricValue(1840.5, 'KB/s', 'en')).toBe('15.08 Mbit/s');
    expect(formatMetricValue(0.4, 'KB/s', 'en')).toBe('0.4 KB/s');
  });

  it('procenta na jedno desetinné místo, ostatní podle velikosti', () => {
    expect(formatMetricValue(12.44, '%', 'cs')).toBe('12,4 %');
    expect(plain(formatMetricValue(1205.4, 'ms', 'cs'))).toBe('1 205 ms');
    expect(formatMetricValue(3.456, 'ms', 'en')).toBe('3.46 ms');
    expect(formatMetricValue(27, '', 'cs')).toBe('27');
  });
});
