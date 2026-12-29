import { localeFor } from './metric-format';

/** What a report covers, in the words its sentences take. */
export interface ReportPeriod {
  /** After "za" or "in": "posledních 30 dní", "listopad 2026", "prosinec 2026 do dneška". */
  phrase: string;
  /** Beside a number: "30 d", "listopad 2026". */
  short: string;
  days: number;
  /** A calendar month that is over: neither the current status nor any single check is its own. */
  closed: boolean;
  /** The shorter time the response percentiles cover, null when it is the whole period. */
  percentiles: string | null;
}

const MONTH = /^\d{4}-(0[1-9]|1[0-2])$/;

/** Months counted from year 0, so that a step over New Year is a step like any other. */
const monthIndex = (month: string) => Number(month.slice(0, 4)) * 12 + Number(month.slice(5)) - 1;

/**
 * The months a report can be asked for, the running one first. Both ends come
 * from the server: which month it is there is not for the browser's clock and
 * time zone to say. A server that sends none gets no months.
 */
export function reportMonths(first: unknown, current: unknown): string[] {
  if (typeof first !== 'string' || typeof current !== 'string' || !MONTH.test(first) || !MONTH.test(current)) return [];
  const months: string[] = [];
  for (let i = monthIndex(current); i >= monthIndex(first); i--) {
    months.push(`${String(Math.floor(i / 12)).padStart(4, '0')}-${String((i % 12) + 1).padStart(2, '0')}`);
  }
  return months;
}

/** "listopad 2026", "November 2026". Built and read in UTC, so no time zone turns the 1st into the month before. */
export function monthName(month: string, lang: string): string {
  const [year, number] = month.split('-').map(Number);
  return new Intl.DateTimeFormat(localeFor(lang), { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(
    Date.UTC(year, number - 1, 1)
  );
}

/** A name of a month at the start of a sentence or a column: "Listopad 2026". */
export function capitalize(text: string): string {
  return text.charAt(0).toUpperCase() + text.slice(1);
}

/** A server's calendar day "2026-11-01" as "1. 11. 2026", in no time zone but its own. */
export function fullDay(day: string, lang: string): string {
  return new Date(`${day}T00:00:00Z`).toLocaleDateString(localeFor(lang), { timeZone: 'UTC' });
}
