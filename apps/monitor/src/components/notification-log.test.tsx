// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';
import { NotificationLog } from './notification-log';

/**
 * The card on a monitor's detail - the view the owner read when "storage
 * recovered" was listed as an outage alert, green, while nothing arrived.
 */
vi.mock('@/api/use-session', () => ({
  useSession: () => ({ session: { authenticated: true }, loading: false, isAdmin: true }),
}));

const entry = (over: Record<string, unknown>) => ({
  id: 1,
  kind: 'alert',
  alertTone: 'bad',
  status: 'down',
  channel: 'email',
  recipient: 'admin@example.com',
  ok: true,
  delivery: 'sent',
  error: null,
  atIso: new Date().toISOString(),
  ...over,
});

function serve(entries: unknown[]) {
  vi.stubGlobal(
    'fetch',
    vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ entries }) } as Response))
  );
}

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('NotificationLog', () => {
  it('obnovení je obnovení a nepotvrzený WhatsApp to řekne i s důvodem', async () => {
    serve([
      entry({
        id: 3,
        channel: 'whatsapp',
        alertTone: 'good',
        status: 'storage_recovered',
        delivery: 'unknown',
        error: 'CallMeBot 210: queued to be sent later',
      }),
      entry({ id: 2, channel: 'email', alertTone: 'good', status: 'storage_recovered', delivery: 'sent' }),
      entry({ id: 1, channel: 'whatsapp', delivery: 'failed', ok: false, error: 'CallMeBot 208: Account paused' }),
    ]);
    render(
      <LanguageProvider>
        <NotificationLog monitorId={2} />
      </LanguageProvider>
    );

    expect(await screen.findByText('Nepotvrzeno: CallMeBot 210: queued to be sent later')).toBeTruthy();
    expect(screen.getAllByText('WhatsApp')).toHaveLength(2);
    expect(screen.getByText('E-mail')).toBeTruthy();
    expect(screen.getAllByText('Obnovení')).toHaveLength(2);
    expect(screen.getAllByText('Výstraha výpadku')).toHaveLength(1);
    expect(screen.getByText('CallMeBot 208: Account paused')).toBeTruthy();
    // Both counts are in the header: a failure and an unconfirmed message.
    expect(screen.getByText('1 neodesláno')).toBeTruthy();
    expect(screen.getByText('1 nepotvrzeno')).toBeTruthy();
  });

  it('u společné zprávy řekne, o kolika monitorech byla', async () => {
    const web = (id: number) => ({ id, name: `Web ${id}` });
    serve([
      entry({ id: 3, monitors: [web(2), web(3), web(4)] }),
      // The other one was deleted since.
      entry({ id: 2, monitors: [web(2)] }),
      entry({ id: 1, monitors: [] }),
    ]);
    render(
      <LanguageProvider>
        <NotificationLog monitorId={2} />
      </LanguageProvider>
    );

    expect(await screen.findByText('společná zpráva o 3 monitorech')).toBeTruthy();
    expect(screen.getAllByText(/společná zpráva/)).toHaveLength(1);
  });

  it('řádek ze staršího serveru bez výsledku se nebarví jako odeslaný', async () => {
    serve([
      {
        id: 5,
        kind: 'alert',
        status: 'down',
        channel: 'whatsapp',
        recipient: null,
        ok: true,
        error: null,
        atIso: new Date().toISOString(),
      },
    ]);
    render(
      <LanguageProvider>
        <NotificationLog monitorId={2} />
      </LanguageProvider>
    );

    expect(await screen.findByText('Nepotvrzeno')).toBeTruthy();
    expect(screen.getByText('1 nepotvrzeno')).toBeTruthy();
  });

  /** One answer after another, the last one stays. */
  function answerInTurn(...answers: { status: number; body: unknown }[]) {
    const queue = [...answers];
    vi.stubGlobal(
      'fetch',
      vi.fn(() => {
        const { status, body } = queue.length > 1 ? queue.shift()! : queue[0];
        return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) } as Response);
      })
    );
  }
  const log = (monitorId = 2) => (
    <LanguageProvider>
      <NotificationLog monitorId={monitorId} />
    </LanguageProvider>
  );

  it.each([
    ['chyba serveru', { status: 500, body: { error: 'Protokol nejde přečíst.' } }, /Protokol nejde přečíst\./],
    ['odpověď bez seznamu', { status: 200, body: {} }, /nepodařilo načíst/],
  ])('%s se řekne a jde to zkusit znovu, karta jen tak nezmizí', async (_name, failure, said) => {
    answerInTurn(failure, { status: 200, body: { entries: [entry({ id: 9, recipient: 'nekdo@example.com' })] } });
    render(log());

    expect((await screen.findByRole('alert')).textContent).toMatch(said);
    expect(screen.getByText('Odeslané notifikace')).toBeTruthy();
    expect(screen.queryByText(/o tomhle monitoru nic není/)).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Zkusit znovu' }));
    expect(await screen.findByText(/nekdo@example\.com/)).toBeTruthy();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('prázdný protokol netvrdí, kolik dní zpátky sahá', async () => {
    serve([]);
    render(log());
    expect((await screen.findByText(/o tomhle monitoru nic není/)).textContent).not.toMatch(/\d/);
  });

  it('u dalšího monitoru nezůstanou zprávy toho předchozího', async () => {
    answerInTurn(
      { status: 200, body: { entries: [entry({ id: 9, recipient: 'prvni@example.com' })] } },
      { status: 500, body: {} }
    );
    const { rerender } = render(log(2));
    await screen.findByText(/prvni@example\.com/);
    rerender(log(3));
    // At once, not only when the other answer comes.
    expect(screen.queryByText(/prvni@example\.com/)).toBeNull();
    expect(await screen.findByRole('alert')).toBeTruthy();
  });
});
