import { clsx, type ClassValue } from 'clsx';
import { twMerge } from 'tailwind-merge';
import { formatMetricValue } from './metric-format';
import { formatPercentValue } from './percent';

/**
 * Composes classes and resolves Tailwind utility conflicts — a later `p-4`
 * beats an earlier `p-2`, which clsx alone cannot do. The shadcn/ui convention.
 */
export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs));
}

/** Latency in ms. `—` for a missing value, so the table has no empty cells. */
export function formatMs(value: number | null | undefined, lang: string): string {
  return formatMetricValue(value, 'ms', lang);
}

/**
 * A percentage at `digits` decimals. A value below 100 never prints as 100:
 * half-up rounding turned 99.999 % uptime - a month with an outage in it -
 * into "100.00 %", so it stops one step short ("99.99 %") instead.
 */
export function formatPercent(value: number | null | undefined, digits = 0, lang?: string): string {
  return value == null ? '—' : `${formatPercentValue(value, digits, lang)} %`;
}

/** The number alone; ./percent imports nothing, so the site shares it. */
export { formatPercentValue };

/**
 * Relative time. Deliberately coarse — with "3 s ago" nobody cares whether
 * it was 3.4 s, and a finer value only makes eyes read harder.
 */
export function formatRelative(iso: string, lang: 'cs' | 'en' = 'cs', now = Date.now()): string {
  const seconds = Math.max(0, Math.round((now - new Date(iso).getTime()) / 1000));
  // Units read the same in both languages; only the word order differs.
  const ago = (n: number, unit: string) => (lang === 'en' ? `${n} ${unit} ago` : `před ${n} ${unit}`);

  if (seconds < 60) return ago(seconds, 's');
  const minutes = Math.round(seconds / 60);
  if (minutes < 60) return ago(minutes, 'min');
  const hours = Math.round(minutes / 60);
  if (hours < 24) return ago(hours, 'h');
  return ago(Math.round(hours / 24), 'd');
}

/** Uptime as 42d 7h 23m — omits zero units from the left. */
export function formatUptime(totalSeconds: number): string {
  const days = Math.floor(totalSeconds / 86400);
  const hours = Math.floor((totalSeconds % 86400) / 3600);
  const minutes = Math.floor((totalSeconds % 3600) / 60);

  const parts: string[] = [];
  if (days) parts.push(`${days}d`);
  if (days || hours) parts.push(`${hours}h`);
  parts.push(`${minutes}m`);
  return parts.join(' ');
}
