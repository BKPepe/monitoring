import type { ApiMonitor } from '@/api/app-api';
import { StatusDot } from '@/components/ui/badge';
import { useLanguage } from '@/context/language-context';
import { monitorStatusKey, statusLabel, statusMeta } from '@/lib/status';

/**
 * The status word's colour, shared by the phone card and the table row: the
 * two had their own ternaries and a warning was amber in one, grey in the
 * other. Only a problem is coloured, a pause or a new monitor stays grey.
 */
export const STATUS_TEXT: Record<ReturnType<typeof statusMeta>['variant'], string> = {
  up: 'text-up',
  warning: 'text-warning',
  down: 'text-down',
  info: 'text-info',
  paused: 'text-muted-foreground',
  neutral: 'text-muted-foreground',
};

/**
 * Dot and word from the shared status vocabulary (C-11): a silent agent reads
 * "Agent mlčí" in the warning tone and a monitor still waiting for its first
 * check reads as such, where both used to be one grey "Neznámý".
 */
export function StatusWord({ monitor }: { monitor: ApiMonitor }) {
  const { t } = useLanguage();
  const key = monitorStatusKey(monitor);
  const meta = statusMeta(key);
  return (
    <span className="flex shrink-0 items-center gap-1.5 text-xs font-semibold whitespace-nowrap">
      <StatusDot variant={meta.variant} />
      <span className={STATUS_TEXT[meta.variant]}>{statusLabel(key, t)}</span>
    </span>
  );
}
