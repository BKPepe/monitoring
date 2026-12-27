// @vitest-environment jsdom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';

import { MinecraftCard } from '@/components/minecraft-card';
import { LanguageProvider } from '@/context/language-context';

afterEach(cleanup);

const show = (d: Record<string, unknown>) =>
  render(
    <LanguageProvider>
      <MinecraftCard d={d} status="up" />
    </LanguageProvider>
  );

describe('MinecraftCard TPS', () => {
  it.each([
    [undefined, /Doplňte RCON port a heslo/],
    ['connect', /K RCON portu se monitoring nepřipojí/],
    ['password', /Server heslo k RCON odmítl/],
    ['answer', /Přes RCON server TPS nevrátil/],
  ])('says why it has none (%s)', (tps_error, words) => {
    show({ players_online: 3, players_max: 20, tps_error });
    expect(screen.getByText(words)).toBeTruthy();
    if (tps_error) expect(screen.queryByText(/Doplňte RCON port a heslo/)).toBeNull();
  });

  it('shows the values without any advice', () => {
    show({ tps_1m: 20, tps_5m: 19.9, tps_15m: 18.5, tps_error: null });
    expect(screen.getByText('18.5')).toBeTruthy();
    expect(screen.queryByText(/RCON/)).toBeNull();
  });
});
