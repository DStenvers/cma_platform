# Plan: statische klassen isoleerbaar en testbaar maken

Herschreven 29-11-2026 (v1.59.111) op basis van twee besluiten van de gebruiker:

1. **De CMA (`Cma\`) is nog niet in productie**, alleen een testsituatie. Daar mag lean-and-mean en ingrijpend worden omgevormd: echte objecten met constructors, geen terugwaartse compatibiliteitslaag binnen `Cma\`, aanroepers direct meeveranderen.
2. **De bibliotheek `App\Library`** (`Database`, `Request`, `Application`, `Cookie`, `Settings`, `Session`, `SQL`, `RecordSet`, ...) wordt door de live site `mijnrino_php` zwaar gebruikt (`Database::` ~3.700, `Request::` ~2.000 aanroepen). Die **blijft een statische facade**; er komen alleen testhulp en vervangbare toestand achter de bestaande API.

Afspraak over de opmaak: eerst het functionele plan (wat kan de ontwikkelaar na elke stap), daarna een aparte technische sectie.

---

# Deel A. Functioneel plan: wat kun je na elke stap?

In volgorde van waarde. Elke stap is op zichzelf af en terug te draaien.

| Stap | Wat je daarna kunt | Voor wie |
|---|---|---|
| **1. Een test zet en herstelt alle toestand met één regel** | `$state = TestState::snapshot(); ... TestState::restore($state);` in plaats van `ReflectionProperty` en `putenv` per test. Een vangnet-test legt de publieke API van `App\Library` vast, zodat een wijziging die de site breekt meteen rood is. | Ontwikkelaar; raakt geen productiecode |
| **2. Een CMA-onderdeel krijgt zijn verbinding, instellingen en gebruiker van buiten** | `new EmailLogService(new Context(...))`: een test geeft een eigen (stub)verbinding, eigen instellingen en een eigen gebruiker mee, zonder globale toestand te raken. Productie bouwt dezelfde objecten één keer per request met `Context::fromGlobals()`, die de bestaande `App\Library`-facade gebruikt. | Ontwikkelaar; CMA |
| **3. De CMA-services zijn gewone objecten** | `ReportStorage`, `OptionsService`, `EmailLogService`, `ReportsService`, ... worden per klasse omgevormd (`new X($context)`); de API-scripts en tools bouwen ze via de gedeelde bedrading. Geen statische aanroepen meer tussen CMA-klassen. | Ontwikkelaar; CMA |
| **4. De grote lijstdelen worden DataController + DataPresentation** | De vier lijstrenderaars worden één gegevenslaag (wat) en één presentatielaag (hoe), met vier gegevensvarianten. Zie `todo.md`. | Ontwikkelaar; CMA |
| **5. De facade-onderdelen van `App\Library` zijn vervangbaar** | `Database::useRegistry(...)`, `Settings::useSource(...)`, een vaste klok op beveiligings- en cachepaden. De statische API blijft ongewijzigd. | Ontwikkelaar; site merkt niets |
| **6. De site gebruikt de nieuwe CMA-ingangen** | De ~35 plekken in `mijnrino_php` die `Cma\` rechtstreeks gebruiken (zie sectie 3) gaan over op een vaste, kleine "site-API". Pas daarna mag de oude statische vorm in `Cma\` verdwijnen. | De gebruiker beheert de site zelf |

**Kleinste stap met de grootste winst:** stap 1 en 2. Dat zijn kleine wijzigingen die samen de meeste reflectie en `putenv` uit de tests halen en laten zien dat het patroon werkt.

**Wat bewust niet verandert:** `Str`, `Arr`, `SQL`, `SqlProcessor` en andere zuivere helpers blijven statisch. Er komt geen externe DI-bibliotheek of grote container.

---

# Deel B. Technisch plan

## 1. Huidige stand in cijfers (29-11-2026, v1.59.101; grep-tellingen, richtgetallen)

| Klasse | Statische methoden | Statische eigenschappen | Aanroepers in platform | Aanroepen in `mijnrino_php` |
|---|---:|---:|---|---:|
| `Database` | 104 | 18 | 598 in 90 bestanden | 3.134 |
| `SecurityHelper` | 49 | 9 (caches) | 381 in 101 | 14 |
| `Settings` | 14 | 5 | 237 in 60 | 6 |
| `Application` | 11 | 3 | 135 in 43 | 673 |
| `Request` | 37 | 0 | 594 in 96 | 1.829 |
| `Response` | 22 | 0 | 288 in 83 | 277 |
| `Cookie` / `Session` | 7 / 17 | 0 / 1 | 78 in 19 / 23 in 6 | 232 / – |
| `Cache` | 54 | 12 | 89 in 24 | 239 |
| `Bootstrap`, `ErrorHandler`, `Log` | 34, 57, 5 | 4, 4, 2 | – | – |
| `FormDataProvider` | 58 | 0 | 24 in 7 | – |
| `JsonFormLoader` | 46 | 4 (caches) | 147 in 36 | 1 |
| `CmaRepository` | 12 | 5 | 64 in 29 | – |
| `PerformanceLogger` | 27 | 13 | 58 in 15 | – |
| 29 Services (zonder `MigrationService`) | alle statisch (`RecordService` 26, `JsonFormService` 29, `TableService` 10) | `RecordService` 1 | – | – |
| `Str`, `Arr`, `SQL` (zuiver) | 27, 43, 33 | 0 | 35, 134, 237 | 298, 3.271, 1.406 |

`rino/website` (Classic ASP) gebruikt geen van deze klassen. Alle statische eigenschappen in de kernklassen zijn `private` of `protected`: niets van buiten leest ze rechtstreeks, dus het intern verplaatsen is voor aanroepers onzichtbaar.

**Globale toestand die geen eigenschap is**
- 116 `$GLOBALS[...]` in 16 bestanden.
- 357 `define(...)`, waarvan 311 in `cma/bootstrap.inc` (vlaggen en constanten per request).
- 48 `global $conn`/`$connrep`-plekken in 22 bestanden (`CmaRepository::openConnectionById` zet zelf `global $conn`).
- Superglobals buiten de wrappers: `$_SERVER` 132 plekken in 38 bestanden, `$_ENV` 49/18, `$_GET` 25/15, `$_POST` 13/7, `$_SESSION` 16/3, `$_COOKIE` 8/5, `$_FILES` 11/4, `$_REQUEST` 7/2.
- Tijd: 220 aanroepen van `time()`, `date()` en `microtime()` in helpers en klassen.

**Testlast nu** (219 testbestanden)
- 20 bestanden zetten toestand terug met `ReflectionProperty`, 38 plekken: `Server` (10), `Database` (10), `Email` (4), `Profiler`, `Debug`, `Bootstrap` (elk 2), `SecurityHelper` (2), `FormTemplate`.
- 10 bestanden gebruiken `putenv`, 8 `Settings::reset()`, 26 `StubConnection`, maar slechts 3 `Database::initConnections`.
- Voorbeeld: `DatabasePersistentAccessTest` haalt vijf `Database`-velden leeg via reflectie in `setUp` en zet ze in `tearDown` terug.

**Seams die er al zijn**
- `Database::initConnections(array)`: verbindingen per naam configureren.
- 21 van de 83 `Database`-methoden nemen al een connection als parameter, en `openRS`, `query` en `fetchOne` hebben een optionele `$connection`.
- `StubConnection extends PDO` is een bruikbaar dubbel.
- `Settings::reset()` bestaat. `Database` en `SecurityHelper` hebben geen reset.

## 2. Twee groepen met een verschillend risico

| Groep | Wie gebruikt het | Aanpak |
|---|---|---|
| **`Cma\` (CMA)**: `cma/classes`, `Services`, `cma/api`, `cma/tools` | Alleen de CMA zelf, plus de ~35 plekken van de site (sectie 3) | **Lean omvormen**: objecten met constructors, geïnjecteerde `Context`, aanroepers in dezelfde commit meeveranderen. Geen compatibiliteitslaag binnen `Cma\`. |
| **`App\Library` (bibliotheek)** | De live site, ~11.000 aanroepen | **Facade houden**: dezelfde statische methoden, met toestand in vervangbare objecten erachter (`ConnectionRegistry`, `SettingsSource`, `RequestContext`, `Clock`). Niets aan de publieke API veranderen. |
| **Zuiver** (`Str`, `Arr`, `SQL`, `SqlProcessor`, `Html`, `Regexp`) | Overal | Niet aanraken. |

## 3. Wat de site van `Cma\` gebruikt (exacte inventaris)

Gemeten in `/mnt/c/repos/adam/mijnrino_php` buiten `vendor` en `cma`; `rino/website` gebruikt niets van `Cma\`. Deze oppervlakte moet blijven werken totdat de gebruiker de site zelf bijwerkt:

| Plek in `mijnrino_php` | Gebruikt | Hoe geladen |
|---|---|---|
| `config/page_roles.php:428,461` (`page_role_cma_klasse()` r. 440-448) | `\Cma\SecurityHelper::isAdmin()`, `::isLoggedIn()` | `require_once cma/classes/SecurityHelper.php` rechtstreeks, zonder autoloader |
| `profiel/profile-edit.php:81-86` | `\Cma\SecurityHelper::isLoggedIn()` | idem (`require_once $helperPad`) |
| `profiel/reset-password-request.php:54-59` | `\Cma\SecurityHelper::isLoggedIn()` | idem |
| `src/pagina/beheer/sso_beheer.php:30` | `\Cma\SecurityHelper::getCurrentUserName()`, `::getCurrentUserId()` | via de CMA-bootstrap |
| `src/sync/sync_shared.inc:72` | `\Cma\SecurityHelper::isAdmin()` | `class_exists` |
| `src/ajax/grant_page.php` | `\Cma\SecurityHelper::isAdmin()` (de enige poort) | idem |
| `src/global_functions.php:240-247` (`cma_form_json_naam`) | `\Cma\JsonFormLoader::getFormNameBySourceId($id)` | `require_once cma/classes/JsonFormLoader.php` rechtstreeks |
| `src/includes/notfound_lookup.inc:36-38` | `\Cma\Services\DirectoryUrlService::resolve($path)` | `class_exists` |
| `data/migrations/0.24.0_locatie_tonen.php:36` | `\Cma\Services\SystemSettings::updateEnvSetting($k,$v)` | via `cma/bootstrap.inc` |
| **`src/helpers/Bootstrap.php:602-613` (App\Library zelf, dus ook op de site)** | `\Cma\Services\EmailLogService::log($data)`, de mail-hook (`Email::$afterSend`) | `require_once cma/classes/Services/EmailLogService.php` rechtstreeks, zonder CMA-bootstrap |
| `_bootstrap.php:635-637` | `Cma\CmaRepository` (laadt het bestand voor `cma_connect.inc`) | `require_once` rechtstreeks |

**Gevolg voor het plan.** De site laadt `SecurityHelper.php`, `JsonFormLoader.php` en `CmaRepository.php` met `require_once`, zonder `cma/autoload.php` (op een front-endverzoek is `cma/bootstrap.inc` niet geladen). Elk van die bestanden mag dus alleen leunen op `App\Library` en op wat het zelf laadt. Daarom:

- Deze zes klassen (`SecurityHelper`, `JsonFormLoader`, `CmaRepository`, `DirectoryUrlService`, `SystemSettings` en `EmailLogService::log`) zijn de **site-API**. Hun publieke statische methoden (hierboven) blijven bestaan en blijven delegeren, ook als erachter objecten komen.
- Hun bestanden laden `cma/autoload.php` zelf (idempotent, geen afhankelijkheden), zodat de site de handmatige `require_once`-bochten kan laten vallen en een afhankelijkheid van een andere `Cma\`-klasse (nu bijvoorbeeld `SecurityHelper` naar `Services\PerformanceLogger`, `JsonFormLoader` naar `Services\Logger`) ook zonder bootstrap werkt.
- Een test (`SiteApiSnapshotTest`) legt die tien aanroepvormen vast.

## 4. Seams voor `Cma\`: de `Context`

Eén klein object per request bundelt wat `Cma\`-klassen nu uit globale toestand halen:

- `connections`: `get(string $naam): PDO` en `forForm(int $databaseId): PDO` (vervangt `Database::getConnection(...)` en `CmaRepository::openConnectionById` met `global $conn`);
- `settings`: `get(string $sleutel): mixed`;
- `identity`: `userId()`, `isAdmin()`, `rightsFor($form)` (vervangt `SecurityHelper::` in services);
- `clock`: `now(): int`;
- `request`: alleen waar een service nu `Request::` leest.

`Context::fromGlobals()` bouwt hem uit de bestaande statische facade (productie, geen gedragswijziging); `Context::forTest([...])` uit stubs. Services krijgen hem in de constructor: `new OptionsService($context)`. Geen container: `cma/api/*.php` en `cma/tools/*.php` bouwen hem één keer bovenaan en geven hem door.

Dit is bewust klein: vier à vijf kleine interfaces of closures, geen reflectie, geen autowiring. De bestaande `StubConnection` is het testdubbel.

## 5. Fasering

Elke stap: klein, getest (volledige suite, `SqlParserTest`, PHPStan in de CI), gepusht, met versiebump en documentatie. De negen klassen waarvoor een andere agent tests schrijft (`ReportExporter`, `ListService`, `ProcessRunner`, `DatabasesService`, `FormMetadataService`, `GoogleOAuth`, `HttpClient`, `LibUpload`, `Llm`) worden pas omgevormd nadat hun testbestand op `origin/main` staat.

### Stap 1. Testhulp en API-vangnet (geen productiecode)
- `cma/tests/TestState.php`: `snapshot()`/`restore()` van de statische toestand van `Database`, `Settings`, `Server`, `Email`, `Profiler`, `Debug`, `Bootstrap`, `SecurityHelper`, `FormTemplate`, `JsonFormLoader`, `CmaRepository`, `PerformanceLogger` en `RecordService` (lijst van velden per klasse, via reflectie, alleen voor tests).
- `PublicApiSnapshotTest` + fixtures: de publieke statische API van de `App\Library`-facade en van de site-API-klassen. Een verwijderde of hernoemde methode is rood.
- Risico nihil, terugdraaien = tests terugzetten.

### Stap 2. `Cma\Context`
- Nieuw: `Cma\Context` met `fromGlobals()`/`forTest()` en de kleine onderdelen uit sectie 4. Eerst alleen `connections`, `settings`, `identity`, `clock`.
- Test: `ContextTest` (productiebedrading delegeert naar de facade, testbedrading raakt geen globale toestand).
- Geen bestaande klasse verandert nog.

### Stap 3. Pilots: `ReportStorage` en `EmailLogService`
- `ReportStorage` (13 statische methoden, geen afhankelijkheden behalve een map en `time()`): wordt een instantie met `string $dir` en klok. Aanroepers: `cma/api/report-save.php` (7), `report-export.php`, `report-designer.php`. De statische `useDirectory()` vervalt; zijn tests gaan over op `new ReportStorage($tmp)`.
- `EmailLogService` (7 methoden, `Database`, `SecurityHelper`, `Settings`): wordt een instantie met `Context`. Bewijst het patroon voor een klasse met een databaseverbinding.

### Stap 4. Doorpakken per service, op volgorde van risico
Eerst klassen met weinig aanroepers en goede tests: `OptionsService`, `ReportsService`, `LoginCodeService`, `SsoService`, `UserPreferences`, `MenuService`, `SystemSettings` (site-API: statische facade blijft), `DirectoryUrlService` (site-API), `ConfigLoader`, `Logger`. Daarna `RecordService`, `ListServiceHelper`, `TreeService`, `JsonFormService`. Elke stap een eigen commit; de snapshottests van de lijstrenderaars blijven groen.

### Stand van de uitvoering (29-11-2026)

| Stap | Stand | Versie |
|---|---|---|
| 1. `TestState`, `PublicApiSnapshotTest` | **Klaar** | 1.59.113 |
| 2. `Cma\Context` (verbinding, formulierverbinding, instelling, gebruiker, gebruikersgegevens, `Application`, klok) | **Klaar** | 1.59.113, 1.59.116 |
| 3a. `ReportStorage` als object (`new ReportStorage($dir, $klok)`, `forSite()`) | **Klaar** | 1.59.115 |
| 3b. `EmailLogService` als object op een `Context` (`log()` blijft de statische ingang van de mail-hook) | **Klaar** | 1.59.116 |
| 4a. `ReportsService` als object (`new ReportsService($pad)`, `forSite()`), eerste tests ervoor | **Klaar** | 1.59.117 |
| 4b. `UserPreferences` als object op een `Context`, met `UserPreferencesTest` | **Klaar** | 1.59.119 |
| 4c. `BaseFormService` en de zeven lijst-/recordservices (`ListService`, `OptionsService`, `RecordService`, `JsonFormService`, `TreeService`, `SubformService`, `TableService`) als objecten op een `Context`, met `Context::service()` en `Context::memo()`, snapshottests voor `TableService` en `SubformService` vooraf | **Klaar** | 1.59.134 e.v. |

**Snelheid.** Gemeten met een microbench (PHP-CLI, 100.000 keer): `Context::fromGlobals()` kost 0,39 microseconde, de gememoriseerde `Context::current()` en `ReportsService::forSite()` 0,02 microseconde. De omgevormde klassen raken geen bootstrap of verbinding-opbouw; een request bouwt een `Context` alleen waar een omgevormde service wordt gebruikt. Er is dus geen meetbare invloed op de ~20 ms van een API-aanroep.

**Wat de uitvoering liet zien**

1. **`BaseFormService` is de spil.** Zeven services (`JsonFormService`, `RecordService`, `OptionsService`, `ListService`, `TreeService`, `SubformService`, `TableService`) erven er hun beschermde statische hulpmethoden van (`getFormDef`, `getConnection`, `getUserId`, `getAccessLevel`, `canRead`, `canWrite`, `error`, `success`, `checkFormAccess`, `requireForm`, ...). Een van die zeven als instantie omvormen zonder de basis kan niet schoon: dan blijft de basis statisch en leunt de instantie weer op globale toestand. De basis moet dus **met de zeven tegelijk** een instantie met `Context` worden. Dat is één samenhangende stap met een eigen commitreeks, en pas verantwoord als `ListService` zijn tests heeft (die staan nog niet op `origin/main`) en `SubformService` en `TableService` snapshottests hebben.
2. **App\Library roept `Cma\` aan.** `src/helpers/Bootstrap.php:602-613` roept `\Cma\Services\EmailLogService::log($data)` aan (de mail-hook), ook op de site. Dat is site-API geworden (in de snapshot en in sectie 3).
3. **`LoginCodeService`** (inlogcode per mail) is geen kandidaat voor de eerste ronde: hij raakt `SecurityHelper::startSession` en cookies, dus de beveiligingsgrens (zie stap 6).
4. **De `forSite()`-bedrading is bewust een kleine statische fabriek per klasse** (één instantie per request waar een bestand of cache gedeeld moet worden, zoals `ReportsService`). Dat is de bedrading, geen logica; tests bouwen zelf een instantie.

### Stap 5. Lijstrenderaars: DataController en DataPresentation

**Uitgangspunt na stap 4c.** `TableService`, `SubformService`, `TreeService` en `JsonFormService` zijn objecten op een `Context` en staan allemaal onder een snapshottest (`TableRenderSnapshotTest`, `SubformRenderSnapshotTest`, `TreeRenderSnapshotTest`, `ListRenderSnapshotTest`, `RowRenderSnapshotTest`, `SaveRecordSnapshotTest`). Dat is het vangnet voor de splitsing uit `todo.md`.

**Voorgestelde snede (nog niet uitgevoerd).**
- `ListDataSource` (de *DataController*): geeft rijen, kolommen, rechten, paginering en filtermodus voor één lijst; geen HTML. Vier implementaties: tabel (JSON-formulier), tabel (numeriek formulier), subformulier en boom.
- `ListPresenter` (de *DataPresentation*): maakt uit die gegevens HTML (de `lib-table`-wikkel, rijen, cellen per veldtype) of JSON voor `lib-data-table`.
- De gedeelde cel- en rijopmaak (`renderTableCell`, `getRowHtml`, de `lib-table`-kop) verhuist eerst naar de presenter; dat is de grootste winst en de snapshots bewaken het.
- Volgorde: eerst de cel-/rijopmaak (byte-voor-byte gelijk), dan `TableService`, dan `SubformService`, dan `TreeService`, ten slotte `JsonFormService::getTableHtml`.

**Een bevinding die hierbij hoort.** De *numerieke* formulierpaden (`TableService::getTableHtml(int)`, `RecordService::getRecord(int)`, `TreeService::getTreeHtml(int)`, bereikbaar via `form_list.php?formId=`) waren stuk: ze riepen `Database::getLastConnectionStatus()` aan, dat nooit heeft bestaan, en `TableService` las `$formResult['rights']` terwijl `requireForm()` `accessLevel` geeft. Dat is hersteld en nu vastgelegd in snapshots. Alle live aanroepen (`form_api.php`) gebruiken JSON-formuliernamen. Beslissing voor de gebruiker: de numerieke paden **verwijderen** (kleiner: circa 800 regels in `TableService`, `RecordService::getRecord`, `TreeService`, `SubformService`) of **behouden** voor `form_list.php?formId=`. Aanbeveling: verwijderen zodra bevestigd is dat niets meer met een numeriek formulier-id aanroept.

### Stap 6. `FormDataProvider`, `JsonFormLoader`, `SecurityHelper`
De grootste en meest gebruikte klassen. `SecurityHelper` en `JsonFormLoader` zijn site-API: hun statische ingangen blijven als dunne facade; de logica gaat naar een instantie. `SecurityHelper` raakt inloggen en rechten: tweede review en een Cypress-run op inloggen en rechten nodig.

### Stap 7. `App\Library`-seams (facade blijft)
`ConnectionRegistry` achter `Database`, `SettingsSource` achter `Settings`, `RequestContext` achter `Request`/`Cookie`/`Session`/`Server`, `Clock` op beveiligings- en cachepaden. Pas als `Cma\` het gebruikt; dan zijn ze direct nuttig. Meting vóór en na met `scripts/perf_phases.php` en dezelfde burst als bij de `DB_PERSISTENT`-meting (`init` 21 ms, `record` 14 ms): geen merkbare verandering.

## 6. Samenloop met lopende zaken

| Onderwerp | Advies |
|---|---|
| Tests voor de negen onbedekte klassen (andere agent) | Pas aanraken als hun testbestand er staat (`git log origin/main -- cma/tests/<Naam>Test.php`). |
| Cypress-reparaties (andere agent) | Blijf uit `cma/cypress`. |
| `strict_types` | Nieuwe bestanden hebben het; `Database`, `Settings`, `Request`, `SecurityHelper` pas na stap 7. |
| PHPStan-baseline | Per stap regenereren; de baseline mag kleiner worden. |
| Autoloader (`cma/autoload.php`) | Eén klasse per bestand; een bestand met meer klassen hoort in `CMA_CLASSMAP`. |
| CI: dubbele `handleGet`/`handleSave`/`handleDelete` in `cma/api` | Hoofdsessie repareert; laat die namen met rust. |

## 7. Onzekerheden
- Aantallen zijn grep-tellingen.
- De snelheidsimpact van de `Context` is niet gemeten; verwacht verwaarloosbaar (één object per request, geen reflectie). Meten bij stap 2 en 7.
- Stap 6 (`SecurityHelper`) raakt de beveiligingsgrens: pas na een volledige testrun en een Cypress-run op een testsite.

---

# Wat de site later moet aanpassen (door de gebruiker, in `mijnrino_php`)

Niets hiervan is nu nodig; het blijft werken door de site-API (sectie 3). Pas als de CMA live gaat of de statische vormen verdwijnen:

1. `config/page_roles.php:440-448`, `profiel/profile-edit.php:81-85`, `profiel/reset-password-request.php:54-58`: de handmatige `require_once ... /cma/classes/SecurityHelper.php` mag vervallen zodra het bestand zelf `cma/autoload.php` laadt (stap 6); `class_exists('\Cma\SecurityHelper')` blijft werken.
2. `src/global_functions.php:240-247`: idem voor `JsonFormLoader.php`.
3. `_bootstrap.php:635-637`: idem voor `CmaRepository.php`.
4. Geen enkele aanroepvorm uit sectie 3 verdwijnt zonder voorafgaande melding in dit plan.

# Beslissingen die nog bij de gebruiker liggen

| # | Vraag | Aanbeveling |
|---|---|---|
| 1 | Mag `SecurityHelper` (stap 6) pas na een Cypress-run op inloggen en rechten worden omgevormd? | Ja. |
| 2 | Moeten de vijf site-API-klassen hun eigen `autoload.php`-require krijgen (zodat de site zijn `require_once`-bochten kan laten vallen)? | Ja, in stap 6; het is gedragsgelijk. |
| 3 | `global $conn` (48 plekken) laten verdwijnen binnen `Cma\`? | Ja, vanzelf in stap 3-4 via `Context::connections`. |
| 4 | Komt er ooit een deprecatie op de `App\Library`-facade? | Nee in dit plan. |
