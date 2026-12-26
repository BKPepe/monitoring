/**
 * What an administrator tells everybody on the status page. It has an end and
 * ends by itself, so unlike an incident nobody has to come back and close it.
 */
export interface Announcement {
  id: number;
  message: string;
  /** The same in English. Missing when it was said in one language only. */
  messageEn?: string | null;
  kind: AnnouncementKind;
  createdAtIso: string | null;
  endsAtIso: string | null;
  /** Who wrote it, for the administrators only. */
  createdBy?: string | null;
}

export type AnnouncementKind = 'info' | 'warning';

/** Those that still hold. The server left the others out when it answered, and the page may be open since. */
export function runningAnnouncements(all: readonly Announcement[], now: number): Announcement[] {
  return all.filter((a) => !(Date.parse(a.endsAtIso ?? '') <= now));
}

/** The ends offered with one click. A day is a day of the calendar, also when the clocks change. */
export type AnnouncementEnd = 'hour' | 'midnight' | 'day' | 'days3' | 'week';

export function announcementEnd(choice: AnnouncementEnd, now: number): Date {
  const at = new Date(now);
  if (choice === 'hour') return new Date(now + 3_600_000);
  if (choice === 'midnight') return new Date(at.getFullYear(), at.getMonth(), at.getDate() + 1);
  at.setDate(at.getDate() + { day: 1, days3: 3, week: 7 }[choice]);
  return at;
}

/**
 * How many seconds it still lasts, rounded up. The field for the end holds
 * whole minutes, so right after a click on "3 days" it was "2 days 23 hours".
 */
export function announcementLeft(endsAt: Date, now: number): number {
  const secs = (endsAt.getTime() - now) / 1000;
  const step = secs > 36_000 ? 3_600 : 60;
  return Math.ceil(secs / step) * step;
}
