// @vitest-environment jsdom
import * as React from 'react';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { AgentInstallSteps } from '@/components/agent-install-steps';
import { HeartbeatCard } from '@/components/heartbeat-card';
import { MetricsTokenActions } from '@/components/metrics-token-actions';
import { CommandBlock } from '@/components/router-recommendations';
import { TotpSection } from '@/components/totp-section';
import { ApiAgentsPage } from '@/pages/api-agents';
import { CronJob } from '@/pages/cron-job';
import { DatabaseStep } from '@/pages/setup-database';
import { useCopy } from './use-copy';

/**
 * A browser has a clipboard on https only. On plain http one of the buttons
 * threw, one said "copied" about nothing and the others stayed silent, so the
 * person pasted whatever was there before.
 */
vi.mock('qrcode', () => ({ toDataURL: () => Promise.resolve('data:image/png;base64,AA==') }));
vi.mock('@/api/use-session', () => ({
  useSession: () => ({ session: { authenticated: true, user: { role: 'admin' } }, loading: false, isAdmin: true }),
}));

const json = (body: unknown) => ({ ok: true, status: 200, json: () => Promise.resolve(body) }) as Response;
const CRON = '/usr/bin/php -q /home/x/status/cron.php';
const JOB = 'https://example.test/status/heartbeat.php?token=abc';

const ANSWERS: Record<string, unknown> = {
  totp_setup: { secret: 'ABC', otpauthUri: 'otpauth://totp/x?secret=ABC' },
  totp_confirm: { success: true, recoveryCodes: ['aaaaa-bbbbb', 'ccccc-ddddd'] },
  generate_metrics_token: { success: true, metricsToken: 'abcd1234' },
  heartbeat_info: { monitorId: 6, name: 'Záloha', url: JOB, intervalSecs: 3600, graceSecs: 300, state: 'up' },
  install_cron: { schedule: '* * * * *', command: CRON, crontabLine: `* * * * * ${CRON}`, phpBinaryFound: true },
  install_test_db: { ok: true, database: { tables: 0, users: 0 } },
  install_write_config: {
    written: false,
    message: 'PHP sem nesmí zapisovat.',
    configText: "define('DB_PASS', '__HESLO__');",
    passwordPlaceholder: '__HESLO__',
    fileName: 'config.php',
    directory: '/home/x/status',
  },
  monitors: { monitors: [] },
};

function show(node: React.ReactNode, at = '/') {
  render(
    <LanguageProvider>
      <MemoryRouter initialEntries={[at]}>{node}</MemoryRouter>
    </LanguageProvider>
  );
}
const press = async (name: string) => fireEvent.click(await screen.findByRole('button', { name }));
const type = (placeholder: string, value: string) =>
  fireEvent.change(screen.getByPlaceholderText(placeholder), { target: { value } });

/** Every place that copies: its name, what its button says, what has to be copied, and the way there. */
const PLACES: [string, string, string, () => Promise<void> | void][] = [
  [
    'záložní kódy 2FA',
    'Zkopírovat kódy',
    'aaaaa-bbbbb\nccccc-ddddd',
    async () => {
      show(<TotpSection enabled={false} onChanged={() => {}} />);
      await press('Zapnout 2FA');
      await screen.findByPlaceholderText('123 456');
      type('123 456', '123456');
      await press('Potvrdit a zapnout');
    },
  ],
  [
    'krok instalace agenta',
    'Kopírovat',
    '/opt/bk-agent/agent.sh',
    () => show(<AgentInstallSteps platforms={['shell']} />),
  ],
  [
    'adresa metrik',
    'Kopírovat URL metrik',
    '/status/metrics.php?token=abcd1234',
    async () => {
      show(<MetricsTokenActions configured={false} onGenerated={() => {}} />);
      await press('Aktivovat Prometheus token (1-klik)');
    },
  ],
  ['adresa úlohy', 'Kopírovat', JOB, () => show(<HeartbeatCard monitorId={6} />)],
  ['příkaz doporučení', 'Kopírovat', 'opkg install x', () => show(<CommandBlock command="opkg install x" />)],
  [
    'config.php s heslem',
    'Kopírovat s heslem',
    "define('DB_PASS', 'taj');",
    async () => {
      show(
        <DatabaseStep
          status={{ csrfToken: 't' } as React.ComponentProps<typeof DatabaseStep>['status']}
          lang="cs"
          onDone={() => {}}
        />
      );
      for (const [label, value] of [
        ['Název databáze', 'bk'],
        ['Uživatel databáze', 'bk'],
        ['Heslo databáze', 'taj'],
      ]) {
        fireEvent.change(screen.getByLabelText(new RegExp(label)), { target: { value } });
      }
      await press('Otestovat spojení');
      await press('Uložit config.php');
    },
  ],
  [
    'příkaz pro cPanel',
    'Kopírovat příkaz',
    'cpanel_stats.php',
    () => show(<ApiAgentsPage />, '/api-agents?platform=cpanel'),
  ],
  ['příkaz pro cron', 'Kopírovat', CRON, () => show(<CronJob />)],
];

const clipboard = (writeText?: (text: string) => Promise<void>) =>
  vi.stubGlobal('navigator', { ...navigator, clipboard: writeText && { writeText } });

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const action = new URL(String(input), 'https://example.test').searchParams.get('action') ?? '';
      return json(ANSWERS[action] ?? { success: true, recoveryCodes: ['aaaaa-bbbbb', 'ccccc-ddddd'] });
    })
  );
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('Kopírování do schránky', () => {
  it.each(PLACES)('%s: bez schránky to tlačítko řekne slovy', async (_, name, __, open) => {
    clipboard();
    await open();
    fireEvent.click((await screen.findAllByRole('button', { name }))[0]);
    const failed = await screen.findByRole('button', { name: 'Zkopírujte ručně' });
    expect(failed.textContent).toContain('Zkopírujte ručně');
    expect(screen.queryByText('Zkopírováno')).toBeNull();
  });

  it.each(PLACES)('%s: zkopíruje, co má, a řekne to', async (_, name, text, open) => {
    const writeText = vi.fn(async () => {});
    clipboard(writeText);
    await open();
    fireEvent.click((await screen.findAllByRole('button', { name }))[0]);
    await screen.findByRole('button', { name: 'Zkopírováno' });
    expect(writeText).toHaveBeenCalledOnce();
    expect(String((writeText.mock.calls as unknown[][])[0][0])).toContain(text);
  });

  it('config.php se kopíruje ručně bez hesla, a stránka to řekne', async () => {
    clipboard();
    await PLACES.find(([place]) => place === 'config.php s heslem')![3]();
    await press('Kopírovat s heslem');
    expect(await screen.findByText(/heslo doplňte sami/)).toBeTruthy();
  });

  it('odmítnutý zápis zůstane napsaný do dalšího pokusu, úspěch po dvou vteřinách zmizí', async () => {
    vi.useFakeTimers();
    let allowed = false;
    clipboard(() => (allowed ? Promise.resolve() : Promise.reject(new Error('NotAllowedError'))));
    show(<CommandBlock command="a" />);
    const button = screen.getByRole('button');
    const click = () => act(async () => fireEvent.click(button));
    await click();
    await act(() => vi.advanceTimersByTimeAsync(60_000));
    expect(button.textContent).toBe('Zkopírujte ručně');
    allowed = true;
    await click();
    expect(button.textContent).toBe('Zkopírováno');
    await act(() => vi.advanceTimersByTimeAsync(1_900));
    expect(button.textContent).toBe('Zkopírováno');
    await act(() => vi.advanceTimersByTimeAsync(200));
    expect(button.textContent).toBe('Kopírovat');
  });

  it('z více tlačítek odpoví jen to stisknuté', async () => {
    clipboard();
    function Two() {
      const { copy, copyLabel } = useCopy();
      return ['a', 'b'].map((id) => (
        <button key={id} type="button" onClick={() => void copy(id, id)}>
          {copyLabel(id, id)}
        </button>
      ));
    }
    show(<Two />);
    fireEvent.click(screen.getByRole('button', { name: 'b' }));
    await screen.findByRole('button', { name: 'Zkopírujte ručně' });
    expect(screen.getByRole('button', { name: 'a' })).toBeTruthy();
  });

  // A ninth place with its own writeText would be silent again.
  it('do schránky píše jen tahle funkce', () => {
    const src = join(__dirname, '..');
    const users = (readdirSync(src, { recursive: true }) as string[]).filter(
      (file) =>
        /\.tsx?$/.test(file) && !file.includes('.test.') && readFileSync(join(src, file), 'utf8').includes('.clipboard')
    );
    expect(users).toEqual(['lib/use-copy.ts']);
  });
});
