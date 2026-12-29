import * as React from 'react';
import type { ApiMonitor } from '@/api/app-api';
import { useNow } from '@/components/charts/use-chart-theme';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/states';
import { useLanguage } from '@/context/language-context';
import { announcementLeft } from '@/lib/announcements';
import { fieldStamp } from '@/lib/local-stamp';
import { beganTogether, maintenanceState } from '@/lib/maintenance';
import { servicesTitle } from '@/lib/monitor-server';
import { monitorTypeLabel } from '@/lib/monitor-type';
import { lastsText, serverStamp, stampText, windowText } from '@/lib/public-time';

/** The monitor whose maintenance it is. Its services come beside it. */
export type MaintainedMonitor = Pick<ApiMonitor, 'id' | 'type'> &
  Partial<Pick<ApiMonitor, 'isPublic' | 'maintenance' | 'maintenanceStart'>>;

export interface NewMaintenance {
  description: string;
  /** Null when it lasts until somebody ends it. */
  endsAt: Date | null;
  /** The services that go into it too. */
  services: number[];
}

/** The ends offered with one click, in hours. */
const HOURS = [1, 2, 4];

/** The frame of both questions. A refused request leaves the window open with what was filled in. */
function MaintenanceForm({
  title,
  text,
  action,
  ready = true,
  onSubmit,
  onClose,
  children,
}: {
  title: string;
  text: string;
  action: string;
  ready?: boolean;
  onSubmit: () => Promise<void>;
  onClose: () => void;
  children: React.ReactNode;
}) {
  const { t } = useLanguage();
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await onSubmit();
    } catch (err) {
      setError(err instanceof Error ? err.message : String(err));
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent holdsInput>
        <form onSubmit={(e) => void submit(e)}>
          <DialogHeader className="border-border border-b">
            <DialogTitle>{title}</DialogTitle>
            <DialogDescription>{text}</DialogDescription>
          </DialogHeader>
          <div className="space-y-4 px-5 py-4 text-sm">
            {children}
            {error && <ErrorState size="inline" message={error} />}
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" size="sm" onClick={onClose}>
              {t('common.cancel', 'Zrušit')}
            </Button>
            <Button type="submit" variant="primary" size="sm" className="font-semibold" disabled={busy || !ready}>
              {action}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

/** The services with a box each. `about` says more of one, after its name. */
function ServiceBoxes({
  services,
  picked,
  onPick,
  about,
}: {
  services: readonly ApiMonitor[];
  picked: readonly number[];
  onPick: (picked: number[]) => void;
  about: (service: ApiMonitor) => string;
}) {
  return services.map((service) => (
    <label key={service.id} className="flex min-h-9 cursor-pointer items-center gap-2 max-sm:min-h-11">
      <input
        type="checkbox"
        checked={picked.includes(service.id)}
        onChange={(e) => onPick(e.target.checked ? [...picked, service.id] : picked.filter((id) => id !== service.id))}
        className="shrink-0"
      />
      <span className="min-w-0 break-words">
        {service.name}
        <span className="text-muted-foreground text-xs"> · {about(service)}</span>
      </span>
    </label>
  ));
}

/** "9:00 – 12:00", or "od 9:00, bez konce". */
function useWindowSpan(now: number): (monitor: ApiMonitor) => string {
  const { t, lang } = useLanguage();
  return ({ maintenanceStart, maintenanceEnd }) => {
    const from = serverStamp(maintenanceStart);
    const to = serverStamp(maintenanceEnd);
    if (from && to) return windowText(from, to, now, lang);
    // A window without its start is from years ago, nothing writes one now.
    if (to) return `– ${stampText(to, now, lang)}`;
    const at = from ? stampText(from, now, lang) : '?';
    return t('maint.span_endless', { at }, `od ${at}, bez konce`);
  };
}

/** Starts the maintenance of a monitor, of a server also with what runs on it. */
export function StartMaintenance({
  monitor,
  services,
  onStart,
  onClose,
}: {
  monitor: MaintainedMonitor;
  services: readonly ApiMonitor[];
  onStart: (maintenance: NewMaintenance) => Promise<void>;
  onClose: () => void;
}) {
  const { t, lang } = useLanguage();
  const now = useNow();
  const span = useWindowSpan(now);
  const id = React.useId();
  const [description, setDescription] = React.useState('');
  const [ends, setEnds] = React.useState('');
  // The ones taken out, so a service that comes while the window is open goes along like the others.
  const [left, setLeft] = React.useState<number[]>([]);

  // One with a window of its own keeps it. A paused one is not watched at all.
  const own = services.filter((s) => s.maintenance === true);
  const free = services.filter((s) => s.maintenance !== true && s.status !== 'paused');
  const picked = free.filter((s) => !left.includes(s.id));

  const endsAt = serverStamp(ends);
  const ahead = ends === '' || (endsAt !== null && endsAt.getTime() > now);
  const shownAt = picked.filter((s) => s.isPublic !== false).map((s) => s.name);
  const names = shownAt.join(', ');

  return (
    <MaintenanceForm
      title={t('maint.start', 'Zapnout údržbu')}
      text={t('maint.explain', 'Dokud trvá, výpadky se nehlásí a do dostupnosti se nepočítají.')}
      action={t('maint.start', 'Zapnout údržbu')}
      ready={ahead}
      onSubmit={() => onStart({ description: description.trim(), endsAt, services: picked.map((s) => s.id) })}
      onClose={onClose}
    >
      <div className="space-y-1.5">
        <label htmlFor={`${id}-what`} className="block font-medium">
          {t('maint.prompt', 'Popis údržby (nepovinné)')}
        </label>
        <Input
          id={`${id}-what`}
          value={description}
          onChange={(e) => setDescription(e.target.value)}
          placeholder={t('maint.prompt_example', 'např. Výměna disku')}
          aria-describedby={`${id}-seen`}
        />
        <p id={`${id}-seen`} className="text-muted-foreground text-xs break-words">
          {monitor.isPublic !== false
            ? t('maint.seen', 'Uvidí ho i návštěvníci stavové stránky.')
            : shownAt.length > 0
              ? t('maint.seen_at', { names }, `Návštěvníci stavové stránky ho uvidí u: ${names}`)
              : t('maint.unseen', 'Na stavové stránce vidět nebude.')}
        </p>
      </div>

      <div className="space-y-1.5">
        <label htmlFor={`${id}-ends`} className="block font-medium">
          {t('maint.ends', 'Konec (nepovinné)')}
        </label>
        <div className="flex flex-wrap items-center gap-2">
          <Input
            id={`${id}-ends`}
            type="datetime-local"
            value={ends}
            onChange={(e) => setEnds(e.target.value)}
            aria-describedby={`${id}-lasts`}
            className="w-auto"
          />
          {HOURS.map((n) => (
            <Button
              key={n}
              type="button"
              size="sm"
              variant="outline"
              onClick={() => setEnds(fieldStamp(new Date(now + n * 3_600_000)))}
            >
              {t('maint.hours', { n }, `${n} h`)}
            </Button>
          ))}
          {ends !== '' && (
            <Button type="button" size="sm" variant="ghost" onClick={() => setEnds('')}>
              {t('maint.endless', 'Bez konce')}
            </Button>
          )}
        </div>
        <p id={`${id}-lasts`} className="text-muted-foreground text-xs">
          {!ahead
            ? t('announce.ends_past', 'Konec musí být v budoucnosti.')
            : endsAt === null
              ? t('maint.until_ended', 'Trvá, dokud ji neukončíte.')
              : t(
                  'announce.ends_at',
                  { at: stampText(endsAt, now, lang), lasts: lastsText(announcementLeft(endsAt, now), lang) },
                  `Skončí ${stampText(endsAt, now, lang)}, za ${lastsText(announcementLeft(endsAt, now), lang)}`
                )}
        </p>
      </div>

      {free.length + own.length > 0 && (
        <fieldset>
          <legend className="font-medium">{servicesTitle(monitor.type, t)}</legend>
          {free.length > 0 && (
            <>
              <p className="text-muted-foreground mt-1.5 text-xs">
                {t('maint.services_hint', 'Zaškrtnuté budou v údržbě spolu s ním.')}
              </p>
              <ServiceBoxes
                services={free}
                picked={picked.map((s) => s.id)}
                onPick={(ids) => setLeft(free.map((s) => s.id).filter((n) => !ids.includes(n)))}
                about={(s) => monitorTypeLabel(s.type, t)}
              />
            </>
          )}
          {own.map((s) => {
            const about = { name: s.name, span: span(s) };
            return (
              <p key={s.id} className="text-muted-foreground mt-1.5 text-xs break-words">
                {maintenanceState(s, now) === 'scheduled'
                  ? t(
                      'maint.own_planned',
                      about,
                      `${about.name}: údržba je naplánovaná (${about.span}) a zůstane beze změny. Dokud nezačne, výpadky se hlásí.`
                    )
                  : t('maint.own_active', about, `${about.name}: údržbu už má (${about.span}), ta zůstane beze změny.`)}
              </p>
            );
          })}
        </fieldset>
      )}
    </MaintenanceForm>
  );
}

/**
 * Ends the maintenance of a server where services of it have one too. Each is
 * listed with its window, so none stays silent without a word. The ones that
 * began together with the server are ticked.
 */
export function EndMaintenance({
  title,
  monitor,
  services,
  onEnd,
  onClose,
}: {
  title: string;
  monitor: MaintainedMonitor;
  services: readonly ApiMonitor[];
  onEnd: (services: number[]) => Promise<void>;
  onClose: () => void;
}) {
  const { t } = useLanguage();
  const span = useWindowSpan(useNow());
  const [picked, setPicked] = React.useState(() => services.filter((s) => beganTogether(monitor, s)).map((s) => s.id));

  return (
    <MaintenanceForm
      title={title}
      text={t('maint.end_text', 'Údržbu mají i jeho služby. U zaškrtnutých skončí spolu s ním.')}
      action={title}
      onSubmit={() => onEnd(services.map((s) => s.id).filter((id) => picked.includes(id)))}
      onClose={onClose}
    >
      <fieldset>
        <legend className="font-medium">{servicesTitle(monitor.type, t)}</legend>
        <ServiceBoxes services={services} picked={picked} onPick={setPicked} about={span} />
      </fieldset>
    </MaintenanceForm>
  );
}
