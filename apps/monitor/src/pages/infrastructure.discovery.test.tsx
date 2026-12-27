// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { AskDialog } from '@/components/ask-dialog';
import { LanguageProvider } from '@/context/language-context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { InfrastructurePage } from './infrastructure';

/**
 * Services an agent found, and monitors whose address the hosting cannot
 * reach. A TeamSpeak imported from its own machine was down from the start
 * (reported by the owner on 27 December 2026).
 */
const json = (body: unknown, status = 200) =>
  ({
    ok: status >= 200 && status < 300,
    status,
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  }) as Response;

const service = (over: Record<string, unknown>) => ({
  sourceMonitorId: 1,
  sourceMonitorName: 'Server',
  sourceHostname: 'donald',
  sourceAssetId: 1,
  name: 'PostgreSQL',
  type: 'postgresql',
  port: 5432,
  target: 'vps.example.org',
  process: 'postgres',
  mode: 'active',
  importBlocked: null,
  confidence: 90,
  evidence: ['process', 'port'],
  missing: [],
  ...over,
});

const monitor = (over: Record<string, unknown>) => ({
  id: 1,
  name: 'Server',
  type: 'vps',
  target: '',
  status: 'up',
  category: 'Servery',
  assetId: 1,
  assetName: 'Server',
  lastCheck: '2026-12-27 10:00:00',
  ...over,
});

/** What the page posted, by action. */
let posted: Record<string, unknown>;

function show(services: unknown[], monitors: unknown[] = [monitor({})], imported: unknown = { success: true, id: 9 }) {
  posted = {};
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const action = new URL(String(input), 'https://status.example.org').searchParams.get('action') ?? '';
      if (init?.method === 'POST') posted[action] = JSON.parse(String(init.body));
      if (action === 'session') {
        return Promise.resolve(
          json({
            authenticated: true,
            user: { id: 1, username: 'a', email: 'a@x.test', role: 'admin' },
            csrfToken: 't',
            loginUrl: '',
          })
        );
      }
      if (action === 'monitors') return Promise.resolve(json({ monitors }));
      if (action === 'discovered_services') return Promise.resolve(json({ services }));
      if (action === 'import_discovered_service') return Promise.resolve(json(imported));
      return Promise.resolve(json({ success: true }));
    })
  );
  render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter initialEntries={['/infrastructure']}>
          <InfrastructurePage />
        </MemoryRouter>
        <AskDialog />
      </TooltipProvider>
    </LanguageProvider>
  );
}

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  vi.stubGlobal(
    'ResizeObserver',
    class {
      observe() {}
      unobserve() {}
      disconnect() {}
    }
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const open = async () =>
  fireEvent.click(await screen.findByRole('button', { name: /Agent: Server/ }, { timeout: 3000 }));

describe('Objevené služby', () => {
  it('kontrola zvenku ukazuje adresu, kontrola agentem proces, a bez procesu nic', async () => {
    show([
      service({}),
      service({
        name: 'TeamSpeak 3',
        type: 'teamspeak',
        port: 10011,
        target: 'donald',
        process: 'ts3server',
        mode: 'agent',
      }),
      service({ name: 'WireGuard', type: 'wireguard', port: 51820, process: null, mode: 'agent' }),
    ]);
    await open();
    expect(screen.getByTitle('Adresa, kterou bude kontrola testovat').textContent).toBe('→ vps.example.org');
    expect(screen.getByTitle('Proces, který bude agent na stroji hlídat').textContent).toBe('→ ts3server');
    expect(screen.queryByText(/→ donald/)).toBeNull();
    expect(screen.getAllByRole('button', { name: 'Sledovat přes agenta' })).toHaveLength(2);
    expect(screen.getAllByText(/→/)).toHaveLength(2);
  });

  it('když se hosting nepřipojí, monitor dostane agent a stránka to řekne', async () => {
    show([service({})], undefined, { success: true, id: 9, agentTookOver: true });
    await open();
    fireEvent.click(screen.getByRole('button', { name: 'Sledovat' }));
    expect((await screen.findByRole('alertdialog')).textContent).toContain(
      'PostgreSQL: z hostingu se na službu nejde připojit, takže ji hlídá agent přímo na stroji.'
    );
    expect(posted.import_discovered_service).toMatchObject({
      mode: 'active',
      process: 'postgres',
      target: 'vps.example.org',
    });
  });

  it('obyčejný import nic neoznamuje', async () => {
    show([service({})]);
    await open();
    fireEvent.click(screen.getByRole('button', { name: 'Sledovat' }));
    await waitFor(() => expect(screen.queryByText('Objevené služby')).toBeNull());
    expect(screen.queryByRole('alertdialog')).toBeNull();
  });
});

describe('Cíl, na který hosting nedosáhne', () => {
  it.each([
    ['teamspeak', 'TeamSpeak', undefined, 'ts3server'],
    ['minecraft', 'Náš svět', undefined, 'java'],
    ['port', 'Kresd DNS', undefined, 'kresd'],
    ['teamspeak', 'TeamSpeak', 'teamspeak-server, sshd', 'teamspeak-server'],
  ])('%s „%s“ se převádí na proces, který na stroji opravdu běží', async (type, name, monitoredProcesses, process) => {
    show(
      [],
      [
        monitor({}),
        monitor({ id: 8, name, type, target: 'donald', status: 'down', unreachableTarget: true, monitoredProcesses }),
      ]
    );
    fireEvent.click(await screen.findByRole('button', { name: 'Převést na kontrolu agentem' }, { timeout: 3000 }));
    const question = within(await screen.findByRole('alertdialog'));
    expect(question.getByLabelText<HTMLInputElement>(/Název procesu/).value).toBe(process);
    fireEvent.click(question.getByRole('button', { name: 'Převést na kontrolu agentem' }));
    await waitFor(() => expect(posted.convert_to_agent_check).toEqual({ id: 8, process }));
  });
});
