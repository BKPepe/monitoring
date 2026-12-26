import * as React from 'react';
import { ChevronDown } from 'lucide-react';
import { cn } from '@/lib/utils';

/**
 * One closed line of the public page: what is inside and the one fact worth
 * knowing without opening it. Everything that is over, and every figure that
 * is an average of a longer time, waits behind such a line, so the page in
 * front of them is only about now. What it opens has no colour for the same
 * reason (.public-past).
 *
 * A part that did not arrive says so on its line and opens nothing. That is
 * happening now, so it has the colour the past does not get.
 */
export function Fold({
  title,
  note,
  failed,
  children,
}: {
  title: string;
  note?: React.ReactNode;
  failed?: string | null;
  children?: React.ReactNode;
}) {
  const id = React.useId();
  if (failed) {
    return (
      <section aria-labelledby={id} className="flex min-h-14 flex-wrap items-center gap-x-4 gap-y-0.5 py-3">
        <h2 id={id} className="public-display text-xl leading-tight font-semibold">
          {title}
        </h2>
        {note && <span className="text-muted-foreground text-sm">{note}</span>}
        <p role="alert" className="text-warning text-sm font-medium max-sm:w-full">
          {failed}
        </p>
      </section>
    );
  }
  return (
    <section aria-labelledby={id}>
      <details className="group">
        <summary className="focus-visible:ring-ring hover:bg-card flex min-h-14 cursor-pointer list-none flex-wrap items-center gap-x-4 gap-y-0.5 py-3 transition-colors focus-visible:ring-2 focus-visible:outline-none sm:-mx-3 sm:rounded-lg sm:px-3 [&::-webkit-details-marker]:hidden">
          <h2 id={id} className="public-display text-xl leading-tight font-semibold">
            {title}
          </h2>
          {note != null && (
            // A sentence takes its own line on a phone, a bare count stays beside the title it belongs to.
            <span
              className={cn(
                'text-muted-foreground text-sm',
                typeof note !== 'number' && 'max-sm:order-last max-sm:w-full'
              )}
            >
              {note}
            </span>
          )}
          <ChevronDown
            aria-hidden="true"
            className="text-muted-foreground ml-auto size-5 shrink-0 transition-transform group-open:rotate-180 motion-reduce:transition-none"
          />
        </summary>
        <div className="public-past pt-2 pb-7">{children}</div>
      </details>
    </section>
  );
}
