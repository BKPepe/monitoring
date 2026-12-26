import { describe, expect, it } from 'vitest';
import { announcementEnd, announcementLeft, runningAnnouncements, type Announcement } from './announcements';

const at = (local: string) => new Date(local).getTime();

describe('oznámení', () => {
  it('platí do svého konce a bez čitelného konce ho stránka nezatají', () => {
    const one = (id: number, endsAtIso: string | null): Announcement => ({
      id,
      message: 'x',
      kind: 'info',
      createdAtIso: null,
      endsAtIso,
    });
    const now = Date.parse('2026-12-28T10:00:00Z');
    const all = [one(1, '2026-12-28T11:00:00+01:00'), one(2, '2026-12-28T11:00:01+01:00'), one(3, null)];
    expect(runningAnnouncements(all, now).map((a) => a.id)).toEqual([2, 3]);
  });

  it('nabízené konce: hodina, půlnoc a celé dny kalendáře', () => {
    const now = at('2026-12-31T20:15:30');
    expect(announcementEnd('hour', now).getTime()).toBe(at('2026-12-31T21:15:30'));
    expect(announcementEnd('midnight', now).getTime()).toBe(at('2027-01-01T00:00:00'));
    expect(announcementEnd('day', now).getTime()).toBe(at('2027-01-01T20:15:30'));
    expect(announcementEnd('days3', now).getTime()).toBe(at('2027-01-03T20:15:30'));
    // Over the change of the clocks a week still ends at the same hour.
    expect(announcementEnd('week', at('2026-10-20T20:15:00')).getTime()).toBe(at('2026-10-27T20:15:00'));
  });

  it('zbývající čas zaokrouhlí nahoru, aby tři dny nebyly hned dva dny a 23 hodin', () => {
    const now = at('2026-12-26T20:15:37');
    const left = (local: string) => announcementLeft(new Date(local), now);
    expect(left('2026-12-26T21:15:00')).toBe(3_600);
    expect(left('2026-12-29T20:15:00')).toBe(3 * 86_400);
    expect(left('2026-12-27T20:10:00')).toBe(86_400);
    expect(left('2026-12-27T00:00:00')).toBe(3 * 3_600 + 45 * 60);
  });
});
