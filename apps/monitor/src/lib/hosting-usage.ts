import { formatBytes, formatNumber } from './metric-format';

type Translate = (key: string, params?: Record<string, string | number> | string, fallback?: string) => string;

/** One figure of a hosting account, as cpanel_stats.php on the hosting sends it. */
export interface HostingFigure {
  used?: number | null;
  /** -1 = no limit, 0 = the exporter did not learn it. */
  limit?: number | null;
  percent?: number | null;
  /** The exporter's own words: Czech, with a decimal point. */
  formatted?: string | null;
  /** Where a figure of the whole server comes from. Absent for one of the account. */
  source?: string | null;
}

const IN_BYTES = new Set(['disk', 'memory', 'database', 'postgresql', 'bandwidth']);

/** What a figure is called. */
export function hostingLabel(key: string, t: Translate): string {
  switch (key) {
    case 'disk':
      return t('common.disk', 'Disk');
    case 'memory':
      return 'RAM';
    case 'database':
      return 'MySQL';
    case 'postgresql':
      return 'PostgreSQL';
    case 'bandwidth':
      return t('public.cp_bandwidth', 'Přenos');
    case 'inodes':
      return t('public.cp_inodes', 'Inody');
    case 'processes':
      return t('public.cp_processes', 'Procesy');
    case 'cpu':
      return 'CPU';
    default:
      return key;
  }
}

/**
 * How much of its limit is used, "1,45 GB / 50 GB", in the reader's language.
 * The words of the exporter stay only where it sent no figures.
 */
export function hostingUsage(
  key: string,
  figure: HostingFigure | null | undefined,
  lang: string,
  t: Translate
): string | undefined {
  if (!figure) return undefined;
  const { used, limit, source } = figure;
  if (used == null || limit == null) return figure.formatted ?? undefined;

  const shown = (value: number) => (IN_BYTES.has(key) ? formatBytes(value, lang) : formatNumber(value, lang));
  let text = shown(used);
  if (source === 'loadavg') {
    text = t('hosting.load', { load: text, cores: limit }, `load ${text}, jádra: ${limit}`);
  } else if (limit < 0) {
    text += ` / ${t('hosting.no_limit', 'bez limitu')}`;
  } else if (limit > 0) {
    text += ` / ${shown(limit)}`;
  }
  return source ? `${text} (${t('hosting.whole_server', 'celý server')})` : text;
}
