// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import type { ApiMonitor } from '@/api/app-api';
import { CollectionIssuesBanner } from './collection-issues-banner';

type Issue = NonNullable<ApiMonitor['collectionIssues']>[number];

function renderBanner(issues: Issue[]) {
  const monitor = { id: 6, name: 'Turris Omnia', collectionIssues: issues } as unknown as ApiMonitor;
  return render(
    <LanguageProvider>
      <CollectionIssuesBanner monitors={[monitor]} />
    </LanguageProvider>
  );
}

/** The five types release 0.1.7 adds (CORE 3.6, contract X15, gap G42). */
const RELEASE_TYPES: [string, string][] = [
  ['smart_probe_stuck', 'Čtení SMART'],
  ['smart_read_failing', 'SMART disku'],
  ['storage_list_dropped', 'Podrobnosti routeru'],
  ['ingest_dropped', 'Ukládání hlášení'],
  ['reports_missing', 'Minutová hlášení'],
  ['type_unchecked', 'Kontroly dostupnosti'],
];

describe('CollectionIssuesBanner', () => {
  afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
  });

  it('writes the time an issue started in the page language, not always in Czech (R303)', () => {
    vi.stubGlobal('localStorage', { getItem: (k: string) => (k === 'bk_lang' ? 'en' : null), setItem: () => {} });
    renderBanner([
      { type: 'agent_silent', message: 'The agent has not reported for 51 minutes', since: '2026-11-05T12:00:00' },
    ]);
    expect(screen.getByText(/05\/11\/2026/)).toBeTruthy();
    expect(screen.queryByText(/5\. 11\. 2026/)).toBeNull();
  });

  it('names the kind of every new collection issue next to the server sentence', () => {
    for (const [type, label] of RELEASE_TYPES) {
      renderBanner([{ type, message: `zpráva ze serveru (${type})`, since: null }]);
      expect(screen.getByText(label), type).toBeTruthy();
      expect(screen.getByText(`zpráva ze serveru (${type})`), type).toBeTruthy();
      cleanup();
    }
  });

  it('keeps the labels of the three older types', () => {
    renderBanner([
      { type: 'cpanel_stats', message: 'Sběr cPanel statistik selhává', since: null },
      { type: 'agent_silent', message: 'Agent nehlásí data už 51 minut', since: null },
      { type: 'checks_stalled', message: 'Kontroly dostupnosti neběží už 12 minut', since: null },
    ]);
    expect(screen.getByText('Statistiky cPanel')).toBeTruthy();
    expect(screen.getByText('Agent')).toBeTruthy();
    expect(screen.getByText('Kontroly dostupnosti')).toBeTruthy();
  });

  it('names a report the server could not read, apart from a silent agent', () => {
    renderBanner([
      {
        type: 'report_unreadable',
        message: 'Agent hlásí, ale jeho hlášení není platný JSON (Syntax error)',
        since: null,
      },
    ]);
    expect(screen.getByText('Formát hlášení')).toBeTruthy();
    expect(screen.queryByText('Agent')).toBeNull();
  });

  it('tells a command stuck in the kernel apart from a collector that ran out of time', () => {
    // Agent 0.1.15: the stuck one matters to the crash hunt (a held call is
    // what a router may last report before it goes quiet), so it must not
    // read as a routine timeout.
    renderBanner([
      {
        type: 'collector_stuck',
        message: 'Podle posledního hlášení visí na routeru příkaz zaseknutý v jádře: wifi (phy0-ap0).',
        since: null,
      },
      { type: 'collector_timeout', message: 'Agent na routeru nestihl nebo vynechal: df_root.', since: null },
    ]);
    expect(screen.getByText('Zaseknutý příkaz')).toBeTruthy();
    expect(screen.getByText('Nedoběhlý sběr')).toBeTruthy();
    expect(screen.getByText(/wifi \(phy0-ap0\)/)).toBeTruthy();
  });

  it('still shows a type it does not know, instead of swallowing the row', () => {
    // The server may add a type before the app does; the loud banner is the
    // point, the chip is the extra.
    renderBanner([{ type: 'something_new', message: 'Něco se nesbírá', since: null }]);
    expect(screen.getByText('Něco se nesbírá')).toBeTruthy();
    expect(screen.getByText(/Výpadek sběru dat/)).toBeTruthy();
  });

  it('renders nothing while collection is healthy', () => {
    const { container } = renderBanner([]);
    expect(container.textContent).toBe('');
  });
});
