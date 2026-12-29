import { afterEach, describe, expect, it, vi } from 'vitest';
import { appApi } from './app-api';
import { httpMetricsSource } from './http-source';

/**
 * One URL scheme: every read goes to api.php and a failure is reported as
 * one. A failed chart used to send a second request to /api/v1/..., a route
 * of the Go server that was never deployed, and session/logout were pinned
 * to /status/api.php whatever VITE_STATUS_API said. Those two cases guard a
 * removal; the signed-in client's app_api.php fallback could never fire, so
 * its case only pins the one URL request() builds.
 */
const json = (body: unknown, status = 200) =>
  ({
    ok: status >= 200 && status < 300,
    status,
    json: () => Promise.resolve(body),
  }) as Response;

function stubFetch(answer: Response) {
  const fetchMock = vi.fn((_input: RequestInfo | URL, _init?: RequestInit) => Promise.resolve(answer));
  vi.stubGlobal('fetch', fetchMock);
  return () => fetchMock.mock.calls.map(([u]) => String(u));
}

afterEach(() => {
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  vi.resetModules();
});

describe('Datová vrstva: jedno schéma URL bez záloh na Go', () => {
  it('selhaný metric_series je jedna žádost na api.php a chyba, žádný druhý pokus', async () => {
    const urls = stubFetch(json({ error: 'database_unavailable' }, 500));

    await expect(httpMetricsSource.getMetricSeries(7, 'cpu', '24h')).rejects.toThrow('HTTP 500');

    expect(urls()).toHaveLength(1);
    expect(urls()[0]).toMatch(/^\/status\/api\.php\?action=metric_series&monitor_id=7&metric=cpu&period=24h/);
    expect(urls().some((u) => u.includes('/api/v1/'))).toBe(false);
  });

  it('chyba nese větu serveru, ne adresu dotazu', async () => {
    stubFetch(json({ error: 'metric_unavailable', message: 'Údaje o metrice se nepodařilo načíst.' }, 500));
    await expect(httpMetricsSource.getMetricDetail(7, 'cpu', 30)).rejects.toThrow(
      /^Údaje o metrice se nepodařilo načíst\.$/
    );
    stubFetch(json({ error: 'Tento monitor už není.' }, 404));
    await expect(httpMetricsSource.getMetricDetail(7, 'cpu', 30)).rejects.toThrow(/^Tento monitor už není\.$/);
    // A code is no sentence, and a page of the hosting is no answer at all.
    stubFetch(json({ error: 'database_unavailable' }, 500));
    await expect(httpMetricsSource.getMetricDetail(7, 'cpu', 30)).rejects.toThrow(/^HTTP 500$/);
    stubFetch({ ok: false, status: 502, json: () => Promise.reject(new SyntaxError()) } as unknown as Response);
    await expect(httpMetricsSource.getMetricDetail(7, 'cpu', 30)).rejects.toThrow(/^HTTP 502$/);
    // The same page with a 200. The browser wrote about a token in JSON.
    const page = () => Promise.reject(new SyntaxError('Unexpected token <'));
    stubFetch({ ok: true, status: 200, json: page } as unknown as Response);
    await expect(httpMetricsSource.getMetricDetail(7, 'cpu', 30)).rejects.toThrow(
      /^Server neposlal čitelnou odpověď \(HTTP 200\)\.$/
    );
  });

  it('úspěšný metric_series čte jen api.php', async () => {
    const urls = stubFetch(json({ points: [[1, 2]], unit: '%', label: 'CPU' }));

    const res = await httpMetricsSource.getMetricSeries(7, 'cpu', '24h');

    expect(res.points).toHaveLength(1);
    expect(urls()).toEqual([expect.stringMatching(/^\/status\/api\.php\?action=metric_series&/)]);
  });

  it('selhané volání přihlášené části je jedna žádost na api.php a ApiError s textem serveru', async () => {
    const urls = stubFetch(json({ error: 'forbidden', message: 'Jen pro správce.' }, 403));

    await expect(appApi.getUsers()).rejects.toMatchObject({ status: 403, message: 'Jen pro správce.' });

    expect(urls()).toEqual(['/status/api.php?action=users']);
  });

  it('přihlášení a odhlášení jdou na stejné api.php jako data, i mimo /status', async () => {
    // STATUS_API is read once at import, so the module is loaded again
    // after the variable changes.
    vi.stubEnv('VITE_STATUS_API', '/jinde');
    vi.resetModules();
    const { appApi: api } = await import('./app-api');
    const urls = stubFetch(json({ authenticated: false, user: null, csrfToken: null, loginUrl: '', success: true }));

    await api.getSession();
    await api.logout();

    expect(urls()).toEqual(['/jinde/api.php?action=session', '/jinde/api.php?action=logout']);
  });
});

describe('Grafy zařízení: časy jednou, hodnoty vedle nich (columns=1)', () => {
  // Reports a minute apart, then an hour without the agent.
  const times = [60, 120, 180, 240, 300, 360, 4000, 4060, 4120, 4180];
  const cpu = [1, 2, null, 4, 5, 6, 7, 8, 9, 0];
  const beside = { unit: '%', previousAvg: 4 };
  const points = async (answer: unknown) => {
    const urls = stubFetch(json(answer));
    const charts = await httpMetricsSource.getAssetCharts(7, '24h');
    expect(urls()).toEqual([expect.stringMatching(/action=metric_series_batch&columns=1&/)]);
    return Object.fromEntries(charts.map((c) => [c.id, c.series[0].points.map((p) => [p.t / 1000, p.v])]));
  };

  it('hodnota patří ke svému času, díra zůstane dírou a co nikdo neměří, chybí', async () => {
    const drawn = await points({
      times,
      series: {
        cpu: { ...beside, label: 'CPU', values: cpu },
        ram: { ...beside, label: 'RAM', values: [] },
        // The checks run apart from the reports and have times of their own.
        response_time: { unit: 'ms', label: 'Odezva', times: [65, 125], values: [20, 21] },
        entropy: { unit: 'b', label: 'Entropie', values: [null, 256, null, null, null, null, null, null, null, null] },
        fw_dropped: { unit: 'paketů', label: 'Firewall', values: [] },
      },
    });

    const measured = times.map((t, i) => [t, cpu[i]]).filter(([, v]) => v !== null);
    expect(drawn).toEqual({
      cpu: [...measured.slice(0, 5), [420, null], ...measured.slice(5)],
      response_time: [
        [65, 20],
        [125, 21],
      ],
      entropy: [[120, 256]],
    });
  });

  it('server, který columns=1 ještě nezná, pošle body a graf je stejný', async () => {
    const older = { ...beside, label: 'CPU', points: times.map((t, i) => [t, cpu[i]]).filter(([, v]) => v !== null) };
    const now = { ...beside, label: 'CPU', values: cpu };

    const fromOlder = await points({ series: { cpu: older, ram: { ...beside, label: 'RAM', points: [] } } });

    expect(fromOlder.cpu).toHaveLength(10);
    expect(fromOlder).toEqual(await points({ times, series: { cpu: now } }));
  });
});

describe('Veřejný odběr', () => {
  it.each(['public_subscribe', 'public_subscribe_confirm', 'public_unsubscribe'] as const)(
    'odmítne HTML místo potvrzení akce %s',
    async (action) => {
      stubFetch(new Response('<p>Maintenance</p>', { status: 200 }));
      await expect(
        appApi.publicSubscription(
          action,
          action === 'public_subscribe' ? { email: 'test@example.invalid', lang: 'cs' } : { token: 'test' }
        )
      ).rejects.toThrow();
    }
  );

  it.each([null, {}, { success: false }, { success: 'true' }, { success: true, error: 'failed' }])(
    'vyžaduje výslovný úspěch bez chyby (%j)',
    async (body) => {
      stubFetch(json(body));
      await expect(appApi.publicSubscription('public_unsubscribe', { token: 'test' })).rejects.toThrow();
    }
  );

  it('respektuje cestu API a přijme potvrzený odběr', async () => {
    vi.stubEnv('VITE_STATUS_API', '/jinde');
    const { appApi: api } = await import('./app-api');
    const urls = stubFetch(json({ success: true }));
    await api.publicSubscription('public_subscribe', { email: 'test@example.invalid', lang: 'cs' });
    expect(urls()).toEqual(['/jinde/api.php?action=public_subscribe']);
  });
});
