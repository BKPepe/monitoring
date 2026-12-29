// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import type { AgentTools, StorageDisk, StorageHistoryDay } from '@/api/types';
import omnia from '@/api/omnia-router.fixture';
import { DiskHealthList } from './disk-health-list';

const json = (body: unknown, ok = true, status = 200) =>
  ({ ok, status, json: () => Promise.resolve(body) }) as Response;

function renderList(props: {
  disks: StorageDisk[] | null | undefined;
  tools?: AgentTools | null;
  writeRates?: Record<string, number | null>;
  monitorId?: number | null;
  limit?: number;
  mounts?: boolean;
}) {
  return render(
    <LanguageProvider>
      <DiskHealthList {...props} />
    </LanguageProvider>
  );
}

const sda = omnia.diskSda;

/** A day of the reader's calendar as the history writes it, `ago` days before today. */
function dayAgo(ago: number): string {
  const day = new Date();
  day.setDate(day.getDate() - ago);
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${day.getFullYear()}-${pad(day.getMonth() + 1)}-${pad(day.getDate())}`;
}

/** Opens the history of the Omnia's disk, with these days in it. */
function openHistory(daily: Partial<StorageHistoryDay>[]) {
  const history = structuredClone(omnia.storageHistory);
  const day = history.disks[0].daily[0];
  history.disks[0].daily = daily.map((d) => ({ ...day, ...d }));
  vi.stubGlobal(
    'fetch',
    vi.fn(() => Promise.resolve(json(history)))
  );
  renderList({ disks: [sda], monitorId: 6 });
  fireEvent.click(screen.getByText('Historie disku'));
}

const GIB = 1073741824;

describe('DiskHealthList', () => {
  afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
  });

  it('the Omnia disk shows its temperature with the limit of its class', () => {
    renderList({ disks: [sda] });
    expect(screen.getByText('67 °C')).toBeTruthy();
    // SATA SSD, so the limit is 70 °C - the same number the weekly rule uses.
    expect(screen.getByText('limit 70 °C')).toBeTruthy();
  });

  it('the power cycles say how many of them ended uncleanly', () => {
    renderList({ disks: [sda] });
    expect(screen.getByText('230')).toBeTruthy();
    expect(screen.getByText('z toho 227 nečistých vypnutí').className).toContain('text-warning');
    cleanup();
    // One in four is no router without a shutdown.
    renderList({ disks: [{ ...sda, smart: { ...sda.smart!, unsafe_shutdowns: 58 } }] });
    expect(screen.getByText('z toho 58 nečistých vypnutí').className).not.toContain('text-warning');
  });

  it('the wear of a disk is coloured from the level the weekly report warns at', () => {
    for (const [wear, colour] of [
      [40, null],
      [85, 'text-warning'],
      [95, 'text-down'],
    ] as const) {
      renderList({ disks: [{ ...sda, smart: { ...sda.smart!, wear_pct: wear, wear_source: null } }] });
      const shown = screen.getByText(new RegExp(`${wear} %`));
      expect(/text-(warning|down)/.exec(shown.className)?.[0] ?? null).toBe(colour);
      cleanup();
    }
  });

  it('a counter the disk reports is listed with its value', () => {
    renderList({ disks: [sda] });
    expect(screen.getByText('Vadné bloky za běhu')).toBeTruthy();
    expect(screen.getByText('3')).toBeTruthy();
  });

  it('a disk that never tested itself says so instead of showing a zero', () => {
    renderList({ disks: [sda] });
    expect(screen.getByText('Vlastní test disku se nikdy nespustil')).toBeTruthy();
    expect(screen.queryByText('Vlastní testy v protokolu: 0')).toBeNull();
  });

  it('a counter the disk does not report is left out, not drawn as zero', () => {
    renderList({ disks: [sda] });
    // media_errors and available_spare_pct are null on an ATA disk.
    expect(screen.queryByText('Chyby média')).toBeNull();
    expect(screen.queryByText('Rezervní kapacita')).toBeNull();
  });

  it('a missing smartctl shows the command for this router`s package manager', () => {
    const disk: StorageDisk = { ...sda, smart: { state: 'not_installed' } };
    renderList({ disks: [disk], tools: omnia.agentTools });
    expect(screen.getByText(/opkg update && opkg install smartmontools/)).toBeTruthy();
  });

  it('a sleeping disk says how old the values it shows are', () => {
    const now = Math.floor(Date.now() / 1000);
    const disk: StorageDisk = { ...sda, smart: { ...sda.smart!, state: 'standby', checked_at: now - 3 * 86400 } };
    renderList({ disks: [disk] });
    // R308: the whole phrase - it read "Hodnoty jsou z 3 d", and "z před chvílí".
    expect(screen.getByText(/Disk spí – SMART se nečetl.*Hodnoty jsou z měření před 3 d\./)).toBeTruthy();
    expect(screen.getByText('SMART změřen před 3 d')).toBeTruthy();
    // The last reading is still shown: it is what the disk last said, not nothing.
    expect(screen.getByText('67 °C')).toBeTruthy();
  });

  it('a sleeping disk that failed its last reading is still failing', () => {
    const disk: StorageDisk = { ...sda, smart: { ...sda.smart!, state: 'standby', passed: false } };
    renderList({ disks: [disk] });
    expect(screen.getByText(/SMART hlásí selhání/)).toBeTruthy();
  });

  it('a pending first reading shows no temperature at all, never 0 °C', () => {
    renderList({ disks: [omnia.diskSdaPending] });
    expect(screen.getByText(/SMART se čte poprvé/)).toBeTruthy();
    expect(screen.getByText('neměřeno')).toBeTruthy();
    expect(screen.queryByText('0 °C')).toBeNull();
  });

  it('no disks, an unreadable list and an old agent are three different texts', () => {
    const { unmount } = renderList({ disks: [] });
    expect(screen.getByText('Router nehlásí žádný disk.')).toBeTruthy();
    unmount();

    const second = renderList({ disks: null });
    expect(screen.getByText('Seznam disků se na routeru nepodařilo přečíst.')).toBeTruthy();
    second.unmount();

    renderList({ disks: undefined });
    expect(screen.getByText('Zdraví disků posílá agent 0.1.7 a novější.')).toBeTruthy();
  });

  it('the lifetime write names its source and the average per day', () => {
    renderList({ disks: [sda] });
    expect(screen.getByText('420 GB')).toBeTruthy();
    expect(screen.getByText('(hlásí disk, atribut 241)')).toBeTruthy();
    // 420 GiB over 24750 h is about 0.4 GiB a day.
    expect(screen.getByText(/průměrně 417 MB denně za celou dobu provozu/)).toBeTruthy();
  });

  it('the current write rate comes from disk_devices, matched by device name', () => {
    renderList({ disks: [sda], writeRates: { sda: 2048 } });
    expect(screen.getByText('2 MB/s')).toBeTruthy();
    cleanup();
    renderList({ disks: [sda], writeRates: { sda: 1536 } });
    expect(screen.getByText('1,5 MB/s')).toBeTruthy();
  });

  it('an eMMC shows both life codes as ranges and the reserve-block state', () => {
    const emmc: StorageDisk = {
      ...sda,
      name: 'mmcblk0',
      transport: 'emmc',
      emmc: { life_a: 2, life_b: 1, pre_eol: 1 },
      smart: { state: 'not_applicable' },
    };
    renderList({ disks: [emmc] });
    const line = screen.getByText('Opotřebení eMMC: 10–20 % (typ A), 0–10 % (typ B) · rezervní bloky v normě');
    expect(line.className).toContain('text-muted-foreground');
    cleanup();
    renderList({ disks: [{ ...emmc, emmc: { life_a: 11, life_b: 1, pre_eol: 1 } }] });
    expect(screen.getByText(/^Opotřebení eMMC/).className).toContain('text-down');
    cleanup();
    renderList({ disks: [{ ...emmc, emmc: { life_a: 2, life_b: 1, pre_eol: 3 } }] });
    expect(screen.getByText(/rezervní bloky téměř vyčerpané/).className).toContain('text-down');
  });

  it('the history is asked for only when a reader opens it', async () => {
    const fetchMock = vi.fn((_input: RequestInfo | URL) => Promise.resolve(json(omnia.storageHistory)));
    vi.stubGlobal('fetch', fetchMock);

    renderList({ disks: [sda], monitorId: 6 });
    expect(fetchMock).not.toHaveBeenCalled();

    fireEvent.click(screen.getByText('Historie disku'));
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    expect(String(fetchMock.mock.calls[0]?.[0])).toContain('action=storage_history&monitor_id=6&days=90');
  });

  it('a failed history says so and never leaves an empty chart behind', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(() => Promise.resolve(json({ error: 'boom' }, false, 500)))
    );
    renderList({ disks: [sda], monitorId: 6 });
    fireEvent.click(screen.getByText('Historie disku'));
    await waitFor(() => expect(screen.getByText('Historii disku se nepodařilo načíst.')).toBeTruthy());
  });

  it('a failed history can be asked again without reloading the page', async () => {
    let fail = true;
    const fetchMock = vi.fn(() =>
      Promise.resolve(fail ? json({ error: 'boom' }, false, 500) : json(omnia.storageHistory))
    );
    vi.stubGlobal('fetch', fetchMock);
    renderList({ disks: [sda], monitorId: 6 });
    fireEvent.click(screen.getByText('Historie disku'));
    await waitFor(() => expect(screen.getByText('Historii disku se nepodařilo načíst.')).toBeTruthy());
    fail = false;
    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(screen.queryByText('Historii disku se nepodařilo načíst.')).toBeNull());
  });

  it('a counter that has not moved for days says so once the history is loaded', async () => {
    openHistory(['2026-09-21', '2026-09-20', '2026-09-19', '2026-09-18'].map((day) => ({ day })));
    // runtime_bad_blocks is 3 on every one of the four days.
    await waitFor(() => expect(screen.getByText('beze změny 4 dny')).toBeTruthy());
    // A counter at zero gets no such note: it never had anything to hold.
    expect(screen.queryAllByText('beze změny 4 dny')).toHaveLength(1);
  });

  it('the days a counter holds are those of the calendar, also over a silent router', async () => {
    openHistory([
      { day: '2026-09-21' },
      { day: '2026-09-20' },
      { day: '2026-09-02' },
      { day: '2026-09-01', runtimeBadBlocks: 2 },
    ]);
    // Three days were stored, twenty have passed since it moved.
    await waitFor(() => expect(screen.getByText('beze změny 20 dní')).toBeTruthy());
  });

  it('a history without a single value says so instead of opening into nothing', async () => {
    openHistory([{ tempMax: null, hostWrittenBytes: null, wearPct: null }]);
    await waitFor(() => expect(screen.getByText('Zatím žádné měření.')).toBeTruthy());
  });

  it('the daily writes chart is named for a day, not for the disk`s life (R299)', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(() => Promise.resolve(json(omnia.storageHistory)))
    );
    renderList({ disks: [sda], monitorId: 6 });
    fireEvent.click(screen.getByText('Historie disku'));
    const details = screen.getByText('Historie disku').closest('details') as HTMLElement;
    await waitFor(() => expect(details.textContent).toContain('Zapsáno za den'));
    expect(details.textContent).not.toContain('Zapsáno za život disku');
  });

  it('the 7-day write average marks a day a router restart cut short', async () => {
    openHistory([
      { day: dayAgo(1), hostWrittenBytes: GIB, hostWrittenPartial: true },
      { day: dayAgo(2), hostWrittenBytes: 3 * GIB, hostWrittenPartial: false },
    ]);
    await waitFor(() => expect(screen.getByText(/za 7 dní průměrně 2 GB denně/)).toBeTruthy());
    expect(screen.getByText(/den neúplný \(restart routeru\)/)).toBeTruthy();
  });

  it('the 7-day write average takes the last seven days, and not the one that is not over yet', async () => {
    openHistory([
      // Early in the day.
      { day: dayAgo(0), hostWrittenBytes: GIB / 4 },
      { day: dayAgo(1), hostWrittenBytes: GIB },
      { day: dayAgo(7), hostWrittenBytes: 3 * GIB },
      // From before the router fell silent for a while.
      { day: dayAgo(8), hostWrittenBytes: 90 * GIB },
      { day: dayAgo(30), hostWrittenBytes: 90 * GIB },
    ]);
    await waitFor(() => expect(screen.getByText(/za 7 dní průměrně 2 GB denně/)).toBeTruthy());
  });

  it('sizes, writes and shares are written with a decimal comma', async () => {
    const partitions = [{ ...sda.partitions![0], size_bytes: 7.25 * GIB, used_pct: 19.4 }];
    const smart = { ...sda.smart!, written_bytes: 1.5 * 1024 * GIB, power_on_hours: 24 * 1000 };
    const history = structuredClone(omnia.storageHistory);
    history.disks[0].daily = [{ ...history.disks[0].daily[0], day: dayAgo(1), hostWrittenBytes: 1.7 * GIB }];
    vi.stubGlobal(
      'fetch',
      vi.fn(() => Promise.resolve(json(history)))
    );
    const { container } = renderList({ disks: [{ ...sda, size_bytes: 14.5 * GIB, partitions, smart }], monitorId: 6 });
    fireEvent.click(screen.getByText('Historie disku'));
    expect(await screen.findByText(/^za 7 dní průměrně 1,7 GB denně/)).toBeTruthy();
    const text = container.textContent!.replace(/\s/g, ' ');
    for (const shown of ['14,5 GB', '1,5 TB', 'průměrně 1,54 GB denně', '7,25 GB', '19,4 %'])
      expect(text).toContain(shown);
  });

  it('the partitions of the disk are listed with how full they are', () => {
    renderList({ disks: [sda] });
    expect(screen.getByText('/')).toBeTruthy();
    expect(screen.getByText('19 %')).toBeTruthy();
  });

  it('a partition says how full it is by its monitor`s limit, and nothing it does not know', () => {
    const part = { name: 'sda1', size_bytes: 120033075200, mount: '/srv', fstype: 'ext4', used_pct: 92 };
    const show = (partition: Partial<typeof part> & { mount?: string | null }, more = {}) => {
      renderList({ disks: [{ ...sda, partitions: [{ ...part, ...partition } as typeof part] }], ...more });
      const text = document.body.textContent ?? '';
      const meter = screen.queryByRole('meter');
      const colour = /bg-(warning|down)/.exec(meter?.innerHTML ?? '')?.[1] ?? null;
      cleanup();
      return { text, meter: meter !== null, colour };
    };
    expect(show({})).toMatchObject({ meter: true, colour: 'down' });
    expect(show({}, { limit: 98 })).toMatchObject({ meter: true, colour: 'warning' });
    // Full by construction, so it has no meter and no colour.
    const image = show({ mount: '/rom', fstype: 'squashfs', used_pct: 100 });
    expect(image).toMatchObject({ meter: false });
    expect(image.text).toContain('jen pro čtení');
    expect(image.text).not.toContain('100 %');
    // Without the list of what is mounted nobody knows that this one is not.
    const loose = { mount: null, used_pct: null } as unknown as Partial<typeof part>;
    expect(show(loose).text).toContain('nepřipojený');
    expect(show(loose, { mounts: false }).text).toContain('neměřeno');
    expect(show(loose, { mounts: false }).text).not.toContain('nepřipojený');
  });
});
