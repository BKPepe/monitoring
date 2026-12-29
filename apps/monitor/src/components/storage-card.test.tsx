// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';
import omnia from '@/api/omnia-router.fixture';
import { StorageSummaryPanel } from '@/pages/asset-detail-panels';
import { StorageCard } from './storage-card';

afterEach(cleanup);

const show = (card: React.ReactNode) =>
  render(
    <LanguageProvider>
      <TooltipProvider>{card}</TooltipProvider>
    </LanguageProvider>
  );

/** The colour a meter is filled with, null while it needs nobody. */
const fill = (name: string) => /bg-(warning|down)/.exec(screen.getByRole('meter', { name }).innerHTML)?.[1] ?? null;

const root = { mount: '/', device: '/dev/sda1', fstype: 'ext4', total_kb: 1_000_000, used_kb: 850_000, used_pct: 85 };
const rom = { mount: '/rom', device: '/dev/root', fstype: 'squashfs', total_kb: 4000, used_kb: 4000, used_pct: 100 };
const tmp = { mount: '/tmp', device: 'tmpfs', fstype: 'tmpfs', total_kb: 500_000, used_kb: 5000, used_pct: 1 };

describe('Karta úložiště', () => {
  it.each([
    [95, 'warning'],
    [85, 'down'],
    [101, null],
  ])('oddíl zaplněný z 85 %% má při mezi monitoru %i %% barvu %s', (limit, colour) => {
    show(<StorageCard d={{ filesystems: [root, tmp] }} limit={limit} />);
    expect(fill('/')).toBe(colour);
    expect(fill('/tmp')).toBeNull();
  });

  it('obraz jen pro čtení je plný od výroby, takže nemá měřidlo ani barvu', () => {
    show(<StorageCard d={{ filesystems: [rom, root] }} limit={95} />);
    expect(screen.getByText('jen pro čtení')).toBeTruthy();
    expect(screen.queryByText('100 %')).toBeNull();
    expect(screen.getAllByRole('meter')).toHaveLength(1);
  });

  it('velikosti, procenta i rychlosti mají desetinnou čárku', () => {
    show(
      <StorageCard
        d={{
          filesystems: [{ ...root, total_kb: 41_234_567, used_kb: 36_812_345, used_pct: 91.7 }],
          disk_devices: [{ device: 'vda', read_kbps: 1534.6, write_kbps: 12.4 }],
          top_io_processes: [{ pid: 7, name: 'mariadbd', write_bytes: 3.4 * 1024 ** 3 }],
        }}
        limit={95}
      />
    );
    expect(screen.getByText(/^35,1 GB/).textContent).toBe('35,1 GB / 39,3 GB91,7 %');
    expect(screen.getByRole('meter').getAttribute('aria-valuetext')).toBe('91,7 %');
    for (const shown of ['1,5 MB/s', '12,4 kB/s', '3,4 GB']) expect(screen.getByText(shown)).toBeTruthy();
  });

  it('když agent na oddíly nedostal odpověď, karta to řekne', () => {
    const d = { filesystems: null, storage_disks: [omnia.diskSda] };
    show(<StorageCard d={d} limit={90} />);
    expect(screen.getByText('Připojené oddíly').nextElementSibling?.textContent).toBe('neměřeno');
    cleanup();
    // Everything mounted sits on the listed disk, so there is nothing more to say.
    show(<StorageCard d={{ ...d, filesystems: [root] }} limit={90} />);
    expect(screen.queryByText('Připojené oddíly')).toBeNull();
  });

  it('nepřipojený je oddíl, jen když agent řekl, co připojené je', () => {
    const loose = { ...omnia.diskSda.partitions![0], name: 'sda2', mount: null, used_pct: null };
    const d = { storage_disks: [{ ...omnia.diskSda, partitions: [loose] }] };
    show(<StorageCard d={{ ...d, filesystems: [tmp] }} limit={90} />);
    expect(screen.getByText('nepřipojený')).toBeTruthy();
    cleanup();
    // Not asked, or only the usage of the root came, as from an old agent.
    for (const filesystems of [undefined, null, [{ ...root, fstype: undefined }]]) {
      show(<StorageCard d={{ ...d, filesystems }} limit={90} />);
      expect(screen.queryByText('nepřipojený')).toBeNull();
      cleanup();
    }
  });
});

describe('Úložiště v přehledu', () => {
  const part = omnia.diskSda.partitions![0];
  const disk = {
    ...omnia.diskSda,
    partitions: [
      { ...part, name: 'sda1', mount: '/rom', fstype: 'squashfs', used_pct: 100 },
      { ...part, name: 'sda2', mount: '/', fstype: 'ext4', used_pct: 85 },
    ],
  };
  it.each([
    [95, 'warning'],
    [85, 'down'],
  ])('nejplnější je oddíl, do kterého se zapisuje, a při mezi %i %% má barvu %s', (limit, colour) => {
    show(<StorageSummaryPanel d={{ storage_disks: [disk] }} old={false} limit={limit} onOpen={() => {}} />);
    expect(screen.getByText('85 %')).toBeTruthy();
    expect(fill('Zaplnění')).toBe(colour);
  });
});
