// @vitest-environment jsdom
import * as React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import omnia from '@/api/omnia-router.fixture';
import { requestReauth } from '@/api/reauth';
import type { Domain } from '@/api/types';
import { AskDialog } from '@/components/ask-dialog';
import { ReauthDialog } from '@/components/reauth-dialog';
import { MuteDialog } from '@/components/router-recommendations';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WanBottleneckCard } from '@/components/wan-bottleneck-card';
import { useDomains, WebsiteDomain } from '@/components/website-domain';
import { LanguageProvider } from '@/context/language-context';
import { ask } from '@/lib/ask';
import { UsersPage } from '@/pages/users';

/**
 * A click beside a window threw away the form in it, and on a phone the strip
 * above the panel was enough. Four windows guarded themselves, these did not.
 */
vi.mock('@/api/use-session', () => ({
  useSession: () => ({
    session: { authenticated: true, user: { id: 1, username: 'admin', role: 'admin' }, csrfToken: 't' },
    loading: false,
    isAdmin: true,
  }),
}));

const domain: Domain = {
  name: 'example.cz',
  monitorIds: [1],
  state: 'ended',
  endsOn: '2026-12-24',
  daysLeft: -4,
  watched: true,
  yearly: false,
  registry: 'no_answer',
};
const answers: Record<string, unknown> = {
  users: { users: [] },
  monitors: { monitors: [] },
  domains: { alertDays: 30, domains: [domain] },
  wan_bottleneck: omnia.wanBottleneck,
};

function Website() {
  return <WebsiteDomain monitorId={1} domains={useDomains(true)} isAdmin />;
}

const show = (what: React.ReactNode) =>
  render(
    <LanguageProvider>
      <TooltipProvider>
        <MemoryRouter>{what}</MemoryRouter>
      </TooltipProvider>
    </LanguageProvider>
  );
const press = async (name: string | RegExp) => fireEvent.click(await screen.findByRole('button', { name }));

/** The window listens only after the click that opened it is over, and it waits for a whole click. */
async function clickBeside() {
  await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
  fireEvent.pointerDown(document.body);
  fireEvent.pointerUp(document.body);
  fireEvent.click(document.body);
  await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
}

beforeEach(() => {
  vi.stubGlobal('localStorage', { getItem: () => null, setItem: () => {}, removeItem: () => {} });
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const body = answers[/action=(\w+)/.exec(String(input))?.[1] ?? ''] ?? {};
      return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) } as Response);
    })
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Kliknutí vedle okna', () => {
  const forms: [string, string, () => Promise<void>][] = [
    [
      'nový uživatel',
      'novacek',
      async () => {
        show(<UsersPage />);
        await press('Nový uživatel');
      },
    ],
    [
      'konec registrace domény',
      '2027-12-24',
      async () => {
        show(<Website />);
        await press(/example\.cz/);
      },
    ],
    [
      'rychlost tarifu',
      '321',
      async () => {
        show(<WanBottleneckCard monitorId={6} />);
        await press(/tarif/);
      },
    ],
    [
      'ztlumené doporučení',
      'je to schválně',
      async () => {
        show(
          <MuteDialog
            monitorId={6}
            item={{ key: 'x', title: 'Doporučení' } as React.ComponentProps<typeof MuteDialog>['item']}
            onClose={cleanup}
            onSaved={() => {}}
          />
        );
      },
    ],
    [
      'potvrzení hesla',
      'moje-heslo',
      async () => {
        show(<ReauthDialog />);
        act(() => void requestReauth());
      },
    ],
    [
      'otázka s polem',
      'ts3server',
      async () => {
        show(<AskDialog />);
        act(() => void ask({ text: 'Který proces?', action: 'Uložit', field: { label: 'Proces' } }));
      },
    ],
  ];

  it.each(forms)('nezahodí, co je rozepsané: %s', async (_name, typed, open) => {
    await open();
    const field = await waitFor(() => {
      const first = document.querySelector<HTMLInputElement>('[role$="dialog"] :is(input, textarea)');
      if (!first) throw new Error('the window is not open');
      return first;
    });
    fireEvent.change(field, { target: { value: typed } });
    await clickBeside();
    expect([field.isConnected, field.value]).toEqual([true, typed]);
    // Escape is a decision, as is the cross.
    fireEvent.keyDown(field, { key: 'Escape' });
    await waitFor(() => expect(field.isConnected).toBe(false));
  });

  it('okno bez polí zavře jako dřív', async () => {
    show(<AskDialog />);
    let answer: unknown;
    act(() => void ask({ text: 'Smazat?', action: 'Smazat' }).then((a) => (answer = a)));
    await screen.findByRole('alertdialog');
    await clickBeside();
    await waitFor(() => expect([screen.queryByRole('alertdialog'), answer]).toEqual([null, null]));
  });
});
