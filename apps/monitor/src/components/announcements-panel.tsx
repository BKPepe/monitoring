import * as React from 'react';
import { Megaphone, TriangleAlert } from 'lucide-react';
import { appApi } from '@/api/app-api';
import { useNow } from '@/components/charts/use-chart-theme';
import { FilterPills } from '@/components/filter-pills';
import { useUnsaved } from '@/components/layout/shell-context';
import { Button } from '@/components/ui/button';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/panel';
import { ErrorState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import {
  announcementEnd,
  announcementLeft,
  type Announcement,
  type AnnouncementEnd,
  type AnnouncementKind,
} from '@/lib/announcements';
import { confirmed } from '@/lib/ask';
import { fieldStamp } from '@/lib/local-stamp';
import { lastsText, serverStamp, stampText } from '@/lib/public-time';

/** The longest text the server takes (announcement_save). */
const MAX_LENGTH = 500;

// It grows with the text, two lines of a phone hold less than a sentence.
const fieldClass =
  'field-sizing-content min-h-16 bg-secondary/60 border-input hover:border-border-strong focus-visible:border-ring w-full rounded-md border px-3 py-2 text-sm max-sm:text-base';

/** Writes a new announcement, or changes one that runs. */
export function AnnouncementForm({
  editing,
  onSaved,
  onCancel,
}: {
  editing: Announcement | null;
  onSaved: () => void;
  onCancel: () => void;
}) {
  const { t, lang } = useLanguage();
  const [message, setMessage] = React.useState(editing?.message ?? '');
  const [messageEn, setMessageEn] = React.useState(editing?.messageEn ?? '');
  const [kind, setKind] = React.useState<AnnouncementKind>(editing?.kind ?? 'info');
  const now = useNow();
  const [ends, setEnds] = React.useState(() =>
    fieldStamp(serverStamp(editing?.endsAtIso) ?? announcementEnd('day', now))
  );
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const form = JSON.stringify([message, messageEn, kind, ends]);
  const [opened] = React.useState(form);
  useUnsaved(form !== opened);

  const endsAt = serverStamp(ends);
  const ahead = endsAt !== null && endsAt.getTime() > now;

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    if (endsAt === null) return;
    setBusy(true);
    setError(null);
    try {
      await appApi.saveAnnouncement({
        ...(editing && { id: editing.id }),
        message: message.trim(),
        messageEn: messageEn.trim(),
        kind,
        // A moment with its zone: the server may stand in another one.
        endsAt: endsAt.toISOString(),
      });
      onSaved();
    } catch (err) {
      setError(err instanceof Error ? err.message : t('announce.save_failed', 'Oznámení se nepodařilo uložit.'));
    } finally {
      setBusy(false);
    }
  };

  const ENDS: { choice: AnnouncementEnd; label: string }[] = [
    { choice: 'hour', label: t('announce.end_hour', '1 hodina') },
    { choice: 'midnight', label: t('announce.end_midnight', 'Do půlnoci') },
    { choice: 'days3', label: t('announce.end_days3', '3 dny') },
    { choice: 'week', label: t('announce.end_week', 'Týden') },
  ];

  return (
    <Panel
      icon={Megaphone}
      title={editing ? t('announce.edit_title', 'Upravit oznámení') : t('announce.new', 'Nové oznámení')}
    >
      <form onSubmit={(e) => void save(e)} className="space-y-4">
        <p className="text-muted-foreground max-w-[75ch] text-sm">
          {t(
            'announce.explain',
            'Uvidí ho každý nahoře na stavové stránce. Není to incident: nikoho neupozorní, nikdo ho nemusí uzavírat a v historii výpadků nezůstane.'
          )}
        </p>
        <label className="block space-y-1">
          <span className="micro-label">{t('announce.text', 'Text oznámení')}</span>
          <textarea
            value={message}
            onChange={(e) => setMessage(e.target.value)}
            placeholder={t(
              'announce.text_placeholder',
              'např. V neděli od 8:00 stěhujeme server. Web může být chvíli mimo provoz.'
            )}
            maxLength={MAX_LENGTH}
            rows={2}
            required
            // The form opens above the list, which may be a scroll away.
            autoFocus
            className={fieldClass}
          />
        </label>
        <label className="block space-y-1">
          <span className="micro-label">{t('announce.text_en', 'Anglicky (nepovinné)')}</span>
          <textarea
            value={messageEn}
            onChange={(e) => setMessageEn(e.target.value)}
            placeholder={t(
              'announce.text_en_placeholder',
              'Když zůstane prázdné, uvidí i anglická stránka první text.'
            )}
            maxLength={MAX_LENGTH}
            rows={2}
            className={fieldClass}
          />
        </label>
        <div className="space-y-1">
          <p aria-hidden="true" className="micro-label">
            {t('announce.kind', 'Druh')}
          </p>
          <FilterPills
            label={t('announce.kind', 'Druh')}
            value={kind}
            onChange={setKind}
            options={[
              { value: 'info', label: t('public.announce_info', 'Oznámení'), icon: Megaphone },
              { value: 'warning', label: t('public.announce_warning', 'Upozornění'), icon: TriangleAlert },
            ]}
          />
        </div>
        <div className="space-y-1.5">
          <label htmlFor="announcement-ends" className="micro-label">
            {t('announce.ends', 'Kdy samo skončí')}
          </label>
          <div className="flex flex-wrap items-center gap-2">
            <Input
              id="announcement-ends"
              type="datetime-local"
              value={ends}
              onChange={(e) => setEnds(e.target.value)}
              required
              aria-describedby="announcement-ends-hint"
              className="w-auto"
            />
            {ENDS.map(({ choice, label }) => (
              <Button
                key={choice}
                type="button"
                size="sm"
                variant="outline"
                onClick={() => setEnds(fieldStamp(announcementEnd(choice, now)))}
              >
                {label}
              </Button>
            ))}
          </div>
          <p id="announcement-ends-hint" className="text-muted-foreground text-xs">
            {endsAt !== null && ahead
              ? t(
                  'announce.ends_hint',
                  { at: stampText(endsAt, now, lang), lasts: lastsText(announcementLeft(endsAt, now), lang) },
                  `Zmizí ${stampText(endsAt, now, lang)}, za ${lastsText(announcementLeft(endsAt, now), lang)}.`
                )
              : t('announce.ends_past', 'Konec musí být v budoucnosti.')}
          </p>
        </div>

        {error && <ErrorState size="inline" message={error} />}

        <div className="flex items-center justify-end gap-2">
          <Button type="button" variant="outline" onClick={onCancel}>
            {t('common.cancel', 'Zrušit')}
          </Button>
          <Button type="submit" variant="primary" disabled={busy || !ahead || message.trim() === ''}>
            {busy
              ? t('common.saving', 'Ukládám…')
              : editing
                ? t('common.save', 'Uložit změny')
                : t('incidents.say_publish', 'Zveřejnit')}
          </Button>
        </div>
      </form>
    </Panel>
  );
}

/** The announcements the visitors read right now. */
export function AnnouncementList({
  items,
  now,
  onEdit,
  onEnded,
}: {
  items: readonly Announcement[];
  now: number;
  /** Left out for who is not an administrator. */
  onEdit?: (a: Announcement) => void;
  onEnded: () => void;
}) {
  const { t, lang } = useLanguage();
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const end = async (a: Announcement) => {
    const text = t('announce.end_confirm', 'Ukončit oznámení? Ze stavové stránky zmizí hned.');
    if (!(await confirmed({ text, action: t('announce.end_now', 'Ukončit teď'), danger: true }))) return;
    setBusy(true);
    setError(null);
    try {
      await appApi.endAnnouncement(a.id);
      onEnded();
    } catch (err) {
      setError(err instanceof Error ? err.message : t('announce.end_failed', 'Oznámení se nepodařilo ukončit.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Panel icon={Megaphone} title={t('announce.running', 'Oznámení na stavové stránce')} count={items.length}>
      {error && <ErrorState size="inline" message={error} />}
      <ul className="divide-y divide-border">
        {items.map((a) => {
          const at = serverStamp(a.endsAtIso);
          return (
            <li key={a.id} className="flex flex-wrap items-start gap-3 py-3 first:pt-0 last:pb-0">
              <IconTile
                icon={a.kind === 'warning' ? TriangleAlert : Megaphone}
                tone={a.kind === 'warning' ? 'warning' : 'info'}
              />
              <div className="min-w-0 flex-1 basis-60 space-y-1">
                <p className="text-sm break-words whitespace-pre-line">{a.message}</p>
                {a.messageEn && (
                  <p className="text-muted-foreground text-sm break-words whitespace-pre-line">{a.messageEn}</p>
                )}
                <p className="text-muted-foreground text-xs">
                  {at &&
                    t(
                      'announce.ends_at',
                      { at: stampText(at, now, lang), lasts: lastsText(announcementLeft(at, now), lang) },
                      `Skončí ${stampText(at, now, lang)}, za ${lastsText(announcementLeft(at, now), lang)}`
                    )}
                  {a.createdBy && ` · ${t('announce.by', { user: a.createdBy }, `napsal účet ${a.createdBy}`)}`}
                </p>
              </div>
              {onEdit && (
                <div className="flex flex-wrap gap-2">
                  <Button size="sm" variant="outline" disabled={busy} onClick={() => onEdit(a)}>
                    {t('common.edit', 'Upravit')}
                  </Button>
                  <Button size="sm" variant="outline" disabled={busy} onClick={() => void end(a)}>
                    {t('announce.end_now', 'Ukončit teď')}
                  </Button>
                </div>
              )}
            </li>
          );
        })}
      </ul>
    </Panel>
  );
}
