import { execFileSync } from 'node:child_process';
import { chmodSync, mkdtempSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
  AGENT_INSTALL_TEXT,
  AGENT_KEY_PLACEHOLDER,
  agentInstallSteps,
  CPANEL_STATS_COMMAND,
  genericInstallTarget,
  type AgentInstallTarget,
} from './agent-install';

const t = (_key: string, params?: Record<string, string | number> | string, fallback?: string) =>
  typeof params === 'string' ? params : (fallback ?? _key);

const target: AgentInstallTarget = {
  apiUrl: 'https://example.test/status/agent_api.php',
  agentKey: 'abc123',
  files: {
    openwrt: 'https://example.test/status/agent_openwrt.sh',
    shell: 'https://example.test/status/agent.sh',
    python: 'https://example.test/status/agent.py',
    windows: 'https://example.test/status/agent.ps1',
    docker: 'https://example.test/status/docker-compose.agent.yml',
  },
};

const all = (platform: Parameters<typeof agentInstallSteps>[0]) =>
  agentInstallSteps(platform, target, t)
    .map((s) => s.command)
    .join('\n');

describe('agentInstallSteps', () => {
  it('puts the OpenWrt config next to the script, with the key and the API address', () => {
    const steps = agentInstallSteps('openwrt', target, t);
    const download = steps.find((s) => s.id === 'download')!.command;
    const config = steps.find((s) => s.id === 'config')!.command;
    expect(download).toContain('-O /usr/bin/agent_openwrt.sh');
    expect(config).toContain('/usr/bin/agent_openwrt.cfg');
    expect(config).toContain('AGENT_KEY="abc123"');
    expect(config).toContain('API_URL="https://example.test/status/agent_api.php"');
    expect(steps.map((s) => s.id)).toEqual(['download', 'config', 'test', 'schedule', 'schedule_check', 'wifi6e']);
  });

  it('keeps agent.cfg in the same folder as agent.sh and agent.py', () => {
    for (const platform of ['shell', 'python'] as const) {
      const text = all(platform);
      expect(text).toContain('/opt/bk-agent/agent.cfg');
      expect(text).toContain(`/opt/bk-agent/${platform === 'shell' ? 'agent.sh' : 'agent.py'}`);
      expect(text).toContain('--verbose');
    }
  });

  it('schedules through crontab, because Turris runs cronie and ignores /etc/crontabs', () => {
    const schedule = agentInstallSteps('openwrt', target, t).find((s) => s.id === 'schedule')!.command;
    expect(schedule).toContain('| crontab -');
    // cronie backs the old crontab up into $HOME/.cache/crontab and creates that
    // directory with one non-recursive mkdir; on a Turris /root/.cache is absent.
    expect(schedule).toContain('mkdir -p "${HOME:-/root}/.cache/crontab"');
    expect(schedule).toContain('crontab -l');
    // Repeating the step must not schedule the agent twice.
    expect(schedule).toContain('grep -v agent_openwrt.sh');
    expect(schedule).not.toContain('/etc/crontabs');
  });

  it('spustí cron až po zápisu crontabu: na čerstvém OpenWrt neběží, dokud je prázdný', () => {
    const lines = agentInstallSteps('openwrt', target, t)
      .find((s) => s.id === 'schedule')!
      .command.split('\n');
    expect(lines[0]).toMatch(/\| crontab -$/);
    // `if`, not `[ … ] && …`: where the service is missing the step must not end in an error.
    expect(lines[1]).toBe('if [ -x /etc/init.d/cron ]; then /etc/init.d/cron enable && /etc/init.d/cron start; fi');
    expect(lines).toHaveLength(2);
  });

  it('balíček navíc nainstaluje správcem, který v systému je (od 25.12 apk)', () => {
    const extra = agentInstallSteps('openwrt', target, t).find((s) => s.id === 'wifi6e')!.command;
    expect(extra).toBe(
      'if command -v apk >/dev/null; then apk update && apk add hostapd-utils; else opkg update && opkg install hostapd-utils; fi'
    );
  });

  it('naplánování nezanechá prázdný crontab, když žádný ještě neexistuje (set -e)', () => {
    // Under `set -e` a failing `crontab -l` (no crontab yet) stopped the subshell
    // before the echo, and `| crontab -` then installed an EMPTY crontab.
    for (const platform of ['openwrt', 'shell', 'python'] as const) {
      const schedule = agentInstallSteps(platform, target, t).find((s) => s.id === 'schedule')!.command;
      expect(schedule).toMatch(/crontab -l 2>\/dev\/null \| grep -v[^|]* .+ \|\| true; echo /);
    }
  });

  it('uses no flag or image the agents do not have', () => {
    for (const platform of ['openwrt', 'shell', 'python', 'windows', 'docker'] as const) {
      const text = all(platform);
      expect(text).not.toMatch(/--server|--key=|bloodkings\/agent|\| iex|\| bash/);
    }
  });

  it('quotes the Windows config lines so a quote in a value cannot break them', () => {
    const steps = agentInstallSteps('windows', { ...target, agentKey: "o'key" }, t);
    expect(steps.find((s) => s.id === 'config')!.command).toContain("'AGENT_KEY=\"o''key\"'");
  });

  it('fills both values into the Docker compose file', () => {
    const text = all('docker');
    expect(text).toContain('STATUS_API_URL: "https://example.test/status/agent_api.php"');
    expect(text).toContain('STATUS_AGENT_KEY: "abc123"');
  });
});

describe('soubor s klíčem agenta čte jen jeho vlastník', () => {
  let dir = '';
  beforeEach(() => {
    dir = mkdtempSync(join(tmpdir(), 'bk-agent-'));
  });
  afterEach(() => rmSync(dir, { recursive: true, force: true }));

  /** Runs the step as the server's administrator would, in a folder of the test. */
  const run = (command: string) =>
    execFileSync('sh', ['-c', `umask 022; cd "$1"; ${command.replaceAll('/opt/bk-agent', dir)}`, 'sh', dir]);
  const mode = (file: string) => (statSync(join(dir, file)).mode & 0o777).toString(8);

  it('na serveru i pro Python, na čerstvém i na dřív čitelném souboru', () => {
    for (const platform of ['shell', 'python'] as const) {
      const config = agentInstallSteps(platform, target, t).find((s) => s.id === 'config')!.command;
      for (const before of [null, 'AGENT_KEY="old"\n']) {
        rmSync(join(dir, 'agent.cfg'), { force: true });
        if (before !== null) {
          writeFileSync(join(dir, 'agent.cfg'), before);
          chmodSync(join(dir, 'agent.cfg'), 0o644);
        }
        run(config);
        expect(mode('agent.cfg')).toBe('600');
        expect(readFileSync(join(dir, 'agent.cfg'), 'utf8')).toBe(
          'API_URL="https://example.test/status/agent_api.php"\nAGENT_KEY="abc123"\nAUTO_UPDATE="1"\n'
        );
      }
    }
  });

  it('i soubor pro Docker, než se do něj klíč napíše', () => {
    const config = agentInstallSteps('docker', target, t).find((s) => s.id === 'config')!.command;
    expect(config).toMatch(/^chmod 600 docker-compose\.agent\.yml && sed -i /);
  });
});

describe('naplánování agenta', () => {
  let dir = '';
  beforeEach(() => {
    dir = mkdtempSync(join(tmpdir(), 'bk-cron-'));
    writeFileSync(
      join(dir, 'crontab'),
      `#!/bin/sh
if [ "$1" = -l ]; then cat "$CRON_FILE" 2>/dev/null || { echo "no crontab" >&2; exit 1; }
else cat > "$CRON_FILE.new" && mv "$CRON_FILE.new" "$CRON_FILE"; fi
`,
      { mode: 0o755 }
    );
  });
  afterEach(() => rmSync(dir, { recursive: true, force: true }));

  /** The step run the way it is pasted, over a crontab of the test. Under `set -e` a failure in it ends it. */
  const run = (platform: Parameters<typeof agentInstallSteps>[0], before: string | null) => {
    const file = join(dir, 'table');
    rmSync(file, { force: true });
    if (before !== null) writeFileSync(file, before);
    // Only the line with the crontab: the second one of OpenWrt starts the cron of the machine.
    const [line] = agentInstallSteps(platform, target, t)
      .find((s) => s.id === 'schedule')!
      .command.split('\n');
    const env = { ...process.env, PATH: `${dir}:${process.env.PATH}`, HOME: dir, CRON_FILE: file };
    for (let i = 0; i < 2; i++) execFileSync('sh', ['-c', `set -e; ${line}`], { env });
    return readFileSync(file, 'utf8');
  };

  it.each([
    ['openwrt', '* * * * * /usr/bin/agent_openwrt.sh >/dev/null 2>&1\n'],
    ['shell', '*/5 * * * * /opt/bk-agent/agent.sh >/dev/null 2>&1\n'],
    ['python', '*/5 * * * * python3 /opt/bk-agent/agent.py >/dev/null 2>&1\n'],
  ] as const)('%s: krok spuštěný dvakrát ho naplánuje jednou a cizí řádky nechá', (platform, own) => {
    const others = [
      '0 3 * * * /usr/local/bin/backup-agent.sh\n',
      '@daily /opt/bk-agent-old/agent.sh\n',
      '@weekly truncate -s 0 /opt/bk-agent/agent.log\n',
    ].join('');
    expect(run(platform, null)).toBe(own);
    expect(run(platform, '')).toBe(own);
    expect(run(platform, others)).toBe(others + own);
    expect(run(platform, own)).toBe(own);
  });

  it('jeden server nemá dva agenty: Python nahradí Bash i obráceně', () => {
    expect(run('python', run('shell', null))).toBe('*/5 * * * * python3 /opt/bk-agent/agent.py >/dev/null 2>&1\n');
    expect(run('shell', run('python', null))).toBe('*/5 * * * * /opt/bk-agent/agent.sh >/dev/null 2>&1\n');
  });
});

describe('skript pro cPanel dostane klíč', () => {
  let dir = '';
  beforeEach(() => {
    dir = mkdtempSync(join(tmpdir(), 'bk-cpanel-'));
    writeFileSync(join(dir, 'wget'), '#!/bin/sh\necho "$@" > "$2"\n', { mode: 0o755 });
  });
  afterEach(() => rmSync(dir, { recursive: true, force: true }));

  /** The commands run the way they are pasted in the website's folder. Returns what they print. */
  const run = () =>
    execFileSync('sh', ['-c', `set -e; umask 022; cd "$1"; ${CPANEL_STATS_COMMAND}`, 'sh', dir], {
      env: { ...process.env, PATH: `${dir}:${process.env.PATH}` },
      encoding: 'utf8',
    });
  const config = () => join(dir, 'cpanel_config.php');

  it('nový klíč vypíše, přečte ho jen vlastník a další stažení skriptu ho nechá', () => {
    const printed = run();
    expect(printed).toMatch(/^<\?php define\('STATS_KEY', '[0-9a-f]{48}'\);\n$/);
    expect(readFileSync(config(), 'utf8')).toBe(printed);
    expect((statSync(config()).mode & 0o777).toString(8)).toBe('600');
    // The source, not a copy that some server runs: asked without its key that one answers 403.
    expect(readFileSync(join(dir, 'cpanel_stats.php'), 'utf8')).toContain('https://raw.githubusercontent.com/');
    expect(run()).toBe(printed);
  });

  it('každý hosting má svůj klíč a prázdný soubor po nezdařeném pokusu ho dostane taky', () => {
    const first = run();
    writeFileSync(config(), '');
    const second = run();
    expect(second).toMatch(/'[0-9a-f]{48}'/);
    expect(second).not.toBe(first);
  });
});

describe('genericInstallTarget', () => {
  it('builds the addresses under /status and marks the key as missing', () => {
    const generic = genericInstallTarget('https://bloodkings.eu/');
    expect(generic.apiUrl).toBe('https://bloodkings.eu/status/agent_api.php');
    expect(generic.files.openwrt).toBe('https://bloodkings.eu/status/agent_openwrt.sh');
    expect(generic.agentKey).toBe(AGENT_KEY_PLACEHOLDER);
  });

  it('vezme zástupný klíč jako parametr (web ho píše anglicky)', () => {
    const site = genericInstallTarget('https://YOUR-DOMAIN', 'YOUR_AGENT_KEY');
    expect(site.agentKey).toBe('YOUR_AGENT_KEY');
    expect(site.apiUrl).toBe('https://YOUR-DOMAIN/status/agent_api.php');
    expect(site.files.docker).toBe('https://YOUR-DOMAIN/status/docker-compose.agent.yml');
  });
});

describe('texty kroků instalace', () => {
  // The website renders the same steps from AGENT_INSTALL_TEXT, the app from
  // its dictionary. Two copies of one sentence drift, so they are compared.
  const dictionary = readFileSync(join(__dirname, '../context/language-context.tsx'), 'utf8');
  const quoted = String.raw`'((?:[^'\\]|\\.)*)'`;

  it('se shodují se slovníkem aplikace v obou jazycích', () => {
    // Once the dictionary spreads the table itself, there is nothing to compare.
    if (dictionary.includes('...AGENT_INSTALL_TEXT')) return;
    const differ: string[] = [];
    for (const [key, text] of Object.entries(AGENT_INSTALL_TEXT)) {
      const entry = new RegExp(
        `^\\s{2}'${key.replace(/\./g, '\\.')}':\\s*\\{\\s*cs:\\s*${quoted},\\s*en:\\s*${quoted},?\\s*\\}`,
        'm'
      ).exec(dictionary);
      if (!entry || entry[1] !== text.cs || entry[2] !== text.en) differ.push(key);
    }
    expect(differ).toEqual([]);
  });

  it('dává aplikaci český text jako fallback a klíč ke slovníku', () => {
    const seen: string[] = [];
    const recording = (key: string, params?: Record<string, string | number> | string) => {
      seen.push(key);
      return typeof params === 'string' ? params : key;
    };
    const titles = agentInstallSteps('openwrt', target, recording).map((s) => s.title);
    expect(titles[0]).toBe(AGENT_INSTALL_TEXT['agent_install.download'].cs);
    expect(seen.every((key) => key in AGENT_INSTALL_TEXT)).toBe(true);
    // Every text the steps use is in the table, on every platform.
    for (const platform of ['openwrt', 'shell', 'python', 'windows', 'docker'] as const) {
      agentInstallSteps(platform, target, recording);
    }
    expect(new Set(seen)).toEqual(new Set(Object.keys(AGENT_INSTALL_TEXT)));
  });
});
