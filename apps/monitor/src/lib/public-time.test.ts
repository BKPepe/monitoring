import { describe, expect, it } from 'vitest';
import { agoText, lastsText, serverDay, serverStamp, stampText, windowText } from './public-time';

/** The words the public page has for time. Spaces are compared as plain ones, Intl puts hard ones between. */
const plain = (s: string) => s.replace(/[\u00a0\u202f]/g, ' ');
const at = (y: number, m: number, d: number, h = 0, min = 0) => new Date(y, m - 1, d, h, min);
const NOW = at(2026, 12, 26, 15, 0).getTime();

describe('Čas na veřejné stránce', () => {
  it('čte čas serveru i ISO 8601, nic jiného', () => {
    expect(serverStamp('23.12.2026 15:53:31')?.getTime()).toBe(new Date(2026, 11, 23, 15, 53, 31).getTime());
    expect(serverStamp('2026-12-23T15:53:31+01:00')?.toISOString()).toBe('2026-12-23T14:53:31.000Z');
    expect(serverStamp('2026-12-23 15:53:31')?.getHours()).toBe(15);
    for (const bad of [null, undefined, '', 'včera', '32. 13.']) expect(serverStamp(bad)).toBeNull();
  });

  it('jak dlouho: dvě jednotky, dokud je první malá', () => {
    const cs = (secs: number) => plain(lastsText(secs, 'cs'));
    expect(cs(59)).toBe('59 sekund');
    expect(cs(300)).toBe('5 minut');
    expect(cs(8400)).toBe('2 hodiny 20 minut');
    expect(cs(7200)).toBe('2 hodiny');
    expect(cs(12 * 3600 + 600)).toBe('12 hodin');
    // "dní", the way the rest of the page says "30 dní", not the other genitive "dnů".
    expect(cs(16 * 86_400)).toBe('16 dní');
    expect(cs(86_400 + 7200)).toBe('1 den 2 hodiny');
    expect(cs(0)).toBe('0 sekund');
    expect(plain(lastsText(8400, 'en'))).toBe('2 hours 20 minutes');
  });

  // "Trvá 1 hodina" is what Intl gives: the case of a list, not of a sentence.
  it('jedna hodina, minuta a sekunda jsou ve 4. pádě', () => {
    const cs = (secs: number) => plain(lastsText(secs, 'cs'));
    expect([1, 60, 3600, 3660, 86_400 + 3600].map(cs)).toEqual([
      '1 sekundu',
      '1 minutu',
      '1 hodinu',
      '1 hodinu 1 minutu',
      '1 den 1 hodinu',
    ]);
    expect(plain(lastsText(3660, 'en'))).toBe('1 hour 1 minute');
  });

  it('den serveru se bere, jak stojí, ne přes hodiny návštěvníka', () => {
    // Half past midnight in Prague is still the 23rd in London.
    expect(serverDay('2026-12-24T00:30:00+01:00')).toBe('2026-12-24');
    expect(serverDay('2026-12-24T23:30:00-05:00')).toBe('2026-12-24');
    for (const other of [null, undefined, '', '24.12.2026 00:30:00', 'včera']) expect(serverDay(other)).toBeNull();
  });

  it('jak je to dávno: dny jsou dny v kalendáři', () => {
    const ago = (d: Date) => plain(agoText(d, NOW, 'cs'));
    expect(ago(at(2026, 12, 26, 14, 55))).toBe('před 5 minutami');
    expect(ago(at(2026, 12, 26, 12, 0))).toBe('před 3 hodinami');
    // Sixteen hours ago, but yesterday.
    expect(ago(at(2026, 12, 25, 23, 0))).toBe('včera');
    expect(ago(at(2026, 12, 10, 9, 0))).toBe('před 16 dny');
    expect(ago(at(2026, 9, 26, 9, 0))).toBe('před 3 měsíci');
    // A clock a little behind the server's never says "in a minute".
    expect(ago(at(2026, 12, 26, 15, 2))).toBe('před 1 minutou');
  });

  it('dnešek jen hodinou, jiný den s datem, jiný rok i s rokem', () => {
    const stamp = (d: Date, lang = 'cs') => plain(stampText(d, NOW, lang));
    expect(stamp(at(2026, 12, 26, 11, 31))).toBe('11:31');
    expect(stamp(at(2026, 12, 9, 23, 40))).toBe('9. 12. 23:40');
    expect(stamp(at(2025, 12, 9, 23, 40))).toBe('9. 12. 2025 23:40');
    expect(stamp(at(2026, 12, 9, 23, 40), 'en')).toMatch(/^9 Dec,? 23:40$/);
  });

  it('okno údržby: druhé datum jen když končí jiný den', () => {
    const span = (from: Date, to: Date) => plain(windowText(from, to, NOW, 'cs'));
    expect(span(at(2026, 12, 28, 10, 0), at(2026, 12, 28, 12, 0))).toBe('28. 12. 10:00 – 12:00');
    expect(span(at(2026, 12, 28, 22, 0), at(2026, 12, 29, 2, 0))).toBe('28. 12. 22:00 – 29. 12. 2:00');
    expect(span(at(2026, 12, 26, 14, 0), at(2026, 12, 26, 16, 0))).toBe('14:00 – 16:00');
    // The end is today, and a bare "12:00" would belong to the day before.
    expect(span(at(2026, 12, 25, 18, 0), at(2026, 12, 26, 12, 0))).toBe('25. 12. 18:00 – 26. 12. 12:00');
    expect(span(at(2026, 12, 26, 22, 0), at(2026, 12, 27, 2, 0))).toBe('22:00 – 27. 12. 2:00');
  });
});
