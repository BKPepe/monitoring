// @vitest-environment jsdom
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { MetricCorrelationsResponse } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { LanguageProvider } from '@/context/language-context';
import { CorrelationPanel } from './correlation-panel';

/** A page of a year is compared over the last 30 days, and the panel has to say which days it speaks about. */
const answer = (over: Partial<MetricCorrelationsResponse>): MetricCorrelationsResponse => ({
  label: 'CPU',
  samples: 1440,
  minPairs: 10,
  total: 1,
  correlations: [{ key: 'iowait', label: 'IO wait', unit: '%', r: 0.9, pairs: 1440, reason: null }],
  ...over,
});
const show = (data: MetricCorrelationsResponse) =>
  render(
    <MemoryRouter>
      <LanguageProvider>
        <TooltipProvider>
          <CorrelationPanel data={data} detailId={1} monitorId={1} />
        </TooltipProvider>
      </LanguageProvider>
    </MemoryRouter>
  );

afterEach(cleanup);

describe('CorrelationPanel', () => {
  it('speaks of the chosen period when it was compared whole', () => {
    show(answer({ cappedDays: null }));
    expect(screen.getByText(/Spočítáno z 1440 měření, která agent poslal za zvolené období\./)).toBeTruthy();
  });

  it('names the days it could compare when the period is longer than the kept measurements', () => {
    show(answer({ samples: 41000, cappedDays: 30 }));
    expect(screen.getByText(/Spočítáno z 41000 měření, která agent poslal za posledních 30 dní\./)).toBeTruthy();
    expect(screen.queryByText(/za zvolené období/)).toBeNull();
  });

  it('writes the figure with its sign and a decimal comma', () => {
    show(answer({}));
    expect(screen.getByText('+0,90')).toBeTruthy();
    expect(screen.getByTitle('Míra souběhu +0,90')).toBeTruthy();
  });

  it('does not say a year is empty when only its last days are', () => {
    show(answer({ samples: 0, cappedDays: 30, correlations: [], total: 0 }));
    expect(screen.getByText(/Za posledních 30 dní tu nejsou žádná měření/)).toBeTruthy();
  });
});
