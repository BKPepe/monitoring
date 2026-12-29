// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { ApiAgentsPage } from './api-agents';

/**
 * The list of agents says who reports through an agent. A failed request is not
 * an empty fleet, and a monitor's type or name does not make it an agent.
 */
vi.mock('@/api/use-session', () => ({
  useSession: () => ({
    session: { authenticated: true, user: { id: 1, username: 'admin', role: 'admin' }, csrfToken: 't' },
    loading: false,
    isAdmin: true,
  }),
}));

const json = (body: unknown, status = 200) =>
  ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) }) as Response;

function show(monitors: () => Response) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) =>
      Promise.resolve(String(input).includes('action=monitors') ? monitors() : json({}))
    )
  );
  render(
    <LanguageProvider>
      <MemoryRouter>
        <ApiAgentsPage />
      </MemoryRouter>
    </LanguageProvider>
  );
}

const monitor = (id: number, name: string, type: string, extra: Record<string, unknown> = {}) => ({
  id,
  name,
  type,
  status: 'up',
  ...extra,
});

describe('API a agenti: seznam agentů', () => {
  afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
  });

  it('selhané načtení není „žádní agenti“', async () => {
    show(() => json({ error: 'database_unavailable' }, 500));
    expect(await screen.findByText('Seznam agentů se nepodařilo načíst.')).toBeTruthy();
    expect(screen.queryByText(/Žádní registrovaní agenti/)).toBeNull();
  });

  it('po selhání jde seznam načíst znovu, bez obnovení stránky', async () => {
    let fail = true;
    show(() =>
      fail ? json({ error: 'database_unavailable' }, 500) : json({ monitors: [monitor(1, 'Router doma', 'openwrt')] })
    );
    const retry = await screen.findByRole('button', { name: 'Zkusit znovu' });
    fail = false;
    fireEvent.click(retry);
    expect(await screen.findByText('Router doma')).toBeTruthy();
    expect(screen.queryByText('Seznam agentů se nepodařilo načíst.')).toBeNull();
  });

  it('adresa je s portem, a kdo žádnou nemá, tomu se nepíše „Cíl:“ bez cíle', async () => {
    show(() =>
      json({
        monitors: [
          monitor(1, 'Herní server', 'minecraft', {
            agentLastSeen: 1_790_000_000,
            target: 'mc.example.test',
            port: 25570,
          }),
          monitor(2, 'Router doma', 'openwrt', { target: '', os: 'OpenWrt 25.12' }),
        ],
      })
    );
    const card = async (name: string) => (await screen.findByText(name)).closest('.bg-inset')?.textContent ?? '';
    expect(await card('Herní server')).toContain('OS: — · Cíl: mc.example.test:25570');
    expect(await card('Router doma')).toContain('OS: OpenWrt 25.12');
    expect(await card('Router doma')).not.toContain('Cíl');
  });

  it('„aktuální verze“ jen tehdy, když je s čím porovnat', async () => {
    show(() =>
      json({
        monitors: [
          monitor(1, 'Aktuální', 'openwrt', { details: { agent_version: '0.1.13' }, agentLatestVersion: '0.1.13' }),
          monitor(2, 'Starý', 'openwrt', {
            details: { agent_version: '0.1.12' },
            agentLatestVersion: '0.1.13',
            agentUpdateAvailable: '0.1.13',
          }),
          monitor(3, 'Neznámo', 'openwrt', { details: { agent_version: '0.1.11' } }),
        ],
      })
    );
    expect(await screen.findByText(/v0\.1\.13 \(aktuální verze\)/)).toBeTruthy();
    expect(screen.getByText(/v0\.1\.12 \(neaktuální/)).toBeTruthy();
    expect(screen.getByText('v0.1.11')).toBeTruthy();
  });

  it('vypnutá samočinná aktualizace agenta je volba, ne chyba', async () => {
    show(() =>
      json({
        monitors: [
          monitor(1, 'Router', 'openwrt', {
            details: { agent_version: '0.1.15', auto_update: 0 },
            agentLatestVersion: '0.1.15',
          }),
        ],
      })
    );
    expect(await screen.findByText('Všichni agenti aktuální')).toBeTruthy();
    expect(screen.getByText('Auto-updates: Vypnuto')).toBeTruthy();
  });

  it('aktualizace, která se nepovedla, pošle pro důvod na stránku zařízení', async () => {
    show(() =>
      json({
        monitors: [
          monitor(7, 'Router', 'openwrt', {
            details: { agent_version: '0.1.17', auto_update: 1 },
            agentLatestVersion: '0.1.18',
            agentUpdateAvailable: '0.1.18',
            agentUpdateFailed: true,
          }),
        ],
      })
    );
    expect(await screen.findByText(/Agent se zkusil aktualizovat sám, ale nepovedlo se to\./)).toBeTruthy();
    expect(screen.queryByText(/Agent se má aktualizovat sám/)).toBeNull();
    expect(screen.getByRole('link', { name: 'Důvod je na stránce zařízení' }).getAttribute('href')).toBe(
      '/infrastructure/7'
    );
  });

  it('starý agent: kdo se aktualizuje sám, a komu se nová verze stahuje ručně', async () => {
    const old = (id: number, name: string, auto: unknown) =>
      monitor(id, name, 'openwrt', {
        details: { agent_version: '0.1.12', auto_update: auto },
        agentLatestVersion: '0.1.15',
        agentUpdateAvailable: '0.1.15',
      });
    show(() => json({ monitors: [old(1, 'Sám', 1), old(2, 'Ručně', 0), old(3, 'Neví se', undefined)] }));
    const text = async (name: string) =>
      (await screen.findByText(name)).closest('.bg-inset')?.textContent ?? `karta ${name} chybí`;
    expect(await text('Sám')).toContain('Agent se má aktualizovat sám.');
    expect(await text('Sám')).not.toContain('Novou verzi stáhněte ručně.');
    for (const name of ['Ručně', 'Neví se']) {
      expect(await text(name)).toContain('na serveru je připravená v0.1.15. Novou verzi stáhněte ručně.');
      expect(await text(name)).not.toContain('Agent se má aktualizovat sám.');
    }
  });

  it('aktivní je agent, který hlásí, ne monitor ve stavu up (R295)', async () => {
    show(() =>
      json({
        monitors: [
          monitor(1, 'Router bez WAN', 'openwrt', { status: 'down', agentSilent: false }),
          monitor(2, 'Tichý server', 'vps', { status: 'up', agentSilent: true }),
          monitor(3, 'Nikdy nehlásil', 'vps', { status: 'unknown', agentSilent: null }),
        ],
      })
    );
    const pill = async (name: string) =>
      ((await screen.findByText(name)).closest('div.flex') as HTMLElement).textContent ?? '';
    expect(await pill('Router bez WAN')).toContain('Aktivní');
    expect(await pill('Tichý server')).toContain('Neaktivní');
    expect(await pill('Nikdy nehlásil')).toContain('Aktivita neznámá');
  });

  it('agent je, kdo se hlásí; typ TS/MC ani jméno z něj agenta nedělá', async () => {
    show(() =>
      json({
        monitors: [
          monitor(1, 'Router doma', 'openwrt'),
          monitor(2, 'TeamSpeak s agentem', 'teamspeak', { agentLastSeen: '2026-11-05 10:00:00' }),
          monitor(3, 'TeamSpeak bez agenta', 'teamspeak'),
          monitor(4, 'Minecraft', 'minecraft'),
          monitor(5, 'donald.example', 'web'),
          monitor(6, 'router-status', 'web'),
          // Figures of a hosting come from a script the server asks, no agent sends them.
          monitor(7, 'Web s cPanelem', 'web', { details: { cpanel_stats: { disk: { percent: 41 } } } }),
        ],
      })
    );
    expect(await screen.findByText('Router doma')).toBeTruthy();
    expect(screen.getByText('TeamSpeak s agentem')).toBeTruthy();
    for (const name of ['TeamSpeak bez agenta', 'Minecraft', 'donald.example', 'router-status', 'Web s cPanelem']) {
      expect(screen.queryByText(name)).toBeNull();
    }
  });
});
