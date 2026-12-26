// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { everyWhileVisible } from './every-while-visible';

let visibility: DocumentVisibilityState = 'visible';

function show(state: DocumentVisibilityState) {
  visibility = state;
  document.dispatchEvent(new Event('visibilitychange'));
}

beforeEach(() => {
  vi.useFakeTimers();
  visibility = 'visible';
  vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility);
});

afterEach(() => {
  vi.useRealTimers();
  vi.restoreAllMocks();
});

it('na obrazovce běží v pravidelném kroku, na pozadí ne', () => {
  const run = vi.fn();
  const stop = everyWhileVisible(run, 60_000);
  vi.advanceTimersByTime(120_000);
  expect(run).toHaveBeenCalledTimes(2);
  show('hidden');
  vi.advanceTimersByTime(600_000);
  expect(run).toHaveBeenCalledTimes(2);
  stop();
});

it('po návratu dožene zmeškané jednou a hned, jinak čeká na svůj krok', () => {
  const run = vi.fn();
  const stop = everyWhileVisible(run, 60_000);
  show('hidden');
  vi.advanceTimersByTime(30_000);
  show('visible');
  expect(run).not.toHaveBeenCalled();
  show('hidden');
  vi.advanceTimersByTime(300_000);
  show('visible');
  expect(run).toHaveBeenCalledTimes(1);
  show('hidden');
  show('visible');
  expect(run).toHaveBeenCalledTimes(1);
  stop();
});

it('po zastavení se už neozve, ani při návratu na záložku', () => {
  const run = vi.fn();
  const stop = everyWhileVisible(run, 60_000);
  show('hidden');
  vi.advanceTimersByTime(60_000);
  stop();
  show('visible');
  vi.advanceTimersByTime(600_000);
  expect(run).not.toHaveBeenCalled();
});
