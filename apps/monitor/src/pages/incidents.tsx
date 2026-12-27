import * as React from 'react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router';
import {
  Plus,
  CheckCircle2,
  ArrowRight,
  Radio,
  History,
  ListChecks,
  CircleX,
  TriangleAlert,
  Megaphone,
  Siren,
  Hand,
  HelpCircle,
  type LucideIcon,
} from 'lucide-react';
import { PageHeader } from '@/components/layout/page-header';
import { usePageChrome } from '@/components/layout/shell-context';
import { AnnouncementForm, AnnouncementList } from '@/components/announcements-panel';
import { useNow } from '@/components/charts/use-chart-theme';
import { IncidentMessage, NO_WORDS, type IncidentWords } from '@/components/incident-message';
import { Button } from '@/components/ui/button';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { KeyValueList } from '@/components/ui/key-value';
import { Panel } from '@/components/ui/panel';
import { Pill } from '@/components/ui/pill';
import { apiBody, appApi } from '@/api/app-api';
import { useSession } from '@/api/use-session';
import { useLanguage } from '@/context/language-context';
import { runningAnnouncements, type Announcement } from '@/lib/announcements';
import { everyWhileVisible } from '@/lib/every-while-visible';
import { updateStatusLabel, updateText, type IncidentUpdate, type ReadySentence } from '@/lib/incident-updates';
import { formatDuration } from '@/lib/metric-format';
import { LoadingState, ErrorState, EmptyState } from '@/components/ui/states';
import { ongoingIncidentCount } from '@/lib/ongoing-incidents';
import { pluralForm } from '@/lib/plural';
import { locationFreshness, PROBE_STALE_AFTER_MS, type ProbeRegion } from '@/lib/probe-locations';
import { cn } from '@/lib/utils';

/** The window the measurement locations and their success rate cover. */
const REGION_DAYS = 7;

export function IncidentsPage() {
  const { t, lang } = useLanguage();
  const { session } = useSession();
  const isAuthenticated = Boolean(session?.authenticated);
  // Creating, acknowledging and resolving incidents is an admin task. A signed-in
  // user sees the incidents of their own monitors and changes nothing.
  const isAdmin = session?.user?.role === 'admin';
  const [targetMonitors, setTargetMonitors] = useState<any[]>([]);
  // Whether that list is an answer about now. A failed one read as "no state
  // unknown", and the green sentence stood under it.
  const [monitorsState, setMonitorsState] = useState<'loading' | 'ok' | 'stopped' | 'failed'>('loading');
  const [showNewIncidentModal, setShowNewIncidentModal] = useState(false);
  const [incidentTitle, setIncidentTitle] = useState('');
  const [incidentWords, setIncidentWords] = useState<IncidentWords>(NO_WORDS);
  const [affectedScope, setAffectedScope] = useState<string>('all');
  const [manualIncidents, setManualIncidents] = useState<any[] | null>(null);
  const [historyLimit, setHistoryLimit] = useState(5);
  // null = not loaded yet. The lists stay null after a failed first load, so
  // "no outages" can only come from an answer that said so.
  const [dbIncidents, setDbIncidents] = useState<any[] | null>(null);
  const [incidentsError, setIncidentsError] = useState<string | null>(null);
  const [creating, setCreating] = useState(false);
  const [createError, setCreateError] = useState<string | null>(null);
  // What an administrator can say about an incident with one click. Nobody else gets any.
  const [sentences, setSentences] = useState<ReadySentence[]>([]);
  const [announcements, setAnnouncements] = useState<Announcement[]>([]);
  // The open announcement form: a new one, or the running one it changes.
  const [announcing, setAnnouncing] = useState<Announcement | 'new' | null>(null);
  const now = useNow();
  // The expanded incident (timeline + actions) and the drafts written in it.
  const [expandedId, setExpandedId] = useState<number | null>(null);
  const [words, setWords] = useState<IncidentWords>(NO_WORDS);
  const [postmortemText, setPostmortemText] = useState('');
  // Which card it belongs to: "i5" an incident, "m7" the outage of a monitor that has none.
  const [actionError, setActionError] = useState<{ on: string; text: string } | null>(null);
  const [actionBusy, setActionBusy] = useState(false);

  const actionFailed = (on: string, e: unknown) =>
    setActionError({
      on,
      text: e instanceof Error ? e.message : t('incidents.action_failed', 'Akce se nezdařila.'),
    });

  const incidentAction = async (id: number, op: string, extra: Record<string, string> = {}) => {
    setActionBusy(true);
    setActionError(null);
    try {
      const res = await fetch('/status/api.php?action=incident_action', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id, op, ...extra }),
      });
      const data = await apiBody(res);
      if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
      loadIncidents();
      return true;
    } catch (e) {
      actionFailed(`i${id}`, e);
      return false;
    } finally {
      setActionBusy(false);
    }
  };

  // Measurement locations for the section at the bottom (W1-A3). null = not
  // loaded yet; a failure is its own state, never an empty "all fine" list.
  const [regions, setRegions] = useState<ProbeRegion[] | null>(null);
  const [regionsCachedAt, setRegionsCachedAt] = useState<string | null>(null);
  const [regionsError, setRegionsError] = useState(false);
  const [regionsAttempt, setRegionsAttempt] = useState(0);
  // The whole page is read again together, by the header's button and by the clock.
  const [tick, setTick] = useState(0);
  const refresh = useCallback(() => setTick((n) => n + 1), []);

  // The last question wins: an answer asked for before an action, and slower
  // than the one after it, put the incident back as it was.
  const asked = useRef(0);
  const loadIncidents = () => {
    const mine = ++asked.current;
    fetch('/status/api.php?action=incidents', { credentials: 'include' })
      .then((res) => (res.ok ? res.json() : Promise.reject(new Error(`HTTP ${res.status}`))))
      .then((data) => {
        // Both lists or nothing: an answer without them (or one naming an
        // error) is a failure, not "no outages".
        if (
          !data ||
          !Array.isArray(data.incidents) ||
          !Array.isArray(data.manualIncidents) ||
          (typeof data.error === 'string' && data.error !== '')
        ) {
          throw new Error(typeof data?.error === 'string' && data.error ? data.error : 'invalid response');
        }
        if (mine !== asked.current) return;
        setDbIncidents(data.incidents);
        setManualIncidents(data.manualIncidents);
        setSentences(Array.isArray(data.sentences) ? data.sentences : []);
        setAnnouncements(Array.isArray(data.announcements) ? data.announcements : []);
        setIncidentsError(null);
      })
      .catch((e: unknown) => {
        if (mine === asked.current) setIncidentsError(e instanceof Error ? e.message : String(e));
      });
  };

  useEffect(() => {
    let active = true;

    loadIncidents();

    // The monitors fill the "affected service" picker of the new-incident form
    // and decide whether the page may say that all is well.
    appApi
      .getMonitorList()
      .then(({ monitors: rows, collectionStopped }) => {
        if (!active) return;
        if (!Array.isArray(rows)) throw new Error('invalid response');
        setTargetMonitors(
          rows.filter((m: any) => {
            const type = (m.type || '').toLowerCase();
            return type !== 'node' && type !== 'probe';
          })
        );
        setMonitorsState(collectionStopped ? 'stopped' : 'ok');
      })
      .catch(() => {
        if (active) setMonitorsState('failed');
      });

    return () => {
      active = false;
    };
  }, [tick]);

  useEffect(() => {
    let active = true;
    fetch(`/status/api.php?action=regions&days=${REGION_DAYS}`, { credentials: 'include' })
      .then((res) => (res.ok ? res.json() : Promise.reject(new Error(`HTTP ${res.status}`))))
      .then((data) => {
        if (!active) return;
        if (!data || !Array.isArray(data.regions)) throw new Error('invalid response');
        setRegions(data.regions);
        setRegionsError(false);
        setRegionsCachedAt(typeof data.cachedAt === 'string' ? data.cachedAt : null);
      })
      .catch(() => {
        // Not the old list either: it would go on saying which places measure.
        if (!active) return;
        setRegions(null);
        setRegionsError(true);
      });
    return () => {
      active = false;
    };
  }, [regionsAttempt, tick]);

  usePageChrome({ onRefresh: refresh });
  // The menu counts outages every minute, and the page beside it kept its
  // all-clear from when it was opened. An outage that ends takes its card away,
  // so while somebody writes a message on one the page waits for them.
  const writing = words.text !== '' || words.sentence !== null;
  useEffect(() => (writing ? undefined : everyWhileVisible(refresh, 60_000)), [writing, refresh]);

  // A resolved incident does not belong under "Ongoing outages".
  //
  // The card counted only monitors that are down right now in its heading, but
  // listed every incident including closed ones. The result was a header saying
  // "Ongoing outages (0) - all systems healthy" with an outage from last month
  // marked "resolved" underneath it. You could not tell whether something is on
  // fire now or whether you are reading history.
  const incidentsLoaded = dbIncidents !== null && manualIncidents !== null;
  const manualList = manualIncidents ?? [];
  const liveOutages = dbIncidents ?? [];
  const ongoingIncidents = manualList.filter((inc) => inc.status !== 'resolved');
  const resolvedIncidents = manualList.filter((inc) => inc.status === 'resolved');

  // A live outage and the incident the lifecycle opened for it are one story.
  // Listed twice they looked like two outages, the count said 3 for one router
  // (the down monitor, its outage row and its incident), and the notes and
  // actions sat on the second card while the first had only "acknowledge".
  const incidentById = new Map<number, any>(manualList.map((inc) => [inc.id, inc]));
  const linkedIncidentIds = new Set(liveOutages.map((inc) => inc.incidentId).filter((id) => id != null));
  // Monitors that are down at this moment. A resolved incident of one of them is
  // history for the record only - the outage is still running above.
  const downMonitorIds = new Set(liveOutages.map((inc) => inc.monitor_id));
  const standaloneIncidents = ongoingIncidents.filter((inc) => !linkedIncidentIds.has(inc.id));

  // The count in the heading must match what is listed below it.
  const ongoingCount = ongoingIncidentCount(liveOutages, manualList);
  // No outage is not "all OK" while some monitors' state is unknown - a
  // router's service the agent stopped reporting hangs in 'unknown'.
  const unknownCount = targetMonitors.filter((m) => m.status === 'unknown').length;
  // What stands there when nothing is broken. Green only when the monitors
  // answered too, cron runs and every state is known.
  const calm =
    monitorsState === 'failed'
      ? {
          up: false,
          pill: t('dashboard.kpi_unknown', 'Stav nelze zjistit'),
          text: t(
            'incidents.monitors_failed',
            'Žádný výpadek ani otevřený incident. Seznam monitorů se ale nepodařilo načíst, takže jejich stav není známý.'
          ),
        }
      : monitorsState === 'stopped'
        ? {
            up: false,
            pill: t('public.unverified', 'Stav služeb nelze ověřit'),
            text: t('collector.unverified', 'Sběr dat neběží, stav služeb nelze ověřit.'),
          }
        : unknownCount > 0
          ? {
              up: false,
              pill: t('incidents.some_unknown', { n: unknownCount }, `Stav neznámý: ${unknownCount}`),
              text: t(
                'incidents.no_outage_some_unknown',
                { n: unknownCount },
                `Žádný výpadek ani otevřený incident. Stav některých monitorů ale není známý: ${unknownCount}.`
              ),
            }
          : {
              up: true,
              pill: t('status.healthy', 'Všechny služby OK'),
              text: t(
                'incidents.all_ok',
                'Všechny sledované cílové monitory a servery (weby, Minecraft, TeamSpeak, routery) běží v pořádku bez výpadků.'
              ),
            };
  const calmKnown = !incidentsError && monitorsState !== 'loading';
  const activeBadge = {
    one: t('incidents.active_badge_one', { count: ongoingCount }, `${ongoingCount} probíhající`),
    few: t('incidents.active_badge_few', { count: ongoingCount }, `${ongoingCount} probíhající`),
    other: t('incidents.active_badge_other', { count: ongoingCount }, `${ongoingCount} probíhajících`),
  }[pluralForm(lang, ongoingCount)];

  // Resolving an incident closes the RECORD, not the outage. The monitor stays
  // down, its card stays on this page - and because every action hangs off the
  // open incident, the card was left with nothing: no notes, no acknowledge, and
  // an outage the escalation no longer knew about. This opens a record again.
  const openIncidentFor = async (inc: any) => {
    setActionBusy(true);
    setActionError(null);
    try {
      const res = await fetch('/status/api.php?action=create_incident', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        // The server names it and writes its first line. Sent from here, that
        // line was somebody's own words, and the status page said "we work on it".
        body: JSON.stringify({ monitorId: inc.monitor_id, reopen: true }),
      });
      const data = await apiBody(res);
      if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
      loadIncidents();
    } catch (e) {
      actionFailed(`m${inc.monitor_id}`, e);
    } finally {
      setActionBusy(false);
    }
  };

  const toggleIncident = (inc: any) => {
    setExpandedId(expandedId === inc.id ? null : inc.id);
    setWords(NO_WORDS);
    setPostmortemText(inc.postmortem ?? '');
    setActionError(null);
  };

  /** The outage lifecycle names its incidents in Czech ("Výpadek: E-shop"). */
  const titleOf = (inc: any): string =>
    /^Výpadek: /.test(inc.title)
      ? t('incidents.outage_of', { name: inc.title.slice('Výpadek: '.length) }, inc.title)
      : inc.title;

  /** What went wrong with the last button, on the card that button is on. */
  const failure = (on: string) =>
    actionError?.on === on && <ErrorState size="inline" message={actionError.text} className="mt-2" />;

  const renderIncidentDetail = (inc: any) => {
    const open = inc.status !== 'resolved';
    // A server from before this does not say. Then it is safer to say "everyone".
    const onPage = inc.onStatusPage !== false;
    const stillDown = inc.monitorId != null && downMonitorIds.has(inc.monitorId);
    const text = words.text.trim();
    const closes = sentences.find((s) => s.key === words.sentence)?.status === 'resolved';
    const say = async (op: 'note' | 'resolve') => {
      const said: Record<string, string> = {};
      if (words.sentence !== null) said.sentence = words.sentence;
      if (text !== '') said[op === 'note' ? 'message' : 'note'] = text;
      if (await incidentAction(inc.id, op, said)) setWords(NO_WORDS);
    };
    return (
      <div className="mt-3 space-y-3 border-t border-border pt-3">
        {/* Timeline of all steps - automatic and manual alike. */}
        <ol className="space-y-2">
          {(inc.updates ?? []).map((u: IncidentUpdate, i: number) => (
            <li key={i} className="flex items-start gap-2.5 text-xs">
              <span
                aria-hidden="true"
                className={cn(
                  'mt-1.5 size-1.5 shrink-0 rounded-full',
                  u.status === 'resolved' ? 'bg-up' : 'bg-warning'
                )}
              />
              {/* On a phone the words take a line of their own, beside the
                  time and the state they had a third of the screen. */}
              <div className="flex min-w-0 flex-1 flex-wrap items-baseline gap-x-2.5 gap-y-0.5">
                <span className="text-muted-foreground figure shrink-0 text-2xs">{u.at}</span>
                <Pill size="sm" tone={u.status === 'resolved' ? 'up' : 'warning'}>
                  {updateStatusLabel(u.status, t)}
                </Pill>
                <span className="min-w-0 basis-full break-words sm:flex-1 sm:basis-0">{updateText(u, lang)}</span>
              </div>
            </li>
          ))}
        </ol>

        {inc.postmortem && (
          <div className="bg-inset rounded-lg border border-border p-3">
            <p className="micro-label mb-1">{t('incidents.postmortem', 'Postmortem')}</p>
            <p className="text-xs whitespace-pre-wrap">{inc.postmortem}</p>
          </div>
        )}

        {isAdmin && (
          <div className="space-y-2">
            {open && (
              <div className="space-y-2">
                <IncidentMessage
                  sentences={sentences.filter((s) => !s.runs || !stillDown)}
                  value={words}
                  onChange={setWords}
                  onStatusPage={onPage}
                  takesOver={!inc.acknowledgedBy}
                />
                <div className="flex flex-wrap items-center gap-2">
                  {!closes && (
                    <Button
                      size="sm"
                      variant="primary"
                      disabled={actionBusy || text === ''}
                      onClick={() => void say('note')}
                    >
                      {onPage ? t('incidents.say_publish', 'Zveřejnit') : t('incidents.say_save', 'Uložit zprávu')}
                    </Button>
                  )}
                  {/* A ready sentence decides the state. "We are working on a fix"
                      and closed at once would be a contradiction on the page. */}
                  {(closes || words.sentence === null) && (
                    <Button
                      size="sm"
                      disabled={actionBusy}
                      onClick={() => void say('resolve')}
                      className="bg-up text-up-foreground hover:bg-up/90"
                    >
                      {text === ''
                        ? t('incidents.resolve_btn', 'Uzavřít incident')
                        : onPage
                          ? t('incidents.say_publish_close', 'Zveřejnit a uzavřít incident')
                          : t('incidents.say_save_close', 'Uložit a uzavřít incident')}
                    </Button>
                  )}
                </div>
              </div>
            )}

            {/* What happened and why is known after the end. During an outage it
                was a second empty field under the message for the visitors. */}
            {(!open || inc.postmortem) && (
              <div className="flex flex-col gap-1.5">
                <textarea
                  value={postmortemText}
                  onChange={(e) => setPostmortemText(e.target.value)}
                  placeholder={t(
                    'incidents.postmortem_placeholder',
                    'Postmortem: co se stalo, proč, a co uděláme jinak…'
                  )}
                  aria-label={t('incidents.postmortem', 'Postmortem')}
                  rows={3}
                  className="bg-secondary/60 border-input hover:border-border-strong focus-visible:border-ring w-full rounded-md border px-3 py-2 text-xs max-sm:text-base"
                />
                <Button
                  size="sm"
                  variant="outline"
                  disabled={actionBusy || postmortemText === (inc.postmortem ?? '')}
                  onClick={() => incidentAction(inc.id, 'postmortem', { postmortem: postmortemText })}
                  className="self-end"
                >
                  {t('incidents.postmortem_save', 'Uložit postmortem')}
                </Button>
              </div>
            )}
            {failure(`i${inc.id}`)}
          </div>
        )}
      </div>
    );
  };

  const handleCreateIncident = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!isAdmin || !incidentTitle) return;

    setCreating(true);
    setCreateError(null);
    try {
      const res = await fetch('/status/api.php?action=create_incident', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          title: incidentTitle,
          // Only what was written. The page used to add "reported by hand" and
          // the scope, and the visitors read it as the administrator's words.
          message: incidentWords.text.trim(),
          ...(incidentWords.sentence !== null && { sentence: incidentWords.sentence }),
          impact: 'minor',
          // The incident belongs to the service picked above. Without its id it
          // is global: everyone sees it, the public page included, even when
          // the service is one they may not see.
          ...(affectedScope === 'all' ? {} : { monitorId: Number(affectedScope) }),
        }),
      });
      const data = await apiBody(res);
      if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);

      loadIncidents();
      setIncidentTitle('');
      setIncidentWords(NO_WORDS);
      setAffectedScope('all');
      setShowNewIncidentModal(false);
    } catch (err) {
      setCreateError(err instanceof Error ? err.message : t('incidents.save_error', 'Incident se nepodařilo uložit.'));
    } finally {
      setCreating(false);
    }
  };

  const announced = runningAnnouncements(announcements, now);
  // An incident that closes meanwhile moves the list. The open row stays, a
  // postmortem may be half written in it.
  const shownHistory = resolvedIncidents.filter((inc, i) => i < historyLimit || inc.id === expandedId);
  const olderCount = resolvedIncidents.length - shownHistory.length;

  const takeOver = (id: number) => (
    <Button
      size="sm"
      disabled={actionBusy}
      onClick={() => incidentAction(id, 'ack')}
      className="bg-warning text-warning-foreground hover:bg-warning/90"
    >
      {t('incidents.ack_btn', 'Převzít incident')}
    </Button>
  );

  const detailLabel = isAdmin ? t('incidents.detail_btn', 'Zprávy a akce') : t('incidents.timeline_btn', 'Průběh');

  // Open items nobody took yet: what an on-call person looks for first.
  const unacknowledged =
    liveOutages.filter((inc) => !inc.acknowledgedBy).length +
    standaloneIncidents.filter((inc) => !inc.acknowledgedBy).length;

  return (
    <div className="space-y-6">
      <PageHeader
        title={t('incidents.title', 'Incidenty')}
        subtitle={t('incidents.subtitle', 'Co je rozbité teď, co bylo a odkud se měří.')}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            {/* The check results live in one place now (W2-6); this page keeps
                its own job - what is broken, what was, and a new incident. */}
            <Button variant="outline" asChild className="gap-2">
              <Link to="/incidents/checks">
                <ListChecks aria-hidden="true" /> {t('incidents.check_log', 'Protokol kontrol')}
              </Link>
            </Button>
            {isAdmin && (
              <>
                <Button variant="outline" onClick={() => setAnnouncing('new')} className="gap-2">
                  <Megaphone aria-hidden="true" /> {t('announce.new', 'Nové oznámení')}
                </Button>
                <Button variant="primary" onClick={() => setShowNewIncidentModal(true)} className="gap-2">
                  <Plus aria-hidden="true" /> {t('incidents.create', 'Nahlásit nový incident')}
                </Button>
              </>
            )}
          </div>
        }
      />

      {!isAuthenticated && (
        <div className="bg-warning/10 border-warning/30 flex flex-wrap items-center justify-between gap-2 rounded-lg border px-4 py-3">
          <p className="text-warning text-xs font-medium">
            {t(
              'incidents.public_notice',
              'Prohlížení incidentů je veřejné. Pro ruční zakládání a úpravu incidentů se přihlaste.'
            )}
          </p>
          <Link to="/setup" className="text-link text-xs font-semibold hover:underline">
            {t('btn.login', 'Přihlásit se')} →
          </Link>
        </div>
      )}

      {showNewIncidentModal && isAdmin && (
        <Panel icon={Siren} title={t('incidents.create', 'Nahlásit nový incident')}>
          <form onSubmit={handleCreateIncident} className="space-y-4">
            <div className="grid gap-4 md:grid-cols-2">
              <label className="block space-y-1">
                <span className="micro-label">{t('incidents.name_label', 'Název incidentu')}</span>
                <Input
                  type="text"
                  placeholder={t('incidents.name_placeholder', 'např. Výpadek hostingu')}
                  value={incidentTitle}
                  onChange={(e) => setIncidentTitle(e.target.value)}
                  required
                />
              </label>

              <label className="block space-y-1">
                <span className="micro-label">{t('incidents.scope_label', 'Zasažená služba / rozsah')}</span>
                <select
                  value={affectedScope}
                  onChange={(e) => setAffectedScope(e.target.value)}
                  className="bg-secondary/60 border-input hover:border-border-strong focus-visible:border-ring h-9 w-full cursor-pointer rounded-md border px-3 text-sm max-sm:h-11 max-sm:text-base"
                >
                  <option value="all">{t('incidents.scope_all_option', 'Všechny služby (Globální výpadek)')}</option>
                  {targetMonitors.map((m) => (
                    <option key={m.id} value={m.id}>
                      {m.name} ({m.type} - {m.target})
                    </option>
                  ))}
                </select>
              </label>
            </div>

            {/* A new incident does not begin with "the service is running". */}
            <IncidentMessage
              sentences={sentences.filter((s) => !s.runs)}
              value={incidentWords}
              onChange={setIncidentWords}
              onStatusPage={
                affectedScope === 'all' ||
                targetMonitors.find((m) => String(m.id) === affectedScope)?.isPublic !== false
              }
              takesOver
            />

            {createError && <ErrorState size="inline" message={createError} />}

            <div className="flex items-center justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setShowNewIncidentModal(false)}>
                {t('common.cancel', 'Zrušit')}
              </Button>
              <Button type="submit" variant="primary" disabled={creating}>
                {creating ? t('common.saving', 'Ukládám…') : t('incidents.save_btn', 'Uložit incident')}
              </Button>
            </div>
          </form>
        </Panel>
      )}

      {announcing !== null && isAdmin && (
        <AnnouncementForm
          key={announcing === 'new' ? 'new' : announcing.id}
          editing={announcing === 'new' ? null : announcing}
          onSaved={() => {
            setAnnouncing(null);
            loadIncidents();
          }}
          onCancel={() => setAnnouncing(null)}
        />
      )}

      {/* First, as on the status page: it is there until its end, and whoever
          comes here should know what the visitors are being told. */}
      {announced.length > 0 && (
        <AnnouncementList
          items={announced}
          now={now}
          onEdit={isAdmin ? setAnnouncing : undefined}
          onEnded={loadIncidents}
        />
      )}

      {!incidentsLoaded ? (
        incidentsError ? (
          <ErrorState
            message={t('incidents.load_failed', 'Incidenty se nepodařilo načíst. Stav výpadků teď není známý.')}
            onRetry={loadIncidents}
          />
        ) : (
          <LoadingState label={t('incidents.loading', 'Načítám stav incidentů...')} />
        )
      ) : (
        <div className="space-y-6">
          {/* A failed refresh keeps the last answer on screen, but says so and
              withholds the all-clear below: it may be out of date. */}
          {incidentsError && (
            <ErrorState
              tone="warning"
              message={t('incidents.refresh_failed', 'Incidenty se nepodařilo obnovit. Níže je poslední načtený stav.')}
              onRetry={loadIncidents}
            />
          )}

          {/* The three numbers of the page, counted from the lists below them. */}
          <div className="grid grid-cols-3 gap-2 sm:gap-3">
            <CountTile
              icon={Siren}
              tone={ongoingCount > 0 ? 'down' : 'neutral'}
              count={ongoingCount}
              label={t('incidents.tile_ongoing', 'Probíhá')}
              hint={t('incidents.tile_ongoing_hint', 'výpadky a otevřené incidenty')}
            />
            <CountTile
              icon={Hand}
              tone={unacknowledged > 0 ? 'warning' : 'neutral'}
              count={unacknowledged}
              label={t('incidents.tile_unacked', 'Nepřevzato')}
              hint={t('incidents.tile_unacked_hint', 'nikdo se jich zatím neujal')}
            />
            <CountTile
              icon={History}
              tone="neutral"
              count={resolvedIncidents.length}
              label={t('incidents.tile_resolved', 'Vyřešeno')}
              hint={t('incidents.tile_resolved_hint', 'uzavřené v historii')}
            />
          </div>

          {/* Section 1: what is broken right now - outages and open incidents, one feed. */}
          <section aria-labelledby="incidents-ongoing" className="space-y-3">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
              <h2 id="incidents-ongoing" className="text-base font-semibold tracking-tight">
                {t('incidents.active_outages', 'Probíhající výpadky a incidenty')}{' '}
                <span className="text-muted-foreground figure text-xs font-normal">({ongoingCount})</span>
              </h2>
              {ongoingCount > 0 ? (
                <Pill tone="down" dot>
                  {activeBadge}
                </Pill>
              ) : (
                calmKnown && (
                  <Pill tone={calm.up ? 'up' : 'neutral'} dot>
                    {calm.pill}
                  </Pill>
                )
              )}
            </div>

            {ongoingCount === 0 ? (
              calmKnown && (
                <div
                  className={cn(
                    'bg-card flex items-center gap-3 rounded-lg border-l-2 px-3 py-3',
                    calm.up ? 'border-l-up' : 'border-l-border'
                  )}
                >
                  <IconTile icon={calm.up ? CheckCircle2 : HelpCircle} tone={calm.up ? 'up' : 'neutral'} />
                  <p className="text-sm">{calm.text}</p>
                </div>
              )
            ) : (
              <ul>
                {liveOutages.map((inc, i) => {
                  const linked = inc.incidentId != null ? incidentById.get(inc.incidentId) : undefined;
                  const expanded = linked != null && expandedId === linked.id;
                  const last = i === liveOutages.length - 1 && standaloneIncidents.length === 0;
                  return (
                    <FeedRow
                      key={`o${inc.id}`}
                      icon={inc.severity === 'down' ? CircleX : TriangleAlert}
                      tone={inc.severity === 'down' ? 'down' : 'warning'}
                      last={last}
                      highlight
                    >
                      <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="min-w-0 flex-1 space-y-1">
                          <div className="flex flex-wrap items-center gap-2">
                            <h3 className="text-sm font-semibold">{inc.monitor_name}</h3>
                            <Pill size="sm" tone={inc.severity === 'down' ? 'down' : 'warning'}>
                              {inc.type}
                            </Pill>
                          </div>
                          <p className="text-muted-foreground figure text-2xs">
                            {t('common.target', 'Cíl')}: {inc.target}
                          </p>
                          <p className="text-down text-xs font-medium">
                            {inc.reason ?? t('incidents.reason_unknown', 'Důvod se nezaznamenal.')}
                          </p>
                          <p className="text-muted-foreground figure flex flex-wrap gap-x-3 gap-y-0.5 text-2xs">
                            <span>
                              {t('incidents.outage_start', 'Začátek výpadku')}:{' '}
                              <span className="text-foreground">{inc.started_at}</span>
                            </span>
                            {inc.resolved_at && (
                              <span>
                                {t('incidents.outage_end', 'Konec')}:{' '}
                                <span className="text-foreground">{inc.resolved_at}</span>
                              </span>
                            )}
                            <span>
                              {t('incidents.duration', 'Doba trvání')}:{' '}
                              <span className="text-warning font-semibold">
                                {typeof inc.duration_secs === 'number' ? formatDuration(inc.duration_secs, lang) : '—'}
                              </span>
                            </span>
                          </p>
                          {/* The newest note of the incident this outage opened - the
                              card says what is being done, not only that it is down. */}
                          {linked && !expanded && linked.updates?.length > 0 && (
                            <p className="text-muted-foreground truncate text-xs">
                              {updateText(linked.updates[linked.updates.length - 1], lang)}
                            </p>
                          )}
                          {!linked && (
                            <p className="text-warning text-2xs font-semibold">
                              {t(
                                'incidents.no_open_incident',
                                'K výpadku není otevřený žádný incident, monitor je stále nedostupný.'
                              )}
                            </p>
                          )}
                        </div>
                        <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto sm:shrink-0 sm:flex-col sm:items-end">
                          <Button size="sm" variant="outline" asChild className="gap-1.5">
                            <Link to={`/infrastructure/${inc.monitor_id}`}>
                              {t('incidents.view_outage', 'Detail výpadku')} <ArrowRight aria-hidden="true" />
                            </Link>
                          </Button>
                          {/* Escalation used to happen silently: cron stamps it and
                              nothing showed that the outage had already gone past
                              whoever was meant to pick it up. */}
                          {inc.escalatedAt && (
                            <span className="text-down text-2xs font-semibold">
                              {t(
                                'incidents.escalated_at',
                                { when: new Date(inc.escalatedAt).toLocaleString(lang === 'cs' ? 'cs-CZ' : 'en-GB') },
                                `Eskalováno ${new Date(inc.escalatedAt).toLocaleString('cs-CZ')}`
                              )}
                            </span>
                          )}
                          {inc.acknowledgedBy ? (
                            <span className="text-muted-foreground text-2xs">
                              {t('incidents.ack_by', { user: inc.acknowledgedBy }, `Převzal: ${inc.acknowledgedBy}`)}
                            </span>
                          ) : (
                            isAdmin && inc.incidentId != null && takeOver(inc.incidentId)
                          )}
                          {linked && (
                            <Button
                              size="sm"
                              variant="outline"
                              onClick={() => toggleIncident(linked)}
                              aria-expanded={expanded}
                            >
                              {expanded ? t('incidents.collapse', 'Sbalit') : detailLabel}
                            </Button>
                          )}
                          {!linked && isAdmin && (
                            <Button
                              size="sm"
                              disabled={actionBusy}
                              onClick={() => void openIncidentFor(inc)}
                              className="bg-warning text-warning-foreground hover:bg-warning/90"
                            >
                              {t('incidents.reopen_btn', 'Otevřít incident')}
                            </Button>
                          )}
                        </div>
                      </div>
                      {!expanded && failure(linked ? `i${linked.id}` : `m${inc.monitor_id}`)}
                      {expanded && linked && renderIncidentDetail(linked)}
                    </FeedRow>
                  );
                })}

                {standaloneIncidents.map((inc, i) => {
                  const expanded = expandedId === inc.id;
                  return (
                    <FeedRow
                      key={`i${inc.id}`}
                      icon={Megaphone}
                      tone="warning"
                      last={i === standaloneIncidents.length - 1}
                    >
                      <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="min-w-0 flex-1 space-y-1">
                          <div className="flex flex-wrap items-center gap-2">
                            <h3 className="text-sm font-semibold">{titleOf(inc)}</h3>
                            {inc.monitorId == null && (
                              <Pill size="sm" tone="warning">
                                {t('incidents.manual_badge', 'Ručně nahlášeno')}
                              </Pill>
                            )}
                            <Pill size="sm" tone="warning">
                              {updateStatusLabel(inc.status, t)}
                            </Pill>
                            {inc.acknowledgedBy && (
                              <span className="text-muted-foreground text-2xs">
                                {t('incidents.ack_by', { user: inc.acknowledgedBy }, `Převzal: ${inc.acknowledgedBy}`)}
                              </span>
                            )}
                          </div>
                          {!expanded && inc.updates?.length > 0 && (
                            <p className="text-muted-foreground truncate text-xs">
                              {updateText(inc.updates[inc.updates.length - 1], lang)}
                            </p>
                          )}
                          <p className="text-muted-foreground figure flex flex-wrap gap-x-3 gap-y-0.5 text-2xs">
                            <span>
                              {t('incidents.created_label', 'Vytvořeno')}:{' '}
                              <span className="text-foreground">{inc.createdAt}</span>
                            </span>
                            {inc.resolvedAt && (
                              <span>
                                {t('incidents.resolved_label', 'Vyřešeno')}:{' '}
                                <span className="text-foreground">{inc.resolvedAt}</span>
                              </span>
                            )}
                            <span>
                              {t('incidents.duration', 'Doba trvání')}:{' '}
                              <span className="text-warning font-semibold">
                                {typeof inc.durationSecs === 'number' ? formatDuration(inc.durationSecs, lang) : '—'}
                              </span>
                            </span>
                          </p>
                        </div>
                        <div className="flex flex-wrap items-center gap-2 sm:shrink-0 sm:flex-col sm:items-end">
                          {isAdmin && !inc.acknowledgedBy && takeOver(inc.id)}
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={() => toggleIncident(inc)}
                            aria-expanded={expanded}
                          >
                            {expanded ? t('incidents.collapse', 'Sbalit') : detailLabel}
                          </Button>
                        </div>
                      </div>

                      {expanded ? renderIncidentDetail(inc) : failure(`i${inc.id}`)}
                    </FeedRow>
                  );
                })}
              </ul>
            )}
          </section>

          {/* Section 1b: outage history - resolved incidents, kept apart from
              the ongoing ones so the heading and the list can never disagree. */}
          {resolvedIncidents.length > 0 && (
            <section aria-labelledby="incidents-history" className="space-y-3">
              <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <h2 id="incidents-history" className="text-base font-semibold tracking-tight">
                  {t('incidents.history_title', 'Historie výpadků')}{' '}
                  <span className="text-muted-foreground figure text-xs font-normal">({resolvedIncidents.length})</span>
                </h2>
                <Pill tone="up">{t('incidents.history_badge', 'Vyřešeno')}</Pill>
              </div>

              <ul>
                {shownHistory.map((inc, i, shown) => {
                  const stillDown = inc.monitorId != null && downMonitorIds.has(inc.monitorId);
                  const expanded = expandedId === inc.id;
                  return (
                    <FeedRow
                      key={inc.id}
                      icon={stillDown ? CircleX : CheckCircle2}
                      tone={stillDown ? 'down' : 'up'}
                      last={i === shown.length - 1}
                    >
                      <div className="flex flex-wrap items-start justify-between gap-x-3 gap-y-2">
                        <div className="min-w-0 flex-1">
                          <div className="flex flex-wrap items-center gap-2">
                            <h3 className="text-sm font-semibold">{titleOf(inc)}</h3>
                            {inc.monitorId == null && (
                              <Pill size="sm" tone="warning">
                                {t('incidents.manual_badge', 'Ručně nahlášeno')}
                              </Pill>
                            )}
                            {stillDown && (
                              <Pill size="sm" tone="down">
                                {t('incidents.still_down_badge', 'Monitor je stále nedostupný')}
                              </Pill>
                            )}
                          </div>
                          <p className="text-muted-foreground figure mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-2xs">
                            <span>
                              {t('incidents.created_label', 'Vytvořeno')}: {inc.createdAt}
                            </span>
                            {inc.resolvedAt && (
                              <span>
                                {t('incidents.resolved_label', 'Vyřešeno')}: {inc.resolvedAt}
                              </span>
                            )}
                            <span className="text-foreground font-semibold">
                              {t('incidents.duration', 'Doba trvání')}:{' '}
                              {typeof inc.durationSecs === 'number' ? formatDuration(inc.durationSecs, lang) : '—'}
                            </span>
                          </p>
                          {inc.postmortem && !expanded && (
                            <p className="text-muted-foreground mt-1 line-clamp-2 text-xs">
                              <span className="font-semibold">{t('incidents.postmortem', 'Postmortem')}:</span>{' '}
                              {inc.postmortem}
                            </p>
                          )}
                        </div>
                        {/* What happened is known after the end, so the summary is
                            written here. Only an open incident could be opened. */}
                        {(isAdmin || inc.updates?.length > 0) && (
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={() => toggleIncident(inc)}
                            aria-expanded={expanded}
                          >
                            {expanded ? t('incidents.collapse', 'Sbalit') : t('incidents.timeline_btn', 'Průběh')}
                          </Button>
                        )}
                      </div>
                      {expanded && renderIncidentDetail(inc)}
                    </FeedRow>
                  );
                })}
              </ul>

              {olderCount > 0 && (
                <Button variant="ghost" size="sm" onClick={() => setHistoryLimit((n) => n + 10)}>
                  {t('incidents.history_more', { count: olderCount }, `Zobrazit dalších ${olderCount}`)}
                </Button>
              )}
            </section>
          )}
        </div>
      )}

      {/* Where the checks come FROM (W1-A3). One row per place from
          monitor_logs.checked_from, not the monitors of type node, and no
          latency where nothing was measured. */}
      <Panel
        icon={Radio}
        title={t('incidents.locations_title', 'Místa měření')}
        hint={t(
          'incidents.locations_hint',
          { days: REGION_DAYS, min: PROBE_STALE_AFTER_MS / 60_000 },
          `Odkud kontroly běží, za posledních ${REGION_DAYS} dní. Místo bez výsledku déle než ${PROBE_STALE_AFTER_MS / 60_000} min (dva intervaly kontrol) je označené jako odmlčené.`
        )}
      >
        {regions === null ? (
          regionsError ? (
            <ErrorState
              message={t('incidents.locations_failed', 'Místa měření se nepodařilo načíst.')}
              onRetry={() => {
                setRegionsError(false);
                setRegionsAttempt((n) => n + 1);
              }}
            />
          ) : (
            <LoadingState size="inline" label={t('incidents.locations_loading', 'Načítám místa měření…')} />
          )
        ) : regions.length === 0 ? (
          <EmptyState
            boxed
            size="inline"
            title={t(
              'incidents.locations_empty',
              { days: REGION_DAYS },
              `Za posledních ${REGION_DAYS} dní nepřišel výsledek z žádného místa měření.`
            )}
          />
        ) : (
          <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {regions.map((r) => {
              const fresh = locationFreshness(r, regionsCachedAt, now);
              return (
                <li key={r.location ?? '—'} className="bg-inset space-y-2 rounded-lg border border-border p-3.5">
                  <div className="flex items-start justify-between gap-2">
                    <p className="min-w-0 truncate text-sm font-semibold" title={r.location ?? undefined}>
                      {r.location ?? t('incidents.location_unnamed', 'Místo neuvedeno')}
                    </p>
                    {fresh.stale !== null && (
                      <Pill size="sm" dot tone={fresh.stale ? 'warning' : 'up'}>
                        {fresh.stale
                          ? t('incidents.location_stale', 'Odmlčelo se')
                          : t('incidents.location_active', 'Měří')}
                      </Pill>
                    )}
                  </div>
                  <KeyValueList
                    dense
                    rows={[
                      {
                        id: 'last',
                        label: t('incidents.location_last', 'Poslední výsledek'),
                        value: fresh.ageMin === null ? null : agoLabel(fresh.ageMin, t),
                      },
                      {
                        id: 'success',
                        label: t('incidents.location_success', 'Úspěšnost'),
                        value: r.successRate == null ? null : `${r.successRate} %`,
                      },
                      {
                        id: 'avg',
                        label: t('incidents.location_avg', 'Průměrná odezva'),
                        value: r.avgResponseMs == null ? null : `${r.avgResponseMs} ms`,
                      },
                    ]}
                  />
                </li>
              );
            })}
          </ul>
        )}
      </Panel>
    </div>
  );
}

/**
 * One item of the incident feed (NetPulse alerts): the icon on the rail, a
 * line down to the next item, and the card with an edge in the state's colour.
 * The words inside say the state; the colour only makes it findable.
 */
function FeedRow({
  icon,
  tone,
  last,
  highlight = false,
  children,
}: {
  icon: LucideIcon;
  tone: 'down' | 'warning' | 'up';
  last: boolean;
  /** Lifted ground: an item that wants attention now. */
  highlight?: boolean;
  children: React.ReactNode;
}) {
  return (
    <li className="flex gap-3">
      <div aria-hidden="true" className="flex w-9 shrink-0 flex-col items-center">
        <IconTile icon={icon} tone={tone} />
        {!last && <span className="bg-border mt-1 w-px flex-1" />}
      </div>
      <div
        data-slot="incident-card"
        className={cn(
          'mb-2 min-w-0 flex-1 rounded-lg border-l-2 px-3 py-2.5',
          tone === 'down' ? 'border-l-down' : tone === 'warning' ? 'border-l-warning' : 'border-l-up',
          highlight ? 'bg-raised' : 'bg-card'
        )}
      >
        {children}
      </div>
    </li>
  );
}

/** One of the three count tiles at the top; a zero keeps a neutral icon. */
function CountTile({
  icon,
  tone,
  count,
  label,
  hint,
}: {
  icon: LucideIcon;
  tone: 'down' | 'warning' | 'neutral';
  count: number;
  label: string;
  hint: string;
}) {
  return (
    <div className="bg-card text-card-foreground shadow-card panel-sheen flex min-w-0 flex-col items-start gap-2 rounded-xl border border-border p-3 sm:flex-row sm:items-center sm:gap-3 sm:p-4">
      <IconTile icon={icon} tone={tone} className="sm:size-11 sm:rounded-xl sm:[&>svg]:size-5" />
      <div className="min-w-0">
        <p className="figure text-2xl leading-none font-semibold">{count}</p>
        <p className="micro-label mt-1.5 break-words">{label}</p>
        <p className="text-muted-foreground mt-0.5 hidden truncate text-2xs sm:block">{hint}</p>
      </div>
    </div>
  );
}

/** "3 min" up to two hours, then hours, then days: minute precision stops meaning anything. */
function agoLabel(
  min: number,
  t: (key: string, params?: Record<string, string | number> | string, fallback?: string) => string
) {
  if (min < 120) return t('incidents.ago_min', { n: min }, `před ${min} min`);
  const h = Math.round(min / 60);
  if (h < 48) return t('incidents.ago_h', { n: h }, `před ${h} h`);
  const d = Math.round(h / 24);
  return t('incidents.ago_d', { n: d }, `před ${d} d`);
}
