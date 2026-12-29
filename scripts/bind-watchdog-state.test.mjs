// The KV namespace the deploy gives the watchdog, over a copy of the Worker's
// configuration.
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';

const SCRIPT = fileURLToPath(new URL('bind-watchdog-state.mjs', import.meta.url));
const CONFIG = readFileSync(new URL('../apps/worker/wrangler.jsonc', import.meta.url), 'utf8');
const ID = '0123456789abcdef0123456789abcdef';

/** Runs the script over a copy with this id. `config` is what it left there. */
function bind(t, id) {
  const dir = mkdtempSync(join(tmpdir(), 'bk-kv-'));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  const file = join(dir, 'wrangler.jsonc');
  writeFileSync(file, CONFIG);
  const env = { ...process.env, WATCHDOG_KV_ID: id };
  if (id === undefined) delete env.WATCHDOG_KV_ID;
  const r = spawnSync(process.execPath, [SCRIPT, file], { env, encoding: 'utf8' });
  return { code: r.status, said: r.stdout + r.stderr, file, config: readFileSync(file, 'utf8') };
}

test('without an id the configuration stays as it is', (t) => {
  for (const id of [undefined, '', ' \n']) {
    const { code, config } = bind(t, id);
    assert.deepEqual([code, config], [0, CONFIG]);
  }
});

test('an id adds the binding and nothing else', (t) => {
  const { code, said, file } = bind(t, `${ID}\n`);
  assert.equal(code, 0, said);
  assert.ok(!said.includes(ID), 'the id is not printed');
  const { unstable_readConfig: read } = createRequire(new URL('../apps/worker/', import.meta.url))('wrangler');
  const original = join(file, '..', 'original.jsonc');
  writeFileSync(original, CONFIG);
  const [before, after] = [original, file].map((config) => ({
    ...read({ config }),
    configPath: '',
    userConfigPath: '',
  }));
  assert.deepEqual(after, { ...before, kv_namespaces: [{ binding: 'WATCHDOG_STATE', id: ID }] });
});

test('something else than an id stops the deploy and is not printed', (t) => {
  for (const id of ['watchdog-state', ID.slice(1), `${ID}0`, ID.toUpperCase()]) {
    const { code, said, config } = bind(t, id);
    assert.deepEqual([code, config], [1, CONFIG]);
    assert.match(said, /WATCHDOG_KV_ID is not the id/);
    assert.ok(!said.includes(id));
  }
});

test('the deploy binds it right before it sends the Worker', () => {
  const workflow = readFileSync(new URL('../.github/workflows/deploy.yml', import.meta.url), 'utf8');
  const steps = workflow.split(/^ {6}- name: /m);
  const worker = steps.findIndex((step) => step.includes('workingDirectory: apps/worker'));
  assert.match(steps[worker - 1] ?? '', /run: node scripts\/bind-watchdog-state\.mjs\n/);
  assert.match(steps[worker - 1], /WATCHDOG_KV_ID: \$\{\{ secrets\.WATCHDOG_KV_ID \}\}\n/);
});
