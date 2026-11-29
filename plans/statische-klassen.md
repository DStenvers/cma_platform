# Plan: statische klassen isoleerbaar en testbaar maken

Stand: 29-11-2026, gebaseerd op `origin/main` (v1.59.101). Alle aantallen komen uit grep en de code; ze tellen ook commentaar en strings mee en zijn dus richtgetallen (± enkele procenten).

## Samenvatting en aanbeveling

Het probleem is niet dat methoden `static` zijn, maar dat er **globale toestand** achter zit: verbindingen, instellingen, de ingelogde gebruiker, het request en caches. Een test kan die toestand nu alleen vervangen met reflectie (20 testbestanden, 38 plekken) of met `putenv`.

**Aanbeveling:** laat de statische API van `Database`, `SecurityHelper`, `Settings`, `Request` en de rest **ongewijzigd bestaan als facade**, en haal de toestand erachter in één klein, vervangbaar object per onderwerp (verbindingen, instellingen, request, identiteit, tijd). Begin met een testhulp en een API-snapshot, die niets aan het productiegedrag veranderen. Geen volledige dependency injection: de sites roepen `Database::` 3.134 keer rechtstreeks aan en dat mag niet breken.

Vier dingen heb ik niet gemeten en benoem ik hieronder: de snelheidsimpact (verwacht verwaarloosbaar, meetbaar met de bestaande fasetiming), het exacte aantal aanroepers (grep), de samenloop met `strict_types`, en of de sites ergens op de interne toestand leunen (de statische eigenschappen zijn overal `private`/`protected`, dus waarschijnlijk niet).

---

# Deel A. Functioneel plan: wat kun je na elke stap?

In volgorde van waarde. Elke stap is op zichzelf af en terug te draaien; je kunt na elke stap stoppen.

| Stap | Wat je daarna kunt | Wat het productiegedrag doet |
|---|---|---|
| **1. Een test zet en herstelt alle toestand met één regel** | Een test schrijft `$state = TestState::snapshot();` en `TestState::restore($state);` in plaats van reflectie en `putenv`. Eén plek kent de lijst van toestandsvelden. Een test dat de publieke API van de kernklassen vastlegt, vangt per ongeluk gebroken sites op. | Niets: alleen testcode. |
| **2. Een test geeft een eigen database mee** | `Database::useRegistry(ConnectionRegistry::fromArray(['data' => $stub, 'users' => $stub]))`; alle code die `Database::getConnection('data')` aanroept, krijgt de stub. De 18 losse eigenschappen van `Database` zitten in één object. | Hetzelfde: de statische API blijft werken en delegeert. |
| **3. Een test of tool geeft eigen instellingen mee** | `Settings::useSource(new ArraySettingsSource([...]))` in plaats van `putenv` en `Settings::reset()`. Instellingen komen uit de omgeving of uit een array. | Hetzelfde standaard (omgeving en `.env`). |
| **4. Een test geeft een eigen gebruiker en request mee** | `SecurityHelper` en `Request` lezen via één `RequestContext` (cookies, server, get, post, files, tijdstip) en één `Identity`. Een test zegt "dit is gebruiker 7 met deze rechten" zonder cookies en users-database. De 132 verspreide `$_SERVER`-plekken lopen via de wrapper. | Hetzelfde: de context wordt standaard uit de superglobals gevuld. |
| **5. Tijd is vervangbaar waar het ertoe doet** | Vervaltijden, tokens, cache-TTL's, de CSRF-controle en de onderhoudsvlag zijn deterministisch te testen met een vaste klok. Niet alle 220 `time()`-plekken, alleen de gedragsbepalende. | Hetzelfde. |
| **6. Nieuwe en gesplitste services zijn gewone objecten** | Code die nieuw wordt (zoals de gedeelde tabelrenderer van de lijstopdeling) krijgt een constructor met een verbinding en een context. Het statische deel van de oude service delegeert ernaar. Geen bulk-omzetting. | Hetzelfde. |
| **7. (Later, apart besluit)** Opruimen van `global $conn` en deprecaties | De 48 `global $conn/$connrep`-plekken in 22 bestanden verdwijnen intern. Een deprecatie op de statische API komt pas na een paar releases. | Hetzelfde voor sites. |

**Kleinste stap met de grootste winst:** stap 1 en 2. Dat zijn twee klein te reviewen wijzigingen, en ze halen samen de meeste reflectie en `putenv` uit de tests.

---

# Deel B. Technisch plan

## 1. Huidige stand in cijfers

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

## 2. Wat is het probleem en wat niet

| Hoort bij | Voorbeelden | Aanpak |
|---|---|---|
| **Blijft statisch** (zuiver, geen toestand) | `Str`, `Arr`, `SQL` (post*, `SqlTranslator`), `SqlProcessor`, `Html`, `Regexp`, de zuivere delen van `Date`/`Encryption` | Niets doen. Dit is het grootste deel van de 3.271 `Arr`- en 1.406 `SQL`-aanroepen in de sites. |
| **Toestand die vervangbaar moet zijn** | Verbindingen (`Database`), instellingen (`Settings`, `Application`), request en sessie (`Request`, `Cookie`, `Session`, `Server`), identiteit (`SecurityHelper`), tijd, cache-backend (`Cache`) | De toestand in een object; de statische klasse is de facade. Dit plan. |
| **Toestand die alleen resetbaar moet zijn** | Diagnostiek en statistiek: `Database::$stats`, `$errors`, `$lastSQL`, `PerformanceLogger::$timers`/`$buckets`, `Log::$fileHandle` | Eén `reset()`; niet vervangbaar. |
| **Caches** | `SecurityHelper` (9), `JsonFormLoader` (4), `RecordService::$fieldIndexCache`, `CmaRepository` (5) | Resetbaar via de testhulp (stap 1). Pas later achter `Cache`. |
| **Services** (`RecordService` e.d.) | 29 statische klassen | Worden vanzelf testbaar zodra de seams eronder zitten. Alleen nieuwe of gesplitste code wordt een instantie (stap 6). |

## 3. Opties en afweging

| Optie | Omschrijving | Voor | Tegen |
|---|---|---|---|
| **A. Alleen seams** | Per klasse een setter, reset of interface; de statische API blijft. | Kleinste stap, nul breuk. | 30 losse seams blijven los; geen eenduidige "context" voor een test. |
| **B. Een per-request context achter statische facades** | Eén object (`Runtime`/context) bundelt verbindingen, instellingen, request, identiteit en klok. De statische klassen lezen daaruit. | Eén plek om te vervangen. Geen aanroeper verandert. Past bij een systeem dat per request opstart. | Een service-locator in een mooi jasje; nieuwe code kan de context overal oppakken. |
| **C. Volledige dependency injection** | Constructors overal, een container. | Zuiverst. | Ruim 2.300 methoden en 3.134 sites-aanroepen om te herschrijven; de sites breken. Niet haalbaar zonder bevriezing. |

**Aanbeveling: A en B gecombineerd**, in kleine delen. Elke seam (stap 2–5) krijgt een eigen klein object, en één `Runtime::current()` houdt ze samen zodat een test ze in één keer vervangt. De statische API blijft volledig bestaan.

## 4. Fasering

### Fase 1. Testhulp en API-snapshot

- **Doel:** één snapshot/restore van alle statische toestand en een vangnet tegen onbedoelde API-breuk.
- **Bestanden:** nieuw `cma/tests/TestState.php` (lijst van toestandsvelden per klasse, via reflectie, alleen in tests); een snapshot van de publieke statische API van `Database`, `SecurityHelper`, `Settings`, `Request`, `Response`, `Cookie`, `Session`, `Application`, `Cache` (naam en parameters, in een fixture). Daarna 20 testbestanden omzetten naar `TestState`.
- **Tests:** de API-snapshot zelf; bestaande tests blijven groen.
- **Risico:** nihil. Productiecode verandert niet.
- **Terugdraaien:** de tests terugzetten.
- **Omvang:** klein (circa 2 nieuwe bestanden, 20 wijzigingen in tests).

### Fase 2. Verbindingen in één object (`ConnectionRegistry`)

- **Doel:** de 18 statische eigenschappen van `Database` die over verbindingen gaan (`connData`, `connRep`, `namedConnections`, `namedConnectionDsns`, `openedDsns`, `nativeOdbcConnections`, `connectionAliases`, `connectionConfigKeys`, `enablePooling`, `odbcMode`) in een instantie, bereikbaar via `Database::registry()`; de statische methoden delegeren. De diagnostische velden (`stats`, `errors`, `lastError`, `lastSQL`) blijven resetbaar.
- **Bestanden:** `src/helpers/Database.php` (3.500 regels, 104 methoden; alleen de toegang tot de eigenschappen verandert), nieuw `src/helpers/ConnectionRegistry.php`; `DatabaseRelease` gebruikt `Database::namedConnectionDsns()`: die accessor blijft.
- **Tests:** `DatabasePersistentAccessTest` en `DatabaseReleaseTest` verliezen hun reflectie; nieuwe test dat `useRegistry()` alle `getConnection`-aanroepen onderschept; de persistente en niet-persistente paden blijven identiek.
- **Risico:** middel. `Database` is het meest gebruikte onderdeel. Beperk het tot een verplaatsing, geen gedragswijziging.
- **Performance:** één extra property-lookup per `getConnection`. Meet met de fasetiming (`scripts/perf_phases.php`) en dezelfde burst als bij de `DB_PERSISTENT`-meting (`init` 21 ms, `record` 14 ms): geen merkbare verandering toegestaan.
- **Terugdraaien:** één commit; de statische API is hetzelfde.
- **Omvang:** middel (1 groot bestand, 1 nieuw).

### Fase 3. Instellingen en omgeving

- **Doel:** `Settings` krijgt een bron (`SettingsSource`: omgeving/`.env` als standaard, array voor tests); `Application::get/set` idem.
- **Bestanden:** `src/helpers/Settings.php` (14 methoden, 5 eigenschappen), `Application.php`.
- **Tests:** 10 bestanden met `putenv` en 8 met `Settings::reset()` gaan over op de nieuwe bron.
- **Risico:** laag. De bronvolgorde (omgeving, dan standaard) mag niet verschuiven.
- **Omvang:** klein.

### Fase 4. Request, identiteit en context

- **Doel:** `Request`, `Cookie`, `Session`, `Server` lezen via een `RequestContext`; `SecurityHelper` krijgt `Identity` en zijn caches in één `SecurityState` met `reset()`. Eerst de 132 `$_SERVER`-plekken (en `$_ENV` 49, `$_GET` 25, `$_POST` 13, `$_SESSION` 16) buiten de wrappers mechanisch naar `Request::server()` e.d. brengen.
- **Bestanden:** `Request.php`, `Cookie.php`, `Session.php`, `Server.php`, `SecurityHelper.php` (49 methoden, 9 caches) en circa 70 bestanden voor de superglobals.
- **Tests:** `SecurityHelper` krijgt tests zonder cookies en users-database; de reflectie op `Server` (10 plekken) verdwijnt.
- **Risico:** hoger. Het betreft inloggen en rechten, de beveiligingsgrens. Eerst de superglobals mechanisch verplaatsen en groen houden, pas dan de context.
- **Terugdraaien:** per deelstap.
- **Omvang:** groot (veel bestanden, weinig gedragswijziging).

### Fase 5. Klok

- **Doel:** `Clock::now()` met een vaste klok in tests, alleen waar gedrag ervan afhangt: de onderhoudsvlag (20 minuten), CSRF/Origin, cache-TTL's, vervaltijden van tokens en codes, `PerformanceLogger`.
- **Risico:** laag. **Omvang:** klein tot middel.

### Fase 6. Nieuwe services als instanties

- **Doel:** nieuwe of gesplitste services (de gedeelde tabelrenderer uit de lijstopdeling, nieuwe tools) hebben een constructor met `Connection` en `Context`. De oude statische klasse delegeert, zodat aanroepers niets merken.
- **Afhankelijk van:** de lijstopdeling door de andere agent (zie 5). Alleen afstemmen, niet nu ombouwen.

### Fase 7. Later (apart besluit)

- `global $conn` en `$connrep` (48 plekken in 22 bestanden) intern vervangen.
- Deprecaties pas na twee releases (zie besluit 7).

## 5. Samenloop met lopende zaken

| Onderwerp | Raakt | Advies |
|---|---|---|
| **`strict_types`-invoering** (aparte agent) | Dezelfde bestanden als fase 2–4 (`Database`, `Settings`, `Request`, `SecurityHelper`). Vooral bij `Database` komt alles als string terug uit Access. | Laat `strict_types` eerst op de Sql-laag, `QueryBuilder` en `DatabaseRelease` draaien. Voor `Database`, `Settings`, `Request` en `SecurityHelper` pas **na** fase 2–4, anders raken twee grote wijzigingen elkaar. |
| **Opdeling lijstrenderaars** (andere agent) | `JsonFormService`, `TableService`, `SubformService`, `TreeService`. | Geen overlap met fase 2–5. Stap 6 sluit daarop aan: hun nieuwe gedeelde klasse is de eerste instantie-service. |
| **PHPStan-baseline** (205 regels) | Elke wijziging aan `Database`, `Settings` en `SecurityHelper` verschuift baseline-regels. | Baseline in dezelfde commit regenereren. De seams voegen typering toe, dus de baseline mag kleiner worden. |
| **Autoloader** (`cma/autoload.php`) | Nieuwe `Cma\`-klassen laden zichzelf. Een bestand met meerdere klassen moet in `CMA_CLASSMAP`; `CmaAutoloaderTest` controleert dat. | Eén klasse per bestand houden. Nieuwe `App\Library`-klassen komen bij sites via `composer update`. |
| **`DatabaseRelease` en `DB_PERSISTENT`** | Gebruikt `Database::namedConnectionDsns()` en `usePersistentConnection()`. | Beide blijven werken via de registry; de bestaande tests dekken dat. |
| **Fasetiming in `PerformanceLogger`** | Meetinstrument voor fase 2. | Gebruiken voor de A/B-meting van `getConnection`. |

## 6. Wat ik bewust niet voorstel

- Een volledige container of een externe DI-bibliotheek.
- De statische API verwijderen of nu deprecaten.
- `Str`, `Arr` of `SQL` omvormen: ze zijn zuiver.
- Een extra abstractielaag boven PDO: `StubConnection` volstaat.
- `Database::openRS`/`RecordSet` herschrijven.
- Alle 220 `time()`-plekken vervangen.
- Een bulk-omzetting van de 29 services naar instanties.

## 7. Onzekerheden

- De aantallen aanroepers zijn grep-tellingen: richtgetallen.
- De performance-impact van fase 2 en 4 is niet gemeten; de verwachting is dat die verwaarloosbaar is. Aanpak: dezelfde burst-meting als bij `DB_PERSISTENT`, vóór en na, plus `perf_phases.php`.
- Of de sites iets doen met de interne toestand: de statische eigenschappen zijn overal `private`/`protected`, dus waarschijnlijk niet. Fase 1 legt de publieke API vast als bewijs.
- Fase 4 raakt de beveiligingsgrens: daar reken ik op een tweede review van de wijziging en een Cypress-run op inloggen en rechten.

---

# Beslissingen voor jou

| # | Vraag | Mijn aanbeveling |
|---|---|---|
| 1 | Is het doel testbaarheid en vervangbare toestand (A+B), of ook volledige DI? | A+B. Geen DI: het breekt de sites. |
| 2 | Mag fase 1 (testhulp en API-snapshot) los worden gestart? Het raakt geen productiecode. | Ja, meteen. |
| 3 | Waar komen de nieuwe klassen: `App\Library` (voor sites bruikbaar) of `Cma\`? | Verbindingen, instellingen, request en klok in `App\Library`; identiteit in `Cma\`. |
| 4 | `strict_types` voor `Database`, `Settings`, `Request`, `SecurityHelper` uitstellen tot na fase 2–4? | Ja. Voor de rest laten doorlopen. |
| 5 | Klok alleen op beveiligings- en cachepaden? | Ja. |
| 6 | Mag `global $conn` intern verdwijnen (fase 7), zonder dat sites het merken? | Pas na fase 4, als apart besluit. |
| 7 | Komt er ooit een deprecatie op de statische API? | Niet in dit plan. Hoogstens na twee releases en alleen met een lintregel, niet als runtime-melding bij 3.134 aanroepen. |
