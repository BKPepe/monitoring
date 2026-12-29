// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { ReportPeriod } from '@/lib/report-period';
import { SlaDetail, type MonitorSla, type OutageDetail } from './sla-detail';

afterEach(cleanup);

/**
 * R143: the last outage runs from its first failed check, and a monitor that
 * left 'down' without an 'up' since has no measured end - neither "dosud"
 * (it is not down any more) nor the 0 s it used to get.
 */
const item = (lastOutage: OutageDetail, mttrSec: number | null): MonitorSla => ({
  id: 7,
  name: 'Shop',
  target: 'https://shop.example.com',
  type: 'WEB',
  currentStatus: lastOutage.resolved ? 'warning' : 'down',
  uptimePercent: 99.5,
  outageMinutes: 60,
  totalChecks: 900,
  lastOutage,
  mttrSec,
  lastStatusChange: null,
});

const lastDays = (days: number): ReportPeriod => ({
  phrase: `posledních ${days} dní`,
  short: `${days} d`,
  days,
  closed: false,
  percentiles: null,
});
const NOVEMBER: ReportPeriod = { ...lastDays(30), phrase: 'listopad 2026', short: 'listopad 2026', closed: true };

const renderCs = (sla: MonitorSla, period = lastDays(30)) =>
  render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter>
          <SlaDetail item={sla} period={period} />
        </MemoryRouter>
      </TooltipProvider>
    </LanguageProvider>
  );

describe('SlaDetail – poslední výpadek (R143)', () => {
  it('vyřešený výpadek bez další kontroly up nemá konec ani délku, ne „dosud“', () => {
    renderCs(
      item({ start: '29.10.2026 10:00:00', end: null, durationSec: null, reason: 'HTTP 503', resolved: true }, null)
    );
    const line = screen.getByText(/29\.10\.2026 10:00:00/);
    expect(line.textContent).toContain('konec nezměřen');
    expect(line.textContent).toContain('(—)');
    expect(line.textContent).not.toContain('dosud');
    expect(line.textContent).not.toContain('0 s');
    // The MTTR cell above it does not claim there was no outage.
    const mttr = screen.getByText('Průměrná doba obnovení (MTTR)').nextElementSibling;
    expect(mttr?.textContent).toBe('Nezměřeno');
  });

  it('výpadek bez zaznamenaného důvodu si žádný nevymyslí (R55)', () => {
    renderCs(item({ start: '29.10.2026 09:00:00', end: null, durationSec: 600, reason: null, resolved: false }, null));
    expect(screen.getByText(/Důvod se nezaznamenal/)).toBeTruthy();
    expect(screen.queryByText(/Port neodpovídá/)).toBeNull();
  });

  it('trvající výpadek běží „dosud“ s délkou od začátku', () => {
    renderCs(
      item({ start: '29.10.2026 08:00:00', end: null, durationSec: 10_800, reason: 'HTTP 503', resolved: false }, null)
    );
    const line = screen.getByText(/29\.10\.2026 08:00:00/);
    expect(line.textContent).toContain('dosud');
    expect(line.textContent).toContain('(3 h)');
  });

  it('vyřešený výpadek ukáže konec a celou délku', () => {
    renderCs(
      item(
        {
          start: '29.10.2026 10:00:00',
          end: '29.10.2026 12:00:00',
          durationSec: 7200,
          reason: 'HTTP 503',
          resolved: true,
        },
        7200
      )
    );
    const line = screen.getByText(/29\.10\.2026 10:00:00/);
    expect(line.textContent).toContain('→ 29.10.2026 12:00:00 (2 h)');
    expect(screen.getByText('Průměrná doba obnovení (MTTR)').nextElementSibling?.textContent).toBe('2 h');
  });
});

describe('SlaDetail – minuty výpadku bez potvrzeného výpadku (r024)', () => {
  const none = (outageMinutes: number): MonitorSla => ({
    ...item({ start: '', end: null, durationSec: null, reason: '', resolved: true }, null),
    currentStatus: 'up',
    outageMinutes,
    lastOutage: null,
  });

  it.each([30, 365])('minuty výpadku a za %i dní žádný výpadek: neříká „žádný výpadek“ vedle nich', (days) => {
    renderCs(none(12), lastDays(days));
    expect(
      screen.getByText(new RegExp(`Za posledních ${days} dní není zapsaný žádný potvrzený výpadek\\.`))
    ).toBeTruthy();
    expect(screen.queryByText(/^Žádný výpadek/)).toBeNull();
    expect(screen.getByText('Průměrná doba obnovení (MTTR)').nextElementSibling?.textContent).toBe(
      'Bez potvrzeného výpadku'
    );
  });

  it('bez minut výpadku zůstává „žádný výpadek“', () => {
    renderCs(none(0));
    expect(screen.getByText('Žádný výpadek za posledních 30 dní.')).toBeTruthy();
  });

  it('nezměřené období netvrdí, že výpadek nebyl', () => {
    renderCs({ ...none(0), outageMinutes: null });
    expect(screen.queryByText(/Žádný výpadek/)).toBeNull();
    expect(screen.getByText('Za posledních 30 dní nic neměřilo.')).toBeTruthy();
    expect(screen.getByText('Průměrná doba obnovení (MTTR)').nextElementSibling?.textContent).toBe('Bez měření');
  });
});

describe('SlaDetail – MTTR probíhajícího výpadku (R252)', () => {
  it('trvající výpadek nemá MTTR „Bez výpadku“', () => {
    renderCs({
      ...item({ start: '10.11.2026 08:00:00', end: null, durationSec: 3600, reason: 'Timeout', resolved: false }, null),
      currentStatus: 'down',
      outageMinutes: 60,
    });
    expect(screen.getByText('Průměrná doba obnovení (MTTR)').nextElementSibling?.textContent).toBe('Výpadek probíhá');
  });
});

describe('SlaDetail – výpadek z kontrol, který v době obnovení není', () => {
  const seen: OutageDetail = {
    start: '10.12.2026 08:00:00',
    end: '10.12.2026 08:01:00',
    durationSec: 60,
    reason: 'Timeout',
    resolved: true,
    source: 'checks',
  };

  // Down for one check with two to confirm it: nobody was told and no incident
  // was opened. The other one was closed by hand before the return.
  it.each([
    [0, 'Bez potvrzeného výpadku'],
    [1, 'Nezměřeno'],
  ])('incidentů %i: %s, ne „skončil až po tomto měsíci“', (incidentCount, text) => {
    renderCs({ ...item(seen, null), incidentCount });
    expect(screen.getByText('Průměrná doba obnovení (MTTR)').nextElementSibling?.textContent).toBe(text);
  });
});

describe('SlaDetail – měsíc, který skončil', () => {
  const mttr = () => screen.getByText('Průměrná doba obnovení (MTTR)').nextElementSibling?.textContent;

  it('výpadek je podle incidentu a řekne to', () => {
    renderCs(
      item(
        {
          start: '12.11.2026 10:03:00',
          end: '12.11.2026 12:04:00',
          durationSec: 7260,
          reason: 'HTTP 503',
          resolved: true,
          source: 'incident',
        },
        7260
      ),
      NOVEMBER
    );
    expect(screen.getByText('Poslední výpadek podle incidentu')).toBeTruthy();
    expect(screen.queryByText('Poslední výpadek')).toBeNull();
    expect(mttr()).toBe('2 h 1 min');
  });

  it('výpadek, který skončil až v dalším měsíci, není „bez potvrzeného výpadku“', () => {
    renderCs(
      item(
        {
          start: '30.11.2026 23:10:00',
          end: '01.12.2026 04:00:00',
          durationSec: 17_400,
          reason: 'HTTP 503',
          resolved: true,
          source: 'incident',
        },
        null
      ),
      NOVEMBER
    );
    expect(mttr()).toBe('Skončil až po tomto měsíci');
  });
});
