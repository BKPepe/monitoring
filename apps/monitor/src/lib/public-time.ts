import { localeFor } from '@/lib/metric-format';

/**
 * Time on the public page in words: how long something lasts and how long ago
 * it ended. With bare dates an outage from three months ago read like one from
 * today (owner, 12/2026).
 */

/** "23.12.2026 15:53:31" as the incidents carry it, or ISO 8601. Null for anything else. */
export function serverStamp(value: string | null | undefined): Date | null {
  if (!value) return null;
  const m = /^(\d{1,2})\.(\d{1,2})\.(\d{4}) (\d{1,2}):(\d{2})(?::(\d{2}))?$/.exec(value.trim());
  const at = m
    ? new Date(+m[3], +m[2] - 1, +m[1], +m[4], +m[5], +(m[6] ?? 0))
    : new Date(value.includes('T') ? value : value.replace(' ', 'T'));
  return Number.isNaN(at.getTime()) ? null : at;
}

/**
 * The server's own day of its ISO 8601 time, "2026-12-24", which is what the
 * days of the strip are. Through a Date it would be the visitor's day, and that
 * is another one near midnight. Null for anything else.
 */
export function serverDay(value: string | null | undefined): string | null {
  return /^\d{4}-\d{2}-\d{2}/.exec(value ?? '')?.[0] ?? null;
}

const UNITS = [
  [86_400, 'day'],
  [3_600, 'hour'],
  [60, 'minute'],
  [1, 'second'],
] as const;

/** Intl takes its time to build a formatter, so each one is kept. */
const unitWords = new Map<string, Intl.NumberFormat>();

function unitText(n: number, unit: string, lang: string): string {
  const key = `${lang} ${unit}`;
  let words = unitWords.get(key);
  if (!words) {
    words = new Intl.NumberFormat(localeFor(lang), { style: 'unit', unit, unitDisplay: 'long' });
    unitWords.set(key, words);
  }
  // Only Czech has these endings. The page says "30 dní" everywhere, Intl the
  // other genitive "dnů". And something lasts "1 hodinu", Intl counts "1 hodina".
  return words
    .format(n)
    .replace('dnů', 'dní')
    .replace(/(hodin|minut|sekund)a$/, '$1u');
}

/** "16 dní", "3 hodiny 20 minut", "1 minutu": two units while the first is small, then one. */
export function lastsText(secs: number, lang: string): string {
  const word = (n: number, unit: string) => unitText(n, unit, lang);
  const rest = Math.max(0, Math.round(secs));
  const i = UNITS.findIndex(([size]) => rest >= size);
  if (i < 0) return word(0, 'second');
  const [size, unit] = UNITS[i];
  const n = Math.floor(rest / size);
  const next = UNITS[i + 1];
  const m = next && n < 10 && unit !== 'minute' ? Math.floor((rest - n * size) / next[0]) : 0;
  return m > 0 ? `${word(n, unit)} ${word(m, next[1])}` : word(n, unit);
}

const midnight = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();

const AGO = {
  cs: new Intl.RelativeTimeFormat('cs', { numeric: 'auto' }),
  en: new Intl.RelativeTimeFormat('en', { numeric: 'auto' }),
};

/** "před 5 minutami", "včera", "před 16 dny", "před 3 měsíci". Days are calendar days. */
export function agoText(at: Date, now: number, lang: string): string {
  const words = lang === 'en' ? AGO.en : AGO.cs;
  const secs = Math.max(0, (now - at.getTime()) / 1000);
  if (secs < 3_600) return words.format(-Math.max(1, Math.floor(secs / 60)), 'minute');
  const days = Math.round((midnight(new Date(now)) - midnight(at)) / 86_400_000);
  if (days <= 0) return words.format(-Math.floor(secs / 3_600), 'hour');
  return days < 60 ? words.format(-days, 'day') : words.format(-Math.round(days / 30.4), 'month');
}

/**
 * "11:31" today, "9. 12. 23:40" on another day, with the year only when it is
 * not this one. `dated` gives today its date too, where another day stands
 * beside it.
 */
export function stampText(at: Date, now: number, lang: string, dated = false): string {
  const today = new Date(now);
  const time = { hour: 'numeric', minute: '2-digit' } as const;
  if (!dated && midnight(at) === midnight(today)) return at.toLocaleTimeString(localeFor(lang), time);
  return at.toLocaleString(localeFor(lang), {
    day: 'numeric',
    month: lang === 'en' ? 'short' : 'numeric',
    ...(at.getFullYear() === today.getFullYear() ? {} : { year: 'numeric' }),
    ...time,
  });
}

/**
 * "28. 12. 10:00 – 12:00", the second date only when the window ends on
 * another day, and then also when that day is today: "25. 12. 18:00 – 12:00"
 * reads as if it had ended before it began.
 */
export function windowText(from: Date, to: Date, now: number, lang: string): string {
  const sameDay = midnight(from) === midnight(to);
  return `${stampText(from, now, lang)} – ${stampText(to, sameDay ? to.getTime() : now, lang, !sameDay)}`;
}
