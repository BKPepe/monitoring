# Blood Kings Monitoring API

> 🇬🇧 English version (this page) · 🇨🇿 [Česká verze](api.cs.md)

Reference for the HTTP interface of `apps/status`. Written from the code, not
from intent - for every endpoint, what counts is what `api.php` does, not what
it ought to do. Where the two differ, it is marked **Careful**.

- **Base:** `https://bloodkings.eu/status/`
- **Format:** JSON (`Content-Type: application/json; charset=utf-8`). Exceptions
  are noted per endpoint (SVG, Prometheus text, HTML).
- **Language of the sentences in errors:** Czech, or English with `lang=en`. A
  request that names none gets the one its session or its `bk_lang` cookie
  remembers. The codes are the same in both.

---

## The rule that holds across the whole API

**What was not measured is `null`. Never zero, never a placeholder string.**

This is not a style note, it is a contract. `"cpu": null` means "we do not have
this value", not "the processor is idle". The client has to tell them apart - in
our interface `null` renders as a dash.

Likewise `"uptime": null` on a freshly created monitor is **not** 100 %. An
average of zero measurements does not exist. Computing it as 100 % manufactures
a figure nobody measured.

Linters in CI enforce this (`run_honesty_lint.php` and friends), so a regression
of that kind does not slip through review - it fails the gate.

---

## Authentication

The application has no API tokens for third parties. There are four modes:

| Mode | How it is proven | Who uses it |
|---|---|---|
| **Public** | nothing | status page, watchdog |
| **Logged in** | session cookie (`action=login`) | React SPA |
| **Administrator** | session cookie + role `admin` | configuration management |
| **Device key** | `agent_key` / `token` in the body or URL | agents, probes, heartbeat |

Login:

```http
POST /status/api.php?action=login
Content-Type: application/json

{"username": "admin", "password": "…"}
```

The response sets a session cookie. Every further call has to send it
(`credentials: 'include'` in `fetch`). Logout: `POST action=logout`. It ends the session the legacy admin page shares and writes a `logout` entry to the audit log.

Session state: `GET /status/api.php?action=session`.

An account with two-factor gets the same second step after the password and
after an OAuth provider. `action=login` answers `requires2fa` and wants
`totp_code` (the TOTP code or a recovery code) with the password again. Until
a code is accepted the session holds only the pending account, never a
sign-in, and `action=session` says `pending2fa: true`, and `POST
action=login_2fa` with `{"totp_code": "…"}` alone then finishes it. It
answers like `action=login`: 401 for a wrong code (it counts towards the
lockout) or when nothing waits, 429 while the account is locked. A code passes
once. The same code or an older one is refused the second time, like a wrong
one, and the next one works.

A refused sign-in carries `code`: `bad_credentials`, `bad_code`, `totp_used`
(the code has signed in once already), `locked` (with `retryMins`) or
`no_pending`. `message` is the same in an English sentence.

Actions that ask a signed-in account for its password count wrong ones toward
the login's lockout: after five within 15 minutes, by account or address, they
and the login answer 429 for 15 minutes.

One password covers ten minutes of the sensitive actions: `save_user`,
`delete_user`, `generate_metrics_token`, `save_settings` when it changes a
secret, the SMTP server, `site_url`, an OAuth client ID or `trusted_proxies`,
and the password fields of `update_profile` (a new e-mail), `oauth_link_start`,
`oauth_unlink` and the 2FA actions when they are sent empty. A sign-in with a
password opens the window, and so does `POST action=reauth` with
`{"password": "…"}` (400 for a wrong one). An OAuth sign-in does not. Outside
the window these actions answer 403 with `code: "reauth_required"`, and /app
asks for the password and sends the request again. A new password still wants
the old one every time.

OAuth sign-in is a browser navigation, not a call: `GET
/status/api.php?action=oauth_start&provider=github` (or `google`, `discord`,
`gitlab`) sends the browser to the provider. A link to the signed-in account
starts with `POST action=oauth_link_start` and `{"provider": "…", "password":
"…"}`, which answers the `url` to send the browser to. A linked provider signs
in without the password, so a session alone cannot add one. The provider
answers at `admin.php`, the callback URL registered with it, which forwards to
`action=oauth_callback`. Behind a proxy that ends TLS and says so in
`X-Forwarded-Proto`, that is its https address.
The sign-in ends in /app: `/app/` when signed in, `/app/setup` when the account
waits for its 2FA code, `/app/profile?oauth=linked` after a link. `next` in the
start link names the page to open instead of `/app/`, a path inside the app such
as `/incidents/12`. The waiting code and a sign-in that did not finish carry it
on to `/app/setup`, and anything but such a path is ignored. A round trip
that did not finish goes to `/app/setup` (or `/app/profile` for a link) with
`oauth_error` = `state` (an answer this session did not start), `unavailable`
(no client ID), `denied` (cancelled at the provider), `provider` (the
provider did not confirm the account), `not_linked` (no account has linked
this identity), `taken` (another account has it linked already, so nothing was
linked) or `link_session` (the account that started the link is no longer the
one signed in, so nothing was linked), and `provider`.
`link_session` comes to the profile only while the session is still signed
in. A session whose account was deleted meanwhile is no longer, and gets it
on `/app/setup`. A sign-in or a sign-out drops a round trip the session had
started, and its answer gets `state`. /app is the one next to the
`/status` directory, so an install under a subdirectory stays in it. The old
`admin.php?login_oauth=` link forwards to `oauth_start`, while `?link_oauth=` and
`oauth_start&link=1` lead to `/app/profile`, which asks for the password.

### Who sees which monitor

A monitor belongs to the accounts assigned to it, and one monitor can have
several. An administrator sees and changes every monitor. A `user` account sees
only its assigned monitors, read-only, together with its own profile and alert
subscriptions for those monitors. The one thing it can do to a device is switch
its rented server on, once an administrator allows it (`hosting_start_allow`).
A monitor the caller may not see answers 404,
the same as one that does not exist, so ids cannot be probed. Rows marked
**assigned monitor** follow this rule, and list actions return only the visible
monitors.

`scope=public` asks `public_status`, `monitors`, `daily_uptime`, `uptime_windows`, `regions`,
`events` and `incidents` for the public status view. It covers the public set
(below), is the same for everyone - a signed-in administrator included - and
carries no targets, hostnames, processes or interface names. An anonymous
caller always gets this view.

### Which monitors are public

The public status page is indexed by search engines, so it shows a curated
set: websites and game services. Servers (`vps`), the home router (`openwrt`)
and the services an agent watches (`agent_service`) stay off it unless the
owner turns them on. The switch is `monitors.is_public`: `1`/`0` is the owner's
choice, `NULL` (never chosen) follows the type, so every monitor created by the
app, an import or an agent's first report gets the same default.

Everything anonymous covers only this set: the public view of the actions
above, the fleet `badge`, `rss.php` and the legacy `/status/` page. A monitor
outside it answers like a missing one there - the `badge` with its
`monitor_id` is 404 unless the caller is signed in and may see it - because
the badge prints its name. Incidents tied to no monitor stay public.

### What an anonymous visitor sees

Public responses keep only an allowlist of `details` keys: aggregates such as
`cpu`, `ram` and `hdd`, the agent version, and player or client counts. Anything
else - IP addresses, interface names, processes, ports, discovered services -
stays on the server, including keys added in the future. Failure reasons shrink to a fixed set
of sentences - HTTP code, timeout, DNS, TLS, closed port - with no host, port,
process or searched text, and incident updates lose the automatic check reason
and the operator's name.

---

## Errors

| Code | Meaning |
|---|---|
| 400 | A parameter is missing or invalid |
| 401 | Not logged in |
| 403 | Without the `admin` role on an admin action. An anonymous caller gets 403 there too, except from `users` and `audit_logs`, which ask for a login first (401). `install_cron` answers 409 `installer_locked` instead, to anyone but an administrator once the install is finished |
| 404 | The object does not exist (or must not be revealed - see heartbeat) |
| 405 | Wrong HTTP method |
| 500 | Server-side error |
| 503 | Database or a downstream service is unavailable |

Error body: `{"error": "<a sentence>"}`. Agent endpoints return
`{"success": false, "message": "…"}` instead - a historical difference, and
unifying it would break deployed agents. Every `5xx` error of `api.php` is
also written to the server log with its action, always in Czech. An error
answer that cannot be encoded as JSON (invalid UTF-8) is a `500` with an error
instead of its own status with an empty body. Most success answers still call
`json_encode()` themselves, and one of those that cannot be encoded still
arrives as an empty `200`.

**A failed read is never an empty success.** When the query behind a list or
a summary fails, the answer is `500` with `{"error": "<code>", "message":
"<a sentence>"}` - never `200` with `monitors: []`, `incidents: []` or
`series: {}`, which every client read as "all online" or "no outages" exactly
when nothing was known. `error` is a stable code to branch on
(`monitors_unavailable`, `incidents_unavailable`, `events_unavailable`,
`daily_uptime_unavailable`, `uptime_windows_unavailable`,
`metric_series_unavailable`, `audit_logs_unavailable`, `overview_unavailable`,
`findings_unavailable`, `sla_report_unavailable`, … - always `<action>_unavailable` for a read,
`<action>_failed` for a write),
`message` is the sentence to show. The exception text goes to the server log
only, because it can name tables and the database host.

**Database unreachable:** every endpoint answers `503` with `Retry-After: 60`.
`api.php`, `agent_api.php`, `node_api.php`, `heartbeat.php`, `health.php`,
`cron.php` and `metrics.php` (and any request whose `Accept` asks for JSON but
not HTML) get `{"error": "database_unavailable", "message": "…"}`, agent
endpoints included. `error` is the code to branch on and `message` a sentence to
show. Browser pages get the branded error page with code 503. Neither says why,
the reason goes to the server's error log only.

**Not installed yet:** the same endpoints answer `503` with
`{"error": "needs_setup", "reason": "…", "setupUrl": "/app/setup"}` and a
browser opening a page is redirected (302) to `/app/setup`. A request that
wants neither JSON nor HTML gets a plain-text `503`. Machine endpoints are never
redirected. `reason` is `config_missing` (no `config.php`), `config_sample`
(`config.php` still holds the sample's placeholder password and it does not
connect) or `schema_missing` (it connects, but `schema.sql` was never
imported). A `config.php` with real credentials that cannot connect is an
outage, not a first run: it stays `database_unavailable`. `db.php` no longer
copies `config.sample.php` over a missing `config.php`.

---

## First run: the installer

`/app/setup` walks these steps. The account step is the existing
`action=setup`. They work without `config.php`, and all of them are refused
once the install is finished (see the lock below).

| Endpoint | Access | Description |
|---|---|---|
| `GET action=install_status` | public | `step`: `config` (write the database settings), `config_unreachable` (a real `config.php` that cannot connect, or a CI-deployed directory without a working one: fix it over FTP, the installer never writes it), `schema`, `account`, `installed`. Then `locked`, `config {exists, sample, writable}`, `database {connects, schema: missing\|partial\|ready, users, tables}`, `requirements {php, phpOk, extensions, missingFiles}` (the last one as in `action=site_health`) and `csrfToken`. When `installed` (for anyone but an administrator) or `config_unreachable` only `{step, locked: true}` |
| `POST action=install_test_db` | public, CSRF, step `config` | Body `{host, port, database, user, password[, timezone]}`. Changes nothing. `{ok: true, database: {tables, schema, users}}`, or `{ok: false, error, message, driverCode}` with `error` = `access_denied`, `unknown_database`, `host_unreachable`, `unknown_host`, `connect_failed`, or `foreign_table` when the database has a table of another application with a name of ours. Invalid input: 400 `invalid_host`, `invalid_port`, `invalid_database`, `invalid_user`, `invalid_password` (control characters or the sample's placeholder), `invalid_timezone` |
| `POST action=install_write_config` | public, CSRF, step `config` | The same body. Tests the connection again (422 with the codes above on failure, 409 for `foreign_table`), then writes `config.php` from `config.sample.php` (a temporary file and one rename, values `var_export()`ed): `{written: true, next}`. When PHP cannot write: `{written: false, next, fileName, directory, configText, passwordPlaceholder: "__DB_PASSWORD__", message}` - the text carries the placeholder, never the password. The app puts the password in only on the way to the clipboard |
| `POST action=install_import_schema` | public, CSRF, step `schema`/`account` | Imports `schema.sql` statement by statement (already-exists errors of a re-run are skipped), gives a fresh install its own `cron_key` and only then stores `schema_version` (`schema.sql` writes no settings row, and the next request runs the migrations and stores the current version): `{imported: true, statements, next}`. Already imported: `{imported: false, alreadyImported: true, next}`. Failure: 500 `schema_import_failed` with `statement` and `driverCode`, the MySQL text in the server log |
| `GET action=install_cron` | while installing, then admin | The cron job for this directory: `{schedule: "* * * * *", command, crontabLine, script, phpBinary, phpBinaryFound, urlPath, user}`. A hosting panel takes `schedule` and `command`, `crontab -e` takes `crontabLine`. `user` is whom the website runs as, `null` when PHP cannot tell. The line belongs in the crontab of this user, because `config.php` is readable for nobody else. For a hosting that calls an address instead of running a command, `urlPath` is the path of `cron.php` with its key (`/status/cron.php?key=…`), only for a signed-in administrator, otherwise `null`. The binary is the PHP CLI next to the PHP serving the site (`PHP_BINDIR`), and `phpBinaryFound: false` = plain `php` |

`next` is the step after this one. Then the app polls the public
`action=collection_health` and shows "waiting for the first run" until
`lastRunAt` is set - never green before.

**The lock.** An open installer is a takeover path, so:

- once the database connects and an account exists, every step answers
  `409 installer_locked` (an account count that cannot be read counts as
  existing). The lock answers before the CSRF check.
- `config.php` is written only where none exists or where it still holds the
  sample's placeholder password, any other answers `409 config_exists`. During
  a database outage the real `config.php` therefore cannot be replaced.
- it is never written in a directory the CI deploy uploads to
  (FTP-Deploy-Action leaves `.ftp-deploy-sync-state.json` there, a fresh
  upload never has it): a `config.php` missing or back to the sample there is
  `config_unreachable` too. `install_test_db` and `install_write_config`
  answer `409 config_exists`, `install_import_schema` answers
  `409 database_not_configured`.
- writes are POST with the session's CSRF token (`X-CSRF-Token`), like every
  other session write. The token comes from `action=install_status`.
- the password never comes back in an answer, is never part of a URL (the
  steps that take it are POST) and is never logged.

---

## Data collection health

### `GET api.php?action=collection_health`

**Public.** Answers a single question: is the cron still running?

It exists because when data collection stops, the application does not break -
it keeps showing the last known states and looks healthy. Of all the ways
monitoring can fail, this is the worst, because it does not announce itself.

```json
{
  "lastRunAt": "2026-08-10T19:42:11+02:00",
  "ageSecs": 62,
  "maxAgeSecs": 900,
  "stale": false,
  "lastDurationMs": 4180,
  "monitorsChecked": 14,
  "serverTime": "2026-08-10T19:43:13+02:00"
}
```

| Field | Meaning |
|---|---|
| `lastRunAt` | End of the last **completed** run, `null` = a cron writing this has never run |
| `ageSecs` | Age in seconds, `null` when `lastRunAt` is `null` |
| `maxAgeSecs` | Limit from the `collection_max_age_secs` setting (default 900) |
| `stale` | `true` when the age is past the limit **or** the cron never ran |
| `lastDurationMs` | Run duration, `null` = not measured |

The endpoint is public on purpose - the watchdog runs elsewhere and has nothing
to log in with. Nothing sensitive is exposed here.

It is watched by a Cloudflare Worker (`apps/worker`) on a 5-minute cron. That
runs outside cPanel, so it works even when the whole server is dead. `stale` is
told at once. A server that gives no usable answer is asked three times within a
minute, and what the alert then says is that the server does not answer.
Configuring the alert channel and, for messages in English instead of Czech,
the language:

```sh
cd apps/worker && npx wrangler secret put WATCHDOG_DISCORD_WEBHOOK
npx wrangler secret put WATCHDOG_LANG   # en
```

Without it the watchdog keeps checking but only logs - and admits as much on
`GET /api/watchdog`, where `alertChannelConfigured: false`.

### Does that channel actually work?

"Configured" and "working" are not the same thing. A deleted channel, a
regenerated token or a typo in the URL look identical from the outside to a
correctly configured webhook, so the watchdog can report
`alertChannelConfigured: true` for months while having nowhere to send an alert.
`GET /api/watchdog` therefore returns two more fields:

| Field | Meaning |
|---|---|
| `alertChannelValid` | `true` = Discord confirms the webhook, `false` = invalid, `null` = could not be verified |
| `alertChannelDetail` | The reason when `false` or `null`, otherwise `null` |

Verification is a GET to the webhook address (Discord returns the webhook object
there), so nothing is posted to the channel. The result is cached for an hour -
otherwise hammering `/api/watchdog` would make the worker hammer Discord. The
whole answer is kept for a minute and `checkedAt` says when it was made.

`stateStoreConfigured` says where the watchdog remembers what it told. `true` is
a KV namespace that every run reads: an outage is told once, again after each
day it goes on, and its end once. `false` is the cache of one data centre, for
an hour: a long outage is told every hour and its end may not come. How to add
the namespace is in `apps/worker/README.md`.

### `POST /api/watchdog/test`

The GET check spots a deleted webhook, but not whether a message actually
arrives **in the channel** - missing permissions only show up on send. This
endpoint walks the whole path of a real alert:

```sh
cd apps/worker && npx wrangler secret put WATCHDOG_TEST_TOKEN   # once
curl -X POST -H "Authorization: Bearer $TOKEN" https://api.bloodkings.eu/api/watchdog/test
```

The response is `{"delivered": true, "detail": null}` (HTTP 200), or HTTP 502
with the reason in `detail`. A message marked as a test arrives in the channel.

Without `WATCHDOG_TEST_TOKEN` set, the endpoint answers 404 as if it did not
exist - otherwise anyone could flood the channel. The token is compared in
constant time so it cannot be guessed character by character.

### What one monitor does not collect

`action=monitors` gives an administrator `collectionIssues` with every monitor,
a list of `{type, message, since}` that is empty while all of its data comes.
The app shows it on the dashboard and on the page of the monitor. Three types
come from the checks themselves:

| `type` | Meaning |
|---|---|
| `checks_stalled` | No check for 15 minutes. Either cron does not run, or Discord answers 429. That is about the address that asks and not about the server, so it is no outage: the monitor keeps its state and the time of its last check |
| `type_unchecked` | The monitor has a type that nobody checks, from an old import of services, and no agent reports into it. Its state is `unknown` and reads as waiting for data |
| `metrics_unstored` | The check ran and its state is stored, but the measured values are not, so the charts miss them. It goes away with the first values that are stored |

---

## Heartbeat: the job reports itself

The opposite direction from the rest of the monitoring. An active check can only
see what it can reach over the network - a backup that starts at three in the
morning and fails quietly is invisible to it. So the job reports itself.

### `GET|POST heartbeat.php?token=…`

**Token authentication.** The token is 48 hexadecimal characters from a CSPRNG
and is the only thing the endpoint authorises.

| Parameter | Required | Meaning |
|---|---|---|
| `token` | yes | May also be passed in the path: `heartbeat.php/TOKEN` |
| `status` | no | `fail` = the job is reporting its own failure. Anything else (including a typo) is success |
| `msg` | no | Description, max. 255 characters |

```sh
# at the end of the backup script
curl -fsS -m 10 "https://bloodkings.eu/status/heartbeat.php?token=TOKEN"

# when the job fails
curl -fsS -m 10 "https://bloodkings.eu/status/heartbeat.php?token=TOKEN&status=fail&msg=tar%20exited%20with%202"
```

Response: `{"ok": true, "monitor": "Nightly backup", "result": "ok", "receivedAt": "…"}`

An invalid token returns **404**, and so does a malformed one - token validity
cannot be discovered by probing.

The endpoint only records the signal. The state is evaluated by the cron on its
next run, so there is a delay of up to one cycle (1-5 minutes) between a
reported failure and a notification.

### How the state is evaluated

| State | When |
|---|---|
| `up` | The signal arrived within `interval + grace` and the job reports success |
| `down` | The job did not report in time, **or** reported a failure |
| `unknown` | It has never reported, has no interval configured, or was to report while [the monitoring itself was out of reach](#when-the-monitoring-itself-was-out-of-reach) or while its monitor was in maintenance. Its next signal decides then |

The difference between `down` and `unknown` is essential: a monitor that never
received a signal **is not down** - we know nothing about it. Alerting on an
outage that did not happen is the same lie as a fabricated zero in a chart.

A reported failure takes precedence over signal age. Otherwise a quietly failing
backup would look healthy just because the cron is running.

### `GET api.php?action=heartbeat_info&monitor_id=…`

**Admin.** Returns the URL to configure in the job, the current state and the
time of the last signal. `POST` with `regenerate=1` and the CSRF token produces a
new token and records it in the audit log - the old URL stops working
immediately. A `GET` with `regenerate=1` is refused with 405. Like every absolute
address the server hands out (mail,
RSS, agent install and update), the URL starts at the origin of `site_url`, or
at a Host the server trusts while that setting is empty.

The token is returned **only here**. It is not in the regular monitor listing:
if it leaked, a stranger could send heartbeats on your behalf and the monitor
would stay green long after the backup stopped running.

---

## Feeds and escalation

### `GET rss.php[?page=slug]`

**Public.** An RSS 2.0 feed of outages and their resolutions. Without a
parameter it covers the public set (see "Which monitors are public"), and with
`page`, only those of that status page that are in the public set. Incidents
tied to no monitor are on every feed.

A hidden page returns **404** just like a nonexistent slug - RSS cannot be used
to bypass the visibility a page has on the web.

An incident opening and its resolution are **two separate items** with different
`guid`s (`incident-12-opened`, `incident-12-resolved`). If the resolution were
appended to the original item, a reader would never show it to a subscriber - a
`guid` shown once is never listed again.

The resolution item only exists when `resolved_at` is actually set. For an
ongoing incident it is not computed from "now".

The feed is linked from the status page head (`<link rel="alternate">`), so
readers find it on their own. Its `<link>`, the channel's and each item's,
is that status page: `/app/public`, with `?page=slug` for a page's feed.

### One message for changes that come together

Not an endpoint but the behaviour of cron and `agent_api.php`. Monitors whose
state changes in the same way in one run of checks are one message. A hosting
with five sites that goes down and comes back is two messages, not ten.

The incident is opened or closed at the moment the state changes, and the alert
is written to `alert_queue`. Cron sends what it has queued after its last check,
or once the oldest alert has waited a minute. A report of an agent sends its
own before it is answered. A process claims its rows, and deletes each once the
message is sent. If it dies on the way, the next run of cron takes the rows over
(unclaimed for two minutes, or claimed ten minutes ago), so a message may come
twice but is not lost. When the sending ends in an error three times, the row is
deleted and the outgoing message log says so (`channel` `none`, `failed`).

A message holds only what its receiver is to hear on that channel:

- an account the monitors it has that channel switched on for, and if that is
  one of them, the message is the same as for one monitor
- Discord, Slack and Telegram the monitors that post to that address, the shared
  one or their own
- public subscribers the monitors of the public page, without the reason
- PagerDuty each monitor on its own, because an incident there belongs to one

A message about several returns also names the monitors that are still down. A
list that is too long for the channel says how many are left.

An outage in an e-mail and in an account's own chat in Telegram also says what
to do about it on the server, in the words of `monitor_insights`, once that is
known. Most outages found from outside go out without it, because the agent has
not reported since. A service the monitoring restarts itself has it after an
hour, and the outage of a silent server never, its reason says what to check.
The server has its name there only for who hears about it as well. The shared
chats, SMS, WhatsApp, Pushover, PagerDuty and public subscribers do not get it.

`alert_grouping` (admin → Notifications) set to `0` sends every alert at once
and on its own. It is `1` by default.

What only follows from an outage that has been told gets no message of its own,
whatever the switch says. That the agent on the same machine is silent too is in
the reason of the outage. It becomes `agent_offline` once the service is back
for eleven minutes and the agent is not. An agent that goes silent while the
service runs is told as before, and so is one that still reported after the
service had gone down. When such an agent reports again, `agent_online` says so
and how long it was silent. A server and a router come back with their `up`.

### Quiet hours

Not an endpoint but the behaviour of cron and `agent_api.php`. In the quiet
hours only what cannot wait goes out, the rest is held in `alert_queue` until
they end. They are the same for every recipient and channel.

Settings (admin → Notifications):

| Key | Meaning |
|---|---|
| `quiet_hours_enabled` | `1` enables them, off by default |
| `quiet_hours_from` | The hour they begin, 0-23 by the server's clock, default 22 |
| `quiet_hours_to` | The hour they end, default 7. It may be the next day |

What waits is a named list (`BK_ALERT_QUIET_STATUSES`): warnings, the end of a
warning and planned maintenance. That is a slow answer, a certificate that
expires or does not pass the check, CPU, RAM or disk over the limit, a storage
warning, a slower WAN port, a full connection table, a silent DNS resolver, a
lost public address, a restarted server and one short of memory. Everything else
goes out at once, also a status nobody has thought of yet:

- an outage and a return, also to public subscribers
- an agent that went silent and its return, a lost connection or LTE backup and
  their return
- a disk that is failing, a router without its firewall rules, a failed service
  of a server and a machine that runs on its battery
- the escalation, and the notices about a server switched on from its hosting
  panel, a restarted service and the check of the site's own API

The notices about an ending domain, a new release and a broken channel are
written after the quiet hours end. The first two wait for the hour of the daily
reminder. When it lies in the quiet hours, they go at their end. The daily
reminder and the digests have times of their own.

Cron sends what was held in its first run after the end, once the alerts of that
run are out. It is one message, also with `alert_grouping` off: every alert has
a line with its time, monitor and state, an SMS only the names and how many
alerts there are. In the outgoing message log its `status` is `quiet_hours`. A
receiver who is to hear one of the alerts alone gets it as if nothing had held
it. Switching the quiet hours off releases them as well.

What is waiting is in `held` of `action=notification_log`. The same hour twice,
or a value that is no hour, means no quiet hours: `save_settings` refuses both
with a 400, and one fixed in `config.php` holds nothing back.

### Escalation of unacknowledged outages

Not an endpoint but cron behaviour. An outage alert used to be sent once and
that was that. If nobody saw it, the outage carried on.

Settings (admin → Notifications):

| Key | Meaning |
|---|---|
| `escalation_enabled` | `1` enables it, off by default |
| `escalation_after_mins` | Time to acknowledge, default 15 |
| `escalation_webhook_url` | The escalation channel - deliberately different from regular alerts |

An incident escalates when it is **unresolved and unacknowledged**
(`acknowledged_at` is empty) and the deadline has passed since it started. Each
incident at most once - the `escalated_at` stamp prevents repeats on every cron
run.

Without a channel configured, the stamp is **not** written. If it were, the
incident would look escalated and would never speak up again once a channel was
added - a silent failure exactly where the backstop is supposed to work.

The same holds when the channel refuses the message: only a 2xx answer writes
the stamp. A refused or unreachable webhook leaves it unwritten, the next cron
run tries again, and the rest of the incidents in that run wait for it. One
case is stamped without a 2xx: the whole message left and no answer came back
(a timeout), so the endpoint may have posted it and a retry could post it again
every run, and its row says `unknown`. It too ends the run: a stalled endpoint
takes one incident per run, which is stamped unconfirmed and not sent again,
and every other due incident waits for a later run. Every attempt is a row in
the outgoing message log (kind `escalation`, channel `escalation_webhook`, the
incident's title as subject), so a dead or silent webhook shows up in
`notification_health` and cron prints a warning.

### Daily reminder of what is still broken

Not an endpoint but cron behaviour, next to the digest block. An alert goes out
on a CHANGE of state, so a monitor that went down on a Wednesday said nothing
for the rest of the week - which is how a four-day outage stayed invisible.

Settings (admin → Notifications):

| Key | Meaning |
|---|---|
| `daily_reminder_enabled` | `1` enables it, **on by default** |
| `daily_reminder_hour` | The hour it may go out from, 0-23, default 8 |
| `last_daily_reminder_sent` | The guard: the date of the last decision, written by cron |

It goes out at most once a day, from the configured hour, and **only when
something really is wrong**: monitors down or in warning (longest first, with
the stored reason), a separate section for silent data under a service that
runs (agents that stopped reporting, `bk_get_collection_issues`), open
incidents nobody has acknowledged, and one line naming the last completed
collection run - so a dead collector cannot hide behind a short report. A
server whose agent went quiet and a job that did not report in time are down,
so they stand among the outages. Monitors in maintenance and archived ones are
left out, maintenance planned for later hides nothing yet. An e-mail and an
account's own chat also say what to do on the server, as an alert does.

When nothing is broken, **nothing is sent**: a daily "all good" teaches the
reader to filter the sender, and the first real message is filtered with it.
The decision is still written down - the outgoing message log gets a row with
`kind=daily_reminder`, `channel=none` and `status=skipped`, so "no e-mail came"
can be told apart from "the reminder is broken".

The date stamp is written whichever way it ended, including that skip. This
cron runs every minute on a router: without it the healthy case would write a
row every minute, and a refused channel would be retried until midnight and
bury its own failure under hundreds of rows.

---

## Endpoints that used to be missing

The actions below were called from the UI but did not exist in `api.php`.
Because an unknown action returned the default service overview with code 200,
every such call looked like a success. **Today an unknown action returns 400**
and a lint guards it (`run_api_action_lint.php`). The same lint fails on an
action nothing in the app calls, unless it names why the action stays
(`audit_logs`). Nothing in the repository called `assign_preset` or
`dashboard_insights`, and both were removed. A preset is set through
`save_monitor` (`preset_id`), and the insights come in `action=findings`.

| Endpoint | Access | Description |
|---|---|---|
| `action=save_annotation` | admin | A note on a chart (`monitor_id`, `metric_key`, `timestamp`, `note`) |
| `action=annotations&monitor_id=&metric=&hours=` | assigned monitor | Notes for rendering. An anonymous caller and a monitor the account is not assigned to get an empty list, not a 403 - a chart without notes is not an error |
| `action=delete_annotation` | admin, POST | Deletes a note by `id`. A note is a claim, and a wrong claim next to a chart has to be retractable |
| `action=forgot_password` | public, POST | Sends a password reset link to the address stored with the account, at most once in ten minutes. The response is identical for existing and nonexistent addresses |
| `action=setup` | public, POST | Creates the first administrator. **Only into an empty users table**, otherwise 409. This is the only way the first account comes to exist: `schema.sql` creates none, so there is no default password |
| `action=user_audit_log&limit=` | admin | The actual audit log (who logged in, who changed what) |

> **Careful with the names:** `audit_logs` (with an "s") returns **check results**
> of the cron, agents and probes, not user actions. The user log is `user_audit_log`. React
> used to show the former under a heading promising logins, so the security and
> configuration filters could never find anything.

`action=session` now also returns `installed` (at least one user exists) and the
real email of the logged-in user - it used to return a hardcoded
`admin@bloodkings.eu` regardless of who was signed in. `oauthProviders` lists the
keys of the OAuth providers that have a client ID set (`github`, `google`,
`discord`, `gitlab`, and `[]` for none), so the login page draws only buttons that
work. The client ID itself is never sent. `pending2fa` is `true` while a
sign-in waits for its 2FA code (`action=login_2fa`). `privacy` is `true` when the
privacy page names an operator and a contact, so it is worth a link. When the
signed-in account cannot be read, the answer is 503 `database_unavailable`, not
a session with the least rights.

---

## Monitors

### `GET api.php?action=monitors`

**Assigned monitors, or the public view.** List of monitors with their last
state, response time and agent metrics, without archived monitors unless `archived=1`
asks for only those. A `user` account gets its assigned
monitors and an administrator all of them. An anonymous caller, or any caller
with `scope=public`, gets the public set (see "Which monitors are public") with
`target`, `port`, `hostname` and `agentLastSeen` set to `null` and only the
allowlisted `details` keys.

An administrator's list also carries `isPublic` (the effective answer: the
owner's choice, or the type's default when never chosen), `logLinesEnabled`
(whether a router may send its masked log lines, see `agent_api.php`),
`restartWan` (whether a router's lost WAN is restarted by itself), `certCheck`
(whether a website's certificate is verified), and
`heartbeatIntervalSecs` / `heartbeatGraceSecs` (a heartbeat's interval and grace
in seconds, `null` when not set) so the edit form saves back what is stored.

Both views carry a top-level `collectionFresh` beside `monitors`: whether cron
has finished a run within `collection_max_age_secs` (the rule `public_status`
and the badge judge by). When it is `false` the states in the list are the last
known ones, so the public page, a `?page=` selection included, says the status
cannot be verified instead of "all systems online".

The app view (not `scope=public`) also carries a top-level `sslAlertDays` beside
`monitors`: the certificate limit cron alerts at (`ssl_alert_days`, at least 1),
so the dashboard flags a certificate by the same rule as the alert. For the same
reason every monitor in it has `effectiveThresholds`, the limits its CPU, RAM and
disk are judged by: `cpu`, `ram` and `hdd` in percent, the preset's before the
monitor's own, `null` where nobody set one. The alert then goes by 90, 95 and 90.
Without the field the server could not read them.

Response time comes from `monitor_logs`, the CPU/RAM/HDD values from
`vps_metrics` - they are not columns of the `monitors` table. A missing value is
`null`. So is a `responseMs` older than fifteen minutes (three runs of cron when
it runs less often), one from before the last change of state and one only a
regional probe measured. The nodes of `public_status` follow the same rule.

`cpu`, `ram` and `hdd` are `null` too once they are older than
`agent_offline_timeout` (50 minutes while that detection is off). `details` still
carry the whole last report, and `reportOld` says that it is older than that, so
what it holds is the last known state and not the present one. It is `null` where
no agent has reported yet, and in the public view.

While a game server's own check fails and only the agent on its machine vouches
for it (`api_fallback`), nobody counts its players: the number is `null` and the
list of names empty. A Minecraft monitor with RCON that got no TPS says why in
`tps_error`: `connect`, `password` or `answer`.

`statusKey` is the state in the shared vocabulary (C-11, `bk_status_label()` and
the SPA's `lib/status.ts`): `up`, `warning`, `down`, `maintenance`, `paused`,
`unknown_new` (waiting for data, neutral: it never reported, or it is a job whose
signal was lost while the monitoring itself was out of reach) or `unknown_stale`
(reported before and went quiet - a warning).

`assetId` is the monitor's device (`assets.id`), `null` when it has none - never
the monitor's own id, which is a different id space. An administrator's
`unreachableTarget: true` marks a check that can never succeed, because the
target is on a private network or is only the name of a machine, when another
monitor of the device has an agent that `convert_to_agent_check` can hand it to.
A user's `canStartServer: true` marks the monitors of a server the account may
switch on (`server_power_on`).

`isServer: true` is the monitor of a device its agent reports into, and the
others of that device run on it. They carry it in `server`: `id`, `name`,
`type`, `state`, `since` and `heardAt`, or `null` when the account may not see
that monitor. `state` is the machine's, not its monitor's: `up` (its agent
reports, last at `heardAt`), `agent_silent` (it does not, but something on the
machine answers), `quiet`, `down`, `new`, `maintenance` or `paused`.
`downWithServer: true` marks an outage that is the
server's. The list then shows the service as down since the server is, but
nothing of that is stored: no incident, no message, and its availability stays
that of its own checks. `advice` says what an outage is about: `out` (the server
is down too), `runs` (the server's agent was heard since, so the server runs and
the service does not), `likely` (it was not, but something else on the server
answers), `process` (the server itself, which runs without a process it should
have), `agent` (something on the server answers while its agent does not report,
said of the server itself and of a service on it), `silent` (the server itself,
from which nothing is heard) or `unheard` (nothing was heard from the server
since, so nobody knows). The sentence for it is in `monitor_insights`.
The public view has none of these.

### `POST api.php?action=save_monitor`

**Admin.** Creates (`id: 0`) or edits a monitor. The body is JSON.

Types: `web`, `port`, `vps`, `openwrt`, `minecraft`, `teamspeak`, `discord`,
`heartbeat`, `agent_service`. The type `cpanel` is retired: a web monitor with
`cpanel_stats_url` reads the hosting's figures, and a one-time data fix made
every stored `cpanel` monitor one. An older client that still sends
`"type": "cpanel"` gets the same - `web` with its host as `target` and the
address it sent as `cpanel_stats_url`. A `target` with no host is `400`. So is
any other type, unless the edited monitor has it already. An `id` that is gone
is `404`.

A text longer than its column is `400` and the sentence names its field, here
and in every other form of the app.

A new `name` goes into the titles of the monitor's incidents too, because the
status page and the feed have it from there. A title that a person wrote stays.

Selected parameters:

| Parameter | Applies to | Note |
|---|---|---|
| `target` | everything except `vps`, `openwrt`, `heartbeat` | Required where it applies. An IPv6 address may stand alone or as `[address]:port`. For `agent_service` it is the name of the process, and it may be empty when there is a `port`: either of the two is enough |
| `port` | `port`, `minecraft`, `teamspeak`, `agent_service` | 1-65535, otherwise `400`. Empty = 80, 25565 or 10011. A port in the target of `port` or `minecraft` goes before it. Other types keep none |
| `body_keyword` | `web` | The response body must contain this string, at most 255 characters. Without it the website is down |
| `body_forbidden` | `web` | The response body must not contain this string, at most 255 characters. With it the website is down, whatever the rest of the page says. The first 2 MB are searched, or more while `body_keyword` has not been found. A string that is a part of `body_keyword` is `400`, because the website would always be down. Left out = unchanged, empty = none |
| `cpanel_stats_url` | `web` | The hosting's `cpanel_stats.php` with its key. Cron reads disk, memory and the rest from it next to the HTTP check. When it stops answering, `details.cpanel_stats` keeps the last figures for `agent_offline_timeout` and is `null` after that |
| `teamspeak_voice_port` | `teamspeak` | The voice port, 1-65535. The target is saved as `host:voice_port` (a port already in it is replaced), and `port` stays the ServerQuery port. Left out or empty = the target as sent, and without a port in it the check assumes 9987. Out of range = `400` |
| `heartbeat_interval` | `heartbeat` | **Seconds.** Required, minimum 60 |
| `heartbeat_grace` | `heartbeat` | Seconds, `null` = checked exactly on the interval |
| `latency_threshold_ms` | all | `null` = slowdown alerts disabled |
| `latency_threshold_mins` | all | Minutes, default 5. The slowdown is told when every check of that time is over the limit, and its end when every one fits. It takes two checks at least, so with a cron that runs rarely the time is longer. A regional probe does not count |
| `preset_id` | all | `null` = the monitor keeps its own metric selection |
| `enabled_metrics` | all | Array of keys, empty = recommended defaults. Keys the type does not have are left out |
| `allowed_actions` | `openwrt` | Valid only with `remote_actions_enabled`. The list is kept while that is off |
| `is_public` | all | On the public status page: `true`/`false` (or `1`/`0`), and `null` hands the choice back to the type's default. Left out = it stays on the page, or off it, also when the type changes. Anything else is `400 {"error": "invalid_switch", "invalidKeys": ["is_public"]}` |
| `log_lines_enabled` | `openwrt` | Whether the router may send its masked log lines (default on). Left out = unchanged, not a boolean = `400 invalid_switch` |
| `restart_wan` | `openwrt` | Whether a lost WAN is restarted by itself while the router runs on its backup (default off, see `pending_action`). Goes off with `remote_actions_enabled`, and when `allowed_actions` does not name `restart_wan`. Switching it on needs a password from the last ten minutes. Left out = unchanged, not a boolean = `400 invalid_switch` |
| `cert_check` | `web` | Whether to tell about a certificate a browser would not take (default on, see `check_stages`). It never makes an outage, and the expiry date is watched either way. Left out = unchanged, not a boolean = `400 invalid_switch` |

`asset_id` names an existing device, and an id with no row in `assets` is `400`.
`null` or a left-out `asset_id` gives a new monitor (`id: 0`) a device of its
own. An edited one stays on its device when `asset_id` is left out, and `null`
detaches it. A device the edit leaves without monitors is removed, as with
`delete_monitor`. An `agent_service` can only go to a device an agent reports
from, otherwise it is `400`. The last
monitor of a device linked to the panel of its hosting cannot leave it (`409`),
because the link would go with the device. A move switches the automatic restart
of the service off, since it was allowed on the server it leaves.

`maintenance` with `maintenance_start` and `maintenance_end` opens a window. Both
are moments with a zone, a bare one is the server's time, and one that cannot be
read is `400`. So is an end that has passed, unless it is the stored one. Without
a start it begins now, without an end it lasts until somebody ends it.

Passwords (`sq_password`, `rcon_password`) are only overwritten when a new value
is supplied - an empty field does not erase a stored password. `true` in
`remove_sq_password` or `remove_rcon_password` does, and so does a change to a
type that has no such password. The heartbeat token is **not regenerated** on
edit: the job has it hardcoded in its curl command.

### `POST api.php?action=delete_monitor`

**Admin.** Body `{"id": 12}`. The monitor's device (its `assets` row) goes
with it when no other monitor belongs to it. An archived one still does. A
device lives as long as its monitors: the app never shows its name, so it has
no controls to rename or delete one. Everything measured goes with the monitor,
the daily summaries too. Its incidents and events stay, the open incidents are
closed.

### `POST api.php?action=archive_monitor` / `unarchive_monitor`

**Administrator.** Body `{"id": N}`. Archiving is for a monitor that is gone for
good, such as a replaced router. It keeps the monitor and its history but takes
it out of everything live: lists and summaries leave it out, cron does not check
it, no alert is sent, open incidents are closed, waiting remote actions fail, its
agent's reports are refused with 403 and `heartbeat.php` answers 410. A detail by
id stays readable and `action=monitors&archived=1` lists the archive. An outage
that archiving closed is no longer on the status page nor in the feed, unless
somebody wrote about it. Any write
to an archived monitor answers 409. Restoring sets the state to `unknown` until
the next check or report. The silence of its agent or its job is counted from
that moment, because until then their reports were refused, and the availability
leaves the time in the archive out as time nobody measured. Both clear every
cached answer (findings counts, insights, the public health score, regions, the
SLA overview), so none keeps the old set of monitors until it expires. Both are
written to the audit log.

### `GET api.php?action=agent_install_info&monitor_id=`

**Administrator.** What installing one monitor's agent needs: `agentKey`, the
`apiUrl` of this server and the download addresses in `files`. The key is a
credential, so every read is written to the audit log. An archived monitor
answers 409.

---

---

## Metrics and history

| Endpoint | Access | Description |
|---|---|---|
| `action=metric_series&monitor_id=&metric=&period=&lang=` | assigned monitor | One metric over time. A metric flagged `step` (`net_errors`, `wan_errors`, `wan_drops`, `wan_ring_drops`, `wan_link_flaps`, `conntrack_drops`, and the hourly WAN port counters `wan_rx_overrun`, `wan_rx_discard`, `wan_crc_errors`, `wan_mac_rx_errors`, `wan_refill_errors`, `wan_oversize`) already holds the increment between two reports: a raw point is that minute's step and the 90-day view is the day's TOTAL (`avg_val * samples`), never the average of it. A cumulative `counter` series is drawn as increments: a reset (reboot) and an increment across a gap longer than 2.5 reporting intervals leave no point - a break, never a spike. Its 90-day view is the day's sum of those increments. A day stored before v0.1.6 has only the lowest and the highest total, so a day with a reset inside is missing. `distinctValues` counts the series' different values, so a page can tell a constant metric from a curve. `lang=en` gives the English metric name in `label` (default Czech), and a counter's label ends in `(increase)` / `(přírůstek)` |
| `action=metric_series_batch&monitor_id=&period=&lang=` (optionally `&columns=1`) | assigned monitor | Every chart of a device in one call. A series carries `points`, a list of `[time, value]`. With `columns=1`, which the app asks for, the times come once: `times` is one list for all the metrics of the agent and a series carries `values`, one for each of the times, `null` where it has none, or an empty list when it was never measured in the window. `response_time` has `times` of its own. The numbers are the same and the answer is about a quarter of the size. The `hdd` and `ram` series additionally carry `daysToFull` (days until full) wherever growth is actually measured - a missing key means no forecast, never a zero. Periods up to `30d` only: `90d`, `180d` and `1y` answer `400 {"error": "period_unsupported"}` - they used to return the last 24 hours under the long label. Counters (`fw_*`, `dns_*`, `tcp_retrans`, ...) come as increments like in `metric_series`, with `(přírůstek)` in the label and `counter: true` - they used to be lifetime totals. Every series carries `previousAvg`: the mean over the same-length window one period earlier (the window `metric_series&previous=1` draws, for a counter the mean of its increments), so a tile can show its trend without a second request. `null` with fewer than 3 samples there - never a trend built on one or two readings. `30d` usually has none, because raw samples are pruned after 30 days. Labels follow `lang` like in `metric_series` |
| `action=metric_detail&monitor_id=&metric=&days=&lang=` | assigned monitor | Context for the metric detail page. `metric.label` and the `related` labels follow `lang` like in `metric_series` |
| `action=metric_correlations&monitor_id=&metric=&period=&lang=` (optionally `&all=1` for every compared metric, not just the strongest 8) | assigned monitor | How the device's other metrics moved together with this one (Pearson). Only metrics stored in `vps_metrics` take part: they share one measurement row, so samples pair exactly instead of being averaged into common buckets, which would smooth both series and inflate the coefficient. `r` is `null`, never `0`, when undefined - a series that never changed (`reason: constant`) or too few overlapping pairs (`few_samples`). Raw samples are kept for 30 days, so a longer period is answered from the last 30 and `cappedDays` says so (`null` = the whole period). `samples` counts the measurements of the subject. Every row carries its `family` (load 1/5/15, the RAM columns, ..., and the answer carries the subject's): the subject's own family is never compared, and without `all=1` each other family lists only its strongest member. `total` counts every comparison. The subject's `label` and every row's follow `lang` like in `metric_series` |
| `action=metric_heatmap&monitor_id=&metric=&days=&lang=` | assigned monitor | Hour-by-day grid (one cell = one hour's average, for counters the sum of the hour's increments, a reset adds nothing). Capped at 30 days - raw samples are pruned after that, so a longer window would silently answer with a shorter one. An hour with no sample is `null`, never `0`. `firstSampleDay` is the first day with a sample (`null` = none in the window) - the page starts its grid there instead of drawing empty rows as silence, and the grid itself stays dense over `requestedDays`. `label` follows `lang` like in `metric_series` |
| `action=link_traffic&monitor_id=&days=` | assigned monitor | A router's traffic by link role: primary (`wan_l3_device`) vs. LTE backup (`lte_device`) for today / 7 / 30 days from the daily per-interface totals, plus the primary-link outages (`wan_down_periods`, `wan_down_seconds`, `wan_down_now`) paired from `wan_lost`/`wan_restored` events - whether traffic really went over the backup during them is what the backup device's byte counts say, not these periods (an open period runs until now, and an outage that began before the window and has not ended is looked up separately and counted from the start of the window, or a router that has been on the backup for weeks would report "never"). Roles come only from what the agent reports - without `wan_l3_device` (agent < 0.1.3) the primary side is `null`, never a guess from the name |
| `action=process_history&monitor_id=&kind=&at=&radius=` | assigned monitor | Which processes were running around a point in time |
| `action=router_recommendations&monitor_id=` | assigned monitor | What the weekly router engine finds on this router right now, read-only (the GET never writes a state row). See "Router health" below |
| `action=storage_history&monitor_id=&days=` | assigned monitor | Per-disk daily history (temperature, error counters, host writes, wear). `days` is clamped to 1-400, and a day nobody measured is `null`, never `0`. See "Router health" below |
| `action=wan_bottleneck&monitor_id=` | assigned monitor | What limits the internet line of a router, per direction, from its last speed tests. See "Router health" below |
| `action=speedtest_history&monitor_id=&limit=` | assigned monitor | The router's speed tests (newest first, `limit` 1-200) and 7 / 30 / 365-day averages, split by the line that carried each test. See "Router health" below |
| `action=daily_uptime&days=` (or `&month=2026-11`) | public status / assigned | Daily availability in time (see "Availability is measured in time" below): today live, finished days from `uptime_daily`. `month` gives the days of one calendar month, as in `action=sla_report`, and only to somebody signed in (401 otherwise). A day an agent was silent is `down` and its `detail` says for how long. Each day carries its coverage (C-7): `status` is `up`, `warning`, `down`, `maintenance`, `partial` (nothing worse, but under 90 % of the day's time measured) or `nodata` (nothing measured) - never `paused`. `warning` counts as available: `uptimePct` is (up + warning) / measured, with `degradedMin` beside it. There are also `downMin`, `maintenanceMin`, `measuredSecs` and `expectedSecs` (the time the monitor existed that day, today until now) and `coveragePct` (`null` for a day rebuilt from check counts, whose time nobody knows). `day` is the date as `Y-m-d`. A finished day's `avgMs` and check counts come from `uptime_daily` too, which outlives the 30-day log retention, so `days=90` keeps the response curve and the check sentence of days 31-90. The raw logs are read only for today and for days the rollup has not reached yet |
| `action=uptime_windows[&monitor_id=]` | public status / assigned | Per-monitor availability for 24 h / 7 d / 30 d / 90 d in time: `d1` is the last 24 hours, the others are calendar days with today included. An unmeasured window is `null`, never 100. Each row carries `since`, the first day with data in the 90-day window, and the answer carries `windowStart` (`d7`, `d30`, `d90`: each window's first day). Both are server-local `Y-m-d`, so "90 days" over six weeks of history can say where its data starts. Archived monitors are left out. With `monitor_id` (assigned monitor, 401 without a sign-in) the answer holds that monitor alone, an archived one too, measured up to the day it was put away |
| `action=check_stages&monitor_id=` | assigned monitor | Check breakdown (DNS/TCP/TLS/HTTP, ServerQuery) of the last check that has one, made at `checkedAt`. A website's ends with the part that failed, the parts behind it are left out, and so is `dns` of a site given by its IP address. `tls.state` says whether the certificate passes: `ok`, `off` when nobody asks (`cert_check`), `null` when it could not be found out, or what is wrong with it: `name` (issued for another name), `expired`, `not_yet`, `self_signed`, `unknown_ca`, `issuer` (the issuer could not be verified, most often a missing intermediate certificate) and `other`. `tls.host` is the server that has it, which may be one that only redirects. The first four send a message after two checks in a row, the last three depend on the list of authorities of the hosting and are only among the findings. `body` is there when a text is looked for: `keyword_found` says whether `body_keyword` is on the page and `forbidden_found` whether `body_forbidden` is. The reading ends at the unwanted text, so `keyword_found` is left out when the expected one had not come before it |
| `action=regions&days=` (optionally `&monitor_id=`) | public status / assigned | Availability and response by measurement location (`checked_from`). `avgResponseMs` is the mean of the checks that got an answer, a failed one of a remote place sends the time it waited. `monitor_id` gives the places of one monitor, only to somebody signed in who may see it (401, 404), and the answer names it in `monitorId`. Each location carries `country`, the ISO 3166-1 alpha-2 code read from its label (a pre-fix Cloudflare label is corrected first), `null` when the label names none - the public page draws its own flag from it, never a guessed one. The public projection keeps `location`, `country` and `successRate`, and has `lastSeenIso`, when the last check came from there |
| `action=health` | public status / assigned | Health score 0-100 of the network (`network`, with its named `deductions`) and, in the app view, of each monitor the viewer may see (`assets`: `monitorId` and the whole per-monitor score with `components` and `deductions`), see "Health score" below. The public view answers with the network-level score of the public set only, without the hardware components and without a score per monitor |
| `action=public_status` | public status / assigned | Summary for the public page: `status` is the overall verdict (see "One overall verdict"), with `totalMonitors`, `downMonitors`, `warningMonitors`, `unknownMonitors`, `unmeasuredMonitors`, `maintenanceMonitors` and the average availability. `lastUpdated` is the newest real check, `null` when nothing was measured. `nodes` are the agent and host monitors only (`online`, `warning`, `offline`, `maintenance`, `unknown`). `latencyMs` is a node's newest response time measured since its last status change (the check that made the change included, and a node with no recorded change is not bounded), and only while it is `online` or `warning`. Otherwise, or when nothing was measured since the change, it is `null`. Inside the app a `user` account gets totals over its assigned monitors |
| `action=badge[&monitor_id=][&type=uptime][&lang=en]` | public | Embeddable SVG badge (60 s cache): live state, or 30-day availability with `type=uptime`. Czech (`99,98 %`) without `lang=en` (`99.98 %`). Without `monitor_id` it prints the overall verdict of the public set. An unknown monitor, or one off the public page for a caller who may not see it, is 404 |
| `action=websites_overview` | assigned monitor | Sites with certificates and availability in the window (`sla7` / `sla30` / `sla365` in time, calendar days with today included, `null` = nothing measured). `sslAlertDays` is the limit cron alerts at (`ssl_alert_days`). A web monitor also carries `httpStatusCode`, the HTTP code cron's latest check recorded (a remote probe's row records none, it is read fresh, not from the cache, and `null` = that check recorded none), and `httpCheckedAt` |
| `action=monitor_insights&monitor_id=` | assigned monitor | Derived observations for one monitor. `status` is the monitor's state in the shared vocabulary (`key`, `label`, `tone`, `icon`), and the summary sentence is worded per state - maintenance, paused or waiting for data is no longer "currently down". `statusSentence` is the same summary without its top concern and without the all-clear (the state and a pressure line only): the asset page lists the findings right under it. `advice` is the sentence that says what to do about an outage from what is known of the server the monitor runs on, or `null` (see `advice` of `action=monitors`). `health` is the monitor's health score with its breakdown (see "Health score" below, `null` = it could not be computed, a `score` of `null` = not enough data). A TeamSpeak monitor's summary quotes `health.score`. The old `healthScore` is TeamSpeak's own area score and stays only for older clients. `timeline` lists the events and the changes of state of the last 30 days, newest first: `type`, `description`, `at` (the server's clock), `atIso` (the same moment with its offset) and `relative`. An archived monitor is not being checked, so its summary says only that, `tips`, `insights` and `advice` are empty and its `health` is `paused`. Its `timeline` stays |
| `action=findings&monitor_id=&limit=&offset=&lang=` (or `&summary=1`) | assigned monitor | One findings feed (C-12): the attention reasons (outage, warning, a silent agent, a private target, a certificate, a metric over its limit, an agent update, waiting system updates or a pending restart, a hosting link the automatic start cannot rely on, a domain whose registration ends), the knowledge tips, the insights and the router recommendations in one list. A tip that repeats an attention reason of the same monitor (a CPU/RAM/disk tip next to its metric, the certificate tip) is left out. The limits of those tips are those of the alert: critical from the limit on, a warning from 15 points below it. The CPU is not judged in the minute in which the router tests its line. A monitor that is paused or in a maintenance window stays out of the fleet's list and of `monitorsChecked`, and its findings are there with its `monitor_id`. Each finding: `key`, `source` (`status`, `certificate`, `domain`, `check`, `metric`, `tip`, `agent`, `update`, `insight`, `router`), `kind`, `severity` (`critical`, `warning`, `info`), `monitorId` / `monitorName` / `monitorType`, `title`, `detail`, `action`, `since`, and for a router recommendation the full item in `rec`. A status finding's `detail` is the message of the newest check that found the monitor in its current state since it entered it (`last_status_change`, 120 s earlier for the row that set it, null when there is none), not of a newer row in another state, of an earlier spell of the same state or of a remote probe's row (`monitor_logs.source = 'probe'`). Its `action` is the `advice` of `monitor_insights`. Sorted critical first. Paged by `limit` (1-500, default 50) and `offset`. Next to the list: `total`, `counts` per severity, `devices` (per device: `worst` and counts, over the whole list), `monitorsChecked`, `muted` (router items the owner muted), `canMute`. `monitor_id` = one device. A source that failed is named in `sourceErrors` - the list is then incomplete, not clean. An item there carries `source`, `monitorId` and `error`, one of `attention_unavailable`, `tips_unavailable`, `insights_unavailable` and `router_recommendations_unavailable`. `summary=1` answers only `total`, `counts`, `devicesWithFindings`, `monitorsChecked`, `sourceErrors` and `generatedAt`, for a bell or a badge that polls. The fleet's counts are kept for a minute per viewer (`cachedAt` when they came from there) and cleared by a mute or an archive. The full list is always fresh. Both answers carry `collectionFresh` like `action=monitors`, asked now even beside kept counts. When it is `false`, nothing found means that nobody looks |
| `action=ui_config` | public | Appearance settings for the frontend (logo, names, the accent colour as `#rrggbb` or null) and `privacy` for the page `/app/privacy`: `operator`, `contact`, `policyUrl` (or null) and `keeps`, the times cron deletes personal data by. `privacy` is null while the operator or the contact is empty |
| `action=alerts_read_state` | logged in | Read-alert watermark (`readUpToId`) |
| `action=convert_to_agent_check` | admin | Hands a monitor checked from the hosting (`id`) over to the agent of its device: the type becomes `agent_service` and the target the name of the `process`. The history stays, and so does its place on the public status page. 400 when no other monitor of the device has an agent |

**A note on long-range data:** raw logs are purged after 30 days. A yearly SLA is
therefore computed from the `uptime_daily` rollup, not from logs. Responses
always state which period a value really covers - they never pass a thirty-day
window off as a year: `uptime_windows` and `sla_report` say where the window
starts (`windowStart`) and where its data starts (`since`).

### One overall verdict

`public_status` (`status`), the fleet `badge`, the headline of the legacy
`/status/` page and, through the API, the public page and the marketing site
print one verdict over the same set of monitors (`bk_overall_verdict()`):

| Verdict | When |
|---|---|
| `down` | any monitor is down |
| `degraded` | any is `warning`, or in a state nobody knows although it was checked before |
| `unknown` | no monitor, only monitors never checked yet, or collection has not run within `collection_max_age_secs` (default 15 minutes) - the stored states are then nobody's current measurement |
| `maintenance` | any is in maintenance |
| `healthy` | everything else: all up, freshly checked |

It used to be "healthy unless something is down", so a degraded monitor, an
unknown one and a stopped collector all read as all-clear. A monitor that has
not had its first check yet, a job that waits for its signal ("waiting for
data") and a monitor of a type nobody checks are counted in
`unmeasuredMonitors` but do not degrade the verdict. An agent that went silent
beside a service cron reaches from outside does not either.

### When the monitoring itself was out of reach

A silence is measured by the time the monitoring listened. While its own hosting
is down, or its web cannot be reached although cron runs, nobody can report, and
that is no outage of a server, a router or a job. Cron notes such a time at the
start of its run (the setting `collection_rhythm`, `bk_rhythm()`):

- a gap between two runs over 150 seconds and over twice the usual one, without
  the parts of it in which somebody got through (an agent, a regional probe or a
  job). When that happened in the middle of a gap of up to twelve minutes, only
  cron was late and nothing is noted,
- the time since the last self-check that passed, when the self-check fails and
  no agent and no job has got through since.

It is left out of an agent's silence (`agent_offline_timeout`, the checks an
agent makes, the hosting's panel) and is unmeasured in the availability. A job
that was to report in that time is `unknown` until its next signal is due, and
`down` only when that one does not come.

Only a standstill close to the job's moment excuses it, no further away than the
standstill was long, or five minutes. And a job that died is not excused for
ever: the monitoring waits until it has listened in vain for two and a half of
the job's intervals, and for seven missed signals at most. On a hosting that
stands still every night at the very time of a daily backup, a dead backup is
`down` after the third missed signal, otherwise after the first one.

Jobs with an interval of two hours or more may come an hour later when summer
time ends in between, because cron on their machine goes by the clock.

### Availability is measured in time

Availability used to be "up rows / all rows". A silent agent gets one `down`
row from cron and then nothing, so a three-day blackout was one row among
thousands and still read ~99.99 %. Every availability number (`uptime_windows`,
`daily_uptime`, `websites_overview`, `sla_report`, `public_status`, the badge
and the e-mail digest) is now computed in time:

- each check row stands for the time until the next row, at most 2.5 check
  intervals (the interval is read off the monitor's own rows, 60-1800 s),
- time no row covers is an **outage** for an agent (`vps`, `openwrt`) that has
  reported before - silence is the outage - and **unmeasured** for an active
  check, where it means cron did not run, or while the monitoring itself was out
  of reach (and for 2.5 intervals after it, until the next report),
- `maintenance` and unmeasured time (also the `unknown` rows of an
  agent-side service whose agent went quiet) stay outside the fraction,
  `warning` counts as available - the service answered, only slowly - and
  its time is reported apart (`degradedMin`, `secs_warning`),
- a window without a single measured second is `null`, never 100.

Finished days come from `uptime_daily`, which cron rolls up in time every ten
minutes (`secs_up`, `secs_down`, `secs_warning`, `secs_silent`,
`secs_maintenance`, `secs_unmeasured`). Today is computed live. A day from
before the time rollup (its logs already pruned) knows only its check counts
and is read as a whole measured day split by them.

### Health score

`action=health` (the network and each monitor) and `monitor_insights.health`
(one monitor) score health 0-100 by one documented formula (`bk_health_score()`, `formulaVersion` 1), from measured
values only. Each component scores 0-100 points by its own curve, or is `null`
when nothing measured it. The score is the weighted mean over the measured
components: an unmeasured one drops out and the weights renormalise, it never
counts as full marks. Too little data - availability unmeasured, or fewer than
3 measured components (availability and two more) - is `score: null` (the app
prints "—"), never an invented number.

| Component (`key`) | Weight | Points |
|---|---|---|
| `availability` | 30 | The last 7 days' availability in time (today included). Every 0.1 % below 100 % costs 2 points (99.9 % = 98, 99 % = 80, 95 % or less = 0) |
| `latency` | 10 | The last hour's mean response (at least 2 readings). An agent (`vps`, `openwrt`) measures its WAN latency: 100 up to 30 ms, 0 from 300 ms. A check from the hosting: 100 up to 300 ms, 0 from 3 s. WAN packet loss is not measured by agent 0.1.10, so it is not part of the formula. It joins under a new `formulaVersion` once an agent reports it |
| `alerts` | 15 | Open problems of the monitor: 100 minus 50 per critical and 20 per warning, at least 0. They are the attention reasons of the findings feed (down, degraded, agent silent, certificate, unreachable target), an open incident of a monitor that is not down (one warning, however many incidents), and in the app view the router's own debounced verdicts: primary WAN without internet, local DNS resolver failing and firewall off (critical), LTE backup down, WAN link below its usual rate and a full connection table (warning). The app view also counts what a server's report was told for and what still lasts: one critical for the failed services from `RESTART_SERVICES`, one critical for the disks that turned read-only and one warning for the other failed services, however many names each of the three has. `null` until the monitor has reported |
| `freshness` | 10 | Age of the newest report or check against the expected cadence (60 s for the OpenWrt agent, 300 s for the VPS/Windows/Docker agent and a check, the heartbeat's own interval): 100 up to 3 cadences, 50 up to 10, then 0 |
| `cpu_ram` | 15 | The worse of CPU and RAM usage against the monitor's limits (the documented defaults 90/95 % when none is set): 100 up to 20 points under the limit, 0 at the limit |
| `disk` | 10 | Disk usage the same way (default limit 90 %), and a disk whose SMART verdict failed is 0 |
| `temperature` | 10 | The worse of the CPU (100 up to 65 °C - where the knowledge tip warns - 0 from 90 °C) and the disk closest to its class limit L (60 °C spinning, 70 °C SSD, 80 °C NVMe, as the disk alert uses): 100 up to L - 10, 0 at L, and 0 for a disk that itself reports a temperature outside its limits |

The hardware readings (`cpu_ram`, `disk`, `temperature`), the router's verdicts
and the failed services and disks of a report older than 10 cadences are left
out, because they describe the machine as it was. `freshness` takes the newer of
the report and the check: a TeamSpeak or a Minecraft that cron still reaches
keeps its points while its agent is silent. The temperature of a disk that was
read more than a day ago is left out too, because a sleeping disk keeps its last
reading.
Every monitor is scored from its own measurements: a website that shares a
machine with an agent does not borrow the agent's CPU/RAM (the asset page's
tips do), because the server has its own score.

`grade` is `good` from 90, `fair` from 70, `poor` below (`null` without a
score). Each component carries `points`, `weight`, `label` (in the request's
language), `value` and `unit` (what was measured) and `deduction` (what it took
off the score). `measuredWeight` and `measuredComponents` say how much of the
formula was measured. A paused monitor has no score and carries `paused: true`.

`deductions` names what cost the points, biggest first: `component`, `kind`
(a stable key, e.g. `cpu_temp_high`, `availability_low`, `stale`,
`status_down`, `incident_open`, `wan_lost`), `label` (the words in the request's
language with the value and where the curve starts to take points, e.g. "CPU
temperature 71 °C, above 65 °C"), `points` (what it cost the final score, one
decimal), `value`, `limit` and `unit`. A component that takes the worse of two
readings names only the one that decided it, and the alerts share their
component's loss in proportion to their cost, so three criticals never cost
more than the component weighs. The deductions add up to 100 minus the
unrounded score. One under 0.1 point is left out.

The network's score is the plain mean of the scores of its monitors (each
monitor counts once, paused monitors are not part of the network:
`assetsScored` of `assetsTotal`). It is `null` when no monitor has a score or
when fewer than half of them have one - the number would then describe the
minority that was measured. Each network component is the mean points of the
monitors that measured it (`assets`), and the network's `deductions` are the
five biggest of the fleet, each with `monitorId` and `monitorName` and worth its
monitor's deduction divided by `assetsScored`.

The app view (`assets`) returns every monitor the viewer may see with the
whole per-monitor object. The public view (`scope=public` or no login) returns
only `network`, `formulaVersion` and `generatedAt`: the network-level score of
the public set, without the hardware components and without the router's
verdicts, and no score per monitor - the public cards already show each
service's availability and response, and a second per-monitor number that
differs from the app's would only confuse. Its deductions name public monitors
only, as the public cards do. Show it as the score of the public services, not
as the health of the whole network. The public answer is kept for a minute and
worded for each visitor's language on the way out.

The weekly digest's "Infrastructure score" (`bk_infra_score()`) is a different
number: a period summary compared with the previous period, not this health
score. A server that went down an hour ago hardly moves it, so the weekly and
the monthly digest start with what is wrong when they are built, whatever the
score says.

The figures of a digest are of whole days: the last week from Monday to Sunday,
or the last calendar month, on whichever day it is built. While no monitor
existed by the end of that, they are of the week or the month that runs. The
outages are those of the incidents and the rest comes from `uptime_daily`, so a
month of 31 days has all of them. Only the checks know the places, and those
are kept for 30 days, so the table of places says since when it is.

### Values for `period`

| Value | Window | Source |
|---|---|---|
| `15m`, `1h`, `6h`, `12h`, `24h` | 15 minutes to a day | `vps_metrics` / `monitor_logs` |
| `7d`, `30d` | week, month | the same |
| `90d`, `180d`, `1y` | quarter to year | `metrics_daily` (daily average), `response_time` from `uptime_daily.avg_response_ms` |

An unknown value falls back to a day. `response_time` at `90d` / `1y` used to
fall back to that day too, so "1 year" drew the last 24 hours. It now reads
the day's average answer from `uptime_daily`, whose `dailyRange` carries no
minimum or maximum (`null` - the rollup does not keep them). A history shorter
than the window simply starts later: the first point is the first day with data. For long periods the response carries
`resolution: "daily"` - a point is a daily average, not an individual
measurement, and the client has to admit that, or the user would read a
precision out of the chart that the data does not have.

> Until 12 Aug 2026 the window was computed in hours and two periods came out
> wrong: `15m` returned an hour and `6h` returned 24 hours. The label in the UI
> claimed something other than the chart showed. It is now guarded by
> `run_tests.php` (unit) and `run_api_tests.php` (against a real database).

### `action=metric_detail`

Context for the metric detail page - what the metric means, which thresholds the
monitor has, which related metrics it reports at all and what happened around it:

```json
{
  "monitor": {
    "id": 6,
    "name": "Turris",
    "type": "openwrt",
    "target": "10.0.0.1",
    "port": null,
    "checkedFrom": "Praha, CZ",
    "assetId": 6
  },
  "metric": { "key": "cpu", "label": "CPU usage", "unit": "%", "counter": false, "step": false },
  "thresholds": { "warning": 75, "critical": 90 },
  "thresholdsDerived": { "warning": true, "critical": false },
  "related": [{ "key": "ram", "label": "Memory usage", "unit": "%", "latest": 41.2 }],
  "events": [{ "t": 1755000000000, "type": "status_changed_down", "label": "HTTP 500" }],
  "wanDown": []
}
```

`days` says how far back `events` and `wanDown` go, 1 to 365, 30 when left out.
Checks are deleted after 30 days, so an older outage comes from its incident.
An event's `label` is what was recorded with it, and its `type` when nothing was.
`wanDown` is filled for `net` and `net_lte` of a router: the periods without its
primary line as `{ "from": …, "to": … }` in milliseconds, `to` is `null` while it
lasts.

Statistics (current, average, peak) are **deliberately not sent** - the client
computes them from the very points it draws, so after switching the period they
cannot describe a different window than the chart. `thresholds.critical: null`
means no threshold is set and no band is drawn. `related` only contains metrics
the monitor actually reported in its latest measurement, so a link never leads
into an empty chart. A counter's `latest` is its latest increment, as its chart
draws it, not the total since boot, `null` when that increment is unknown.

### `action=process_history`

Answers the question a chart cannot: CPU hit 90 % at 19:40, but because of what?

| Parameter | Meaning |
|---|---|
| `monitor_id` | Required |
| `kind` | `cpu` (default) or `ram` - which ranking to read |
| `at` | Centre of the window, unix seconds. Required |
| `radius` | Half-width in minutes, default 10, max 180 |

```json
{
  "samples": [{ "at": "2026-08-14 19:40:02", "name": "hostapd", "pid": 1234, "cpuPct": 87.5, "ramMb": 12.5 }],
  "from": "2026-08-14 19:30:02",
  "to": "2026-08-14 19:50:02",
  "enabled": true,
  "pruned": false
}
```

An empty `samples` array has three different causes and the client must tell
them apart: `enabled: false` means collection is switched off, `pruned: true`
means the window was thinned down to peaks and none fell here, and otherwise
there simply are no samples for that moment. Collapsing them into "no data"
would let a disabled feature look like an idle machine.

Retention is configurable (`process_history_days`, and optionally
`process_history_peak_after_days` with `process_history_peak_pct`), because this
is the fastest-growing table in the database: ten rows per monitor per minute.
Measured: 1 728 000 rows occupy 253 MB and this lookup takes 0.089 ms, because
the covering index narrows it to 60 rows. No page queries the table on load.

---

### Router health: storage, Wi-Fi profile and weekly recommendations

Three read-only endpoints share one engine. It runs over the **seven complete
days** before today and needs at least **four days with data** (360 samples a
day) before a weekly rule is evaluated at all. A router with less answers
`applicable: false` and says so instead of reporting "nothing found". A value
that was not measured is `null` everywhere below and never a zero.

`action=router_recommendations&monitor_id=` answers

```json
{
  "monitorId": 6,
  "applicable": true,
  "reason": null,
  "generatedAt": "2026-09-21T10:00:00+02:00",
  "window": { "from": "2026-09-14", "to": "2026-09-20",
              "previousFrom": "2026-09-07", "previousTo": "2026-09-13",
              "daysWithData": 7 },
  "canMute": true,
  "missingPackages": ["smartmontools-drivedb"],
  "items": [{
    "id": "disk_temp_warm",
    "key": "disk_temp_warm:d:1f0c…",
    "area": "storage",
    "severity": "warning",
    "title": "The disk runs warm",
    "measured": "on average 67 °C (at most 68 °C) over the last week",
    "action": "Check the airflow …",
    "subject": { "kind": "disk", "label": "sda" },
    "openSince": "2026-09-01 04:12:00",
    "muted": false
  }],
  "muted": []
}
```

- `applicable: false` carries a `reason`: `not_router` (not an OpenWrt monitor),
  `agent_old` (the rules read fields only agent 0.1.7 sends, and an old agent is
  not a healthy router with nothing to report) or `silent` (nothing reported for
  more than seven days).
- `severity` is `critical` (act now), `warning` (act this month) or `info`
  (worth knowing). The order of `items` is severity, then area, then the rule's
  own rank - never the alphabet of the keys.
- Every weekly rule has an **enter** and a **hold** threshold. A finding that is
  already open stays open down to the hold value, so a metric sitting on the
  line does not flap in and out of the Monday e-mail.
- A rule that could not be evaluated is not reported as "fine": it is left out
  of `items` and its stored row is not touched.
- **Muting** is an admin decision and applies to everyone who can see the
  router. A muted finding moves to `muted` with `mutedReason`, `mutedBy` and
  `mutedAt`, and it is left out of the weekly e-mail. It comes back - marked
  `wasMuted` - as soon as the same finding becomes **more severe** than it was
  when it was muted. A mute whose rule no longer fires is still listed, with
  null texts and `active: false`, so it can be taken back.
- No SSID, MAC address, BSSID, disk serial or WWN ever appears in a text. Disks
  are named by their `/dev` name and identified by a server-side hash.

`action=storage_history&monitor_id=&days=` answers `{monitorId, days, disks: []}`,
one entry per disk with its identity (`key`, `label`, `model`, `size`) and a
`days: []` list of `{day, tempMin, tempMean, tempMax, samples, reallocated,
pending, offline, runtimeBadBlocks, unsafeShutdowns, powerCycles, hostWritten,
hostWrittenPartial, wearPct}`. `samples` counts the fresh SMART readings of that
day. `hostWrittenPartial: true` says the day's byte count is incomplete (the
router rebooted or the counter wrapped) and the figure is a lower bound. What
was written while no report came for more than a day belongs to no day, and the
day of the first report after it is incomplete.

`action=wan_bottleneck&monitor_id=` answers the verdict per direction
(`verdict.dl`, `verdict.ul`), the tests it is based on, the WAN path and the
plan:

```json
{ "class": "line_limited", "reason": "below_plan", "confidence": "high",
  "basis": [41, 38, 35],
  "numbers": { "s_mbps": 700.0, "s_max_mbps": 710.0, "agree": 3,
               "span_days": 3, "servers": 2, "tests": 3 } }
```

- `class` is `none`, `link_limited`, `cpu_limited`, `line_limited` or
  `inconclusive`. `reason` says which rule decided (`plan_reached`,
  `sqm_shaper`, `wan_port`, `packet_path`, `test_client`, `below_plan`, …).
- `line_limited` - the only verdict that blames somebody else's equipment -
  needs three tests that agree, a span of at least two days, **two different
  servers** within 15 % of each other, proof that one of those servers has ever
  delivered the plan, and results outside the 1 G / 2.5 G goodput plateaus.
  Whatever it cannot prove comes back as `inconclusive` with the reason
  (`not_enough_tests`, `single_server`, `server_limited`,
  `server_capacity_unproven`, `port_plateau`, `tests_disagree`).
- Without a stored plan nothing is ever called "below plan": the answer is
  `inconclusive / no_plan_known` and the card asks for the tariff. A test the
  router did not start itself can only ever confirm a reached plan, never
  declare the line slow.
- `basis` lists the ids of the `speedtest_results` rows the verdict rests on, so
  the card can show exactly what was measured.
- A test that ran over the backup (`uplink` `backup` or `mixed`, measured or
  inferred, see below) never yields a WAN verdict: it is
  `inconclusive / ran_over_backup` and never counts towards the aggregate.

`action=speedtest_history&monitor_id=` says which line carried each test. The
Turris runs its nightly test unbound, so during a WAN outage it measures the
LTE backup. That figure is real, it is just not the line speed.

- Every measurement carries `uplink` (`wan`, `backup`, `mixed` or `null` =
  unknown), `uplinkSource`, `proto` (`http`, `https` or `null`) and `iface`.
- `uplinkSource: "counters"` = the agent (0.1.11+) measured it from per-device
  byte counters during the test. `uplinkSource: "outage"` = a guess by the
  server: the test started inside a WAN-down period (`wan_lost` /
  `wan_restored`, paired as in `link_traffic`), so it is `backup`. The guess is
  computed on every read and never stored, so it can never pass for a
  measurement. Anything else stays `null`.
- `averages.week|month|year` are the WAN averages: `backup` and `mixed` rows are
  excluded, rows with an unknown uplink are included as before and counted in
  `unknownSamples`. `backupAverages` holds the same windows for the LTE backup
  (measured and inferred). `mixed` rows enter no average.
- The agent report item may carry `uplink` (`wan` / `backup` / `mixed`),
  `uplink_evidence` (`counters`) and `proto` (`http` / `https`). Any other
  value is stored as `null`. A stored uplink is never overwritten by a re-send
  without one.

---

## Incidents and reports

| Endpoint | Access | Description |
|---|---|---|
| `action=incidents` | public status / assigned | List of incidents. An outage starts when the monitor went down (`last_status_change`), not when the outage was last confirmed. One that is older than the stored checks (30 days) stays in the list without a `reason`, and its `id` is the monitor's with a minus. The public view drops targets, operator names and check reasons, also from `updates`. An update with `automatic: true` was written by the app itself, not by a person. `createdAt`, `acknowledgedAt`, `resolvedAt` and an update's `at` are the server's wall time, the same fields ending in `Iso` carry the zone. `messageEn` is an update in English, `null` when it was said in one language only. `announcements` are the running ones (see below), the newest first. Every open incident is in the list and the latest 50 closed ones, `resolvedTotal` says how many closed ones there are in all. The app view adds `onStatusPage` to every incident, and for an administrator `sentences`, the ready sentences to send |
| `action=create_incident` | admin | Manual creation. Optional `monitorId` ties the incident to a monitor: 404 unknown, 409 archived, 409 when that monitor already has an open incident. The first message is `message`, or a ready one by its `sentence`. `reopen: true` with a `monitorId` opens a second incident to an outage that still lasts, the server names it (409 when the monitor is not down) |
| `action=incident_action` | admin | `op`: `ack`, `note` (`message`), `resolve` (`note`) or `postmortem`. See "Messages about an incident" below. `resolve` answers `monitorStillDown: true` when the monitor is down even after the incident is closed. A message to a closed incident, taking it over or closing it again is 409 |
| `action=announcement_save` | admin | Announces something to everybody on the status page. `message` (1 to 500 characters), optional `messageEn`, `kind` (`info` or `warning`) and `endsAt`, ISO 8601 with its zone, in the future and at most a year ahead. With an `id` it changes a running one, 409 when that has ended meanwhile |
| `action=announcement_end` | admin | Ends the announcement of that `id` now |
| `action=events&monitor_id=&limit=&starts=` | public status / assigned | Monitor events. Additionally returns `statusChange`: the check that recorded the last status change (pinned to `monitors.last_status_change`, with the status it came from: that of the newest row before it, and neither is ever a remote probe's row, see `node_api.php` below), or `null` - that row is often absent from the list itself, whose window is the newest checks plus the newest failures. A long outage does not push out the ones before it, running or over: it stays there by its newest failures and the failures before it are added. Each event carries `statusKey` / `statusLabel` / `statusTone` from the shared status vocabulary (`up`, `warning`, `down`, `maintenance`, `paused`, `unknown_new`, `unknown_stale`). A maintenance or unknown row is no longer `"OK"`, and a row without a message gets the sentence of its own state. `source` names the row's writer (`cron`, `heartbeat`, `agent`, `probe`, or `null` before schema r024). A probe's row stays in the list, but its `down` is a failed measurement, not an outage: `rawStatus`, `statusKey`, `statusLabel` and `statusTone` say what it measured (`down`), `isDown` is false, no `outageEnd` / `outageDurationSec`. It ends no outage and is no `isRecovery`, and the failures mixed in beyond the newest checks are never a probe's. With `starts=1` every outage in the list also has its first failed check there, and so has every outage that goes on now: the first `down` after the last `up`, a probe's rows aside. Without it the start of a long outage is missing |
| `action=sla_report&days=` (or `&month=2026-11`) | assigned monitor | SLA overview in time, over the last `days` calendar days with today (30 without it, at most 366) or over one calendar month. The running month goes up to today. A month that has not begun, or a text that is none, is `400 {"error": "month_unknown"}`. `outageMinutes` = real minutes of outage including an agent's silence, `silentMinutes` = the part of it an agent was silent, `unmeasuredMinutes` = time nobody measured (outside the percentage). `uptimePercent`, `outageMinutes` and `totalOutageMinutes` are `null` when nothing was measured, never 0. `totalChecks`, `upChecks` and `downChecks` are numbers of checks, a row written in maintenance is not one. The finished days come from `uptime_daily`, the rest from the logs. The answer carries `days`, `month` (`null` with `days`), `windowStart` and `windowEnd` (the first and the last day), `firstMonth` and `currentMonth` (the oldest month with data and the running one), `since` (the first day with data, also per row) and `percentileDays` (latency percentiles read raw logs, so at most 30 days, and 0 for a month that is over). Per row also `measuredMinutes`, `budgetMinutes` (the downtime the SLA goal allows over the measured time, to set `outageMinutes` against), `incidentCount` (incidents that reach into the period, also those opened before it) and `approxDays` (days known only by their check counts, their downtime is an estimate). A monitor added after the month is left out when it has no day in it. `lastOutage` is the last one the checks know of, unless it was over before the period began. Where they know of none (a month that is over, an outage older than the kept logs, a silent agent), it is the last one of the incidents. Its `source` says whose times it has. With `checks` it runs from the first `down` check after the last `up` or `maintenance` check to the next `up` or `maintenance` check, and a `warning` inside does not split it. A maintenance window bounds it the way it bounds `outageMinutes`: its `maintenance` checks end an outage and are not one, but a `down` check logged inside a window is an outage until the window's next check, as it is in availability. A remote probe's row (`monitor_logs.source = 'probe'`) does not count here: its `up` neither ends nor splits the outage and its `down` starts none, while `uptimePercent`, `outageMinutes` and `upChecks` / `downChecks` still count it (availability). A row without a source counts as before. A monitor that left `down` without an `up` or `maintenance` check since has `end` and `durationSec` `null`. Without either in the kept logs (30 days) `start` is the oldest kept `down` check, so an older outage is clipped to it and its `durationSec` comes out too short. With `incident` it runs from the confirmation of the outage to the confirmed return. `end` and `durationSec` are `null` there when the incident was closed with the monitor still down. `mttrSec` is the mean time from the confirmation to the confirmed return over the monitor's outages that ended in the period, and `overallMttrSec` the mean over the outages of all monitors. Both come from the incidents. An incident stays open over a maintenance window, so the time of the window is in them. An outage whose incident was closed by hand before the return is in neither. A failure is `500 {"error": "sla_report_unavailable"}` |
| `action=audit_logs&limit=` | admin | Latest checks across monitors. Worded with the shared status vocabulary (`statusKey`, `statusLabel`, `statusTone`). `user` names who wrote the row: the cron, an agent, a probe or a heartbeat |

### Messages about an incident

What an administrator writes stands on the status page when the incident belongs
to a service shown there, or to no service at all. `onStatusPage` says which it
is, and the app says it at the field before the message goes out.

A message can be one of the ready sentences of `BK_INCIDENT_SENTENCES`, chosen
by its key in `sentence`. It brings the state of the incident with it
(`investigating`, `identified`, `monitoring`, `resolved`), is stored in Czech and
in English, and the visitor reads it in the language of the page. When the text
sent along differs from the sentence, it goes out as it was written, in the one
language, and only the state stays. A sentence that says the service runs is
refused with 409 while the monitor is down. When the monitor is up again, the
incident of its outage closes by itself, so those sentences are mostly for
incidents reported by hand. One that a person has opened while the monitor ran
stays open until a person closes it. An outage in the meantime opens no second
one, its beginning and end are written into the first.

Whoever writes takes the incident over when nobody has, so it does not escalate.

While an incident is `investigating` or `identified`, the headline of the status
page does not say that all systems are online, even when every check is fine.
The `status` of `action=public_status` and the badge still say only what the
checks measured.

### Announcements

An announcement is for what is not an outage: a move, a slower evening, changed
hours. It has to have an end and disappears from the status page by itself then,
also when the cron stopped. It is no incident, so it alerts nobody, does not
escalate, does not change the verdict of the page and stays out of the history
of outages. A custom status page shows it together with the incidents. The RSS
feed carries it while it runs, the subscribers get no e-mail about it.

---

## Configuration and management

| Endpoint | Access | Description |
|---|---|---|
| `action=get_settings` / `save_settings` | admin | Global settings. A key with a documented default (`bk_settings_defaults()` in db.php: the alert switches, timeouts, SLA goal, ...) reads as that default while it is unset or stored empty, never as `''`. A secret (`bk_settings_secret_keys()`: passwords, tokens, webhook URLs) reads as `••••••` and its last four characters, and that masked value sent back is not stored. Any other value that starts with the dots makes the whole save a 400 with the key in `invalidKeys`: somebody typed behind them, or the secret has changed since. The on/off switches (`agent_notifications_enabled`, `agent_notify_admin_only`, `alert_grouping`, `quiet_hours_enabled`, `daily_reminder_enabled`, `escalation_enabled`, `update_notice`) take exactly `'1'` or `'0'`: any other value, above all `''`, makes the whole save a 400 that writes nothing and lists the keys in `invalidKeys`. So does a `privacy_contact` that is neither an e-mail nor a web address, and a `privacy_policy_url` that is not a web address. Quiet hours need two different whole hours from 0 to 23. A key left out stays as it is, and the settings page sends only what somebody changed there |
| `action=test_notification` | admin | POST `{channel}` (email/discord/telegram/slack): sends one real test message with the saved settings, returns `{ok, message}`. `telegram` is the shared chat. The attempt is in the outgoing message log with the kind `test` |
| `action=notification_log&monitor_id=&kind=&channel=&ok=&delivery=&from=&to=&q=&before_id=&limit=&summary=1` | admin | What was sent, to whom, on which channel and whether it went. A row is written for a failure too - that is the interesting half. Since `send_email()` logs centrally, this is every kind of message, not only alerts: `kind` filters them (`alert`, `daily_reminder`, `digest`, `invitation`, …), `channel` the route, `ok=0` the failures alone, `q` is a substring of the recipient. `from`/`to` take a date or a date and time. A bare date in `to` means that whole day, and a value that cannot be parsed is a 400 rather than a silently wider answer. Paging is by cursor - pass the returned `nextCursor` as `before_id` - because rows keep arriving while somebody reads, and an offset page would repeat one row and skip another. `kinds` and `channels` in the answer list the values present in the WHOLE log, so a filter can never remove the option that would undo it. `ok` means only "not refused". What is known beyond that is `delivery`: `sent` = the provider confirmed it took the message (an SMTP 250 with its queue id, CallMeBot's "Message queued", a webhook 2xx, none of which says that the message reached the phone or mailbox), `failed` = refused or unreachable, `unknown` = nobody confirmed it (PHP `mail()` returned true, CallMeBot 210, a timeout after the request left), `skipped` = the daily reminder's quiet day. `error` carries the reason for `failed` and `unknown`, `providerReply` the provider's own words without the message, phone numbers or keys. Rows from before the result was recorded have `deliveryRecorded: false` and a derived `delivery`, never better than they proved: `ok=1` on WhatsApp or on e-mail without SMTP reads `unknown`. `delivery=failed,unknown` filters by a comma list of those four values, anything else is a 400. `summary=1` adds `last24h` and `last7d` (`total` attempts without the skipped rows, `sent`, `unknown`, `failed`, and the same per channel), likewise over the whole log and never narrowed by the filters: it feeds the "something did not go out" banner, and a banner a filter can talk out of a failure is worse than none. It also adds `held`, what the quiet hours hold back: `count` alerts, the `monitors` they are about and `untilIso`, or `null` when nothing waits. `untilIso` is `null` when those hours are over and the next run of cron sends it. One message about several monitors is one row: its `monitorId` is null, `monitors` lists them (`id`, `name`), and `monitor_id=` finds it for each. Every status change is stored as kind `alert`, recoveries included, so an `alert` row also carries `alertTone` (`good` = a recovery, `warn` = a warning, `bad` = an outage, `null` for every other kind). It is the class the alert e-mail uses, derived from `status` when read, so older rows have it too. The `recipient` on Telegram is the number of a chat, so `account` names the user whose own chat it is, or is null. The body of a message is never stored, and rows are pruned after 180 days |
| `action=site_health` | admin | Faults of the site itself that no data path reports, for the warning on the dashboard. `missingFiles` lists the hidden files of the package that the folder `status/` lacks, because an upload left them out: `.htaccess`, `.user.ini` and `uploads/.htaccess`. `configOutput` is `null`, or what config.php printed while it loaded: `bytes`, `where` (`before_open_tag` = text or a BOM ahead of `<?php`, `after_close_tag` = text after the last `?>` beyond the one newline PHP swallows, `inside` = an echo or a displayed PHP notice) and `excerpt` (the first 16 bytes as printable ASCII, control bytes escaped, anything that looks like a password or a token masked). db.php holds such bytes back from every response, so the API keeps answering clean JSON while the file is wrong. `health.php` fails its `config.php output` check for as long as they are there. `selfCheck` is `null` before cron's first run, or cron's latest check of this site's own public API: every 4 minutes (every run while it fails or recovers) cron reads `action=public_status` over HTTP from the origin of the `site_url` setting plus `/status/api.php`, the way /app does, and wants a 200 with a JSON object carrying `status`, `totalMonitors`, `downMonitors`, `uptimePercent`, `lastUpdated` and `nodes`. Output of config.php (`configOutput` above) fails the check too, since it no longer reaches the API. It holds `state` (`ok`, `failed`, `recovering` after the first pass that follows an announced failure, or `unconfigured` when `site_url` is empty), `url`, `checkedAt`, `failures` in a row, `since`, `reason` (for example `2 bytes before the JSON: "Ah"`), `lastOkAt`, `alertAttemptAt` and `alertResult` (`sent`, `unknown`, `failed`, `no_channel`, or `null` while the first failure waits for a second). The second failure in a row is announced once to every administrator by e-mail, WhatsApp and their own chat in Telegram and on the shared Discord, Slack, Telegram and Pushover channels (kind `admin_notice`, status `self_check_failed`, each attempt in the outgoing-message log with its own result). A notice no channel took is retried after an hour, and a recovery (`self_check_restored`) is announced only after an announced failure, once the check passes twice in a row. A persistent HTTP 403 usually means a proxy's bot protection blocks the hosting's own address |
| `action=update_status` | admin | Which release runs on the server and whether a newer one is out. `running` is the release the copy was installed from, `null` for one that was not installed from a released ZIP. `build` is then its version, or `null`. `watched` = the server asks GitHub for new releases: cron does it once a day in a copy from a released ZIP, unless the setting `update_notice` is `0`. It asks for the address of the download, so GitHub learns only the address of the server. `newer` is the release to go to, `null` when there is none, when nobody knows of one and when the server does not ask. `askedAt` is the last question and `answeredAt` the last one GitHub answered. `problem` says why the last one failed: `refused` (403 or 429), `no_package` (the newest release has no ZIP) or `no_answer`. The next try is then after six hours. Every administrator gets one e-mail about each newer release (kind `admin_notice`, status `update_available`), from the hour of the daily reminder and outside quiet hours |
| `action=notification_health` | admin | Which channel has stopped reaching whom, for the warning on the dashboard and on the outgoing-message page. It reads the last 7 days of `alert`, `daily_reminder`, `digest`, `admin_notice` and `escalation` rows (not the skipped ones, at most the newest 5000, and `truncated` says when the cut was hit). For every channel and recipient the latest attempt decides: `failed` or `unknown` is a problem, and so is a WhatsApp acceptance whose reply says "0 messages left" (the quota is spent). A later confirmed send clears it, and so does a test message that arrived. A channel that was switched off and a recipient no account and no setting has any more are left out. `problems[]` holds `channel`, `recipient` masked (`•••` and the last three digits of a number, the first letter and the domain of an address, `null` for a webhook), the account's `username` when the address belongs to one, `state`, `sinceIso` (the first attempt after the last confirmed one), `lastAtIso`, `count`, `lastReason`, `lastSentAtIso` (`null` = nothing confirmed in the window) and `legacy` (derived from rows without a recorded provider reply). A database error is a 500, never an empty list |
| `action=interface_traffic_daily&monitor_id=&days=` | assigned monitor | Traffic per day and interface, busiest first. A missing day means nothing was reported that day, not zero traffic. A day above the interface's link speed x 24 h (from `lan_ports`, else 10 Gbit/s) is a counter artefact: that value is `null` and `rejected` names it (`rx`, `tx`). The first reading of an interface is its baseline and bytes across a gap over midnight are booked to no day |
| `action=process_top&monitor_id=&kind=&minutes=` | assigned monitor | Which processes used the machine over the whole window (the average over every minute of it, `sampledMinutes`, a minute outside the ten largest being zero, the peak and the sample count), grouped by name so a restarting service is not split per pid. `enabled: false` = process history is switched off in the settings |
| `action=toggle_maintenance` | admin | POST `{monitor_ids[], services[]?, maintenance, description?, maintenance_end?}`: switches maintenance on or off for one or more monitors. `services` are the monitors of what runs on the server and goes along with it. Switched on, one that already has a window keeps it, also a window that has not begun, and `kept` names it. `maintenance_end` is a moment with its zone, a bare one is the server's time. Off also clears the window, so the next maintenance does not expire the moment it starts. After a window the state an agent reports stays `maintenance` until its next report, and is `unknown` when none came for 11 minutes. `changed` is how many monitors were switched. Ids that are gone are left out, and with none left it is a 404 |
| `action=clear_monitor_history` | admin | POST `{monitor_id, confirm_name}`: erases the monitor's measurements, logs and daily aggregates and returns it to "unknown". Irreversible, so it asks for the exact monitor name back |
| `action=redetect_location` | admin | Forces a fresh geolocation lookup for the server and stores it in `ip_loc_local` |
| `action=router_recommendation_mute` | admin | POST `{monitor_id, key, muted, reason?}`: silences one router recommendation (or takes the mute back). The severity is re-evaluated on the server, never taken from the body, so a mute silences the finding as it is today and not a worse version of it. An unknown rule id is 400, an archived monitor is refused, and every change writes an `audit_log` row |
| `action=wan_settings_save` | admin | POST `{monitor_id, plan_down_mbit?, plan_up_mbit?, plan_ok_pct?}`: the router's tariff. `null` or an empty string clears a value, and a number outside 1-100000 (30-100 for the percentage) is a 400 and is never clamped, because a clamped plan is a plan the owner did not enter. An absent `probe_enabled` key leaves the stored consent alone |
| `action=hosting_link&asset_id=` | admin | A device's link to the control panel of its hosting (SolusVM 1): `{"link": null}`, or `link` with `panel` (scheme, host and port of its address), `state` (`online`, `offline` or `disabled`, `null` when the last question brought none or nobody has asked), `error` (why it brought none: `unreachable`, `certificate`, `http`, `not_solusvm`, `refused` or `unexpected`), `detail` (in the words of the panel or of curl), `checkedAt`, `autoStart` (cron may switch the server on), `people` (the accounts with the role `user` that see a monitor of the device: `id`, `name` and `mayStart`) and `starts`, the last three start commands of 30 days, the newest first: `at`, `by` (`cron`, `admin` or `user`), `user` (the name of such a user, `null` for the others and once the account is deleted), `error` (why it did not go through, `null` when the panel took it), `detail` and `backAt` (when the server was heard again, `null` until then). No answer carries the key or the hash. An unknown device is 404, here and in the six below |
| `action=hosting_link_save` | admin | POST `{asset_id, panel, key?, hash?}`: stores the link, with a password from the last ten minutes. Only `https` is taken. A missing `key` or `hash` keeps the stored one, but only while the panel's address stays the same. A wrong field is a 400 with its name in `invalidKeys`. A new key forgets the state the old one had brought |
| `action=hosting_link_test` | admin | POST `{asset_id}`: asks the panel for the server's status, stores what it said and returns the link. Its certificate is verified and a redirect is not followed, because the same key can also switch the server off. Nothing here ever sends that, nor a restart. A device without a link is 404, here and in the three about starting |
| `action=hosting_link_delete` | admin | POST `{asset_id}`: forgets the link, its key and who else could switch the server on |
| `action=hosting_start` | admin | POST `{asset_id}`: asks the panel for the status and, when it is `offline`, sends the command to switch the server on. Any other status is only stored and returned. A second command within a minute is 409 |
| `action=hosting_auto_start` | admin | POST `{asset_id, enabled}`: lets cron switch the server on, or stops it. Allowing it needs a password from the last ten minutes and a link that has brought a state, else 409. Cron asks the panel once a monitor of the device fails or its agent falls silent, and sends the command when the panel has said `offline` for five minutes and nothing on the device has been heard for six. It tries at most three times in 24 hours, a quarter of an hour apart. A device in maintenance, a server the provider has blocked and one that still answers are left alone. Every attempt is in the history. The administrators are told about the first one, about the return and when no attempt is left, and once in an outage why nothing is being done |
| `action=hosting_start_allow` | admin | POST `{asset_id, user_id, allowed}`: lets a user switch the server on, or takes it back. Allowing it needs a password from the last ten minutes, a link that has brought a state, else 409, and an account from `people`, else 404. The permission ends for good once the account sees no monitor of the device any more or becomes an administrator |
| `action=server_power&asset_id=` | user allowed by `hosting_start_allow` | The server of a device as such a user sees it, in `link`: `next` says what a command would come to now: `start` (it would go to the panel), `wait` (one was sent less than a quarter of an hour ago), `gave_up` (the users have sent three in 24 hours), `answers` (something on the device was heard in the last six minutes), `fine` (the monitoring misses nothing there) or `maintenance`. `nextAt` is when `wait` or `gave_up` ends. `state` and `error` are what the panel has said since the device was last heard and since it took the last command, `null` when nobody has asked since then. `error` is only ever `unavailable`, and `checkedAt` is the time. `starts` are the last three commands: `at`, `by` (`you`, `user`, `admin` or `cron`), `error` and `backAt`. Everybody else gets the 404 of an unknown device, an administrator too, who has `hosting_link` |
| `action=server_power_on` | user allowed by `hosting_start_allow` | POST `{asset_id}`: does what `hosting_start` does and answers like `server_power`. When `next` is anything but `start` it is 409 and the panel is not asked. An answer other than `offline` is good for a minute, so the panel is not asked more often. The command is in the history of the device without a name, in the audit log with it, and the administrators are told. Nobody can switch a server off here |
| `action=service_restart&monitor_id=` | admin | The services that the server of a monitor lets be restarted, the names in `RESTART_SERVICES` of its `agent.cfg`: `agent` (`monitorId`, `name` and `seenAt` of the device's monitor whose agent offers them, `null` when none does), `services` (`name` and `state`: systemd's `active`, `reloading`, `inactive`, `failed`, `activating` or `deactivating`, `exited` for one that systemd has for started though it sees no process of it, `masked` or `missing` for one that cannot be started, `null` when the agent cannot tell), `rule` (the service restarted by itself when this monitor is down, `null` for none) and `restarts`, the last three of 30 days, the newest first: `service`, `automatic` (`false` for an administrator's), `at`, `stage` (`waiting` for the agent's next report, `running`, `done`, `failed`, or `silent` when the agent never came for it or never answered) and `message`, the agent's words. An unknown monitor is 404, here and in the two below |
| `action=service_restart_now` | admin | POST `{monitor_id, service}`: queues a restart, which the agent gets in the answer to its next report. A service the server does not offer is 400. An agent silent for eleven minutes is 409, and so is a restart of the same service that has not ended yet |
| `action=service_restart_rule` | admin | POST `{monitor_id, service}`: sets the service that is restarted by itself when this monitor is down, with a password from the last ten minutes. An empty `service` switches it off. The restart goes out in the answer to a report that says the service is `inactive`, `failed` or `exited`, once the monitor has been down for two minutes and the machine up for five. It is tried at most three times in 24 hours, a quarter of an hour apart, and never while a monitor of the device is in maintenance. The administrators are told how each attempt went, or that the server has not answered in five minutes, and once in an outage that there will be no more |
| `action=domains` | assigned monitor | The registered names of the websites and the day each registration ends. Cron asks the registry of each once a day, one a run: over RDAP at the address in IANA's list, and when its ending is not there, over WHOIS if the registry says the day so (`.sk`, `.io`, `.it`). Where it does not, or does not know the name, DNS is asked whether the domain is still there. `alertDays` is the setting `domain_alert_days`: the administrators get the first message so many days ahead, 0 = none. `domains` starts with those deleted or gone, then the one that ends first. Each has `name` (`example.cz` of `https://www.example.cz/shop`), `monitorIds` (its websites this account sees), `state` (`off` when nobody watches it, `unknown` without the day, `ok`, `ending` within the limit, and once that day is over `ended`, `expired` when the registry has confirmed it, `renewing` when the registry has extended it on its own and the company it was bought from can still take that back, and on any day `deleted` when the registry is deleting it or has it no more, or `gone` when a domain whose registry does not say the day has left DNS and none of its websites runs), `endsOn` (a day, `null` = not known), `daysLeft` (below zero once it is over), `watched`, `yearly` (`.eu`: its registry does not publish the day and extends every registration by a year, so a day typed in moves by a year after the end while the domain is in DNS. When DNS does not answer, the message about the end waits a day for it) and `registry`, what came of the last question: `ok`, `renewing`, `deleted`, `not_found`, `no_date`, `no_answer` (asked again in an hour), `no_service` when there is nobody to ask (`.eu`, `.de`, `.at`), `gone` as in `state`, `null` = not asked yet. Nobody is asked about a domain that is not watched. A website on an IP address, a local name or a name of a shared service (`pages.dev`, `github.io`) has none |
| `action=domain_save` | admin | POST `{name, endsOn, watched}`: stores the day a registration ends, and whether to warn about it. An empty `endsOn` forgets the day and without `endsOn` it stays as it is. The day its registry says next replaces it, only a registration the registry has extended on its own keeps the later day somebody typed in. Answers like `action=domains`. A name no website runs on is 404. What is not a date, is over or is more than eleven years away is 400. The messages go out from the hour of the daily reminder, after the registries have been asked: at the limit, two weeks, a week and a day ahead, once after the end and once when it is `deleted` or `gone` |
| `action=presets` / `save_preset` / `delete_preset` | public read, admin write | Metric profiles, `save_monitor` assigns one to a monitor (`preset_id`). A save under an `id` that is gone is a 404, a name another preset has a 400 |
| `action=status_pages` / `save_status_page` / `delete_status_page` | list public, hidden pages and writes admin | Public status pages. A save under an `id` that is gone is a 404 |
| `action=status_page&slug=` | public, a hidden page admin | One status page by its slug, for the public page: `title`, `description`, `monitorIds` (empty = every public monitor) and `displayOptions` with every default filled in. A hidden page answers 404 to anyone but an administrator, the same as a page that does not exist, so slugs cannot be probed. A missing `slug` is 400, and a failed read is `500 {"error": "status_page_unavailable"}`, never a 404 |
| `action=dashboard_layout` | logged in | Tile order and visibility. An empty `tiles` is the default page |
| `action=users` | admin | User list, each account with its `monitorIds` |
| `action=export_config` | admin | Configuration export of `devices`, `monitors`, `presets`, `statusPages`, `domains` and `settings`, without the secrets the settings page masks (see below) |
| `action=generate_metrics_token` | admin | Token for the Prometheus exporter |
| `action=upload_logo` | admin | Status page logo |
| `action=send_digest&period=` | admin | Manual digest send. The next digest from cron is compared with the last one from cron that reached somebody, never with a manual one. After an update that counts the score by other rules, the first digest leaves the score out of the comparison |
| `action=digest_preview&period=` | admin | The weekly (`period=weekly`) or monthly (`period=monthly`) digest as `text/html`, the very page the e-mail carries, of the last whole week or month, in the viewing admin's e-mail language (else the global one). Nothing is sent and the trend snapshot the next real digest compares against is not touched. Any other `period`, a missing one included, is a 400 rather than a weekly digest. The app opens this preview, and admin.php's twin went with the legacy UI (D1) |
| `action=trigger_remote_action` | admin | Action on a router (allowed ones only). It waits for the next report of the agent, and one that has waited for a quarter of an hour fails and is never sent |
| `action=discovered_services` / `import_discovered_service` | admin | Services the agents found and nobody watches yet, and their import. `mode` says who will check one: `active` the hosting at `target`, `agent` the agent by `process` and `port`. One without a port counts as watched when a monitor of the device watches its process, whatever its name is. `importBlocked` is the reason it cannot be watched, else null. An import in `active` mode tries the address once. When the hosting cannot connect, the agent takes the service over and the answer says `agentTookOver: true`. Without a process and a port that is a 400 with the reason |
| `action=get_subscriptions` / `save_subscriptions` | logged in | Alert subscriptions, limited to the monitors the account can see. Each value is what the alert really uses (an admin without a row follows the monitor's and the profile's switches). The save replaces all of the account's rows: a monitor left out of the list loses its row (an admin then follows those switches, a `user` gets no alerts about it). Each row may carry `shown`, the values the form loaded, and only the channels that differ from it change. Without `shown` the stored values count as shown, with 0 for NULL or a missing row (what clients before `shown` displayed). An untouched channel keeps what was stored (an admin's stays NULL and follows those switches). An admin's changed channel equal to what those switches give is stored as NULL, so it keeps following them. A row that means the same as none is not kept. `telegram` is there only for an account with a chat of its own. Until somebody chooses it for a monitor, it is on wherever the account hears about that monitor. A form without it leaves it so, unless it switches the last channel off |
| `action=public_subscribe` / `public_subscribe_confirm` / `public_unsubscribe` | public | E-mail subscription for visitors without accounts: double opt-in (nothing is sent until the owner confirms), IP rate limit on sign-up, neutral responses (no enumeration), one-click unsubscribe link in every mail |
| `action=public_subscribers` / `delete_public_subscriber` | admin | Subscriber overview and manual removal (GDPR requests) |
| `action=save_user` / `delete_user` | admin | User management for the React app (create sends the invite e-mail, delete refuses the own account, and `monitorIds` sets which monitors a `user` account sees - omitted keeps the assignment, `[]` clears it, unknown ids are dropped). Before 2026-08 these existed only as admin.php form handlers and the React page's calls hit "unknown action" |
| `action=my_profile` / `update_profile` | logged in | Own profile: contacts, notification channels, e-mail language, changing the e-mail or the password (both require the current password in `oldPassword`). A new password ends every other sign-in of the account, also one set in `save_user` or `set_password`. `telegram` is the account's own chat, described below |
| `action=telegram_link_start` / `telegram_link_check` | logged in | POST. Links a chat in Telegram with the account. The first one answers `url`, which opens the bot with a code that works once and for 15 minutes. After the person presses Start there, the second one reads what people wrote to the bot and links the chat, and so does cron within a minute. Telegram is asked only while a code waits. `problem` says why the bot is of no use: `no_bot` (the settings have no token), `token` (Telegram does not know it), `taken` (somebody else reads the messages of this bot, so every installation needs one of its own) or `no_answer`. `telegram` is what the profile shows: `bot` (a token is set), `name` (who the chat is with, `null` = none is linked), `linkedAt`, `notifications` (the switch), `waitsUntil` (how long the code works, `null` = none waits), `shared` (the shared chat of the settings is the same one. An alert then comes there once, as the account's own message where it has one) and `last`, the last message to it, with `result` (`sent`, `unknown` or `failed`), `at` and `reason` in the words of Telegram. The number of the chat is never answered |
| `action=telegram_switch` / `telegram_test` / `telegram_unlink` | logged in | POST `{enabled}` turns the messages to the chat off or on. `telegram_test` sends one there, or is a 409 without a chat. `telegram_unlink` forgets the chat. The chat is told when it is linked and when it no longer is. All three answer like `telegram_link_check` |
| `action=oauth_unlink` | logged in | Unlink the OAuth sign-in (requires the current password) |
| `action=oauth_start` / `oauth_callback` | public | OAuth sign-in as a browser navigation that ends in /app (see Authentication) |
| `action=oauth_link_start` | logged in | Starts a link of a provider to the account with its password. Answers the address to send the browser to (see Authentication) |
| `action=totp_setup` / `totp_confirm` / `totp_disable` / `totp_recovery_regenerate` | logged in | Two-factor enrollment: the secret stays in the session until a code confirms it. Confirming returns ten one-time recovery codes (hashes only are stored, shown exactly once). A recovery code works in place of the TOTP code at login and is consumed. Confirming, regenerating a set and disabling all require the password. `totp_setup` and `totp_confirm` answer 409 while 2FA is on, so replacing it means disabling it first |
| `action=set_password` | public (one-time token) | Set a password from an invite or reset e-mail. The token is consumed on first success. A link that has run out, was used or never existed gets one and the same 400 with `code` `link_refused` |

`export_config` deliberately omits accounts, passwords, tokens, webhook URLs and
agent keys - it exists to back up settings, not to clone access. A monitor in it
has everything that can be set, and the ids its device, its preset and the
status pages name it by. What was measured stays out. Its settings are
the keys of `bk_settings_keys()` minus `bk_settings_secret_keys()`, the values
the settings page masks. Runtime rows (caches, per-user layouts, node
locations, `schema_version`) are not settings and stay out. The cron key
stays out too, although the settings page shows it in full: it authorises
`node_api.php`, `cron.php?key=` and agent registration (see below). `domains`
carries the days somebody typed in and the domains nobody watches. The other
days come back from the registries.

The settings key list lives in exactly one place (`bk_settings_keys()` in
`db.php`) and `run_settings_parity_lint.php` checks that the UI never asks for a
key the server does not know. It used to exist three times and drifted, which
silently erased WhatsApp settings: they could be saved but were never read back,
so the form showed empty fields and the next save overwrote the real values.

---

## Device interfaces

### `POST agent_api.php`

Telemetry from agents (VPS, OpenWrt). Authorised by the `agent_key` field in the
body. Requires POST and valid JSON, otherwise 405 / 400. Only `agent_key` is
required: `cpu`, `ram` and `hdd` may be `null`, which agents send on their first
run and after a reboot. The report of an archived monitor is refused with 403 and
`archived: true`.

The server accepts keys it does not know in advance - otherwise a new metric from
an agent would vanish silently. Limits apply though: a typed server-side value
always wins, credentials are never taken over, the name has to look like an
identifier, an array is capped at 8 KB and at most 64 new keys are added at once.

`action_result` arrives as a separate lightweight POST - the confirmation of a
performed Remote Action. It carries no telemetry fields, so it is handled before
their validation. Its `status` is `executed` or `failed`, and anything else is
stored as `failed`. The first answer to an action that was sent counts, and only
that one. Agents never put it in a full report, and the server does not read it
there.

`restart_services` (`agent.sh`, `agent.py`) is what the server lets the
dashboard restart: at most ten services, each with its `name` and `state`, or
`null` when `RESTART_SERVICES` in `agent.cfg` names none or the agent takes no
actions. The dashboard offers nothing else, and the agent refuses any other
name.

`update_failed` (`agent_openwrt.sh`) is `{version, why, need_kb, free_kb}`, why
the last try to install a newer agent did not work out: `space`, `write`,
`download`, `checksum` or `refused`, with the two sizes for `space`. The finding
about a newer agent says it while the server offers that very version.

`failed_units` (`agent.sh`, `agent.py`) is `{total, units}`, what systemd lists
as failed with at most twenty names, or `null` without systemd and in Docker.
Each of `filesystems` carries `ro` when the agent knows whether it can be
written to, and `system: true` marks the system drive of Windows, which `hdd`
speaks for already. `agent_run_ms`, `agent_prev_cpu_ms` and `agent_time` are
the agent about itself: how long the run took, what the one before cost in
processor time and what time the machine has.

**What a report raises by itself** (`agent_alerts.php`), subject to the
`agent_notifications_enabled` switch. The event is written to the timeline
either way:

| Status | From | When |
|---|---|---|
| `server_rebooted` | `uptime` | The machine started after the report before. Only in the timeline when it was planned (a maintenance window, `reboot_required` in the report before), when an outage of the device was already told, and for six hours after the last such alert |
| `oom_kill` | `oom_kills` | The kernel ended a process for lack of memory, once in 24 hours. Never for a container (`virtualization`), which sees the count of its whole host. That is the event `oom_kill_host` |
| `storage_failing`, `storage_recovered` | `smart` | A disk that was not told yet fails its own test, and all of them pass again |
| `ups_on_battery`, `ups_power_back` | `ups_status` | `OB` for two minutes, at once with `LB`, and `OL` for two minutes. `agent.ps1` is left out, it cannot tell a UPS from the battery of a laptop |
| `service_failed`, `service_restored` | `restart_services` | A listed service is `failed` for two minutes. One that a monitor restarts (`restart_service`) is left to that monitor for a quarter of an hour, and for as long as it is down |
| `unit_failed`, `unit_restored` | `failed_units` | Another systemd unit is failed for two minutes, and off the list for ten. One that fails again within a day of its end is told again, and then it has to be off the list for a day, so a nightly job that keeps failing does not write every night. It is a warning and waits for the end of the quiet hours. What had failed when the agent first sent the list is in the findings only. The agent leaves out what `IGNORE_UNITS` in `agent.cfg` names |
| `storage_failing`, `storage_recovered` | `filesystems[].ro` | A mount that was writable is mounted read-only for two minutes, and is writable again. One that was never seen writable is left alone. ext4 on kernels from about 5.15 to 6.14 stops the writes after an error and still says it is writable, so there nobody can tell |

A router says its restart and its lack of memory only in the timeline. While the
agent's own monitor is in maintenance nothing is said, and what is still wrong
afterwards is.

**Heartbeat after a refused report** (agent 0.1.15): when the server refuses a
report whole (400, 413 or 422), the agent follows it with
`{"agent_key", "agent_type", "version", "uptime", "payload_rejected": true,
"rejected_http", "payload_len", "suspect_keys"}` and no `cpu`. It is no report:
no metrics row, no status change and no update offer or action in the answer
(`{"success": true}`), and `agent_last_seen` stays the last accepted report. It
goes into `last_details.report_unreadable` (`heartbeat_at`, `agent_http`,
`agent_version`, `uptime`, `payload_len` and at most 10 `suspect_keys` of
`[a-z0-9_]{1,64}`, names only), which the collection issue `report_unreadable`
shows, and it keeps the router out of `agent_offline`, DOWN and `agent_silent`
while the streak lasts. The next accepted report clears it.

**Registration** (`{"action": "register", "token": "…", "hostname": "…",
"agent_type": "openwrt"|…}`. The bash and OpenWrt agents send it for
`--register TOKEN URL`) creates the monitor with its own device (asset) and
answers its `agent_key`. The
token is `agent_registration_token` from Settings. **When that setting is empty,
the cron key (`cron_key`) is accepted in its place** - so a fleet can register
with the cron key alone, and giving someone the cron key lets them add
monitors. That, `node_api.php` and `cron.php?key=` are why the configuration
backup (`export_config`) leaves the cron key out. The installer gives every
fresh install its own `cron_key`. With both empty, registration is refused
(403). A wrong token is 403.

**The answer is the way back to the agent, not only a receipt.**

- With a Remote Action waiting (Remote Actions on for the monitor and the
  action among its allowed ones, or the restart of a service on a server whose
  report carries `restart_services`) the answer carries `pending_action`:
  `action_id`, `action`, `timestamp`, `nonce` and `signature`, the
  HMAC-SHA256 of `action=…|ts=…|nonce=…` keyed with the monitor's
  `agent_key`. The agent acts only on a valid signature. `service_name`
  travels outside the signed string, because deployed agents sign exactly
  those three fields. One action per answer, marked `sent` as it goes out,
  so it is never signed and sent twice.
- A router with `restart_wan` switched on gets a `restart_wan` nobody asked
  for when its WAN has been lost for five minutes (`wan_lost`), the router has
  been up for five and the WAN port has a link. The report also has to say that
  the traffic goes another way: `wan_up` is `false`, or `mwan3_active_gw` names
  another interface than `wan`. A ping that fails is not enough, because where
  the provider drops pings the reports still come over that very WAN. It is
  tried at most three times in 24 hours, a quarter of an hour apart, and never
  while a monitor of the device is in maintenance.
- A report with `speedtests[]` (agent 0.1.7, at most 50 taken per report)
  gets `speedtests_acked`: the timestamp of the newest stored item (a
  re-sent one counts) older than every item whose store failed. The agent
  deletes its result files only up to it and never on a bare 200, and `null` =
  none, so everything comes again (the unique key makes that a no-op). A
  failed store is `speedtest_store_failed` in `last_details.ingest_issues`, and
  an item without a measurement time is `speedtest_rejected` and does not
  hold the receipt back. An item whose rate and byte counter disagree
  (`Mbit/s × 15 s × 125000` more than 10 % off the bytes, a unit or parser
  bug) is stored and acked as `unit_mismatch`, in `ingest_issues` and in the
  row's `diagnostics`, and `wan_bottleneck` never counts it. A `diagnostics`
  object with no allowed key or over 2048 bytes is left off the row as
  `speedtest_diagnostics_dropped`.

**Agent 0.1.7 (OpenWrt) adds** `wifi_radios[]` (one object per wireless netdev,
at most 16: band derived from the frequency, generation and width, client
counts by capability and encryption, noise and channel busy), `storage_disks[]`
(at most 8 physical disks with 16 partitions each, SMART state, temperature,
error counters, wear, host-written bytes), `agent_tools` (seven strict booleans
saying which optional programs the router really has), `wan_path` (packet
steering, flow offloading, SQM, ring drops) and the WAN counters. Rules the
server applies to all of them:

- **Out of range becomes `null`, never a bound.** A busy figure of 101 % or a
  temperature of 0 °C is not clamped to 100 or to a minimum: it is dropped,
  because a clamped value reads like a measurement.
- **An absent `storage_disks` keeps the last list.** Agent 0.1.6 does not send
  the key and a 0.1.7 report that had to shrink may drop it. Reading that as
  "no disks" would erase a working disk list. A key that IS sent replaces it.
- The WAN counters are stored as the **step** between two readings (every
  report, once an hour for the ring and the six port counters of agent 0.1.13),
  and the step is `null` across a reboot or a change of WAN device - never the
  value since boot.
- The report's `speedtest_active` flag is stored per minute
  (`vps_metrics.speedtest_active`, schema 20260927r022): `1` when the flag was
  set, a speed-test result travelled in the report or the run stepped aside for
  the test, `0` when the agent said no test ran, `null` when it did not say.
  Rows from before that schema stay `null` and are never backfilled.
- **Privacy:** no MAC address, BSSID, neighbour SSID, disk serial or WWN leaves
  the router. Disk identity is a server-side hash of transport, port, model and
  size.

Alerts raised from these fields use three statuses - `storage_failing` (pages),
`storage_warning` and `storage_recovered` (neither pages) - and all of them are
subject to the `agent_notifications_enabled` switch. The event is written to the
timeline either way. Disk temperature needs two consecutive fresh readings over
the limit and clears 5 °C below it, a growing error counter is silent on first
sight and repeats at most once a day, and a filesystem alert needs two reports
over the limit and clears five points lower.

**Agent 0.1.8 (OpenWrt) adds** `lan_ports` - the wired switch, port by port,
sent with every report because a cable changes by the minute. Per port: `name`,
`link`, `speed_mbit`, `duplex`, `max_mbit` (what the port supports),
`partner_max_mbit` (what the other end advertises) and `clients`. Next to them
`bridge`, `conduits[]` (the DSA link to the CPU that every wired client shares)
and `clients_total`. The server stores it in `last_details`, which is how it
reaches the app in the `details` object of `action=monitors` - there is no
endpoint of its own. Its rules:

- **A port with no carrier has no rate.** `speed_mbit`, `duplex` and
  `partner_max_mbit` are `null` whenever `link` is `false`, and a value that
  cannot be read is `null` too - never 0 and never a plausible guess. A port
  with `clients: 0` is different: that is a measurement, "nothing has spoken
  behind this socket".
- **`lan_ports: null` means the router could not look** (no ubus, no `bridge`,
  a switch that is not DSA). A report that does not carry the section erases
  the stored one instead of keeping it: unlike the disk list, a cable picture
  from an earlier report would be a lie within a minute.
- **Privacy:** only counts leave the router. No MAC address, no hostname and no
  lease is sent or stored, and the section is never part of the public view.
- It is **not** a time series and has no metric column. The count comes from
  the bridge forwarding database, which forgets a device after a few quiet
  minutes, so a chart of it would show devices unplugging themselves.
- The only recommendation it feeds is `lan_wired_ceiling`, which still fires on
  the port **capability**. The switch merely adds the household's own numbers -
  how many wired devices share which conduit - and only when both were measured.

**The router's last error lines (agent 0.1.8, OpenWrt)** travel next to
`log_errors_24h`: `log_errors_recent` (at most 5 `{ts, prog, msg, count}`,
newest first, `[]` = the log was read and holds no error line, `null` = no
readable log or sending is switched off), `log_window_secs` (how many seconds
the counted log buffer covers, for "errors in the last N h") and
`log_lines_state` (`on`, `off_monitor`, `off_router`). Owner decision: the lines
may leave the router masked, at most five, kept in `last_details` only - no
history table - and switchable per monitor. The server masks them again
(e-mail, MAC, IPv6, IPv4, local host names, hex ids of 12+ digits, only
printable ASCII, 200 characters), so an older agent cannot store a raw address.
With the monitor's `log_lines_enabled` off it keeps none
(`log_errors_recent: null`, `log_lines_state: "off_monitor"`), and every answer
carries `"log_lines":true` or `"log_lines":false` - unspaced, the agent matches
it literally and stops collecting from its next run.

**Agent 0.1.9 (OpenWrt) adds** two top-level integers about the agent itself:

- `agent_prev_cpu_ms` - CPU time (user + system, children included) of the
  PREVIOUS run in milliseconds, a multiple of 10. Range 0-600000. It is a
  stored metric (`vps_metrics.agent_prev_cpu_ms`, rolled up into
  `metrics_daily`, a series of `action=metric_series`) and is copied into
  `last_details`. `null` after a first run, a version change or a run that was
  killed (0.1.9 then sends `agent_prev_total_ms: null` too), and for every
  agent up to 0.1.8, which does not send the key. Pair the two only when both
  are non-null.
- `runs_skipped_killed` - runs the lock takeover stopped after 300 s since the
  last accepted report. Range 0-100000, `last_details` only, next to
  `runs_skipped_lock` and `runs_skipped_post`. A count above 0 adds a third
  reason to the `reports_missing` collection issue. `null` from agents up to
  0.1.8, never 0.

Out of range, negative, fractional or not a number is `null`, never a bound.

**Agent 0.1.13 (OpenWrt) adds** to the hourly `wan_path` object:

- the WAN port's own counters from the same `ethtool -S` read, cumulative:
  `rx_overrun`, `rx_discard`, `bad_crc_event`, `mac_receive_error`,
  `refill_errors`, `oversize_received`. `null` = the driver does not print that
  name, `0` is a measurement. The server stores each as an hourly **step**
  (`wan_rx_overrun`, `wan_rx_discard`, `wan_crc_errors`, `wan_mac_rx_errors`,
  `wan_refill_errors`, `wan_oversize`), gated like `wan_ring_drops`.
- the SFP module's readings in kernel units, only when exactly one module hwmon
  exists: `sfp_temp_mc`, `sfp_temp_max_mc`, `sfp_temp_crit_mc` (m°C, range
  -60000 to 200000) and `sfp_rx_power_uw`, `sfp_rx_power_min_uw`,
  `sfp_rx_power_lcrit_uw` (µW, 0-100000), plus `sfp_phy_hwmon` (strict bool:
  `true` = a PHY inside the module has its own hwmon, i.e. a copper-class
  module, `false` says nothing about fibre). `last_details` only, no series.
  No serial number or EEPROM content is ever sent.

**Agent 0.1.15 (OpenWrt) adds** `collect_errors`: the collectors the run gave
up on, one `kind:tag[:name]` token each (`timeout:df_root`,
`stuck:wifi:phy0-ap0`). Kind `stuck` is a call the agent abandoned while the
kernel still holds it and raises the collection issue `collector_stuck`.
`timeout`, `skipped` and `budget` mean this run has no value from that
collector and raise `collector_timeout`. `error` is stored but raises nothing
yet. The server keeps at most 32 unique tokens of exactly that grammar and
drops the rest. Every full report replaces the list (`[]` = nothing failed). A
report without the key stores `null`, and a reduced run keeps the last full
report's list. `last_details` only, no series.

### `GET|POST node_api.php?action=get_monitors|post_results`

Interface for remote measurement nodes. Authorised by a shared `cron_key`,
sent as `?key=` or in the `X-Node-Key` header (`hash_equals`, so without a
timing side channel). With `cron_key` empty every call is 403.

A node downloads the list of monitors to check and posts results back with its
`location`, stored as the row's `checked_from`. That value is what fills
`action=regions`. `post_results` takes POST only, anything else is 405.

A posted result only adds a row to `monitor_logs`, with `source = 'probe'`
(set by the server, never taken from the post). The monitor's status,
`last_checked` and `last_details` stay with cron, which applies maintenance,
`alert_confirm_failures` and `alert_confirm_recoveries`, notifications and the incident lifecycle. A result's
`details` are ignored. A result whose `status` is not `up` or `down` is not stored (a probe measures only those: its `warning` would reach the public failure list, its `maintenance` or `unknown` would turn measured time into time nobody measured), and neither is
one for a monitor in maintenance (`is_in_maintenance`, as cron applies it):
cron logs the window as `maintenance` rows, and a probe's `down` in it (the
planned work's 503) would be an outage in availability and `action=sla_report`
that no alert or incident ever had. `response_time` is stored in whole
milliseconds (`bk_response_ms`): a missing value or a failed check's 0 is NULL,
and an `up` result's 0 (an answer under 1 ms) is 1 ms.

Every row of `monitor_logs` records its writer in `source` (schema
20261101r024): `cron` (its own checks, maintenance rows and a silent agent's
`unknown` / `down`), `heartbeat` (cron's evaluation of a heartbeat monitor),
`agent` (`agent_api.php`) or `probe` (a row posted here). A probe's row is a
measurement: it counts in availability (`uptime_windows`, `daily_uptime`,
`sla_report`'s `uptimePct` and `outageMinutes`, the badge), the history
(`action=events`, the CSV export) and `action=regions`. Its response is the
distance of another place, so it is in no chart, average or percentile of the
response: `metric_series`, `metric_series_batch`, `metric_heatmap`, `avgMs` in
`daily_uptime`, `p50Ms` to `p99Ms` in `sla_report`, `avgLatencyMs` in
`public_status`, the health score, the trend, the unusual value and the digest
count the checks from the hosting. The other places are in `action=regions`.
A day stored before v0.1.6 whose checks are gone keeps the mixed average. It
never confirms an outage, splits one or gives it its reason: it is not in the
`alert_confirm_failures` or `alert_confirm_recoveries` streak or the latency alert's window, does not start,
end or split `lastOutage` and `mttrSec` in `action=sla_report` or a change in
the monitor timeline, is never `statusChange` or its `fromStatus` in
`action=events`, and a failed probe check there is `isDown` false with no
outage end. The digest's incident count, biggest incident and monthly incident heatmap leave it out too,
and with it an agent's silence shorter than `agent_offline_timeout`, which nobody is told of either.
So `outageMinutes` can hold a probe's failure that `lastOutage` does not.

The reason given for a status - a status finding's `detail` in
`action=findings`, the administration's outage diagnostics, the daily
reminder, an open outage card in `action=incidents` - is the message of the
newest row in the monitor's current state that a probe did not write. So is
every "current" value read off the newest row: the response time in
`action=monitors` and `metrics.php`, the HTTP code in
`action=websites_overview` and the check stages behind the tips. A probe's
failed check sends the time it waited (up to 8 s), which is no latency of the
monitor.

A row from before schema r024 has no `source` (NULL) and counts everywhere as
it did, a probe's of that time included, until the 30-day logs prune it.

> **Status:** measurements do not come from a single place. Besides the main
> server, the Cloudflare Worker (`cloudflare-agent.js` in the agents
> repository) posts here every five minutes from the Cloudflare location that
> runs it, so "the service is dead" can be told apart from "our server cannot
> see it". It is the one probe: the GitHub Actions probe (`monitor.yml`) was
> removed on 30 Oct 2026, and the self-hosted PHP node (`node_client.php`) is
> gone too - nothing ran it, and it carried copies of the checks of its own.
> The GitHub probe's rows keep their locations until the logs are pruned
> (30 days). Written before schema r024, they have no `source`.

---

## Other endpoints

| Endpoint | Format | Access | Description |
|---|---|---|---|
| `metrics.php?token=…` | Prometheus text 0.0.4 | token | Scraping by an external Prometheus, disabled when no token is set. The token may also be sent as an `Authorization: Bearer` header |
| `badge.php?id=&type=` | 302 | public | Deprecated alias - redirects to `action=badge` (old README embeds keep working) |
| `widget.php?id=` | 302 | public | Deprecated alias - redirects to `action=badge&type=uptime`, the 30-day availability its HTML card headlined. The card's iframe never showed on another site (`X-Frame-Options: SAMEORIGIN`), but an `<img>` of the badge does |
| `health.php` | JSON | admin or CLI | Database schema completeness check, that config.php prints nothing and that `cron_key` is set. `Schema tables` and `Schema columns` name every table and column schema.sql creates that the database lacks (cron's daily self-test logs the same list). Without a readable schema.sql both fail. `schema_version` fails while the stored version is not the one db.php expects: a migration step failed for real (the check names it, and db.php runs the list again 10 minutes after each failed run), migrations.php is missing, or an upload is half done |
| `cron.php[?key=…]` | text | CLI or `cron_key` | Data collection, from the web only with the key. An install without one lets a web call in once 45 s have passed since the last run started (an earlier call is answered 200 and does nothing), and `health.php` fails its `Cron key` check. Over the web the answer says only how the run ended, `200` or, when no monitor could be checked, `500`. What it did with each monitor is only in the output of the command line |
| `api.php?action=portal_status` | JSON | public | The game portal's servers: `teamspeak`, `minecraft` and `discord`, each with `status` (`up` / `down` / `warning` / `maintenance`, `unknown` while collection is stale, `null` when no public monitor covers the game), `online` (`up` or `warning`, a degraded server still answers), `checkedAt` and `name`, plus `clients_online` / `clients_max`, `players_online` / `players_max` / `version` or `online_count` / `total_count`. One monitor per game: the first by id of exactly that type on the public page. A count is given only while the server is online and is `null` when nobody measured it. `total_count` is always `null` (Discord's widget has no member total). `api.php` with no action answers the same with `Deprecation: @1793750400` (2026-11-04) and becomes a 400 like any unknown action once the portal calls `portal_status`. A failure is `500 {"error": "overview_unavailable"}` |

---

## Writes: POST + CSRF

Since 2026-08 every state-changing action accepts **POST only** (GET gets 405)
and every session-authenticated write must carry the session's CSRF token in
the `X-CSRF-Token` header (multipart forms may send a `csrf_token` field
instead). The token comes back from `action=login`, `action=login_2fa` and
`action=session`. Every sign-in leaves one in the session, an OAuth one too.
Token-authenticated flows (`set_password`) and session-establishing ones
(`login`, `login_2fa`, `setup`, `forgot_password`, `logout`) are exempt. Two
actions write the session on a GET. `oauth_start` puts a fresh `state` and the
provider in the session, replacing a round trip already started. Like any
link it can be opened from another site. The
provider sends the browser back to `oauth_callback`, which signs in or links
the provider to the account. The single-use `state` of the session's own
`oauth_start` guards it instead of the token (see Authentication). CORS
reflects only the site's own origin - a foreign origin gets no
`Access-Control-Allow-Origin` at all.

The session cookie is `HttpOnly` and `SameSite=Lax`, and `Secure` over HTTPS.
db.php sets these before config.php can start the session, and
`/status/.user.ini` sets them again at PHP startup, so they no longer depend on
the deployed config.php carrying its own cookie block.

## Versioning and stability

The API has no version in its URL. The application and the SPA are deployed
together, so the contract can change between commits.

What can be treated as stable is what deployed devices use, and therefore cannot
be changed without touching them:

- `agent_api.php` - runs on other people's machines
- `node_api.php` - the same
- `heartbeat.php` - the URL is hardcoded in cron jobs
- `metrics.php` - scraped by Prometheus

The rest serves our own frontend and changes with it.
