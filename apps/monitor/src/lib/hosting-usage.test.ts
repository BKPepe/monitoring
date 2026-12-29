import { describe, expect, it } from 'vitest';
import { hostingUsage, type HostingFigure } from './hosting-usage';

/**
 * The exporter on the hosting writes its figures in Czech and with a decimal
 * point ("1.45 GB / Bez limitu"), whoever reads them.
 */
const GB = 1024 ** 3;

/** What t() answers. */
const said =
  (lang: string) =>
  (key: string, params?: Record<string, string | number> | string, fallback?: string): string => {
    const english: Record<string, string> = {
      'hosting.no_limit': 'no limit',
      'hosting.whole_server': 'whole server',
    };
    if (typeof params === 'string') return lang === 'en' ? (english[key] ?? params) : params;
    return lang === 'en' ? `load ${params?.load}, cores: ${params?.cores}` : (fallback ?? key);
  };

const both = (key: string, figure: HostingFigure | null | undefined) => [
  hostingUsage(key, figure, 'cs', said('cs')),
  hostingUsage(key, figure, 'en', said('en')),
];

describe('hostingUsage', () => {
  it('writes sizes as the language does', () => {
    expect(both('disk', { used: 1.45 * GB, limit: 50 * GB, formatted: '1.45 GB / 50 GB' })).toEqual([
      '1,45 GB / 50 GB',
      '1.45 GB / 50 GB',
    ]);
    expect(both('bandwidth', { used: 850 * GB, limit: 2048 * GB })).toEqual(['850 GB / 2 TB', '850 GB / 2 TB']);
  });

  it('names a missing limit and a figure of the whole server in the language', () => {
    expect(both('database', { used: 0.5 * GB, limit: -1, formatted: '0.5 GB / Bez limitu' })).toEqual([
      '512 MB / bez limitu',
      '512 MB / no limit',
    ]);
    expect(
      both('disk', { used: 0.5 * 1024 * GB, limit: 1.25 * 1024 * GB, source: 'filesystem', formatted: 'x' })
    ).toEqual(['512 GB / 1,25 TB (celý server)', '512 GB / 1.25 TB (whole server)']);
  });

  it('counts are counts, not bytes', () => {
    expect(both('processes', { used: 3, limit: 100, formatted: '3 / 100' })).toEqual(['3 / 100', '3 / 100']);
    expect(both('processes', { used: 1204, limit: -1 })).toEqual(['1\u00a0204 / bez limitu', '1,204 / no limit']);
  });

  it('a limit the exporter did not learn is left out', () => {
    expect(both('memory', { used: 2.5 * GB, limit: 0, formatted: '2.5 GB / 0 B' })).toEqual(['2,5 GB', '2.5 GB']);
  });

  it('the load of a machine stands beside its cores', () => {
    const load: HostingFigure = {
      used: 0.42,
      limit: 8,
      source: 'loadavg',
      formatted: 'load 0.42 / 8 jader (celý server)',
    };
    expect(hostingUsage('cpu', load, 'cs', said('cs'))).toBe('load 0,42, jádra: 8 (celý server)');
    expect(hostingUsage('cpu', load, 'en', said('en'))).toBe('load 0.42, cores: 8 (whole server)');
  });

  it('without figures the words of the exporter stay, and without them nothing', () => {
    expect(both('disk', { percent: 40, formatted: '4 GB / 10 GB' })).toEqual(['4 GB / 10 GB', '4 GB / 10 GB']);
    expect(both('disk', { percent: 40 })).toEqual([undefined, undefined]);
    expect(both('disk', null)).toEqual([undefined, undefined]);
    expect(both('disk', undefined)).toEqual([undefined, undefined]);
  });
});
