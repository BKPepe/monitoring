// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { openAllButton, openFold, watchFolds } from './open-fold';

const isOpen = (id: string) => document.getElementById(id)?.hasAttribute('open');

beforeEach(() => {
  history.replaceState(null, '', '/docs/');
  Element.prototype.scrollIntoView = vi.fn();
  document.body.innerHTML = `
    <button id="all" hidden></button>
    <a id="link" href="#watchdog">odkaz</a>
    <details class="fold" id="heartbeat"><summary>A</summary></details>
    <details class="fold" id="watchdog"><summary>B</summary><p id="inside">text</p></details>`;
});

describe('odkaz na zavřený řádek', () => {
  it('ho otevře, ostatní nechá zavřené', () => {
    openFold('#watchdog');
    expect([isOpen('heartbeat'), isOpen('watchdog')]).toEqual([false, true]);
    expect(Element.prototype.scrollIntoView).toHaveBeenCalledTimes(1);
  });

  it('otevře i řádek, ve kterém cíl je', () => {
    openFold('#inside');
    expect(isOpen('watchdog')).toBe(true);
  });

  it('neznámá nebo rozbitá adresa nic neotevře a nespadne', () => {
    for (const hash of ['', '#', '#nic', '#%', '#%E0%A4%A']) openFold(hash);
    expect([isOpen('heartbeat'), isOpen('watchdog')]).toEqual([false, false]);
  });

  it('funguje při načtení, po změně adresy i při druhém kliknutí na stejný odkaz', async () => {
    history.replaceState(null, '', '/docs/#heartbeat');
    watchFolds();
    expect(isOpen('heartbeat')).toBe(true);
    location.hash = '#watchdog';
    await vi.waitFor(() => expect(isOpen('watchdog')).toBe(true));
    document.getElementById('watchdog')?.removeAttribute('open');
    document.getElementById('link')?.click();
    expect(isOpen('watchdog')).toBe(true);
  });
});

describe('tlačítko, které otevře všechno', () => {
  it('se ukáže až se skriptem, otevře všechno a pak všechno zavře', async () => {
    const button = document.querySelector<HTMLButtonElement>('#all')!;
    expect(button.hidden).toBe(true);
    openAllButton(button, { open: 'Otevřít', close: 'Zavřít' });
    expect([button.hidden, button.textContent]).toEqual([false, 'Otevřít']);
    openFold('#watchdog');
    button.click();
    expect([isOpen('heartbeat'), isOpen('watchdog'), button.textContent]).toEqual([true, true, 'Zavřít']);
    button.click();
    expect([isOpen('heartbeat'), isOpen('watchdog'), button.textContent]).toEqual([false, false, 'Otevřít']);
  });
});
