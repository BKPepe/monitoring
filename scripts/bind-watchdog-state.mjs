// Gives the watchdog of apps/worker its memory: writes the KV namespace whose
// id stands in WATCHDOG_KV_ID into the Worker's wrangler.jsonc, as the binding
// WATCHDOG_STATE. deploy.yml runs it in its own checkout right before the
// Worker is deployed. The id belongs to one Cloudflare account, so it is not
// in this repository. Without it nothing changes.
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const worker = new URL('../apps/worker/', import.meta.url);
const file = process.argv[2] ?? fileURLToPath(new URL('wrangler.jsonc', worker));
const id = (process.env.WATCHDOG_KV_ID ?? '').trim();

if (id === '') {
  console.log('WATCHDOG_KV_ID is not set, the watchdog keeps its memory in the cache of one data centre.');
  process.exit(0);
}

// The id itself is never printed, the log of a run is public.
if (!/^[0-9a-f]{32}$/.test(id)) {
  console.error('::error::WATCHDOG_KV_ID is not the id of a KV namespace, that is 32 characters 0-9 and a-f.');
  process.exit(1);
}

// wrangler's own function: it writes into a file with comments.
createRequire(worker)('wrangler').experimental_patchConfig(file, {
  kv_namespaces: [{ binding: 'WATCHDOG_STATE', id }],
});
console.log('The watchdog has its KV namespace, bound as WATCHDOG_STATE.');
