// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { UserAuditLog } from './user-audit-log';

/**
 * The server sends the newest 500 entries. A log that ends there without a
 * word reads as the whole one, and one that did not load must not read as
 * empty: "nobody signed in" is the answer somebody looks for here.
 */
const entry = (id: number, over: Record<string, unknown> = {}) => ({
  id,
  time: '2026-12-29 08:00:00',
  action: 'login_success',
  actor: `ucet-${id}`,
  targetType: null,
  targetId: null,
  description: null,
  ip: null,
  userAgent: null,
  ...over,
});
const entries = (n: number) => Array.from({ length: n }, (_, i) => entry(n - i));

type Answer = { status: number; body: unknown };
const ok = (list: unknown[]): Answer => ({ status: 200, body: { entries: list } });

/** One answer after another, the last one stays. */
function answerInTurn(...answers: Answer[]) {
  const queue = [...answers];
  vi.stubGlobal(
    'fetch',
    vi.fn(() => {
      const { status, body } = queue.length > 1 ? queue.shift()! : queue[0];
      return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) } as Response);
    })
  );
}

const show = () =>
  render(
    <LanguageProvider>
      <UserAuditLog />
    </LanguageProvider>
  );
/** The table and the cards of a phone both stand in the page. */
const seen = (name: string) => screen.queryAllByText(name).length > 0;

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Auditní protokol', () => {
  it('na hranici 500 záznamů řekne, že starší tu nejsou', async () => {
    answerInTurn(ok(entries(500)));
    show();
    expect(await screen.findByText(/nejnovějších 500/)).toBeTruthy();
    // A filter picks from the same 500, so the sentence stays.
    fireEvent.change(screen.getByRole('combobox'), { target: { value: 'destructive' } });
    expect(screen.getByText('0 záznamů')).toBeTruthy();
    expect(screen.getByText(/nejnovějších 500/)).toBeTruthy();
  });

  it('pod hranicí je protokol celý a nic takového netvrdí', async () => {
    answerInTurn(ok(entries(499)));
    show();
    expect(await screen.findByText('499 záznamů')).toBeTruthy();
    expect(screen.queryByText(/nejnovějších/)).toBeNull();
  });

  it.each([
    ['chyba serveru', { status: 500, body: { error: 'x' } }],
    ['odpověď bez seznamu', { status: 200, body: {} }],
  ])('%s není prázdný protokol a jde to zkusit znovu', async (_name, failure) => {
    answerInTurn(failure, ok([entry(7)]));
    show();
    expect((await screen.findByRole('alert')).textContent).toContain('Protokol se nepodařilo načíst.');
    expect(screen.queryByText(/Zatím žádné záznamy/)).toBeNull();
    expect(screen.queryByText('Načítám…')).toBeNull();
    expect(screen.queryByText('0 záznamů')).toBeNull();
    expect(screen.queryByRole('table')).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    await waitFor(() => expect(seen('ucet-7')).toBe(true));
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('nepovedené obnovení nechá, co už bylo načtené', async () => {
    answerInTurn(ok([entry(7)]), { status: 500, body: {} });
    show();
    await waitFor(() => expect(seen('ucet-7')).toBe(true));
    fireEvent.click(screen.getByRole('button', { name: 'Obnovit' }));
    expect(await screen.findByRole('alert')).toBeTruthy();
    expect(seen('ucet-7')).toBe(true);
    expect(screen.getByText('1 záznam')).toBeTruthy();
  });

  it('kdo na něj nemá právo, dostane důvod', async () => {
    answerInTurn({ status: 403, body: {} });
    show();
    expect((await screen.findByRole('alert')).textContent).toContain('Protokol vidí jen administrátor.');
    expect(screen.queryByRole('button', { name: 'Zkusit znovu' })).toBeNull();
  });
});
