// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { dicts } from '../i18n';
import { changelogHtml } from './changelog';
import type { Release } from './github';

const words = dicts.cs.changelog.releases;
const release = (tag: string, extra: Partial<Release> = {}): Release => ({
  tag,
  title: tag,
  date: '2026-12-26',
  body: 'Druhé vydání.\n\n- první\n- druhé',
  url: `https://github.com/BKPepe/monitoring/releases/tag/${tag}`,
  ...extra,
});

function show(...args: Parameters<typeof changelogHtml>): HTMLElement {
  document.body.innerHTML = changelogHtml(...args);
  return document.body;
}

describe('seznam vydání', () => {
  it('nejnovější je otevřené, starší zavřená, a u každého je datum a odkaz', () => {
    const page = show({ releases: [release('v0.1.1'), release('v0.1.0')], readOn: null }, words, 'cs');
    const lines = [...page.querySelectorAll('details')];
    expect(lines.map((line) => line.hasAttribute('open'))).toEqual([true, false]);
    expect(lines.map((line) => line.querySelector('summary')?.textContent)).toEqual([
      'v0.1.126. 12. 2026',
      'v0.1.026. 12. 2026',
    ]);
    expect(lines[0].querySelectorAll('li')).toHaveLength(2);
    expect(lines[0].querySelector('a')?.getAttribute('href')).toBe(
      'https://github.com/BKPepe/monitoring/releases/tag/v0.1.1'
    );
  });

  it('vydání s vlastním názvem ukáže i svou značku', () => {
    const page = show({ releases: [release('v0.2.0', { title: 'Zima' })], readOn: null }, words, 'cs');
    expect(page.querySelector('summary h3')?.textContent).toBe('Zima');
    expect(page.querySelector('summary span')?.textContent).toBe('v0.2.0 · 26. 12. 2026');
  });

  it('žádné vydání, výpadek a starší seznam jsou tři různé odpovědi', () => {
    expect(show({ releases: [], readOn: null }, words, 'cs').textContent).toBe(words.none);
    const failed = show(null, words, 'cs');
    expect(failed.querySelector('[role="alert"]')?.textContent).toBe(words.error);
    const old = show({ releases: [release('v0.1.1')], readOn: '2026-12-24' }, words, 'cs');
    expect(old.querySelector('.age')?.textContent).toContain('24. 12. 2026');
    expect(old.querySelectorAll('details')).toHaveLength(1);
  });

  it('adresa v textu je odkaz a tečka za větou do ní nepatří', () => {
    const body =
      'The guide is at https://example.org/download/#server.\n\n' +
      '**Full Changelog**: https://example.org/compare/v1...v2?a=1&b=2 (see "https://example.org/x")';
    const page = show({ releases: [release('v1', { body })], readOn: null }, words, 'en');
    const text = page.querySelector('.text');
    expect([...(text?.querySelectorAll('a') ?? [])].map((a) => [a.getAttribute('href'), a.textContent])).toEqual([
      ['https://example.org/download/#server', 'https://example.org/download/#server'],
      ['https://example.org/compare/v1...v2?a=1&b=2', 'https://example.org/compare/v1...v2?a=1&b=2'],
      ['https://example.org/x', 'https://example.org/x'],
    ]);
    expect(text?.querySelector('strong')?.textContent).toBe('Full Changelog');
    expect(text?.textContent).toBe(body.replaceAll('**', '').replace('\n\n', ''));
  });

  it('příkaz ve zpětných apostrofech je kód a osamělý apostrof zůstane', () => {
    const body = '**After the update**\n\n- Run `chmod 600 /opt/<agent>.cfg` once, then `agent.sh`. A lone ` stays.';
    const page = show({ releases: [release('v1', { body })], readOn: null }, words, 'en');
    const text = page.querySelector('.text');
    expect([...(text?.querySelectorAll('li code') ?? [])].map((code) => code.textContent)).toEqual([
      'chmod 600 /opt/<agent>.cfg',
      'agent.sh',
    ]);
    expect(text?.querySelector('li')?.textContent).toBe(
      'Run chmod 600 /opt/<agent>.cfg once, then agent.sh. A lone ` stays.'
    );
  });

  it('co přišlo z GitHubu, se nevykreslí jako HTML', () => {
    const page = show(
      {
        releases: [release('v1', { title: '<img src=x>', body: '<b>x</b>', url: '"><script>x</script>', date: null })],
        readOn: null,
      },
      words,
      'cs'
    );
    expect(page.querySelector('img, b, script')).toBeNull();
    expect(page.querySelector('summary h3')?.textContent).toBe('<img src=x>');
  });

  it('odkaz na vydání je jen na webovou adresu', () => {
    const urls = [
      'javascript:alert(1)',
      'JavaScript:alert(1)',
      ' javascript:alert(1)',
      'data:text/html,<script>alert(1)</script>',
      'http://github.com/BKPepe/monitoring',
      '//example.org',
      undefined,
    ];
    const releases = urls.map((url) => release('v1', { url: url as string }));
    const page = show({ releases, readOn: null }, words, 'cs');
    expect(page.querySelectorAll('details')).toHaveLength(urls.length);
    expect(page.querySelectorAll('a')).toHaveLength(0);
  });
});
