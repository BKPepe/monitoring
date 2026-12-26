import { Megaphone, TriangleAlert } from 'lucide-react';
import { useLanguage } from '@/context/language-context';
import type { Announcement } from '@/lib/announcements';
import { updateText } from '@/lib/incident-updates';
import { serverStamp, stampText } from '@/lib/public-time';
import { cn } from '@/lib/utils';

/**
 * What an administrator announced for everybody, right under the verdict and
 * in full. It holds now, so it may have a colour. When it ends is left out:
 * the page would then promise an end of what the announcement is about.
 */
export function Announcements({ items, now }: { items: readonly Announcement[]; now: number }) {
  const { t, lang } = useLanguage();
  if (items.length === 0) return null;
  return (
    <ul className="space-y-2">
      {items.map((a) => {
        const at = serverStamp(a.createdAtIso);
        const warning = a.kind === 'warning';
        const Icon = warning ? TriangleAlert : Megaphone;
        return (
          <li key={a.id} className="flex items-start gap-2.5 text-base">
            <Icon aria-hidden="true" className={cn('mt-1 size-4 shrink-0', warning ? 'text-warning' : 'text-info')} />
            <p className="max-w-[65ch] min-w-0 break-words whitespace-pre-line">
              <span className="font-semibold">
                {warning ? t('public.announce_warning', 'Upozornění') : t('public.announce_info', 'Oznámení')}:
              </span>{' '}
              {updateText(a, lang)}{' '}
              {at && (
                <span className="text-muted-foreground text-sm whitespace-nowrap">{stampText(at, now, lang)}</span>
              )}
            </p>
          </li>
        );
      })}
    </ul>
  );
}
