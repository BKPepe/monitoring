// @vitest-environment jsdom
import { afterEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { LanguageProvider } from '@/context/language-context';

vi.mock('@/api/use-session', () => ({ useSession: () => ({ session: { authenticated: true } }) }));

import { ProcessTop } from './process-top';

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

it('průměr a špička procesu mají desetinnou čárku, u procesoru i u paměti', async () => {
  const row = (avg: number, max: number) => ({
    name: 'mariadbd',
    avg,
    max,
    samples: 288,
    lastSeenIso: '2026-12-29T09:00:00Z',
  });
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string) => {
      const processes = [url.includes('kind=ram') ? row(1320.4, 1502.3) : row(18.4, 97.3)];
      return new Response(JSON.stringify({ enabled: true, processes }));
    })
  );
  render(
    <LanguageProvider>
      <ProcessTop monitorId={4} />
    </LanguageProvider>
  );
  expect(await screen.findByText('prům. 18,4 %')).toBeTruthy();
  expect(screen.getByText('špička 97,3 %')).toBeTruthy();
  fireEvent.click(screen.getByRole('button', { name: 'Paměť' }));
  expect(await screen.findByText('prům. 1 320 MB')).toBeTruthy();
  expect(screen.getByText('špička 1 502 MB')).toBeTruthy();
});
