import { Activity } from 'lucide-react';
import { STATUS_TEXT } from '@/components/status-word';
import type { StatusCounts } from '@/lib/fleet-verdict';
import { statusMeta, type StatusKey } from '@/lib/status';

/** Clockwise from the top: the healthy share first, the troubled ones end back at the top. */
const ORDER: readonly StatusKey[] = ['up', 'unknown_new', 'paused', 'maintenance', 'warning', 'unknown_stale', 'down'];

const RADIUS = 18;
const LENGTH = 2 * Math.PI * RADIUS;
/** The shortest arc drawn. One outage among fifty services would be a hair otherwise. */
const SHORTEST = 6;
const GAP = 1.5;

/** One arc per state that is present: how long it is and where it starts. */
function arcsOf(counts: StatusCounts): { key: StatusKey; length: number; start: number }[] {
  const present = ORDER.filter((key) => (counts[key] ?? 0) > 0);
  const total = present.reduce((sum, key) => sum + (counts[key] ?? 0), 0);
  const lengths = present.map((key) => Math.max(((counts[key] ?? 0) / total) * LENGTH, SHORTEST));
  // What the short arcs gained the longest one gives back.
  const excess = lengths.reduce((sum, length) => sum + length, 0) - LENGTH;
  if (excess > 0) lengths[lengths.indexOf(Math.max(...lengths))] -= excess;
  return present.map((key, i) => ({
    key,
    length: lengths[i] - (present.length > 1 ? GAP : 0),
    start: lengths.slice(0, i).reduce((sum, length) => sum + length, 0),
  }));
}

/**
 * The fleet by state as a small ring, one arc per state. Decoration beside
 * "8 / 9" and the sentence under it, which say the same in words. The arcs
 * wear the states' own colours, so a fleet with an outage never shows a ring
 * that is green all round. Nothing counted leaves the empty track.
 */
export function StateRing({ counts }: { counts: StatusCounts }) {
  return (
    <span aria-hidden="true" data-slot="state-ring" className="relative grid size-11 place-items-center">
      <svg viewBox="0 0 44 44" className="absolute inset-0 size-full -rotate-90" fill="none" strokeWidth="4">
        <circle cx="22" cy="22" r={RADIUS} className="stroke-border-strong" />
        {arcsOf(counts).map(({ key, length, start }) => (
          <circle
            key={key}
            data-state={key}
            cx="22"
            cy="22"
            r={RADIUS}
            stroke="currentColor"
            strokeDasharray={`${length} ${LENGTH}`}
            strokeDashoffset={-start}
            className={STATUS_TEXT[statusMeta(key).variant]}
          />
        ))}
      </svg>
      <Activity className="text-muted-foreground size-4" />
    </span>
  );
}
