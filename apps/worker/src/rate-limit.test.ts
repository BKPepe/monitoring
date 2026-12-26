import { describe, expect, it } from 'vitest';
import { RateLimit } from './rate-limit';

describe('RateLimit', () => {
  it('pustí počet za minutu, další odmítne a po minutě pustí znovu', () => {
    const limit = new RateLimit(2);
    expect([0, 1, 2, 60_000].map((now) => limit.exceeded('198.51.100.1', now))).toEqual([false, false, true, true]);
    expect(limit.exceeded('198.51.100.1', 60_001)).toBe(false);
  });

  it('každá adresa má svůj počet', () => {
    const limit = new RateLimit(1);
    expect(limit.exceeded('198.51.100.1', 0)).toBe(false);
    expect(limit.exceeded('2001:db8::1', 0)).toBe(false);
    expect(limit.exceeded('198.51.100.1', 0)).toBe(true);
  });

  // The addresses of everyone who tried the playground used to stay in memory
  // until the isolate ended.
  it('adresu, které skončila minuta, s dalším požadavkem zapomene', () => {
    const limit = new RateLimit(12);
    limit.exceeded('198.51.100.1', 0);
    limit.exceeded('198.51.100.2', 30_000);
    expect(limit.addresses()).toEqual(['198.51.100.1', '198.51.100.2']);
    limit.exceeded('198.51.100.3', 60_001);
    expect(limit.addresses()).toEqual(['198.51.100.2', '198.51.100.3']);
  });
});
