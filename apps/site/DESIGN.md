# Blood Kings Monitoring: jak vypadá web a proč

Popis webu `apps/site` (Astro, monitoring.bloodkings.eu). Tokeny a společné
třídy jsou v `src/styles/global.css`, texty ve slovnících `src/i18n/{en,cs}.ts`.

---

## 1. O co jde

Kdo na web přijde poprvé, chce vědět, co to je, co to hlídá a jak začít. Nečte,
přejíždí očima. Proto:

- Úvod má pět krátkých částí: co to je, co hlídá, co se stane při potížích,
  router a jak začít. Cokoli delšího má vlastní stránku.
- Jeden řádek je jedna věc: jméno a za ním jedna věta. Název části stojí vlevo,
  obsah vpravo, takže stránku jde přečíst po levém okraji.
- Co většina lidí nepotřebuje, je na zavřeném řádku (`Fold.astro`). Dokumentace
  se otevře jako seznam krátkých řádků, ne jako dlouhý text.
- Každá věc je na webu jednou. Návod k instalaci je na `/download/`, kam
  putují data, je v dokumentaci, plány jsou na `/changelog/#roadmap`.
- Obrázky jsou aplikace sama nad ukázkovými daty a popisek to říká. Nic se
  nekreslí ručně a nic na webu nevymýšlí čísla.
- Barvu má jen to, co se mačká, kde člověk zrovna je, a logo. Stejné pravidlo má
  veřejná stavová stránka: barvu má jen to, co teď trvá.

Web zůstává statický (Astro na Cloudflare Pages) a data mu dává worker.

---

## 2. Barvy

Web je tmavý, dokud si návštěvník nepřepne. Každý token je jednou přes
`light-dark()`, téma řídí `color-scheme` na `:root`.

| Token | Tmavé | Světlé | K čemu |
| --- | --- | --- | --- |
| `--surface-0` | `#0A0A0B` | `#FFFFFF` | stránka |
| `--surface-1` | `#121214` | `#F6F6F7` | vybraná záložka na telefonu |
| `--surface-inset` | `#0F0F11` | `#0F0F11` | příkazy, tmavé v obou tématech |
| `--text-hi` | `#ECECEE` | `#0B0D10` | nadpisy a první věta stránky |
| `--text-mid` | `#A1A1AA` | `#4A4A52` | text |
| `--text-low` | `#8D8D96` | `#5E5E66` | popisky |
| `--brand-600` | `#D62B30` | `#A30D18` | tlačítko s bílým textem (4,9:1), čára pod vybranou stránkou |
| `--brand-500` | `#E5383B` | `#C1121F` | rámeček při ovládání klávesnicí |
| `--link` | `#FF6B6E` | `#A30D18` | odkaz, vždy i podtržený |

Barva nikdy nenese význam sama, odkaz je podtržený a vybraná stránka má čáru.

---

## 3. Písmo

| Kde | Písmo |
| --- | --- |
| Nadpisy a jména řádků | Saira Condensed 600 a 800, stejné jako na bloodkings.eu |
| Text | Inter Variable |
| Příkazy | JetBrains Mono Variable |

Soubory Sairy jsou jednou, u aplikace (`apps/monitor/src/assets/fonts`), i s
licencí. Velikosti jsou plynulé přes `clamp()`, bez přepisování podle šířky.
Řádek textu má nejvýš 68 znaků. Čísla ve sloupci mají `tabular-nums`.

---

## 4. Stránky a společné části

| Adresa | Co na ní je |
| --- | --- |
| `/` | `home/Home.astro`, pět částí a tři místa s obrázky (`lib/shots.ts`) |
| `/features/` | `Features.astro`: jméno a věta na řádek, na konci co neumí |
| `/download/` | `Install.astro`: server ve čtyřech krocích (`InstallServer.astro`), pak skript na stroj (`AgentSelector.astro`) |
| `/docs/` | zavřené řádky v pěti skupinách, texty jsou přímo ve stránkách |
| `/changelog/` | `Changelog.astro`: co se chystá a pod tím vydání z GitHubu, nejnovější otevřené |
| `/privacy/` | `Privacy.astro`, jen když je vyplněný provozovatel (část 5.7) |

Stránky v `src/pages` jen vyberou jazyk, titulek a popis. Čeština má stejné
adresy pod `/cs/`. Zrušené `/about/` a `/roadmap/` přesměruje `public/_redirects`.

Odkaz s kotvou na zavřený řádek ho otevře (`lib/open-fold.ts`), `id` je proto
přímo na `<details>`. Bez skriptu fungují řádky, záložky ukážou první systém a
tlačítko „Otevřít všechno“ se nezobrazí.

Kroky pro skripty jsou kroky aplikace (`apps/monitor/src/lib/agent-install.ts`)
s `https://YOUR-DOMAIN` a `YOUR_AGENT_KEY`, nic se nestahuje ze serveru autora.
Tvrzení o PHP a o instalátoru hlídá `lib/install-server.test.ts`, celé stránky,
odkazy a staré kotvy `lib/pages.test.ts`.

### Třídy

| Třída | K čemu |
| --- | --- |
| `.page-head` | název stránky a jedna věta |
| `.part`, `.part-grid`, `.part-dense` | část stránky: název vlevo, obsah vpravo, `dense` pro krátké části pod sebou |
| `.rows` | jméno a věta na řádek (`<dl>`) |
| `.fold` | zavřený řádek |
| `.text` | běžný text |
| `.code` | příkaz, dlouhý se zalomí, „Kopírovat“ přidá `lib/copy-code.ts` |
| `.btn-primary`, `.btn-ghost` | hlavní krok a ostatní |
| `.more` | odkaz, který stojí sám |

Soubor, příkaz nebo nastavení uvnitř věty má písmo kódu. Ve slovníku stojí mezi
zpětnými apostrofy a vykreslí ho `Words.astro`.

### Obrázky aplikace

Leží v `src/assets/shots` ve dvou šířkách, u širokých i výřez pro telefon. Jsou
z aplikace nad daty z example.org a z ukázkového routeru v testech. Když se
změní vzhled toho, co ukazují, je potřeba je udělat znovu.

Obrázek, který se ukáže u sdíleného odkazu, kreslí `src/assets/og-image.html`
z téhož snímku přehledu. Postup je v jeho hlavičce, výsledek leží v `public/`
pro každý jazyk zvlášť.

### Dotyk

Na dotykové obrazovce (`@media (pointer: coarse)`) má všechno, co se mačká
samostatně, výšku aspoň 44 px. Tlačítka u sebe se na telefonu podělí o šířku.

### Pohyb

- Přechody jen na `transform`, `background-color`, `border-color` a `color`,
  nikdy `all`.
- Vše pod `@media (prefers-reduced-motion: reduce)` zkrátí na `0.01ms`.
- Hover jen v `@media (hover: hover)`, na dotyku by zůstal viset.

---

## 5. Bezpečnost a soukromí

Landing page je statický HTML — útočná plocha je malá, ale ne nulová.
Řešeno sedm konkrétních věcí:

### 5.1 Odstranění Google Fonts

`global.css` načítal fonty přes `@import url('https://fonts.googleapis.com/...')`.
Důsledky: IP adresa každého návštěvníka odchází Googlu (v EU bez souhlasu
problematické — viz rozsudek LG München 3 O 17493/20), render-blocking sériový
request a nutnost povolit `fonts.googleapis.com` + `fonts.gstatic.com` v CSP.

Zároveň to přímo odporovalo tvrzení v patičce webu: *"Bez trackerů"*.

**Řešení:** `@fontsource-variable/{inter,jetbrains-mono}` a Saira Condensed
z aplikace — fonty se bundlují do `dist/`, servírují se ze stejné origin,
`font-display: swap`.
Žádný third-party request z landing page nezbývá, dokud není zapnuté počítadlo
návštěv (část 5.7).

### 5.2 GitHub API přes worker, ne z prohlížeče

Šest míst (`index`, `about`, `changelog` × EN/CS) volalo `api.github.com`
přímo z prohlížeče návštěvníka. Problémy:

- IP návštěvníka odchází GitHubu (další nedeklarovaný third-party)
- neautentizovaný limit **60 req/h na IP** — sdílená NAT/firemní IP web rozbije
- `connect-src` v CSP by musel povolit `api.github.com`

Worker přitom seznam vydání už uměl **s tokenem a mezipamětí**, volání z
prohlížeče ho jen obcházela.

**Řešení:** všechna volání jdou na `API_ORIGIN` (`src/config.ts`, přepsatelné
přes `PUBLIC_API_ORIGIN`).
`connect-src` je tak jen `'self' https://api.bloodkings.eu`.

### 5.3 Content-Security-Policy

Astro 7 umí `security.csp` — při buildu spočítá SHA-256 hashe všech inline
skriptů a stylů a vloží je do `<meta http-equiv="content-security-policy">`.
Žádné `'unsafe-inline'`, žádné ruční udržování hashů.

```
default-src 'none'; script-src <hashes>; style-src <hashes>;
img-src 'self' data:; font-src 'self'; connect-src 'self' https://api.bloodkings.eu;
frame-ancestors 'none'; base-uri 'none'; form-action 'none'
```

`frame-ancestors` a `X-Frame-Options` v meta tagu prohlížeče ignorují —
proto jsou i v `public/_headers` (viz níže).

Se zapnutým počítadlem návštěv přibude do `script-src` jeden soubor a do
`connect-src` jedna adresa (část 5.7).

### 5.4 HTTP hlavičky (`public/_headers`)

Cloudflare Pages aplikuje soubor `_headers` z `dist/`:

| Hlavička | Hodnota | Proti čemu |
| --- | --- | --- |
| `Strict-Transport-Security` | `max-age=63072000; includeSubDomains; preload` | downgrade / SSL strip |
| `X-Content-Type-Options` | `nosniff` | MIME confusion |
| `Referrer-Policy` | `strict-origin-when-cross-origin` | únik cest v Refereru |
| `Permissions-Policy` | kamera, mikrofon, poloha, platby, USB a senzory: `()` | nechtěné API |
| `Cross-Origin-Opener-Policy` | `same-origin` | cross-window útoky |
| `Cross-Origin-Resource-Policy` | `same-origin` | vkládání našich souborů do cizích stránek |
| `X-Frame-Options` | `DENY` | clickjacking (legacy doplněk k `frame-ancestors`) |

Immutable assety (`/_astro/*`) dostávají `max-age=31536000, immutable` —
Astro je hashuje v názvu, takže je to bezpečné.

### 5.5 Worker: CORS allowlist místo `*`

`app.use('*', cors())` posílalo `Access-Control-Allow-Origin: *` na všechny
routy — kdokoli mohl API vestavět do svého webu a čerpat cizí kvótu.
Nově allowlist: produkční doména, `*.pages.dev` preview a localhost pro vývoj.

### 5.6 Worker nenačítá cizí adresy

Starý web měl zkoušečku a kvůli ní Worker uměl `/api/test?url=`: vzal libovolnou
adresu a načetl ji ze sítě Cloudflare. Komukoli tak mohl posloužit jako proxy a
hlídal ho jen seznam zakázaných cílů a limit v paměti. Nový web zkoušečku nemá,
takže dotaz zmizel celý, a s ním i `/api/stats`, `/api/contributors` a
`/api/status`, na které se už žádná stránka neptala.

### 5.7 Stránka o soukromí a počítadlo návštěv

Obojí čte `src/lib/site-facts.js` při sestavení z proměnných repozitáře (GitHub →
Settings → Secrets and variables → Actions → Variables), aby jméno a kontakt
nezůstaly v historii gitu. Dokud proměnné nejsou, je obojí vypnuté:

- `SITE_OPERATOR` a `SITE_CONTACT` (jméno a kontakt): dokud jedno chybí, stránka
  `/privacy/` ani `/cs/privacy/` se nesestaví, patička na ni neodkazuje a v
  sitemapě není.
- `SITE_ANALYTICS_TOKEN` (Cloudflare Web Analytics): dokud chybí, není ve
  stránkách žádný cizí skript. S tokenem se najednou změní skript v patičce, CSP,
  text na stránce o soukromí i věta v dokumentaci („Kam putují data“). Bez jména a kontaktu
  se web s tokenem nesestaví.

Po změně proměnných web znovu vydá ruční spuštění „Deploy to Cloudflare“.

V Cloudflaru se web zakládá volbou „Enable with JS Snippet installation“.
Automatické zapnutí vkládá skript do celé zóny, tedy i do `bloodkings.eu/app`,
kde ho nic nepopisuje. Zapnutí přímo v projektu Pages by ho do stránek vložilo
podruhé.

Vyplněný web se dá prohlédnout i místně:

```
SITE_OPERATOR='Jan Novák' SITE_CONTACT=jan@example.com SITE_ANALYTICS_TOKEN=x npm run build -w apps/site
```

---

## 6. Rozpočty

| Metrika | Cíl | Naměřeno (build) |
| --- | --- | --- |
| JS celkem | < 15 kB gzip | **3,3 kB** |
| CSS celkem | < 25 kB gzip | **6,7 kB** |
| CLS | 0 | obrázky mají `width` a `height`, písmo nadpisů se načítá předem |
| Third-party requesty | 0 | **0** — ověřeno grepem přes `dist/`, s počítadlem návštěv 1 skript a jeho hlášení (část 5.7) |
| Inline `style=` atributy | 0 | **0** (strict CSP je bez `'unsafe-inline'`) |

LCP a Lighthouse skóre je potřeba změřit na nasazené instanci — lokální build
je neumí ověřit.

---

## 7. Co zůstalo mimo rozsah

- **`apps/status`** už žádný PHP dashboard nemá: staré stránky jsou od přechodu
  na `/app` (D1) jen přesměrování, takže tokeny z části 2 sdílí web a aplikace.
- Astro hlásí při buildu varování, že Shiki používá inline styly nekompatibilní
  s CSP. Web zatím žádnou Markdown stránku nemá, takže se to neprojeví. Jakmile
  se přidá první `.md`, je potřeba přepnout `markdown.syntaxHighlight` na
  `'prism'`, jinak se zvýrazněný kód nevykreslí.
