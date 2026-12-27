import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { UPGRADE_STEPS } from './upgrade-steps';
import { releaseUrls, versionCommitUrl } from './version';

const read = (path: string) => readFileSync(join(__dirname, path), 'utf8');

describe('Odkazy na GitHub podle verze', () => {
  it('běžící verze vede na svůj commit, bez něj na repozitář', () => {
    expect(versionCommitUrl('0.1.0 (abc1234)')).toBe('https://github.com/BKPepe/monitoring/commit/abc1234');
    expect(versionCommitUrl('0.1.0')).toBe('https://github.com/BKPepe/monitoring');
  });

  it('nová verze vede na své poznámky a na ZIP, na který se ptal server', () => {
    const php = read('../../../status/update_notice.php');
    const server = (name: string) => php.match(new RegExp(`const ${name} = '([^']+)'`))?.[1];
    expect(server('BK_RELEASES')).toMatch(/^https:/);
    expect(releaseUrls('v0.1.7-alpha')).toEqual({
      notes: `${server('BK_RELEASES')}/tag/v0.1.7-alpha`,
      zip: `${server('BK_RELEASES')}/download/v0.1.7-alpha/${server('BK_RELEASE_ZIP')}`,
    });
  });
});

describe('Postup přechodu na novou verzi', () => {
  it('v aplikaci zní stejně jako na webu', () => {
    const entry = read('../context/language-context.tsx').match(
      /'update\.steps': \{\s*cs: '([^']*)',\s*en: '([^']*)',/
    );
    expect(entry?.slice(1)).toEqual([UPGRADE_STEPS.cs, UPGRADE_STEPS.en]);
  });
});
