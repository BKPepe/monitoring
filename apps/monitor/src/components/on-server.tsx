import { Link } from 'react-router';
import { ChevronRight } from 'lucide-react';
import type { ApiMonitor, MonitorServer } from '@/api/app-api';
import { STATUS_TEXT } from '@/components/status-word';
import { StatusDot } from '@/components/ui/badge';
import { useLanguage } from '@/context/language-context';
import { formatDuration } from '@/lib/metric-format';
import { SERVER_TONE, onServerText, serverStateText } from '@/lib/monitor-server';
import { monitorTypeLabel } from '@/lib/monitor-type';
import { monitorStatusKey, statusLabel, statusMeta } from '@/lib/status';
import { cn } from '@/lib/utils';

/** Under the name of a service: the server it runs on, the way there and what is known of it. */
export function ServerLine({ server, now, className }: { server: MonitorServer; now: number; className?: string }) {
  const { t, lang } = useLanguage();
  const tone = SERVER_TONE[server.state];
  return (
    <p className={cn('flex flex-wrap items-center gap-x-2 text-sm', className)}>
      <span className="flex items-center gap-x-1.5">
        {onServerText(server, t)} {/* 44 px high on a phone, where the state falls under it. */}
        <Link
          to={`/infrastructure/${server.id}`}
          className="text-link focus-visible:ring-ring rounded-sm font-semibold break-words hover:underline focus-visible:ring-2 focus-visible:outline-none max-sm:flex max-sm:min-h-11 max-sm:items-center"
        >
          {server.name}
        </Link>
      </span>{' '}
      <span className="flex items-center gap-1.5 text-xs">
        <StatusDot variant={tone} />
        <span className={tone === 'up' ? 'text-muted-foreground' : STATUS_TEXT[tone]}>
          {serverStateText(server, lang, now, t)}
        </span>
      </span>
    </p>
  );
}

/**
 * The services of a server, each the way to its page. A state other than
 * online has its word and how long it lasts.
 */
export function ServiceLinks({
  services,
  label,
  kinds = false,
  className,
}: {
  services: readonly ApiMonitor[];
  /** What the list is, for a reader that does not see where it stands. */
  label: string;
  /** Says the kind of each beside its name, where there is room for it. */
  kinds?: boolean;
  className?: string;
}) {
  const { t, lang } = useLanguage();
  return (
    <ul aria-label={label} className={className}>
      {services.map((service) => {
        const key = monitorStatusKey(service);
        const { variant } = statusMeta(key);
        const since = service.sinceStatusChangeSeconds;
        return (
          <li key={service.id}>
            <Link
              to={`/infrastructure/${service.id}`}
              data-slot="service-link"
              data-status={key}
              className="hover:bg-accent focus-visible:ring-ring flex min-h-9 items-center gap-2.5 rounded-md px-2 text-sm transition-colors focus-visible:ring-2 focus-visible:outline-none max-sm:min-h-11 pointer-coarse:min-h-11"
            >
              <StatusDot variant={variant} label={key === 'up' ? statusLabel(key, t) : undefined} />
              <span className="min-w-0 flex-1 truncate" title={service.name}>
                <span className="font-medium">{service.name}</span>
                {kinds && <span className="text-muted-foreground text-xs"> · {monitorTypeLabel(service.type, t)}</span>}
              </span>
              {key !== 'up' && (
                <span className={cn('shrink-0 text-xs font-semibold', STATUS_TEXT[variant])}>
                  {statusLabel(key, t)}
                </span>
              )}
              {key !== 'up' && since != null && (
                <span className="text-muted-foreground figure shrink-0 text-2xs">{formatDuration(since, lang)}</span>
              )}
              <ChevronRight aria-hidden="true" className="text-muted-foreground size-4 shrink-0" />
            </Link>
          </li>
        );
      })}
    </ul>
  );
}
