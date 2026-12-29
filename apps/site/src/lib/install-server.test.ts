import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { experimental_AstroContainer as AstroContainer } from 'astro/container';
import { describe, expect, it } from 'vitest';
import InstallServer from '../components/InstallServer.astro';
import { RELEASE_SUMS_URL, RELEASE_ZIP_URL } from '../config';
import { dicts } from '../i18n';

/**
 * One install guide for the server, on /download/. The front page, that page
 * and the docs used to give three different installs, none of them complete.
 * These tests pin the one guide's steps and commands, keep the pages from
 * growing a copy of their own, and tie the facts the guide states to the PHP
 * and to the app.
 */

const SITE = fileURLToPath(new URL('../', import.meta.url));
const STATUS = fileURLToPath(new URL('../../../status/', import.meta.url));
const MONITOR = fileURLToPath(new URL('../../../monitor/src/', import.meta.url));
const read = (path: string) => readFileSync(path, 'utf8');

async function render(lang: 'en' | 'cs') {
  const container = await AstroContainer.create();
  return container.renderToString(InstallServer, { props: { lang } });
}

/** Astro escapes & < > " ' in text; the page shows the unescaped text. */
const unescape = (html: string) =>
  html
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&#39;/g, "'")
    .replace(/&amp;/g, '&');

const headings = (html: string) => [...html.matchAll(/<h3[^>]*>([\s\S]*?)<\/h3>/g)].map((m) => unescape(m[1].trim()));
const codeBlocks = (html: string) => [...html.matchAll(/<code[^>]*>([\s\S]*?)<\/code>/g)].map((m) => unescape(m[1]));

const CRON = 'php -q /home/USER/public_html/status/cron.php >/dev/null 2>&1';

describe('jeden návod k instalaci serveru', () => {
  for (const lang of ['en', 'cs'] as const) {
    // The database comes before the upload: until an account exists, anyone
    // who finds the address can run the installer.
    it(`čtyři kroky v pořadí a pod nimi zavřené řádky (${lang})`, async () => {
      const t = dicts[lang].install.server;
      const html = await render(lang);
      const [steps, closed] = [html.slice(0, html.indexOf('</ol>')), html.slice(html.indexOf('</ol>'))];
      expect(headings(steps)).toEqual([t.db.title, t.upload.title, t.setup.title, t.cron.title]);
      expect(headings(closed)).toEqual([
        t.req.title,
        t.verify.title,
        t.cronLine.title,
        t.check.title,
        t.update.title,
        t.manual.title,
        t.source.title,
      ]);
      expect(closed.match(/<details/g)).toHaveLength(7);
      expect(closed).not.toMatch(/<details[^>]*\sopen/);
    });
  }

  // Everything works without them, so nobody notices that an FTP program left them out.
  it('návod jmenuje každý skrytý soubor z balíčku', () => {
    const hidden = (dir: string, as: string) =>
      readdirSync(dir, { withFileTypes: true })
        .filter((f) => f.isFile() && /^\.(?!gitignore$|DS_Store$|ftp-deploy-sync-state\.json$)/.test(f.name))
        .map((f) => as + f.name);
    const files = [
      ...hidden(fileURLToPath(new URL('../../../monitor/public/', import.meta.url)), 'app/'),
      ...hidden(STATUS, 'status/'),
      ...hidden(`${STATUS}uploads/`, 'status/uploads/'),
    ];
    expect(files).toHaveLength(4);
    for (const lang of ['en', 'cs'] as const) {
      const { text } = dicts[lang].install.server.upload;
      expect(files.filter((file) => !text.includes(`\`${file}\``))).toEqual([]);
    }
  });

  it('příkazy jsou v obou jazycích stejné a kompletní', async () => {
    const enCode = codeBlocks(await render('en'));
    expect(codeBlocks(await render('cs'))).toEqual(enCode);
    expect(enCode).toContain('https://YOUR-DOMAIN/app/setup');
    expect(enCode).toContain('mysql -u YOUR_DB_USER -p YOUR_DB_NAME < schema.sql');
    // The hosting panel's field gets the command alone, crontab -e the whole line,
    // and a hosting that calls an address gets the address.
    expect(enCode).toContain(CRON);
    expect(enCode).toContain(`* * * * * ${CRON}`);
    expect(enCode).toContain('https://YOUR-DOMAIN/status/cron.php?key=YOUR_CRON_KEY');
    expect(enCode).toContain('curl -s "https://YOUR-DOMAIN/status/api.php?action=collection_health"');
    // --recursive needs the https submodule URL: an SSH one fails for anyone without a key.
    expect(enCode.some((c) => c.startsWith('git clone --recursive https://github.com/BKPepe/monitoring.git'))).toBe(
      true
    );
    const config = enCode.find((c) => c.includes('DB_HOST')) ?? '';
    expect([...config.matchAll(/define\('([A-Z_]+)'/g)].map((m) => m[1])).toEqual([
      'DB_HOST',
      'DB_PORT',
      'DB_NAME',
      'DB_USER',
      'DB_PASS',
    ]);
  });

  it('tlačítko stahuje pevný ZIP posledního vydání a vedle něj SHA256SUMS', async () => {
    expect(RELEASE_ZIP_URL).toBe(
      'https://github.com/BKPepe/monitoring/releases/latest/download/bloodkings-monitoring.zip'
    );
    const html = await render('en');
    expect(html).toContain(`href="${RELEASE_ZIP_URL}"`);
    expect(html).toContain(`href="${RELEASE_SUMS_URL}"`);
    // Both addresses answer 404 until something is released (lib/release.ts).
    const downloads = [...html.matchAll(/<a[^>]*data-release="download"[^>]*>/g)].map(
      (m) => /href="([^"]*)"/.exec(m[0])?.[1]
    );
    expect(downloads).toEqual([RELEASE_ZIP_URL, RELEASE_SUMS_URL]);
    // Until the page asks the worker, the version is a dash, never a number.
    expect(html).toMatch(/data-release="line"[^>]*>\s*Latest release: —\s*</);
  });

  it('návod je na webu jednou, jinde jeho příkazy nejsou', () => {
    const files = readdirSync(SITE, { recursive: true, encoding: 'utf8' })
      .filter((name) => /\.(astro|ts)$/.test(name) && !name.includes('.test.'))
      .map((name) => ({ name, text: read(`${SITE}${name}`) }));
    expect(files.filter((f) => /<InstallServer\b/.test(f.text)).map((f) => f.name)).toEqual([
      'components/Install.astro',
    ]);
    const commands = /php -q|mysql -u|git clone|define\('DB_(HOST|NAME|USER|PASS)'/;
    expect(files.filter((f) => commands.test(f.text)).map((f) => f.name)).toEqual(['components/InstallServer.astro']);
  });

  it('co návod tvrdí o serveru, v kódu serveru opravdu je', () => {
    const sample = read(`${STATUS}config.sample.php`);
    for (const key of ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS']) {
      expect(sample).toContain(`define('${key}'`);
    }
    // The optional keys the guide names, read upper-cased by get_setting().
    expect(read(`${STATUS}db.php`)).toMatch(/\$const_name = strtoupper\(\$key\)/);
    const php = ['db.php', 'api.php', 'cron.php', 'agent_api.php', 'metrics.php'].map((f) => read(`${STATUS}${f}`));
    for (const key of ['cron_key', 'agent_registration_token', 'metrics_token']) {
      expect(
        php.some((src) => src.includes(`get_setting('${key}'`)),
        key
      ).toBe(true);
    }
    // No seeded account: the first one is created at /app/setup.
    expect(read(`${STATUS}schema.sql`)).not.toMatch(/INSERT INTO `?users`?/i);
    // The installer the guide sends people to: every step it names exists,
    // it locks once an account exists, and it gives a new install a cron key.
    const installer = read(`${STATUS}installer.php`) + read(`${STATUS}api.php`);
    for (const action of [
      'install_status',
      'install_test_db',
      'install_write_config',
      'install_import_schema',
      'install_cron',
    ]) {
      expect(installer, action).toContain(`'${action}'`);
    }
    expect(installer).toContain('installer_locked');
    expect(installer).toMatch(/function bk_install_cron_key/);
    // "It calls an address": cron.php answers over HTTP to its key, and goes on
    // when the caller hangs up.
    const cron = read(`${STATUS}cron.php`);
    expect(cron).toMatch(/hash_equals\(\(string\)\$cron_key, \$_GET\['key'\]\)/);
    expect(cron).toContain('ignore_user_abort(true)');
    // "The server updates the database by itself": the next request of a new
    // version runs the migrations.
    expect(read(`${STATUS}db.php`)).toMatch(
      /\$bk_current_schema !== BK_SCHEMA_VERSION[\s\S]*?bk_schema_migrate\(\$pdo, bk_schema_migrations\(\)\)/
    );
    // "Your settings in config.php are not in the ZIP".
    expect(read(`${STATUS}../../.github/workflows/release.yml`)).toContain('rm -f "$PKG/status/config.php"');
    // The check step reads these two fields.
    const api = read(`${STATUS}api.php`);
    expect(api).toContain("$action === 'collection_health'");
    expect(api).toMatch(/'lastRunAt' =>/);
    expect(api).toMatch(/'stale' =>/);
  });

  it('co návod tvrdí o instalátoru v aplikaci, aplikace opravdu umí', () => {
    // "It shows the cron line" and "after the first check it turns green" are
    // the app's /app/setup. Without them the guide would overstate.
    const pages = `${MONITOR}pages/`;
    const setup = readdirSync(pages)
      .filter((name) => /^setup.*\.tsx?$/.test(name) && !name.includes('.test.'))
      .map((name) => read(`${pages}${name}`))
      .join('\n');
    expect(existsSync(`${pages}setup.tsx`)).toBe(true);
    const cron = read(`${pages}cron-job.tsx`);
    expect(cron).toMatch(/install_cron/);
    expect(cron).toMatch(/cron\.urlPath/);
    // "The installer shows all of it with the key, and later the app does under
    // Settings → General", which is the settings' first tab.
    expect(setup).toMatch(/<CronJob \/>/);
    const settings = read(`${pages}settings.tsx`);
    expect(settings).toMatch(/activeTab === 'obecne'[\s\S]*?<CronJob [\s\S]*?activeTab === 'notifikace'/);
    expect(read(`${MONITOR}context/language-context.tsx`)).toContain(
      "'settings.tab_general': { cs: 'Obecné', en: 'General' }"
    );
    expect(setup).toMatch(/collection_health/);
    expect(setup).toMatch(/install_write_config/);
  });
});
