# Blood Kings Monitoring

Self-hosted, distributed monitoring platform. This repository holds the public
landing page (monitoring.bloodkings.eu) and its backend API, plus a reference
self-hosted deployment of the monitoring dashboard itself — the same thing you'd
run on your own server.

The core idea: you own your infrastructure, your agents, and your data. All of it
runs on hosting of your own.

## Project structure

This is an NPM workspaces monorepo (`apps/site`, `apps/worker`, `apps/monitor`).
`apps/status` is a standalone PHP application outside the NPM workspaces — the
reference self-hosted implementation of the monitoring dashboard, i.e. what you
deploy on your own hosting:

```
/
├── apps/
│   ├── site/                      # Astro 7 - static landing page (SSG), EN + CS
│   ├── worker/                    # Cloudflare Worker + Hono - backend API for the landing page
│   ├── monitor/                   # React SPA - monitoring app, served at bloodkings.eu/app/
│   └── status/                    # PHP - self-hosted monitoring dashboard (live backend)
├── agents/                        # git submodule -> BKPepe/monitoring-agent
├── .github/
│   └── workflows/                 # deploy.yml (site+worker), deploy-hosting.yml (FTP:
│                                  # status, app, root in one queue), release.yml, codeql.yml
├── scripts/                       # checks, and what fills apps/status before a deploy:
│                                  # the agents and PHPMailer (its version: php-lib/)
└── package.json                   # NPM workspaces config (site, worker, monitor)
```

The host-metrics agents (`agent.sh`, `agent.py`, `agent.ps1`,
`agent_openwrt.sh`) live in one place, the
[BKPepe/monitoring-agent](https://github.com/BKPepe/monitoring-agent) repository
(the `agents/` submodule here). They are not in `apps/status/` in this repository:
the status deploy and the release copy them from the submodule into `status/`
(`scripts/assemble-agents.sh`).

### apps/status — self-hosted monitoring dashboard

A complete, framework-free PHP application (MySQL) for your own status page and
admin panel: monitors, notifications (email/SMS/WhatsApp/Discord/Slack/Telegram),
VPS agents, and a Prometheus exporter. Installation guide in
[apps/status/README.md](apps/status/README.md).

**Install on your own hosting:** PHP 8.2+, MySQL/MariaDB and a cron job every
minute. The step-by-step guide is at
[monitoring.bloodkings.eu/download/#server](https://monitoring.bloodkings.eu/download/#server)
(one component, `apps/site/src/components/InstallServer.astro`, with its words
in `apps/site/src/i18n`). Each release attaches
`bloodkings-monitoring.zip` (`status/` with the agents + the built `app/`, no
`config.php`) and `SHA256SUMS`. The newest one is always at
`https://github.com/BKPepe/monitoring/releases/latest/download/bloodkings-monitoring.zip`.

**Language:** the public landing page (`apps/site`) ships in English and Czech
(`/cs/`). The self-hosted dashboard (`apps/status`) and the React app
(`apps/monitor`) are fully bilingual too — Czech and English (`?lang=cs|en` on
the status page, a language switcher in the app).

---

## ⚡ Local development

### Install dependencies
From the project root:
```bash
npm install
```

The status server sends e-mail with PHPMailer, which is not in the repository.
This puts it into `apps/status/lib/` in the version
`scripts/php-lib/composer.lock` pins and needs [Composer](https://getcomposer.org):
```bash
bash scripts/assemble-php-lib.sh apps/status
```
Run it again after a pull that raises the version, the unit tests say when.
Dependabot raises it every month and at once for a security fix. The released
package has the library in it, so a hosting needs no Composer.

### Run the dev servers
Run both projects at once, or separately:

*   **Astro site:**
    ```bash
    npm run dev:site
    ```
    Available at `http://localhost:4321`.

*   **Cloudflare Worker API:**
    ```bash
    npm run dev:worker
    ```
    Runs locally on port 8787.

---

## ☁️ Cloudflare Worker API endpoints

The worker (`apps/worker`) serves the landing page's data and caches what it
asks GitHub and the status API, to stay under their rate limits. When GitHub
refuses, the releases and the version come from the last good answer (up to a
week old) with an `X-Read-At` header. The Worker asks GitHub without an account
until you set `npx wrangler secret put GITHUB_TOKEN`, a token without any
permissions is enough:

*   `GET /api/versions` — Latest release of the monitoring server (`monitoring: null` before the first release).
*   `GET /api/agents` — Agent versions read from the published scripts (null + 503 when unreadable), cached 1 hour.
*   `GET /api/changelog` — Version history formatted for a timeline, cached 30 minutes.
*   `GET /api/watchdog` — The external watchdog's verdict on the status API now, and whether its alert channel is set. `POST /api/watchdog/test` sends a test alert (needs `WATCHDOG_TEST_TOKEN`).

Every 5 minutes (a cron trigger in `wrangler.jsonc`) the watchdog checks the
status API at `WATCHDOG_TARGET_URL` and alerts `WATCHDOG_DISCORD_WEBHOOK` when
it fails. More in [apps/worker/README.md](apps/worker/README.md).

---

## 🚀 Deployment (CI/CD)

Deployment runs automatically on every push to `main` via GitHub Actions
(`.github/workflows/deploy.yml`). The hosting parts (`status`, `app`, `root`)
go over FTPS through `.github/workflows/deploy-hosting.yml`: one run per push
deploys every part changed since the last successful run, one part after
another, so FTP logins never overlap and no part is dropped from the queue. The
app goes only after the server: when the `status` part fails, the next run
sends both.

The `status` part is also the one publisher of the agents: every
self-updating agent fetches them from `public_html/status/`. It uploads
nothing unless the agents repo's tests (its `test / ...` check runs) passed
for exactly the commit the `agents` gitlink pins, and every agent's last line
is `# bk-agent-end <its AGENT_VERSION>`. Otherwise the status deploy fails
before any upload. So the gitlink moves only to a green commit of agents `main`.

### GitHub secrets required:
1.  `CLOUDFLARE_API_TOKEN` — API token with Pages and Workers deploy permissions.
2.  `CLOUDFLARE_ACCOUNT_ID` — Your Cloudflare account ID.
3.  `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD` — the hosting's FTPS account
    for the `status`, `app` and `root` deploys.
4.  `STATUS_CONFIG_PHP` — the whole `config.php` of the hosted dashboard. The
    status deploy writes it (it is not in the repository) and refuses to
    deploy when it is not valid PHP.
5.  `WATCHDOG_KV_ID` (optional) — the id of a Workers KV namespace where the
    watchdog remembers what it told. Without it a long outage is told every
    hour. More in [apps/worker/README.md](apps/worker/README.md).

### GitHub variables (optional):
*   `SITE_OPERATOR`, `SITE_CONTACT` — who runs the website and where to write to
    them. With both set the website has a privacy page.
*   `SITE_ANALYTICS_TOKEN` — the token of Cloudflare Web Analytics, which counts
    the visits of the website. More in
    [apps/site/DESIGN.md](apps/site/DESIGN.md), section 5.7.

---

## 🔢 Versioning

After the history squash (2026-08) both the app and the agents restarted at
**0.0.1** and version independently:

- **App** (`apps/monitor/package.json`): the release's tag without the `v`,
  set in the release's commit. The footer shows `v<version> (<git hash>)`
  linking to the exact deployed commit - the hash is the precise identity, the
  number is the human-readable milestone.
- **Agents** (`AGENT_VERSION` in each `agents/vps-agent/*` file): each of the
  four versions independently, bump **patch** for fixes and **minor** for
  features. Self-update triggers on any
  version *difference* (not ordering), so a bump - or even a reset - reaches
  the fleet on its next report cycle.
- **Releases** (`.github/workflows/release.yml`): pushing a `v*` tag builds the
  app, copies the agents into `status/` with the deploy's copy checks
  (`scripts/assemble-agents.sh`: no file empty, each agent ending in
  `# bk-agent-end <its AGENT_VERSION>`, the gate on the agents repo's tests
  runs only in the status deploy), and publishes
  `bloodkings-monitoring.zip` + `SHA256SUMS` (plus the agent scripts) as the
  latest release - never as a pre-release, because `releases/latest` (and so
  the site's download button and "latest release" line) skips those. Tags are
  pushed by hand and no workflow creates one. A copy installed from the ZIP
  asks GitHub once a day whether a newer release is out and tells its
  administrators (`update_notice.php`), a copy uploaded by the deploy does not.

## 🔍 Static analysis

CodeQL scans **only `javascript-typescript`** — GitHub CodeQL has no
PHP support at all. Its green tick therefore says nothing about the PHP backend,
where every authorisation, CSRF and token check lives. A security audit on
2026-08-23 found two PHP-side issues that CodeQL was structurally incapable of
seeing. The `phpstatic` job in the Quality Gate covers that blind spot:

- **PHPStan** (`phpstan.neon`, level 0, no baseline) — catches what `php -l`
  cannot: calls to functions, classes or methods that do not exist, and wrong
  argument counts. That is the bug that once left `badge.php` returning 500 for
  months. Level 0 reports zero false positives here, so every failure is real.
- **Psalm taint analysis** (`psalm.xml`) — follows untrusted input
  (`$_GET`/`$_POST`/`$_COOKIE`/`$_SERVER`) to dangerous sinks (echo into HTML,
  SQL, `include`). Its first run found a real XSS in `admin.php`.
  `psalm-taint-baseline.xml` holds the findings review judged false — chiefly
  `echo json_encode()` on JSON endpoints, plus allowlist and `isset()` guards
  Psalm cannot read. **The baseline is a list of reviewed non-issues, not a list
  of accepted bugs**. Anything new is unbaselined and fails the build.

Run them locally (the tools are not in the repository, PHPMailer has to be in `apps/status/lib/`):

```bash
phpstan analyse --memory-limit=4G     # as in CI, 2G runs out, or: php phpstan.phar analyse …
psalm --taint-analysis --no-cache
```

## 📈 Design goals
*   **Performance:** 100/100 on Lighthouse metrics via static Astro compilation with no heavy client-side JS framework, responsive from 320px to 4K.
*   **Short pages:** one name and one sentence per line, the rest waits behind closed lines. The status page opens with what is happening now, and only what is still going on has a colour.
*   **Nothing made up:** what nobody measured is a dash, and the pictures of the app say that their data are examples.

## License

MIT, see [LICENSE](LICENSE). The agents in the `agents/` submodule
(BKPepe/monitoring-agent) carry the same license in their own LICENSE file.
Third-party code under its own license (PHPMailer, LGPL-2.1, in `status/lib/`
of the package) is listed in [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
