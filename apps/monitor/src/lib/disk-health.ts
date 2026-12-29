import type { SmartState, StorageDisk, StorageDiskSmart } from '@/api/types';
import { metricSeverity } from '@/lib/attention';

/**
 * How one disk of `storage_disks[]` reads on the page (agent 0.1.7).
 *
 * Two rules run through every function here:
 *   - null is "not measured" and is said in words. It never becomes 0: a disk
 *     at "0 °C" or "0 % worn" is a claim, and nobody made it.
 *   - the limits mirror the server (bk_storage_alert_eval, rule
 *     disk_temp_warm). If the page coloured 67 °C differently from the Monday
 *     e-mail, one of them would be lying.
 */
type TranslateFn = (key: string, params?: Record<string, string | number> | string, fallback?: string) => string;

export type HealthTone = 'up' | 'warning' | 'down' | 'muted';

export interface DiskVerdict {
  tone: HealthTone;
  /** Dictionary key of the sentence; `storage.smart_*` take `{ago}` or `{cmd}` where they name one. */
  key: string;
}

const num = (value: unknown): number | null => (typeof value === 'number' && Number.isFinite(value) ? value : null);

/**
 * Every state except `ok` and `failing` means the router could NOT read the
 * disk now, so none of them may ever be green. Muted = nothing is wrong with
 * the collection (asleep, first read pending, no SMART on this storage);
 * warning = the collection itself needs attention.
 */
const STATE_VERDICT: Record<SmartState, DiskVerdict> = {
  ok: { tone: 'up', key: 'storage.smart_ok' },
  failing: { tone: 'down', key: 'storage.smart_failing' },
  standby: { tone: 'muted', key: 'storage.smart_standby' },
  idle_skipped: { tone: 'muted', key: 'storage.smart_idle_skipped' },
  pending: { tone: 'muted', key: 'storage.smart_pending' },
  not_installed: { tone: 'warning', key: 'storage.smart_not_installed' },
  unsupported: { tone: 'muted', key: 'storage.smart_unsupported' },
  error: { tone: 'warning', key: 'storage.smart_error' },
  stuck: { tone: 'warning', key: 'storage.smart_stuck' },
  not_applicable: { tone: 'muted', key: 'storage.smart_not_applicable' },
};

/** States whose values are those of the PREVIOUS reading. */
const KEEPS_LAST_READING: ReadonlySet<SmartState> = new Set(['standby', 'error', 'stuck']);

/**
 * Does the disk fail? The same question as the server's bk_disk_fails(): the
 * verdict, a prefail attribute at its threshold (bits 3 and 4 of smartctl's
 * exit status) or an NVMe warning other than the temperature. smartctl calls
 * the test of an NVMe disk failed for every warning, so one whose only warning
 * is the temperature is asked about first.
 */
function diskFails(smart: StorageDiskSmart): boolean {
  const bits = num(smart.exit_bits);
  const warning = num(smart.critical_warning);
  if (warning === 0x02) return false;
  return (
    smart.state === 'failing' ||
    smart.passed === false ||
    (bits !== null && (bits & 0x18) !== 0) ||
    (warning !== null && (warning & 0x3d) !== 0)
  );
}

/**
 * Bit 1 of an NVMe critical warning: the drive itself says it is outside its
 * temperature limits. The bit is tested only on a warning the drive sent.
 */
function diskSaysHot(smart: StorageDiskSmart | null | undefined): boolean {
  const warning = num(smart?.critical_warning);
  return warning !== null && (warning & 0x02) !== 0;
}

export function diskVerdict(disk: StorageDisk): DiskVerdict {
  const smart = disk.smart;
  const verdict = smart ? STATE_VERDICT[smart.state] : undefined;
  if (!smart || !verdict) return { tone: 'muted', key: 'common.not_measured' };

  if (KEEPS_LAST_READING.has(smart.state)) {
    // A disk that failed its last reading has not recovered by falling asleep.
    if (diskFails(smart)) return STATE_VERDICT.failing;
    // "Values are from {ago}" would point at a reading that never happened.
    if (smart.checked_at == null) {
      if (smart.state === 'standby') return { tone: 'muted', key: 'storage.smart_standby_never' };
      if (smart.state === 'error') return { tone: 'warning', key: 'storage.smart_error_never' };
    }
  }
  if (smart.state === 'failing' && !diskFails(smart)) return { tone: 'warning', key: 'storage.smart_hot' };
  return verdict;
}

/** true = spinning, false = SSD or flash, null = the router could not tell. Never guessed from the model. */
function isSpinning(disk: StorageDisk): boolean | null {
  const rpm = num(disk.smart?.rotation_rpm);
  if (rpm !== null) return rpm > 0;
  return typeof disk.rotational === 'boolean' ? disk.rotational : null;
}

/**
 * Temperature limit of the disk's class: 60 °C spinning, 80 °C NVMe, 70 °C
 * everything else - the same three numbers as the server's disk_temp_critical.
 */
export function tempClassLimit(disk: StorageDisk): 60 | 70 | 80 {
  if (isSpinning(disk) === true) return 60;
  if (disk.transport === 'nvme' || disk.smart?.protocol === 'NVMe') return 80;
  return 70;
}

/**
 * Down at the limit, warning within 10 °C of it (where the weekly rule
 * disk_temp_warm starts), muted when the disk did not say.
 */
export function tempTone(disk: StorageDisk): HealthTone {
  const temp = num(disk.smart?.temperature_c);
  if (temp === null) return 'muted';
  const limit = tempClassLimit(disk);
  if (temp >= limit || diskSaysHot(disk.smart)) return 'down';
  return temp >= limit - 10 ? 'warning' : 'up';
}

/** `67 °C`, or "not measured" - never "0 °C" for a disk that reported nothing. */
export function tempLabel(disk: StorageDisk, t: TranslateFn): string {
  const temp = num(disk.smart?.temperature_c);
  return temp === null ? t('common.not_measured', 'neměřeno') : `${temp} °C`;
}

/**
 * Wear as percent of the rated life used. A vendor attribute is an estimate
 * and says so; a missing value names the reason when the reason is known.
 */
export function wearLabel(disk: StorageDisk, t: TranslateFn): string {
  const smart = disk.smart;
  const wear = num(smart?.wear_pct);
  if (wear === null) {
    // An eMMC has no SMART and counts in tenths, for each kind of its cells.
    const cells = [num(disk.emmc?.life_a), num(disk.emmc?.life_b)].filter((life) => life !== null);
    if (cells.length > 0) return emmcRange(Math.max(...cells), t);
    // Without the drive database smartctl cannot name the vendor attributes,
    // so the wear is unreadable - which is fixable, and different from a disk
    // that has no such attribute.
    return smart?.in_drivedb === false
      ? t('storage.wear_unknown_nodb', 'neznámé – chybí smartmontools-drivedb')
      : t('storage.wear_unknown', 'neznámé');
  }
  const fromVendorAttribute = typeof smart?.wear_source === 'string' && smart.wear_source.startsWith('attr');
  return fromVendorAttribute ? `${wear} % (${t('storage.wear_estimate', 'odhad z atributu výrobce')})` : `${wear} %`;
}

/**
 * A JEDEC eMMC life code as the range it stands for: 1 = 0–10 %, 2 = 10–20 %,
 * ... 10 = 90–100 %, 11 = beyond the rated life. The card reports tenths, so a
 * single number would claim a precision it does not have.
 */
export function emmcRange(code: number | null | undefined, t: TranslateFn): string {
  const value = num(code);
  if (value === null || !Number.isInteger(value) || value < 1 || value > 11) {
    return t('common.not_measured', 'neměřeno');
  }
  if (value === 11) return '> 100 %';
  return `${(value - 1) * 10}–${value * 10} %`;
}

/**
 * How worn the disk is, by the levels of the weekly rule disk_wear_high: worth
 * a warning from 80 % of its rated life, to be replaced from 90 %. An eMMC
 * says it in tenths, and one whose reserve blocks are nearly gone is failing.
 */
export function wearTone(disk: StorageDisk): 'warning' | 'down' | null {
  const worn = (pct: number, life: number) =>
    reaches(disk.smart?.wear_pct, pct) || reaches(disk.emmc?.life_a, life) || reaches(disk.emmc?.life_b, life);
  if (worn(90, 10) || disk.emmc?.pre_eol === 3) return 'down';
  return worn(80, 9) || disk.emmc?.pre_eol === 2 ? 'warning' : null;
}

/** What nobody measured has reached no level. */
function reaches(value: number | null | undefined, level: number): boolean {
  const measured = num(value);
  return measured !== null && measured >= level;
}

/** The router loses power instead of being shut down, by the weekly rule disk_unclean_shutdowns. */
export function losesPower(disk: StorageDisk): boolean {
  const cycles = num(disk.smart?.power_cycles);
  const unclean = num(disk.smart?.unsafe_shutdowns);
  // More of them than power cycles is not a share of anything.
  return cycles !== null && unclean !== null && unclean >= 10 && unclean <= cycles && unclean / cycles >= 0.5;
}

/** A read-only image is full by construction, so the messages leave it out as well (bk_fs_alert_eval). */
export function isImage(fstype: string | null | undefined): boolean {
  return ['squashfs', 'iso9660', 'erofs', 'romfs', 'cramfs'].includes(fstype ?? '');
}

/** The colour of how full a file system is: none until it is nearly full (C-9), then by its monitor's own limit. */
export function fullTone(pct: number | null, limit: number): 'warning' | 'down' | null {
  const tone = metricSeverity(pct, limit);
  return tone === 'up' ? null : tone;
}

/** Lifetime bytes written per day of operation; null when either figure is missing. */
export function writtenPerDay(disk: StorageDisk): number | null {
  const written = num(disk.smart?.written_bytes);
  const hours = num(disk.smart?.power_on_hours);
  if (written === null || hours === null || written < 0 || hours <= 0) return null;
  return (written / hours) * 24;
}

/**
 * What to type on the router to get a missing package. Without a known
 * package manager there is no command to copy, only the package's name.
 */
export function installCommand(
  pkgManager: 'opkg' | 'apk' | string | null | undefined,
  pkg: string,
  t: TranslateFn
): string {
  if (pkgManager === 'opkg') return `opkg update && opkg install ${pkg}`;
  if (pkgManager === 'apk') return `apk add ${pkg}`;
  return t('storage.install_package', { pkg }, `balíček ${pkg}`);
}

/** How long ago the reading the values come from was taken; null when there is none. */
function readingAge(disk: StorageDisk, nowSecs: number, t: TranslateFn): string | null {
  return readingAgo(num(disk.smart?.checked_at), nowSecs, t);
}

/**
 * How long ago a reading was taken, as the whole phrase: "před 3 d",
 * "před chvílí" / "3 d ago", "just now". The bare length went into sentences
 * that put "z" or nothing before it: "Hodnoty jsou z před chvílí", "SMART
 * změřen 3 d". null for no reading.
 */
export function readingAgo(checkedAt: number | null, nowSecs: number, t: TranslateFn): string | null {
  if (checkedAt === null || checkedAt <= 0) return null;
  const secs = Math.max(0, nowSecs - checkedAt);
  if (secs < 120) return t('net.just_now', 'před chvílí');
  const span =
    secs < 7200
      ? `${Math.round(secs / 60)} min`
      : secs < 172800
        ? `${Math.round(secs / 3600)} h`
        : `${Math.round(secs / 86400)} d`;
  return t('storage.reading_ago', { span }, `před ${span}`);
}

/**
 * `diskVerdict`'s sentence with the values it asks for filled in: `{ago}` of
 * the reading the numbers come from, `{cmd}` for the one sentence that names
 * an install command. The same sentence on the Storage card and on the
 * Services tile, so the two can never disagree.
 */
export function verdictSentence(
  disk: StorageDisk,
  pkgManager: 'opkg' | 'apk' | string | null | undefined,
  nowSecs: number,
  t: TranslateFn
): { verdict: DiskVerdict; text: string } {
  const verdict = diskVerdict(disk);
  const params: Record<string, string | number> = {};
  const age = readingAge(disk, nowSecs, t);
  if (age) params.ago = age;
  if (verdict.key === 'storage.smart_not_installed') {
    params.cmd = installCommand(pkgManager, 'smartmontools', t);
  }
  return { verdict, text: t(verdict.key, params, verdict.key) };
}
