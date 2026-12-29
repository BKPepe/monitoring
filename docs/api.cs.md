# API Blood Kings Monitoring

> 🇬🇧 [English version](api.md) · 🇨🇿 Česká verze (tato stránka)


Referenční popis HTTP rozhraní aplikace `apps/status`. Sepsáno podle kódu, ne
podle záměru - u každého endpointu platí to, co dělá `api.php`, ne to, co by
dělat měl. Kde se obojí liší, je to označené jako **Pozor**.

- **Základ:** `https://bloodkings.eu/status/`
- **Formát:** JSON (`Content-Type: application/json; charset=utf-8`), výjimky
  jsou uvedené u konkrétních endpointů (SVG, Prometheus text, HTML).
- **Jazyk vět v chybách:** čeština, s `lang=en` angličtina. Požadavek, který
  jazyk neřekne, dostane ten, který si pamatuje jeho relace nebo cookie
  `bk_lang`. Kódy jsou v obou stejné.

---

## Pravidlo, které platí pro celé API

**Co se nezměřilo, je `null`. Nikdy nula, nikdy zástupný řetězec.**

Toto není stylistická poznámka, ale kontrakt. Odpověď `"cpu": null` znamená
„tuhle hodnotu nemáme", ne „procesor je nevytížený". Klient je musí rozlišit -
v našem rozhraní se `null` vykresluje jako pomlčka.

Stejně tak `"uptime": null` u čerstvě založeného monitoru **není** 100 %.
Průměr z nula měření neexistuje. Kdo ho dopočítá na 100 %, vyrobí si údaj,
který nikdo neměřil.

Dodržování hlídají linty v CI (`run_honesty_lint.php` a spol.), takže regrese
tohohle typu neprojde revizí, ale spadne v bráně.

---

## Autentizace

Aplikace nemá API tokeny pro třetí strany. Rozlišují se čtyři režimy:

| Režim | Jak se prokazuje | Kdo ho používá |
|---|---|---|
| **Veřejné** | nijak | stavová stránka, hlídač |
| **Přihlášený** | session cookie (`action=login`) | React SPA |
| **Administrátor** | session cookie + role `admin` | správa konfigurace |
| **Klíč zařízení** | `agent_key` / `token` v těle nebo URL | agenti, sondy, heartbeat |

Přihlášení:

```http
POST /status/api.php?action=login
Content-Type: application/json

{"username": "admin", "password": "…"}
```

Odpověď nastaví session cookie. Všechna další volání ji musí posílat
(`credentials: 'include'` ve `fetch`). Odhlášení: `POST action=logout`. Ukončí i relaci staré administrace a zapíše do auditu záznam `logout`.

Stav relace: `GET /status/api.php?action=session`.

Účet s dvoufázovým ověřením dostane stejný druhý krok po hesle i po OAuth
poskytovateli. `action=login` odpoví `requires2fa` a chce `totp_code` (TOTP
kód nebo záložní kód) spolu s heslem znovu. Dokud kód neprojde, session drží
jen čekající účet, nikdy přihlášení, a `action=session` říká `pending2fa:
true`. Přihlášení pak dokončí `POST action=login_2fa` jen s `{"totp_code":
"…"}`. Odpovídá jako `action=login`: 401 na špatný kód (počítá se do
zámku) nebo když nic nečeká, 429, dokud je účet zamčený. Kód projde jen
jednou. Podruhé se stejný nebo starší kód odmítne jako špatný a platí až
následující.

Odmítnuté přihlášení nese `code`: `bad_credentials`, `bad_code`, `totp_used`
(kód už jednou přihlásil), `locked` (s `retryMins`) nebo `no_pending`.
`message` říká totéž anglickou větou.

Akce, které po přihlášeném účtu chtějí heslo, započítávají špatné pokusy do zámku
přihlášení: po pěti za 15 minut, podle účtu nebo adresy, odpovídají ony i přihlášení
15 minut kódem 429.

Jedno heslo platí deset minut pro citlivé akce: `save_user`, `delete_user`,
`generate_metrics_token`, `save_settings`, když mění tajný klíč, SMTP server,
`site_url`, OAuth client ID nebo `trusted_proxies`, a pole na heslo u
`update_profile` (nový e-mail), `oauth_link_start`, `oauth_unlink` a akcí 2FA,
když přijdou prázdná. Okno otevře přihlášení heslem a také `POST action=reauth`
s `{"password": "…"}` (400 pro špatné heslo). Přihlášení přes OAuth ho
neotevře. Mimo okno tyto akce odpoví 403 s `code: "reauth_required"` a /app se
na heslo zeptá a požadavek pošle znovu. Nové heslo chce staré pokaždé.

Přihlášení přes OAuth je navigace prohlížeče, ne volání: `GET
/status/api.php?action=oauth_start&provider=github` (nebo `google`,
`discord`, `gitlab`) pošle prohlížeč k poskytovateli. Propojení s přihlášeným
účtem začíná přes `POST action=oauth_link_start` s `{"provider": "…",
"password": "…"}`, které vrátí `url`, kam prohlížeč poslat. Propojený poskytovatel
přihlašuje bez hesla, takže samotná session ho přidat nemůže. Ten odpoví na
`admin.php`, adresu zaregistrovanou u něj, a admin.php to přepošle na
`action=oauth_callback`. Za proxy, která ukončí TLS a řekne to
v `X-Forwarded-Proto`, je to adresa s https. Přihlášení končí v /app: `/app/`
po přihlášení, `/app/setup`, když účet čeká na kód 2FA,
`/app/profile?oauth=linked` po propojení. Parametr `next` v úvodním odkazu řekne,
která stránka se má otevřít místo `/app/`, je to cesta uvnitř aplikace, třeba
`/incidents/12`. Čekání na kód i nedokončené přihlášení ji nesou dál na
`/app/setup` a cokoli jiného než taková cesta se ignoruje. Cesta,
která nedoběhla, vede na `/app/setup` (u propojení na `/app/profile`)
s `oauth_error` = `state` (odpověď, kterou tahle session nezačala),
`unavailable` (chybí client ID), `denied` (zrušeno u poskytovatele),
`provider` (poskytovatel účet nepotvrdil), `not_linked` (tuhle identitu
nemá propojenou žádný účet), `taken` (už ji má propojenou jiný účet, takže
se nic nepropojilo) nebo `link_session` (účet, který propojení začal, už není
ten přihlášený, takže se nic nepropojilo) a s `provider`.
`link_session` vede na profil, jen dokud je session pořád přihlášená. Když
její účet mezitím někdo smazal, už přihlášená není a vede na `/app/setup`.
Přihlášení i odhlášení zahodí cestu, kterou session předtím začala, a odpověď
na ni dostane `state`. /app je ta vedle
adresáře `/status`, takže instalace v podadresáři v něm zůstane. Starý odkaz
`admin.php?login_oauth=` přeposílá na `oauth_start`, `?link_oauth=` a
`oauth_start&link=1` vedou na `/app/profile`, který si heslo vyžádá.

### Kdo vidí který monitor

Monitor patří účtům, které jsou k němu přiřazené, a jeden monitor jich může mít
víc. Administrátor vidí a mění všechny monitory. Účet s rolí `user` vidí jen
přiřazené monitory, jen pro čtení, spolu s vlastním profilem a odběrem
upozornění pro tyto monitory. Se zařízením smí udělat jediné, zapnout jeho
pronajatý server, když mu to administrátor dovolí (`hosting_start_allow`).
Monitor, který volající vidět nesmí, odpoví 404
stejně jako neexistující, takže id nejde osahávat. Řádky označené **přiřazený
monitor** se řídí tímto pravidlem a seznamy vracejí jen viditelné monitory.

`scope=public` si u `public_status`, `monitors`, `daily_uptime`, `uptime_windows`, `regions`,
`events` a `incidents` řekne o pohled veřejné stavové stránky. Zahrnuje
veřejnou sadu (níž), je stejný pro každého - i pro přihlášeného
administrátora - a nenese cíle, hostname, procesy ani názvy rozhraní.
Nepřihlášený volající dostane vždy tento pohled.

### Které monitory jsou veřejné

Veřejnou stavovou stránku indexují vyhledávače, takže ukazuje vybranou sadu:
weby a herní služby. Servery (`vps`), domácí router (`openwrt`) a služby
hlídané agentem (`agent_service`) na ní nejsou, dokud je tam vlastník nedá.
Přepínač je `monitors.is_public`: `1`/`0` je volba vlastníka, `NULL` (nikdy
nezvoleno) se řídí typem, takže každý monitor založený aplikací, importem nebo
prvním hlášením agenta dostane stejné výchozí nastavení.

Všechno anonymní pokrývá jen tuto sadu: veřejný pohled akcí výš, odznak
flotily (`badge`), `rss.php` a starou stránku `/status/`. Monitor mimo ni tam
odpoví jako neexistující - `badge` s jeho `monitor_id` je 404, pokud volající
není přihlášený a nesmí ho vidět - protože odznak tiskne jeho jméno. Incidenty
nenavázané na žádný monitor zůstávají veřejné.

### Co vidí nepřihlášený návštěvník

Veřejné odpovědi nechají ze struktury `details` jen povolené klíče: agregáty
jako `cpu`, `ram` a `hdd`, verzi agenta a počty hráčů či klientů. Všechno
ostatní - IP adresy, názvy rozhraní, procesy, porty, nalezené služby - zůstává
na serveru, i klíče přidané v budoucnu. Důvod selhání se zúží na pevnou sadu vět
- HTTP kód, vypršený čas, DNS, TLS, zavřený port - bez hostitele, portu, procesu
či hledaného textu a aktualizace incidentů přijdou o automatický důvod kontroly
i jméno operátora.

---

## Chyby

| Kód | Význam |
|---|---|
| 400 | Chybí nebo je neplatný parametr |
| 401 | Nepřihlášen |
| 403 | Bez role `admin` u akce pro administrátora. Nepřihlášený volající tam dostane také 403, kromě `users` a `audit_logs`, které se nejdřív ptají na přihlášení (401). `install_cron` místo toho odpoví 409 `installer_locked`, a to po dokončené instalaci každému kromě administrátora |
| 404 | Objekt neexistuje (nebo se to nemá prozradit - viz heartbeat) |
| 405 | Špatná HTTP metoda |
| 500 | Chyba na straně serveru |
| 503 | Databáze nebo navazující služba nedostupná |

Tělo chyby: `{"error": "<věta>"}`. Endpointy agentů vracejí místo toho
`{"success": false, "message": "…"}` - historický rozdíl, sjednocení by
rozbilo nasazené agenty. Každá chyba `5xx` z `api.php` se zapíše i do logu
serveru, i s akcí a vždy česky. Chybová odpověď, kterou nejde zakódovat do JSON
(neplatné UTF-8), je `500` s chybou místo svého stavu s prázdným tělem. Většina
úspěšných odpovědí pořád volá `json_encode()` sama a ta z nich, kterou nejde
zakódovat, pořád přijde jako prázdná `200`.

**Selhané čtení nikdy není prázdný úspěch.** Když selže dotaz za seznamem
nebo souhrnem, odpověď je `500` s `{"error": "<kód>", "message":
"<věta>"}` - nikdy `200` s `monitors: []`, `incidents: []` nebo `series: {}`,
které každý klient četl jako „vše online" nebo „bez výpadků" právě tehdy, když
se nevědělo nic. `error` je stálý kód pro větvení (`monitors_unavailable`,
`incidents_unavailable`, `events_unavailable`, `daily_uptime_unavailable`,
`uptime_windows_unavailable`, `metric_series_unavailable`,
`audit_logs_unavailable`, `overview_unavailable`, `findings_unavailable`,
`sla_report_unavailable`, … - vždy
`<akce>_unavailable` u čtení, `<akce>_failed` u zápisu), `message` je věta
k zobrazení. Text výjimky jde jen do logu serveru, protože umí jmenovat tabulky
i hostitele databáze.

**Databáze nedostupná:** každý endpoint odpoví `503` s `Retry-After: 60`.
`api.php`, `agent_api.php`, `node_api.php`, `heartbeat.php`, `health.php`,
`cron.php` a `metrics.php` (a každý požadavek, jehož `Accept` chce JSON a ne
HTML) dostanou `{"error": "database_unavailable", "message": "…"}`, endpointy
agentů taky. `error` je kód pro program a `message` věta k zobrazení. Stránky pro
prohlížeč dostanou značkovou chybovou stránku s kódem 503. Ani jedno neříká
proč, důvod jde jen do chybového logu serveru.

**Ještě nenainstalováno:** tytéž endpointy odpoví `503` s
`{"error": "needs_setup", "reason": "…", "setupUrl": "/app/setup"}` a prohlížeč,
který otevírá stránku, se přesměruje (302) na `/app/setup`. Požadavek, který
nechce JSON ani HTML, dostane `503` jako prostý text. Strojové endpointy se
nikdy nepřesměrují. `reason` je `config_missing` (chybí `config.php`),
`config_sample` (`config.php` má pořád zástupné heslo ze vzoru a nepřipojí se)
nebo `schema_missing` (připojí se, ale `schema.sql` se nikdy neimportoval).
`config.php` se skutečnými údaji, který se nepřipojí, je výpadek, ne první
spuštění: zůstává `database_unavailable`. `db.php` už nekopíruje
`config.sample.php` přes chybějící `config.php`.

---

## První spuštění: instalátor

`/app/setup` prochází tyto kroky. Krok s účtem je dosavadní `action=setup`.
Fungují bez `config.php` a po dokončení instalace se všechny odmítnou (viz
zámek níže).

| Endpoint | Přístup | Popis |
|---|---|---|
| `GET action=install_status` | veřejné | `step`: `config` (zapsat údaje k databázi), `config_unreachable` (skutečný `config.php`, který se nepřipojí, nebo složka nasazovaná přes CI bez funkčního: opravit přes FTP, instalátor ho nikdy nezapíše), `schema`, `account`, `installed`. Dál `locked`, `config {exists, sample, writable}`, `database {connects, schema: missing\|partial\|ready, users, tables}`, `requirements {php, phpOk, extensions, missingFiles}` (poslední stejně jako v `action=site_health`) a `csrfToken`. Při `installed` (pro kohokoli kromě administrátora) a `config_unreachable` jen `{step, locked: true}` |
| `POST action=install_test_db` | veřejné, CSRF, krok `config` | Tělo `{host, port, database, user, password[, timezone]}`. Nic nemění. `{ok: true, database: {tables, schema, users}}`, nebo `{ok: false, error, message, driverCode}` s `error` = `access_denied`, `unknown_database`, `host_unreachable`, `unknown_host`, `connect_failed`, nebo `foreign_table`, když je v databázi tabulka jiné aplikace se stejným jménem, jako má naše. Neplatný vstup: 400 `invalid_host`, `invalid_port`, `invalid_database`, `invalid_user`, `invalid_password` (řídicí znaky nebo zástupné heslo ze vzoru), `invalid_timezone` |
| `POST action=install_write_config` | veřejné, CSRF, krok `config` | Stejné tělo. Znovu otestuje připojení (při chybě 422 s kódy výše, u `foreign_table` 409), pak zapíše `config.php` z `config.sample.php` (dočasný soubor a jedno přejmenování, hodnoty přes `var_export()`): `{written: true, next}`. Když PHP zapisovat nemůže: `{written: false, next, fileName, directory, configText, passwordPlaceholder: "__DB_PASSWORD__", message}` - text nese zástupný znak, nikdy heslo. Aplikace heslo doplní až cestou do schránky |
| `POST action=install_import_schema` | veřejné, CSRF, krok `schema`/`account` | Naimportuje `schema.sql` příkaz po příkazu (chyby „už existuje" při opakovaném běhu přeskočí), čerstvé instalaci vygeneruje vlastní `cron_key` a teprve pak uloží `schema_version` (`schema.sql` žádné nastavení nezapisuje, a další požadavek doběhne migrace a uloží aktuální verzi): `{imported: true, statements, next}`. Už naimportováno: `{imported: false, alreadyImported: true, next}`. Chyba: 500 `schema_import_failed` se `statement` a `driverCode`, text MySQL jen v logu serveru |
| `GET action=install_cron` | během instalace, pak admin | Úloha cronu pro tuto složku: `{schedule: "* * * * *", command, crontabLine, script, phpBinary, phpBinaryFound, urlPath, user}`. Administrace hostingu bere `schedule` a `command`, `crontab -e` bere `crontabLine`. `user` je uživatel, pod kterým web běží, `null`, když to PHP neví. Řádek patří do jeho crontabu, protože nikdo jiný `config.php` nepřečte. Pro hosting, který místo příkazu volá adresu, je `urlPath` cesta k `cron.php` i s klíčem (`/status/cron.php?key=…`), dostane ji jen přihlášený administrátor, jinak je `null`. Binárka je PHP CLI vedle PHP, které obsluhuje web (`PHP_BINDIR`) a `phpBinaryFound: false` = holé `php` |

`next` je krok po tomto. Pak aplikace ptá veřejné `action=collection_health`
a ukazuje „čeká se na první běh", dokud nepřijde `lastRunAt` - nikdy zelenou
předem.

**Zámek.** Otevřený instalátor je cesta k převzetí, proto:

- jakmile se databáze připojí a existuje účet, každý krok odpoví
  `409 installer_locked` (počet účtů, který nejde přečíst, se počítá jako
  existující). Zámek odpovídá dřív než kontrola CSRF.
- `config.php` se zapíše jen tam, kde žádný není, nebo kde má pořád zástupné
  heslo ze vzoru, jinak `409 config_exists`. Při výpadku databáze tak skutečný
  `config.php` nahradit nejde.
- nikdy se nezapíše ve složce, kam nahrává nasazení z CI (FTP-Deploy-Action tam
  nechává `.ftp-deploy-sync-state.json`, čerstvé nahrání ho nikdy nemá):
  chybějící `config.php` nebo zase vzorový je tam taky `config_unreachable`.
  `install_test_db` a `install_write_config` odpoví `409 config_exists`,
  `install_import_schema` odpoví `409 database_not_configured`.
- zápisy jsou POST s CSRF tokenem relace (`X-CSRF-Token`) jako každý jiný
  zápis v relaci. Token dává `action=install_status`.
- heslo se nikdy nevrátí v odpovědi, nikdy není v URL (kroky, které ho berou,
  jsou POST) a nikdy se neloguje.

---

## Stav sběru dat

### `GET api.php?action=collection_health`

**Veřejné.** Odpovídá na jedinou otázku: běží ještě cron?

Existuje proto, že když sběr dat přestane běžet, aplikace se nerozbije - dál
zobrazuje poslední známé stavy a vypadá zdravě. Ze všech způsobů, jak může
monitoring selhat, je tenhle nejhorší, protože o sobě nedá vědět.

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

| Pole | Význam |
|---|---|
| `lastRunAt` | Konec posledního **dokončeného** běhu, `null` = cron s tímto zápisem ještě neběžel |
| `ageSecs` | Stáří v sekundách, `null`, když `lastRunAt` je `null` |
| `maxAgeSecs` | Limit z nastavení `collection_max_age_secs` (výchozí 900) |
| `stale` | `true`, když je stáří přes limit **nebo** cron nikdy neběžel |
| `lastDurationMs` | Doba běhu, `null` = neměřeno |

Endpoint je veřejný záměrně - hlídač běží jinde a nemá se čím přihlašovat.
Nic citlivého se odsud nedozví.

Hlídá to Cloudflare Worker (`apps/worker`) cronem každých 5 minut. Ten běží
mimo cPanel, takže funguje i ve chvíli, kdy je celý server mrtvý. `stale` ohlásí
hned. Serveru, který nedá použitelnou odpověď, se během minuty zeptá třikrát a
v upozornění pak stojí, že neodpovídá server. Nastavení kanálu pro alerty, a kdo
chce zprávy anglicky místo česky, nastaví i jazyk:

```sh
cd apps/worker && npx wrangler secret put WATCHDOG_DISCORD_WEBHOOK
npx wrangler secret put WATCHDOG_LANG   # en
```

Bez toho hlídač kontroluje dál, ale jen loguje - a přizná to na
`GET /api/watchdog`, kde je `alertChannelConfigured: false`.

### Funguje ten kanál doopravdy?

„Nastavený" a „funkční" nejsou totéž. Smazaný kanál, přegenerovaný token nebo
překlep v URL vypadají zvenčí úplně stejně jako správně nastavený webhook,
takže hlídač může měsíce hlásit `alertChannelConfigured: true` a přitom nemít
kam alert poslat. `GET /api/watchdog` proto vrací dvě další pole:

| Pole | Význam |
|---|---|
| `alertChannelValid` | `true` = Discord webhook potvrzuje, `false` = neplatí, `null` = nedalo se ověřit |
| `alertChannelDetail` | Důvod, když je `false` nebo `null`, jinak `null` |

Ověřuje se dotazem GET na adresu webhooku (Discord na ni vrací objekt
webhooku), takže do kanálu nic nechodí. Výsledek se hodinu cachuje - jinak by
stačilo tlouct na `/api/watchdog` a worker by tím tloukl na Discord. Celá
odpověď se drží minutu a `checkedAt` říká, z kdy je.

`stateStoreConfigured` říká, kde si hlídač pamatuje, co ohlásil. `true` je
úložiště KV, které čte každý běh: výpadek se ohlásí jednou, znovu po každém dni,
co trvá, a jeho konec jednou. `false` je cache jednoho datacentra na hodinu:
dlouhý výpadek se ohlašuje každou hodinu a jeho konec přijít nemusí. Jak úložiště
přidat, stojí v `apps/worker/README.md`.

### `POST /api/watchdog/test`

Ověření přes GET pozná smazaný webhook, ale ne to, jestli zpráva opravdu
dorazí **do kanálu** - chybějící oprávnění se pozná až při odeslání. Tenhle
endpoint projde celou cestu skutečného alertu:

```sh
cd apps/worker && npx wrangler secret put WATCHDOG_TEST_TOKEN   # jednou
curl -X POST -H "Authorization: Bearer $TOKEN" https://api.bloodkings.eu/api/watchdog/test
```

Odpověď je `{"delivered": true, "detail": null}` (HTTP 200), nebo HTTP 502
s důvodem v `detail`. Do kanálu přijde zpráva označená jako zkouška.

Bez nastaveného `WATCHDOG_TEST_TOKEN` endpoint odpovídá 404, jako by
neexistoval - jinak by kdokoli mohl kanál zaplavit. Token se porovnává
v konstantním čase, aby ho nešlo uhodnout znak po znaku.

### Co se u jednoho monitoru nesbírá

`action=monitors` dává správci u každého monitoru `collectionIssues`, seznam
položek `{type, message, since}`, který je prázdný, dokud všechna data chodí.
Aplikace ho ukazuje na nástěnce a na stránce monitoru. Tři typy mluví o samotných
kontrolách:

| `type` | Význam |
|---|---|
| `checks_stalled` | Patnáct minut bez kontroly. Buď neběží cron, nebo Discord odpovídá 429. To se týká adresy, která se ptá, a ne serveru, takže to výpadek není: monitoru zůstává stav i čas poslední kontroly |
| `type_unchecked` | Monitor má typ, který nikdo nekontroluje, ze starého importu služeb, a žádný agent do něj nehlásí. Jeho stav je `unknown` a čte se jako čekání na data |
| `metrics_unstored` | Kontrola proběhla a její stav je uložený, naměřené hodnoty ale ne, takže v grafech chybí. Zmizí s prvními hodnotami, které se uloží |

---

## Heartbeat: úloha se hlásí sama

Obrácený směr než zbytek monitoringu. Aktivní kontrola umí jen to, na co
dosáhne ze sítě - záloha, která se spustí ve tři ráno a tiše selže, je pro ni
neviditelná. Proto se hlásí úloha sama.

### `GET|POST heartbeat.php?token=…`

**Autentizace tokenem.** Token je 48 hexadecimálních znaků z CSPRNG a je
jediné, co endpoint autorizuje.

| Parametr | Povinný | Význam |
|---|---|---|
| `token` | ano | Lze předat i v cestě: `heartbeat.php/TOKEN` |
| `status` | ne | `fail` = úloha ohlašuje vlastní selhání. Cokoli jiného (i překlep) je úspěch |
| `msg` | ne | Popis, max. 255 znaků |

```sh
# na konec zálohovacího skriptu
curl -fsS -m 10 "https://bloodkings.eu/status/heartbeat.php?token=TOKEN"

# když úloha selže
curl -fsS -m 10 "https://bloodkings.eu/status/heartbeat.php?token=TOKEN&status=fail&msg=tar%20skoncil%20kodem%202"
```

Odpověď: `{"ok": true, "monitor": "Noční záloha", "result": "ok", "receivedAt": "…"}`

Neplatný token vrací **404**, stejně jako token špatného tvaru - platnost
tokenu se odsud nedá zjistit zkoušením.

Endpoint jen zapíše signál. Stav vyhodnotí cron při nejbližším běhu, takže
mezi ohlášením selhání a notifikací je zpoždění do jednoho cyklu (1-5 minut).

### Jak se vyhodnocuje stav

| Stav | Kdy |
|---|---|
| `up` | Signál přišel do `interval + tolerance` a úloha hlásí úspěch |
| `down` | Úloha se neozvala včas, **nebo** ohlásila selhání |
| `unknown` | Ještě se neozvala ani jednou, nemá nastavený interval, nebo se měla ozvat, když [monitoring sám nebyl dostupný](#když-monitoring-sám-nebyl-dostupný) nebo když na jejím monitoru probíhala údržba. Pak se čeká na další hlášení |

Rozdíl mezi `down` a `unknown` je zásadní: monitor, který nikdy nedostal
signál, **není dole** - nevíme o něm nic. Alert na výpadek, který se nestal,
je stejná lež jako vymyšlená nula v grafu.

Ohlášené selhání má přednost před stářím signálu. Kdyby ne, tiše selhávající
záloha by vypadala zdravě jen proto, že se cron spouští.

### `GET api.php?action=heartbeat_info&monitor_id=…`

**Admin.** Vrátí adresu k nastavení úlohy, aktuální stav a čas posledního
signálu. `POST` s parametrem `regenerate=1` a CSRF tokenem vyrobí nový token a
zapíše ho do auditu - stará adresa tím okamžitě přestane platit. `GET`
s `regenerate=1` se odmítne kódem 405. Jako každá absolutní adresa, kterou server vydává (e-maily,
RSS, instalace a aktualizace agentů), začíná adresa na originu `site_url`,
a dokud je prázdné, na hostu, kterému server věří.

Token se vrací **jen tudy**. V běžném seznamu monitorů není: kdyby unikl, cizí
člověk může heartbeat posílat za vás a monitor bude svítit zeleně, i když
záloha dávno neběží.

---

## Odběr a eskalace

### `GET rss.php[?page=slug]`

**Veřejné.** RSS 2.0 kanál s výpadky a jejich vyřešením. Bez parametru pokrývá
veřejnou sadu (viz „Které monitory jsou veřejné"), s `page` jen ty monitory
dané stavové stránky, které jsou ve veřejné sadě. Incidenty nenavázané na žádný
monitor jsou v každém kanálu.

Skrytá stránka vrací **404** stejně jako neexistující slug - přes RSS nelze
obejít viditelnost, kterou má stránka na webu.

Vznik a vyřešení incidentu jsou **dvě samostatné položky** s různým `guid`
(`incident-12-opened`, `incident-12-resolved`). Kdyby se vyřešení jen připsalo
k původní položce, čtečka by ho odběrateli nikdy neukázala - jednou zobrazené
`guid` už znovu nevypisuje.

Položka o vyřešení vzniká jen tehdy, když je `resolved_at` opravdu vyplněné.
U probíhajícího incidentu se nedopočítává z „teď".

Kanál je odkazovaný z hlavičky stavové stránky (`<link rel="alternate">`), takže
ho čtečky najdou samy. Jeho `<link>`, kanálu i každé položky, je tahle status
stránka: `/app/public`, u kanálu stránky s `?page=slug`.

### Jedna zpráva o změnách, které přijdou spolu

Není to endpoint, ale chování cronu a `agent_api.php`. Monitory, které v jednom
běhu kontrol změní stav stejně, jsou jedna zpráva. Hosting s pěti weby, který
spadne a vrátí se, jsou dvě zprávy, ne deset.

Incident se otevře nebo uzavře ve chvíli, kdy se stav změní, a upozornění se
zapíše do `alert_queue`. Cron odešle, co zapsal, po poslední kontrole, nebo když
nejstarší čeká minutu. Hlášení agenta odešle svoje, než dostane odpověď. Proces
si své řádky vyzvedne a každý po odeslání smaže. Když přitom skončí, převezme je
další běh cronu (nevyzvednuté po dvou minutách, rozdělané po deseti), takže
zpráva může přijít dvakrát, ale neztratí se. Skončí-li odeslání třikrát chybou,
řádek se smaže a protokol odchozích zpráv to řekne (`channel` `none`, `failed`).

Ve zprávě je jen to, co má příjemce na tom kanálu slyšet:

- účet dostane monitory, u kterých má ten kanál zapnutý, a je-li to jediný
  z nich, zpráva je stejná jako o jednom monitoru
- Discord, Slack a Telegram monitory, které posílají na tu adresu, ať je
  společná nebo jejich vlastní
- veřejní odběratelé monitory z veřejné stránky, bez důvodu
- PagerDuty každý monitor zvlášť, protože incident tam patří jednomu

Zpráva o návratu více monitorů vyjmenuje i ty, které dál nejdou. Seznam, který
se do kanálu nevejde, řekne, kolik jich chybí.

Výpadek v e-mailu a ve vlastním chatu účtu v Telegramu říká i to, co s ním na
serveru dělat, stejnými slovy jako `monitor_insights`, jakmile se to ví. Většina
výpadků zjištěných zvenku odejde bez toho, protože agent se od té doby ještě
neozval. Služba, kterou monitoring restartuje sám, to má až po hodině a výpadek
mlčícího serveru nikdy, tam stojí v důvodu, co zkontrolovat. Jméno serveru tam má
jen ten, kdo se dozvídá i o něm. Do společných chatů, SMS, WhatsAppu, Pushoveru,
PagerDuty a k veřejným odběratelům to nejde.

`alert_grouping` (administrace → Notifikace) nastavené na `0` pošle každé
upozornění hned a zvlášť. Výchozí je `1`.

Co z ohlášeného výpadku jen vyplývá, svoji zprávu nemá, ať je přepínač jakkoli.
Že mlčí i agent na stejném stroji, stojí v důvodu výpadku. `agent_offline`
přijde, až když je služba jedenáct minut zpátky a agent ne. Agent, který zmlkne,
když služba běží, se hlásí jako dřív, a stejně tak ten, který po jejím pádu
ještě hlásil. Když se takový agent zase ozve, řekne to `agent_online` i s tím,
jak dlouho mlčel. Server a router se vracejí svým `up`.

### Tiché hodiny

Není to endpoint, ale chování cronu a `agent_api.php`. V tichých hodinách odejde
jen to, co nepočká, zbytek do jejich konce drží `alert_queue`. Jsou stejné pro
všechny příjemce a kanály.

Nastavení (administrace → Notifikace):

| Klíč | Význam |
|---|---|
| `quiet_hours_enabled` | `1` je zapne, výchozí je vypnuto |
| `quiet_hours_from` | Hodina, kdy začínají, 0-23 podle hodin serveru, výchozí 22 |
| `quiet_hours_to` | Hodina, kdy končí, výchozí 7. Může být až další den |

Co čeká, je vyjmenované (`BK_ALERT_QUIET_STATUSES`): varování, konec varování
a plánovaná údržba. To je pomalá odezva, certifikát před koncem platnosti nebo
takový, který neprošel ověřením, CPU, RAM nebo disk nad limitem, varování
úložiště, pomalejší port WAN, plná tabulka spojení, mlčící DNS resolver,
ztracená veřejná adresa, restart serveru a server, kterému došla paměť. Všechno
ostatní jde hned, i stav, na který zatím nikdo nemyslel:

- výpadek a návrat, i veřejným odběratelům
- agent, který zmlkl, ztracené připojení nebo LTE záloha a jejich návrat
- disk, který selhává, router bez pravidel firewallu, spadlá služba serveru
  a stroj, který běží na baterii
- eskalace a oznámení o serveru zapnutém z panelu hostingu, o restartu služby
  a o kontrole vlastního API webu

Oznámení o končící doméně, o novém vydání a o nefunkčním kanálu se napíšou až po
konci tichých hodin. První dvě čekají na hodinu denní připomínky. Když padne do
tichých hodin, odejdou na jejich konci. Denní připomínka a přehledy mají svůj
vlastní čas.

Co čekalo, pošle cron v prvním běhu po jejich konci, až za upozorněními z toho
běhu. Je to jedna zpráva, i když je `alert_grouping` vypnuté: každé upozornění
má řádek s časem, monitorem a stavem, v SMS jsou jen názvy a počet. V protokolu
odchozích zpráv má `status` `quiet_hours`. Kdo má z nich slyšet jediné, dostane
ho, jako by nic nečekalo. Pustí je i vypnutí tichých hodin.

Co zrovna čeká, je v `held` u `action=notification_log`. Dvakrát stejná hodina
nebo hodnota, která hodinou není, znamená žádné tiché hodiny: `save_settings`
obojí odmítne s 400 a hodnota napevno v `config.php` nic nezadrží.

### Eskalace nepřevzatých výpadků

Není to endpoint, ale chování cronu. Upozornění na výpadek dosud odešlo jednou
a tím to skončilo. Když ho nikdo neviděl, výpadek běžel dál.

Nastavení (administrace → Notifikace):

| Klíč | Význam |
|---|---|
| `escalation_enabled` | `1` zapíná, výchozí vypnuto |
| `escalation_after_mins` | Lhůta na převzetí, výchozí 15 |
| `escalation_webhook_url` | Kanál pro eskalaci - záměrně jiný než běžná upozornění |

Eskaluje se incident, který **není vyřešený, nikdo ho nepřevzal** (`acknowledged_at`
je prázdné) a od vzniku uplynula lhůta. Každý incident nejvýš jednou - razítko
`escalated_at` brání opakování při každém běhu cronu.

Bez vyplněného kanálu se razítko **nedává**. Kdyby se dalo, incident by se
tvářil jako eskalovaný a po doplnění kanálu by se už neozval - tiché selhání
přesně tam, kde má pojistka fungovat.

Totéž platí, když kanál zprávu odmítne: razítko zapíše jen odpověď 2xx.
Odmítnutý nebo nedosažitelný webhook ho nechá prázdné, další běh cronu to
zkusí znovu a ostatní incidenty z toho běhu na něj počkají. Razítko bez 2xx
dostane jen jeden případ: celá zpráva odešla a odpověď nepřišla (vypršel
čas), takže ji webhook možná zveřejnil a opakování by ji mohlo posílat
v každém běhu znovu, a její řádek nese `unknown`. I ona běh ukončí: zaseknutý
webhook spotřebuje za běh jeden incident, který dostane razítko bez potvrzení
a znovu se nepošle, a všechny ostatní čekající incidenty počkají na další běh.
Každý pokus je řádek v protokolu odchozích zpráv (druh `escalation`, kanál
`escalation_webhook`, předmětem je název incidentu), takže mrtvý nebo
mlčící webhook ukáže `notification_health` a cron vypíše varování.

### Denní připomínka toho, co je pořád rozbité

Není to endpoint, ale chování cronu hned za blokem digestů. Výstraha odchází
jen při ZMĚNĚ stavu, takže monitor, který spadl ve středu, se po zbytek týdne
neozval - právě tak zůstal čtyřdenní výpadek neviditelný.

Nastavení (administrace → Notifikace):

| Klíč | Význam |
|---|---|
| `daily_reminder_enabled` | `1` zapíná, **výchozí zapnuto** |
| `daily_reminder_hour` | Od které hodiny smí odejít, 0-23, výchozí 8 |
| `last_daily_reminder_sent` | Stráž: datum posledního rozhodnutí, zapisuje cron |

Odchází nejvýš jednou denně, od nastavené hodiny, a **jen když je opravdu něco
rozbité**: monitory ve výpadku nebo varování (od nejdelšího, s uloženým
důvodem), zvlášť sekce tichého sběru dat pod službou, která běží (agenti, kteří
přestali hlásit, `bk_get_collection_issues`), nepřevzaté otevřené incidenty a
jeden řádek s posledním dokončeným během sběru - aby se mrtvý sběrač nemohl
schovat za krátkou zprávu. Server, jehož agent se odmlčel, a úloha, která se
neozvala včas, jsou ve výpadku, takže stojí mezi výpadky. Monitory v údržbě a
archivované se nepočítají, údržba naplánovaná na později zatím nic neschová.
E-mail a vlastní chat účtu říkají i to, co dělat na serveru, stejně jako výstraha.

Když není nic rozbité, **neodejde nic**: denní „vše v pořádku" naučí čtenáře
filtrovat odesílatele a s ním i první opravdovou zprávu. Rozhodnutí se přesto
zapíše - do protokolu odchozích zpráv jde řádek s `kind=daily_reminder`,
`channel=none` a `status=skipped`, takže „žádný e-mail nepřišel" jde odlišit od
„připomínka je rozbitá".

Razítko dne se zapisuje bez ohledu na to, jak to dopadlo, tedy i u přeskočení.
Na routeru běží cron každou minutu: bez razítka by zdravý stav zapsal řádek
každou minutu a odmítnutý kanál by se zkoušel do půlnoci a pohřbil své vlastní
selhání pod stovkami řádků.

---

## Endpointy, které dřív chyběly

Následující akce se z UI volaly, ale v `api.php` nebyly. Protože neznámá akce
vracela výchozí přehled služeb s kódem 200, tvářilo se každé takové volání
jako úspěch. **Dnes neznámá akce vrací 400** a hlídá to lint
(`run_api_action_lint.php`). Týž lint selže na akci, kterou z aplikace nic
nevolá, pokud neuvádí, proč zůstává (`audit_logs`). Z repozitáře nic
nevolalo `assign_preset` ani `dashboard_insights` a obě akce jsou pryč. Preset
se nastavuje přes `save_monitor` (`preset_id`) a postřehy přicházejí
v `action=findings`.

| Endpoint | Přístup | Popis |
|---|---|---|
| `action=save_annotation` | admin | Poznámka ke grafu (`monitor_id`, `metric_key`, `timestamp`, `note`) |
| `action=annotations&monitor_id=&metric=&hours=` | přiřazený monitor | Poznámky pro vykreslení. Anonym i monitor, ke kterému účet není přiřazený, dostanou prázdný seznam, ne 403 - graf bez poznámek není chyba |
| `action=delete_annotation` | admin, POST | Smaže poznámku podle `id`. Poznámka je tvrzení a chybné tvrzení u grafu musí jít vzít zpět |
| `action=forgot_password` | veřejné, POST | Odešle odkaz na obnovu hesla na adresu uloženou u účtu, nejvýš jednou za deset minut. Odpověď je stejná pro existující i neexistující e-mail |
| `action=setup` | veřejné, POST | Založí prvního administrátora. **Jen do prázdné tabulky uživatelů**, jinak 409. Jiná cesta k prvnímu účtu není: `schema.sql` žádný nezakládá, takže neexistuje ani výchozí heslo |
| `action=user_audit_log&limit=` | admin | Skutečný auditní protokol (kdo se přihlásil, kdo co změnil) |

> **Pozor na názvy:** `audit_logs` (s „s") vrací **výsledky kontrol** cronu,
> agentů a sond, ne uživatelské akce. Uživatelský protokol je `user_audit_log`. React dřív
> zobrazoval ten první pod nadpisem slibujícím přihlášení, takže filtry na
> bezpečnost a konfiguraci nemohly nikdy nic najít.

`action=session` nově vrací `installed` (existuje aspoň jeden uživatel) a
skutečný e-mail přihlášeného - dřív se vracelo natvrdo `admin@bloodkings.eu`
bez ohledu na to, kdo je přihlášený. `oauthProviders` vyjmenuje klíče
poskytovatelů OAuth, kteří mají nastavené client ID (`github`, `google`,
`discord`, `gitlab` a `[]` pro žádného), takže přihlašovací stránka kreslí jen
funkční tlačítka. Samotné client ID se nikdy neposílá. `pending2fa` je
`true`, dokud přihlášení čeká na kód 2FA (`action=login_2fa`). `privacy` je
`true`, když stránka o soukromí uvádí provozovatele a kontakt, takže má smysl
na ni odkázat. Když přihlášený účet nejde přečíst, odpověď je 503
`database_unavailable`, ne přihlášení s nejmenšími právy.

---

## Monitory

### `GET api.php?action=monitors`

**Přiřazené monitory, nebo veřejný pohled.** Seznam monitorů s posledním stavem,
odezvou a metrikami agenta, bez archivovaných, pokud si `archived=1` neřekne
právě o ně. Účet `user` dostane přiřazené monitory, administrátor
všechny. Nepřihlášený volající nebo kdokoli se `scope=public` dostane
veřejnou sadu (viz „Které monitory jsou veřejné") s `target`, `port`,
`hostname` a `agentLastSeen` nastavenými na `null` a jen s povolenými klíči
`details`.

Seznam pro administrátora nese navíc `isPublic` (platná odpověď: volba
vlastníka, nebo výchozí hodnota typu, když nikdy nezvolil), `logLinesEnabled`
(jestli router smí posílat své maskované řádky logu, viz `agent_api.php`),
`restartWan` (jestli se spadlá WAN routeru restartuje sama), `certCheck`
(jestli se u webu ověřuje certifikát) a
`heartbeatIntervalSecs` / `heartbeatGraceSecs` (interval a tolerance heartbeatu
v sekundách, `null`, když nejsou nastavené), aby formulář úprav uložil zpět to,
co je uložené.

Oba pohledy nesou vedle `monitors` ještě `collectionFresh`: jestli cron dokončil
běh v rámci `collection_max_age_secs` (pravidlo, podle kterého soudí
`public_status` i odznak). Při `false` jsou stavy v seznamu jen poslední známé,
takže veřejná stránka, i výběr `?page=`, místo „Všechny systémy jsou online“
řekne, že stav nelze ověřit.

Pohled aplikace (ne `scope=public`) nese vedle `monitors` ještě `sslAlertDays`:
hranici certifikátu, u které cron upozorňuje (`ssl_alert_days`, nejméně 1), aby
přehled označil certifikát podle stejného pravidla jako upozornění. Ze stejného
důvodu má každý monitor v něm `effectiveThresholds`, meze, podle kterých se
posuzuje jeho CPU, RAM a disk: `cpu`, `ram` a `hdd` v procentech, mez předvolby má
přednost před vlastní, `null` tam, kde ji nikdo nenastavil. Upozornění se pak řídí
hodnotami 90, 95 a 90. Když pole chybí, server je nedokázal přečíst.

Odezva pochází z `monitor_logs`, hodnoty CPU/RAM/HDD z `vps_metrics` - nejsou
to sloupce tabulky `monitors`. Chybějící hodnota je `null`. Stejně tak
`responseMs` starší než čtvrt hodiny (tři běhy cronu, když běhá méně často), ta
z doby před poslední změnou stavu a ta, kterou naměřila jen regionální sonda.
Uzly v `public_status` se řídí stejným pravidlem.

`cpu`, `ram` a `hdd` jsou `null` i tehdy, když jsou starší než
`agent_offline_timeout` (50 minut, dokud je hlídání vypnuté). `details` nesou
dál celé poslední hlášení a `reportOld` říká, že je starší než tahle hranice,
takže to, co je v něm, je poslední známý stav, a ne ten současný. `null` je tam,
kde ještě žádný agent nehlásil, a ve veřejném pohledu.

Dokud kontrola herního serveru selhává a potvrzuje ho jen agent na jeho stroji
(`api_fallback`), hráče nikdo nepočítá: počet je `null` a seznam jmen prázdný.
Minecraft s nastaveným RCON, od kterého nepřišlo TPS, řekne důvod v `tps_error`:
`connect`, `password` nebo `answer`.

`statusKey` je stav ve sdíleném slovníku (C-11, `bk_status_label()` a `lib/status.ts`
v SPA): `up`, `warning`, `down`, `maintenance`, `paused`, `unknown_new` (čeká
na data, neutrální: nikdy nehlásil, nebo je to úloha, jejíž signál se ztratil,
když monitoring sám nebyl dostupný) nebo `unknown_stale` (hlásil a zmlkl -
varování).

`assetId` je zařízení monitoru (`assets.id`), `null`, když žádné nemá - nikdy
vlastní id monitoru, které je z jiné řady. `unreachableTarget: true` pro
administrátora označí kontrolu, která nikdy neprojde, protože cíl je v privátní
síti nebo je to jen jméno stroje, a jiný monitor zařízení má agenta, kterému ji
`convert_to_agent_check` může předat.
`canStartServer: true` u běžného účtu označí monitory serveru, který smí zapnout
(`server_power_on`).

`isServer: true` má monitor zařízení, do kterého hlásí jeho agent, a ostatní
monitory toho zařízení běží na něm. Nesou ho v `server`: `id`, `name`, `type`,
`state`, `since` a `heardAt`, nebo `null`, když ho účet nesmí vidět. `state` je
stav stroje, ne jeho monitoru: `up` (agent hlásí, naposledy v `heardAt`),
`agent_silent` (agent nehlásí, ale něco na stroji odpovídá), `quiet`, `down`,
`new`, `maintenance` nebo `paused`.
`downWithServer: true` označí výpadek, který patří serveru. Seznam pak ukazuje
službu dole od chvíle, kdy je dole server, ale nic z toho se neukládá: žádný
incident ani zpráva a dostupnost zůstává podle vlastních kontrol služby.
`advice` říká, o co ve výpadku jde: `out` (dole je i server), `runs` (agent se
od té doby ozval, takže server běží a služba ne), `likely` (agent se neozval, ale
něco jiného na serveru odpovídá), `process` (samotný server, který běží bez
procesu, který na něm má být), `agent` (něco na serveru odpovídá, jen z něj
nehlásí agent, platí pro samotný server i pro službu na něm), `silent` (samotný
server, ze kterého se neozývá nic) nebo `unheard` (server se od té doby neozval,
takže se to neví). Věta k tomu je v `monitor_insights`.
Veřejný pohled nic z toho nemá.

### `POST api.php?action=save_monitor`

**Admin.** Vytvoří (`id: 0`) nebo upraví monitor. Tělo je JSON.

Typy: `web`, `port`, `vps`, `openwrt`, `minecraft`, `teamspeak`, `discord`,
`heartbeat`, `agent_service`. Typ `cpanel` skončil: čísla hostingu čte webový
monitor s `cpanel_stats_url` a jednorázová oprava dat na něj převedla každý
uložený monitor `cpanel`. Starší klient, který typ `cpanel` posílá dál,
dostane totéž - `web` s jeho hostitelem jako `target` a poslanou adresou jako
`cpanel_stats_url`. `target` bez hostitele je `400`. Stejně tak každý jiný typ,
pokud ho upravovaný monitor už nemá. `id`, které už neexistuje, je `404`.

Text delší než jeho sloupec je `400` a věta jmenuje jeho pole, tady i v každém
jiném formuláři aplikace.

Nové `name` dostanou i názvy incidentů toho monitoru, protože odtud ho má
stavová stránka i RSS. Název, který napsal člověk, zůstane.

Vybrané parametry:

| Parametr | Platí pro | Poznámka |
|---|---|---|
| `target` | vše kromě `vps`, `openwrt`, `heartbeat` | Povinný tam, kde platí. Adresa IPv6 smí být sama, nebo jako `[adresa]:port`. U `agent_service` je to název procesu a smí být prázdný, když je vyplněný `port`: stačí jedno z toho |
| `port` | `port`, `minecraft`, `teamspeak`, `agent_service` | 1-65535, jinak `400`. Prázdný = 80, 25565 nebo 10011. Port v cíli má u `port` a `minecraft` přednost. Jiné typy žádný nemají |
| `body_keyword` | `web` | Tělo odpovědi musí obsahovat tento řetězec, nejvýš 255 znaků. Bez něj je web ve výpadku |
| `body_forbidden` | `web` | Tělo odpovědi nesmí obsahovat tento řetězec, nejvýš 255 znaků. S ním je web ve výpadku, ať je na stránce cokoli dalšího. Prohledají se první 2 MB, nebo víc, dokud se nenajde `body_keyword`. Řetězec, který je částí `body_keyword`, je `400`, protože web by byl pořád ve výpadku. Vynechaný = beze změny, prázdný = žádný |
| `cpanel_stats_url` | `web` | `cpanel_stats.php` hostingu i s klíčem. Cron z něj vedle HTTP kontroly čte disk, paměť a další. Když přestane odpovídat, poslední hodnoty zůstanou v `details.cpanel_stats` po dobu `agent_offline_timeout` a pak je tam `null` |
| `teamspeak_voice_port` | `teamspeak` | Hlasový port, 1-65535. Cíl se uloží jako `host:hlasový_port` (port, který už v cíli je, se nahradí), a `port` zůstává ServerQuery port. Vynechaný nebo prázdný = cíl, jak přišel, a bez portu v něm kontrola počítá s 9987. Mimo rozsah = `400` |
| `heartbeat_interval` | `heartbeat` | **Sekundy.** Povinný, minimum 60 |
| `heartbeat_grace` | `heartbeat` | Sekundy, `null` = hlídá se přesně na interval |
| `latency_threshold_ms` | vše | `null` = upozornění na zpomalení vypnuté |
| `latency_threshold_mins` | vše | Minuty, výchozí 5. Zpomalení se ohlásí, když jsou nad limitem všechny kontroly z té doby, a jeho konec, když se do něj všechny vejdou. Kontroly musí být aspoň dvě, takže s cronem, který běží zřídka, je ta doba delší. Regionální sonda se nepočítá |
| `preset_id` | vše | `null` = monitor si drží vlastní nastavení metrik |
| `enabled_metrics` | vše | Pole klíčů, prázdné = doporučené výchozí. Klíče, které typ nemá, se vynechají |
| `allowed_actions` | `openwrt` | Platí jen s `remote_actions_enabled`. Když je vypnuté, seznam zůstane uložený |
| `is_public` | vše | Na veřejné stavové stránce: `true`/`false` (nebo `1`/`0`), `null` vrátí volbu výchozí hodnotě typu. Vynechaný = na stránce zůstane, nebo na ní dál není, i když se změní typ. Cokoli jiného je `400 {"error": "invalid_switch", "invalidKeys": ["is_public"]}` |
| `log_lines_enabled` | `openwrt` | Jestli router smí posílat své maskované řádky logu (výchozí zapnuto). Vynechaný = beze změny, ne-boolean = `400 invalid_switch` |
| `restart_wan` | `openwrt` | Jestli se spadlá WAN restartuje sama, když router jede po záloze (výchozí vypnuto, viz `pending_action`). Vypne se s `remote_actions_enabled`, a také když v `allowed_actions` není `restart_wan`. Zapnutí chce heslo z posledních deseti minut. Vynechaný = beze změny, ne-boolean = `400 invalid_switch` |
| `cert_check` | `web` | Jestli upozornit na certifikát, přes který prohlížeč nepustí (výchozí zapnuto, viz `check_stages`). Výpadek z toho nikdy není a konec platnosti se hlídá tak jako tak. Vynechaný = beze změny, ne-boolean = `400 invalid_switch` |

`asset_id` jmenuje existující zařízení. Id, které v `assets` nemá řádek, je
`400`. `null` nebo vynechané `asset_id` dá novému monitoru (`id: 0`) vlastní
zařízení. Upravovaný monitor s vynechaným `asset_id` na svém zařízení zůstane a
`null` ho od něj odpojí. Zařízení, které úprava nechá bez monitorů, se smaže,
stejně jako u `delete_monitor`. `agent_service` smí jen na zařízení, ze kterého
hlásí agent, jinak je to `400`. Poslední monitor zařízení propojeného s panelem
hostingu ho opustit nemůže (`409`), protože by s ním zmizelo i to propojení.
Přesun vypne automatický restart služby, protože byl povolený na serveru, ze
kterého odchází.

`maintenance` s `maintenance_start` a `maintenance_end` otevře okno údržby. Obojí
je okamžik i s pásmem, bez pásma je to čas serveru, a co se nedá přečíst, je
`400`. Stejně tak konec, který už minul, pokud není ten uložený. Bez začátku
platí od teď, bez konce trvá, dokud ho někdo neukončí.

Hesla (`sq_password`, `rcon_password`) se přepíší jen při zadání nové hodnoty -
prázdné pole uložené heslo nesmaže. Smaže ho `true` v `remove_sq_password` nebo
`remove_rcon_password`, a také změna na typ, který takové heslo nemá. Heartbeat
token se při editaci **nepřegeneruje**: úloha ho má zadrátovaný ve svém curl
příkazu.

### `POST api.php?action=delete_monitor`

**Admin.** Tělo `{"id": 12}`. Zařízení monitoru (jeho řádek v `assets`) zmizí
s ním, když k němu už nepatří žádný jiný monitor. Archivovaný se počítá.
Zařízení žije, dokud má monitory: aplikace jeho jméno nikde neukazuje, a tak ho
nemá čím přejmenovat ani smazat. S monitorem zmizí všechno, co se o něm změřilo,
i denní souhrny. Jeho incidenty a události zůstanou, otevřené incidenty se
uzavřou.

### `POST api.php?action=archive_monitor` / `unarchive_monitor`

**Administrátor.** Tělo `{"id": N}`. Archivace je pro monitor, který skončil
nadobro, třeba nahrazený router. Monitor i jeho historie zůstanou, ale vypadne ze
všeho živého: seznamy a souhrny ho vynechají, cron ho nekontroluje, žádné
upozornění neodejde, otevřené incidenty se uzavřou, čekající vzdálené akce
selžou, hlášení jeho agenta se odmítnou s 403 a `heartbeat.php` odpoví 410. Detail
podle id zůstává čitelný a `action=monitors&archived=1` vypíše archiv. Výpadek,
který archivace uzavřela, už na stavové stránce ani v RSS není, ledaže o něm někdo
něco napsal. Každý zápis
do archivovaného monitoru odpoví 409. Obnovení nastaví stav na `unknown` do příští
kontroly nebo hlášení. Mlčení agenta nebo úlohy se počítá od té chvíle, protože
do té doby se jejich hlášení odmítala, a čas v archivu dostupnost vynechá jako
čas, který nikdo neměřil. Obojí smaže všechny odpovědi držené
v cache (počty nálezů, postřehy, veřejné skóre zdraví, místa měření, přehled
SLA), takže žádná nedrží starou sadu monitorů až do vypršení. Obojí se zapíše do
auditu.

### `GET api.php?action=agent_install_info&monitor_id=`

**Administrátor.** Co potřebuje instalace agenta jednoho monitoru: `agentKey`,
`apiUrl` tohoto serveru a adresy ke stažení ve `files`. Klíč je přihlašovací
údaj, proto se každé čtení zapíše do auditu. Archivovaný monitor odpoví 409.

---

---

## Metriky a historie

| Endpoint | Přístup | Popis |
|---|---|---|
| `action=metric_series&monitor_id=&metric=&period=&lang=` | přiřazený monitor | Jedna metrika v čase. Metrika označená `step` (`net_errors`, `wan_errors`, `wan_drops`, `wan_ring_drops`, `wan_link_flaps`, `conntrack_drops` a hodinové čítače portu WAN `wan_rx_overrun`, `wan_rx_discard`, `wan_crc_errors`, `wan_mac_rx_errors`, `wan_refill_errors`, `wan_oversize`) už nese přírůstek mezi dvěma hlášeními: syrový bod je krok té minuty a devadesátidenní pohled je SOUČET dne (`avg_val * samples`), nikdy jeho průměr. Kumulativní `counter` série se kreslí jako přírůstky: reset (restart) a přírůstek přes mezeru delší než 2,5 intervalu hlášení nezanechá bod - přerušení, nikdy špičku. Její devadesátidenní pohled je součet těch přírůstků za den. Den uložený před verzí 0.1.6 má jen nejnižší a nejvyšší stav, takže den s restartem uprostřed chybí. `distinctValues` počítá různé hodnoty série, aby stránka poznala konstantní metriku od křivky. `lang=en` dá do `label` anglický název metriky (výchozí je čeština), popisek počítadla končí `(přírůstek)` / `(increase)` |
| `action=metric_series_batch&monitor_id=&period=&lang=` (volitelně `&columns=1`) | přiřazený monitor | Všechny grafy zařízení v jednom volání. Série nese `points`, seznam dvojic `[čas, hodnota]`. S `columns=1`, o které si říká aplikace, jdou časy jen jednou: `times` je společný seznam pro všechny metriky agenta a série nese `values`, ke každému času jednu hodnotu, `null` tam, kde žádnou nemá, nebo prázdný seznam, když ji v okně nikdo nezměřil. `response_time` má `times` vlastní. Čísla jsou stejná a odpověď má asi čtvrtinu velikosti. Série pro `hdd` a `ram` navíc nese `daysToFull` (počet dní do zaplnění), a to jen tam, kde je růst opravdu naměřený - chybějící klíč znamená bez predikce, nikdy nulu. Jen období do `30d`: `90d`, `180d` a `1y` odpoví `400 {"error": "period_unsupported"}` - dřív vracela posledních 24 hodin pod dlouhým popiskem. Počítadla (`fw_*`, `dns_*`, `tcp_retrans`, ...) chodí jako přírůstky stejně jako v `metric_series`, s `(přírůstek)` v popisku a `counter: true` - dřív to byly celoživotní součty. Každá série nese `previousAvg`: průměr stejně dlouhého okna o jednu periodu dřív (okno, které kreslí `metric_series&previous=1`, u počítadla průměr jeho přírůstků), takže dlaždice ukáže trend bez druhého dotazu. `null`, když tam jsou méně než 3 vzorky - trend z jednoho dvou čtení se nevymýšlí. `30d` ho většinou nemá, protože syrová měření se po 30 dnech mažou. Popisky se řídí `lang` jako u `metric_series` |
| `action=metric_detail&monitor_id=&metric=&days=&lang=` | přiřazený monitor | Kontext stránky detailu metriky. `metric.label` a popisky v `related` se řídí `lang` jako u `metric_series` |
| `action=metric_correlations&monitor_id=&metric=&period=&lang=` (volitelně `&all=1` pro všechny porovnávané metriky, ne jen nejsilnějších 8) | přiřazený monitor | Jak se ostatní metriky zařízení hýbaly spolu s touto (Pearson). Počítá se jen z metrik ve `vps_metrics`: sdílejí jeden řádek měření, takže se vzorky párují přesně místo průměrování do společných oken, které by obě řady vyhladilo a koeficient nadhodnotilo. `r` je `null`, nikdy `0`, když je nedefinovaný - neměnná řada (`reason: constant`) nebo málo překryvů (`few_samples`). Syrová měření se drží 30 dní, takže na delší období se odpovídá z posledních 30 a `cappedDays` to řekne (`null` = celé období). `samples` je počet měření té metriky. Každý řádek nese svou `family` (load 1/5/15, sloupce RAM, ..., a odpověď nese rodinu předmětu): s vlastní rodinou se předmět nesrovnává nikdy a bez `all=1` má každá jiná rodina v seznamu jen nejsilnějšího člena. `total` počítá všechna srovnání. Popisek předmětu i každého řádku se řídí `lang` jako u `metric_series` |
| `action=metric_heatmap&monitor_id=&metric=&days=&lang=` | přiřazený monitor | Mřížka hodina × den (jedno pole = průměr hodiny, u počítadel součet přírůstků za hodinu, restart nepřidá nic). Strop je 30 dní - syrová měření se po nich mažou, takže delší okno by tiše odpovědělo kratším. Hodina bez měření je `null`, nikdy `0`. `firstSampleDay` je první den se vzorkem (`null` = v okně žádný) - stránka tam svou mřížku začne, místo aby prázdné řádky kreslila jako ticho, a samotná mřížka zůstává hustá přes `requestedDays`. `label` se řídí `lang` jako u `metric_series` |
| `action=link_traffic&monitor_id=&days=` | přiřazený monitor | Provoz routeru podle role linky: primární (`wan_l3_device`) vs. LTE záloha (`lte_device`) za dnes / 7 / 30 dní z denních součtů per rozhraní, plus období výpadku primární linky (`wan_down_periods`, `wan_down_seconds`, `wan_down_now`) spárovaná z událostí `wan_lost`/`wan_restored` - jestli v té době provoz opravdu šel po záloze, říkají bajty na záložním zařízení, ne tato období (otevřené období běží do teď, a výpadek, který začal před oknem a dosud neskončil, se dohledá zvlášť a započítá od začátku okna, jinak by router běžící na záloze celé týdny hlásil „nikdy"). Role bere jen z toho, co agent hlásí - bez `wan_l3_device` (agent < 0.1.3) je primární strana `null`, ne odhad podle jména |
| `action=process_history&monitor_id=&kind=&at=&radius=` | přiřazený monitor | Které procesy běžely kolem daného okamžiku |
| `action=router_recommendations&monitor_id=` | přiřazený monitor | Co na tomhle routeru právě teď najde týdenní stroj doporučení, jen pro čtení (GET nikdy nezapíše řádek stavu). Viz „Zdraví routeru" níž |
| `action=storage_history&monitor_id=&days=` | přiřazený monitor | Denní historie jednotlivých disků (teplota, čítače chyb, zápisy hostitele, opotřebení). `days` se ořízne na 1-400, a den, který nikdo nezměřil, je `null`, nikdy `0`. Viz „Zdraví routeru" níž |
| `action=wan_bottleneck&monitor_id=` | přiřazený monitor | Co omezuje internetovou linku routeru, zvlášť pro každý směr, z jeho posledních měření rychlosti. Viz „Zdraví routeru" níž |
| `action=speedtest_history&monitor_id=&limit=` | přiřazený monitor | Měření rychlosti routeru (nejnovější první, `limit` 1-200) a průměry za 7 / 30 / 365 dní, rozdělené podle linky, po které test běžel. Viz „Zdraví routeru" níž |
| `action=daily_uptime&days=` (nebo `&month=2026-11`) | veřejný stav / přiřazené | Denní dostupnost v čase (viz „Dostupnost se měří v čase" níž): dnešek živě, uzavřené dny z `uptime_daily`. `month` dá dny jednoho kalendářního měsíce, stejně jako u `action=sla_report`, a jen přihlášenému (jinak 401). Den, kdy agent mlčel, je `down` a jeho `detail` říká, jak dlouho. Každý den nese své pokrytí (C-7): `status` je `up`, `warning`, `down`, `maintenance`, `partial` (nic horšího, ale změřeno méně než 90 % času dne) nebo `nodata` (nic nezměřeno) - nikdy `paused`. `warning` se počítá jako dostupnost: `uptimePct` je (up + warning) / změřeno a vedle něj `degradedMin`. Dál tam jsou `downMin`, `maintenanceMin`, `measuredSecs` a `expectedSecs` (čas, po který monitor ten den existoval, dnes do teď) a `coveragePct` (`null` u dne dopočítaného z počtů kontrol, jehož čas nikdo nezná). `day` je datum jako `Y-m-d`. `avgMs` a počty kontrol uzavřeného dne jdou také z `uptime_daily`, která přežije 30denní mazání logů, takže `days=90` drží křivku odezvy i větu o kontrolách i u dnů 31-90. Surové logy se čtou jen pro dnešek a dny, kam souhrn ještě nedošel |
| `action=uptime_windows[&monitor_id=]` | veřejný stav / přiřazené | Dostupnost monitorů za 24 h / 7 d / 30 d / 90 d v čase: `d1` je posledních 24 hodin, ostatní jsou kalendářní dny včetně dneška. Nezměřené okno je `null`, nikdy 100. Každý řádek nese `since`, první den s daty v 90denním okně, a odpověď nese `windowStart` (`d7`, `d30`, `d90`: první den každého okna). Obojí je místní `Y-m-d` serveru, takže „90 dní" nad šesti týdny historie řekne, odkud jeho data jsou. Archivované monitory v seznamu nejsou. S `monitor_id` (přiřazený monitor, bez přihlášení 401) je v odpovědi jen ten jeden, i archivovaný, změřený do dne, kdy šel do archivu |
| `action=check_stages&monitor_id=` | přiřazený monitor | Rozpad kontroly (DNS/TCP/TLS/HTTP, ServerQuery) z poslední kontroly, která ho má, provedené v `checkedAt`. U webu končí tím, co selhalo, další části chybí, a webu zadanému adresou IP chybí i `dns`. `tls.state` říká, jestli certifikát projde: `ok`, `off`, když se na to nikdo neptá (`cert_check`), `null`, když se to nepodařilo zjistit, nebo co je na něm špatně: `name` (vystavený na jiné jméno), `expired`, `not_yet`, `self_signed`, `unknown_ca`, `issuer` (vydavatele se nepodařilo ověřit, nejčastěji chybí mezilehlý certifikát) a `other`. `tls.host` je server, který ho má, a může to být i ten, který jen přesměruje. První čtyři pošlou zprávu po dvou kontrolách v řadě, poslední tři závisí na seznamu autorit hostingu a jsou jen mezi zjištěními. `body` tam je, když se hledá nějaký text: `keyword_found` říká, jestli je na stránce `body_keyword`, a `forbidden_found`, jestli je tam `body_forbidden`. Čtení u nežádoucího textu končí, takže `keyword_found` chybí, když očekávaný text nepřišel dřív |
| `action=regions&days=` (volitelně `&monitor_id=`) | veřejný stav / přiřazené | Dostupnost a odezva podle místa měření (`checked_from`). `avgResponseMs` je průměr kontrol, které dostaly odpověď, neúspěšná ze vzdáleného místa posílá dobu, kterou čekala. `monitor_id` dá místa jednoho monitoru, a to jen přihlášenému, který na něj vidí (401, 404), a odpověď ho uvede v `monitorId`. Každé místo nese `country`, kód ISO 3166-1 alpha-2 přečtený z popisku (starý popisek Cloudflaru se nejdřív opraví), `null`, když popisek zemi neuvádí - veřejná stránka podle něj kreslí vlastní vlajku, nikdy odhadnutou. Veřejná projekce drží `location`, `country` a `successRate` a má `lastSeenIso`, kdy odtud přišla poslední kontrola |
| `action=health` | veřejný stav / přiřazené | Skóre zdraví 0-100 sítě (`network` s pojmenovanými srážkami `deductions`) a v aplikaci i každého monitoru, který uživatel smí vidět (`assets`: `monitorId` a celé skóre monitoru se `components` a `deductions`), viz „Skóre zdraví“ níž. Veřejný pohled vrací jen skóre veřejné sady na úrovni sítě, bez hardwarových složek a bez skóre po monitorech |
| `action=public_status` | veřejný stav / přiřazené | Souhrn pro veřejnou stránku: `status` je celkový verdikt (viz „Jeden celkový verdikt"), s `totalMonitors`, `downMonitors`, `warningMonitors`, `unknownMonitors`, `unmeasuredMonitors`, `maintenanceMonitors` a průměrnou dostupností. `lastUpdated` je nejnovější skutečná kontrola, `null`, když se nic neměřilo. `nodes` jsou jen monitory agentů a hostitelů (`online`, `warning`, `offline`, `maintenance`, `unknown`). `latencyMs` je nejnovější odezva uzlu naměřená od jeho poslední změny stavu (včetně kontroly, která změnu provedla, a uzel bez zaznamenané změny omezený není), a jen dokud je `online` nebo `warning`. Jinak, nebo když od změny nic naměřeno nebylo, je `null`. V aplikaci dostane účet `user` součty jen za přiřazené monitory |
| `action=badge[&monitor_id=][&type=uptime][&lang=en]` | veřejné | Vložitelný SVG odznak (cache 60 s): živý stav, s `type=uptime` 30denní dostupnost. Bez `lang=en` (`99.98 %`) je česky (`99,98 %`). Bez `monitor_id` tiskne celkový verdikt veřejné sady. Neznámý monitor, nebo monitor mimo veřejnou stránku pro volajícího, který ho nesmí vidět, je 404 |
| `action=websites_overview` | přiřazený monitor | Weby s certifikáty a dostupností v okně (`sla7` / `sla30` / `sla365` v čase, kalendářní dny včetně dneška, `null` = nic nenaměřeno). `sslAlertDays` je hranice, u které cron upozorňuje (`ssl_alert_days`). Webový monitor navíc nese `httpStatusCode`, kód HTTP, který zaznamenala poslední kontrola cronu (řádek vzdálené sondy žádný nemá, čte se čerstvě, ne z cache, a `null` = ta kontrola žádný nezaznamenala), a `httpCheckedAt` |
| `action=monitor_insights&monitor_id=` | přiřazený monitor | Odvozená pozorování k jednomu monitoru. `status` je stav monitoru ve sdíleném slovníku (`key`, `label`, `tone`, `icon`) a věta shrnutí je formulovaná podle stavu - údržba, pozastavení ani čekání na data už nejsou „aktuálně nedostupný“. `statusSentence` je totéž shrnutí bez hlavní starosti a bez „vše v pořádku“ (jen stav a věta o zátěži): stránka zařízení vypisuje zjištění hned pod ním. `advice` je věta, která říká, co s výpadkem, podle toho, co se ví o serveru, na kterém monitor běží, nebo `null` (viz `advice` u `action=monitors`). `health` je skóre zdraví monitoru s rozpadem (viz „Skóre zdraví“ níž, `null` = nešlo spočítat, `score` `null` = málo dat). Věta shrnutí TeamSpeaku cituje `health.score`. Staré `healthScore` je vlastní skóre oblastí TeamSpeaku a zůstává jen kvůli starším klientům. `timeline` jsou události a změny stavu za posledních 30 dní od nejnovější: `type`, `description`, `at` (hodiny serveru), `atIso` (tentýž okamžik i s posunem od UTC) a `relative`. Archivovaný monitor se nekontroluje, takže shrnutí říká jen to, `tips`, `insights` a `advice` jsou prázdné a `health` je `paused`. `timeline` zůstává |
| `action=findings&monitor_id=&limit=&offset=&lang=` (nebo `&summary=1`) | přiřazený monitor | Jeden seznam zjištění (C-12): důvody k pozornosti (výpadek, varování, mlčící agent, privátní cíl, certifikát, metrika nad limitem, nový agent, čekající aktualizace systému nebo restart, propojení s hostingem, na které se automatické zapnutí nemůže spolehnout, doména, které končí registrace), tipy, postřehy a doporučení pro router v jednom seznamu. Tip, který opakuje důvod k pozornosti téhož monitoru (tip o CPU/RAM/disku vedle jeho metriky, tip o certifikátu), se vynechá. Meze těch tipů jsou stejné jako u upozornění: od meze výš je to kritické, od patnácti bodů pod ní varování. CPU se neposuzuje v minutě, kdy si router měří linku. Monitor, který je pozastavený nebo má okno údržby, v seznamu celé flotily ani v `monitorsChecked` není, a s jeho `monitor_id` se jeho zjištění ukážou. Každé zjištění: `key`, `source` (`status`, `certificate`, `domain`, `check`, `metric`, `tip`, `agent`, `update`, `insight`, `router`), `kind`, `severity` (`critical`, `warning`, `info`), `monitorId` / `monitorName` / `monitorType`, `title`, `detail`, `action`, `since` a u doporučení pro router celá položka v `rec`. U zjištění o stavu je `detail` zpráva nejnovější kontroly, která monitor v jeho současném stavu našla od chvíle, kdy do něj vstoupil (`last_status_change`, o 120 s dřív kvůli řádku, který stav nastavil, null, když taková není), ne novějšího řádku s jiným stavem, dřívějšího období téhož stavu ani řádku vzdálené sondy (`monitor_logs.source = 'probe'`). Jeho `action` je věta `advice` z `monitor_insights`. Seřazené od kritických. Stránkované přes `limit` (1-500, výchozí 50) a `offset`. Vedle seznamu: `total`, `counts` podle závažnosti, `devices` (po zařízeních: `worst` a počty, přes celý seznam), `monitorsChecked`, `muted` (položky routeru, které vlastník ztlumil), `canMute`. `monitor_id` = jedno zařízení. Zdroj, který selhal, jmenuje `sourceErrors` - seznam pak není úplný, ne čistý. Položka v něm nese `source`, `monitorId` a `error`, jeden z kódů `attention_unavailable`, `tips_unavailable`, `insights_unavailable` a `router_recommendations_unavailable`. `summary=1` vrátí jen `total`, `counts`, `devicesWithFindings`, `monitorsChecked`, `sourceErrors` a `generatedAt`, pro zvonek nebo odznak, který se ptá opakovaně. Počty celé flotily se drží minutu pro každý rozsah uživatele (`cachedAt`, když přišly odtud) a smaže je ztlumení nebo archivace. Plný seznam je vždy čerstvý. Obě odpovědi nesou `collectionFresh` jako `action=monitors`, zjištěné teď i vedle uložených počtů. Při `false` prázdný výsledek znamená, že se nikdo nedívá |
| `action=ui_config` | veřejné | Nastavení vzhledu pro frontend (logo, názvy, akcentová barva jako `#rrggbb` nebo null) a `privacy` pro stránku `/app/privacy`: `operator`, `contact`, `policyUrl` (nebo null) a `keeps`, tedy lhůty, podle kterých cron maže osobní údaje. `privacy` je null, dokud je prázdný provozovatel nebo kontakt |
| `action=alerts_read_state` | přihlášený | Meze přečtených upozornění (`readUpToId`) |
| `action=convert_to_agent_check` | admin | Předá monitor kontrolovaný z hostingu (`id`) agentovi jeho zařízení: typ se změní na `agent_service` a cíl na jméno procesu (`process`). Historie zůstane a stejně tak místo na veřejné stavové stránce. 400, když žádný jiný monitor zařízení agenta nemá |

**Poznámka k dlouhodobým datům:** syrové logy se po 30 dnech mažou. Roční SLA
se proto počítá z denní agregace `uptime_daily`, ne z logů. Odpovědi vždy
uvádějí, za jaké období hodnota skutečně je - nikdy nevydávají třicetidenní
okno za rok: `uptime_windows` a `sla_report` říkají, kde okno začíná
(`windowStart`) a kde začínají jeho data (`since`).

### Jeden celkový verdikt

`public_status` (`status`), odznak flotily (`badge`), nadpis staré stránky
`/status/` a přes API i veřejná stránka a marketingový web tisknou jeden
verdikt nad stejnou sadou monitorů (`bk_overall_verdict()`):

| Verdikt | Kdy |
|---|---|
| `down` | některý monitor je nedostupný |
| `degraded` | některý je `warning`, nebo ve stavu, který nikdo nezná, přestože už dřív kontrolou prošel |
| `unknown` | žádný monitor, jen monitory, které ještě kontrolou neprošly, nebo sběr neběžel v rámci `collection_max_age_secs` (výchozí 15 minut) - uložené stavy pak nejsou ničím aktuálním měřením |
| `maintenance` | některý je v údržbě |
| `healthy` | všechno ostatní: vše běží a je čerstvě zkontrolované |

Dřív to bylo „healthy, pokud nic není dole", takže zhoršený monitor, neznámý
monitor i zastavený sběr se četly jako „vše v pořádku". Monitor, který ještě
nemá první kontrolu, úloha, která čeká na svůj signál („čeká na data"), a monitor
typu, který nikdo nekontroluje, se počítají do `unmeasuredMonitors`, ale verdikt
nezhorší. Nezhorší ho ani agent, který mlčí vedle služby, na kterou cron dosáhne
zvenku.

### Když monitoring sám nebyl dostupný

Ticho se měří časem, po který monitoring poslouchal. Když neběží jeho vlastní
hosting, nebo cron běží, ale web není zvenku vidět, nemůže se ozvat nikdo a
výpadek serveru, routeru ani úlohy to není. Cron si takový čas poznamená na
začátku svého běhu (nastavení `collection_rhythm`, `bk_rhythm()`):

- mezera mezi dvěma běhy delší než 150 sekund a než dvojnásobek té obvyklé, bez
  částí, ve kterých se někdo dostal (agent, regionální sonda nebo úloha). Když
  se to stalo uprostřed mezery do dvanácti minut, opozdil se jen cron a nic se
  nepoznamená,
- čas od poslední samokontroly, která prošla, když samokontrola selhává a od té
  doby se nedostal žádný agent ani úloha.

Do ticha agenta se nepočítá (`agent_offline_timeout`, kontroly, které dělá
agent, panel hostingu) a v dostupnosti je neměřený. Úloha, která se v tom čase
měla ozvat, je `unknown`, dokud nemá přijít její další signál, a `down` až když
nepřijde ani ten.

Úlohu omluví jen pauza blízko její chvíle, ne dál, než jak dlouho sama trvala,
nebo do pěti minut. A mrtvá úloha se neomlouvá donekonečna: monitoring čeká,
dokud marně neposlouchal dva a půl jejího intervalu, a nejvýš sedm zmeškaných
signálů. Na hostingu, který stojí každou noc zrovna v čase denní zálohy, je
mrtvá záloha `down` po třetím zmeškaném signálu, jinak hned po prvním.

Úlohy s intervalem od dvou hodin se po konci letního času smějí ozvat o hodinu
později, protože cron na jejich stroji se řídí hodinami na zdi.

### Dostupnost se měří v čase

Dostupnost bývala „řádky up / všechny řádky". Mlčící agent dostane od cronu
jeden řádek `down` a pak nic, takže třídenní výpadek byl jeden řádek z tisíců
a pořád ukazoval ~99,99 %. Každé číslo dostupnosti (`uptime_windows`,
`daily_uptime`, `websites_overview`, `sla_report`, `public_status`, odznak
i e-mailový přehled) se teď počítá v čase:

- každý řádek kontroly platí do dalšího řádku, nejvýš 2,5 intervalu kontroly
  (interval se čte z vlastních řádků monitoru, 60-1800 s),
- čas, který žádný řádek nekryje, je u agenta (`vps`, `openwrt`), který už
  dřív hlásil, **výpadek** - mlčení je ten výpadek - a u aktivní kontroly
  **neměřeno**, protože to znamená, že neběžel cron, stejně jako po dobu, kdy
  monitoring sám nebyl dostupný (a 2,5 intervalu po ní, než přijde další hlášení),
- `maintenance` a neměřený čas (i řádky `unknown` služby na agentovi, jehož
  agent zmlkl) stojí mimo zlomek, `warning` se počítá jako dostupnost -
  služba odpověděla, jen pomalu - a jeho čas se vykazuje zvlášť
  (`degradedMin`, `secs_warning`),
- okno bez jediné naměřené sekundy je `null`, nikdy 100.

Uzavřené dny jdou z `uptime_daily`, kterou cron každých deset minut
přepočítá v čase (`secs_up`, `secs_down`, `secs_warning`, `secs_silent`,
`secs_maintenance`, `secs_unmeasured`). Dnešek se počítá živě. Den z doby
před časovým souhrnem (jeho logy už jsou smazané) zná jen počty kontrol a čte
se jako celý naměřený den rozdělený podle nich.

### Skóre zdraví

`action=health` (síť a každý monitor) a `monitor_insights.health` (jeden
monitor) hodnotí zdraví 0-100 jedním zdokumentovaným vzorcem (`bk_health_score()`, `formulaVersion` 1), jen
z naměřených hodnot. Každá složka dostane 0-100 bodů podle vlastní křivky, nebo
je `null`, když ji nic nezměřilo. Skóre je vážený průměr změřených složek:
neměřená vypadne a váhy se přepočtou, nikdy se nepočítá jako plný počet. Málo
dat - neměřená dostupnost, nebo méně než 3 změřené složky (dostupnost a dvě
další) - je `score: null` (aplikace ukáže „—“), nikdy vymyšlené číslo.

| Složka (`key`) | Váha | Body |
|---|---|---|
| `availability` | 30 | Dostupnost za posledních 7 dní v čase (včetně dneška). Každých 0,1 % pod 100 % ubere 2 body (99,9 % = 98, 99 % = 80, 95 % a méně = 0) |
| `latency` | 10 | Průměrná odezva za poslední hodinu (aspoň 2 měření). Agent (`vps`, `openwrt`) měří latenci WAN: 100 do 30 ms, 0 od 300 ms. Kontrola z hostingu: 100 do 300 ms, 0 od 3 s. Ztrátu paketů na WAN agent 0.1.10 neměří, proto ve vzorci není. Přibude s novou `formulaVersion`, až ji agent začne hlásit |
| `alerts` | 15 | Otevřené problémy monitoru: 100 minus 50 za každý kritický a 20 za každé varování, nejméně 0. Jsou to důvody k pozornosti z kanálu zjištění (výpadek, zhoršení, mlčící agent, certifikát, nedosažitelný cíl), otevřený incident monitoru, který zrovna nepadá (jedno varování, ať je incidentů kolik chce), a v aplikaci i vlastní ustálené verdikty routeru: primární WAN bez internetu, nefunkční místní DNS resolver a vypnutý firewall (kritické), nefunkční LTE záloha, WAN linka pod obvyklou rychlostí a plná tabulka spojení (varování). V aplikaci se počítá i to, na co hlášení serveru upozornilo a co pořád trvá: jednou kriticky spadlé služby z `RESTART_SERVICES`, jednou kriticky disky, které se přepnuly jen pro čtení, a jedním varováním ostatní služby, které selhaly, ať je v každé z těch tří skupin jmen kolik chce. `null`, dokud se monitor neozval |
| `freshness` | 10 | Stáří posledního hlášení nebo kontroly proti očekávanému intervalu (60 s u agenta OpenWrt, 300 s u agenta VPS/Windows/Docker i u kontroly, u heartbeatu jeho vlastní interval): 100 do 3 intervalů, 50 do 10, pak 0 |
| `cpu_ram` | 15 | Horší z využití CPU a RAM proti limitům monitoru (bez nastavených limitů zdokumentované výchozí 90/95 %): 100 do 20 bodů pod limitem, 0 na limitu |
| `disk` | 10 | Zaplnění disku stejně (výchozí limit 90 %), a disk, jehož SMART selhal, je 0 |
| `temperature` | 10 | Horší z CPU (100 do 65 °C - tam varuje znalostní tip -, 0 od 90 °C) a disku nejblíž limitu své třídy L (60 °C rotační, 70 °C SSD, 80 °C NVMe, stejně jako upozornění na disk): 100 do L - 10, 0 na L a 0 i u disku, který sám hlásí teplotu mimo své meze |

Hardwarová čtení (`cpu_ram`, `disk`, `temperature`), verdikty routeru a spadlé
služby a disky z hlášení staršího než 10 intervalů vypadnou, protože popisují
stroj, jaký byl. `freshness` bere to novější z hlášení a kontroly: TeamSpeak nebo
Minecraft, na který cron pořád dosáhne, o body nepřijde, i když jeho agent mlčí.
Vypadne i teplota disku přečtená před víc než dnem, protože uspaný disk si nese
poslední čtení.
Každý monitor se hodnotí z vlastních měření: web na stejném stroji jako agent
si od agenta nepůjčí CPU/RAM (tipy na stránce zařízení ano), protože server
má vlastní skóre.

`grade` je `good` od 90, `fair` od 70, `poor` pod tím (`null` bez skóre).
Každá složka nese `points`, `weight`, `label` (v jazyce požadavku), `value` a
`unit` (co se naměřilo) a `deduction` (kolik ubrala ze skóre). `measuredWeight`
a `measuredComponents` říkají, kolik ze vzorce se změřilo. Pozastavený monitor
skóre nemá a nese `paused: true`.

`deductions` jmenuje, co body stálo, od největší srážky: `component`, `kind`
(stálý klíč, např. `cpu_temp_high`, `availability_low`, `stale`, `status_down`,
`incident_open`, `wan_lost`), `label` (slova v jazyce požadavku s hodnotou a
místem, odkud křivka začne ubírat, např. „Teplota CPU 71 °C, nad 65 °C“),
`points` (kolik stála z výsledného skóre, na jedno desetinné místo), `value`,
`limit` a `unit`. Složka, která bere horší ze dvou čtení, jmenuje jen to, které
rozhodlo, a upozornění si ztrátu své složky dělí podle své ceny, takže tři
kritická nikdy nestojí víc, než složka váží. Srážky dávají dohromady 100 minus
nezaokrouhlené skóre. Srážka pod 0,1 bodu se vynechá.

Skóre sítě je prostý průměr skóre jejích monitorů (každý monitor jednou,
pozastavené monitory do sítě nepatří: `assetsScored` z `assetsTotal`). Je
`null`, když skóre nemá žádný monitor, nebo když ho má méně než polovina -
číslo by pak popisovalo změřenou menšinu. Každá složka sítě je průměr bodů
monitorů, které ji změřily (`assets`), a `deductions` sítě je pět největších
srážek celé flotily, každá s `monitorId` a `monitorName` a za srážku svého
monitoru dělenou `assetsScored`.

Aplikace (`assets`) vrací každý monitor, který uživatel smí vidět, s celým
objektem monitoru. Veřejný pohled (`scope=public` nebo bez přihlášení) vrací
jen `network`, `formulaVersion` a `generatedAt`: skóre veřejné sady na úrovni
sítě, bez hardwarových složek a bez verdiktů routeru, a žádné skóre po
monitorech - veřejné karty už ukazují dostupnost a odezvu každé služby a druhé
číslo na monitor, jiné než v aplikaci, by jen mátlo. Jeho srážky jmenují jen
veřejné monitory, stejně jako veřejné karty. Ukazujte ho jako skóre veřejných
služeb, ne jako zdraví celé sítě. Veřejná odpověď se drží minutu a slova
dostane až při odeslání, v jazyce návštěvníka.

„Infrastructure score“ týdenního souhrnu (`bk_infra_score()`) je jiné číslo:
souhrn období porovnaný s předchozím obdobím, ne toto skóre zdraví. Server,
který spadl před hodinou, s ním skoro nepohne, takže týdenní i měsíční souhrn
začíná tím, co je špatně v době jeho sestavení, ať je skóre jakékoli.

Čísla souhrnu jsou za celé dny: za minulý týden od pondělí do neděle nebo za
minulý kalendářní měsíc, ať se sestaví kterýkoli den. Dokud v jejich konci ještě
žádný monitor nebyl, jsou za běžící týden nebo měsíc. Výpadky jsou z incidentů
a zbytek z `uptime_daily`, takže i měsíc o 31 dnech je celý. Místa měření znají
jen kontroly a ty se drží 30 dní, takže tabulka míst říká, od kdy je.

### Období v `period`

| Hodnota | Okno | Zdroj |
|---|---|---|
| `15m`, `1h`, `6h`, `12h`, `24h` | 15 min až den | `vps_metrics` / `monitor_logs` |
| `7d`, `30d` | týden, měsíc | totéž |
| `90d`, `180d`, `1y` | čtvrtletí až rok | `metrics_daily` (denní průměr), `response_time` z `uptime_daily.avg_response_ms` |

Neznámá hodnota spadne na den. `response_time` na `90d` / `1y` na ten den
dřív spadlo taky, takže „1 rok" kreslil posledních 24 hodin. Teď čte průměrnou
odezvu dne z `uptime_daily`, jehož `dailyRange` nenese minimum ani maximum
(`null` - souhrn je neukládá). Historie kratší než okno prostě začne později:
první bod je první den s daty. U dlouhých období odpověď nese
`resolution: "daily"` - bod je průměr dne, ne jednotlivé měření, a klient to
musí přiznat, jinak by uživatel z grafu četl přesnost, kterou data nemají.

> Do 12. 8. 2026 se okno počítalo v hodinách a dvě období vycházela špatně:
> `15m` vracelo hodinu a `6h` vracelo 24 hodin. Popisek v UI tedy tvrdil něco
> jiného, než graf ukazoval. Hlídá to teď `run_tests.php` (jednotkově) i
> `run_api_tests.php` (nad skutečnou databází).

### `action=metric_detail`

Kontext pro stránku detailu metriky - co metrika znamená, jaké má monitor
prahy, které příbuzné metriky vůbec hlásí a co se v okolí dělo:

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
  "metric": { "key": "cpu", "label": "Využití CPU", "unit": "%", "counter": false, "step": false },
  "thresholds": { "warning": 75, "critical": 90 },
  "thresholdsDerived": { "warning": true, "critical": false },
  "related": [{ "key": "ram", "label": "Využití paměti", "unit": "%", "latest": 41.2 }],
  "events": [{ "t": 1755000000000, "type": "status_changed_down", "label": "HTTP 500" }],
  "wanDown": []
}
```

`days` říká, jak daleko zpět sahají `events` a `wanDown`, 1 až 365, bez něj 30.
Kontroly se po 30 dnech mažou, takže starší výpadek je z jeho incidentu.
`label` události je to, co se s ní zapsalo, a když nic, tak její `type`.
`wanDown` je vyplněné u `net` a `net_lte` routeru: doby bez primární linky jako
`{ "from": …, "to": … }` v milisekundách, `to` je `null`, dokud výpadek trvá.

Statistiky (aktuální, průměr, špička) se **záměrně neposílají** - klient je
počítá z týchž bodů, které kreslí, takže po přepnutí období nemůžou popisovat
jiné okno než graf. `thresholds.critical: null` znamená, že práh nastavený
není a pásmo se v grafu nekreslí. `related` obsahuje jen metriky, které
monitor v posledním měření skutečně hlásil, aby proklik nevedl do prázdna.
U čítače je `latest` jeho poslední přírůstek, jak ho kreslí graf, ne součet od
startu, `null`, když přírůstek není známý.

### `action=process_history`

Odpovídá na otázku, kterou graf nezodpoví: v 19:40 vyskočilo CPU na 90 %, ale
čím?

| Parametr | Význam |
|---|---|
| `monitor_id` | Povinný |
| `kind` | `cpu` (výchozí) nebo `ram` - který žebříček číst |
| `at` | Střed okna v unixových sekundách. Povinný |
| `radius` | Poloměr v minutách, výchozí 10, maximum 180 |

```json
{
  "samples": [{ "at": "2026-08-14 19:40:02", "name": "hostapd", "pid": 1234, "cpuPct": 87.5, "ramMb": 12.5 }],
  "from": "2026-08-14 19:30:02",
  "to": "2026-08-14 19:50:02",
  "enabled": true,
  "pruned": false
}
```

Prázdné pole `samples` má tři různé příčiny a klient je musí rozlišit:
`enabled: false` znamená vypnutý sběr, `pruned: true` znamená prořezané okno,
do kterého žádná špička nespadla, a jinak pro tu chvíli prostě vzorky nejsou.
Slít to do „žádná data" by způsobilo, že vypnutá funkce vypadá jako klidný
stroj.

Retence je nastavitelná (`process_history_days`, volitelně
`process_history_peak_after_days` s `process_history_peak_pct`), protože tahle
tabulka roste ze všech nejrychleji: deset řádků na monitor a minutu. Změřeno:
1 728 000 řádků zabírá 253 MB a tenhle dotaz trvá 0,089 ms, protože ho krycí
index zúží na 60 řádků. Žádná stránka do té tabulky při načtení nesahá.

---

### Zdraví routeru: úložiště, profil Wi-Fi a týdenní doporučení

Tři endpointy jen pro čtení sdílejí jeden stroj. Počítá přes **sedm celých dní**
před dneškem a týdenní pravidlo vyhodnotí, až když jsou k dispozici aspoň
**čtyři dny s daty** (360 vzorků na den). Router s kratší historií dostane
`applicable: false` a řekne proč, místo aby hlásil „nic jsme nenašli".
Nezměřená hodnota je všude níž `null`, nikdy nula.

`action=router_recommendations&monitor_id=` odpovídá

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
    "title": "Disk běží teplý",
    "measured": "za poslední týden průměrně 67 °C (nejvýše 68 °C)",
    "action": "Zkontrolujte proudění vzduchu …",
    "subject": { "kind": "disk", "label": "sda" },
    "openSince": "2026-09-01 04:12:00",
    "muted": false
  }],
  "muted": []
}
```

- `applicable: false` nese `reason`: `not_router` (není to monitor OpenWrtu),
  `agent_old` (pravidla čtou pole, která posílá teprve agent 0.1.7, a starý
  agent není zdravý router, který nemá co hlásit) nebo `silent` (víc než sedm
  dní bez hlášení).
- `severity` je `critical` (jednat hned), `warning` (jednat tento měsíc) nebo
  `info` (dobré vědět). Pořadí `items` je závažnost, pak oblast, pak vlastní
  pořadí pravidla – nikdy abeceda klíčů.
- Každé týdenní pravidlo má hranici pro **spuštění** a hranici pro **držení**.
  Nález, který už je otevřený, zůstane otevřený až k hranici držení, takže
  metrika na hraně neblikne každé pondělí v e-mailu.
- Pravidlo, které nešlo vyhodnotit, se nehlásí jako „v pořádku": v `items`
  není a jeho uložený řádek se nezmění.
- **Ztlumení** je rozhodnutí administrátora a platí pro všechny, kdo na router
  vidí. Ztlumený nález se přesune do `muted` s `mutedReason`, `mutedBy` a
  `mutedAt` a do týdenního e-mailu nejde. Vrátí se – označený `wasMuted` –
  jakmile je stejný nález **závažnější**, než byl v okamžiku ztlumení.
  Ztlumení pravidla, které už neplatí, se pořád vypisuje, s prázdnými texty a
  `active: false`, aby šlo vzít zpět.
- V žádném textu se neobjeví SSID, MAC adresa, BSSID, sériové číslo disku ani
  WWN. Disky se pojmenovávají svým `/dev` jménem a rozlišují serverovým otiskem.

`action=storage_history&monitor_id=&days=` odpovídá `{monitorId, days, disks: []}`,
jedna položka na disk s jeho identitou (`key`, `label`, `model`, `size`) a se
seznamem `days: []` po `{day, tempMin, tempMean, tempMax, samples, reallocated,
pending, offline, runtimeBadBlocks, unsafeShutdowns, powerCycles, hostWritten,
hostWrittenPartial, wearPct}`. `samples` počítá čerstvá čtení SMART toho dne.
`hostWrittenPartial: true` říká, že denní počet bajtů je neúplný (router se
restartoval nebo čítač přetekl) a hodnota je dolní odhad. Co se zapsalo, když
hlášení nepřišlo déle než den, nepatří žádnému dni a den prvního hlášení po té
odmlce je neúplný.

`action=wan_bottleneck&monitor_id=` odpovídá verdiktem pro každý směr
(`verdict.dl`, `verdict.ul`), testy, o které se opírá, cestou WAN a tarifem:

```json
{ "class": "line_limited", "reason": "below_plan", "confidence": "high",
  "basis": [41, 38, 35],
  "numbers": { "s_mbps": 700.0, "s_max_mbps": 710.0, "agree": 3,
               "span_days": 3, "servers": 2, "tests": 3 } }
```

- `class` je `none`, `link_limited`, `cpu_limited`, `line_limited` nebo
  `inconclusive`. `reason` říká, které pravidlo rozhodlo (`plan_reached`,
  `sqm_shaper`, `wan_port`, `packet_path`, `test_client`, `below_plan`, …).
- `line_limited` – jediný verdikt, který obviní cizí techniku – potřebuje tři
  shodné testy, rozpětí aspoň dvou dnů, **dva různé servery** do 15 % od sebe,
  důkaz, že aspoň jeden z nich někdy tarif opravdu dodal, a výsledky mimo
  náhorní plošiny gigabitového a 2,5gigabitového portu. Co nedokáže, vrací jako
  `inconclusive` s důvodem (`not_enough_tests`, `single_server`,
  `server_limited`, `server_capacity_unproven`, `port_plateau`,
  `tests_disagree`).
- Bez uloženého tarifu se nic nikdy nenazve „pod tarifem": odpovědí je
  `inconclusive / no_plan_known` a karta si o tarif řekne. Test, který router
  nespustil sám, umí jen potvrdit dosažený tarif, nikdy prohlásit linku za
  pomalou.
- `basis` vypisuje id řádků `speedtest_results`, o které se verdikt opírá, aby
  karta mohla ukázat přesně to, co se měřilo.
- Test, který běžel po záloze (`uplink` `backup` nebo `mixed`, změřené nebo
  odvozené, viz níž), nikdy nedá verdikt o WAN: je
  `inconclusive / ran_over_backup` a do souhrnu se nepočítá.

`action=speedtest_history&monitor_id=` říká, po které lince každý test běžel.
Turris spouští noční test bez vazby na rozhraní, takže během výpadku WAN změří
LTE zálohu. To číslo je skutečné, jen to není rychlost linky.

- Každé měření nese `uplink` (`wan`, `backup`, `mixed` nebo `null` = nevíme),
  `uplinkSource`, `proto` (`http`, `https` nebo `null`) a `iface`.
- `uplinkSource: "counters"` = agent (0.1.11+) to změřil z bajtových čítačů
  zařízení během testu. `uplinkSource: "outage"` = odhad serveru: test začal
  v období výpadku WAN (`wan_lost` / `wan_restored`, spárované jako
  v `link_traffic`), takže je `backup`. Odhad se počítá při každém čtení a nikdy
  se neukládá, takže se nemůže vydávat za měření. Cokoli jiného zůstává `null`.
- `averages.week|month|year` jsou průměry WAN: řádky `backup` a `mixed` se
  vynechávají, řádky s neznámou linkou se počítají jako dosud a jejich počet je
  v `unknownSamples`. `backupAverages` nese tatáž okna pro LTE zálohu (změřenou
  i odvozenou). Řádky `mixed` nejsou v žádném průměru.
- Položka hlášení agenta smí nést `uplink` (`wan` / `backup` / `mixed`),
  `uplink_evidence` (`counters`) a `proto` (`http` / `https`). Jakákoli jiná
  hodnota se uloží jako `null`. Uložená linka se opakovaným odesláním bez ní
  nikdy nepřepíše.

---

## Incidenty a reporty

| Endpoint | Přístup | Popis |
|---|---|---|
| `action=incidents` | veřejný stav / přiřazené | Seznam incidentů. Začátek výpadku je okamžik, kdy monitor spadl (`last_status_change`), ne poslední potvrzení výpadku. Výpadek starší než uložené kontroly (30 dní) v seznamu zůstává bez `reason` a jeho `id` je číslo monitoru s minusem. Veřejný pohled vynechá cíle, jména operátorů a důvody kontrol, i v `updates`. Aktualizaci s `automatic: true` napsala sama aplikace, ne člověk. `createdAt`, `acknowledgedAt`, `resolvedAt` a `at` u aktualizace jsou místní čas serveru, stejná pole s koncovkou `Iso` nesou i časovou zónu. `messageEn` je aktualizace anglicky, `null`, když zazněla jen v jednom jazyce. `announcements` jsou právě běžící oznámení (viz níž), nejnovější první. V seznamu jsou všechny otevřené incidenty a posledních 50 uzavřených, kolik je uzavřených celkem, říká `resolvedTotal`. Pohled aplikace přidává ke každému incidentu `onStatusPage` a správci i `sentences`, hotové věty k odeslání |
| `action=create_incident` | admin | Ruční založení. Volitelné `monitorId` naváže incident na monitor: 404 neznámý, 409 archivovaný, 409 když už monitor otevřený incident má. První zpráva je `message`, nebo hotová věta podle svého `sentence`. `reopen: true` s `monitorId` otevře druhý incident k výpadku, který pořád trvá, a pojmenuje ho server (409, když monitor nedostupný není) |
| `action=incident_action` | admin | `op`: `ack`, `note` (`message`), `resolve` (`note`) nebo `postmortem`. Viz „Zprávy k incidentu“ níž. `resolve` vrátí `monitorStillDown: true`, když je monitor i po uzavření incidentu dál nedostupný. Zpráva k uzavřenému incidentu, jeho převzetí ani druhé uzavření neprojde (409) |
| `action=announcement_save` | admin | Oznámí něco všem na stavové stránce. `message` (1 až 500 znaků), volitelné `messageEn`, `kind` (`info` nebo `warning`) a `endsAt`, ISO 8601 i s časovou zónou, v budoucnosti a nejdál za rok. S `id` upraví běžící oznámení, 409, když mezitím skončilo |
| `action=announcement_end` | admin | Ukončí oznámení s tímto `id` hned |
| `action=events&monitor_id=&limit=&starts=` | veřejný stav / přiřazené | Události monitoru. Navíc vrací `statusChange`: kontrolu, která zaznamenala poslední změnu stavu (přišpendlenou na `monitors.last_status_change`, se stavem, ze kterého se přešlo: stavem nejnovějšího řádku před ní, ani jeden z nich nikdy není řádek vzdálené sondy, viz `node_api.php` níž), nebo `null` - v samotném seznamu ten řádek často není, protože okno drží nejnovější kontroly plus nejnovější selhání. Dlouhý výpadek nevytlačí ty před ním, ať trvá, nebo skončil: zůstane tam svými nejnovějšími selháními a přidají se selhání z doby před ním. Každá událost nese `statusKey` / `statusLabel` / `statusTone` ze sdíleného slovníku stavů (`up`, `warning`, `down`, `maintenance`, `paused`, `unknown_new`, `unknown_stale`). Údržba ani neznámý stav už nejsou `"OK"` a řádek bez zprávy dostane větu svého stavu. `source` říká, kdo řádek zapsal (`cron`, `heartbeat`, `agent`, `probe`, nebo `null` před schématem r024). Řádek sondy v seznamu zůstává, ale jeho `down` je neúspěšné měření, ne výpadek: `rawStatus`, `statusKey`, `statusLabel` a `statusTone` říkají, co naměřil (`down`), `isDown` je false, bez `outageEnd` / `outageDurationSec`. Výpadek neukončí, není `isRecovery` a výpadky přimíchané za nejnovějšími kontrolami nikdy nejsou sondy. S `starts=1` má každý výpadek v seznamu i svou první selhanou kontrolu a má ji tam i každý výpadek, který právě trvá: první `down` po posledním `up`, řádky sondy stranou. Bez toho v seznamu začátek dlouhého výpadku chybí |
| `action=sla_report&days=` (nebo `&month=2026-11`) | přiřazený monitor | SLA přehled v čase, za posledních `days` kalendářních dnů i s dneškem (bez něj 30, nejvýš 366), nebo za jeden kalendářní měsíc. Běžící měsíc jde do dneška. Měsíc, který ještě nezačal, nebo text, který měsícem není, je `400 {"error": "month_unknown"}`. `outageMinutes` = skutečné minuty výpadku včetně mlčení agenta, `silentMinutes` = kolik z nich agent mlčel, `unmeasuredMinutes` = čas, který nikdo neměřil (mimo procento). `uptimePercent`, `outageMinutes` a `totalOutageMinutes` jsou `null`, když se nic nezměřilo, nikdy 0. `totalChecks`, `upChecks` a `downChecks` jsou počty kontrol, řádek zapsaný v údržbě kontrola není. Uzavřené dny jdou z `uptime_daily`, zbytek z logů. Odpověď nese `days`, `month` (u `days` `null`), `windowStart` a `windowEnd` (první a poslední den), `firstMonth` a `currentMonth` (nejstarší měsíc s daty a ten běžící), `since` (první den s daty, i u každého řádku) a `percentileDays` (percentily latence čtou syrové logy, proto nejvýš 30 dní a u měsíce, který skončil, 0). U řádku navíc `measuredMinutes`, `budgetMinutes` (výpadek, který cíl SLA dovolí za změřený čas, proti `outageMinutes`), `incidentCount` (incidenty, které do období zasahují, i ty otevřené před ním) a `approxDays` (dny známé jen podle počtu kontrol, výpadek za ně je odhad). Monitor přidaný až po tom měsíci ve výkazu není, když v něm nemá žádný den. `lastOutage` je poslední výpadek, o kterém vědí kontroly, pokud neskončil ještě před začátkem období. Kde nevědí o žádném (měsíc, který skončil, výpadek starší než uchované logy, mlčící agent), je to poslední výpadek podle incidentů. Jeho `source` říká, čí jsou to časy. S `checks` běží od první kontroly `down` po poslední kontrole `up` nebo `maintenance` do další kontroly `up` nebo `maintenance` a `warning` uvnitř ho nerozdělí. Okno údržby ho ohraničí stejně jako `outageMinutes`: jeho kontroly `maintenance` výpadek ukončí a samy výpadkem nejsou, ale kontrola `down` zapsaná uvnitř okna je výpadek až do další kontroly okna, stejně jako v dostupnosti. Řádek vzdálené sondy (`monitor_logs.source = 'probe'`) se tu nepočítá: jeho `up` výpadek neukončí ani nerozdělí a jeho `down` žádný nezačne, zatímco `uptimePercent`, `outageMinutes` a `upChecks` / `downChecks` ho počítají dál (dostupnost). Řádek bez zdroje se počítá jako dřív. Monitor, který z `down` odešel bez další kontroly `up` nebo `maintenance`, má `end` i `durationSec` `null`. Bez kontroly `up` nebo `maintenance` v uchovaných lozích (30 dní) je `start` nejstarší uchovaná kontrola `down`, takže starší výpadek je na ni oříznutý a jeho `durationSec` vychází kratší. S `incident` běží od potvrzení výpadku do potvrzeného návratu. `end` i `durationSec` jsou tam `null`, když se incident zavřel, zatímco monitor ještě neběžel. `mttrSec` je průměrný čas od potvrzení do potvrzeného návratu z výpadků monitoru, které v tom období skončily, a `overallMttrSec` průměr z výpadků všech monitorů. Oba jsou z incidentů. Incident zůstává přes okno údržby otevřený, takže čas okna je v nich také. Výpadek, jehož incident někdo zavřel ručně ještě před návratem, není ani v jednom. Selhání je `500 {"error": "sla_report_unavailable"}` |
| `action=audit_logs&limit=` | admin | Poslední kontroly napříč monitory. Formulované sdíleným slovníkem stavů (`statusKey`, `statusLabel`, `statusTone`). `user` říká, kdo řádek zapsal: cron, agent, sonda nebo heartbeat |

### Zprávy k incidentu

Co správce napíše, stojí na stavové stránce, když incident patří ke službě,
která na ní je, nebo k žádné službě. Které z toho platí, říká `onStatusPage`, a
aplikace to napíše k poli dřív, než se zpráva odešle.

Zpráva může být jedna z hotových vět `BK_INCIDENT_SENTENCES`, vybraná klíčem v
`sentence`. Přinese s sebou stav incidentu (`investigating`, `identified`,
`monitoring`, `resolved`), uloží se česky i anglicky a návštěvník ji čte v jazyce
stránky. Když se poslaný text od věty liší, zveřejní se tak, jak ho správce
napsal, jen v jednom jazyce, a zůstane po ní pouze stav. Věta, která říká, že
služba běží, se při nedostupném monitoru odmítne (409). Když monitor zase běží,
incident jeho výpadku se uzavře sám, takže tyhle věty slouží hlavně ručně
nahlášeným incidentům. Ten, který člověk otevřel, když monitor běžel, zůstane
otevřený, dokud ho člověk neuzavře. Výpadek mezitím druhý incident neotevře,
jeho začátek a konec se zapíšou do toho prvního.

Kdo zprávu napíše, incident tím převezme, pokud ho ještě nikdo nemá, takže se
neeskaluje.

Dokud je incident ve stavu `investigating` nebo `identified`, nadpis stavové
stránky neříká, že jsou všechny systémy online, i když kontroly nic nenašly.
`status` z `action=public_status` a odznak dál říkají jen to, co kontroly
naměřily.

### Oznámení

Oznámení je pro to, co není výpadek: stěhování, pomalejší večer, jiné hodiny.
Musí mít konec a ten den a hodinu ze stavové stránky zmizí samo, i kdyby cron
stál. Není to incident, takže nikoho neupozorní, neeskaluje se, nemění verdikt
stránky a v historii výpadků nezůstane. Vlastní stavová stránka ho ukazuje
spolu s incidenty. V RSS je, dokud běží, odběratelům kvůli němu e-mail nejde.

---

## Konfigurace a správa

| Endpoint | Přístup | Popis |
|---|---|---|
| `action=get_settings` / `save_settings` | admin | Globální nastavení. Klíč s dokumentovanou výchozí hodnotou (`bk_settings_defaults()` v db.php: přepínače upozornění, lhůty, cíl SLA, ...) se čte jako ta výchozí hodnota, dokud není uložený nebo je uložený prázdný, nikdy jako `''`. Tajemství (`bk_settings_secret_keys()`: hesla, tokeny, adresy webhooků) se čte jako `••••••` a jeho poslední čtyři znaky a takto maskovaná hodnota poslaná zpět se neuloží. Jakákoli jiná hodnota, která tečkami začíná, udělá z celého uložení 400 s klíčem v `invalidKeys`: někdo za ně něco připsal, nebo se tajemství mezitím změnilo. Přepínače (`agent_notifications_enabled`, `agent_notify_admin_only`, `alert_grouping`, `quiet_hours_enabled`, `daily_reminder_enabled`, `escalation_enabled`, `update_notice`) berou přesně `'1'` nebo `'0'`: jiná hodnota, hlavně `''`, udělá z celého uložení 400, které nic nezapíše a vypíše klíče v `invalidKeys`. Stejně dopadne `privacy_contact`, který není e-mail ani webová adresa, a `privacy_policy_url`, který není webová adresa. Tiché hodiny potřebují dvě různé celé hodiny od 0 do 23. Vynechaný klíč zůstane, jak je, a stránka nastavení posílá jen to, co na ní někdo změnil |
| `action=test_notification` | admin | POST `{channel}` (email/discord/telegram/slack): pošle jednu skutečnou testovací zprávu s uloženým nastavením, vrací `{ok, message}`. `telegram` je společný chat. Pokus je v protokolu odchozích zpráv s druhem `test` |
| `action=notification_log&monitor_id=&kind=&channel=&ok=&delivery=&from=&to=&q=&before_id=&limit=&summary=1` | admin | Co se odeslalo, komu, kterým kanálem a jestli to prošlo. Řádek vzniká i u neúspěchu - to je ta zajímavější půlka. Od chvíle, kdy protokoluje přímo `send_email()`, jsou tu všechny druhy zpráv, ne jen výstrahy: `kind` je filtruje (`alert`, `daily_reminder`, `digest`, `invitation`, …), `channel` vybírá cestu, `ok=0` jen neúspěchy, `q` je část adresy příjemce. `from`/`to` berou datum i datum s časem. Holé datum v `to` znamená celý ten den a hodnota, která se nedá přečíst, je 400, ne tiše širší odpověď. Stránkuje se kurzorem - vrácený `nextCursor` se pošle jako `before_id` - protože během čtení přibývají řádky a stránkování přes offset by jeden řádek zopakovalo a jiný přeskočilo. `kinds` a `channels` v odpovědi vypisují hodnoty z CELÉHO protokolu, takže filtr nikdy nevezme možnost, která by ho zrušila. `ok` znamená jen „neodmítnuto“. Co se ví víc, říká `delivery`: `sent` = poskytovatel potvrdil, že zprávu převzal (SMTP 250 s číslem ve frontě, „Message queued“ od CallMeBotu, 2xx webhooku, doručení do telefonu či schránky tím potvrzené není), `failed` = odmítnuto nebo nedosažitelné, `unknown` = nikdo nic nepotvrdil (PHP `mail()` vrátilo true, CallMeBot 210, vypršení po odeslání požadavku), `skipped` = tichý den denní připomínky. `error` nese důvod u `failed` i `unknown`, `providerReply` vlastní slova poskytovatele bez textu zprávy, telefonních čísel a klíčů. Řádky starší než záznam výsledku mají `deliveryRecorded: false` a odvozené `delivery`, nikdy lepší, než co tehdy prokázaly: `ok=1` u WhatsAppu nebo u e-mailu bez SMTP se čte jako `unknown`. `delivery=failed,unknown` filtruje čárkami oddělený seznam těch čtyř hodnot, cokoli jiného je 400. `summary=1` přidá `last24h` a `last7d` (`total` pokusů bez přeskočených řádků, `sent`, `unknown`, `failed` a totéž po kanálech), rovněž přes celý protokol a nikdy zúžené filtry: živí pruh „něco neodešlo" a pruh, kterému filtr dokáže výpadek rozmluvit, je horší než žádný. Přidá i `held`, co drží tiché hodiny: `count` upozornění, `monitors`, kterých se týkají, a `untilIso`, nebo `null`, když nic nečeká. `untilIso` je `null`, když tiché hodiny skončily a pošle to další běh cronu. Jedna zpráva o více monitorech je jeden řádek: `monitorId` má null, `monitors` je vyjmenuje (`id`, `name`) a `monitor_id=` ji najde u každého z nich. Každá změna stavu se ukládá jako druh `alert`, obnovení nevyjímaje, proto řádek `alert` nese i `alertTone` (`good` = obnovení, `warn` = varování, `bad` = výpadek, u ostatních druhů `null`). Je to stejná třída jako u e-mailové výstrahy, odvozená ze `status` při čtení, takže ji mají i starší řádky. V Telegramu je `recipient` číslo chatu, proto `account` říká, čí vlastní chat to je, jinak je null. Obsah zprávy se neukládá nikdy, řádky se mažou po 180 dnech |
| `action=site_health` | admin | Chyby webu samotného, které žádná datová cesta nehlásí - pro varování na přehledu. `missingFiles` je seznam skrytých souborů z balíčku, které ve složce `status/` chybí, protože je nahrávání vynechalo: `.htaccess`, `.user.ini` a `uploads/.htaccess`. `configOutput` je `null`, nebo co config.php vypsal při načtení: `bytes`, `where` (`before_open_tag` = text nebo BOM před `<?php`, `after_close_tag` = text za posledním `?>` nad rámec jednoho konce řádku, který PHP spolkne, `inside` = echo nebo zobrazené hlášení PHP) a `excerpt` (prvních 16 bajtů jako tisknutelné ASCII, řídicí bajty escapované, co vypadá jako heslo nebo token, zamaskované). db.php takové bajty ze všech odpovědí vynechává, takže API dál vrací čistý JSON, i když je soubor špatně. `health.php` po celou tu dobu neprojde kontrolou `config.php output`. `selfCheck` je `null` před prvním během cronu, jinak poslední kontrola vlastního veřejného API webu: každé 4 minuty (dokud selhává nebo se zotavuje, v každém běhu) cron přečte přes HTTP `action=public_status` z původu nastavení `site_url` plus `/status/api.php`, stejně jako /app, a chce 200 s JSON objektem s klíči `status`, `totalMonitors`, `downMonitors`, `uptimePercent`, `lastUpdated` a `nodes`. Kontrolou neprojde ani výstup config.php (`configOutput` výše), protože do API už neproleze. Nese `state` (`ok`, `failed`, `recovering` po prvním úspěchu, který následuje po ohlášeném selhání, nebo `unconfigured`, když `site_url` chybí), `url`, `checkedAt`, `failures` za sebou, `since`, `reason` (například `2 bytes before the JSON: "Ah"`), `lastOkAt`, `alertAttemptAt` a `alertResult` (`sent`, `unknown`, `failed`, `no_channel`, nebo `null`, dokud první selhání čeká na druhé). Druhé selhání za sebou se jednou ohlásí všem administrátorům e-mailem, WhatsAppem a do jejich vlastního chatu v Telegramu a do sdílených kanálů Discord, Slack, Telegram a Pushover (druh `admin_notice`, stav `self_check_failed`, každý pokus v protokolu odchozích zpráv s vlastním výsledkem). Upozornění, které žádný kanál nepřevzal, se zkusí znovu za hodinu, a obnova (`self_check_restored`) se ohlásí jen po ohlášeném selhání, až kontrola projde dvakrát za sebou. Trvalé HTTP 403 obvykle znamená, že ochrana proti botům na proxy blokuje vlastní adresu hostingu |
| `action=update_status` | admin | Které vydání běží na serveru a jestli nevyšlo novější. `running` je vydání, ze kterého se kopie instalovala, u kopie, která není z vydaného ZIPu, `null`. `build` je pak její verze, nebo `null`. `watched` = server se na nová vydání ptá GitHubu: dělá to cron jednou denně v kopii z vydaného ZIPu, pokud nastavení `update_notice` není `0`. Ptá se na adresu ke stažení, takže se GitHub dozví jen adresu serveru. `newer` je vydání, na které se dá přejít, `null`, když žádné není, když o něm nikdo neví a když se server neptá. `askedAt` je poslední dotaz a `answeredAt` poslední, na který GitHub odpověděl. `problem` říká, proč poslední dotaz nevyšel: `refused` (403 nebo 429), `no_package` (nejnovější vydání nemá ZIP) nebo `no_answer`. Další pokus je pak po šesti hodinách. O každém novějším vydání přijde každému administrátorovi jeden e-mail (druh `admin_notice`, stav `update_available`), od hodiny denní připomínky a mimo tiché hodiny |
| `action=notification_health` | admin | Kterým kanálem a komu přestaly zprávy docházet - pro varování na přehledu a na stránce odchozích zpráv. Čte posledních 7 dní řádků `alert`, `daily_reminder`, `digest`, `admin_notice` a `escalation` (bez přeskočených, nanejvýš nejnovějších 5000, a `truncated` řekne, že se narazilo na strop). Pro každý kanál a příjemce rozhoduje poslední pokus: `failed` nebo `unknown` je problém, a stejně tak přijetí WhatsAppem, v jehož odpovědi stojí „0 messages left“ (kvóta je vyčerpaná). Pozdější potvrzené odeslání ho ruší, a stejně tak testovací zpráva, která dorazila. Kanál, který někdo vypnul, a příjemce, kterého už nemá žádný účet ani nastavení, tu nejsou. `problems[]` nese `channel`, zamaskovaného `recipient` (`•••` a poslední tři číslice čísla, první písmeno a doménu adresy, u webhooku `null`), `username` účtu, pokud adresa nějakému patří, `state`, `sinceIso` (první pokus po posledním potvrzeném), `lastAtIso`, `count`, `lastReason`, `lastSentAtIso` (`null` = v okně nic potvrzeno) a `legacy` (odvozeno z řádků bez uložené odpovědi poskytovatele). Chyba databáze je 500, nikdy prázdný seznam |
| `action=interface_traffic_daily&monitor_id=&days=` | přiřazený monitor | Provoz po dnech a rozhraních, seřazený od nejvytíženějšího. Chybějící den = ten den se nehlásilo, ne nulový provoz. Den nad rychlostí linky rozhraní × 24 h (z `lan_ports`, jinak 10 Gbit/s) je artefakt počítadla: ta hodnota je `null` a `rejected` ji jmenuje (`rx`, `tx`). První čtení rozhraní je jeho základ a bajty přes mezeru přes půlnoc se nepřipíšou žádnému dni |
| `action=process_top&monitor_id=&kind=&minutes=` | přiřazený monitor | Které procesy braly výkon za celé období (průměr přes všechny minuty období, `sampledMinutes`, kde minuta mimo deset největších je nula, špička a počet vzorků), seskupené podle jména - restartovaná služba se nerozdrobí na řádek na pid. `enabled: false` = historie procesů je v nastavení vypnutá |
| `action=toggle_maintenance` | admin | POST `{monitor_ids[], services[]?, maintenance, description?, maintenance_end?}`: zapne nebo vypne údržbu pro jeden i více monitorů. `services` jsou monitory toho, co na serveru běží a jde s ním. Při zapnutí si monitor, který už okno má, to svoje nechá, i když teprve začne, a `kept` ho jmenuje. `maintenance_end` je okamžik i s pásmem, bez pásma je to čas serveru. Vypnutí maže i okno, aby další údržba nevypršela hned po zapnutí. Po okně zůstává stav, který hlásí agent, `maintenance` až do jeho dalšího hlášení, a když jedenáct minut žádné nepřijde, je `unknown`. `changed` je počet přepnutých monitorů. Id, která už neexistují, se vynechají, a když žádné nezbude, je to 404 |
| `action=clear_monitor_history` | admin | POST `{monitor_id, confirm_name}`: smaže měření, logy i denní agregace monitoru a vrátí ho do stavu „neznámý“. Nevratné, proto chce zpátky přesný název monitoru |
| `action=redetect_location` | admin | Vynutí nový dotaz na geolokaci serveru a uloží ji do `ip_loc_local` |
| `action=router_recommendation_mute` | admin | POST `{monitor_id, key, muted, reason?}`: ztlumí jedno doporučení routeru (nebo ztlumení vezme zpět). Závažnost se vyhodnotí na serveru, nikdy se nebere z těla požadavku – ztlumení tak umlčí nález v dnešní podobě, ne jeho horší verzi. Neznámé id pravidla je 400, archivovaný monitor se odmítne a každá změna zapíše řádek do `audit_log` |
| `action=wan_settings_save` | admin | POST `{monitor_id, plan_down_mbit?, plan_up_mbit?, plan_ok_pct?}`: tarif routeru. `null` nebo prázdný řetězec hodnotu smaže, a číslo mimo 1-100000 (30-100 u procent) je 400 a nikdy se neořízne, protože oříznutý tarif je tarif, který majitel nezadal. Chybějící klíč `probe_enabled` nechá uložený souhlas být |
| `action=hosting_link&asset_id=` | admin | Propojení zařízení s ovládacím panelem jeho hostingu (SolusVM 1): `{"link": null}`, nebo `link` s klíči `panel` (schéma, jméno a port jeho adresy), `state` (`online`, `offline` nebo `disabled`, `null`, když ho poslední dotaz nepřinesl nebo se nikdo neptal), `error` (proč ho nepřinesl: `unreachable`, `certificate`, `http`, `not_solusvm`, `refused` nebo `unexpected`), `detail` (slovy panelu nebo curlu), `checkedAt`, `autoStart` (cron smí server zapnout), `people` (účty s rolí `user`, které vidí některý monitor zařízení: `id`, `name` a `mayStart`) a `starts`, poslední tři příkazy k zapnutí za 30 dní od nejnovějšího: `at`, `by` (`cron`, `admin` nebo `user`), `user` (jméno takového uživatele, `null` u ostatních a po smazání účtu), `error` (proč neprošel, `null`, když ho panel přijal), `detail` a `backAt` (kdy se server zase ozval, do té doby `null`). Žádná odpověď nenese klíč ani hash. Neznámé zařízení je 404, tady i u šesti následujících |
| `action=hosting_link_save` | admin | POST `{asset_id, panel, key?, hash?}`: uloží propojení, s heslem z posledních deseti minut. Bere se jen `https`. Chybějící `key` nebo `hash` nechá uloženou hodnotu, ale jen dokud adresa panelu zůstává stejná. Chybné pole je 400 s jeho jménem v `invalidKeys`. Nový klíč zapomene stav, který přinesl ten starý |
| `action=hosting_link_test` | admin | POST `{asset_id}`: zeptá se panelu na stav serveru, uloží, co řekl, a vrátí propojení. Certifikát se ověřuje a přesměrování se nenásleduje, protože stejný klíč umí server i vypnout. To se odsud nikdy neposílá, ani restart. Zařízení bez propojení je 404, tady i u všech tří akcí se zapínáním |
| `action=hosting_link_delete` | admin | POST `{asset_id}`: zapomene propojení i s klíčem a s tím, kdo další směl server zapnout |
| `action=hosting_start` | admin | POST `{asset_id}`: zeptá se panelu na stav, a když je `offline`, pošle příkaz k zapnutí serveru. Každý jiný stav se jen uloží a vrátí. Druhý příkaz do minuty je 409 |
| `action=hosting_auto_start` | admin | POST `{asset_id, enabled}`: dovolí cronu server zapnout, nebo mu to zakáže. Povolení chce heslo z posledních deseti minut a propojení, které už přineslo stav, jinak je 409. Cron se panelu zeptá, jakmile některý monitor zařízení selže nebo jeho agent zmlkne. Příkaz pošle, když panel pět minut říká `offline` a na zařízení se šest minut nic neozvalo. Zkusí to nejvýš třikrát za 24 hodin, vždy po čtvrthodině. Zařízení v údržbě, server zablokovaný poskytovatelem a server, který pořád odpovídá, nechá být. Každý pokus je v historii. Správci dostanou zprávu o prvním, o návratu a o tom, že pokusy došly, a jednou za výpadek i to, proč se nic neděje |
| `action=hosting_start_allow` | admin | POST `{asset_id, user_id, allowed}`: dovolí uživateli server zapnout, nebo mu to zakáže. Povolení chce heslo z posledních deseti minut, propojení, které už přineslo stav, jinak je 409, a účet z `people`, jinak je 404. Právo skončí natrvalo, jakmile účet nevidí žádný monitor zařízení nebo se stane správcem |
| `action=server_power&asset_id=` | uživatel s právem z `hosting_start_allow` | Server zařízení, jak ho takový uživatel vidí, v klíči `link`: `next` říká, jak by teď příkaz dopadl: `start` (odešel by k panelu), `wait` (předchozí odešel před méně než čtvrthodinou), `gave_up` (uživatelé poslali za 24 hodin tři), `answers` (něco se na zařízení ozvalo v posledních šesti minutách), `fine` (monitoring tam nic nepostrádá) nebo `maintenance`. `nextAt` je čas, kdy `wait` nebo `gave_up` skončí. `state` a `error` je to, co panel řekl od chvíle, kdy se zařízení ozvalo naposledy a kdy panel přijal poslední příkaz, `null`, když se od té doby nikdo neptal. V `error` je vždycky jen `unavailable` a `checkedAt` je čas odpovědi. `starts` jsou poslední tři příkazy: `at`, `by` (`you`, `user`, `admin` nebo `cron`), `error` a `backAt`. Všichni ostatní dostanou stejné 404 jako u neznámého zařízení, i správce, který má `hosting_link` |
| `action=server_power_on` | uživatel s právem z `hosting_start_allow` | POST `{asset_id}`: udělá totéž co `hosting_start` a odpoví jako `server_power`. Když je `next` cokoliv jiného než `start`, je to 409 a panelu se nikdo neptá. Jiná odpověď než `offline` platí minutu, takže se panelu nikdo neptá častěji. Příkaz je v historii zařízení beze jména, v auditu se jménem a správci dostanou zprávu. Vypnout server odsud nemůže nikdo |
| `action=service_restart&monitor_id=` | admin | Služby, které server monitoru dovolí restartovat, tedy názvy z `RESTART_SERVICES` v jeho `agent.cfg`: `agent` (`monitorId`, `name` a `seenAt` monitoru zařízení, jehož agent je nabízí, `null`, když to není žádný), `services` (`name` a `state`: slovy systemd `active`, `reloading`, `inactive`, `failed`, `activating` nebo `deactivating`, `exited` u služby, kterou systemd vede jako spuštěnou, ale nevidí u ní žádný proces, `masked` nebo `missing` u služby, kterou nejde spustit, `null`, když to agent nezjistí), `rule` (služba, která se restartuje sama, když je tenhle monitor dole, `null` pro žádnou) a `restarts`, poslední tři za 30 dní od nejnovějšího: `service`, `automatic` (`false` u restartu od správce), `at`, `stage` (`waiting` čeká na další hlášení agenta, `running`, `done`, `failed`, nebo `silent`, když si pro něj agent nepřišel nebo neodpověděl) a `message`, slova agenta. Neznámý monitor je 404, tady i u obou následujících |
| `action=service_restart_now` | admin | POST `{monitor_id, service}`: zařadí restart, který agent dostane v odpovědi na své další hlášení. Služba, kterou server nenabízí, je 400. Agent, který jedenáct minut mlčí, je 409 a restart téže služby, který ještě neskončil, taky |
| `action=service_restart_rule` | admin | POST `{monitor_id, service}`: nastaví službu, která se restartuje sama, když je tenhle monitor dole, s heslem z posledních deseti minut. Prázdná `service` to vypne. Restart odejde v odpovědi na hlášení, podle kterého je služba `inactive`, `failed` nebo `exited`, jakmile je monitor dvě minuty dole a stroj běží aspoň pět. Zkusí se nejvýš třikrát za 24 hodin, vždy po čtvrthodině, a nikdy, když je některý monitor zařízení v údržbě. Správci dostanou zprávu, jak každý pokus dopadl nebo že na něj server do pěti minut neodpověděl, a jednou za výpadek i to, že další už nebude |
| `action=domains` | přiřazený monitor | Registrovaná jména webů a den, kdy která registrace končí. Cron se registru každé z nich ptá jednou denně, jedné za běh: přes RDAP na adrese ze seznamu IANA, a když v něm její koncovka není, přes WHOIS, pokud tam registr den říká (`.sk`, `.io`, `.it`). Kde ho neříká nebo jméno nezná, ptá se ještě DNS, jestli tam doména je. `alertDays` je nastavení `domain_alert_days`: tolik dní předem dostanou správci první zprávu, 0 = žádnou. `domains` začíná těmi, které registr ruší nebo které zmizely, a pak tou, která končí nejdřív. Každá má `name` (`example.cz` z `https://www.example.cz/shop`), `monitorIds` (její weby, které tenhle účet vidí), `state` (`off`, když ji nikdo nehlídá, `unknown` bez data, `ok`, `ending` ve lhůtě a po tom dni `ended`, `expired`, když ho registr potvrdil, `renewing`, když ji registr sám prodloužil a firma, přes kterou je koupená, to ještě může vzít zpátky, a kterýkoli den `deleted`, když ji registr ruší nebo už ji nemá, nebo `gone`, když doména, u které registr den neříká, zmizela z DNS a žádný její web neběží), `endsOn` (den, `null` = neví se), `daysLeft` (po konci pod nulou), `watched`, `yearly` (`.eu`: registr den nezveřejňuje a registraci každý rok sám prodlouží, takže se zadaný den po konci posune o rok, dokud je doména v DNS. Když DNS neodpoví, zpráva o konci na něj den počká) a `registry`, jak dopadla poslední otázka: `ok`, `renewing`, `deleted`, `not_found`, `no_date`, `no_answer` (zeptá se znovu za hodinu), `no_service`, když se není koho zeptat (`.eu`, `.de`, `.at`), `gone` jako ve `state`, `null` = ještě se neptal. Na nehlídanou doménu se nikdo neptá. Web na IP adrese, na místním jméně nebo na jméně sdílené služby (`pages.dev`, `github.io`) žádnou nemá |
| `action=domain_save` | admin | POST `{name, endsOn, watched}`: uloží den, kdy registrace končí, a jestli na konec upozornit. Prázdné `endsOn` den zapomene a bez `endsOn` zůstane, jaký je. Nahradí ho den, který příště řekne registr, jen u registrace, kterou registr sám prodloužil, platí dál pozdější den, který někdo zadal. Odpověď je stejná jako u `action=domains`. Jméno, na kterém žádný web není, je 404. Co není datum, už uplynulo nebo je dál než jedenáct let, je 400. Zprávy odcházejí od hodiny denní připomínky, až jsou registry obvolané: ve lhůtě, dva týdny, týden a den předem, jednou po konci a jednou, když je `deleted` nebo `gone` |
| `action=presets` / `save_preset` / `delete_preset` | veřejné čtení, admin zápis | Profily metrik, monitoru ho přiřadí `save_monitor` (`preset_id`). Uložení pod `id`, které už neexistuje, je 404, název, který už jiný preset má, je 400 |
| `action=status_pages` / `save_status_page` / `delete_status_page` | seznam veřejný, skryté stránky a zápis admin | Veřejné stavové stránky. Uložení pod `id`, které už neexistuje, je 404 |
| `action=status_page&slug=` | veřejná, skrytá stránka admin | Jedna stavová stránka podle slugu pro veřejnou stránku: `title`, `description`, `monitorIds` (prázdné = všechny veřejné monitory) a `displayOptions` s doplněnými výchozími hodnotami. Skrytá stránka vrací každému kromě administrátora 404, stejně jako stránka, která neexistuje, takže slugy nejde zkoušet. Chybějící `slug` je 400 a selhané čtení `500 {"error": "status_page_unavailable"}`, nikdy 404 |
| `action=dashboard_layout` | přihlášený | Pořadí a viditelnost dlaždic. Prázdné `tiles` je výchozí stránka |
| `action=users` | admin | Seznam uživatelů, každý účet se svými `monitorIds` |
| `action=export_config` | admin | Export konfigurace: `devices`, `monitors`, `presets`, `statusPages`, `domains` a `settings`, bez tajemství, která stránka nastavení maskuje (viz níže) |
| `action=generate_metrics_token` | admin | Token pro Prometheus exporter |
| `action=upload_logo` | admin | Logo stavové stránky |
| `action=send_digest&period=` | admin | Ruční odeslání souhrnu. Příští souhrn z cronu se srovná s posledním z cronu, který někomu došel, nikdy s ručním. Po aktualizaci, která počítá skóre podle jiných pravidel, první souhrn skóre nesrovnává |
| `action=digest_preview&period=` | admin | Týdenní (`period=weekly`) nebo měsíční (`period=monthly`) souhrn jako `text/html`, přesně ta stránka, kterou nese e-mail, za celý minulý týden nebo měsíc, v e-mailovém jazyce prohlížejícího admina (jinak v globálním). Nic se neodešle a snímek, se kterým příští ostrý souhrn srovnává trendy, zůstane, jak byl. Jiné `period`, i chybějící, je 400, ne týdenní souhrn. Aplikace otevírá tento náhled. Dvojník v admin.php odešel se starou administrací (D1) |
| `action=trigger_remote_action` | admin | Akce na routeru (jen povolené). Čeká na další hlášení agenta, a když čeká čtvrt hodiny, selže a už se nepošle |
| `action=discovered_services` / `import_discovered_service` | admin | Služby, které agenti našli a nikdo je zatím nehlídá, a jejich import. `mode` říká, kdo bude kontrolovat: `active` hosting na adrese `target`, `agent` agent podle `process` a `port`. Služba bez portu se bere jako hlídaná, když její proces hlídá některý monitor zařízení, ať se jmenuje jakkoli. `importBlocked` je důvod, proč službu hlídat nejde, jinak null. Import v režimu `active` adresu jednou vyzkouší. Když se hosting nepřipojí, službu převezme agent a odpověď nese `agentTookOver: true`. Bez procesu a portu je to 400 s důvodem |
| `action=get_subscriptions` / `save_subscriptions` | přihlášený | Odběr upozornění, jen pro monitory, které účet vidí. Hodnoty jsou ty, podle kterých upozornění opravdu chodí (admin bez řádku se řídí přepínači monitoru a profilu). Uložení nahradí všechny řádky účtu: monitor, který v seznamu chybí, o svůj řádek přijde (admin se pak řídí těmi přepínači, `user` o něm upozornění nedostává). Každý řádek může nést `shown`, hodnoty, které formulář načetl, a změní se jen kanály, které se od nich liší. Bez `shown` se za zobrazené berou uložené hodnoty, s 0 za NULL i za chybějící řádek (tak je ukazovali klienti před `shown`). Nedotčený kanál si drží uloženou hodnotu (adminovi zůstane NULL a řídí se těmi přepínači). Změněný kanál admina, který se rovná tomu, co dají ty přepínače, se uloží jako NULL, takže se jimi řídí dál. Řádek, který znamená totéž co žádný, se neuchová. `telegram` je tu jen pro účet s vlastním chatem. Dokud ho někdo u monitoru nezvolí, je zapnutý všude, kde účet o monitoru slyší. Formulář bez něj to tak nechá, jen když vypne poslední kanál, vypne i jeho |
| `action=public_subscribe` / `public_subscribe_confirm` / `public_unsubscribe` | veřejné | E-mailový odběr pro návštěvníky bez účtu: double opt-in (nic se neposílá, dokud majitel nepotvrdí), IP rate limit na přihlášení, neutrální odpovědi (žádná enumerace), odhlášení jedním klikem v každém e-mailu |
| `action=public_subscribers` / `delete_public_subscriber` | admin | Přehled odběratelů a ruční odstranění (GDPR žádosti) |
| `action=save_user` / `delete_user` | admin | Správa uživatelů pro React (vytvoření posílá pozvánkový e-mail, smazání odmítne vlastní účet, a `monitorIds` určuje, které monitory účet `user` vidí - vynechané pole přiřazení zachová, `[]` ho zruší, neexistující id se zahodí). Do 2026-08 existovaly jen jako formulářové handlery v admin.php a volání z Reactu končila na „neznámé akci" |
| `action=my_profile` / `update_profile` | přihlášený | Vlastní profil: kontakty, kanály notifikací, jazyk e-mailů, změna e-mailu nebo hesla (obojí vyžaduje stávající heslo v `oldPassword`). Nové heslo ukončí všechna ostatní přihlášení účtu, i když ho nastaví `save_user` nebo `set_password`. `telegram` je vlastní chat účtu, popsaný níž |
| `action=telegram_link_start` / `telegram_link_check` | přihlášený | POST. Propojí s účtem chat v Telegramu. První vrátí `url`, která otevře bota s kódem, ten platí jednou a 15 minut. Když tam člověk stiskne Start, druhá přečte, co lidé botovi napsali, a chat propojí. Totéž do minuty udělá i cron. Telegramu se nikdo neptá, dokud nějaký kód nečeká. `problem` říká, proč bot nejde použít: `no_bot` (v nastavení není token), `token` (Telegram ho nezná), `taken` (zprávy toho bota čte někdo jiný, každá instalace proto potřebuje vlastního) nebo `no_answer`. `telegram` je to, co ukazuje profil: `bot` (token je nastavený), `name` (s kým chat je, `null` = žádný propojený není), `linkedAt`, `notifications` (vypínač), `waitsUntil` (do kdy kód platí, `null` = žádný nečeká), `shared` (společný chat z nastavení je tentýž. Upozornění tam pak přijde jednou, a pokud ho má slyšet i účet, tak jako jeho vlastní zpráva) a `last`, poslední zpráva do něj, s `result` (`sent`, `unknown` nebo `failed`), `at` a `reason` slovy Telegramu. Číslo chatu se nevrací nikdy |
| `action=telegram_switch` / `telegram_test` / `telegram_unlink` | přihlášený | POST `{enabled}` zprávy do chatu vypne nebo zapne. `telegram_test` tam jednu pošle, bez chatu je to 409. `telegram_unlink` chat zapomene. Chat se dozví, když ho někdo propojí i když propojený být přestane. Všechny tři odpovídají jako `telegram_link_check` |
| `action=oauth_unlink` | přihlášený | Odpojení OAuth přihlašování (vyžaduje stávající heslo) |
| `action=oauth_start` / `oauth_callback` | veřejné | Přihlášení přes OAuth jako navigace prohlížeče, která končí v /app (viz Autentizace) |
| `action=oauth_link_start` | přihlášený | Zahájí propojení poskytovatele s účtem heslem. Vrátí adresu, kam prohlížeč poslat (viz Autentizace) |
| `action=totp_setup` / `totp_confirm` / `totp_disable` / `totp_recovery_regenerate` | přihlášený | Zapnutí dvoufázového ověření: tajemství žije v session, dokud ho kód nepotvrdí. Potvrzení vrací deset jednorázových záložních kódů (ukládají se jen hashe, zobrazí se právě jednou). Záložní kód funguje při přihlášení místo TOTP kódu a spotřebuje se. Potvrzení, nová sada i vypnutí vyžadují heslo. `totp_setup` a `totp_confirm` při zapnutém 2FA odpoví 409, výměna tedy znamená nejdřív ho vypnout |
| `action=set_password` | veřejné (jednorázový token) | Nastavení hesla z pozvánky nebo resetu. Token se spotřebuje prvním úspěchem. Prošlý, použitý i neexistující odkaz dostane tutéž odpověď 400 s `code` `link_refused` |

`export_config` záměrně nevrací účty, hesla, tokeny, adresy webhooků ani klíče
agentů - existuje na zálohu nastavení, ne na klonování přístupů. Monitor v něm
má všechno, co se dá nastavit, a id, kterými ho jmenují jeho zařízení, preset
a stavové stránky. Naměřené hodnoty v něm nejsou. Nastavení
v něm jsou klíče `bk_settings_keys()` bez `bk_settings_secret_keys()`, tedy
bez hodnot, které stránka nastavení maskuje. Provozní řádky (cache, rozložení
jednotlivých uživatelů, místa uzlů, `schema_version`) nastavení nejsou a do
zálohy nepatří. Ani klíč cronu v ní není, i když ho stránka nastavení ukazuje
celý: autorizuje `node_api.php`, `cron.php?key=` a registraci agentů (viz níže).
`domains` nese dny, které někdo zadal ručně, a domény, které nikdo nehlídá.
Ostatní dny se zjistí znovu z registrů.

Seznam klíčů nastavení žije na jediném místě (`bk_settings_keys()` v `db.php`)
a `run_settings_parity_lint.php` hlídá, že se UI neptá na klíč, o kterém server
neví. Existoval třikrát a rozešel se, což tiše mazalo nastavení WhatsAppu: šlo
uložit, ale nečetlo se zpátky, takže formulář zobrazil prázdná pole a další
uložení skutečné hodnoty přepsalo.

---

## Rozhraní pro zařízení

### `POST agent_api.php`

Telemetrie z agentů (VPS, OpenWrt). Autorizace polem `agent_key` v těle.
Vyžaduje POST a platný JSON, jinak 405 / 400. Povinný je jen `agent_key`:
`cpu`, `ram` a `hdd` smí být `null`, což agenti posílají při prvním běhu a po
restartu. Hlášení archivovaného monitoru se odmítne s 403 a `archived: true`.

Server přijímá i klíče, o kterých předem neví - jinak by nová metrika z agenta
tiše zmizela. Platí ale omezení: typovaná hodnota serveru vždy vyhrává,
přihlašovací údaje se nepřebírají, název musí vypadat jako identifikátor,
pole má strop 8 KB a najednou přibude nejvýš 64 nových klíčů.

Odděleným lehkým POSTem chodí `action_result` - potvrzení provedené Remote
Action. Nemá telemetrická pole, proto se zpracovává dřív než jejich validace.
Jeho `status` je `executed` nebo `failed`, cokoli jiného se uloží jako
`failed`. Platí první odpověď na akci, která odešla, a jen ta. Agenti ho do
plného hlášení nedávají a server ho tam nečte.

`restart_services` (`agent.sh`, `agent.py`) je to, co server dovolí
z dashboardu restartovat: nejvýš deset služeb, každá se svým `name` a `state`,
nebo `null`, když `RESTART_SERVICES` v `agent.cfg` žádnou nejmenuje nebo agent
akce nebere. Nic jiného dashboard nenabídne a agent každý jiný název odmítne.

`update_failed` (`agent_openwrt.sh`) je `{version, why, need_kb, free_kb}`, tedy
proč se poslední pokus o novější verzi agenta nepovedl: `space`, `write`,
`download`, `checksum` nebo `refused`, u `space` i s oběma velikostmi. Nález
o novější verzi agenta to řekne, dokud server nabízí právě tuhle verzi.

`failed_units` (`agent.sh`, `agent.py`) je `{total, units}`, tedy co systemd
vede jako selhané, nejvýš dvacet jmen, nebo `null` bez systemd a v Dockeru.
Každý z `filesystems` nese `ro`, když agent ví, jestli se na něj dá zapisovat,
a `system: true` označuje systémový disk Windows, za který už mluví `hdd`.
`agent_run_ms`, `agent_prev_cpu_ms` a `agent_time` jsou údaje agenta o sobě:
jak dlouho běžel, kolik času procesoru stál předchozí běh a kolik má stroj
hodin.

**Na co hlášení upozorní samo** (`agent_alerts.php`), když to dovolí přepínač
`agent_notifications_enabled`. Do historie se událost zapíše vždycky:

| Stav | Z čeho | Kdy |
|---|---|---|
| `server_rebooted` | `uptime` | Stroj nastartoval až po předchozím hlášení. Jen do historie jde plánovaný restart (odstávka, `reboot_required` v předchozím hlášení), restart při výpadku zařízení, o kterém už přišla zpráva, a šest hodin po posledním takovém upozornění každý další |
| `oom_kill` | `oom_kills` | Jádro ukončilo proces pro nedostatek paměti, jednou za 24 hodin. Nikdy u kontejneru (`virtualization`), ten vidí počet za celého hostitele. To je událost `oom_kill_host` |
| `storage_failing`, `storage_recovered` | `smart` | Vlastním testem neprošel disk, o kterém se to ještě neřeklo, a všechny zase prošly |
| `ups_on_battery`, `ups_power_back` | `ups_status` | `OB` dvě minuty, s `LB` hned, a `OL` dvě minuty. `agent.ps1` je vynechaný, záložní zdroj od baterie notebooku nerozezná |
| `service_failed`, `service_restored` | `restart_services` | Uvedená služba je dvě minuty `failed`. Služba, kterou restartuje monitor (`restart_service`), má čtvrt hodiny na to, aby si jí všiml on, a dokud je dole, nic se neříká |
| `unit_failed`, `unit_restored` | `failed_units` | Jiná jednotka systemd je dvě minuty ve stavu selhání, a pak deset minut na seznamu není. Selže-li do dne od svého konce znovu, řekne se to znovu a její další konec si počká den, takže noční úloha, která selhává pořád, nepíše každou noc. Je to varování a počká na konec tichých hodin. Co selhalo už předtím, než agent seznam poprvé poslal, je jen v nálezech. Co jmenuje `IGNORE_UNITS` v `agent.cfg`, agent neposílá |
| `storage_failing`, `storage_recovered` | `filesystems[].ro` | Oddíl, na který šlo zapisovat, je dvě minuty připojený jen pro čtení, a pak na něj jde zapisovat znovu. Oddílu, který zapisovatelný nikdy nebyl, si nikdo nevšímá. ext4 na jádrech zhruba od 5.15 do 6.14 po chybě přestane zapisovat a dál tvrdí, že zapisovat jde, takže tam to nepozná nikdo |

U routeru jde restart a nedostatek paměti jen do historie. Dokud je v odstávce
monitor, pod kterým agent hlásí, nic se neříká, a co je po ní pořád špatně, to ano.

**Životní signál po odmítnutém hlášení** (agent 0.1.15): když server hlášení
odmítne celé (400, 413 nebo 422), agent za ním pošle
`{"agent_key", "agent_type", "version", "uptime", "payload_rejected": true,
"rejected_http", "payload_len", "suspect_keys"}` bez `cpu`. Není to hlášení:
žádný řádek metrik, žádná změna stavu a v odpovědi (`{"success": true}`) žádná
nabídka aktualizace ani akce. `agent_last_seen` zůstává poslední přijaté
hlášení. Zapíše se do `last_details.report_unreadable` (`heartbeat_at`,
`agent_http`, `agent_version`, `uptime`, `payload_len` a nejvýš 10
`suspect_keys` tvaru `[a-z0-9_]{1,64}`, jen jména), což ukazuje problém se
sběrem `report_unreadable`, a dokud série trvá, drží router mimo
`agent_offline`, DOWN i `agent_silent`. Další přijaté hlášení záznam smaže.

**Registrace** (`{"action": "register", "token": "…", "hostname": "…",
"agent_type": "openwrt"|…}`. Agenti pro bash a OpenWrt ji posílají při
`--register TOKEN URL`) založí monitor s vlastním zařízením (assetem) a vrátí
jeho `agent_key`. Token je
`agent_registration_token` z Nastavení. **Když je toto nastavení prázdné,
přijme se místo něj klíč cronu (`cron_key`)** - flotila se tedy zaregistruje
i jen s klíčem cronu a kdo má klíč cronu, může přidávat monitory. Kvůli tomu
a kvůli `node_api.php` a `cron.php?key=` ho záloha konfigurace
(`export_config`) vynechává. Instalátor dá každé čerstvé instalaci vlastní
`cron_key`. Když jsou prázdné oba, registrace se odmítne (403). Špatný token
je 403.

**Odpověď je cesta zpět k agentovi, ne jen potvrzení.**

- Čeká-li na monitor vzdálená akce (vzdálené akce zapnuté a akce mezi
  povolenými, nebo restart služby na serveru, jehož hlášení nese
  `restart_services`), nese odpověď `pending_action`: `action_id`, `action`,
  `timestamp`, `nonce` a `signature`, tedy HMAC-SHA256 řetězce
  `action=…|ts=…|nonce=…` s klíčem `agent_key` monitoru. Agent jedná jen
  podle platného podpisu. `service_name` jde mimo podepsaný řetězec, protože
  nasazení agenti podepisují právě ta tři pole. Jedna akce na odpověď, při
  odeslání označená `sent`, takže se nikdy nepodepíše a nepošle dvakrát.
- Router se zapnutým `restart_wan` dostane `restart_wan`, o který nikdo
  nežádal, když je jeho WAN pět minut ztracená (`wan_lost`), router běží
  aspoň pět minut a port WAN má linku. Hlášení musí navíc říkat, že provoz
  jde jinudy: `wan_up` je `false`, nebo `mwan3_active_gw` jmenuje jiné
  rozhraní než `wan`. Neúspěšný ping nestačí, protože kde poskytovatel pingy
  zahazuje, chodí hlášení dál právě po té WAN. Zkusí se to nejvýš třikrát za
  24 hodin, vždy po čtvrthodině, a nikdy, když je některý monitor zařízení
  v údržbě.
- Hlášení se `speedtests[]` (agent 0.1.7, z jednoho hlášení nejvýš 50)
  dostane `speedtests_acked`: časovou značku nejnovější uložené položky
  (i znovu poslané) starší než každá položka, jejíž uložení selhalo. Agent
  smaže soubory s výsledky jen po ni a nikdy na holou 200, a `null` = žádná,
  takže přijde všechno znovu (unikátní klíč z toho dělá no-op). Selhané
  uložení je `speedtest_store_failed` v `last_details.ingest_issues`, a
  položka bez času měření je `speedtest_rejected` a potvrzení nezdrží.
  Položka, jejíž rychlost nesedí s počítadlem bajtů (`Mbit/s × 15 s ×
  125000` se od bajtů liší o víc než 10 %, chyba jednotky nebo parseru), se
  uloží a potvrdí jako `unit_mismatch`, v `ingest_issues` i v `diagnostics`
  řádku, a `wan_bottleneck` ji nikdy nezapočítá. Objekt `diagnostics` bez
  povoleného klíče nebo nad 2048 bajtů se k řádku neuloží a hlásí se jako
  `speedtest_diagnostics_dropped`.

**Agent 0.1.7 (OpenWrt) přidává** `wifi_radios[]` (jeden objekt na bezdrátové
síťové zařízení, nejvýš 16: pásmo odvozené z frekvence, generace a šířka, počty
klientů podle schopností a šifrování, šum a vytížení kanálu), `storage_disks[]`
(nejvýš 8 fyzických disků po 16 oddílech, stav SMART, teplota, čítače chyb,
opotřebení, zapsané bajty), `agent_tools` (sedm přísných booleanů, které říkají,
které volitelné programy router opravdu má), `wan_path` (packet steering, flow
offloading, SQM, zahozené rámce v kruhu) a čítače WAN. Pravidla, která na ně
server uplatňuje:

- **Hodnota mimo rozsah je `null`, nikdy okraj rozsahu.** Vytížení 101 % nebo
  teplota 0 °C se neořízne na 100 ani na minimum: zahodí se, protože oříznutá
  hodnota vypadá jako měření.
- **Chybějící `storage_disks` nechá poslední seznam být.** Agent 0.1.6 klíč
  neposílá a hlášení 0.1.7, které se muselo zmenšit, o něj může přijít. Číst to
  jako „žádné disky" by smazalo funkční seznam. Klíč, který poslaný JE, seznam
  nahradí.
- Čítače WAN se ukládají jako **krok** mezi dvěma čteními (v každém hlášení, u
  fronty a šesti čítačů portu z agenta 0.1.13 jednou za hodinu) a krok je `null`
  přes restart nebo při změně zařízení WAN – nikdy hodnota od startu.
- Příznak hlášení `speedtest_active` se ukládá po minutách
  (`vps_metrics.speedtest_active`, schéma 20260927r022): `1`, když byl příznak
  nastavený, v hlášení cestoval výsledek testu rychlosti nebo běh kvůli testu
  ustoupil, `0`, když agent řekl, že žádný test neběžel, `null`, když neřekl
  nic. Řádky z doby před tímto schématem zůstanou `null` a nikdy se nedoplňují.
- **Soukromí:** router neopustí žádná MAC adresa, BSSID, SSID sousedů, sériové
  číslo disku ani WWN. Identita disku je serverový otisk z přenosu, portu,
  modelu a velikosti.

Upozornění z těchto polí používají tři stavy – `storage_failing` (pageuje),
`storage_warning` a `storage_recovered` (nepageují ani jeden) – a všechna
podléhají přepínači `agent_notifications_enabled`. Do časové osy se událost
zapíše tak jako tak. Teplota disku potřebuje dvě čerstvá čtení nad limitem po
sobě a končí 5 °C pod ním, rostoucí čítač chyb je při prvním pohledu tichý
a opakuje se nejvýš jednou za den a upozornění na zaplněný souborový systém
potřebuje dvě hlášení nad limitem a končí o pět bodů níž.

**Agent 0.1.8 (OpenWrt) přidává** `lan_ports` – drátěný přepínač port po portu,
posílaný s každým hlášením, protože kabel se mění každou minutou. Na port:
`name`, `link`, `speed_mbit`, `duplex`, `max_mbit` (co port umí),
`partner_max_mbit` (co nabízí protistrana) a `clients`. Vedle toho `bridge`,
`conduits[]` (vedení DSA k procesoru, které sdílejí všichni drátoví klienti)
a `clients_total`. Server to ukládá do `last_details`, a tím to přichází do
aplikace v objektu `details` u `action=monitors` – vlastní endpoint to nemá.
Pravidla:

- **Port bez linku nemá rychlost.** `speed_mbit`, `duplex` i `partner_max_mbit`
  jsou `null`, kdykoli je `link` `false`, a nečitelná hodnota je `null` také –
  nikdy 0 a nikdy věrohodný dohad. Port s `clients: 0` je něco jiného: to je
  měření, „za touhle zásuvkou nikdo nepromluvil".
- **`lan_ports: null` znamená, že se router nemohl podívat** (není ubus, není
  `bridge`, přepínač není DSA). Hlášení, které sekci nenese, uloženou sekci
  smaže, místo aby si ji nechalo: na rozdíl od seznamu disků by obrázek
  zapojených kabelů ze staršího hlášení byl do minuty lež.
- **Soukromí:** router opouštějí jen počty. Žádná MAC adresa, žádné jméno
  stanice ani zápůjčka se neposílá ani neukládá a sekce nikdy není součástí
  veřejného pohledu.
- **Není** to časová řada a nemá sloupec v metrikách. Počet pochází z
  přeposílací tabulky mostu, která na zařízení po pár tichých minutách zapomene,
  takže graf by ukazoval, jak se zařízení sama odpojují.
- Jediné doporučení, které z toho čerpá, je `lan_wired_ceiling`. To se pořád
  spouští podle **schopnosti** portů. Přepínač k němu jen přidává vlastní čísla
  domácnosti – kolik drátových zařízení sdílí které vedení – a jen když se
  obojí opravdu změřilo.

**Poslední řádky chyb z logu routeru (agent 0.1.8, OpenWrt)** jezdí vedle
`log_errors_24h`: `log_errors_recent` (nejvýš 5 `{ts, prog, msg, count}`,
nejnovější první, `[]` = log se přečetl a žádný řádek chyby v něm není,
`null` = žádný čitelný log, nebo je posílání vypnuté), `log_window_secs` (kolik
sekund pokrývá počítaný buffer logu, pro „chyby za posledních N h") a
`log_lines_state` (`on`, `off_monitor`, `off_router`). Rozhodnutí vlastníka:
řádky smějí router opustit maskované, nejvýš pět, uložené jen v
`last_details` - žádná tabulka historie - a vypínatelné u každého monitoru.
Server je maskuje ještě jednou (e-mail, MAC, IPv6, IPv4, místní jména hostitelů,
hex id od 12 znaků, jen tisknutelné ASCII, 200 znaků), takže ani starší agent
neuloží syrovou adresu. S vypnutým `log_lines_enabled` monitoru si neuloží
žádný (`log_errors_recent: null`, `log_lines_state: "off_monitor"`) a každá
odpověď nese `"log_lines":true` nebo `"log_lines":false` - bez mezer, agent to
porovnává doslova a od dalšího běhu přestane sbírat.

**Agent 0.1.9 (OpenWrt) přidává** dvě celá čísla o sobě samém, na nejvyšší
úrovni hlášení:

- `agent_prev_cpu_ms` - čas CPU (user + system, i s potomky) PŘEDCHOZÍHO běhu
  v milisekundách, násobek 10. Rozsah 0-600000. Je to ukládaná metrika
  (`vps_metrics.agent_prev_cpu_ms`, agreguje se do `metrics_daily`, řada
  `action=metric_series`) a kopíruje se i do `last_details`. `null` po prvním
  běhu, po změně verze nebo po běhu, který byl ukončen (0.1.9 pak pošle i
  `agent_prev_total_ms: null`), a u každého agenta do 0.1.8, který klíč
  neposílá. Obě čísla párujte jen tehdy, když ani jedno není null.
- `runs_skipped_killed` - běhy, které převzetí zámku po 300 s ukončilo, od
  posledního přijatého hlášení. Rozsah 0-100000, jen v `last_details`, vedle
  `runs_skipped_lock` a `runs_skipped_post`. Počet nad 0 přidá do výpadku sběru
  `reports_missing` třetí důvod. Od agentů do 0.1.8 `null`, nikdy 0.

Hodnota mimo rozsah, záporná, desetinná nebo nečíselná je `null`, nikdy mez.

**Agent 0.1.13 (OpenWrt) přidává** do hodinového objektu `wan_path`:

- vlastní čítače portu WAN ze stejného čtení `ethtool -S`, kumulativní:
  `rx_overrun`, `rx_discard`, `bad_crc_event`, `mac_receive_error`,
  `refill_errors`, `oversize_received`. `null` = ovladač takový název nevypisuje,
  `0` je měření. Server každý ukládá jako hodinový **krok** (`wan_rx_overrun`,
  `wan_rx_discard`, `wan_crc_errors`, `wan_mac_rx_errors`, `wan_refill_errors`,
  `wan_oversize`), hlídaný stejně jako `wan_ring_drops`.
- údaje modulu SFP v jednotkách jádra, jen když existuje právě jeden hwmon
  modulu: `sfp_temp_mc`, `sfp_temp_max_mc`, `sfp_temp_crit_mc` (m°C, rozsah
  -60000 až 200000) a `sfp_rx_power_uw`, `sfp_rx_power_min_uw`,
  `sfp_rx_power_lcrit_uw` (µW, 0-100000), k tomu `sfp_phy_hwmon` (přísný bool:
  `true` = PHY uvnitř modulu má vlastní hwmon, tedy metalický modul, `false`
  o optice nic neříká). Jen v `last_details`, žádná řada. Sériové číslo ani
  obsah EEPROM se nikdy neposílá.

**Agent 0.1.15 (OpenWrt) přidává** `collect_errors`: sběry, které běh vzdal,
každý jako token `druh:tag[:jméno]` (`timeout:df_root`, `stuck:wifi:phy0-ap0`).
Druh `stuck` je volání, které agent opustil, zatímco ho jádro dál drží, a
vyvolá problém se sběrem `collector_stuck`. `timeout`, `skipped` a `budget`
znamenají, že tenhle běh od daného sběru hodnotu nemá, a vyvolají
`collector_timeout`. `error` se uloží, ale zatím nic nevyvolá. Server ponechá
nejvýš 32 různých tokenů přesně téhle gramatiky a zbytek zahodí. Každé plné
hlášení seznam nahradí (`[]` = nic neselhalo). Hlášení bez klíče uloží `null` a
zkrácený běh ponechá seznam posledního plného hlášení. Jen v `last_details`,
žádná řada.

### `GET|POST node_api.php?action=get_monitors|post_results`

Rozhraní pro vzdálené měřicí uzly. Autorizace sdíleným `cron_key`
v `?key=` nebo v hlavičce `X-Node-Key` (`hash_equals`, tedy bez časového
postranního kanálu). S prázdným `cron_key` je každé volání 403.

Uzel si stáhne seznam monitorů ke kontrole a pošle zpátky výsledky se svou
`location`, která se u řádku uloží jako `checked_from`. Právě tahle hodnota
plní `action=regions`. `post_results` přijímá jen POST, na cokoli jiného
odpoví 405.

Poslaný výsledek jen přidá řádek do `monitor_logs`, se `source = 'probe'`
(nastaví ho server, z poslaných dat se nikdy nebere). Stav monitoru,
`last_checked` a `last_details` zůstávají cronu, který uplatní údržbu,
`alert_confirm_failures` a `alert_confirm_recoveries`, notifikace a životní cyklus incidentu. `details`
výsledku se ignorují. Výsledek, jehož `status` není `up` ani `down`, se neuloží (sonda měří jen tyhle dva: její `warning` by se dostal do veřejného seznamu selhání, její `maintenance` nebo `unknown` by z naměřeného času udělal čas, který nikdo neměřil), a stejně tak výsledek
pro monitor v údržbě (`is_in_maintenance`, jak ji uplatňuje cron): cron zapisuje
okno jako řádky `maintenance` a `down` sondy v něm (503 plánované práce) by byl
výpadkem v dostupnosti i v `action=sla_report`, ke kterému nikdy nebylo
upozornění ani incident. `response_time` se ukládá v celých milisekundách
(`bk_response_ms`): chybějící hodnota nebo 0 neúspěšné kontroly je NULL a 0
u výsledku `up` (odpověď pod 1 ms) je 1 ms.

Každý řádek `monitor_logs` nese svého zapisovatele v `source` (schéma
20261101r024): `cron` (jeho vlastní kontroly, řádky údržby a `unknown` / `down`
za mlčícího agenta), `heartbeat` (vyhodnocení heartbeat monitoru cronem),
`agent` (`agent_api.php`) nebo `probe` (řádek poslaný sem). Řádek sondy je
měření: počítá se do dostupnosti (`uptime_windows`, `daily_uptime`,
`uptimePct` a `outageMinutes` v `sla_report`, odznak), do historie
(`action=events`, export CSV) i do `action=regions`. Její odezva je vzdálenost
jiného místa, takže není v žádném grafu, průměru ani percentilu odezvy:
`metric_series`, `metric_series_batch`, `metric_heatmap`, `avgMs`
v `daily_uptime`, `p50Ms` až `p99Ms` v `sla_report`, `avgLatencyMs`
v `public_status`, skóre zdraví, trend, neobvyklá hodnota i souhrn e-mailem
počítají kontroly z hostingu. Ostatní místa jsou v `action=regions`. Den
uložený před verzí 0.1.6, jehož kontroly už jsou pryč, si smíchaný průměr
nechává. Výpadek ale
nikdy nepotvrdí, nerozdělí ani mu nedá důvod: nepatří do řad pro
`alert_confirm_failures` a `alert_confirm_recoveries` ani do okna upozornění na pomalou odezvu, nezačne,
neukončí ani nerozdělí `lastOutage` a `mttrSec` v `action=sla_report` ani změnu
v časové ose monitoru, v `action=events` nikdy není `statusChange` ani jeho
`fromStatus` a neúspěšná kontrola sondy tam má `isDown` false a žádný konec
výpadku. Počet incidentů, největší incident i měsíční mapa incidentů v přehledu ji také vynechají,
stejně jako odmlku agenta kratší než `agent_offline_timeout`, o které se také nikdo nedozví.
`outageMinutes` tak může obsahovat selhání sondy, které `lastOutage` nemá.

Důvod uvedený u stavu - `detail` zjištění o stavu v `action=findings`,
diagnostika výpadků v administraci, denní připomínka, karta probíhajícího
výpadku v `action=incidents` - je zpráva nejnovějšího řádku v současném stavu
monitoru, který nezapsala sonda. Stejně tak každá „aktuální“ hodnota
z nejnovějšího řádku: odezva v `action=monitors` a `metrics.php`, kód HTTP
v `action=websites_overview` a fáze kontroly za tipy. Neúspěšná kontrola sondy
posílá dobu, kterou čekala (až 8 s), a to žádná odezva monitoru není.

Řádek z doby před schématem r024 `source` nemá (NULL) a počítá se všude jako
dřív, i řádek sondy z té doby, dokud ho 30denní logy nesmažou.

> **Stav:** měření nepocházejí z jednoho místa. Kromě hlavního serveru sem
> každých pět minut posílá výsledky Cloudflare Worker (`cloudflare-agent.js`
> v repozitáři agentů) z lokality Cloudflaru, kde zrovna běží, takže „služba je
> mrtvá" od „náš server na ni nevidí" odlišit lze. Je to jediná sonda: sonda
> GitHub Actions (`monitor.yml`) skončila 30. 10. 2026 a samostatný PHP uzel
> (`node_client.php`) je pryč také - nikdo ho nespouštěl a nesl si vlastní
> kopie kontrol. Řádky sondy GitHub si místo nechají, dokud logy nevyprší
> (30 dní). Jsou z doby před schématem r024, takže `source` nemají.

---

## Ostatní endpointy

| Endpoint | Formát | Přístup | Popis |
|---|---|---|---|
| `metrics.php?token=…` | Prometheus text 0.0.4 | token | Scrapování externím Prometheem, bez nastaveného tokenu je vypnutý. Token lze poslat i hlavičkou `Authorization: Bearer` |
| `badge.php?id=&type=` | 302 | veřejné | Zastaralý alias - přesměruje na `action=badge` (staré README embedy fungují dál) |
| `widget.php?id=` | 302 | veřejné | Zastaralý alias - přesměruje na `action=badge&type=uptime`, tedy na dostupnost za 30 dní, kterou jeho HTML karta nesla jako hlavní číslo. Iframe karty se na cizím webu nikdy neukázal (`X-Frame-Options: SAMEORIGIN`), `<img>` odznaku ano |
| `health.php` | JSON | admin nebo CLI | Kontrola úplnosti schématu databáze, toho, že config.php nic nevypisuje, a toho, že je nastavený `cron_key`. `Schema tables` a `Schema columns` jmenují každou tabulku a sloupec ze schema.sql, které databázi chybí (denní samotest cronu zapíše do logu týž seznam). Bez čitelného schema.sql neprojde ani jedna. `schema_version` neprojde, dokud uložená verze není ta, kterou čeká db.php: krok migrace skutečně selhal (kontrola ho jmenuje a db.php seznam spustí znovu 10 minut po každém neúspěšném běhu), chybí migrations.php, nebo je nahrání v půlce |
| `cron.php[?key=…]` | text | CLI nebo `cron_key` | Sběr dat, z webu jen s klíčem. Instalace, která klíč nemá, pustí volání z webu až 45 s po začátku minulého běhu (dřívější dostane 200 a neudělá nic) a `health.php` neprojde kontrolou `Cron key`. Přes web odpověď řekne jen, jak běh skončil, `200`, nebo `500`, když nešlo zkontrolovat ani jeden monitor. Co udělal s kterým monitorem, je jen ve výstupu příkazové řádky |
| `api.php?action=portal_status` | JSON | veřejné | Servery herního portálu: `teamspeak`, `minecraft` a `discord`, každý se `status` (`up` / `down` / `warning` / `maintenance`, `unknown`, když sběr dat stojí, `null`, když hru nepokrývá žádný veřejný monitor), `online` (`up` nebo `warning`, zhoršený server pořád odpovídá), `checkedAt` a `name`, k tomu `clients_online` / `clients_max`, `players_online` / `players_max` / `version` nebo `online_count` / `total_count`. Jeden monitor na hru: první podle id přesně toho typu na veřejné stránce. Počet přijde jen u serveru online a je `null`, když ho nikdo nezměřil. `total_count` je vždy `null` (widget Discordu celkový počet členů nemá). `api.php` bez akce odpovídá stejně s hlavičkou `Deprecation: @1793750400` (4. 11. 2026) a skončí chybou 400 jako každá neznámá akce, až portál bude volat `portal_status`. Selhání je `500 {"error": "overview_unavailable"}` |

---

## Zápisy: POST + CSRF

Od 2026-08 každá stav měnící akce přijímá **jen POST** (GET dostane 405)
a každý session-autentizovaný zápis musí nést CSRF token session v hlavičce
`X-CSRF-Token` (multipart formuláře mohou poslat pole `csrf_token`). Token
vrací `action=login`, `action=login_2fa` a `action=session`. Každé
přihlášení ho v session nechá, i přes OAuth. Tokenem autentizované toky
(`set_password`) a akce session teprve zakládající (`login`, `login_2fa`,
`setup`, `forgot_password`, `logout`) jsou vyjmuté. Dvě akce zapisují do
session na GET. `oauth_start` do ní dá nový `state` a poskytovatele a nahradí
tak cestu už rozběhnutou. Jako každý odkaz ho jde otevřít i z cizího webu.
Poskytovatel vrátí prohlížeč na
`oauth_callback`, který přihlásí nebo propojí poskytovatele s účtem. Místo
tokenu ho hlídá jednorázový `state` z vlastního `oauth_start` téže session
(viz Autentizace). CORS odráží jen vlastní origin - cizí origin
`Access-Control-Allow-Origin` nedostane vůbec.

Cookie session má `HttpOnly` a `SameSite=Lax`, přes HTTPS i `Secure`. db.php je
nastaví dřív, než config.php stihne session spustit, a `/status/.user.ini` je
nastaví znovu při startu PHP, takže už nezávisí na tom, jestli nasazený
config.php nese vlastní blok pro cookie.

## Verzování a stabilita

API nemá verzování v URL. Aplikace i SPA se nasazují společně, takže se
kontrakt může měnit mezi commity.

Za stabilní se dá považovat to, co používají nasazená zařízení a co se tedy
nedá změnit bez zásahu na nich:

- `agent_api.php` - běží na cizích strojích
- `node_api.php` - totéž
- `heartbeat.php` - URL je zadrátovaná v cronech
- `metrics.php` - scrapuje Prometheus

Zbytek slouží vlastnímu frontendu a mění se s ním.
