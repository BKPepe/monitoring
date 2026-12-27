import { readFileSync } from 'node:fs';
import { experimental_AstroContainer as AstroContainer } from 'astro/container';
import { describe, expect, it } from 'vitest';
import AgentSelector from '../components/AgentSelector.astro';
// Straight from the app, not through ./agent-install: the test must not
// share the code it checks.
import {
  AGENT_INSTALL_TEXT,
  agentInstallSteps,
  genericInstallTarget,
  type AgentPlatform,
} from '../../../monitor/src/lib/agent-install';
import { APP_LABELS } from './agent-install';

/** The site's tabs and the app platform each one shows. A Raspberry Pi runs the Bash agent, its name is on that tab. */
const TABS: [string, AgentPlatform][] = [
  ['linux', 'shell'],
  ['openwrt', 'openwrt'],
  ['windows', 'windows'],
  ['docker', 'docker'],
];
/** The scripts as they are in the agents' repository, the reader's server only in the settings. */
const RAW = 'https://raw.githubusercontent.com/BKPepe/monitoring-agent/main/vps-agent';
const target = {
  ...genericInstallTarget('https://YOUR-DOMAIN', 'YOUR_AGENT_KEY'),
  files: {
    openwrt: `${RAW}/agent_openwrt.sh`,
    shell: `${RAW}/agent.sh`,
    python: `${RAW}/agent.py`,
    windows: `${RAW}/agent.ps1`,
    docker: `${RAW}/docker-compose.agent.yml`,
  },
};

/** The app's t(), answering from the shared table in one language. */
const translator = (lang: 'en' | 'cs') => (key: string) =>
  (AGENT_INSTALL_TEXT as Record<string, { cs: string; en: string }>)[key][lang];

/** Astro escapes & < > " ' in text; the page shows the unescaped text. */
const unescape = (html: string) =>
  html
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&#39;/g, "'")
    .replace(/&amp;/g, '&');

async function render(lang: 'en' | 'cs') {
  const container = await AstroContainer.create();
  return container.renderToString(AgentSelector, { props: { lang } });
}

interface RenderedStep {
  id: string;
  title: string;
  command: string;
  note?: string;
}

/** Every tab's install steps as the page renders them, read back from the HTML. */
function renderedSteps(html: string): Map<string, RenderedStep[]> {
  const panels = new Map<string, RenderedStep[]>();
  const panelPattern = /<div[^>]*role="tabpanel"[^>]*id="panel-([a-z]+)"[^>]*>([\s\S]*?)<\/ol>/g;
  for (const [, tab, body] of html.matchAll(panelPattern)) {
    const steps: RenderedStep[] = [];
    for (const [, id, li] of body.matchAll(/<li[^>]*data-step-id="([a-z0-9_]+)"[^>]*>([\s\S]*?)<\/li>/g)) {
      const title = /<p[^>]*data-step-title[^>]*>([\s\S]*?)<\/p>/.exec(li)?.[1];
      const command = /<code[^>]*data-step-command[^>]*>([\s\S]*?)<\/code>/.exec(li)?.[1];
      const note = /<p[^>]*data-step-note[^>]*>([\s\S]*?)<\/p>/.exec(li)?.[1];
      steps.push({
        id,
        title: unescape((title ?? '').trim()),
        command: unescape(command ?? ''),
        ...(note === undefined ? {} : { note: unescape(note.trim()) }),
      });
    }
    panels.set(tab, steps);
  }
  return panels;
}

describe('instalace agenta na webu', () => {
  for (const lang of ['en', 'cs'] as const) {
    it(`vykreslí přesně kroky z agentInstallSteps() pro každou záložku (${lang})`, async () => {
      const panels = renderedSteps(await render(lang));
      expect([...panels.keys()]).toEqual(TABS.map(([tab]) => tab));
      for (const [tab, platform] of TABS) {
        const expected = agentInstallSteps(platform, target, translator(lang)).map((step) => ({
          id: step.id,
          title: step.title,
          command: step.command,
          ...(step.note === undefined ? {} : { note: step.note }),
        }));
        expect(panels.get(tab), tab).toEqual(expected);
      }
    });
  }

  it('registrace je poziční a míří na adresu serveru, jen pro Bash a OpenWrt', async () => {
    const html = unescape(await render('en'));
    expect(html).toContain('id="agent-register"');
    expect(html).toContain('id="agent-trouble"');
    expect(html).toContain(
      '/opt/bk-agent/agent.sh --register YOUR_REGISTRATION_TOKEN https://YOUR-DOMAIN/status/agent_api.php'
    );
    expect(html).toContain(
      '/usr/bin/agent_openwrt.sh --register YOUR_REGISTRATION_TOKEN https://YOUR-DOMAIN/status/agent_api.php'
    );
    expect(html).not.toMatch(/agent\.py --register|agent\.ps1 --register/);
  });

  // R137: the agent keeps .refused, .prev and loglines-off next to itself,
  // and the uninstall left them behind.
  // The owner asked for it: the source of the script first, and no
  // YOUR-DOMAIN before the settings, the one place it belongs to.
  it('zdrojový kód je nad postupem a skript se stahuje právě z něj', async () => {
    for (const lang of ['en', 'cs'] as const) {
      const html = unescape(await render(lang));
      for (const [tab] of TABS) {
        const panel = html.slice(html.indexOf(`id="panel-${tab}"`));
        const steps = panel.slice(panel.indexOf('<ol'), panel.indexOf('</ol>'));
        const above = panel.slice(0, panel.indexOf('<ol'));
        const files = [
          ...above.matchAll(/href="https:\/\/github\.com\/BKPepe\/monitoring-agent\/blob\/main\/vps-agent\/([^"]+)"/g),
        ].map((m) => m[1]);
        expect(files.length, `${lang} ${tab}`).toBeGreaterThan(0);
        for (const file of files) expect(steps, `${lang} ${tab}`).toContain(`${RAW}/${file}`);
        const download = /data-step-id="download"[\s\S]*?<\/li>/.exec(steps)?.[0] ?? '';
        expect(download, `${lang} ${tab}`).not.toBe('');
        expect(download, `${lang} ${tab}`).not.toContain('YOUR-DOMAIN');
        // The settings are where the reader's own address goes, and it is said there.
        expect(/data-step-id="config"[\s\S]*?<\/li>/.exec(steps)?.[0], `${lang} ${tab}`).toMatch(
          /<code>YOUR_AGENT_KEY<\/code>|<code[^>]*>YOUR_AGENT_KEY<\/code>/
        );
      }
      expect(html.slice(0, html.indexOf('role="tabpanel"')), lang).not.toContain('YOUR-DOMAIN');
    }
  });

  // R325: the version next to the source comes from the same files the steps
  // download (the worker reads them from there), so it is what the reader gets.
  it('verze se čte ze stejného místa, odkud se skript stahuje', async () => {
    const worker = readFileSync(new URL('../../../worker/src/agent-versions.ts', import.meta.url), 'utf8');
    expect(worker).toContain(`AGENT_SOURCE_BASE = '${RAW}/'`);
    expect(await render('cs')).toMatch(/<dt[^>]*>Verze<\/dt>/);
    expect(await render('en')).toMatch(/<dt[^>]*>Version<\/dt>/);
  });

  it('odinstalace na OpenWrt smaže i soubory, které si agent vede vedle sebe', async () => {
    const html = unescape(await render('en'));
    expect(html).toContain('/usr/bin/agent_openwrt.sh.*');
    expect(html).toContain('/usr/bin/agent_openwrt.loglines-off');
  });

  it('nestahuje ani neregistruje proti produkci autora a neslibuje systemd', async () => {
    for (const lang of ['en', 'cs'] as const) {
      expect(await render(lang), lang).not.toMatch(/bloodkings\.eu\/status|journalctl|systemd/);
    }
    // The link opens the source, not a copy on some instance.
    expect(await render('en')).toContain(
      'href="https://github.com/BKPepe/monitoring-agent/blob/main/vps-agent/agent_openwrt.sh"'
    );
  });

  it('popisky aplikace, na které web odkazuje, v aplikaci opravdu jsou', () => {
    // The site names buttons of the app ("Infrastructure → Add New Monitor").
    // A renamed button in the app has to rename it here too.
    const dictionary = readFileSync(
      new URL('../../../monitor/src/context/language-context.tsx', import.meta.url),
      'utf8'
    );
    const quote = (text: string) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    for (const [key, { cs, en }] of Object.entries(APP_LABELS)) {
      const entry = new RegExp(`'${quote(key)}':\\s*\\{\\s*cs:\\s*'${quote(cs)}',\\s*en:\\s*'${quote(en)}',?\\s*\\}`);
      expect(dictionary, key).toMatch(entry);
    }
  });
});
