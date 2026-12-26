// @vitest-environment jsdom
import * as React from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { LanguageProvider } from '@/context/language-context';
import { GlobalErrorBoundary } from './routes';

vi.stubGlobal('__APP_VERSION__', '0.0.0-test');

afterEach(cleanup);

it('stránka mimo aplikaci řekne, že se načítá, dokud nedorazí její kód', async () => {
  let arrive: (m: { default: React.ComponentType }) => void = () => {};
  const Page = React.lazy(() => new Promise<{ default: React.ComponentType }>((resolve) => (arrive = resolve)));
  const router = createMemoryRouter([
    {
      path: '/',
      element: (
        <GlobalErrorBoundary>
          <Page />
        </GlobalErrorBoundary>
      ),
    },
  ]);
  render(
    <LanguageProvider>
      <RouterProvider router={router} />
    </LanguageProvider>
  );
  expect((await screen.findByRole('status')).textContent).toBe('Načítám stránku…');

  await act(async () => arrive({ default: () => <p>HOTOVÁ STRÁNKA</p> }));
  expect(await screen.findByText('HOTOVÁ STRÁNKA')).toBeTruthy();
  expect(screen.queryByRole('status')).toBeNull();
});
