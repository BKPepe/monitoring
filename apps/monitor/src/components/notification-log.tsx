import * as React from 'react';
import { Send } from 'lucide-react';
import { Panel } from '@/components/ui/panel';
import { Pill } from '@/components/ui/pill';
import { ErrorState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { apiAnswer } from '@/api/app-api';
import { useSession } from '@/api/use-session';
import type { AlertTone, Delivery } from '@/api/types';
import { channelLabel, deliveryLabel, deliveryOf, kindLabel, recipientText } from '@/lib/outgoing-message';

/** Pill colour per result. Unconfirmed is amber: nobody knows it arrived, and green would say it did. */
const DELIVERY_TONE: Record<Delivery, 'up' | 'warning' | 'down' | 'neutral'> = {
  sent: 'up',
  unknown: 'warning',
  failed: 'down',
  skipped: 'neutral',
};

interface Entry {
  id: number;
  /** Added with the outgoing message log; an old row from before the migration has none. */
  kind?: string;
  /** Recovery, warning or outage, for an alert row; a server that predates it sends none. */
  alertTone?: AlertTone | null;
  status: string;
  channel: string;
  recipient: string | null;
  /** Whose chat in Telegram it is, when it is somebody's own. */
  account?: string | null;
  ok: boolean;
  /** Missing from an older server; `ok` is then read as unknown or failed, never as sent. */
  delivery?: Delivery;
  error: string | null;
  /** All the monitors of a message that is not about this one alone. */
  monitors?: { id: number; name: string }[];
  atIso: string;
}

/** What the server said about one monitor. The card outlives a move to another one. */
type Answer = { monitorId: number } & ({ entries: Entry[] } | { error: string });

/**
 * What was actually sent about this monitor.
 *
 * The question after every outage - "did the alert reach me?" - had no answer
 * anywhere: nothing recorded a delivery, so a channel failing for weeks looked
 * exactly like a channel with nothing to report. Failures are kept and shown,
 * because they are the half worth reading.
 *
 * Admin only, both here and on the server: the rows name recipients.
 */
export function NotificationLog({ monitorId }: { monitorId: number }) {
  const { t, lang } = useLanguage();
  const { isAdmin } = useSession();
  const [answer, setAnswer] = React.useState<Answer | null>(null);
  const [attempt, setAttempt] = React.useState(0);

  React.useEffect(() => {
    if (!isAdmin) return;
    let active = true;
    fetch(`/status/api.php?action=notification_log&monitor_id=${monitorId}&limit=50`, { credentials: 'include' })
      .then(apiAnswer)
      .then((data) => {
        if (!Array.isArray(data.entries)) throw new Error('HTTP 200');
        if (active) setAnswer({ monitorId, entries: data.entries });
      })
      .catch((err: unknown) => {
        // A failed read is not evidence that nothing was sent, so it is said.
        // A card that stayed away looked like a monitor without a log.
        if (active) setAnswer({ monitorId, error: err instanceof Error ? err.message : String(err) });
      });
    return () => {
      active = false;
    };
  }, [isAdmin, monitorId, attempt]);

  if (!isAdmin || answer?.monitorId !== monitorId) return null;

  if ('error' in answer) {
    return (
      <Panel icon={Send} title={t('notif.title', 'Odeslané notifikace')}>
        <ErrorState
          message={t(
            'outgoing.load_failed',
            { err: answer.error },
            `The message log could not be loaded: ${answer.error}`
          )}
          onRetry={() => setAttempt((n) => n + 1)}
        />
      </Panel>
    );
  }

  const { entries } = answer;
  const locale = lang === 'cs' ? 'cs-CZ' : 'en-GB';
  const failed = entries.filter((e) => deliveryOf(e) === 'failed').length;
  const unconfirmed = entries.filter((e) => deliveryOf(e) === 'unknown').length;

  return (
    <Panel
      icon={Send}
      title={t('notif.title', 'Odeslané notifikace')}
      hint={t('notif.desc', 'Co o tomhle monitoru odešlo, kterým kanálem a jestli to kanál přijal.')}
      chip={
        failed > 0 || unconfirmed > 0 ? (
          <span className="flex flex-wrap gap-1.5">
            {failed > 0 && (
              <Pill tone="down" dot>
                {t('notif.failed', { n: failed }, `${failed} neodesláno`)}
              </Pill>
            )}
            {unconfirmed > 0 && (
              <Pill tone="warning" dot>
                {t('notif.unconfirmed', { n: unconfirmed }, `${unconfirmed} nepotvrzeno`)}
              </Pill>
            )}
          </span>
        ) : undefined
      }
      bodyClassName="space-y-3"
    >
      {entries.length === 0 ? (
        <p className="text-muted-foreground text-xs">{t('notif.empty', 'V protokolu o tomhle monitoru nic není.')}</p>
      ) : (
        <ul className="flex flex-col">
          {entries.map((e) => {
            const d = deliveryOf(e);
            return (
              <li
                key={e.id}
                className="border-border flex flex-wrap items-center gap-x-3 gap-y-1 border-b py-2 text-xs last:border-0"
              >
                <span className="text-muted-foreground figure w-36 shrink-0 text-2xs">
                  {new Date(e.atIso).toLocaleString(locale)}
                </span>
                {/* The colour repeats the result; the words are in the pill's label. */}
                <Pill
                  tone={DELIVERY_TONE[d]}
                  size="sm"
                  srLabel={`${channelLabel(e.channel, t)}: ${deliveryLabel(d, t)}`}
                >
                  {channelLabel(e.channel, t)}
                </Pill>
                {/* What kind of message it was. Alerts are no longer the only
                  thing logged, so "down" alone stopped being the whole story;
                  a row written before the kind existed simply has none. */}
                {e.kind && (
                  <span className="text-muted-foreground shrink-0 text-2xs">
                    {kindLabel(e.kind, t, e.alertTone, e.status)}
                  </span>
                )}
                <span className="min-w-0 flex-1 truncate">
                  {e.status}
                  {e.recipient ? <span className="text-muted-foreground font-mono"> · {recipientText(e)}</span> : null}
                </span>
                {(e.monitors?.length ?? 0) > 1 && (
                  <span className="text-muted-foreground text-2xs">
                    {t(
                      'notif.grouped',
                      { n: e.monitors!.length },
                      `společná zpráva o ${e.monitors!.length} monitorech`
                    )}
                  </span>
                )}
                {d === 'failed' && (
                  <span className="text-down text-2xs">
                    {e.error ?? t('notif.not_delivered', 'kanál zprávu nepřijal')}
                  </span>
                )}
                {/* A 2xx from CallMeBot or a mail() hand-off used to show green here
                  while nothing arrived. Unconfirmed says so, and why. */}
                {d === 'unknown' && (
                  <span className="text-warning text-2xs">
                    {deliveryLabel(d, t)}
                    {e.error ? `: ${e.error}` : ''}
                  </span>
                )}
              </li>
            );
          })}
        </ul>
      )}
    </Panel>
  );
}
