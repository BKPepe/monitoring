import { expect, it } from 'vitest';
import { extentOf } from './extent';
import { percentile } from './percentiles';

it('najde nejmenší a největší hodnotu, prázdná řada žádnou nemá', () => {
  expect(extentOf([3, -1, 7, 0])).toEqual({ min: -1, max: 7 });
  expect(extentOf([5])).toEqual({ min: 5, max: 5 });
  expect(extentOf([])).toBeNull();
});

it('unese i půl milionu hodnot, percentily také', () => {
  const long = Array.from({ length: 500_000 }, (_, i) => i % 1000);
  expect(extentOf(long)).toEqual({ min: 0, max: 999 });
  expect([percentile(long, 0), percentile(long, 100)]).toEqual([0, 999]);
});
