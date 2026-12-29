import * as React from 'react';
import { AlertOctagon, CircleHelp, CircleX, Moon, RefreshCw, Search, Send, SlidersHorizontal } from 'lucide-react';
import { appApi } from '@/api/app-api';
import type { Delivery, OutgoingMessage, OutgoingMessagePage } from '@/api/types';
import { useSession } from '@/api/use-session';
import { useLanguage } from '@/context/language-context';
import { PageHeader } from '@/components/layout/page-header';
import { NotificationHealthBanner } from '@/components/notification-health-banner';
import { StatBlock } from '@/components/stat-block';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Panel } from '@/components/ui/panel';
import { usePageChrome } from '@/components/layout/shell-context';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { EmptyState, ErrorState, LoadingState } from '@/components/ui/states';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { channelLabel, deliveryLabel, deliveryOf, kindLabel, methodLabel, recipientText } from '@/lib/outgoing-message';
import { cn } from '@/lib/utils';

/** Badge colour per result. Unconfirmed is amber: nobody knows it arrived, and green would say it did. */
const DELIVERY_BADGE: Record<Delivery, 'up' | 'warning' | 'down' | 'neutral'> = {
  sent: 'up',
  unknown: 'warning',
  failed: 'down',
  skipped: 'neutral',
};

/** One screen of the log. Enough to cover a busy day without a second request. */
const PAGE_SIZE = 50;

/**
 * Failures of the last day among the rows already loaded - a LOWER bound,
 * used only when the server sent no summary. It reads the clock, so it is
 * called when data arrives, never while rendering.
 */
function failuresInLastDay(entries: OutgoingMessage[]): number {
  const dayAgo = Date.now() - 24 * 60 * 60 * 1000;
  return entries.filter((e) => deliveryOf(e) === 'failed' && new Date(e.atIso).getTime() >= dayAgo).length;
}

/**
 * A delivery that failed in the last day, said out loud above the table.
 *
 * `exact` is false when the server sent no summary (an older deploy): the
 * count is then only what this page happens to have loaded, so it is
 * announced as a lower bound instead of a number that could be a lie.
 */
function FailureBanner({ failed, exact }: { failed: number; exact: boolean }) {
  const { t } = useLanguage();
  if (failed <= 0) return null;
  return (
    <div role="alert" className="border-down/50 bg-down/10 space-y-1 rounded-xl border px-4 py-3">
      <div className="flex items-center gap-2">
        <AlertOctagon aria-hidden="true" className="text-down size-5 shrink-0" />
        <h2 className="text-down text-sm font-bold">
          {exact
            ? t(
                'outgoing.banner_title',
                { n: failed },
                `${failed} messages could not be delivered in the last 24 hours`
              )
            : t(
                'outgoing.banner_title_atleast',
                { n: failed },
                `at least ${failed} messages could not be delivered in the last 24 hours`
              )}
        </h2>
      </div>
      <p className="text-muted-foreground text-xs">
        {t(
          'outgoing.banner_desc',
          'Zpráva nedošla ke svému příjemci. Výpadek, o kterém takhle nepřišla výstraha, jste se nemuseli dozvědět vůbec.'
        )}
      </p>
    </div>
  );
}

/** What the quiet hours hold back, and until when. Nothing failed, so it is no alert. */
function HeldNote({ held }: { held: NonNullable<OutgoingMessagePage['held']> }) {
  const { t, lang } = useLanguage();
  const time =
    held.untilIso &&
    new Date(held.untilIso).toLocaleTimeString(lang === 'cs' ? 'cs-CZ' : 'en-GB', {
      hour: 'numeric',
      minute: '2-digit',
    });
  return (
    <div className="border-info/30 bg-info/8 flex gap-2 rounded-xl border px-4 py-3">
      <Moon aria-hidden="true" className="text-info size-5 shrink-0" />
      <div className="min-w-0 space-y-1">
        <h2 className="text-sm font-semibold">
          {t('outgoing.held_title', { n: held.count }, 'Upozornění čekající na konec tichých hodin: {n}')}
        </h2>
        <p className="text-muted-foreground text-xs break-words">
          {held.monitors.map((m) => m.name).join(', ')}
          {' · '}
          {time ? t('outgoing.held_until', { time }, 'do {time}') : t('outgoing.held_next', 'do příštího běhu kontrol')}
        </p>
      </div>
    </div>
  );
}

/** The monitors a message was about: several for a joint one, none for a digest. */
function monitorNames(e: OutgoingMessage): string | null {
  return e.monitors?.length ? e.monitors.map((m) => m.name).join(', ') : e.monitorName;
}

/**
 * Everything the monitoring sent out: what it was, where it went and whether
 * it went at all.
 *
 * It exists because the question "did that e-mail actually go out?" had no
 * answer anywhere - the log was written from a single one of the nine places
 * that send mail, and the only way to see it was a card on one monitor's
 * detail page.
 *
 * Admin only, here and on the server: every row names a recipient, which is
 * personal data. Bodies are never stored, so they cannot be shown.
 */
export function OutgoingMessagesPage() {
  const { t, lang } = useLanguage();
  const { session, loading: sessionLoading, isAdmin } = useSession();

  const [kind, setKind] = React.useState('');
  const [channel, setChannel] = React.useState('');
  const [failedOnly, setFailedOnly] = React.useState(false);
  /** What was typed; it filters only once submitted, so no request per keystroke. */
  const [search, setSearch] = React.useState('');
  const [recipient, setRecipient] = React.useState('');

  const [entries, setEntries] = React.useState<OutgoingMessage[]>([]);
  const [summary, setSummary] = React.useState<OutgoingMessagePage['summary']>(null);
  const [held, setHeld] = React.useState<OutgoingMessagePage['held']>(null);
  const [options, setOptions] = React.useState<{ kinds: string[]; channels: string[] }>({ kinds: [], channels: [] });
  const [cursor, setCursor] = React.useState<number | null>(null);
  const [fallbackFailed, setFallbackFailed] = React.useState(0);
  const [loading, setLoading] = React.useState(true);
  const [loadingMore, setLoadingMore] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  /** An older page that did not come. What is loaded stays on the screen. */
  const [moreError, setMoreError] = React.useState<string | null>(null);
  const [detail, setDetail] = React.useState<OutgoingMessage | null>(null);
  /**
   * Which request the screen belongs to. Flipping two filters quickly can
   * land the answers out of order, and the older one would then overwrite
   * the newer - a table that does not match the filter above it.
   */
  const request = React.useRef(0);

  const load = React.useCallback(async () => {
    if (!isAdmin) return;
    const mine = ++request.current;
    setLoading(true);
    setError(null);
    setMoreError(null);
    try {
      const data = await appApi.getOutgoingMessages({
        kind: kind || undefined,
        channel: channel || undefined,
        failedOnly: failedOnly || undefined,
        q: recipient || undefined,
        limit: PAGE_SIZE,
        summary: true,
      });
      if (mine !== request.current) return;
      setEntries(data.entries ?? []);
      setCursor(data.nextCursor ?? null);
      setSummary(data.summary ?? null);
      setHeld(data.held ?? null);
      setFallbackFailed(failuresInLastDay(data.entries ?? []));
      // The lists are the values present in the WHOLE log, so a filter never
      // removes the option that would undo it.
      if (data.kinds?.length || data.channels?.length) {
        setOptions({ kinds: data.kinds ?? [], channels: data.channels ?? [] });
      }
    } catch (err) {
      if (mine !== request.current) return;
      // A failed read is not proof that nothing was sent - so the table stays
      // away and the failure is what the page shows.
      setError(err instanceof Error ? err.message : String(err));
      setEntries([]);
      setCursor(null);
      setSummary(null);
      setHeld(null);
      setFallbackFailed(0);
    } finally {
      if (mine === request.current) setLoading(false);
    }
  }, [isAdmin, kind, channel, failedOnly, recipient]);

  React.useEffect(() => {
    if (sessionLoading) return;
    void load();
  }, [sessionLoading, load]);

  // The header's refresh reloads the log in place, filters kept.
  usePageChrome({ onRefresh: () => load() });

  const loadMore = async () => {
    if (cursor === null) return;
    const mine = request.current;
    setLoadingMore(true);
    setMoreError(null);
    try {
      const data = await appApi.getOutgoingMessages({
        kind: kind || undefined,
        channel: channel || undefined,
        failedOnly: failedOnly || undefined,
        q: recipient || undefined,
        beforeId: cursor,
        limit: PAGE_SIZE,
      });
      // A filter changed while the older page was on its way: those rows
      // belong to a list nobody is looking at any more.
      if (mine !== request.current) return;
      setEntries((prev) => [...prev, ...(data.entries ?? [])]);
      // The pages are disjoint, so the lower bound only ever grows by what
      // this page brought.
      setFallbackFailed((prev) => prev + failuresInLastDay(data.entries ?? []));
      setCursor(data.nextCursor ?? null);
    } catch (err) {
      if (mine !== request.current) return;
      setMoreError(err instanceof Error ? err.message : String(err));
    } finally {
      setLoadingMore(false);
    }
  };

  if (sessionLoading) {
    return <LoadingState size="page" label={t('outgoing.loading', 'Načítám odchozí zprávy…')} />;
  }

  if (!session?.authenticated || !isAdmin) {
    // The rows name recipients, so this is not a matter of tidiness.
    return (
      <Panel bodyClassName="grid place-items-center gap-2 py-12 text-center">
        <p className="text-lg font-semibold">{t('outgoing.admin_only_title', 'Jen pro administrátora')}</p>
        <p className="text-muted-foreground max-w-md text-sm">
          {t(
            'outgoing.admin_only_desc',
            'Protokol odchozích zpráv obsahuje adresy příjemců, proto je přístupný pouze účtům s rolí administrátor.'
          )}
        </p>
      </Panel>
    );
  }

  const locale = lang === 'cs' ? 'cs-CZ' : 'en-GB';
  const failed24h = summary ? summary.last24h.failed : fallbackFailed;
  const filtered = kind !== '' || channel !== '' || failedOnly || recipient !== '';
  const selectCls =
    'bg-secondary/60 border-input hover:border-border-strong focus-visible:border-ring h-9 rounded-md border px-2 text-xs max-sm:h-11 max-sm:text-base';

  return (
    <div className="space-y-6">
      <PageHeader
        title={t('outgoing.title', 'Odchozí zprávy')}
        subtitle={t(
          'outgoing.subtitle',
          'Co monitoring odeslal, kterým kanálem a jestli to odešlo. Obsah zpráv se neukládá.'
        )}
        actions={
          <Button variant="outline" size="sm" onClick={() => void load()} disabled={loading} className="gap-2">
            <RefreshCw aria-hidden="true" className={loading ? 'animate-spin' : undefined} />
            {t('common.refresh', 'Obnovit')}
          </Button>
        }
      />

      <NotificationHealthBanner />

      <FailureBanner failed={failed24h} exact={summary !== null} />

      {held && <HeldNote held={held} />}

      {/* A dash, not a zero: without a summary from the server nothing was
          measured here, and "0 sent" would be an invented answer. */}
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {/* Sent is what a provider confirmed; unconfirmed has a tile of its own
            instead of hiding among them. An older server sends neither, and
            then the tiles show a dash. */}
        <StatBlock
          variant="card"
          icon={Send}
          label={t('outgoing.stat_24h_sent', 'Odesláno za 24 h')}
          value={summary?.last24h.sent ?? null}
        />
        <StatBlock
          variant="card"
          icon={CircleHelp}
          label={t('outgoing.stat_24h_unknown', 'Nepotvrzeno za 24 h')}
          value={summary?.last24h.unknown ?? null}
          tone={(summary?.last24h.unknown ?? 0) > 0 ? 'warning' : null}
        />
        <StatBlock
          variant="card"
          icon={CircleX}
          label={t('outgoing.stat_24h_failed', 'Neodesláno za 24 h')}
          value={summary ? summary.last24h.failed : null}
          tone={summary && summary.last24h.failed > 0 ? 'down' : null}
        />
        <StatBlock
          variant="card"
          icon={CircleX}
          label={t('outgoing.stat_7d_failed', 'Neodesláno za 7 dní')}
          value={summary ? summary.last7d.failed : null}
          tone={summary && summary.last7d.failed > 0 ? 'down' : null}
        />
      </div>

      <Panel icon={SlidersHorizontal} title={t('outgoing.log_title', 'Protokol')} bodyClassName="space-y-4">
        <div className="flex flex-wrap items-end gap-3">
          <div>
            <label htmlFor="outgoing-kind" className="micro-label mb-1.5 block">
              {t('outgoing.filter_kind', 'Druh zprávy')}
            </label>
            <select id="outgoing-kind" value={kind} onChange={(e) => setKind(e.target.value)} className={selectCls}>
              <option value="">{t('common.all', 'Vše')}</option>
              {options.kinds.map((k) => (
                <option key={k} value={k}>
                  {kindLabel(k, t)}
                </option>
              ))}
            </select>
          </div>

          <div>
            <label htmlFor="outgoing-channel" className="micro-label mb-1.5 block">
              {t('outgoing.filter_channel', 'Kanál')}
            </label>
            <select
              id="outgoing-channel"
              value={channel}
              onChange={(e) => setChannel(e.target.value)}
              className={selectCls}
            >
              <option value="">{t('common.all', 'Vše')}</option>
              {options.channels.map((c) => (
                <option key={c} value={c}>
                  {channelLabel(c, t)}
                </option>
              ))}
            </select>
          </div>

          <Button
            variant={failedOnly ? 'destructive' : 'outline'}
            size="sm"
            aria-pressed={failedOnly}
            onClick={() => setFailedOnly((v) => !v)}
          >
            {t('outgoing.filter_failed_only', 'Jen neodeslané a nepotvrzené')}
          </Button>

          <form
            className="flex items-end gap-2"
            onSubmit={(e) => {
              e.preventDefault();
              setRecipient(search.trim());
            }}
          >
            <div>
              <label htmlFor="outgoing-q" className="micro-label mb-1.5 block">
                {t('outgoing.filter_recipient', 'Příjemce')}
              </label>
              <Input
                id="outgoing-q"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder={t('outgoing.filter_recipient_ph', 'část adresy')}
                className="h-9 w-48 text-xs"
              />
            </div>
            <Button type="submit" variant="secondary" size="sm" className="gap-1.5">
              <Search aria-hidden="true" />
              {t('outgoing.filter_apply', 'Hledat')}
            </Button>
          </form>
        </div>

        {error ? (
          <ErrorState
            message={t('outgoing.load_failed', { err: error }, `The message log could not be loaded: ${error}`)}
            onRetry={() => void load()}
          />
        ) : loading ? (
          <LoadingState label={t('outgoing.loading', 'Načítám odchozí zprávy…')} />
        ) : entries.length === 0 ? (
          <EmptyState
            title={
              filtered
                ? t('outgoing.empty_filtered', 'Tomuto filtru neodpovídá žádná zpráva.')
                : t('outgoing.empty', 'Zatím neodešla žádná zpráva.')
            }
            hint={
              filtered
                ? undefined
                : t('outgoing.empty_hint', 'Záznam vzniká při každém pokusu o odeslání, včetně neúspěšných.')
            }
          />
        ) : (
          <>
            {/* Phone and tablet: one row per message instead of six columns, of
                which a 360 px screen showed three and hid the result. The whole
                row opens the detail, the failure reason stays in it. */}
            <ul className="divide-y divide-border overflow-hidden rounded-lg border border-border xl:hidden">
              {entries.map((e) => {
                const d = deliveryOf(e);
                return (
                  <li key={e.id}>
                    <button
                      type="button"
                      onClick={() => setDetail(e)}
                      className={cn(
                        'focus-visible:ring-ring flex min-h-11 w-full flex-col gap-1 px-3 py-2.5 text-left text-xs focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset',
                        d === 'failed' ? 'bg-down/10' : d === 'unknown' ? 'bg-warning/10' : 'hover:bg-muted/40'
                      )}
                    >
                      <span className="flex items-center gap-2">
                        <span className="min-w-0 truncate text-sm font-medium">
                          {kindLabel(e.kind, t, e.alertTone, e.status)}
                        </span>
                        <Badge variant="neutral">{channelLabel(e.channel, t)}</Badge>
                        <Badge variant={DELIVERY_BADGE[d]} className="ml-auto shrink-0">
                          {deliveryLabel(d, t)}
                        </Badge>
                      </span>
                      {/* The first line says what happened, this one to what. */}
                      {(monitorNames(e) ?? e.subject) && (
                        <span className="truncate">{monitorNames(e) ?? e.subject}</span>
                      )}
                      <span className="text-muted-foreground flex gap-3">
                        <span className="figure min-w-0 truncate">{recipientText(e) ?? '—'}</span>
                        <span className="figure ml-auto shrink-0">{new Date(e.atIso).toLocaleString(locale)}</span>
                      </span>
                      {(d === 'failed' || d === 'unknown') && (
                        <span className={cn(d === 'failed' ? 'text-down' : 'text-warning', 'line-clamp-2')}>
                          <DeliveryReason entry={e} delivery={d} />
                        </span>
                      )}
                    </button>
                  </li>
                );
              })}
            </ul>

            <div className="hidden xl:block">
              <Table dense aria-label={t('outgoing.title', 'Odchozí zprávy')}>
                <TableHeader>
                  <TableRow>
                    <TableHead>{t('outgoing.col_time', 'ČAS')}</TableHead>
                    <TableHead>{t('outgoing.col_kind', 'DRUH')}</TableHead>
                    <TableHead>{t('outgoing.col_channel', 'KANÁL')}</TableHead>
                    <TableHead>{t('outgoing.col_recipient', 'PŘÍJEMCE')}</TableHead>
                    <TableHead>{t('outgoing.col_subject', 'PŘEDMĚT')}</TableHead>
                    <TableHead>{t('outgoing.col_result', 'VÝSLEDEK')}</TableHead>
                    <TableHead />
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {entries.map((e) => {
                    const d = deliveryOf(e);
                    return (
                      // A failed or unconfirmed row is tinted as well as badged: in a
                      // screenful of rows the eye finds the colour first.
                      <TableRow
                        key={e.id}
                        className={d === 'failed' ? 'bg-down/10' : d === 'unknown' ? 'bg-warning/10' : undefined}
                      >
                        <TableCell className="text-muted-foreground figure whitespace-nowrap">
                          {new Date(e.atIso).toLocaleString(locale)}
                        </TableCell>
                        <TableCell className="whitespace-nowrap">
                          {kindLabel(e.kind, t, e.alertTone, e.status)}
                        </TableCell>
                        <TableCell>
                          <Badge variant="neutral">{channelLabel(e.channel, t)}</Badge>
                        </TableCell>
                        <TableCell className="figure max-w-[14rem] truncate">{recipientText(e) ?? '—'}</TableCell>
                        {/* Takes what the other columns leave. With widths of its own
                          and the reason in one more column, the table was wider than
                          a laptop's screen and the button at its end out of sight. */}
                        <TableCell className="w-full max-w-0 min-w-48">
                          <span className={cn('block truncate', e.subject === null && 'text-muted-foreground')}>
                            {e.subject ?? monitorNames(e) ?? '—'}
                          </span>
                          {(d === 'failed' || d === 'unknown') && (
                            <span className={cn('block truncate', d === 'failed' ? 'text-down' : 'text-warning')}>
                              <DeliveryReason entry={e} delivery={d} />
                            </span>
                          )}
                        </TableCell>
                        <TableCell className="whitespace-nowrap">
                          {/* A skipped row is not a delivery: the daily reminder writes one
                          every quiet day so the silence is provable. Painting it green
                          "Odesláno" would claim a message nobody ever received. */}
                          <Badge variant={DELIVERY_BADGE[d]}>{deliveryLabel(d, t)}</Badge>
                        </TableCell>
                        <TableCell className="text-right">
                          <Button variant="ghost" size="sm" onClick={() => setDetail(e)}>
                            {t('outgoing.detail', 'Detail')}
                          </Button>
                        </TableCell>
                      </TableRow>
                    );
                  })}
                </TableBody>
              </Table>
            </div>

            {moreError && (
              <ErrorState
                message={t(
                  'outgoing.more_failed',
                  { err: moreError },
                  `Older messages could not be loaded: ${moreError}`
                )}
              />
            )}
            <div className="flex items-center justify-between gap-3">
              <p className="text-muted-foreground text-2xs">
                {t('outgoing.loaded_count', { n: entries.length }, `${entries.length} messages loaded`)}
              </p>
              {cursor !== null && (
                <Button variant="outline" size="sm" onClick={() => void loadMore()} disabled={loadingMore}>
                  {loadingMore ? t('common.loading', 'Načítám…') : t('outgoing.load_more', 'Načíst starší')}
                </Button>
              )}
            </div>
          </>
        )}
      </Panel>

      {/* The detail exists because the interesting part - the whole error from
          the channel - does not fit in a table cell and must not be cut off. */}
      <Dialog open={detail !== null} onOpenChange={(open) => !open && setDetail(null)}>
        <DialogContent holdsInput={false}>
          <DialogHeader>
            <DialogTitle>{detail ? kindLabel(detail.kind, t, detail.alertTone, detail.status) : ''}</DialogTitle>
          </DialogHeader>
          {detail && (
            <dl className="space-y-2 px-5 pb-5 text-xs">
              <DetailRow label={t('outgoing.col_time', 'ČAS')} value={new Date(detail.atIso).toLocaleString(locale)} />
              <DetailRow label={t('outgoing.col_channel', 'KANÁL')} value={channelLabel(detail.channel, t)} />
              <DetailRow label={t('outgoing.col_recipient', 'PŘÍJEMCE')} value={recipientText(detail)} />
              <DetailRow label={t('outgoing.col_subject', 'PŘEDMĚT')} value={detail.subject} />
              <DetailRow label={t('outgoing.detail_method', 'ZPŮSOB ODESLÁNÍ')} value={methodLabel(detail.method, t)} />
              <DetailRow
                label={
                  detail.monitors?.length
                    ? t('outgoing.detail_monitors', 'MONITORY')
                    : t('outgoing.detail_monitor', 'MONITOR')
                }
                value={monitorNames(detail)}
              />
              <DetailRow label={t('outgoing.detail_status', 'STAV MONITORU')} value={detail.status} />
              <div className="flex gap-2">
                <dt className="text-muted-foreground w-40 shrink-0">{t('outgoing.col_result', 'VÝSLEDEK')}</dt>
                <dd>
                  <Badge variant={DELIVERY_BADGE[deliveryOf(detail)]}>{deliveryLabel(deliveryOf(detail), t)}</Badge>
                </dd>
              </div>
              {(deliveryOf(detail) === 'failed' || deliveryOf(detail) === 'unknown') && (
                <div className="flex gap-2">
                  <dt className="text-muted-foreground w-40 shrink-0">{t('outgoing.detail_reason', 'DŮVOD')}</dt>
                  <dd className={cn(deliveryOf(detail) === 'failed' ? 'text-down' : 'text-warning', 'break-words')}>
                    <DeliveryReason entry={detail} delivery={deliveryOf(detail)} />
                  </dd>
                </div>
              )}
              <DetailRow
                label={t('outgoing.detail_reply', 'ODPOVĚĎ POSKYTOVATELE')}
                value={detail.providerReply ?? null}
              />
              <p className="text-muted-foreground pt-2 text-2xs">
                {t(
                  'outgoing.detail_sent_means',
                  'Odesláno = poskytovatel převzetí potvrdil. Doručení do telefonu či schránky nepotvrzuje.'
                )}
              </p>
              {deliveryOf(detail) !== 'skipped' && detail.deliveryRecorded !== true && (
                <p className="text-muted-foreground text-2xs">
                  {t(
                    'outgoing.detail_legacy',
                    'Záznam je starší než ukládání odpovědi poskytovatele: výsledek je odvozený z toho, zda kanál zprávu odmítl, a ze způsobu odeslání. Slova poskytovatele se u něj neuložila.'
                  )}
                </p>
              )}
              <p className="text-muted-foreground text-2xs">
                {t('outgoing.detail_no_body', 'Obsah zprávy se neukládá, protokol drží jen předmět a výsledek.')}
              </p>
            </dl>
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}

/** Why a row failed or is unconfirmed; a row with no recorded reason still says which of the two it is. */
function DeliveryReason({ entry, delivery }: { entry: OutgoingMessage; delivery: Delivery }) {
  const { t } = useLanguage();
  if (entry.error) return <>{entry.error}</>;
  return (
    <>
      {delivery === 'failed'
        ? t('outgoing.no_error_text', 'kanál zprávu nepřijal')
        : t('outgoing.no_reason_unknown', 'nikdo převzetí nepotvrdil')}
    </>
  );
}

/** One line of the detail. A value nobody recorded is a dash, never a blank. */
function DetailRow({ label, value }: { label: string; value: string | null }) {
  return (
    <div className="flex gap-2">
      <dt className="text-muted-foreground w-40 shrink-0">{label}</dt>
      <dd className="min-w-0 break-words">{value ?? '—'}</dd>
    </div>
  );
}
