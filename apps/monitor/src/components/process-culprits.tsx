import * as React from 'react';
import { useLanguage } from '@/context/language-context';
import { ErrorState } from '@/components/ui/states';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { formatMetricValue } from '@/lib/metric-format';

interface Sample {
  at: string;
  name: string;
  pid: number | null;
  cpuPct: number | null;
  ramMb: number | null;
}

interface Response {
  samples: Sample[];
  from: string;
  to: string;
  enabled: boolean;
  pruned: boolean;
}

/**
 * What was actually running when the metric spiked.
 *
 * A chart can show that CPU hit 90 % at 19:40 and nothing more - the reason
 * lived only in the last snapshot in monitors.last_details, which the next
 * report overwrote a minute later. This reads the stored per-minute process
 * samples for a window around one point in time.
 *
 * Loaded on demand only. process_samples is the largest table in the database
 * and no page should touch it just by being opened.
 */
export function ProcessCulprits({
  monitorId,
  kind,
  at,
}: {
  monitorId: number;
  kind: 'cpu' | 'ram';
  /** Centre of the window, unix seconds. `null` = nothing picked yet. */
  at: number | null;
}) {
  const { t, lang } = useLanguage();
  const [attempt, setAttempt] = React.useState(0);
  // The answer is kept with what it answers, so another moment starts as "being
  // looked up" and not with the processes of the one before. Null = it failed.
  const question = `${monitorId}|${kind}|${at}|${attempt}`;
  const [answer, setAnswer] = React.useState<{ of: string; data: Response | null } | null>(null);

  React.useEffect(() => {
    if (at === null) return;
    let active = true;
    const keep = (data: Response | null) => {
      if (active) setAnswer({ of: question, data });
    };
    fetch(`/status/api.php?action=process_history&monitor_id=${monitorId}&kind=${kind}&at=${at}&radius=10`, {
      credentials: 'include',
    })
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
      .then(keep)
      .catch(() => keep(null));
    return () => {
      active = false;
    };
  }, [monitorId, kind, at, question]);

  if (at === null) {
    return (
      <p className="text-muted-foreground text-2xs">
        {t('culprits.pick', 'Klepnutím do grafu zjistíte, co v tu chvíli běželo.')}
      </p>
    );
  }

  if (answer?.of !== question) {
    return <p className="text-muted-foreground text-2xs">{t('culprits.loading', 'Hledám, co běželo…')}</p>;
  }

  const data = answer.data;
  if (data === null) {
    return (
      <ErrorState message={t('culprits.failed', 'Nepodařilo se načíst.')} onRetry={() => setAttempt((n) => n + 1)} />
    );
  }

  // Three different reasons for an empty table, and they mean different things.
  // Collapsing them into "no data" would let a switched-off feature look like
  // an idle machine.
  if (!data.enabled) {
    return (
      <p className="text-muted-foreground text-2xs leading-relaxed">
        {t(
          'proctop.disabled',
          'Historie procesů je vypnutá (Nastavení → Obecné → Historie procesů), takže tuhle otázku zatím zodpovědět nejde.'
        )}
      </p>
    );
  }

  if (data.samples.length === 0) {
    return (
      <p className="text-muted-foreground text-2xs leading-relaxed">
        {data.pruned
          ? t('culprits.empty_pruned', 'V tomhle okně už zbyly jen záznamy ze špiček a žádná tu nebyla.')
          : t(
              'culprits.empty',
              'Pro tuhle chvíli nemáme uložené procesy - agent tehdy nehlásil nebo je záznam starší než retence.'
            )}
      </p>
    );
  }

  // One process appears once per minute; the table is more readable when the
  // repeats collapse into a single row with its maximum.
  const byName = new Map<string, { name: string; pid: number | null; cpu: number | null; ram: number | null }>();
  for (const s of data.samples) {
    const prev = byName.get(s.name);
    byName.set(s.name, {
      name: s.name,
      pid: s.pid ?? prev?.pid ?? null,
      cpu: maxOrNull(prev?.cpu, s.cpuPct),
      ram: maxOrNull(prev?.ram, s.ramMb),
    });
  }
  const rows = [...byName.values()]
    .sort((a, b) => (kind === 'ram' ? (b.ram ?? -1) - (a.ram ?? -1) : (b.cpu ?? -1) - (a.cpu ?? -1)))
    .slice(0, 8);

  return (
    <div className="space-y-2">
      <Table dense>
        <TableHeader>
          <TableRow>
            <TableHead>{t('asset.process', 'Proces')}</TableHead>
            <TableHead>CPU</TableHead>
            <TableHead>{t('proctop.ram', 'Paměť')}</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {rows.map((r) => (
            <TableRow key={r.name}>
              <TableCell>
                <span className="font-medium">{r.name}</span>
                {r.pid !== null && <span className="text-muted-foreground ml-1.5 font-mono text-3xs">#{r.pid}</span>}
              </TableCell>
              {/* A dash means the agent did not report that dimension for
                  this process - not that it used nothing. */}
              <TableCell className="tabular-nums">{formatMetricValue(r.cpu, '%', lang)}</TableCell>
              <TableCell className="tabular-nums">{formatMetricValue(r.ram, 'MB', lang)}</TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
      <p className="text-muted-foreground text-2xs">
        {t(
          'culprits.window',
          { from: data.from, to: data.to },
          `Okno ${data.from} – ${data.to}, nejvyšší naměřená hodnota za tu dobu.`
        )}
        {data.pruned ? ` ${t('culprits.pruned_note', 'Starší data jsou prořezaná na špičky.')}` : ''}
      </p>
    </div>
  );
}

/** Maximum of two possibly-missing readings; missing never beats a number. */
function maxOrNull(a: number | null | undefined, b: number | null | undefined): number | null {
  if (a == null) return b ?? null;
  if (b == null) return a;
  return Math.max(a, b);
}
