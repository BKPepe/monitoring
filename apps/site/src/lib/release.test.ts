import { afterEach, describe, expect, it, vi } from 'vitest';
import { fetchReleases } from './github';
import { fetchLatestRelease, formatReleaseDate, releaseLine, releaseTag } from './release';

afterEach(() => {
  vi.unstubAllGlobals();
});

const answer = (body: unknown, status = 200, headers: Record<string, string> = {}) =>
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response(JSON.stringify(body), { status, headers }))
  );

const words = { line: 'Latest release:', asOf: 'as of', none: 'No release yet.', error: 'Could not be loaded.' };
const release = { kind: 'release', tag: 'v0.3.0-alpha', date: '2026-09-24', readOn: null } as const;

describe('poslední vydání', () => {
  it('rozliší vydání, žádné vydání a chybu', async () => {
    answer({ monitoring: 'v0.3.0-alpha', latestReleaseDate: '2026-09-24' });
    expect(await fetchLatestRelease()).toEqual(release);
    answer({ monitoring: null, latestReleaseDate: null });
    expect(await fetchLatestRelease()).toEqual({ kind: 'none' });
    answer({ error: 'GitHub API error: 502' }, 503);
    expect(await fetchLatestRelease()).toEqual({ kind: 'error' });
    // A string that is no version is an error, not something to print.
    answer({ monitoring: 'unknown' });
    expect(await fetchLatestRelease()).toEqual({ kind: 'error' });
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => {
        throw new TypeError('offline');
      })
    );
    expect(await fetchLatestRelease()).toEqual({ kind: 'error' });
  });

  it('řádek u tlačítka ukáže tag a datum, jinak řekne, co platí', () => {
    expect(releaseLine(release, words, 'en')).toBe('Latest release: v0.3.0-alpha, 24 Sep 2026');
    expect(releaseLine(release, words, 'cs')).toBe('Latest release: v0.3.0-alpha, 24. 9. 2026');
    expect(releaseLine({ ...release, date: null }, words, 'en')).toBe('Latest release: v0.3.0-alpha');
    expect(releaseLine({ kind: 'none' }, words, 'en')).toBe('No release yet.');
    expect(releaseLine({ kind: 'error' }, words, 'cs')).toBe('Could not be loaded.');
  });

  it('starší odpověď řekne, z kterého dne je', async () => {
    const old = { 'X-Read-At': '2026-10-01T08:15:00.000Z' };
    answer({ monitoring: 'v0.3.0-alpha', latestReleaseDate: '2026-09-24' }, 200, old);
    const state = await fetchLatestRelease();
    expect(state).toEqual({ ...release, readOn: '2026-10-01' });
    expect(releaseLine(state, words, 'en')).toBe('Latest release: v0.3.0-alpha, 24 Sep 2026 (as of 1 Oct 2026)');
    expect(releaseTag(state, 'zjištěno', 'cs')).toBe('v0.3.0-alpha (zjištěno 1. 10. 2026)');
    answer([], 200, old);
    expect(await fetchReleases()).toEqual({ releases: [], readOn: '2026-10-01' });
    answer([]);
    expect(await fetchReleases()).toEqual({ releases: [], readOn: null });
  });

  it('živý panel má tag, nebo pomlčku', () => {
    expect(releaseTag(release, 'as of', 'en')).toBe('v0.3.0-alpha');
    expect(releaseTag({ kind: 'none' }, 'as of', 'en')).toBe('—');
    expect(releaseTag({ kind: 'error' }, 'as of', 'en')).toBe('—');
  });

  it('datum bere jako kalendářní den v UTC a nic si nevymýšlí', () => {
    expect(formatReleaseDate('2026-01-01', 'en')).toBe('1 Jan 2026');
    expect(formatReleaseDate('2026-01-01', 'cs')).toBe('1. 1. 2026');
    expect(formatReleaseDate('yesterday', 'en')).toBeNull();
  });
});
