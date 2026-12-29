import type { MetricRange } from '@/api/types';

/**
 * The page of one metric. The period goes with the link: a click on a chart of
 * the last month opened the last day, and so did every metric after it.
 */
export function metricPath(
  deviceId: string | number,
  monitorId: string | number,
  metric: string,
  range?: MetricRange
): string {
  return `/infrastructure/${deviceId}/metric/${monitorId}/${metric}${range ? `?range=${range}` : ''}`;
}

/** Back to the device. It knows a day, a week and a month, so it gets the nearest of them. */
export function devicePath(deviceId: string | number, range: MetricRange): string {
  const known = range === '7d' ? '7d' : ['30d', '90d', '1y'].includes(range) ? '30d' : '24h';
  return `/infrastructure/${deviceId}?range=${known}`;
}
