// put-htaccess.sh against a pretend server: curl, node and sleep are small
// scripts in front of the PATH, `live` is the file on the server.
/* global process */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { chmodSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const SCRIPT = new URL('./put-htaccess.sh', import.meta.url).pathname;
const ORIGINAL = 'RewriteEngine On\n# the lines of the portal\n';
const NEW = `${ORIGINAL}\n# BEGIN bloodkings-monitoring\n# END bloodkings-monitoring\n`;

// One word of the plan is one call: 0 passes, a number is the exit code of a
// call that changed nothing, "half" leaves half of the file on the server.
const CURL = `#!/usr/bin/env bash
dir=$(dirname "$0")
while [ $# -gt 0 ]; do
  case $1 in -T | -o) what=$1 file=$2 ;; esac
  shift
done
read -r now rest < "$dir/plan"
echo "$rest" > "$dir/plan"
echo "curl $what \${now:-0}" >> "$dir/log"
case \${now:-0} in
  0) if [ "$what" = -T ]; then cp "$file" "$dir/live"; else cp "$dir/live" "$file"; fi ;;
  half) head -c 9 "$file" > "$dir/live"; exit 55 ;;
  *) exit "$now" ;;
esac
`;

/** Runs the script. `plan` is what the calls of curl do, `site` what the pages say afterwards. */
function put(t, { plan = '', live = ORIGINAL, site = 0 }) {
  const dir = mkdtempSync(join(tmpdir(), 'bk-put-'));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  const files = {
    curl: CURL,
    node: `#!/usr/bin/env bash\necho "node $2" >> "$(dirname "$0")/log"\nexit ${site}\n`,
    sleep: '#!/usr/bin/env bash\necho "sleep $1" >> "$(dirname "$0")/log"\n',
    plan: `${plan}\n`,
    log: '',
    live,
    original: ORIGINAL,
    new: NEW,
  };
  for (const [name, text] of Object.entries(files)) writeFileSync(join(dir, name), text);
  for (const name of ['curl', 'node', 'sleep']) chmodSync(join(dir, name), 0o755);
  const r = spawnSync('bash', [SCRIPT, join(dir, 'original'), join(dir, 'new'), join(dir, 'before.json')], {
    encoding: 'utf8',
    env: { PATH: `${dir}:${process.env.PATH}`, FTP_SERVER: 'ftp.example.test', FTP_USERNAME: 'u', FTP_PASSWORD: 'p' },
  });
  return {
    code: r.status,
    said: r.stdout + r.stderr,
    live: readFileSync(join(dir, 'live'), 'utf8'),
    log: readFileSync(join(dir, 'log'), 'utf8').trim().split('\n'),
  };
}

test('put-htaccess: živý soubor se před nahráním přečte znovu, pak se porovnají stránky', (t) => {
  const r = put(t, {});
  assert.deepEqual([r.code, r.live], [0, NEW]);
  assert.deepEqual(r.log, ['curl -o 0', 'curl -T 0', 'sleep 5', 'node same-statuses']);
});

test('put-htaccess: co mezitím zapsal někdo jiný, se nepřepíše', (t) => {
  const theirs = `${ORIGINAL}Options -Indexes\n`;
  const r = put(t, { live: theirs });
  assert.deepEqual([r.code, r.live, r.log], [1, theirs, ['curl -o 0']]);
  assert.match(r.said, /changed since this run read it/);
});

test('put-htaccess: přerušené nahrání vrátí původní soubor, klidně až na třetí pokus', (t) => {
  const r = put(t, { plan: '0 half 28 28 0' });
  assert.deepEqual([r.code, r.live], [1, ORIGINAL]);
  assert.deepEqual(r.log.slice(2), ['curl -T 28', 'sleep 20', 'curl -T 28', 'sleep 20', 'curl -T 0']);
  assert.doesNotMatch(r.said, /RESTORE FAILED/);
});

test('put-htaccess: když web po změně odpovídá jinak, původní soubor se vrátí', (t) => {
  const r = put(t, { site: 1 });
  assert.deepEqual([r.code, r.live], [1, ORIGINAL]);
  assert.match(r.said, /answers differently/);
});

test('put-htaccess: odmítnuté přihlášení se souboru nedotklo, nic se nevrací ani neopravuje ručně', (t) => {
  const r = put(t, { plan: '0 67' });
  assert.deepEqual([r.code, r.live, r.log], [1, ORIGINAL, ['curl -o 0', 'curl -T 67']]);
  assert.match(r.said, /the live file is the original/);
});

test('put-htaccess: ručně jen tehdy, když na serveru původní soubor opravdu není', (t) => {
  const whole = put(t, { plan: '0 28 28 28 28 0' });
  assert.deepEqual([whole.code, whole.live], [1, ORIGINAL]);
  assert.doesNotMatch(whole.said, /RESTORE FAILED/);

  const half = put(t, { plan: '0 half 28 28 28 0' });
  assert.equal(half.code, 1);
  assert.match(half.said, /RESTORE FAILED.*htaccess\.before-deploy/);

  const unknown = put(t, { plan: '0 half 28 28 28 28 28 28' });
  assert.match(unknown.said, /RESTORE FAILED/);
});

test('deploy-root.yml: skript se volá a kopie, na kterou odkazuje, se opravdu nahrává', () => {
  const workflow = readFileSync(new URL('../.github/workflows/deploy-root.yml', import.meta.url), 'utf8');
  const temp = (name) => `"$RUNNER_TEMP/${name}"`;
  assert.ok(
    workflow.includes(
      `bash root/put-htaccess.sh ${temp('htaccess.live')} ${temp('htaccess.new')} ${temp('before.json')}\n`
    )
  );
  assert.ok(workflow.includes(`-T ${temp('htaccess.live')} "ftp://$FTP_SERVER/htaccess.before-deploy"`));
});
