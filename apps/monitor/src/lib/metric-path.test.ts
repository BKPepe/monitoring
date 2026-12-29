import { describe, expect, it } from 'vitest';
import type { MetricRange } from '@/api/types';
import { devicePath, metricPath } from './metric-path';

describe('odkaz na metriku a zpátky na zařízení', () => {
  it('nese zvolené období, a kde žádné není, nic nepřidá', () => {
    expect(metricPath(6, 7, 'cpu', '30d')).toBe('/infrastructure/6/metric/7/cpu?range=30d');
    expect(metricPath('6', '7', 'cpu')).toBe('/infrastructure/6/metric/7/cpu');
  });

  // The page of a device knows a day, a week and a month.
  it.each<[MetricRange, string]>([
    ['15m', '24h'],
    ['1h', '24h'],
    ['6h', '24h'],
    ['24h', '24h'],
    ['7d', '7d'],
    ['30d', '30d'],
    ['90d', '30d'],
    ['1y', '30d'],
  ])('z období %s se na zařízení vrátí s %s', (range, back) => {
    expect(devicePath(6, range)).toBe(`/infrastructure/6?range=${back}`);
  });
});
