/**
 * So many requests a minute from one address, counted in the isolate's memory.
 *
 * It stops a simple loop from one place, not a distributed one: each isolate
 * counts for itself. A harder limit needs a Durable Object or Cloudflare's
 * own rate limiting.
 *
 * An address whose minute is over is dropped with the next request. The
 * site's privacy page says that the addresses are held only for a while.
 */
export class RateLimit {
  private readonly held = new Map<string, { count: number; resetAt: number }>();

  constructor(private readonly perMinute: number) {}

  /** Counts this request, and says whether its address has had too many. */
  exceeded(ip: string, now = Date.now()): boolean {
    for (const [seen, { resetAt }] of this.held) {
      if (now > resetAt) this.held.delete(seen);
    }
    const entry = this.held.get(ip) ?? { count: 0, resetAt: now + 60_000 };
    entry.count += 1;
    this.held.set(ip, entry);
    return entry.count > this.perMinute;
  }

  /** The addresses it holds right now. */
  addresses(): string[] {
    return [...this.held.keys()];
  }
}
