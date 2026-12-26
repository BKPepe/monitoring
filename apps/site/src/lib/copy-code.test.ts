// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { addCopyButtons } from './copy-code';

const labels = { copy: 'Copy', copied: 'Copied', failed: 'Copy failed' };

afterEach(() => {
  vi.unstubAllGlobals();
});

const command = (text: string) => {
  document.body.innerHTML = `<div class="code"><pre><code>${text}</code></pre></div>`;
};

describe('tlačítko Kopírovat u příkazu', () => {
  // PA-2: a command that ran out of its box could be copied but not read with
  // a keyboard. It wraps now, so there is nothing to scroll.
  it('dlouhý příkaz se zalomí, a proto ho není potřeba rolovat', () => {
    const css = readFileSync('src/styles/global.css', 'utf8');
    const rule = /\.code pre \{([^}]*)\}/.exec(css)?.[1] ?? '';
    expect(rule).toContain('white-space: pre-wrap');
    expect(rule).toContain('overflow-wrap: anywhere');
    expect(rule).not.toMatch(/overflow-x/);
  });

  it('druhé zavolání druhé tlačítko nepřidá', () => {
    command('crontab -l');
    addCopyButtons(labels);
    addCopyButtons(labels);
    expect(document.querySelectorAll('.copy-code-btn')).toHaveLength(1);
  });

  it('zkopíruje příkaz a řekne to', async () => {
    const writeText = vi.fn(async () => undefined);
    vi.stubGlobal('navigator', { clipboard: { writeText } });
    command('crontab -l');
    addCopyButtons(labels);
    const button = document.querySelector<HTMLButtonElement>('.copy-code-btn')!;
    button.click();
    await vi.waitFor(() => expect(button.textContent).toBe('Copied'));
    expect(writeText).toHaveBeenCalledWith('crontab -l');
  });

  it('nepovedené kopírování řekne na tlačítku, ne jen v konzoli', async () => {
    vi.stubGlobal('navigator', {
      clipboard: {
        writeText: vi.fn(async () => {
          throw new Error('denied');
        }),
      },
    });
    command('crontab -l');
    addCopyButtons(labels);
    const button = document.querySelector<HTMLButtonElement>('.copy-code-btn')!;
    button.click();
    await vi.waitFor(() => expect(button.dataset.state).toBe('failed'));
    expect(button.textContent).toBe('Copy failed');
  });
});
