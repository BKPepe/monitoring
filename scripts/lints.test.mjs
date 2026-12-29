// The checks of the app's source and of the built app, run over small trees of
// their own. A check that finds nothing to read must fail: a moved folder
// would otherwise look like a clean app.
import { spawnSync } from 'node:child_process';
import { cpSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const DICTIONARY = 'context/language-context.tsx';

/** Runs one check over a tree with only these files in `folder`. */
function run(t, script, files, folder = 'apps/monitor/src', args = []) {
  const root = mkdtempSync(join(tmpdir(), 'bk-lint-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  mkdirSync(join(root, 'scripts'));
  cpSync(join(HERE, script), join(root, 'scripts', script));
  mkdirSync(join(root, folder), { recursive: true });
  for (const [path, text] of Object.entries(files)) {
    const file = join(root, folder, path);
    mkdirSync(dirname(file), { recursive: true });
    writeFileSync(file, text);
  }
  const r = spawnSync(process.execPath, [join(root, 'scripts', script), ...args], { cwd: root, encoding: 'utf8' });
  return { code: r.status, said: r.stdout + r.stderr };
}

const dictionary = (...keys) =>
  `const dictionary = {\n${keys.map((k) => `  '${k}': { cs: 'a', en: 'b' },\n`).join('')}};\n`;

test('exports: a used one passes, an unused one and one only a test uses are named', (t) => {
  const used = { 'a.ts': 'export function used() {}\n', 'b.ts': "import { used } from './a';\nused();\n" };
  assert.equal(run(t, 'check-dead-exports.mjs', used).code, 0);

  const dead = run(t, 'check-dead-exports.mjs', {
    ...used,
    'c.ts': 'export const forTests = 1;\n',
    'c.test.ts': "import { forTests } from './c';\nforTests;\n",
  });
  assert.equal(dead.code, 1);
  assert.match(dead.said, /forTests {2}\(apps\/monitor\/src\/c\.ts\)/);
});

test('exports: a tree without any is no clean tree', (t) => {
  const r = run(t, 'check-dead-exports.mjs', { 'a.ts': 'const own = 1;\nown;\n' });
  assert.equal(r.code, 1);
  assert.match(r.said, /žádný běhový export/);
});

test('texts: a used key passes, a key only a test uses is dead', (t) => {
  const page = { 'page.tsx': "t('a.used');\n" };
  assert.equal(run(t, 'check-dead-i18n.mjs', { [DICTIONARY]: dictionary('a.used'), ...page }).code, 0);

  const dead = run(t, 'check-dead-i18n.mjs', {
    [DICTIONARY]: dictionary('a.used', 'a.tested'),
    ...page,
    'page.test.tsx': "t('a.tested');\n",
  });
  assert.equal(dead.code, 1);
  assert.match(dead.said, /1 keys[^\n]*\n {2}a\.tested\n/);
});

test('texts: a dictionary the check cannot read is no clean one', (t) => {
  const r = run(t, 'check-dead-i18n.mjs', { [DICTIONARY]: 'export default {};\n', 'page.tsx': "t('a.used');\n" });
  assert.equal(r.code, 1);
  assert.match(r.said, /no keys/);
});

test('colours: a token passes, a raw colour is named', (t) => {
  assert.equal(run(t, 'check-raw-palette.mjs', { 'a.tsx': '<p className="text-up" />;\n' }).code, 0);

  const raw = run(t, 'check-raw-palette.mjs', { 'a.tsx': '<p className="text-red-500" />;\n' });
  assert.equal(raw.code, 1);
  assert.match(raw.said, /apps\/monitor\/src\/a\.tsx:1: text-red-500/);
});

test('colours: an empty folder is no clean one', (t) => {
  const r = run(t, 'check-raw-palette.mjs', { 'a.test.tsx': '<p className="text-red-500" />;\n' });
  assert.equal(r.code, 1);
  assert.match(r.said, /nothing to read/);
});

const built = (t, files) => run(t, 'check-own-domain.mjs', files, 'app', ['app']);
const PAGE = { 'index.html': '<div id="root"></div>' };

test('our domain: the project, the address for help and the example may name it', (t) => {
  const script =
    'a("https://monitoring.bloodkings.eu"),b("support@bloodkings.eu"),c("(e.g. https://bloodkings.eu). Links")';
  assert.equal(built(t, { ...PAGE, 'assets/main.js': script }).code, 0);
});

test('our domain: a page, a script and a picture from our site are named', (t) => {
  const r = built(t, {
    'index.html': '<link rel="canonical" href="https://bloodkings.eu/app/public">',
    'assets/main.js': 'a("https://monitoring.bloodkings.eu"),b("https://bloodkings.eu/status/api.php")',
    'assets/other.js': 'c("https://monitoring.bloodkings.eu/og-image.png")',
  });
  assert.equal(r.code, 1);
  assert.match(r.said, /index\.html: .*bloodkings\.eu\/app\/public/);
  assert.match(r.said, /main\.js: .*bloodkings\.eu\/status\/api\.php/);
  assert.match(r.said, /other\.js: .*og-image\.png/);
});

test('our domain: a folder without a built app is no clean one', (t) => {
  assert.equal(built(t, { 'assets/main.js': '' }).code, 1);
});

test('workflows: no step runs node --test without failglob, it passes with no file', () => {
  const folder = join(HERE, '../.github/workflows');
  const steps = readdirSync(folder)
    .flatMap((name) => readFileSync(join(folder, name), 'utf8').split(/\n(?= {6}- )/))
    .filter((step) => /^\s*(?:run: )?node --test /m.test(step));
  assert.ok(steps.length > 0);
  for (const step of steps) assert.match(step, /\n\s*shopt -s failglob\n\s*node --test /);
});
