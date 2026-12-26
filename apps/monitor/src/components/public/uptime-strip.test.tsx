// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { UptimeStrip, UptimeStripLegend, type RunningState, type UptimeDay } from './uptime-strip';

/**
 * The public strip (C-7): the height of a day says how long its outage was
 * and the colour says it is not over, so a healthy service with a rough
 * autumn does not look like a fire (owner, 12/2026). An unknown day is never
 * a good one, and the day detail is reachable from the keyboard, not only by
 * mouse and touch (PA-7).
 */
const day = (d: number, status: string, detail: string): UptimeDay =>
  ({
    date: `${d}. 9.`,
    day: `2026-09-${String(d).padStart(2, '0')}`,
    status,
    uptimePct: status === 'nodata' ? null : 100,
    detail,
  }) as UptimeDay;

const DAYS = [
  day(20, 'up', 'Všech 1440 kontrol prošlo.'),
  day(21, 'warning', 'Zhoršená odezva 30 min.'),
  day(22, 'maintenance', 'Plánovaná údržba.'),
  day(23, 'partial', 'Bez výpadku, ale měřeno jen 14 h z 24 h.'),
  day(24, 'nodata', 'Tento den se neměřilo.'),
  // What an older server sent for an unmeasured day.
  day(25, 'paused', 'Pozastaveno'),
  day(26, 'down', '3 z 1440 kontrol selhaly.'),
];

afterEach(() => cleanup());

function renderStrip(days = DAYS, running: RunningState | null = null) {
  return render(
    <LanguageProvider>
      <UptimeStrip days={days} running={running} />
    </LanguageProvider>
  );
}

/** The bars of the strip, oldest first: the coloured shape inside each day. */
const bars = (container: HTMLElement) =>
  [...container.querySelectorAll('[data-day-status]')].map((cell) => (cell.firstElementChild as HTMLElement).className);
const COLOUR = /bg-(up|warning|info|down|\(--fill-down\))/;

describe('Veřejný pás dostupnosti (PUB-09)', () => {
  it('co skončilo, je šedé, a neznámý stav je „bez měření“, nikdy den v pořádku', () => {
    const { container } = renderStrip();
    const statuses = [...container.querySelectorAll('[data-day-status]')].map((el) =>
      el.getAttribute('data-day-status')
    );
    expect(statuses).toEqual(['up', 'warning', 'maintenance', 'partial', 'nodata', 'nodata', 'down']);
    const all = bars(container);
    for (const bar of all) expect(bar).not.toMatch(COLOUR);
    // A day nobody measured is a thinner line than a good one, not the same.
    expect(all[5]).toBe(all[4]);
    expect(all[5]).not.toBe(all[0]);
  });

  it('barvu mají jen dny toho, co ještě trvá, a jen od dne, kdy to začalo', () => {
    const days = [
      day(22, 'down', 'Dřívější výpadek.'),
      day(23, 'up', 'V pořádku.'),
      day(24, 'down', 'Začalo to.'),
      day(25, 'nodata', 'Neměřilo se.'),
      day(26, 'down', 'Trvá to.'),
    ];
    const running = { key: 'down', since: '2026-09-24' } as const;
    const { container } = renderStrip(days, running);
    expect(bars(container).map((bar) => bar.includes('bg-(--fill-down)'))).toEqual([false, false, true, false, true]);
    cleanup();

    // The start is not known: only today is certain.
    const today = renderStrip(days, { key: 'down', since: null });
    expect(bars(today.container).map((bar) => COLOUR.test(bar))).toEqual([false, false, false, false, true]);
  });

  it('výška podle délky výpadku, nespočítaná délka je celá výška, nikdy krátká', () => {
    const down = (d: number, extra: Partial<UptimeDay>) => ({ ...day(d, 'down', ''), uptimePct: null, ...extra });
    const { container } = renderStrip([
      day(20, 'up', ''),
      down(21, { downMin: 1 }),
      down(22, { downMin: 30 }),
      down(23, { downMin: 90 }),
      down(24, { downMin: 600 }),
      down(25, {}),
      // An older server sent only the share: 5 % of a day is 72 minutes.
      down(26, { uptimePct: 95 }),
    ]);
    expect(bars(container).map((bar) => /h-\S+/.exec(bar)?.[0])).toEqual([
      'h-1',
      'h-[45%]',
      'h-[62%]',
      'h-[80%]',
      'h-full',
      'h-full',
      'h-[80%]',
    ]);
  });

  it('legenda jmenuje jen druhy dnů, které na stránce jsou', () => {
    render(
      <LanguageProvider>
        <UptimeStripLegend series={{ 1: [day(20, 'up', ''), day(21, 'maintenance', '')] }} />
      </LanguageProvider>
    );
    expect(screen.getByText('Údržba')).toBeTruthy();
    expect(screen.queryByText('Zhoršená odezva')).toBeNull();
    expect(screen.queryByText('Bez měření')).toBeNull();
  });

  it('den bez potíží vypadá v legendě stejně jako v proužku', () => {
    const { container } = renderStrip();
    const [, , , partial, nodata] = bars(container);
    render(
      <LanguageProvider>
        <UptimeStripLegend series={{ 1: DAYS }} />
      </LanguageProvider>
    );
    const mark = (word: string) =>
      screen.getByText(word).querySelector<HTMLElement>('[aria-hidden] > span')?.className ?? '';
    expect(mark('Měřeno jen zčásti')).toBe(partial);
    expect(mark('Bez měření')).toBe(nodata);
  });

  it('klávesnicí: fokus ukáže nejnovější den, šipka vlevo předchozí', () => {
    renderStrip();
    const strip = screen.getByRole('group', { name: /Dostupnost po dnech/ });
    expect(strip.getAttribute('tabindex')).toBe('0');
    fireEvent.focus(strip);
    expect(screen.getByText('26. 9. 3 z 1440 kontrol selhaly.')).toBeTruthy();
    fireEvent.keyDown(strip, { key: 'ArrowLeft' });
    expect(screen.getByText('25. 9. Pozastaveno')).toBeTruthy();
    fireEvent.keyDown(strip, { key: 'Home' });
    expect(screen.getByText('20. 9. Všech 1440 kontrol prošlo.')).toBeTruthy();
  });
});
