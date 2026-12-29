import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { cs } from '../i18n/cs';
import { en } from '../i18n/en';

/**
 * The site may only claim what the product does. i18n.test.ts guards the
 * dictionaries, this guards every page and component too. Each word below
 * once marked a claim the code never backed. A new occurrence has to come
 * with the feature, and then the word leaves this list.
 */
const UNBACKED = [
  /\bmacOS\b/i, // no macOS agent
  /\bSQLite\b/i, // the server stores in MySQL/MariaDB
  /\bEditor\b|\bRead-only role/i, // two roles: admin and user
  /dual-stack/i,
  /\bLTS\b|\b2 years\b|\b2 roky\b|dva roky/i, // no long-term support promise exists
  /100 ?% open[- ]source/i, // R317: the bundled PHPMailer is LGPL-2.1, not MIT
  /isolated cach|čtou z cache|cache targets|oddělenou cache/i, // R312: the public status answer is not served from a cache of its own
  /status (page|stránk)[^.]*(custom|own|vlastní) (sub)?dom/i, // a status page has its own slug, not its own domain
  /target, code, and response latency/i, // R312: an alert carries name, state, time and error
  /každá stránka má SVG odznak|each page has an SVG badge/i, // R313: the badge has no page parameter
  /IP adresy a chybové stavy nikdy/i, // R315: alerts and the IP location lookups do leave the server
];

/**
 * Traces of the old install paths: a server image that was never published,
 * timings nobody measured, a systemd unit no agent installs, and commands
 * that download from or register against the author's own server. The one server guide is InstallServer.astro, the
 * agent steps come from the app's agent-install.ts.
 */
const OLD_INSTALL = [
  /bkpepe\/monitoring:latest/i,
  /60 seconds|60 sekund|under two minutes|in seconds/i,
  /journalctl|systemctl|etc\/systemd/,
  /bloodkings\.eu\/status/,
];

/**
 * Every address outside that the server's code knows, and how the documentation
 * names it under "where your data goes". The page says "nowhere else", so a new
 * address needs its line there first. A pair is the Czech and the English way
 * to say it. null is a channel for alerts, which the page covers by one line,
 * or no request at all.
 */
const ASKED_OUTSIDE: Record<string, string | [string, string] | null> = {
  'accounts.google.com': 'Google',
  'api.callmebot.com': null,
  'api.github.com': 'GitHub',
  'api.pushover.net': null,
  'api.smsbrana.cz': null,
  'api.telegram.org': null,
  'api.twilio.com': null,
  'data.iana.org': 'IANA',
  'discord.com': 'Discord',
  'events.pagerduty.com': null,
  'github.com': ['jestli vyšla nová verze', 'whether a new version is out'],
  'gitlab.com': 'GitLab',
  'ip-api.com': 'ip-api.com',
  'ipapi.co': 'ipapi.co',
  'oauth2.googleapis.com': 'Google',
  't.me': null, // the link that opens a bot, only a person's browser goes there
  'www.googleapis.com': 'Google',
  'www.w3.org': null, // the namespace of an SVG and of a feed
};

/** ICMP and UDP only where the site says it has none. */
const PROBES = /\bICMP\b|\bUDP\b/;
const NEGATED = /\bno\b|\bnot\b|žádný|ani|neumí/i;

const SRC = fileURLToPath(new URL('..', import.meta.url));
const REPO = fileURLToPath(new URL('../../../../', import.meta.url));

function sources(dir: string): string[] {
  return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const path = join(dir, entry.name);
    if (entry.isDirectory()) return sources(path);
    return /\.(astro|ts|js)$/.test(entry.name) && !entry.name.includes('.test.') ? [path] : [];
  });
}

/** Lines of code and copy; comments explain what was removed, so they may name it. */
function lines(text: string): { n: number; line: string }[] {
  return text
    .split('\n')
    .map((line, i) => ({ n: i + 1, line }))
    .filter(({ line }) => !/^\s*(\/\/|\*|\/\*|<!--)/.test(line));
}

describe('web tvrdí jen to, co produkt umí', () => {
  const files = sources(SRC).map((path) => ({ path: path.slice(SRC.length), text: readFileSync(path, 'utf8') }));
  const hits = (patterns: RegExp[]) =>
    files.flatMap((f) =>
      lines(f.text).flatMap(({ n, line }) =>
        patterns.some((re) => re.test(line)) ? [`${f.path}:${n}: ${line.trim()}`] : []
      )
    );

  it('prohledá stránky, komponenty i slovníky', () => {
    expect(files.some((f) => f.path.startsWith('pages/cs/'))).toBe(true);
    expect(files.some((f) => f.path.startsWith('components/'))).toBe(true);
    expect(files.some((f) => f.path.startsWith('i18n/'))).toBe(true);
  });

  it('žádné nepodložené schopnosti', () => {
    expect(hits(UNBACKED)).toEqual([]);
  });

  it('jediný návod k instalaci, bez stop starých cest', () => {
    expect(hits(OLD_INSTALL)).toEqual([]);
  });

  it('ICMP a UDP jen tam, kde web říká, že je nemá', () => {
    const probes = files.flatMap((f) =>
      lines(f.text).flatMap(({ n, line }) =>
        PROBES.test(line) && !NEGATED.test(line) ? [`${f.path}:${n}: ${line.trim()}`] : []
      )
    );
    expect(probes).toEqual([]);
  });

  it('licence MIT, kterou web uvádí, v repozitáři opravdu je', () => {
    expect(files.some((f) => /\bMIT\b/.test(f.text))).toBe(true);
    const license = join(REPO, 'LICENSE');
    expect(existsSync(license)).toBe(true);
    expect(readFileSync(license, 'utf8')).toMatch(/^MIT License/);
  });

  it('odstup běhů bez CRON_KEY je v návodu stejný jako v kódu', () => {
    const code = readFileSync(join(REPO, 'apps/status/cron_check.php'), 'utf8');
    const seconds = /^const BK_CRON_OPEN_GAP = (\d+);$/m.exec(code)?.[1];
    expect(seconds).toBeDefined();
    const page = (path: string) => files.find((f) => f.path === path)?.text;
    expect(page('pages/docs.astro')).toContain(`at most one every ${seconds} seconds`);
    expect(page('pages/cs/docs.astro')).toContain(`nejvýš jednou za ${seconds} sekund`);
  });

  // R314: only agent.sh and the OpenWrt agent register with a token.
  it('registraci tokenem nikde neslibuje Windows ani Dockeru', () => {
    expect(hits([/(token|regist)[^.;:|]*\b(Windows|Docker)\b/i])).toEqual([]);
  });

  it('co server posílá ven, je v dokumentaci celé', () => {
    const status = join(REPO, 'apps/status');
    const known = readdirSync(status)
      .filter((name) => name.endsWith('.php'))
      .flatMap((name) => lines(readFileSync(join(status, name), 'utf8')))
      .flatMap(({ line }) => [...line.matchAll(/https?:\/\/([a-z0-9][a-z0-9.-]*\.[a-z]{2,})/gi)].map((m) => m[1]));
    expect([...new Set(known)].sort()).toEqual(Object.keys(ASKED_OUTSIDE).sort());

    const missing = [cs, en].map(({ docs }, lang) => {
      const said = docs.data.items.join(' ');
      return Object.values(ASKED_OUTSIDE)
        .map((name) => (Array.isArray(name) ? name[lang] : name))
        .filter((name) => name !== null && !said.includes(name));
    });
    expect(missing).toEqual([[], []]);
  });

  // The dictionaries drop this claim once the visit counter is on
  // (site-facts.test.ts). Written anywhere else it would stay and be false.
  it('že web nic nenačítá od třetích stran, tvrdí jen slovníky', () => {
    const claims = hits([/no third-party requests|nothing from third parties|(nenačítá od|požadavky na) třetí/i]);
    expect(claims.filter((claim) => !/^i18n\/(en|cs)\.ts:/.test(claim))).toEqual([]);
  });

  // R317: the pages called it all open source under MIT while the bundled
  // PHPMailer is LGPL-2.1. Where the install page names the licence, it
  // names the third-party notices too (pages.test.ts looks at the page).
  it('soubor s licencemi třetích stran, na který web odkazuje, v repozitáři je', () => {
    expect(existsSync(join(REPO, 'THIRD_PARTY_NOTICES.md'))).toBe(true);
  });
});
