import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { fetchReleases } from './github';
import { fetchLatestRelease } from './release';

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('dotazy na worker', () => {
  // A connection that hangs used to leave "Loading the releases…" on the page for good.
  it('worker, který neodpoví, je po čase chyba, ne věčné načítání', async () => {
    const limits: number[] = [];
    vi.spyOn(AbortSignal, 'timeout').mockImplementation((ms) => {
      limits.push(ms);
      return AbortSignal.abort(new DOMException('The operation timed out.', 'TimeoutError'));
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(
        (_url: string, init?: RequestInit) =>
          new Promise((_resolve, reject) => {
            if (init?.signal?.aborted) reject(init.signal.reason);
          })
      )
    );
    await expect(fetchReleases()).rejects.toThrow('timed out');
    expect(await fetchLatestRelease()).toEqual({ kind: 'error' });
    // Longer than the 10 seconds the worker itself waits for GitHub.
    expect(limits).toEqual([15_000, 15_000]);
  });

  it('nikdo se neptá jinudy, takže limit mají všechny', () => {
    const src = fileURLToPath(new URL('..', import.meta.url));
    const asking = readdirSync(src, { recursive: true, encoding: 'utf8' })
      .filter((name) => /\.(astro|ts|js)$/.test(name) && !name.includes('.test.'))
      .filter((name) => /\bfetch\(/.test(readFileSync(`${src}${name}`, 'utf8')));
    expect(asking).toEqual(['lib/worker.ts']);
  });
});
