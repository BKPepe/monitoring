import { describe, expect, it } from 'vitest';
import { formatMs, formatPercent, formatRelative } from './utils';

describe('formatPercent: výpadek se nezaokrouhlí na 100 %', () => {
  it('99,999 % na dvě místa je 99,99 %, ne 100,00 %', () => {
    expect(formatPercent(99.999, 2)).toBe('99.99 %');
    expect(formatPercent(99.96, 1)).toBe('99.9 %');
    expect(formatPercent(99.5)).toBe('99 %');
  });

  it('čistých 100 % zůstane 100 a jinak se zaokrouhluje normálně', () => {
    expect(formatPercent(100, 2)).toBe('100.00 %');
    expect(formatPercent(99.994, 2)).toBe('99.99 %');
    expect(formatPercent(57.25, 1)).toBe('57.3 %');
    expect(formatPercent(12.4)).toBe('12 %');
  });

  it('neměřeno je pomlčka', () => {
    expect(formatPercent(null, 2)).toBe('—');
    expect(formatPercent(undefined)).toBe('—');
  });
});

describe('formatMs', () => {
  it('writes a response as the language does, whole from a hundred up', () => {
    expect([5.4, 45.62, 1204.6, null].map((ms) => formatMs(ms, 'cs'))).toEqual([
      '5,4 ms',
      '45,6 ms',
      '1\u00a0205 ms',
      '—',
    ]);
    expect([5.4, 45.62, 1204.6, undefined].map((ms) => formatMs(ms, 'en'))).toEqual([
      '5.4 ms',
      '45.6 ms',
      '1,205 ms',
      '—',
    ]);
  });
});

describe('formatRelative', () => {
  const now = Date.parse('2026-09-25T12:00:00Z');

  it('speaks the language of the page', () => {
    expect(formatRelative('2026-09-25T11:59:30Z', 'cs', now)).toBe('před 30 s');
    expect(formatRelative('2026-09-25T11:59:30Z', 'en', now)).toBe('30 s ago');
    expect(formatRelative('2026-09-25T09:00:00Z', 'en', now)).toBe('3 h ago');
    expect(formatRelative('2026-09-22T12:00:00Z', 'cs', now)).toBe('před 3 d');
  });

  it('never reports a future time as negative', () => {
    expect(formatRelative('2026-09-25T12:05:00Z', 'en', now)).toBe('0 s ago');
  });
});
