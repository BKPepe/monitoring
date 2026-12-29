import { AlertOctagon } from 'lucide-react';
import type { ApiMonitor } from '@/api/app-api';
import { AlertStrip } from '@/components/ui/alert-strip';
import { Pill } from '@/components/ui/pill';
import { useLanguage } from '@/context/language-context';

/**
 * Loud, non-dismissable banner for data-COLLECTION outages (not service
 * outages) - cpanel stats failing, a silent agent, stalled checks.
 *
 * Project rule (set 2026-08-05 after cpanel collection died invisibly for
 * two weeks): when data stops being collected, the frontend must scream.
 * Silently rendering fewer charts is forbidden. That's why this banner has
 * no dismiss button - it disappears only when collection actually recovers.
 */
/**
 * What stopped being collected, in two or three words.
 *
 * The server sends the sentence (it knows the numbers and the language), the
 * app names the KIND: five of the first eight types came with release 0.1.7,
 * and three of them are about a router's disks or its reports, which read as
 * the same outage in a list of one-line messages. A type nobody mapped here
 * keeps the server's sentence and simply has no chip.
 */
function issueKindLabel(type: string, t: (key: string, fallback?: string) => string): string | null {
  const byType: Record<string, string> = {
    cpanel_stats: t('collection.kind_cpanel', 'Statistiky cPanel'),
    agent_silent: t('collection.kind_agent_silent', 'Agent'),
    checks_stalled: t('collection.kind_checks', 'Kontroly dostupnosti'),
    type_unchecked: t('collection.kind_checks', 'Kontroly dostupnosti'),
    metrics_unstored: t('collection.kind_metrics_unstored', 'Ukládání hodnot'),
    smart_probe_stuck: t('collection.kind_smart_probe', 'Čtení SMART'),
    smart_read_failing: t('collection.kind_smart_read', 'SMART disku'),
    storage_list_dropped: t('collection.kind_details_dropped', 'Podrobnosti routeru'),
    ingest_dropped: t('collection.kind_ingest_dropped', 'Ukládání hlášení'),
    reports_missing: t('collection.kind_reports_missing', 'Minutová hlášení'),
    report_unreadable: t('collection.kind_report_unreadable', 'Formát hlášení'),
    collector_stuck: t('collection.kind_collector_stuck', 'Zaseknutý příkaz'),
    collector_timeout: t('collection.kind_collector_timeout', 'Nedoběhlý sběr'),
  };
  return byType[type] ?? null;
}

export function CollectionIssuesBanner({ monitors }: { monitors: ApiMonitor[] }) {
  const { t, lang } = useLanguage();

  const rows = monitors.flatMap((m) => (m.collectionIssues ?? []).map((issue) => ({ monitor: m, issue })));

  if (rows.length === 0) return null;

  // Who is affected, folded; what failed is in the details.
  const names = [...new Set(rows.map(({ monitor }) => monitor.name))];
  return (
    <AlertStrip
      tone="down"
      icon={<AlertOctagon />}
      title={`${t('collection.heading', 'Výpadek sběru dat')} (${rows.length})`}
      summary={names.slice(0, 2).join(', ') + (names.length > 2 ? ` · +${names.length - 2}` : '')}
    >
      <p className="text-muted-foreground">
        {t('collection.intro', 'Monitoring běží, ale některá data se nesbírají. Grafy a statistiky mohou být neúplné:')}
      </p>
      <ul className="flex flex-col gap-1.5">
        {rows.map(({ monitor, issue }, i) => (
          <li key={`${monitor.id}-${issue.type}-${i}`} className="bg-inset space-y-0.5 rounded-md px-3 py-2">
            <div className="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
              <span className="text-foreground font-semibold">{monitor.name}</span>
              {issueKindLabel(issue.type, t) && (
                <Pill tone="down" size="sm">
                  {issueKindLabel(issue.type, t)}
                </Pill>
              )}
              <span className="text-foreground">{issue.message}</span>
              {issue.since && (
                <span className="text-muted-foreground font-mono text-2xs">
                  ({t('collection.since', 'od')}{' '}
                  {new Date(issue.since).toLocaleString(lang === 'cs' ? 'cs-CZ' : 'en-GB')})
                </span>
              )}
            </div>
            {issue.hint && <p className="text-muted-foreground">💡 {issue.hint}</p>}
          </li>
        ))}
      </ul>
    </AlertStrip>
  );
}
