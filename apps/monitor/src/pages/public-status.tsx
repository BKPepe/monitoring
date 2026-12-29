import * as React from 'react';
import { Link, useSearchParams } from 'react-router';
import { Check, CircleDashed, CircleHelp, CloudOff, Inbox, TriangleAlert, Wrench, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { usePublicStatus } from '@/api/use-asset-charts';
import {
  PUBLIC_ROW,
  PublicMonitorCard,
  type PublicMonitor,
  type UptimeWindows,
} from '@/components/public/monitor-card';
import { PublicHeader, PublicThemeLink } from '@/components/public/public-header';
import { PublicHealthScore } from '@/components/public/public-health';
import {
  endedAt,
  incidentHandled,
  incidentName,
  NowList,
  PastOutages,
  saysMore,
  startedAt,
  type NowRow,
  type PublicIncident as Incident,
} from '@/components/public/incident-list';
import { Announcements } from '@/components/public/announcements';
import { Fold } from '@/components/public/fold';
import { ProbeLocations, type ProbeRegion as Region } from '@/components/public/probe-locations';
import { SubscribePanel } from '@/components/public/subscribe-panel';
import { Panel } from '@/components/ui/panel';
import { RangePills } from '@/components/charts/range-pills';
import { FreshnessPill } from '@/components/freshness-pill';
import { CollapsedTimeline } from '@/components/timeline';
import type { TimelineEvent } from '@/data/model';
import { collapseRuns } from '@/lib/timeline-collapse';
import { UptimeStripLegend, type UptimeDay } from '@/components/public/uptime-strip';
import { useLanguage } from '@/context/language-context';
import { versionCommitUrl } from '@/lib/version';
import { cn, formatPercentValue } from '@/lib/utils';
import { LoadingState, ErrorState } from '@/components/ui/states';
import { pluralForm } from '@/lib/plural';
import { runningAnnouncements, type Announcement } from '@/lib/announcements';
import { publicDocTitle, syncPublicCanonical } from '@/lib/public-head';
import { parsePublicHealth, type PublicHealth } from '@/lib/public-health';
import {
  byOutage,
  outageDurationText,
  outageEpisode,
  outageResolutions,
  type MonitorOutageFacts,
} from '@/lib/public-events';
import { agoText, serverStamp, stampText, windowText } from '@/lib/public-time';
import { ownCategory } from '@/lib/monitor-type';
import { monitorStatusKey, statusLabel, type StatusKey } from '@/lib/status';
import { applyAccent } from '@/lib/accent-color';
import '@/components/public/public.css';

interface PublicEvent extends MonitorOutageFacts {
  time: string;
  /** The same moment machine-readable: a collapsed run's span and the gap that ends it. */
  timeIso?: string | null;
  monitorName: string;
  rawStatus: string;
  errorMsg: string | null;
  location: string | null;
  type: string | null;
  responseTime: number | null;
}

// 44 px lines on a phone: the links stand side by side, one finger apart.
const footerLinkCls = 'hover:text-foreground inline-flex items-center transition-colors max-sm:min-h-11';

/** The periods the day strips can show; 30 is the light default, 90 is asked for. */
const HISTORY_RANGES = ['30d', '90d'] as const;
type HistoryRange = (typeof HISTORY_RANGES)[number];

/**
 * The public status page - what a visitor without an account sees.
 *
 * Replaces the legacy index.php, which server-rendered the whole thing into
 * 1116 kB of HTML: 224 kB of that was 3195 inline style attributes, and the
 * incident table shipped all 200 rows even though JavaScript then paginated
 * them. The same information as JSON is 36 kB, and the styling arrives once as
 * a cached stylesheet instead of being repeated on every element.
 *
 * Deliberately readable without logging in - the API strips network identity
 * (addresses, SSIDs, hostnames) from anonymous responses, so what arrives here
 * is already safe to show.
 */
/** The order of what is wrong right now; anything else has no line under the verdict. */
const NOW_RANK: Partial<Record<StatusKey, number>> = { down: 0, warning: 1, unknown_stale: 2, maintenance: 3 };
/** After this many lines the services nobody wrote about are left to the list below. */
const NOW_ROWS = 5;

/** The mark of the verdict: the one filled shape of the page, in the colour of the present state. */
type VerdictTone = 'up' | 'down' | 'warning' | 'info' | 'neutral';
const VERDICT_MARK: Record<VerdictTone, string> = {
  up: 'bg-up text-background',
  down: 'bg-(--fill-down) text-background',
  warning: 'bg-warning text-background',
  info: 'bg-info text-background',
  neutral: 'text-muted-foreground',
};

/** How often the page re-fetches everything it shows. The header says so. */
const REFRESH_MS = 60_000;

export function PublicStatusPage() {
  const { t, lang, setLang } = useLanguage();
  const [params] = useSearchParams();
  // A status page left open on a wall monitor has to stay true without F5.
  const { data: status, error, reload: reloadStatus } = usePublicStatus(REFRESH_MS, 'public');

  // ?lang=en in the URL wins over the stored preference - existing links to
  // the legacy page carry it and they have to keep meaning the same thing.
  const urlLang = params.get('lang');
  React.useEffect(() => {
    if (urlLang === 'en' || urlLang === 'cs') setLang(urlLang);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [urlLang]);

  // Auto-refresh for everything the page shows, not just the headline stats:
  // the tick re-runs every fetch effect below. Failed refreshes keep the last
  // known data on screen - a blink to an empty page would claim an outage of
  // the STATUS PAGE as an outage of the services.
  const [refreshTick, setRefreshTick] = React.useState(0);
  // "Now" for comparing maintenance windows lives in state - Date.now() right
  // in render is impure (and the lint rightly refuses it); minute granularity
  // is plenty here, maintenance windows are not announced to the second.
  const [nowTs, setNowTs] = React.useState(() => Date.now());
  React.useEffect(() => {
    const id = window.setInterval(() => {
      setRefreshTick((n) => n + 1);
      setNowTs(Date.now());
    }, REFRESH_MS);
    return () => window.clearInterval(id);
  }, []);

  // Custom status page (?page=slug): narrows the monitor list and swaps the
  // title. A hidden page 404s for anonymous visitors exactly like a
  // nonexistent slug - that behaviour lives on the server, not here.
  const pageSlug = params.get('page');
  const [pageMeta, setPageMeta] = React.useState<{
    title: string;
    monitorIds: number[];
    displayOptions: {
      showRegions: boolean;
      showEvents: boolean;
      showIncidents: boolean;
      showUptime: boolean;
      detailLevel: 'full' | 'status';
    };
  } | null>(null);
  // The server said there is no such public page (404).
  const [pageMissing, setPageMissing] = React.useState(false);
  // The latest status_page request failed some other way: why is not known,
  // so nothing on the page may say "not found".
  const [pageFailed, setPageFailed] = React.useState(false);
  // The indexed head (public.html) is about the main page. A custom page is
  // its own canonical address (W1-G4).
  React.useEffect(() => {
    syncPublicCanonical(document, pageSlug);
  }, [pageSlug]);
  // The slug whose page has answered in this tab. A 404 after that is taken
  // as a failed refresh, not as the page being gone: an api.php older than
  // this SPA (the two deploy apart) answered 404 for a failed query too.
  const pageSeenRef = React.useRef<string | null>(null);
  // Asked again on every refresh like the rest of the page: a failed answer
  // is retried a minute later, and an edited selection reaches an open tab.
  React.useEffect(() => {
    if (!pageSlug) {
      setPageMeta(null);
      setPageMissing(false);
      setPageFailed(false);
      return;
    }
    let active = true;
    fetch(`/status/api.php?action=status_page&slug=${encodeURIComponent(pageSlug)}`)
      .then((r) => {
        if (r.status === 404) return null;
        return r.ok ? r.json() : Promise.reject(new Error(String(r.status)));
      })
      .then((d) => {
        if (!active) return;
        // A selection already known stays: one failed refresh does not unknow it.
        if (d === null && pageSeenRef.current === pageSlug) {
          setPageFailed(true);
          return;
        }
        setPageFailed(false);
        setPageMissing(d === null);
        if (d === null) setPageMeta(null);
        else {
          pageSeenRef.current = pageSlug;
          setPageMeta({
            title: d.title ?? '',
            monitorIds: d.monitorIds ?? [],
            // The server always sends the options complete; this is just a
            // safety net for older deployments without the options endpoint.
            displayOptions: d.displayOptions ?? {
              showRegions: true,
              showEvents: true,
              showIncidents: true,
              showUptime: true,
              detailLevel: 'full',
            },
          });
        }
      })
      // Nor does any other failure; why it failed is not known.
      .catch(() => {
        if (active) setPageFailed(true);
      });
    return () => {
      active = false;
    };
  }, [pageSlug, refreshTick]);
  const [monitors, setMonitors] = React.useState<PublicMonitor[] | null>(null);
  // The LATEST monitors request failed. `monitors` may still hold the last
  // known list, but the verdict can no longer vouch for the present.
  const [monitorsError, setMonitorsError] = React.useState(false);
  // When the list last arrived intact - what a failed refresh names as the
  // time of the data still on screen.
  const [okAt, setOkAt] = React.useState<number | null>(null);
  // Whether cron has run lately, from the same answer as the list; null = the
  // answer did not say. The stored states outlive a stopped collector.
  const [collectionFresh, setCollectionFresh] = React.useState<boolean | null>(null);
  // null = the strips' first answer has not come yet; the cards hold their row.
  const [uptime, setUptime] = React.useState<Record<string, UptimeDay[]> | null>(null);
  // The latest strips request failed. The last known strips stay; without
  // any, the page says the history is missing instead of silently dropping it.
  const [uptimeFailed, setUptimeFailed] = React.useState(false);
  // The period of the strips ON SCREEN. It lags the switch while the longer
  // answer is on the way (or when it failed), and the row figures follow it,
  // so a 90-day share never sits beside a 30-day strip.
  const [uptimeDays, setUptimeDays] = React.useState<30 | 90 | null>(null);
  const [incidents, setIncidents] = React.useState<Incident[] | null>(null);
  // What was announced for everybody. An older server does not send any.
  const [announcements, setAnnouncements] = React.useState<Announcement[]>([]);
  // Nothing to show because the request failed is not "no incidents": a visitor
  // who came because of an outage must not read the silence as nothing announced.
  const [incidentsFailed, setIncidentsFailed] = React.useState(false);
  // The first incidents answer (or its failure) is in. The service list waits
  // for it: an ongoing incident pinned above services already on screen
  // pushed the whole list down under the visitor's eyes (layout shift).
  const [incidentsSettled, setIncidentsSettled] = React.useState(false);
  const haveMonitors = monitors !== null;
  // ...but not for ever: an incidents request that hangs (an overloaded
  // database, a proxy timeout - just when visitors come) must not keep the
  // services off the page. After a moment the list comes without it, and the
  // incident, if it arrives, shifts the page as it did before.
  React.useEffect(() => {
    if (incidentsSettled || !haveMonitors) return;
    const id = window.setTimeout(() => setIncidentsSettled(true), 2500);
    return () => window.clearTimeout(id);
  }, [incidentsSettled, haveMonitors]);
  const [regions, setRegions] = React.useState<Region[] | null>(null);
  const [regionsFailed, setRegionsFailed] = React.useState(false);
  const [branding, setBranding] = React.useState<{
    siteTitle: string;
    customLogoUrl: string;
    portalUrl: string;
    customNavLinks: { name: string; url: string }[];
    /** The operator filled in the privacy page, so it can be linked. */
    privacy: boolean;
  } | null>(null);
  // null = the percentages have not come yet. A later failure keeps the last ones.
  const [windowsById, setWindowsById] = React.useState<Record<number, UptimeWindows> | null>(null);
  const [windowsFailed, setWindowsFailed] = React.useState(false);
  /** First day of the 90-day window, for the "data od" line of a younger monitor (W1-B2). */
  const [windowStart90, setWindowStart90] = React.useState<string | null>(null);
  const [events, setEvents] = React.useState<PublicEvent[] | null>(null);
  const [eventsFailed, setEventsFailed] = React.useState(false);
  // The strips' period. 90 days is asked for only when the visitor picks it:
  // three times the rows on every anonymous page load for a view few open.
  const [range, setRange] = React.useState<HistoryRange>('30d');
  const days = range === '90d' ? 90 : 30;
  // The public services score; null = not answered yet (or failed before any answer).
  const [health, setHealth] = React.useState<PublicHealth | null>(null);
  const [healthFailed, setHealthFailed] = React.useState(false);

  React.useEffect(() => {
    let active = true;
    // scope=public: the status of every public monitor, the same for everyone.
    // Without it a signed-in user would see only the monitors assigned to them
    // here too, and host internals would depend on who happens to be looking.
    // A failure keeps `monitors` as it was (null before the first answer) and
    // raises monitorsError. Turning it into [] made "no services, nothing
    // down" out of "the API did not answer", and the verdict said all online.
    fetch('/status/api.php?action=monitors&scope=public')
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then((d) => {
        if (!active) return;
        // An answer without the list (or one naming an error) is not an
        // empty fleet either - older servers sent 200 + [] from a failed query.
        if (!Array.isArray(d.monitors) || (typeof d.error === 'string' && d.error !== '')) {
          setMonitorsError(true);
          return;
        }
        setMonitors(d.monitors);
        setCollectionFresh(typeof d.collectionFresh === 'boolean' ? d.collectionFresh : null);
        setMonitorsError(false);
        setOkAt(Date.now());
      })
      .catch(() => {
        if (active) setMonitorsError(true);
      });
    // Per-monitor availability for 24 h / 7 d / 30 d / 90 d in one request -
    // the 30 d value sits next to the strip (same as the legacy card), the
    // rest fills the expanded detail. null stays null and renders as a dash,
    // never as 100 %.
    fetch('/status/api.php?action=uptime_windows&scope=public')
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then((d) => {
        if (!active) return;
        if (d.windows == null || typeof d.windows !== 'object') throw new Error('no windows');
        setWindowsById(d.windows);
        setWindowStart90(typeof d.windowStart?.d90 === 'string' ? d.windowStart.d90 : null);
        setWindowsFailed(false);
      })
      .catch(() => {
        if (active) setWindowsFailed(true);
      });
    // Branding from the admin settings - the same title and logo the legacy
    // page shows. An empty customLogoUrl means no logo, not a broken image.
    fetch('/status/api.php?action=ui_config')
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then((d) => {
        if (active) applyAccent(d.accentColor);
        if (active)
          setBranding({
            siteTitle: d.siteTitle ?? '',
            customLogoUrl: d.customLogoUrl ?? '',
            portalUrl: d.portalUrl ?? '',
            customNavLinks: Array.isArray(d.customNavLinks) ? d.customNavLinks : [],
            privacy: Boolean(d.privacy),
          });
      })
      .catch(() => {});
    // The real measurement locations - regions, not nodes. The first version
    // labelled the `nodes` list "measurement locations", but nodes are the
    // MONITORED SERVERS; verified against production, the locations live in
    // action=regions (Frankfurt, Cloudflare POPs).
    fetch('/status/api.php?action=regions&days=30&scope=public')
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then((d) => {
        if (!active) return;
        if (!Array.isArray(d.regions)) throw new Error('no regions');
        setRegions(d.regions);
        setRegionsFailed(false);
      })
      // The last known places stay. Without any the page says they are
      // missing: silence would read as "nothing measures the services".
      .catch(() => {
        if (active) setRegionsFailed(true);
      });
    // Incidents arrive as JSON and paginate client-side. The legacy page
    // shipped all 200 rows as styled HTML - a third of its 1.1 MB.
    fetch('/status/api.php?action=incidents&scope=public')
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then((d) => {
        if (!active) return;
        if (!Array.isArray(d.manualIncidents)) throw new Error('no incidents');
        setIncidents(d.manualIncidents);
        setAnnouncements(Array.isArray(d.announcements) ? d.announcements : []);
        setIncidentsFailed(false);
      })
      .catch(() => {
        if (active) setIncidentsFailed(true);
      })
      .finally(() => {
        if (active) setIncidentsSettled(true);
      });
    return () => {
      active = false;
    };
  }, [refreshTick]);

  // Recent events - the "what happened lately" strip the legacy page had. In
  // the page's language, like the day strips below: the server words the
  // reasons. starts=1 gives a long outage its first failed check.
  React.useEffect(() => {
    let active = true;
    fetch(`/status/api.php?action=events&limit=200&starts=1&scope=public&lang=${lang}`)
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then((d) => {
        if (!active) return;
        if (!Array.isArray(d.events)) throw new Error('no events');
        setEvents(d.events);
        setEventsFailed(false);
      })
      .catch(() => {
        if (active) setEventsFailed(true);
      });
    return () => {
      active = false;
    };
  }, [refreshTick, lang]);

  // The day strips - one request for every monitor at once, keyed by id.
  // Its own effect because it follows the language too: the server words
  // each day's sentence, and without ?lang an English visitor who never set
  // the language cookie read those sentences in Czech. A switch to 90 days
  // keeps the 30-day strips on screen until the longer answer lands: back to
  // "pending" would blank every row and shift the page twice.
  React.useEffect(() => {
    let active = true;
    fetch(`/status/api.php?action=daily_uptime&days=${days}&scope=public&lang=${lang}`)
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then((d) => {
        if (!active) return;
        if (d.series && typeof d.series === 'object') {
          setUptime(d.series);
          setUptimeDays(days);
          setUptimeFailed(false);
        } else setUptimeFailed(true);
      })
      .catch(() => {
        if (active) setUptimeFailed(true);
      });
    return () => {
      active = false;
    };
  }, [refreshTick, lang, days]);

  // The public services score (action=health). The whole public set, never a
  // custom page's selection, so a ?page= page does not ask for it at all. A
  // failed refresh keeps the last score and says so; a failed first answer
  // is a failure in the ring's place, never an empty "—" ring.
  React.useEffect(() => {
    if (pageSlug) return;
    let active = true;
    fetch(`/status/api.php?action=health&scope=public&lang=${lang}`)
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then((d) => {
        if (!active) return;
        setHealth(parsePublicHealth(d));
        setHealthFailed(false);
      })
      .catch(() => {
        if (active) setHealthFailed(true);
      });
    return () => {
      active = false;
    };
  }, [refreshTick, lang, pageSlug]);

  // Whether the page's selection is known: the main page has none, a missing
  // page falls back to the whole public set. Until a ?page= answers (or while
  // its answers fail) the fleet is not what the page is about.
  const selectionKnown = !pageSlug || pageMeta !== null || pageMissing;
  const selectionFailed = !selectionKnown && pageFailed;
  // A custom page's selection; null = the whole public set.
  const allowed = React.useMemo(
    () => (pageMeta && pageMeta.monitorIds.length > 0 ? new Set(pageMeta.monitorIds) : null),
    [pageMeta]
  );

  // Grouped by category, in the order the categories first appear - the legacy
  // page did the same, so an existing page keeps its familiar layout.
  const categories = React.useMemo(() => {
    const groups = new Map<string, PublicMonitor[]>();
    for (const m of monitors ?? []) {
      if (allowed && !allowed.has(m.id)) continue;
      const key = ownCategory(m.category) || t('common.other', 'Ostatní');
      groups.set(key, [...(groups.get(key) ?? []), m]);
    }
    return [...groups.entries()];
  }, [monitors, t, allowed]);

  // What the service list shows: the selection, or the whole public set while
  // a ?page= selection is unknown. Its count and the maintenance ahead follow it.
  const listedMonitors = React.useMemo(() => {
    if (!allowed || monitors === null) return monitors;
    return monitors.filter((m) => allowed.has(m.id));
  }, [monitors, allowed]);
  // On a filtered page the verdict and counts must describe the SELECTION,
  // not the whole fleet - "all systems online" about services the page does
  // not even show would be a lie told by an accurate number. A list that has
  // not arrived is not an empty selection: null, so nothing is judged yet.
  // Nor is a selection that has not arrived the whole fleet.
  const visibleMonitors = selectionKnown ? listedMonitors : null;

  const filtered = pageMeta !== null && pageMeta.monitorIds.length > 0;
  const opts = pageMeta?.displayOptions ?? {
    showRegions: true,
    showEvents: true,
    showIncidents: true,
    showUptime: true,
    detailLevel: 'full' as const,
  };
  // The cards hold the strip's row until the first answer; a failed first
  // answer releases it and says so once below the services.
  const stripsPending = opts.showUptime && uptime === null && !uptimeFailed;
  const stripsMissing = opts.showUptime && uptime === null && uptimeFailed;
  // Pagination by ten. The endpoint returns up to 200 recent checks; after
  // filtering to outages and degradations anywhere from zero to dozens may
  // remain - showing all at once would be fine on a calm fleet and a wall
  // after a hectic week.
  const [eventsShown, setEventsShown] = React.useState(10);
  // The incidents of this page: a custom page shows those of its selection
  // plus the ones announced for no one monitor, which concern everybody.
  // Another service's incident under a verdict about the selection made the
  // page contradict itself.
  const showIncidents = opts.showIncidents;
  const scopedIncidents = React.useMemo(
    () =>
      showIncidents
        ? (incidents ?? []).filter((inc) => allowed === null || inc.monitorId == null || allowed.has(inc.monitorId))
        : [],
    [incidents, allowed, showIncidents]
  );
  // "Ongoing" derives from the STATE, not from a missing field. The first
  // version read resolved_at (snake_case) while the API sends resolvedAt - a
  // resolved incident from 8 Aug thus showed as ongoing. Open and resolved
  // split before anything is capped: the API orders by id, so an incident still
  // open behind ten newer resolved ones fell off the page entirely. Only the
  // resolved history is paged.
  const openIncidents = React.useMemo(() => scopedIncidents.filter((i) => i.status !== 'resolved'), [scopedIncidents]);
  // By when they ended: that is what the closed line and every row say first.
  const pastIncidents = React.useMemo(() => {
    const ended = (i: Incident) => endedAt(i)?.getTime() ?? 0;
    return scopedIncidents.filter((i) => i.status === 'resolved').sort((x, y) => ended(y) - ended(x));
  }, [scopedIncidents]);
  // Monitors an open incident on this page speaks for.
  const coveredIds = React.useMemo(
    () => new Set(openIncidents.map((i) => i.monitorId).filter((id): id is number => typeof id === 'number')),
    [openIncidents]
  );

  const handledIds = React.useMemo(
    () => new Set(openIncidents.filter(incidentHandled).map((i) => i.monitorId)),
    [openIncidents]
  );

  const allFailureEvents = React.useMemo(
    () =>
      (events ?? []).filter(
        (e) =>
          (e.isDown || e.rawStatus === 'warning') &&
          // A custom page lists the failures of its own selection only.
          (allowed === null || (e.monitorId != null && allowed.has(e.monitorId))) &&
          // The running outage of a monitor an open incident covers is that
          // incident's story, pinned under the verdict; its failed checks
          // told it a second time, each with its own "Probíhá". Ended
          // outages of the same monitor are other facts and stay.
          !(e.isDown && !e.outageEnd && e.monitorId != null && coveredIds.has(e.monitorId))
      ),
    [events, allowed, coveredIds]
  );
  const timelineEvents = React.useMemo<TimelineEvent[]>(() => {
    // The monitor's status right now, for failures whose end is not recorded.
    // The whole public list, not the page's filtered view: an event names
    // its monitor whichever page shows it.
    const statusById = new Map((monitors ?? []).map((m) => [m.id, m.status]));
    // Over the whole list, not the shown page of it: "Probíhá" belongs to
    // the newest check of a running outage whichever page of ten shows it.
    const resolutions = outageResolutions(allFailureEvents, (id) => statusById.get(id) ?? null);
    return allFailureEvents.map((e, i) => ({
      id: i,
      title: e.monitorName,
      detail:
        (e.errorMsg || (e.isDown ? t('common.outage', 'Výpadek') : t('public.event_warn', 'Zhoršení'))) +
        outageDurationText(e, t),
      at: e.time,
      atIso: e.timeIso ?? null,
      severity: e.isDown ? ('down' as const) : ('warning' as const),
      resolution: resolutions[i],
      // The outage a check belongs to: a collapsed run never crosses it, so
      // two outages of one service days apart stay two rows (V-01).
      episode: outageEpisode(e),
      // Proven running (no recorded end, the monitor down now), on the
      // newest check of the outage only.
      ongoing: resolutions[i] === 'Open',
      location: e.location ?? undefined,
      method: e.type ?? undefined,
      responseMs: typeof e.responseTime === 'number' ? e.responseTime : null,
    }));
  }, [allFailureEvents, monitors, t]);
  // Paged by what the visitor sees: a run of twenty failed checks is one row
  // (C-10), so "show more" never adds ten checks that fold into nothing.
  const eventItems = React.useMemo(() => collapseRuns(byOutage(timelineEvents)), [timelineEvents]);
  const publicTimeline = React.useMemo(
    () => eventItems.slice(0, eventsShown).flatMap((item) => (item.kind === 'run' ? item.events : [item.event])),
    [eventItems, eventsShown]
  );

  // null = not known yet (a ?page= selection included) or the request failed.
  // `?? 0` here once turned "the API did not answer" into "nothing is down".
  const down: number | null =
    filtered || !selectionKnown
      ? visibleMonitors === null
        ? null
        : visibleMonitors.filter((m) => m.status === 'down').length
      : status
        ? status.downMonitors
        : null;
  // Announced maintenance is still unavailability. A verdict of "all systems
  // online" next to a service that is down for maintenance would be false -
  // the visitor gets an amber verdict naming the maintenance instead.
  const inMaintenance = (visibleMonitors ?? []).filter((m) => m.status === 'maintenance').length;
  // The rule of bk_overall_verdict() on the server. Degraded, or in a state
  // nobody knows any more: not an outage, but not "all online" either. What
  // waits for its first data, or a job for its signal, is new and not broken.
  // An agent silent beside a service that answers says nothing about it.
  const states = (visibleMonitors ?? []).map(monitorStatusKey);
  const waiting = states.filter((key) => key === 'unknown_new').length;
  const partial = states.filter((key) => !['up', 'down', 'maintenance', 'unknown_new'].includes(key)).length;
  const online = visibleMonitors === null ? null : visibleMonitors.filter((m) => m.status === 'up').length;
  // The latest answer failed: whatever the last known list says, the page
  // cannot vouch for the present. The fleet summary counts only on the
  // unfiltered page, where the down count comes from it.
  const failed = monitorsError || (!filtered && error !== null);
  // Nothing is checking the stored states (cron stopped, or the server's own
  // verdict is 'unknown'): they are the last known ones, not "online". The
  // flag comes with the list, so a ?page= selection follows the same rule; a
  // list without it vouches for nothing. Until the list arrives only the
  // server's verdict can say so - no answer yet is not "unverified". Where
  // everything waits for data, nothing was measured that could be all right.
  const onlyWaiting = waiting > 0 && waiting === states.length;
  const unverified =
    status?.status === 'unknown' ||
    collectionFresh === false ||
    (collectionFresh === null && monitors !== null) ||
    onlyWaiting;
  // Somebody reported by hand what the checks do not see. "All systems online"
  // right above their words made the page contradict itself. A service that runs
  // again and is only watched ("monitoring") leaves the verdict to the checks.
  const reported = openIncidents.some((i) => i.status === 'investigating' || i.status === 'identified');
  // The order of bk_overall_verdict: down > degraded > unknown > maintenance.
  // A page with no service on it is not "all online" either: a ?page= whose
  // selection is private (or deleted) lists nothing, and nothing is down. A
  // ?page= whose selection failed to arrive vouches for nothing on it.
  const verdict: 'error' | 'loading' | 'down' | 'partial' | 'empty' | 'unverified' | 'maintenance' | 'ok' = failed
    ? 'error'
    : selectionFailed
      ? 'unverified'
      : visibleMonitors === null || down === null
        ? 'loading'
        : down > 0
          ? 'down'
          : partial > 0
            ? 'partial'
            : visibleMonitors.length === 0
              ? 'empty'
              : unverified
                ? 'unverified'
                : inMaintenance > 0
                  ? 'maintenance'
                  : reported
                    ? 'partial'
                    : // Not claimed and taken back a moment later: the services wait for the incidents too.
                      showIncidents && !incidentsSettled
                      ? 'loading'
                      : 'ok';

  // The tab and search-result title: a running outage comes first, so a tab
  // left open says so without being looked at (W1-G4). Only a verdict built
  // from a fresh answer counts - a failed load never claims or denies one.
  const pageName = pageMeta?.title || t('public.title', 'Stav služeb');
  const outageCount = verdict === 'down' && down !== null ? down : 0;
  const outagePrefix =
    outageCount > 0
      ? {
          one: t('public.doc_title_down_one', { count: outageCount }, `(${outageCount}) výpadek`),
          few: t('public.doc_title_down_few', { count: outageCount }, `(${outageCount}) výpadky`),
          other: t('public.doc_title_down_other', { count: outageCount }, `(${outageCount}) výpadků`),
        }[pluralForm(lang, outageCount)] + ' · '
      : '';
  const docTitle = publicDocTitle(document, outagePrefix + pageName, branding?.siteTitle);

  // The count with its noun in the form the count takes, as in the tab title
  // above: one form for every count printed "1 služeb mimo provoz".
  const services = (n: number) =>
    ({
      one: t('public.services_one', { count: n }, `${n} služba`),
      few: t('public.services_few', { count: n }, `${n} služby`),
      other: t('public.services_other', { count: n }, `${n} služeb`),
    })[pluralForm(lang, n)];
  // One service down: the headline names it ("E-shop mimo provoz"), so the
  // visitor learns WHAT is broken without scrolling. The name only when the
  // page's own list holds exactly that one: mid-refresh the fleet count and
  // the list can disagree, and then the count is what is known. "Řešíme"
  // only when somebody took over the incident of every service that is down:
  // an incident opens by itself with every outage, and the page does not
  // promise work nobody has announced.
  const downList = (visibleMonitors ?? []).filter((m) => m.status === 'down');
  const handled = downList.length > 0 && downList.length === down && downList.every((m) => handledIds.has(m.id));
  const downText = (() => {
    if (down === 1 && downList.length === 1) {
      const name = downList[0].name;
      return handled
        ? t('public.down_named_handled', { name }, `${name} mimo provoz\u00a0– řešíme`)
        : t('public.down_named', { name }, `${name} mimo provoz`);
    }
    const counted = t('public.degraded', { services: services(down ?? 0) }, `${services(down ?? 0)} mimo provoz`);
    return handled ? t('public.handled_suffix', { text: counted }, `${counted}\u00a0– řešíme`) : counted;
  })();
  const partialText = t(
    'public.partial_desc',
    { services: services(partial) },
    `${services(partial)} hlásí zhoršení nebo neznámý stav`
  );
  const maintenanceText = t(
    'public.in_maintenance',
    { services: services(inMaintenance) },
    `${services(inMaintenance)} v plánované údržbě`
  );

  // The API sends ISO 8601, right for machines; a visitor reads it in the page
  // language and in their own time zone. An unparseable value is shown as
  // sent rather than as "Invalid Date".
  const lastUpdated = status?.lastUpdated ?? null;
  const updatedDate = lastUpdated ? new Date(lastUpdated) : null;
  const updatedAt =
    lastUpdated && updatedDate && !Number.isNaN(updatedDate.getTime())
      ? updatedDate.toLocaleString(lang === 'cs' ? 'cs-CZ' : 'en-GB', { dateStyle: 'medium', timeStyle: 'short' })
      : lastUpdated;

  // Announced FUTURE maintenance - the window is yet to come, the service still runs.
  const upcoming = (listedMonitors ?? []).filter(
    (m) =>
      m.maintenance === true &&
      m.status !== 'maintenance' &&
      m.maintenanceStart != null &&
      new Date(m.maintenanceStart.replace(' ', 'T')).getTime() > nowTs
  );
  const updatedMs = updatedDate && !Number.isNaN(updatedDate.getTime()) ? updatedDate.getTime() : null;

  // The score describes the whole public set: a custom page, which shows a
  // selection, leaves it out rather than put a number beside services it
  // does not list.
  const showHealth = !pageSlug;
  // Everything that stacks above and in the service list arrives in one
  // paint: the list, the pinned incidents and the maintenance ahead.
  const listReady = monitors !== null && incidentsSettled;
  // The list failed: say so at once, with whatever incidents are known.
  const listFailed = monitors === null && monitorsError;
  // The asked period failed and an older one is still drawn: said, not
  // silently left at the other period under a pressed "90d".
  const rangeMissing = opts.showUptime && uptimeFailed && uptime !== null && uptimeDays !== null && uptimeDays !== days;
  const verdictText =
    verdict === 'error'
      ? t('public.state_unknown', 'Stav se nepodařilo zjistit')
      : verdict === 'loading'
        ? t('public.loading', 'Zjišťuji stav…')
        : verdict === 'down'
          ? downText
          : verdict === 'partial'
            ? t('public.partial', 'Provoz je částečně omezen')
            : verdict === 'empty'
              ? t('public.empty', 'Na této stránce nejsou žádné veřejné služby')
              : verdict === 'unverified'
                ? t('public.unverified', 'Stav služeb nelze ověřit')
                : verdict === 'maintenance'
                  ? maintenanceText
                  : t('public.all_ok', 'Všechny systémy jsou online');
  const verdictLook: { icon: typeof Check; tone: VerdictTone } =
    verdict === 'ok'
      ? { icon: Check, tone: 'up' }
      : verdict === 'down'
        ? { icon: X, tone: 'down' }
        : verdict === 'partial'
          ? { icon: TriangleAlert, tone: 'warning' }
          : verdict === 'unverified'
            ? { icon: CircleHelp, tone: 'neutral' }
            : verdict === 'empty'
              ? { icon: Inbox, tone: 'neutral' }
              : verdict === 'maintenance'
                ? { icon: Wrench, tone: 'info' }
                : verdict === 'error'
                  ? { icon: CloudOff, tone: 'neutral' }
                  : { icon: CircleDashed, tone: 'neutral' };
  // The services that are not all right at this moment, worst first.
  const nowServices: NowRow[] = (visibleMonitors ?? [])
    .map((m) => ({ m, statusKey: monitorStatusKey(m) }))
    .filter(({ statusKey }) => NOW_RANK[statusKey] !== undefined)
    .sort((x, y) => (NOW_RANK[x.statusKey] ?? 9) - (NOW_RANK[y.statusKey] ?? 9))
    .map(({ m, statusKey }) => {
      const incident = openIncidents.find((i) => i.monitorId === m.id) ?? null;
      // A silent agent: the last change is when it was noticed, not the start of the silence.
      const known = statusKey !== 'unknown_stale';
      return {
        key: `m${m.id}`,
        name: m.name,
        statusKey,
        label: statusLabel(statusKey, t),
        // The state follows the announced window by up to one check, the window is what was promised.
        since: known
          ? (serverStamp((statusKey === 'maintenance' && m.maintenanceStart) || m.lastStatusChange) ??
            (incident && startedAt(incident)))
          : null,
        secs: known ? (m.sinceStatusChangeSeconds ?? incident?.durationSecs ?? null) : null,
        until: statusKey === 'maintenance' ? serverStamp(m.maintenanceEnd) : null,
        note: statusKey === 'maintenance' ? m.maintenanceDescription : null,
        incident,
      };
    });
  const incidentRow = (inc: Incident): NowRow => ({
    key: `i${inc.id}`,
    name: incidentName(inc),
    statusKey: 'warning',
    label: null,
    since: startedAt(inc),
    secs: inc.durationSecs,
    incident: inc,
  });
  // What was announced for everybody comes first, because it explains the
  // rest. Last are the open incidents of services that run again.
  const nowRows = [
    ...openIncidents.filter((inc) => inc.monitorId == null).map(incidentRow),
    ...nowServices,
    ...openIncidents
      .filter((inc) => inc.monitorId != null && !nowServices.some((row) => row.incident === inc))
      .map(incidentRow),
  ];
  // A line that says more than the list of services is never cut: with the
  // whole hosting down, the one announcement about it would be the first to go.
  const nowShown = nowRows.filter((row, i) => i < NOW_ROWS || saysMore(row));
  const announced = showIncidents ? runningAnnouncements(announcements, nowTs) : [];
  const VerdictIcon = verdictLook.icon;
  const rssHref = pageSlug ? `/status/rss.php?page=${encodeURIComponent(pageSlug)}` : '/status/rss.php';

  return (
    <div className="public-page bg-background text-foreground min-h-dvh">
      <title>{docTitle}</title>
      {/* A custom page that does not exist (or is not public) must not be
          indexed as an empty status page; it answers 200 like every route. */}
      {pageMissing && <meta name="robots" content="noindex" />}
      <PublicHeader
        siteTitle={branding === null ? null : branding.siteTitle || 'Blood Kings'}
        logoUrl={branding?.customLogoUrl ?? ''}
        portalUrl={branding?.portalUrl ?? ''}
      />

      <main className="mx-auto max-w-6xl space-y-9 px-4 pt-7 pb-10 sm:space-y-12 sm:px-6 sm:pt-12 sm:pb-14">
        {/* An unknown or hidden page is indistinguishable from a missing one -
            the server already made that decision; here it just gets a face.
            Only its 404 says so: a request that failed otherwise names no cause. */}
        {pageMissing && (
          <Panel className="text-center">
            <p className="text-sm font-semibold">{t('public.page_not_found', 'Stránka nenalezena')}</p>
            <p className="text-muted-foreground mt-1 text-xs">
              {t('public.page_not_found_desc', 'Tato stavová stránka neexistuje nebo není veřejná.')}
            </p>
          </Panel>
        )}

        {/* The verdict, in strict precedence: a failed request, then an outage,
            then a partial problem, then states nobody checks any more, then
            maintenance, and only then all online. An unknown state must never
            read as a green light. The page's name is the heading, but the
            answer a visitor came for is the big line under it. */}
        <section aria-labelledby="public-title">
          <h1 id="public-title" className="text-muted-foreground text-base font-medium break-words">
            {pageName}
          </h1>
          <div className="mt-2 flex items-start gap-3.5 sm:gap-5">
            <span
              aria-hidden="true"
              className={cn(
                'mt-0.5 grid size-9 shrink-0 place-items-center rounded-full sm:size-13',
                VERDICT_MARK[verdictLook.tone]
              )}
            >
              {/* An unknown state has no filled mark, only its sign as large as one. */}
              <VerdictIcon
                className={verdictLook.tone === 'neutral' ? 'size-9 sm:size-13' : 'size-5 sm:size-8'}
                strokeWidth={verdictLook.tone === 'neutral' ? 1.75 : 3}
              />
            </span>
            <div className="min-w-0 flex-1 space-y-2.5">
              <p
                className="public-display text-4xl leading-[1.05] font-extrabold break-words sm:text-6xl sm:leading-none"
                role={verdict === 'error' ? 'alert' : undefined}
              >
                {verdictText}
              </p>
              {verdict === 'partial' && partial > 0 && <p className="text-muted-foreground text-base">{partialText}</p>}
              {/* The cause only when the server named it: cron known stale.
                    A missing flag or a bare 'unknown' says no more than that,
                    and a failed ?page= answer only that it failed. */}
              {verdict === 'unverified' && (
                <p className="text-muted-foreground text-base">
                  {selectionFailed
                    ? t(
                        'public.unverified_desc_page',
                        'Výběr služeb této stránky se nepodařilo načíst. Další pokus proběhne za minutu.'
                      )
                    : collectionFresh === false
                      ? t(
                          'public.unverified_desc',
                          'Pravidelné kontroly v poslední době neproběhly. Níže je poslední známý stav.'
                        )
                      : onlyWaiting
                        ? t('public.unverified_desc_waiting', 'Služby na této stránce zatím čekají na data.')
                        : t(
                            'public.unverified_desc_unknown',
                            'Aktuální stav teď nelze ověřit. Níže je poslední známý stav.'
                          )}
                </p>
              )}
              {verdict === 'error' && (
                <p className="text-muted-foreground text-base">
                  {monitors !== null
                    ? t('public.state_unknown_stale', 'Níže je poslední známý stav. Další pokus proběhne za minutu.')
                    : t('public.load_error', 'Data se nepodařilo načíst.')}
                </p>
              )}
              {/* What was announced comes first, it often explains the rest. A
                    failed refresh keeps the last one, but never past its end. */}
              {(listReady || listFailed) && <Announcements items={announced} now={nowTs} />}
              {/* What is happening comes right under the verdict and arrives
                    with the list below it, in one paint. */}
              {(listReady || listFailed) && (
                <NowList
                  rows={nowShown}
                  // Only while the headline really names it: a failed refresh keeps the row and changes the headline.
                  // And only right under it: below an announcement, "it lasts 14 minutes" was said of the announcement.
                  named={
                    verdict === 'down' &&
                    down === 1 &&
                    nowRows[0]?.key === `m${downList[0]?.id}` &&
                    announced.length === 0
                  }
                  now={nowTs}
                />
              )}
              {(listReady || listFailed) && nowRows.length > nowShown.length && (
                <p className="text-muted-foreground text-base">
                  {t(
                    'public.now_more',
                    { n: nowRows.length - nowShown.length },
                    `Další v seznamu níže: ${nowRows.length - nowShown.length}.`
                  )}
                </p>
              )}
              <div className="flex flex-wrap items-center gap-x-3 gap-y-2 pt-1.5">
                {/* How old the verdict is, from the newest check the server holds -
                      a wall display left open must not look live after cron or the
                      API stopped. Cron writes every 1-5 minutes, hence 300 s. An
                      agent report keeps that check recent with cron stopped, so an
                      unverified collection is never live, whichever answer says
                      so first, and neither is a ?page= whose selection failed. */}
                <FreshnessPill
                  at={updatedMs}
                  intervalSecs={300}
                  failed={failed}
                  okAt={okAt}
                  unverified={unverified || selectionFailed}
                />
                {updatedAt && (
                  <p className="text-muted-foreground text-sm">
                    {t('public.auto_refresh', 'obnovuje se každou minutu')}
                    {/* On paper "14 s" says nothing. */}
                    <span className="hidden print:inline">
                      {' · '}
                      {t('public.updated', { at: updatedAt }, `Aktualizováno ${updatedAt}`)}
                    </span>
                  </p>
                )}
                {verdict === 'error' && (
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() => {
                      setRefreshTick((n) => n + 1);
                      reloadStatus();
                    }}
                  >
                    {t('common.retry', 'Zkusit znovu')}
                  </Button>
                )}
              </div>
            </div>
          </div>
        </section>

        {/* Later the last known ones stay, and that has two sides: a new incident is
            missing and one that is over still stands here. When nothing answers,
            the headline has said it. */}
        {showIncidents && incidentsFailed && !(incidents === null ? listFailed : monitorsError) && (
          <ErrorState
            tone="warning"
            message={
              incidents === null
                ? t(
                    'public.incidents_failed',
                    'Incidenty se nepodařilo načíst. Ohlášený incident tu teď nemusí být vidět.'
                  )
                : t('public.incidents_stale', 'Incidenty se nepodařilo obnovit, platí poslední známý stav.')
            }
          />
        )}

        {listReady || listFailed ? (
          <>
            {/* Announced future maintenance: the visitor should learn about a
              planned window ahead of time, not when the service disappears.
              Running maintenance is in the verdict and on the card. It has not
              begun, so it has no colour either. */}
            {upcoming.length > 0 && (
              <section aria-labelledby="public-upcoming" className="space-y-1.5">
                <h2 id="public-upcoming" className="public-display text-xl font-semibold">
                  {t('public.upcoming_maintenance', 'Plánovaná údržba')}
                </h2>
                <ul className="space-y-1.5">
                  {upcoming.map((m) => (
                    <li key={m.id} className="text-sm">
                      <span className="font-semibold">{m.name}</span>{' '}
                      <span className="text-muted-foreground">
                        {maintenanceWindow(m.maintenanceStart, m.maintenanceEnd, nowTs, lang, t)}
                        {m.maintenanceDescription ? `, ${m.maintenanceDescription}` : ''}
                      </span>
                    </li>
                  ))}
                </ul>
              </section>
            )}

            {/* All services in one list, the categories are only lines in it. A
                page with none has said so in its verdict. */}
            {(monitors === null || categories.length > 0) && (
              <section className="space-y-3" aria-labelledby="public-services-heading">
                <div className="flex min-h-11 flex-wrap items-center gap-x-4 gap-y-1">
                  <h2 id="public-services-heading" className="public-display text-2xl font-semibold">
                    {t('public.services', 'Služby')}
                  </h2>
                  {/* A count of services online is a claim about now: not while the page cannot verify it.
                      What waits for data stands beside it, or "2 of 3" contradicted "all online". */}
                  {online !== null && visibleMonitors !== null && !failed && !unverified && (
                    <span className="text-muted-foreground text-sm">
                      {t(
                        'public.online_of',
                        { online, total: visibleMonitors.length - waiting },
                        `${online} z ${visibleMonitors.length - waiting} online`
                      )}
                      {waiting > 0 && `, ${t('public.waiting', { n: waiting }, `čeká na data: ${waiting}`)}`}
                    </span>
                  )}
                  {opts.showUptime && monitors !== null && (
                    <span className="ml-auto">
                      <RangePills
                        value={range}
                        options={HISTORY_RANGES}
                        onChange={setRange}
                        label={t('public.history_range', 'Období historie')}
                        titles={{
                          '30d': t('public.range_30d', 'Posledních 30 dní'),
                          '90d': t('public.range_90d', 'Posledních 90 dní'),
                        }}
                      />
                    </span>
                  )}
                </div>
                {monitors === null ? (
                  <ErrorState message={t('public.services_failed', 'Seznam služeb se nepodařilo načíst.')} />
                ) : (
                  <div className="bg-card overflow-hidden rounded-[10px] border border-border">
                    {categories.map(([category, items], i) => (
                      <section key={category} aria-label={category} className="border-border not-first:border-t">
                        <div
                          className={cn(
                            PUBLIC_ROW,
                            'text-muted-foreground bg-inset border-b border-border px-4 py-1.5 text-xs sm:px-5',
                            categories.length === 1 && 'max-lg:hidden'
                          )}
                        >
                          {categories.length > 1 ? (
                            <h3 className="col-span-full truncate font-semibold lg:col-span-1">{category}</h3>
                          ) : (
                            <span />
                          )}
                          {/* The two ends of the strips, said once above the first of them. */}
                          <span aria-hidden="true" className="flex justify-between gap-4 max-lg:hidden">
                            {i === 0 && opts.showUptime && (
                              <>
                                <span>
                                  {t('public.days_ago', { days: uptimeDays ?? days }, `před ${uptimeDays ?? days} dny`)}
                                </span>
                                <span>{t('public.today', 'dnes')}</span>
                              </>
                            )}
                          </span>
                          <span aria-hidden="true" className="text-right max-lg:hidden">
                            {i === 0 && t('avail.title', 'Dostupnost')}
                          </span>
                        </div>
                        <ul className="divide-y divide-border">
                          {items.map((m) => (
                            <PublicMonitorCard
                              key={m.id}
                              monitor={m}
                              uptime={!opts.showUptime ? [] : stripsPending ? null : (uptime?.[String(m.id)] ?? [])}
                              uptimePct={windowsById?.[m.id]?.d30 ?? null}
                              windows={windowsById?.[m.id] ?? null}
                              windowStart90={windowStart90}
                              days={uptimeDays ?? days}
                              now={nowTs}
                              statusOnly={opts.detailLevel === 'status'}
                            />
                          ))}
                        </ul>
                      </section>
                    ))}
                  </div>
                )}
                {/* One explanation for every strip on the page. It comes with the
                service list, whose held strip rows it explains, not after the
                strips answer - a second late arrival would shift the page again. */}
                {monitors !== null &&
                  opts.showUptime &&
                  !stripsMissing &&
                  (uptime === null || Object.keys(uptime).length > 0) && <UptimeStripLegend series={uptime} />}
                {monitors !== null && stripsMissing && (
                  <ErrorState
                    size="inline"
                    tone="warning"
                    message={t('public.history_failed', 'Denní historii dostupnosti se nepodařilo načíst.')}
                  />
                )}
                {monitors !== null && windowsFailed && windowsById === null && opts.detailLevel !== 'status' && (
                  <ErrorState
                    size="inline"
                    tone="warning"
                    message={t('public.windows_failed', 'Dostupnost v procentech se nepodařilo načíst.')}
                  />
                )}
                {monitors !== null && rangeMissing && (
                  <ErrorState
                    size="inline"
                    tone="warning"
                    message={t(
                      'public.history_range_failed',
                      { days, shown: uptimeDays ?? 30 },
                      `Historii za ${days} dní se nepodařilo načíst, zobrazeno posledních ${uptimeDays ?? 30} dní.`
                    )}
                  />
                )}
              </section>
            )}
          </>
        ) : (
          // One placeholder for everything the first answers fill in, as tall
          // as a screen: the pinned incident, the maintenance and the list then
          // arrive in one paint, and what sits below is off screen before and
          // after - nothing already visible jumps (layout shift on the indexed page).
          <Panel className="min-h-[70vh]">
            <LoadingState label={t('public.loading_services', 'Načítám služby…')} />
          </Panel>
        )}

        <SubscribePanel rssHref={rssHref} privacy={branding?.privacy} />

        {/* What is over and what is an average: closed lines, each with how old
            or how much it is. A line that did not arrive says so in its place,
            unless nothing arrived: the verdict has said that once already. */}
        <div className="divide-y divide-border border-y border-border empty:hidden">
          {pastIncidents.length > 0 && (
            <Fold
              title={t('public.past_outages', 'Dřívější výpadky')}
              note={(() => {
                const ended = endedAt(pastIncidents[0]);
                return ended === null
                  ? pastIncidents.length
                  : t(
                      'public.past_last',
                      { ago: agoText(ended, nowTs, lang) },
                      `poslední skončil ${agoText(ended, nowTs, lang)}`
                    );
              })()}
            >
              <PastOutages incidents={pastIncidents} now={nowTs} />
            </Fold>
          )}

          {/* The same timeline the device detail uses (location, repeats folded
              into one run). Only failures and degradations: a wall of "check
              passed" rows tells a visitor nothing. */}
          {opts.showEvents && eventsFailed && events === null && !listFailed && (
            <Fold
              title={t('public.recent_events', 'Poslední události')}
              failed={t('public.events_failed', 'Poslední události se nepodařilo načíst.')}
            />
          )}
          {opts.showEvents && publicTimeline.length > 0 && (
            <Fold title={t('public.recent_events', 'Poslední události')} note={eventItems.length}>
              <CollapsedTimeline events={publicTimeline} visitorNow={nowTs} />
              {eventItems.length > eventsShown && (
                <button
                  type="button"
                  onClick={() => setEventsShown((n) => n + 10)}
                  className="text-link focus-visible:ring-ring min-h-11 rounded-sm text-sm font-medium hover:underline focus-visible:ring-2 focus-visible:outline-none"
                >
                  {t(
                    'public.show_more_events',
                    { n: eventItems.length - eventsShown },
                    `Zobrazit další (${eventItems.length - eventsShown})`
                  )}
                </button>
              )}
            </Fold>
          )}

          {showHealth && !(health === null && listFailed) && (
            <Fold
              title={t('public.score_title', 'Skóre a dostupnost')}
              failed={health === null && healthFailed ? t('public.health_failed', 'Skóre se nepodařilo načíst.') : null}
              note={[
                health?.score != null && t('public.score_note', { score: health.score }, `${health.score} ze 100`),
                status?.uptimePercent != null &&
                  t(
                    'public.uptime_note',
                    { pct: formatPercentValue(status.uptimePercent, 2, lang) },
                    `všechny služby ${formatPercentValue(status.uptimePercent, 2, lang)} % za 30 dní`
                  ),
              ]
                .filter(Boolean)
                .join(', ')}
            >
              <PublicHealthScore health={health} failed={healthFailed} />
            </Fold>
          )}

          {/* The places of the whole public set, so not on a page of a
              selection, nor while that selection is not known yet. */}
          {opts.showRegions && selectionKnown && !filtered && (
            <>
              {regions === null && regionsFailed && !listFailed && (
                <Fold
                  title={t('public.regions', 'Místa měření')}
                  failed={t('public.regions_failed', 'Místa měření se nepodařilo načíst.')}
                />
              )}
              {regions !== null && regions.length > 0 && (
                <Fold title={t('public.regions', 'Místa měření')} note={regions.length}>
                  <ProbeLocations regions={regions} now={nowTs} />
                </Fold>
              )}
            </>
          )}
        </div>
      </main>

      {/* The same footer the legacy page had: © + portal link, custom links
          from the admin settings, and who runs the monitoring. */}
      <footer className="text-muted-foreground mx-auto max-w-6xl space-y-2 px-4 pt-2 pb-8 text-xs sm:px-6">
        <div className="space-y-2 border-t border-border pt-4">
          <div
            className={cn(
              'flex flex-wrap items-center gap-x-4 gap-y-1',
              !branding?.privacy && (branding?.customNavLinks ?? []).length === 0 && 'sm:hidden'
            )}
          >
            {(branding?.customNavLinks ?? []).map((l) => (
              <a key={l.url} href={l.url} target="_blank" rel="noopener noreferrer" className={footerLinkCls}>
                {l.name}
              </a>
            ))}
            {branding?.privacy && (
              <Link to="/privacy" className={footerLinkCls}>
                {t('privacy.title', 'Ochrana soukromí')}
              </Link>
            )}
            <PublicThemeLink />
          </div>
          <p>
            {/* An instance with no title has no owner to name: the line used to
                read "© 2026 . All rights reserved." (outside review, 12/2026). */}
            {(branding?.portalUrl || branding?.siteTitle) && (
              <>
                © {new Date().getFullYear()}{' '}
                {branding?.portalUrl ? (
                  <a href={branding.portalUrl} className="hover:text-foreground transition-colors">
                    {branding.siteTitle || 'Blood Kings'}
                  </a>
                ) : (
                  branding?.siteTitle
                )}
                . {t('public.footer_rights', 'Všechna práva vyhrazena.')}{' '}
              </>
            )}
            {/* Product attribution only where the instance's own title does not
                already name the product - "© Blood Kings | Status Monitoring ...
                Poháněno Blood Kings Monitoring" read the same name twice in one
                line (reported by the user). Foreign deployments keep the credit. */}
            {!(branding?.siteTitle ?? '').toLowerCase().includes('blood kings') && (
              <>
                {(branding?.portalUrl || branding?.siteTitle) && '· '}
                {t('public.powered_by', 'Poháněno')}{' '}
                <a
                  href="https://monitoring.bloodkings.eu"
                  target="_blank"
                  rel="noopener noreferrer"
                  className="underline transition-colors hover:text-foreground"
                >
                  Blood Kings Monitoring
                </a>
              </>
            )}{' '}
            ·{' '}
            {/* The exact deployed version, linking to its commit - the same
                transparency the app footer has had; the public page gets it too
                (open-source project, the repo is public anyway). */}
            <a
              href={versionCommitUrl(__APP_VERSION__)}
              target="_blank"
              rel="noopener noreferrer"
              className="figure decoration-dotted underline-offset-2 transition-colors hover:text-foreground"
              title={t('footer.version_link_title', 'Otevřít zdrojový kód této verze na GitHubu')}
            >
              v{__APP_VERSION__}
            </a>
          </p>
        </div>
      </footer>
    </div>
  );
}

/** The maintenance window "from – to"; a missing or unreadable end = an open interval. */
function maintenanceWindow(
  start: string | null | undefined,
  end: string | null | undefined,
  now: number,
  lang: string,
  t: ReturnType<typeof useLanguage>['t']
): string {
  const from = serverStamp(start);
  const to = serverStamp(end);
  if (from === null) return '';
  if (to !== null) return windowText(from, to, now, lang);
  return t('public.maintenance_from', { from: stampText(from, now, lang) }, `od ${stampText(from, now, lang)}`);
}
