// The built app runs on other people's domains. A page or a script that names
// ours would send their visitors and their search results to bloodkings.eu.
// Three places may: the link to the site of the project, the address for help
// and the example in the settings.
//
// Usage: node scripts/check-own-domain.mjs <folder of a built app>
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';

const MAY = /https:\/\/monitoring\.bloodkings\.eu(?![\w./-])|support@bloodkings\.eu|\. https:\/\/bloodkings\.eu\)/g;
const OURS = /.{0,60}bloodkings\.eu.{0,30}/g;

const dir = process.argv[2] ?? '';
if (!existsSync(join(dir, 'index.html'))) {
  console.error(`::error::Own domain check: there is no built app in "${dir}".`);
  process.exit(1);
}

function* walk(folder) {
  for (const name of readdirSync(folder)) {
    const path = join(folder, name);
    if (statSync(path).isDirectory()) yield* walk(path);
    else yield path;
  }
}

const hits = [];
let read = 0;
for (const file of walk(dir)) {
  read++;
  const rest = readFileSync(file, 'utf8').replace(MAY, '');
  for (const [hit] of rest.matchAll(OURS)) hits.push(`${relative(dir, file)}: ${hit}`);
}
if (hits.length > 0) {
  console.error('::error::the built app names bloodkings.eu, it would send other people there:');
  for (const h of hits) console.error(`  ${h}`);
  process.exit(1);
}
console.log(`Own domain check: ${read} files, our domain only where it may be.`);
