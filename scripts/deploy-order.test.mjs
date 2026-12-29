// Which parts deploy-hosting.yml sends after the server part ended this or that
// way. The conditions are read from the file and evaluated: what they use of
// the language of GitHub Actions means the same in JavaScript.
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';

const workflow = readFileSync(new URL('../.github/workflows/deploy-hosting.yml', import.meta.url), 'utf8');

/** Whether the job goes when every part is due and the server part ended like this. */
function goes(name, status, cancelled = false) {
  const job = workflow.match(new RegExp(`^  ${name}:\\n((?:    .*\\n)+)`, 'm'))?.[1] ?? '';
  const condition = job.match(/^ {4}if: \$\{\{ (.+) \}\}$/m)?.[1];
  const listed = job.match(/^ {4}needs: \[(.+)\]$/m)?.[1].split(', ');
  assert.ok(condition && listed, `the condition and the needs of the job ${name}`);
  // A job knows only the results of those it names in `needs`.
  const results = {
    plan: { outputs: { status: 'true', app: 'true', root: 'true' } },
    status: { result: status },
    app: { result: 'success' },
  };
  const needs = Object.fromEntries(listed.map((job) => [job, results[job]]));
  return new Function('needs', 'cancelled', `return ${condition}`)(needs, () => cancelled);
}

test('the app goes after the server, or when the server was not due', () => {
  const app = ['success', 'skipped', 'failure', 'cancelled'].map((status) => goes('app', status));
  assert.deepEqual(app, [true, true, false, false]);
});

test('the root files do not wait for a server part that failed', () => {
  assert.equal(goes('root', 'failure'), true);
});

test('nothing goes once the run is cancelled', () => {
  assert.deepEqual([goes('app', 'success', true), goes('root', 'success', true)], [false, false]);
});
