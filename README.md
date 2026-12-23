# ADT Codeception Playwright

Modul Codeception pro testy v prohlížeči přes Playwright a server, přes který modul prohlížeč řídí.

```
composer require --dev adt/codeception-playwright
```

Modul posílá akce (`amOnPage`, `click`, `see` …) po HTTP serveru `server.js`, ten je provádí helperem Playwright
z [codeceptjs](https://codecept.io/helpers/Playwright/). Prohlížeč tak běží v kontejneru serveru s předinstalovanými
prohlížeči a PHP kontejner aplikace žádný nepotřebuje.

Vychází z [codeception/module-playwright](https://github.com/Codeception/module-playwright) 0.2.0 (MIT), který
není udržovaný a má chyby, se kterými se nedá žít:

- deprecations PHP 8.2+ (dynamická vlastnost `$currentTest`) a 8.5 (`curl_close()`) - s
  `convert_deprecations_to_exceptions` spadne každý test před prvním krokem,
- server v hooku `failed` u testu, o kterém neví, spadne na `Cannot read properties of undefined (reading 'artifacts')`
  a tahle hláška zakryje skutečnou chybu testu,
- hook `before` propadá do `failed` a každý test začíná pokusem o screenshot neexistující stránky,
- chybu serveru s HTTP 400 (neinicializovaný server, neplatný požadavek) modul tiše ignoruje,
- prohlížeč předchozího běhu zůstává v kontejneru serveru běžet.

## Server

Server je ve stejném repozitáři (`package.json`, `server.js`). Image serveru stojí na image Playwrightu, který má
prohlížeče předinstalované - verze balíčku `playwright` musí být stejná jako verze image, jinak start prohlížeče
skončí na `Executable doesn't exist at /ms-playwright/...`. Proto `overrides`.

`docker/playwright/package.json`:

```json
{
  "private": true,
  "dependencies": {
    "adt-codeception-playwright": "https://github.com/AppsDevTeam/codeception-playwright/archive/refs/tags/v1.1.0.tar.gz"
  },
  "overrides": {
    "playwright": "1.64.1"
  }
}
```

Tarball tagu místo `github:` - lockfile pak má URL s hashem obsahu a build nepotřebuje git ani přístup přes SSH.

`docker/playwright/Dockerfile`:

```dockerfile
FROM mcr.microsoft.com/playwright:v1.64.1-noble
WORKDIR /opt/playwright-server
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --no-audit --no-fund
CMD ["/opt/playwright-server/node_modules/.bin/codeception-playwright-server"]
```

Server poslouchá na portu 8191 (proměnná `PORT`), `GET /` vrací stav pro healthcheck. Kontejner potřebuje `init: true`
(tini sklízí procesy zavřených prohlížečů) a stejnou cestu k výstupu testů (`tests/_output`) jako PHP kontejner -
screenshoty selhaných testů zapisuje server.

## Konfigurace suity

```yaml
modules:
    enabled:
        - \ADT\Codeception\Playwright:
            url: https://app.example.com
            pw_server: http://playwright:8191
            ignoreHTTPSErrors: true
```

| Volba | Výchozí | |
|---|---|---|
| `pw_server` | `http://localhost:8191` | adresa serveru |
| `pw_debug` | `false` | vypisuje komunikaci se serverem (`--debug`) |
| `pw_timeout` | `600` | timeout jednoho požadavku na server v sekundách |
| `failOnConsoleErrors` | `true` | chyba v konzoli prohlížeče po kroku krok shodí |
| `shardCookieUrls` | `[]` | další hosty aplikace pro cookie `test_shard` |

Ostatní volby (`url`, `browser`, `show`, `timeout`, `ignoreHTTPSErrors`, `emulate`, `video` …) dostane helper
Playwright z codeceptjs, význam je v [jeho dokumentaci](https://codecept.io/helpers/Playwright/#configuration).
`show` je proti codeceptjs výchozí `false` - server běží v kontejneru bez displeje.

## Chyby v konzoli prohlížeče

Krok, po kterém prohlížeč hlásí chybu v konzoli (porušení CSP, zdroj s 404 nebo 500) nebo nezachycenou výjimku
skriptu (i odmítnutý Promise bez `catch`), test shodí. PhpBrowser CSP nevyhodnocuje ani nenačítá zdroje stránky, zablokovaný skript nebo chybějící soubor by jinak
prošel bez povšimnutí. Po kroku, který selhal sám, se konzole jen vyprázdní - chyba konzole bývá jeho důsledkem
a zakryla by tu jeho. Kontrola jde vypnout volbou `failOnConsoleErrors` a zavolat ručně (`$I->dontSeeConsoleErrors()`).

Chybu, kterou test vyvolává schválně (odepřený přístup 403, neexistující záznam 404), ohlásí regexem (text chyby
s URL zdroje, u výjimky `Nezachycená výjimka: TypeError: …`) před krokem, ve kterém nastane:

```php
$I->expectConsoleError('~status of 403~');
$I->amOnPage('/admin/settings');
```

Očekávání platí do kroku, ve kterém chyba nastane (navigace po kliknutí ji může nahlásit až během čekání v dalším
kroku), a do konce testu nastat musí - jinak test spadne, i když všechny kroky prošly (v průběžném výpisu je u něj
ještě ✔, selhání je v souhrnu). Jiná chyba krok shodí dál. Každé volání = jeden výskyt.

Manifest ani ikony z `<head>` headless prohlížeč nestahuje, jejich 404 v konzoli není - ověří je
`$I->seeHeadLinksLoad()`.

## waitForJS a CSP

`waitForFunction` Playwrightu výraz po prvním nesplněném vyhodnocení opakuje přes eval ve stránce, což CSP bez
`'unsafe-eval'` zablokuje. `waitForJS` s výrazem v řetězci proto opakuje `executeJS` (page.evaluate přes CDP, na
který se CSP nevztahuje) po 100 ms do vypršení (výchozí 1 s):

```php
$I->waitForJS('window.ready === true', 5);
```

## Souběžné části suity

Proces s proměnnou `TEST_SHARD=<i>` (část suity puštěná souběžně, např. `TEST_SHARDS_<Suite>` adt/make) jede přes
server `<host>_<i>` z `pw_server` (`http://playwright_1:8191`) - server drží jediný prohlížeč a souběžné běhy by si
ho přebíraly. Před každým testem a po `clearCookie`/`resetCookie` modul nastaví cookie `test_shard=<i>`, podle které
aplikace vybere data části (adt/configurator `testShardSuffix`). Cookie patří jednomu hostu: dostane ji `url` suity
a adresy z `shardCookieUrls`.

## Přechod z codeception/module-playwright

- v suitě `\ADT\Codeception\Playwright` místo `Playwright`, `codeception/module-playwright` z `composer.json` pryč,
- v image serveru závislost `adt-codeception-playwright` místo `codeception-module-playwright` a příkaz
  `codeception-playwright-server`,
- `timeout` už není timeout HTTP požadavku na server (byl v sekundách, ne v ms) - na to je `pw_timeout`,
- chyba akce (nenalezený prvek, nesplněná podmínka) je dál `AssertionFailedError`, chyba serveru (neinicializovaný
  server, neznámý příkaz, selhaný hook) `ModuleException`.

## Vývoj

```
make test    # server, testovací aplikace a codecept v dockeru (tests/docker-compose.yml)
make down
```

Testy jedou na PHP z image `composer:2` s `convert_deprecations_to_exceptions`, deprecation modulu je tedy shodí.
Image serveru v testech instaluje balíček zabalený z pracovní kopie stejně jako projekt z tagu. Suita `Failing` má
spadnout - `tests/run-failing.sh` kontroluje, že na svých chybách, ne na chybě modulu nebo serveru.

Vydání: verze v `package.json` stejná jako tag, tag `vX.Y.Z` a GitHub release - Packagist i image projektů berou tag.
