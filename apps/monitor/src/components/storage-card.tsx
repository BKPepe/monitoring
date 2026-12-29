import * as React from 'react';
import { ArrowDownToLine, ArrowUpFromLine, Pencil, Info } from 'lucide-react';
import { DiskHealthList } from '@/components/disk-health-list';
import type { AgentTools, StorageDisk } from '@/api/types';
import { useLanguage } from '@/context/language-context';
import { fullTone, isImage } from '@/lib/disk-health';
import { formatBytes, formatMetricValue } from '@/lib/metric-format';
import { smartVerdict } from '@/lib/smart-verdict';
import { cn } from '@/lib/utils';
import { MetricHelpIcon } from '@/components/metric-help-icon';
import { RangeMeter } from '@/components/meter';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';

interface Filesystem {
  mount: string;
  device: string;
  fstype: string;
  total_kb: number;
  used_kb: number;
  avail_kb: number;
  used_pct: number;
}

interface DiskDevice {
  device: string;
  read_kbps: number | null;
  write_kbps: number | null;
  read_sectors_total: number;
  write_sectors_total: number;
}

interface IoProcess {
  pid: number;
  name: string;
  write_bytes: number;
}

function rate(kbps: number | null | undefined, lang: string): string {
  if (kbps === null || kbps === undefined || !Number.isFinite(kbps)) return '—';
  return `${formatBytes(kbps * 1024, lang)}/s`;
}

const TONE_TEXT = { up: 'text-up', warning: 'text-warning', down: 'text-down' };

const filled = (list: unknown) => Array.isArray(list) && list.length > 0;

/** Whether an agent sent anything this card can show. The device's page has no storage tab without it. */
export function hasStorage(d: Record<string, unknown>): boolean {
  return (
    'storage_disks' in d ||
    filled(d.filesystems) ||
    filled(d.disk_devices) ||
    filled(d.top_io_processes) ||
    d.io_accounting === false ||
    smartVerdict(d) !== null
  );
}

/**
 * Device storage: all filesystems, per-disk traffic and the processes
 * writing the most.
 *
 * A single number per router used to be shown - the / or /overlay usage.
 * A plugged-in USB disk or a second partition was invisible.
 */
export function StorageCard({
  d,
  monitorId,
  limit,
  recommendations,
}: {
  d: Record<string, unknown>;
  /** How full a file system may be before the monitor's message, in %. */
  limit: number;
  /** A router, so the disk history can be asked for; undefined for everything else. */
  monitorId?: number;
  /** The compact recommendations of the `storage` area, at the top of the card (X21). */
  recommendations?: React.ReactNode;
}) {
  const { t, lang } = useLanguage();

  // The three shapes of `storage_disks` mean three different things: an array
  // is the list, null is "the router could not read it", absent is an agent
  // that never looked. The list component says which.
  const disks =
    d.storage_disks === null ? null : Array.isArray(d.storage_disks) ? (d.storage_disks as StorageDisk[]) : undefined;
  const hasDisks = 'storage_disks' in d;

  const filesystems = Array.isArray(d.filesystems) ? (d.filesystems as Filesystem[]) : [];
  const devices = Array.isArray(d.disk_devices) ? (d.disk_devices as DiskDevice[]) : [];
  const writers = Array.isArray(d.top_io_processes) ? (d.top_io_processes as IoProcess[]) : [];

  // `io_accounting: false` means "the kernel cannot do this" - different
  // information from "nothing arrived yet", and the user deserves to know
  // which one they are looking at.
  const ioAccounting = d.io_accounting;
  const ioUnsupported = ioAccounting === false;

  if (!hasStorage(d)) return null;
  // The list of disks says more, each with a verdict of its own.
  const smart = hasDisks ? null : smartVerdict(d);

  // Filesystems that sit on a listed disk are drawn under it, with the disk
  // they wear out; the rest (tmpfs, an overlay, a network mount) stay here.
  const diskPartitions = new Set(
    (disks ?? []).flatMap((disk) => (disk.partitions ?? []).map((part) => part.mount)).filter(Boolean)
  );
  const otherFilesystems = filesystems.filter((fs) => !diskPartitions.has(fs.mount));
  const writeRates: Record<string, number | null> = {};
  for (const dev of devices) writeRates[dev.device] = dev.write_kbps;

  return (
    // The storage tab's panel is the frame (NetPulse look), titled "Úložiště"
    // with the metric's help next to the name; this is its body, so the name
    // is not said twice.
    <div className="space-y-5" data-slot="storage">
      {recommendations}

      {hasDisks && (
        <DiskHealthList
          disks={disks}
          tools={(d.agent_tools as AgentTools | null | undefined) ?? null}
          writeRates={writeRates}
          monitorId={monitorId ?? null}
          limit={limit}
          mounts={filesystems.some((fs) => fs.fstype)}
        />
      )}

      {smart && (
        <div className="space-y-1">
          <p className="text-muted-foreground text-xs font-medium">{t('storage.smart', 'Zdraví disků (SMART)')}</p>
          <p className={cn('text-xs font-medium', smart.tone && TONE_TEXT[smart.tone])}>{smart.text}</p>
          {smart.install && (
            <p className="text-muted-foreground text-2xs">
              {t(
                'storage.smart_install',
                'Jakmile na stroji bude balíček smartmontools, začne agent zdraví disků hlásit sám.'
              )}
            </p>
          )}
        </div>
      )}

      {(otherFilesystems.length > 0 || d.filesystems === null) && (
        <div className="space-y-2.5">
          <p className="text-muted-foreground text-xs font-medium">{t('storage.filesystems', 'Připojené oddíly')}</p>
          {/* Null: the agent asked and got no answer, as from a disk that hangs. */}
          {d.filesystems === null && (
            <p className="text-muted-foreground text-xs">{t('common.not_measured', 'neměřeno')}</p>
          )}
          {otherFilesystems.map((fs) => (
            <div key={fs.mount} className="space-y-1">
              <div className="flex flex-wrap items-baseline justify-between gap-x-3 text-xs">
                <span className="font-mono font-semibold">{fs.mount}</span>
                <span className="text-muted-foreground">
                  {formatBytes(fs.used_kb * 1024, lang)} / {formatBytes(fs.total_kb * 1024, lang)}
                  <span className="ml-2 tabular-nums">
                    {isImage(fs.fstype)
                      ? t('storage.read_only', 'jen pro čtení')
                      : formatMetricValue(fs.used_pct, '%', lang)}
                  </span>
                </span>
              </div>
              {!isImage(fs.fstype) && (
                <RangeMeter
                  min={0}
                  max={100}
                  value={fs.used_pct}
                  tone={fullTone(fs.used_pct, limit)}
                  label={fs.mount}
                  valueText={formatMetricValue(fs.used_pct, '%', lang)}
                />
              )}
              <p className="text-muted-foreground font-mono text-3xs">
                {fs.device}
                {fs.fstype ? ` · ${fs.fstype}` : ''}
              </p>
            </div>
          ))}
        </div>
      )}

      {devices.length > 0 && (
        <div className="space-y-2">
          <p className="text-muted-foreground flex items-center gap-1.5 text-xs font-medium">
            {t('storage.devices', 'Provoz po discích')}
            <MetricHelpIcon metric="disk_io_write" />
          </p>
          <Table dense>
            <TableHeader>
              <TableRow>
                <TableHead>{t('storage.device', 'Zařízení')}</TableHead>
                <TableHead>
                  <ArrowDownToLine className="mr-1 inline size-3" />
                  {t('storage.read', 'Čtení')}
                </TableHead>
                <TableHead>
                  <ArrowUpFromLine className="mr-1 inline size-3" />
                  {t('storage.write', 'Zápis')}
                </TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {devices.map((dev) => (
                <TableRow key={dev.device}>
                  <TableCell className="font-mono">{dev.device}</TableCell>
                  {/* A dash means "first measurement after boot or after a device
                      restart" - a rate cannot be computed from a single reading. */}
                  <TableCell className="tabular-nums">{rate(dev.read_kbps, lang)}</TableCell>
                  <TableCell className="tabular-nums">{rate(dev.write_kbps, lang)}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}

      {writers.length === 0 && ioUnsupported && (
        <div className="space-y-1.5">
          <p className="text-muted-foreground text-xs font-medium">
            {t('storage.top_writers', 'Nejvíc zapisující procesy')}
          </p>
          {/* The missing-data explanation used to be small grey text indistinguishable
              from the labels around it, so it was overlooked and the section looked
              empty. As an info notice it is clear nothing is missing here -
              this device simply cannot do it. */}
          <p className="flex items-start gap-2 rounded-lg border border-info/30 bg-info/10 p-2.5 text-2xs leading-relaxed text-info">
            <Info className="mt-px size-3.5 shrink-0" />
            <span>
              {t(
                'storage.io_unsupported',
                'Jádro tohoto zařízení neúčtuje zápisy po procesech (chybí CONFIG_TASK_IO_ACCOUNTING), takže tenhle údaj nejde získat. Celkový zápis na disky výše měřit lze.'
              )}
            </span>
          </p>
        </div>
      )}

      {writers.length > 0 && (
        <div className="space-y-2">
          <p className="text-muted-foreground text-xs font-medium">
            {t('storage.top_writers', 'Nejvíc zapisující procesy')}
          </p>
          <ul className="space-y-1">
            {writers.map((p) => (
              <li key={p.pid} className="flex items-baseline justify-between gap-3 text-xs">
                <span className="truncate">
                  <Pencil className="text-muted-foreground mr-1.5 inline size-3" />
                  <span className="font-medium">{p.name}</span>
                  <span className="text-muted-foreground ml-1.5 font-mono text-3xs">#{p.pid}</span>
                </span>
                <span className="tabular-nums">{formatBytes(p.write_bytes, lang)}</span>
              </li>
            ))}
          </ul>
          <p className="text-muted-foreground text-2xs">
            {t('storage.writers_note', 'Součet od spuštění procesu, ne aktuální rychlost.')}
          </p>
        </div>
      )}
    </div>
  );
}
