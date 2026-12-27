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
| `POST /api/watchdog/test` | A test alert; 404 without `WATCHDOG_TEST_TOKEN` | - |

The website reads `versions`, `agents` and `changelog`. The Worker never fetches
an address a visitor sends.

## Watchdog

A cron trigger (`*/5 * * * *` in `wrangler.jsonc`) checks the status API at
`WATCHDOG_TARGET_URL` and sends an alert to `WATCHDOG_DISCORD_WEBHOOK` when it
fails. A server that does not answer is asked three times within a minute first,
and its alert says so, not that the collection stopped. Without a target it watches bloodkings.eu, so a self-hosted install sets
its own before deploying.

With `WATCHDOG_HEALTHCHECK_URL` set (a healthchecks.io ping URL, period 5 min),
every run ends with a ping there: the URL itself when the alert path works,
`<url>/fail` with a fixed reason when an alert would not reach Discord (no
webhook, a deleted one, a refused message). Pings that stop mean the watchdog
itself stopped. An outage of the collection is not a failure of the watchdog;
Discord gets it as before.

## Configuration

Secrets and variables (`wrangler secret put …`): `GITHUB_TOKEN` (optional, a
higher GitHub rate limit), `WATCHDOG_TARGET_URL`, `WATCHDOG_DISCORD_WEBHOOK`,
`WATCHDOG_TEST_TOKEN`, `WATCHDOG_HEALTHCHECK_URL` (optional).

## Development

```bash
npm run dev -w apps/worker      # local wrangler dev server
npm run test -w apps/worker     # unit tests
npm run deploy -w apps/worker   # deploy to your Cloudflare account
```
