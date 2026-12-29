import { afterEach, describe, expect, it, vi } from 'vitest';
import worker from './index';

// /api/versions feeds the site's hero badge and download button. It names the
// release that releases/latest/download/bloodkings-monitoring.zip serves, and
// "no release yet" is an answer (null), not an error.
async function versions(answer: Response) {
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => answer.clone())
  );
  const res = await worker.fetch(new Request('https://api.bloodkings.eu/api/versions'), {}, undefined);
  return { status: res.status, body: (await res.json()) as Record<string, unknown> };
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('/api/versions', () => {
  it('vrátí tag a datum posledního releasu', async () => {
    const { status, body } = await versions(
      Response.json({ tag_name: 'v0.3.0-alpha', published_at: '2026-09-24T10:00:00Z' })
    );
    expect(status).toBe(200);
    expect(body).toEqual({ monitoring: 'v0.3.0-alpha', latestReleaseDate: '2026-09-24' });
  });

  it('bez releasu odpoví null, ne chybou ani vymyšlenou verzí', async () => {
    const { status, body } = await versions(new Response('{"message":"Not Found"}', { status: 404 }));
    expect(status).toBe(200);
    expect(body).toEqual({ monitoring: null, latestReleaseDate: null });
  });

  it('když API odmítne, verzi řekne přesměrování odkazu ke stažení, den nezná', async () => {
    const asked: [string, RequestInit | undefined][] = [];
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string, init?: RequestInit) => {
        asked.push([url, init]);
        if (url.startsWith('https://api.github.com/')) {
          return new Response('{"message":"API rate limit exceeded"}', { status: 403, statusText: 'rate limit' });
        }
        const to = 'https://github.com/BKPepe/monitoring/releases/download/v0.3.0-alpha/bloodkings-monitoring.zip';
        return new Response(null, { status: 302, headers: { Location: to } });
      })
    );
    const res = await worker.fetch(new Request('https://api.bloodkings.eu/api/versions'), {}, undefined);
    expect(res.status).toBe(200);
    expect(await res.json()).toEqual({ monitoring: 'v0.3.0-alpha', latestReleaseDate: null });
    // The redirect is read, never followed: the ZIP itself has no business here.
    expect(asked).toHaveLength(2);
    expect(asked[1][0]).toBe('https://github.com/BKPepe/monitoring/releases/latest/download/bloodkings-monitoring.zip');
    expect(asked[1][1]?.redirect).toBe('manual');
  });

  // The site says "no release yet" from a null, and hides the version behind the button.
  it('„zatím nic nevyšlo“ řekne, jen když to říká API i odkaz ke stažení', async () => {
    const notFound = () => new Response('{"message":"Not Found"}', { status: 404 });
    const zip = () => {
      const to = 'https://github.com/BKPepe/monitoring/releases/download/v0.3.0-alpha/bloodkings-monitoring.zip';
      return new Response(null, { status: 302, headers: { Location: to } });
    };
    const asked = async (api: () => Response, download: () => Response) => {
      vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => (url.startsWith('https://api.github.com/') ? api() : download()))
      );
      const res = await worker.fetch(new Request('https://api.bloodkings.eu/api/versions'), {}, undefined);
      return [res.status, ((await res.json()) as Record<string, unknown>).monitoring];
    };
    const silent = () => {
      throw new Error('timeout');
    };
    const odd = () => Response.json({ message: 'something else' });
    expect(await asked(notFound, notFound)).toEqual([200, null]);
    // One 404 is not enough while the button still leads to a release.
    expect(await asked(notFound, zip)).toEqual([200, 'v0.3.0-alpha']);
    expect(await asked(notFound, silent)).toEqual([503, undefined]);
    expect(await asked(odd, zip)).toEqual([200, 'v0.3.0-alpha']);
    expect(await asked(odd, notFound)).toEqual([503, undefined]);
  });

  it('když GitHub neodpoví, vrátí 503', async () => {
    const { status, body } = await versions(new Response('oops', { status: 502, statusText: 'Bad Gateway' }));
    expect(status).toBe(503);
    expect(body.error).toMatch(/502/);
  });
});

// R230: the changelog's dates were Czech text ("24. září 2026") on the
// English page too. The Worker sends the day, the page formats it.
describe('/api/changelog', () => {
  it('posílá den vydání jako ISO, ne český text', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () =>
        Response.json([
          { tag_name: 'v0.3.0', name: 'v0.3.0', published_at: '2026-09-24T10:00:00Z', body: '', html_url: 'x' },
        ])
      )
    );
    const res = await worker.fetch(new Request('https://api.bloodkings.eu/api/changelog'), {}, undefined);
    const body = (await res.json()) as { date: string | null }[];
    expect(res.status).toBe(200);
    expect(body[0].date).toBe('2026-09-24');
  });

  it('odpověď, která není seznam, není „žádná vydání“', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => Response.json({ message: 'something else' }))
    );
    const res = await worker.fetch(new Request('https://api.bloodkings.eu/api/changelog'), {}, undefined);
    expect(res.status).toBe(503);
  });
});
