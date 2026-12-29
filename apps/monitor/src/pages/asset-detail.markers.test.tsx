// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';

// jsdom has no canvas 2D context and the real chart throws inside setOption.
vi.mock('@/components/charts/metric-chart', () => ({ MetricChart: () => null }));

import { eventMarkers } from './asset-detail';

/**
 * Where outages began and ended in the charts. They used to be read from the
 * log of checks: an outage after another one had no marker, and a long one
 * began where the 200 newest rows did.
 */
const t = (_key: string, params?: unknown, fallback?: string) =>
  fallback ?? (typeof params === 'string' ? params : _key);

/** As the server sends it: `at` by its own clock, `atIso` with the offset. */
const change = (type: string, atIso: string, over: object = {}) => ({
  type,
  description: null,
  at: atIso.slice(0, 19).replace('T', ' '),
  atIso,
  relative: 'dnes',
  ...over,
});

describe('Značky výpadků v grafech', () => {
  it('každý výpadek má začátek i konec, i když před ním byl jiný', () => {
    // Newest first, as the server sends them.
    const timeline = [
      change('status_changed_up', '2026-11-05T12:10:00+01:00'),
      change('status_changed_down', '2026-11-05T12:00:00+01:00'),
      change('status_changed_up', '2026-11-05T08:04:00+01:00'),
      change('status_changed_down', '2026-11-05T08:01:00+01:00'),
    ];
    const at = (iso: string) => Date.parse(iso);
    expect(eventMarkers(timeline, t)).toEqual([
      { t: at('2026-11-05T08:01:00+01:00'), label: 'Výpadek služby', severity: 'alert' },
      { t: at('2026-11-05T08:04:00+01:00'), label: 'Obnovení provozu', severity: 'info' },
      { t: at('2026-11-05T12:00:00+01:00'), label: 'Výpadek služby', severity: 'alert' },
      { t: at('2026-11-05T12:10:00+01:00'), label: 'Obnovení provozu', severity: 'info' },
    ]);
  });

  it('výpadek ukončí i jiný stav než provoz a řekne se jaký', () => {
    const timeline = [
      change('status_changed_up', '2026-11-05T09:00:00+01:00'),
      change('status_changed_maintenance', '2026-11-05T08:30:00+01:00'),
      change('status_changed_down', '2026-11-05T08:00:00+01:00'),
    ];
    expect(eventMarkers(timeline, t).map((m) => m.label)).toEqual(['Výpadek služby', 'Plánovaná údržba']);
  });

  it('zhoršená odezva, vzdálená akce a řádek bez času značku nedají', () => {
    const timeline = [
      change('status_changed_up', '2026-11-05T09:00:00+01:00'),
      change('status_changed_warning', '2026-11-05T08:30:00+01:00'),
      change('remote_action', '2026-11-05T08:10:00+01:00'),
      change('status_changed_down', '2026-11-05T08:00:00+01:00', { atIso: undefined }),
    ];
    expect(eventMarkers(timeline, t)).toEqual([]);
  });
});
