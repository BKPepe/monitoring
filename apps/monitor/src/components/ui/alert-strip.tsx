import * as React from 'react';
import { ChevronDown } from 'lucide-react';
import { useLanguage } from '@/context/language-context';
import { cn } from '@/lib/utils';

export type AlertStripTone = 'down' | 'warning';

/**
 * One alert above a page's content: what failed, in its state colour, with
 * the rest a click away. The banners were each a red or amber box with a
 * thick border and every line spelled out; two of them filled a third of the
 * first screen. The strip keeps them first and in their colour - an outage of
 * the data collection must stay loud - and folds the details. Folded details
 * stay in the document (hidden), so a search on the page still finds them.
 */
export function AlertStrip({
  tone,
  icon,
  title,
  summary,
  action,
  children,
  className,
}: {
  tone: AlertStripTone;
  /** A lucide icon element; the strip sizes and colours it. */
  icon: React.ReactNode;
  title: React.ReactNode;
  /** The one line worth reading without opening the details. */
  summary?: React.ReactNode;
  /** A link that acts on the alert, shown folded too (e.g. the outgoing messages). */
  action?: React.ReactNode;
  /** The details behind the toggle; none, no toggle. */
  children?: React.ReactNode;
  className?: string;
}) {
  const { t } = useLanguage();
  const [open, setOpen] = React.useState(false);
  const detailsId = React.useId();
  const toneText = tone === 'down' ? 'text-down' : 'text-warning';

  return (
    <div
      role="alert"
      data-slot="alert-strip"
      data-tone={tone}
      className={cn(
        'bg-card relative overflow-hidden rounded-lg border',
        tone === 'down' ? 'border-down/35' : 'border-warning/35',
        className
      )}
    >
      <span
        aria-hidden="true"
        className={cn('absolute inset-y-0 left-0 w-1', tone === 'down' ? 'bg-down' : 'bg-warning')}
      />
      {/* Icon, text, toggle: the toggle keeps the top right corner, and the
          text wraps between. In one wrapping row the toggle fell to a line of
          its own on a phone, under the action. */}
      <div className="flex items-center gap-3 py-1.5 pr-1 pl-4 sm:py-2 sm:pr-2">
        <span aria-hidden="true" className={cn('shrink-0 [&_svg]:size-4', toneText)}>
          {icon}
        </span>
        <div className="flex min-w-0 flex-1 flex-wrap items-baseline gap-x-3 gap-y-0.5">
          <p className={cn('text-sm font-semibold', toneText)}>{title}</p>
          {summary && <p className="text-muted-foreground min-w-0 flex-1 basis-48 truncate text-xs">{summary}</p>}
          {action && <div className="shrink-0 text-xs sm:ml-auto">{action}</div>}
        </div>
        {children && (
          <button
            type="button"
            aria-expanded={open}
            aria-controls={detailsId}
            onClick={() => setOpen((v) => !v)}
            className="text-muted-foreground hover:text-foreground focus-visible:ring-ring inline-flex min-h-11 min-w-11 shrink-0 items-center justify-center gap-1 rounded-md px-2 text-xs font-medium focus-visible:ring-2 focus-visible:outline-none sm:min-h-8 sm:min-w-0"
          >
            {/* The word from sm up; on a phone the chevron alone, named for a screen reader. */}
            <span className="sr-only sm:not-sr-only">
              {open ? t('alert_strip.hide', 'Skrýt') : t('alert_strip.details', 'Podrobnosti')}
            </span>
            <ChevronDown
              aria-hidden="true"
              className={cn('size-4 transition-transform sm:size-3.5', open && 'rotate-180')}
            />
          </button>
        )}
      </div>
      {children && (
        <div id={detailsId} hidden={!open} className="space-y-2 border-t border-border px-4 py-3 text-xs">
          {children}
        </div>
      )}
    </div>
  );
}
