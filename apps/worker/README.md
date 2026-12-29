# apps/worker

The Cloudflare Worker behind the landing page (Hono). It answers the site's
data requests from Cloudflare's edge and watches the status API from outside.

## Endpoints

| Route | What it answers | Cache |
|---|---|---|
| `GET /api/versions` | The latest release of the monitoring server | 30 min |
| `GET /api/agents` | Agent versions read from the published scripts | 1 h |
| `GET /api/changelog` | Release history for the site's timeline | 30 min |
| `GET /api/watchdog` | The watchdog's verdict now and its alert channel | 1 min |
| `POST /api/watchdog/test` | A test alert, 404 without `WATCHDOG_TEST_TOKEN` | - |

The website reads `versions`, `agents` and `changelog`. The Worker never fetches
an address a visitor sends. When the GitHub API refuses, `versions` takes the
version from the redirect of the download address and leaves its day out. It
says that there is no release yet only when both of them do.

## Watchdog

A cron trigger (`*/5 * * * *` in `wrangler.jsonc`) checks the status API at
`WATCHDOG_TARGET_URL` and sends an alert to `WATCHDOG_DISCORD_WEBHOOK` when it
fails. A server that does not answer is asked three times within a minute first,
and its alert says so, not that the collection stopped. Without a target it
watches bloodkings.eu, so a self-hosted install sets its own right after the
first deploy. Its messages are Czech, with `WATCHDOG_LANG` set to `en` English.

What was told is remembered in the cache of the data centre the run happened in,
for an hour. So a long outage is told again every hour or when a run moves
elsewhere, and its end may not come. With a KV namespace every run remembers the
same: an outage is told once, again after each day it goes on, and its end once.
Create the namespace with `npx wrangler kv namespace create watchdog-state` and
put the id it prints into `wrangler.jsonc`:

```jsonc
"kv_namespaces": [{ "binding": "WATCHDOG_STATE", "id": "<the id>" }],
```

The deploy from GitHub Actions adds that line by itself when the repository has
the id as the secret `WATCHDOG_KV_ID`. `stateStoreConfigured` on
`GET /api/watchdog` then says `true`.

With `WATCHDOG_HEALTHCHECK_URL` set (a healthchecks.io ping URL, period 5 min),
every run ends with a ping there: the URL itself when the alert path works,
`<url>/fail` with a fixed reason when an alert would not reach Discord (no
webhook, a deleted one, a refused message). Pings that stop mean the watchdog
itself stopped. An outage of the collection is not a failure of the watchdog,
Discord gets it as before.

## Configuration

Secrets and variables (`wrangler secret put …`): `GITHUB_TOKEN` (optional, a
higher GitHub rate limit), `WATCHDOG_TARGET_URL`, `WATCHDOG_DISCORD_WEBHOOK`,
`WATCHDOG_LANG` (optional), `WATCHDOG_TEST_TOKEN`, `WATCHDOG_HEALTHCHECK_URL`
(optional).

## Development

```bash
npm ci -w apps/worker           # what it needs, once
npm run dev -w apps/worker      # local wrangler dev server
npm run test -w apps/worker     # unit tests
npm run deploy -w apps/worker   # deploy to your Cloudflare account
```
