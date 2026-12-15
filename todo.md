# TODO

## Globals: één plan om ze allemaal te vervangen

Doel: geen gedeelde state die niet weet bij welk formulier, venster of verzoek
hij hoort. Er is één meetgetal en dat moet omlaag.

**Gemeten op 2026-08-04**, 63 eigen JS-bestanden (jQuery, CKEditor, select2,
fineuploader en fonts uitgesloten — die zijn niet van ons):

| | aantal |
|---|---|
| namen op topniveau gedeclareerd (`function` / `var` / `let` / `const`) | 363 |
| daarvan **alleen in het eigen bestand gebruikt** | **294 (81%)** |
| daarvan echt over bestandsgrenzen gebruikt | 69 |
| expliciete `window.X = …`-exports | 86 |
| in twee bestanden gedeclareerd, laatste wint | 1 — `cmaLog` |

Die laatste is geen theorie: `cmaLog` staat in `blockedit.js` én `cma-utils.js`,
en `minify.php` plakt de bundel tot één script. Alles op topniveau deelt daar één
scope — daarom kan een lusvariabele `i` of `k` uit het ene bestand het andere
raken.

De 81% is de kern: verreweg de meeste globals zijn geen ontwerpkeuze maar een
gevolg van klassieke scripts zonder module-scope. Die gaan weg zonder dat er één
aanroep verandert.

### Het meetinstrument komt eerst

Zonder meting is "alle globals weg" een belofte. Stap 1 is dus een test, geen
refactor: `cma/tests/js/globalsurface.test.js` naast de bestaande 20.

1. Leeg document, noteer `Object.keys(window)`.
2. Laad de échte bundel — dezelfde bestandslijst en volgorde als
   `cma_js_bundle()` in `cma/bootstrap.inc`, als één `<script>`.
3. Noteer opnieuw en trek af: dat is de globale voetafdruk.
4. Vergelijk met `cma/tests/js/globals-allowlist.json`. Nieuwe naam = rode test
   met die naam erin. Verdwenen naam = de lijst mag korter.

Het getal in die lijst is de voortgang, en de test verhindert dat er stilletjes
eentje bijkomt terwijl wij er een weghalen. **Dit is meteen het bewijs dat het
kan:** na fase A hoort het getal met ongeveer 294 te dalen zonder aanroepwijziging.
Zakt het minder, dan klopt de aanname niet en weten we dat vóór er iets uitgaat.

### Fase A — de 81% die gratis is

Elk eigen JS-bestand krijgt een omhulsel:

```js
(function () {
    'use strict';
    … bestaande inhoud, ongewijzigd …
    window.lib_OpenWindowCentered = lib_OpenWindowCentered;  // alleen wat anderen nodig hebben
})();
```

294 namen verdwijnen, de dubbele `cmaLog` kan niet meer stilzwijgend
overschrijven, en lus- en werkvariabelen (`i`, `k`, `o`, `v`, `w`, `hex`,
`curId`, `container`) zijn niet meer van iedereen. `'use strict'` legt meteen
impliciete globals bloot: een toewijzing zonder `var` gooit dan.

Volgorde: eerst één klein, geïsoleerd bestand als proef (`url-manager.js` of
`perf-logger.js`), meten dat het getal met precies het verwachte aantal daalt,
dan de rest in blokken. Risico dat getest moet worden: bestanden die tijdens het
laden op elkaars declaraties leunen — af te vangen door de exports bovenaan het
omhulsel te zetten, in dezelfde volgorde als nu.

### Fase B — de 69 die er echt overheen gaan

Klein genoeg om met de hand te doen. Drie soorten:

1. **Echte gedeelde helpers** (~45): `lib_OpenWindowCentered`, `lib_OpenPanel`,
   `lib_OpenSidePanel`, `lib_IsOpenUrl`, `lib_zindex_manager`, `lib_datum_*`,
   `lib_form_*`, `libAlert`, `libConfirm`, `cmaLog`, `cmaGetRecordId`,
   `escapeAttr`, `blockedit_init`/`_clear`/`_collect_htmls`, `CreateFKEditor`,
   `SetFKEditorConfig`, `grp_init`, `form_valid*`. → één dak: `CMA.*` voor
   CMA-eigen dingen; `lib*` blijft zolang inline-opmaak ze aanroept.
2. **Valse treffers uit de meting** (~20): `attr`, `css`, `closest`, `height`,
   `hide`, `show`, `toggle`, `next`, `on`, `position`, `ready`, `trigger`, `val`,
   `width`. Vrijwel zeker jQuery-plugin-methodes; de meting kan `$(x).attr()` niet
   onderscheiden van een global `attr`. **Met de hand bevestigen, niet
   automatisch omzetten.**
3. **Restjes**: `ie`, `isIE`, `isIE11`, `_getTopBody`, `control_createshim` —
   nakijken of er nog een aanroeper is, anders weg.

### Fase C — de 86 expliciete exports

Per export één regel: waarom staat hij er. De enige categorie die overblijft is
de inline-opmaak: geconverteerde ASP-pagina's zenden `onclick="loadRecord(5)"`
uit, en een inline attribuut kan alleen bij window-scope. Al het andere
(`cmaPerf`, `cmaLog`, `cmaDebounce`, `escapeHtml`, `cmaComboCache`,
`cmaRequestTracker`, …) kan onder `CMA.*`.

Twee bevindingen die hier apart aandacht vragen:

- **`perf-logger.js:291` overschrijft `window.fetch`.** Dat raakt élke fetch op de
  pagina, ook die van componenten en site-eigen code. Nakijken: wat gebeurt er bij
  een tweede laadbeurt, en blijft `AbortSignal`/streaming heel. Beter meten op de
  aanroepplek.
- **`cma.js` parkeert CKEditor-state op het topvenster** (25 plekken:
  `top.activeEditor`, `window.top.activeEditorBookmark`, `top.selectedAnchor`,
  `top.selectedImage`, `top.selectedTable`). Nagekeken op 2026-08-05: dit is een
  overdracht naar een dialoogvenster. `insertLink()` en `insertImage()` zetten de
  editor en de cursorpositie klaar en openen dan een dialoog in een eigen
  document; die roept `applyLink(data)` terug, dat de editor weer ophaalt. Echt
  kruisdocument dus, met een reden. De fout die erin zit is smal: staat er een
  dialoog open en opent een tweede editor er ook een, dan overschrijft de tweede
  de eerste en landt de eerste invoeging in de verkeerde editor.
  **Correctie:** ik heb eerder genoteerd dat dit de gele editor zonder
  knoppenbalk zou verklaren. Dat klopt niet — deze state gaat over invoegen, niet
  over hoe de editor tekent. Die melding heeft een eigen oorzaak; zie hieronder.

### Fase D — `CMA.*`, objectstate en opslag

- **`CMA.util` én `CMA.utils`** zijn hetzelfde object (`cma-utils.js:631` zet de
  alias). 37 aanroepen via `utils`, 22 via `util`. Twee namen voor één ding, net
  als de controller-pointer die al is opgeruimd. Eén naam, alias weg.
- **State op functies en DOM-objecten:** `lib_LoadTableFunctions._queue` en
  `._loading`, `libSwitch._toastShown`, `table._cmaScroller`,
  `tree._formClickBound`, `e._cmaInlineEditHandled`,
  `topWin._debugOverlayInterval` en `._debugOverlayLastValues`,
  `top._cmaAddRelatedCallback`, `topWin.loadPage`. Op een DOM-element is dat
  verdedigbaar (per-element state, zoals `_cmaController`); op een functie of op
  het topvenster niet. Per stuk een besluit.
- **Opslag:** `cma_v2_table_prefs_<form>`, `form_state_<form>`,
  `cma_sidepanel_<sleutel>`, `cma_filter_field_*`, `cma_popup_style`,
  `cma_v2_menu_state`, `cma_v2_menu_collapsed`,
  `cma_v2_use_web_component_table`, `cma_debug_overlay`, en `sessionStorage:
  CMA_CustomSQL_History`. Voorkeuren die vensters en sessies overleven — opslag,
  geen state, maar wel opnemen zodat de lijst compleet is en de sleutelnamen één
  conventie volgen.

### Fase E — de zeven body-classes

`is-creating`, `has-record`, `has-subform`, `data-loading`, `mode-tree`,
`mode-table`, `form-readonly` naar `.form-layout`. 73 CSS-regels, 61 schrijvers.
Puur zichtbaar werk; de enige fase die je op een scherm moet nakijken. `form.css`
heeft nu één overbruggende regel
(`body:not(.is-creating) .form-layout:not(.is-dirty) #toolbar_cancel`) die hier
mee opgeruimd wordt.

### Fase F — de PHP-kant

`$GLOBALS['Application']` gaat al netjes via `Application::get()`/`set()`.
Daarnáást staan zeven eigen sleutels rechtstreeks in `$GLOBALS`: `_env_file`,
`_pending_migrations`, `_docs_indexing`, `_app_env`, `_db_config_source`,
`_migration_check_error`, `_bootstrap_timing`. Request-scoped, dus minder
gevaarlijk dan de JS-kant, maar dezelfde afspraak: één eigenaar, of een
expliciete houder. Kleinste fase, laatste in de rij.

### Dekking — elke soort, geteld

| # | Soort | Aantal | Fase |
|---|---|---|---|
| 1 | Topniveau, alleen eigen bestand | 294 | A |
| 2 | Topniveau, kruisbestand | 69 | B |
| 3 | Expliciete `window.X =` | 86 | C |
| 4 | `window.fetch` overschreven | 1 | C |
| 5 | CKEditor-state op topvenster | 25 | C |
| 6 | `CMA.*`-leden | 19 | D |
| 7 | State op functie-/DOM-objecten | 12 | D |
| 8 | Browseropslag | 9 + 1 | D |
| 9 | `document.body`-classes | 7 | E |
| 10 | `CMA.formConfig` | 2 leesplekken | zie hieronder |
| 11 | PHP `$GLOBALS` naast `Application` | 7 soorten | F |
| 12 | Externe bibliotheken | n.v.t. | **buiten scope** |

Geen ES-modules: de bundel wordt server-side samengevoegd en de opmaak roept
functies inline aan; `type="module"` breekt allebei. Het omhulsel uit fase A geeft
dezelfde winst zonder die twee te raken.

### Al opgeruimd (v1.29.229)

De `document.querySelector('.form-layout')`-terugval in de vier state-helpers (77
aanroepen, nul gaven een element mee); `document.body.is-dirty`; de dubbele
controller-pointer `_cmaFormController`; en de drie mechanismen achter "staat dit
al open" (twee met een klok) vervangen door `lib_IsOpenUrl()`, dat het aan de DOM
vraagt. Getest: `cd cma && npm run test:js` — 20 tests, draait zonder site.

### `CMA.formConfig` — bevinding, nog niet afgerond

`main.js` bewaart hele pagina's. `cacheCurrentPage()` (regel 72-95) haalt de
wrapper mét `.form-layout` en de controller uit de DOM; de herstelroute (regel
115-127) hangt hem terug en roept `resume()` aan. Intussen heb je een ander
formulier bezocht, dus `window.CMA.formConfig` hoort dan bij dát formulier.

`verifyIdentity()` vergeleek `this.config` met die globale en nam bij verschil de
globale over — een teruggezette pagina kreeg zo de rechten en knoppen van het
laatst bezochte formulier (`accessLevel`, `canAdd`/`canDelete`/`canCopy`,
`filterIdName`, `formName`), en schreef ook terug in dat globale object. Een
tripwire die de drift veroorzaakte die hij moest vangen.

- [ ] **Besluit nodig:** in de werkmap ligt ongecommit
      `cma/assets/js/form-controller.js` (+16/−33) waarin die globale lezing en
      beide resyncs uit `verifyIdentity()` zijn gehaald. Meenemen of terugdraaien.
- [ ] `form-controller.js:3421` leest de editor-instellingen nog uit
      `CMA.formConfig.editorConfig` in plaats van `this.config.editorConfig`.
      Zelfde fout; `extraPlugins` bepaalt daar of de literatuur-plugin meekomt.
- [ ] Broncontrole-test in de stijl van `SchemaHelperTest` en
      `ClearCacheBootstrapVolgordeTest`, die aantoonbaar faalt op de oude code.

## Openstaand van 2026-08-03/04

### Wacht op informatie

- [ ] **CKEditor toont geel en geen knoppenbalk** in een formulier. Een editor
      die er onopgemaakt uitziet betekent bijna altijd dat zijn skin-CSS niet
      laadt. Wat daarbij opvalt: `cma.js:97` vraagt om skin
      `office2013_modified`, maar `cma/ckeditor/skins/office2013_modified/skin.js`
      zet `CKEDITOR.skin.name="office2013"` — een andere naam dan de map. Die map
      mist ook de browservarianten die `moono` wél heeft (`editor_gecko.css`,
      `editor_ie*.css`). Nog niet bewezen dat dít het is, want de map
      `office2013` bestaat óók en zou dan gewoon geladen worden.
      Om het af te maken is één ding uit de browser nodig, en dan is het klaar:
      open het formulier, F12 → tabblad Netwerk, filter op CSS, en kijk welk
      bestand onder `/cma/ckeditor/skins/` een 404 geeft — of welke fout er in de
      console staat.
- [x] **Gedaan (v1.29.231): session-warnings bij Cache leegmaken.** De tool
      sloot élke output-buffer om de "even geduld"-melding meteen te tonen, en
      laadde de bootstrap pas daarna — dus draaide het sessieblok met de headers
      al verstuurd. De sessie belandde daardoor ook op het standaardpad in plaats
      van de sessiemap van de site, waardoor de tool de verkeerde map telde en
      opruimde. Bootstrap gaat nu vóór de eerste uitvoer;
      `ClearCacheBootstrapVolgordeTest` bewaakt de volgorde.

### Geleverd maar door niemand bekeken

Alles hieronder heeft een test of een meting, maar niemand heeft het op een
scherm gezien. Waar het misgaat, gaat het zichtbaar mis.

- [ ] Trechter op een gefilterde kolom (v1.29.222, glyph pas compleet in .226).
- [ ] Versleepbare kolombreedte (v1.29.223) — greep zat als dode kopie in
      `.clicker`.
- [ ] Gemaximaliseerd zijpaneel (v1.29.224) — was 1280px breed op x=-15 in een
      venster van 1265.
- [ ] Laadindicator van `cma-launcher` op `lib-loader` (v1.29.227): 32px waar het
      eerst 36px was.
- [ ] Bewaar- en verlaatstroom (v1.29.228): na opslaan hoort er géén waarschuwing
      meer te komen, en bij een echte wijziging hoort "Toon 1 wijziging" te
      verschijnen met veld, oude en nieuwe waarde.

### Sitewerk (mijnRINO, niet dit repo)

- [ ] **De deprecatie van `literatuuroverzicht` is halverwege.** De verplaatsing
      naar `.deprecated/` is teruggedraaid om de site overeind te krijgen. Wie
      hem afmaakt: eerst de aanroep van `OpleidingWriteLiteratuuroverzicht()` in
      `src/opleiding/opleiding_draaiboek_digitaal.inc:169` opruimen, dán pas het
      `require_once` uit `index.php`. Andersom valt de draaiboekpagina om.
- [ ] **Verloren `index.php`-werk.** Twee takken waren eruit gehaald en zijn niet
      hersteld: `evaluatie_zalencentrum` → `EvaluatieRapportZalencentrum()` en
      `evaluatie_bnsmanrapdoc` → `EvaluatieBNSManRapDoc()`.

## Dubbele componenten samenvoegen

Inventarisatie 2026-08-03: per UI-taak is geteld hoeveel losse implementaties er
in `library/` + `cma/` naast elkaar staan. Volgorde hieronder = volgorde van
aanpakken. Elke stap is los af te ronden (component + call-sites + minify +
documentatie).

### 1. Melding — vier lagen boven één component

| Laag | Waar | Rol |
|---|---|---|
| `lib-toaster` → `window.libToast` | `library/webcomponents/lib-toaster.js:418` | zwevende toast, verdwijnt vanzelf |
| `lib-message` → `window.libMessage` | `library/webcomponents/lib-message.js:313` | blok in de pagina, blijft staan |
| `lib-dialog` → `libAlert/libConfirm/libPrompt` | `library/webcomponents/lib-dialog.js:1294` | modaal, vraagt om een klik |
| `cmaNotification` | `cma/assets/js/form-controller.js:889` | dunne omhulling om `libToast` |
| `CmaFormController.showNotification` | `cma/assets/js/form-controller.js:5215` | roept `cmaNotification` aan |
| `CmaInlineEdit.showNotification` | `cma/assets/js/inline-edit.js:2498` | eigen kopie van dezelfde omhulling |
| `cmaApiError.showError` | `cma/assets/js/form-controller.js:103` | keten `cmaNotification` → `libMessage` → `libAlert` |
| `imgEditor.toast` | `cma/assets/js/image-editor.js:631` | kale `alert()` |

De drie componenten zijn géén duplicaten van elkaar — toast, blok en modaal zijn
drie verschillende gesprekken met de gebruiker. Het dubbele zit in de vier
omhullingen: ze doen alle vier `libToast[type] || libToast.info` met een
`typeof`-wacht eromheen. Geen enkele consumer-site gebruikt `cmaNotification`
zelf (nagekeken in karaat, rec, klei, mijnRINO), dus die naam mag weg.

**Gedaan in v1.29.220.** `libToast.show(message, type, duration)` is het enige
punt dat een dynamisch type aanneemt; `cmaNotification` is weg; beide
`showNotification`-kopieën delegeren; de driedubbele terugvalketen in
`cmaApiError.showError` is één `libToast.error`; de kale `alert()` uit de
afbeeldingsbewerker is weg; storybook en documentatie hebben de tabel "welke
melding kies je wanneer".

Twee bugs kwamen daarbij boven en zijn mee opgelost: `Lib_ToonTopNotificatie`
stond twee keer gedefinieerd (scriptvolgorde bepaalde de winnaar), en hij gaf
libToast een object mee waar een getal hoort — waardoor geen enkele melding nog
vanzelf verdween.

### 2. Venster — de rolverdeling

Geen samenvoeging maar een grens. Vastgelegd 2026-08-03:

| Manier | Rol |
|---|---|
| `lib-dialog` | Het eenvoudige werk: `libAlert`, `libConfirm`, `libPrompt`, en dialogen die je in de opmaak zet. |
| `lib_OpenWindowCentered` | De uitgebreide variant: een hele pagina in een iframe, verplaatsbaar, maximaliseerbaar, stapelbaar. |
| `lib_OpenSidePanel` | Een eigen ding, geen dubbeling. `lib_OpenPanel(url, naam, b, h, titel)` kiest hiertussen en het venster op basis van de gebruikersvoorkeur — en doet dat alleen mét titel, want het zijpaneel heeft er een nodig voor zijn kopbalk. |
| `window.open` | Toegestaan waar een echt tabblad de bedoeling is: downloaden, exporteren, een externe link, een bestand bekijken. |
| `lib-sheet` | Het actieblad van onderaf, mobile-first. Geen CMA-consument; de receptensite gebruikt het. Ook geen dubbeling. |

- [x] **Gedaan (v1.29.221):** de negen `else { window.open(…) }`-takken onder een
      `typeof lib_OpenWindowCentered === 'function'`-wacht zijn weg. `library.js`
      zit in de CMA-bundel, dus die tak draaide nooit — en hij was ondertussen
      uit de pas gelopen (andere maten, andere vensternamen). `library.js` heeft
      trouwens zelf al een terugval naar een echt venster
      (`lib_OpenPopupCentered`), dus het was de derde laag op dezelfde vraag.
- [x] **Gedaan:** de kolomkiezer bouwde de keuze tussen zijpaneel en venster met
      de hand na; dat is nu één `lib_OpenPanel`. **Niet** naar `lib-dialog`
      verplaatst, en dat was wel het oorspronkelijke idee: de kolomkiezer volgt de
      voorkeur zijpaneel/venster van de gebruiker, en `lib-dialog` kent die keuze
      niet. Naar een dialoog verhuizen zou die instelling stilletjes weghalen.
- [x] **Gedaan:** `CMA.image.view` heeft zijn reden in de code staan — het toont
      een bestand en geen pagina van ons, dus zoomen/opslaan/afdrukken hoort in
      een echt browservenster; bovendien roept karaat het aan via `fViewFile()`
      vanaf een pagina buiten de CMA.

### 3. Tooltip — géén duplicaat, dit stond hier ten onrechte

Bij het uitzoeken bleek `lib-tip` geen tooltip te zijn. Het is een
rondleiding-systeem: `LibTip.show({target, title, content})` en
`LibTip.tour(id, stappen)` lichten een element uit en lopen je door een
uitleg heen, met onthouden dat je hem gezien hebt. `cma-tours.js` gebruikt het
op zes plekken.

`cmaTooltip` (`cma/assets/js/cma-utils.js:683`) is de zweeftekst op
`data-tooltip`, gebruikt in de afbeeldingsbewerker (21×), de rapportontwerper
(12×), het dashboard (8×) en meer.

Twee verschillende dingen die allebei "tip" heten. Niets samen te voegen; de
overeenkomst zat in de naam, niet in het gedrag.

### 4. Tabel — drie renderers, waarvan één dood

| Implementatie | Waar | Stand |
|---|---|---|
| `lib-table` (web component) | `library/webcomponents/lib-table.js` (2920 regels) | in gebruik |
| `LibTable` (PHP, globaal) | `library/classes/class_table.inc` (47 KB) | in gebruik |
| `Cma\LibTable` (PHP) | `cma/classes/LibTable.php` (12 KB) | **nergens ge-`require`d** |

`cma/classes/LibTable.php` staat in geen enkele `require_once` in
`cma/bootstrap.inc` en de `Cma\`-namespace wordt niet ge-autoload — het bestand
draait dus nooit.

- [x] **Gedaan:** `cma/classes/LibTable.php` verwijderd + rij in `Installer.php`
      `REMOVED_PATHS`.
- [ ] Daarna: overlap tussen `LibTable` (PHP) en `lib-table` (JS) in kaart —
      sorteren, filteren en exporteren zitten in allebei.

### 5. Menu — component naast met de hand gebouwde menu's

`lib-menu`/`lib-menu-item` (3 aanroepen) tegenover `.cma-context-menu`, dat als
losse HTML wordt opgebouwd in `lib-table.js:2544`, `inline-edit.js` en
`form-controller.js`, met styling in vier stylesheets (`lib-table.css`,
`inline-edit.css`, `form.css`, `style.css`).

- [x] **Gedaan:** `lib-menu` verwijderd. Het had geen enkele consument — geen
      pagina, geen tool, geen consumer-site (karaat, rec en klei nagekeken),
      alleen een storybook-voorbeeld. Het zat wél in de CMA-bundel, dus elke
      pagina haalde 634 regels op voor een component die nooit verscheen.
      `.cma-context-menu` is de vorm die de CMA echt gebruikt.

### 6. Laadindicator

`lib-loader` (20 aanroepen, ook netjes gebruikt in `form-controller.js:11656`)
naast een eigen ring in `cma-launcher.js:346`
(`.cma-launcher__spinner-ring` + `__spinner-text`).

- [x] **Gedaan:** `cma-launcher` gebruikt `lib-loader`; de eigen ring, de eigen
      keyframes en de eigen tekstregel zijn uit `main.css` verdwenen. Het wachten
      van 150ms blijft op de laag eronder zitten, zodat ook het dekkende vlak niet
      flitst bij een snelle tool.

### 7. Dode componentbestanden opruimen

Geen enkele `<script>`-verwijzing, geen aanroepen:

- [x] **Gedaan:** `cma/webcomponents/UNUSED_cma-checklist.js` (670 regels)
- [x] **Gedaan:** `cma/webcomponents/UNUSED_cma-rights-matrix.js` (674 regels)
- [x] **Gedaan:** `cma/webcomponents/cma-combo.js` — lege plaatshouder;
      `lib-combo.js` registreert zelf al `cma-combo`
- [ ] `cma/assets/js/UNUSED_form-helpers.js` (275 regels) — blijft voorlopig
      staan; in een eerdere sessie is afgesproken hem te laten.

De verwijderde bestanden staan met hun `.min.js`-tweelingen in `Installer.php`
`REMOVED_PATHS`, anders houden bestaande sites ze voor altijd.

### Al samengevoegd (niet opnieuw oppakken)

- Tabs: `pagetabs` en `LibTabs` weg, `responsive-tabs` weg, `cma-tabs` is de
  enige. Rest van de front-end-migratie staat in het geheugen, niet hier.
- Combo: `lib-combo.js` registreert zowel `lib-combo` als `cma-combo`.
- Datumkiezer: `library/datepicker.js` is nog maar een `document.write`-omhulling
  om `lib-datepicker` — één implementatie, twee ingangen.
- Editor: `cma-htmledit` / `blockedit.js` / `cma-blockeditor` staan hieronder als
  eigen (geparkeerd) onderwerp.

## Wire `<cma-blockeditor>` in as a real replacement for the CKEditor-based block editor

> **Status (2026-07-06): PARKED — someday/maybe, not planned.** Decision: keep the
> working `blockedit.js` (CKEditor-per-block) editor; the full swap is high-risk
> (stored-content migration + every HTML memo field) for little user-visible gain.
> `cma-blockeditor` is now clearly marked **experimental / not in production** in
> the storybook so nobody mistakes it for the real editor. Revisit only if we
> deliberately choose to modernise the block editor. The plan below stays as the
> reference for what that work would entail.

**Goal:** make the `cma/webcomponents/cma-blockeditor.js` web component the actual
content editor used by forms, replacing the legacy CKEditor-backed content-block
editor (`cma/assets/js/blockedit.js`) and/or the single-field CKEditor wrapper
(`cma/webcomponents/cma-htmledit.js`), and modify all callers accordingly.

**Context (why this exists):** `<cma-blockeditor>` looks like the obvious block
editor from its name, but today it is dormant — only loaded as a script in
`cma/bootstrap.inc` and shown in the storybook/docs; it is never emitted into a
form. The editor actually used in production is `blockedit.js` (a CKEditor per
block, attached to `data-allow-html` memo fields wrapped in `<div class="blockedit">`
by `FormRenderer::renderMemo()`).

### Work items
- [ ] Fix the component's blocking gaps first (it cannot work in a form as-is):
  - [ ] Its hidden `<input>` lives in shadow DOM, so `new FormData(form)` does NOT
        submit it. Make it form-associated (`static formAssociated = true` +
        `ElementInternals.setFormValue()`), or have `form-controller` read its
        `.value` getter explicitly in `collectFormData()`.
  - [ ] Remove `'value'` from `observedAttributes` (or guard it): an attribute
        re-set currently clobbers in-progress edits via `_blocks = JSON.parse(...)`.
  - [ ] The `input` handler stores `target.textContent` only → pasted/typed
        formatting is dropped on the next `_renderBlocks()`. Preserve rich content.
- [ ] Decide the storage format and migrate existing data:
  - [ ] `blockedit.js` stores `<!--BLOCK{json}-->html` payloads; `<cma-blockeditor>`
        stores a JSON array of blocks. Pick the on-disk format and write a converter
        (and a `cma/migrations/` script if stored content must be rewritten).
- [ ] Emit the component from the renderers:
  - [ ] `cma/classes/FormRenderer.php::renderMemo()` — emit `<cma-blockeditor>`
        instead of the `.blockedit` textarea wrapper (and/or replace `cma-htmledit`).
  - [ ] `cma/classes/FormTemplate.php` — stop injecting `blockedit.js` where no
        longer needed.
- [ ] Modify all callers / integration points:
  - [ ] `cma/assets/js/form-controller.js` — populate (`populateForm`), collect
        (`collectFormData`), clear (`clearForm`), and dirty-tracking for the new
        component; remove the `blockedit_init`/`blockedit_clear`/`blockedit_collect_htmls`
        wiring once migrated.
  - [ ] Any consumer-app `assets/forms/*.json` field configs relying on
        `allowHtml`/content-blocks behaviour.
- [ ] Retirement of the old path (per Installer/propagation + docs rules):
  - [ ] Remove `cma/assets/js/blockedit.js` (+ `.min.js`) and add to
        `Installer.php` `REMOVED_PATHS` so consumer sites drop the dead file.
        Same for `cma/CKEditor/blockedit-test.html` and the storybook blockedit demo
        if obsolete.
  - [ ] Update `cma/tools/documentation.php` (the "Content blocks (blockedit)"
        troubleshooting section + web-components topic) to describe the new component.
- [ ] Tests: add Cypress coverage for `<cma-blockeditor>` (create/edit/move/save +
      record-switch survival), replacing `cma/cypress/e2e/forms/blockedit-content-loss.cy.js`.

**Risk:** this touches stored content and every form using a rich/HTML memo field —
plan a data migration and a staged rollout, not a drop-in swap.

## Refactor `cma/assets/js/form-controller.js` — it is unmaintainable

**Problem:** `form-controller.js` is ~12,900 lines in a single file (the whole form
runtime: record load/save, list + infinite scroll, subforms, checklists, combos,
custom renderers, popups, column selector, dirty tracking, block-editor wiring, …).
One file this size is hard to navigate, review, and test, and it is the recurring
source of hard-to-localise bugs (e.g. the duplicate-form render and the premature
"records X van Y (laden…)" stall both live here).

**Goal:** split it into cohesive modules with clear responsibilities, e.g.
- `form-record.js` — load/populate/collect/save a single record
- `form-list.js` — list rendering + infinite-scroll pager (`hasMore`/`loadMore`)
- `form-subforms.js` — subform panels + stacking/layout
- `form-fields/` — checklists, combos, custom renderers, block-editor wiring
- `form-popups.js` — popup/cascade window management
- a thin `form-controller.js` orchestrator that wires them together

**Constraints:** it is bundled + minified (`.min.js`) and served via `minify.php`;
keep the public entry points (`window.loadRecord`, `formInit`, `collectFormData`,
etc.) stable, migrate incrementally behind those, and bump the asset version. Add
unit/Cypress coverage per module as it is extracted, since there is almost none today.

## Test-plan: dekking uitbreiden voor features sinds de laatste test-update

**Context:** de PHP-suite dekt de helpers goed af, maar een aantal
platform-features is met weinig of geen tests geland. Doel: de belangrijkste
logica afdekken, unit-first (deterministisch), dan Cypress. Draai
`php cma/tests/TestRunner.php` voor de actuele stand.

### A. Unit-tests (pure logica — snel, hoge waarde)
- [ ] `JsonFormService::renderImageCell` — absolute/CDN-URL wordt as-is gebruikt
      (geen `/https%3A%2F%2F…`-mangling); relatieve bestandsnaam krijgt pad +
      rawurlencode. Regressie van de CloudFront-bug.
- [ ] `JsonFormService::formatNumber` — trailing-zero decimalen strippen
      (12.5000→12.5, 12.0000→12, 0.0000→0); niet-numeriek/komma/leeg ongemoeid.
- [ ] MigratieService: `backupAffectedDatabases`-diagnostiek (welke databases.json,
      welke logische namen) + `runPhp`/`runSqlScript`-padresolutie voor extra sources.
      (Aanvulling op MigrationScriptPathTest / DropIndexIdempotentTest / MigrationVersionWarningsTest.)
- [ ] Maintenance: extraheer de gate-beslissing (vlag aanwezig / >20min stale /
      `"manual"` / `/cma`-exempt / deploy-scripts) en `maintenance.php` branding-pick
      (`data/maintenance.json` → app.json `maintenance` → `company` → default) naar
      testbare functies en dek ze af.

### B. Cypress-specs (UI/integratie)
- [ ] Grote lijst / pager: teller eindigt op het totaal, géén duplicaten, géén
      eeuwig "(laden…)". Maak `cypress/e2e/diag/pager-stall.cy.js` productie-assertie
      (nu diagnostisch). Test óók een mobiele viewport (was de "1-200"-bug).
- [ ] Onderhoudsscherm-tool (Alle beheertools → Onderhoudsscherm): aan/uit +
      bericht-op-maat (verplicht, niet leeg), `/cma` blijft bereikbaar.
- [ ] Contentblocks-form: html + omschrijving verplicht, variabelen optioneel.
- [ ] Tools-routing/launcher: `tools?tool=<alias>` en `tools?form=<form>` tonen het
      Menu (launcher) — uitbreiding van `routing-variants.cy.js`.
- [x] **Gedaan:** `cypress/e2e/auth/login-layout.cy.js` — 8 asserties over desktop-
      en telefoonbreedte, icoon-vrije padding en het wachtwoord-vergeten-veld. De
      diagnostische `diag/login-width.cy.js` (die niets assertte) is vervallen.
- [ ] Externe-afbeelding-thumbnails in de lijst (na de webp-feature).

### Aanpak
Eerst A (in de custom runner `cma/tests/TestRunner.php`), dan B gefaseerd.

## Site-specifieke tools generiek in tools.php wiren

- [x] **Gedaan:** `tools_catalog.inc` leest de site-`data/tools.json`
      en voegt die groepen toe aan de launcher; items met een absolute href
      (`/tools/…`) openen in een nieuw tabblad (`data-external` in
      `cma-launcher.js`). karaat levert nu `data/tools.json` (groep "Karaat
      onderhoud"). Data-gedreven — het platform kent geen site-bestandsnamen.
- [ ] Ontdek alle site-specifieke tools (bv. `karaat/tools/*.php` zoals
      `sg_recalculate.php`, `fill_missing_prices.php`, `detect_stone.php`,
      `find_duplicate_stone.php`, `similar_stones.php`, `quick_add_stone.php`)
      en surface ze **generiek** in de CMA `tools.php` / launcher, zonder per
      site handmatig aliassen in `$toolNameMap` te hoeven zetten.
- Idee: een conventie/manifest per site (bv. `data/tools.json` of een
      `tools/*.php` docblock-tag) die het platform inleest en als launcher-tegels
      toont — analoog aan hoe `menu.json`/`reports` per site werken. Platform
      blijft de generieke lader; de site levert alleen de lijst + metadata
      (label, icoon, groep, rechten).
- Let op: `tools.php` staat in het platform; de site-tools staan in de
      consumer-repo. De koppeling moet dus data-gedreven zijn (geen platform-code
      die karaat-bestandsnamen kent).

## `library/json/JSON.inc` naar `library/.deprecated/` verplaatsen

**Context (2026-07-27):** `JSON.inc` is de PHP-wrapper voor de legacy `aspJSON`-class
uit de ASP-conversie. De class doet zelf niets meer dan `json_decode`/`json_encode`
aanroepen, dus er is geen reden meer om hem te leveren. In het platform is hij al
nergens in gebruik (nul verwijzingen buiten het bestand zelf); karaat gebruikt hem
ook niet. mijnRINO was de enige consumer: ~30 `require_once` + 38 call-sites in 15
bestanden, en die zijn op 2026-07-27 omgezet naar `json_decode($x, true, 512,
JSON_THROW_ON_ERROR)` (branch `twig-implementation`, nog niet gecommit/uitgerold).

**Waarom dit nog niet gedaan is:** de *gedeployde* mijnRINO (main) requiret het
bestand nog. Zodra het pad in `Installer.php::REMOVED_PATHS` staat, wist een
`composer update` het van de site — dat is een gegarandeerde fatal op elke pagina
die het nog inlaadt. Dus: pas verplaatsen nadat de mijnRINO-conversie gecommit én
uitgerold is.

### Work items
- [ ] Verifieer dat de mijnRINO-conversie live staat: `grep -rn "AspJSON\|JSON.inc"`
      op de site levert niets meer op (behalve het bestand zelf).
- [ ] `git mv library/json/JSON.inc library/.deprecated/JSON.inc` (de map bestaat nog
      niet; mijnRINO gebruikt dezelfde `.deprecated/`-conventie, het platform tot nu
      toe `*_DEPRECATED.php` — hiermee wordt `.deprecated/` de conventie voor hele
      mappen).
- [ ] Voeg `'library/json/JSON.inc'` toe aan `Installer.php::REMOVED_PATHS` met een
      regel uitleg, anders houden consumer-sites het dode bestand voor altijd.
- [ ] Let op: de Installer synct heel `library/`, dus na de verplaatsing wordt
      `library/.deprecated/JSON.inc` alsnog naar sites gekopieerd. Wil je dat niet,
      sluit `.deprecated/` dan uit in de sync (en documenteer die uitzondering), of
      verwijder het bestand meteen helemaal in plaats van te verplaatsen.
- [ ] Bump de versie + tag, en meld in de commit dat de aspJSON-compat weg is.

## Lijstcellen: booleans als gewone elementen in plaats van `<lib-switch>`

Gemeten op 2026-09-19 op de opleidingenlijst (280 rijen, 14 boolean-kolommen,
3.920 `<lib-switch>`-componenten). Het invoegen van 200 rijen kost gemiddeld
206 ms met de component en 153 ms met alleen haar eigen binnenmarkup: een
kwart minder, zo'n 50 ms per 200 rijen. Niet meer dan dat.

Er is niets te dupliceren: `lib-switch` heeft geen shadow DOM en rendert een
`<span class="lib-switch">` met track en thumb in de light DOM, gestyled door
de gedeelde klassen in `lib-components.css`. Het "gewone element" is dus de
binnenmarkup van de component zelf, met de readonly-modifier.

Ontwerp als het ooit nodig wordt:
- `LibSwitch.markup(checked, opts)` (statisch) als enige bron van die markup
  aan de client; `render()` en de boolean-formatter van lib-table gebruiken
  hem. De PHP-lijstrenderer zendt dezelfde string (zoals hij nu de tag zendt).
- `render()` adopteert een bestaand `.lib-switch`-kind in plaats van het
  opnieuw te schrijven; dan kost een echte `<lib-switch>` om een statische
  span heen niets, en het detailformulier spaart per element een
  innerHTML-parse. Dit deel is op zichzelf de moeite waard.
- Inline-bewerking maakt de wrapper pas als een boolean-cel in bewerkmodus
  gaat; de zes detectieplekken in `inline-edit.js` en de celwaarde-lezer in
  `lib-table.js` selecteren `lib-switch, .lib-switch`.

Geparkeerd: 50 ms per 200 rijen merkt niemand, en het raakt zeven plekken in
de inline-bewerking.


---

# Uit de platformanalyse van 29-11-2026

Drie punten die bewust nog niet zijn uitgevoerd. Bij elk staat wat er is vastgesteld, wat er te onderzoeken valt en wanneer het de moeite waard is.

## Origin-controle op muterende requests: van "alleen loggen" naar "afdwingen"

**Stand.** `Cma\OriginGuard` (aangeroepen in `cma/bootstrap.inc`) is de tweede laag naast `SameSite=Lax`. Setting `csrf_origin_check` (`CSRF_ORIGIN_CHECK`): `off` | `report` (**standaard**) | `on`. In `report` wordt een schending alleen in de PHP-errorlog gezet, met het voorvoegsel `[OriginGuard] schending (alleen gelogd): <METHODE> <URI> — <reden>`. In `on` volgt een 403 (JSON voor `/api/` of een JSON-verzoek, anders tekst). `csrf_trusted_origins` (komma, spatie of `;`) staat extra origins toe.

**Regels.** GET/HEAD/OPTIONS worden nooit gecontroleerd. `sso_callback.php` en `minify.php` zijn uitgezonderd. Voor de rest: `Sec-Fetch-Site: cross-site` is een schending. Een `Origin` moet dezelfde host (en poort) als het request zijn, of in `csrf_trusted_origins` staan; `Origin: null` is een schending. Zonder Origin telt de Referer. **Zonder Origin én Referer wordt het toegestaan** (curl, Cypress `cy.request`, server-naar-server, de endpoint-tester): een browser stuurt bij een POST altijd Origin, dus dit laat geen browser-CSRF door.

**Wat eerst onderzocht moet worden voordat `on` aan kan:**
1. **Wat staat er in de log?** Tel de `[OriginGuard]`-regels over minstens twee weken, inclusief maand- en jaarprocessen. Groepeer op reden. Er is nog geen scherm voor; een `grep` in de PHP-errorlog of de logreader volstaat.
2. **Reverse proxy of hostnamen.** Origin en `HTTP_HOST` moeten kloppen. Achter ARR/een load balancer, bij `www` en niet-`www`, bij `http`↔`https`-offload of een afwijkende poort geeft dat schendingen die geen aanval zijn. Oplossing: de juiste origins in `csrf_trusted_origins`, niet de controle verzwakken.
3. **`Origin: null`.** Komt voor bij sandboxed iframes, `file://`, en sommige cross-origin redirects. Zoek of een legitieme stroom dit gebruikt.
4. **Integraties die naar `/cma/` posten.** Cypress (geen Origin: toegestaan), SSO-callback (uitgezonderd), uploads (XHR vanaf de eigen site: Origin klopt) en de Rino-/Carta-koppelingen. Controleer per koppeling of ze een Origin sturen en of die klopt.
5. **Alleen Referer.** Sommige privacy-extensies strippen Origin niet maar Referer wel; vaststellen of dat voorkomt.

**Wanneer aanzetten.** Als de log twee weken lang geen schending van een legitieme bron bevat en `csrf_trusted_origins` is ingevuld. Terugdraaien kan zonder deploy: de setting op `report` of `off` zetten (`.env`). Een tweede, aanvullende stap is een Content-Security-Policy in `report-only`; die staat los hiervan.

## Oud-lezen met persistente Access-verbindingen: alternatieven voor "na een schrijfactie vers lezen"

**Gemeten (29-11-2026, echte Access via ODBC, twee processen).** Een persistente verbinding ziet een schrijfactie van een ander proces na **~5 s**; een nieuwe verbinding direct. De ">30 s" uit oktober is niet gereproduceerd. `PageTimeout=0` en `MaxBufferSize` in de DSN veranderden niets.

**Waarom niet "6 s niet-persistent lezen na elke schrijfactie".** Dat kost elke request in dat venster het opnieuw starten van de Access-engine (67 ms of meer), dus precies de winst van persistente verbindingen. Dat is dus geen goede standaard.

**Alternatieven, in volgorde van voorkeur:**
1. **Niets doen.** Het effect is beperkt tot: een request op een *ander* proces binnen ~5 s na een schrijfactie ziet de oude waarde. Een gebruiker die opslaat en meteen ververst kan dat merken.
2. **Het vernieuwinginterval van de engine verlagen.** De Jet/ACE-instelling `PageTimeout` (standaard 5000 ms) staat in het register van de server (`HKLM\SOFTWARE\Microsoft\Office\<versie>\Access Connectivity Engine\Engines\ACE`, voor Jet `...\Jet\4.0\Engines\Jet 4.0`); aan de schrijfkant spelen `ImplicitCommitSync` en `FlushTransactionTimeout` mee. Geen codekosten en geen performanceverlies. **Nog te testen:** welke sleutel de ODBC-driver op deze server leest, en of 500 ms het venster echt verkleint. Vereist beheerdersrechten en een herstart van de werkprocessen.
3. **Gericht vers lezen na een opslag.** Alleen de ene leesactie direct na een opslag (de client weet dat hij net heeft opgeslagen) via `Database::newConnection()`: één extra verbinding per opslag in plaats van een venster van 6 s. Raakt `RecordService::getRecord` en de aanroep vanuit de client.
4. **Kritieke lezers altijd vers**, zoals de gebruikersrechten bij inloggen. Alleen als punt 1 tot problemen leidt.
5. **Een database niet persistent** (alleen `data`, of alleen de tabellen waar dit speelt): kost per request weer de engine-start voor die database.

**Aanbeveling.** Eerst punt 1 aanhouden en kijken of er klachten komen; punt 2 testen op de dev-server omdat het gratis is; punt 3 als dat niet genoeg is.

## `SELECT *`: onderzoek, lage prioriteit, hoog afbreukrisico

**Eerlijk getal.** Eerder noemde ik 26 plekken; dat telde commentaar, documentatie en tests mee. Echte productieplekken met `SELECT *`: **9**.

| Plek | Doel | Oordeel |
|---|---|---|
| `Database.php` `SELECT * INTO [nieuw] FROM [oud]` | tabel kopiëren | Blijft: bewust alle kolommen. |
| `JsonFormService.php` (rond r. 1211) `SELECT * FROM (<query>) AS cma_row WHERE id = …` | één rij uit een willekeurige lijstquery | Blijft: de binnenste query is van de gebruiker, niet op te sommen. |
| `CmaRepository.php` (r. 129) idem met `_subq` | één rij uit een basisquery | Blijft, idem. |
| `JsonFormService.php` (r. ~1856) `return '*'` | alleen als er geen memo-kolommen zijn | Blijft: de code zegt zelf dat het niets kan misgaan. |
| `FormDataProvider.php` r. 263 en `ListServiceHelper.php` r. 52 | terugval als er geen kolommen bekend zijn | Alleen aanpassen als die situatie voorkomt; eerst loggen. |
| `FormDataProvider.php` r. 675 en 940 | volledige rij lezen vóór/na een opslag (oude waarden voor het wijzigingslogboek) | **Enige echte kandidaten**, maar de volledige rij is hier wellicht nodig voor het logboek. |
| `DirectoryUrlService.php` (r. 46) | rij uit een aangewezen tabel op een veld | Kandidaat: waarschijnlijk zijn een paar kolommen genoeg. |

**Waarom hoog risico.** (1) De Access-ODBC-driver geeft MEMO/lange tekstvelden alleen goed terug als ze **achteraan staan en in volgorde worden gelezen**; `Database::openRS` waarschuwt daar zelf voor (`SELECT * — list columns explicitly`). Er bestaat al logica voor (`RecordService::buildSelectFields`), maar elke nieuwe kolomlijst moet die volgorde respecteren, anders komen velden **leeg** terug zonder foutmelding. (2) Formulieren en rapporten verwachten vaak kolommen die niet in de formulierdefinitie staan (het wijzigingslogboek, `afterpost`-waarden). (3) Een schemawijziging kan een expliciete lijst breken waar `*` hem liet werken.

**Waarom lage prioriteit.** Dit zijn enkele-rij-lezingen, geen lijstquery's (die sommen al op). De winst is klein, het risico stil gegevensverlies. De queries kosten 0,5–5 ms (gemeten).

**Voordat iemand dit aanraakt:** (a) meet in de perflog of een van deze plekken ooit traag is (`PerformanceLogger` heeft per aanroep tijden); (b) schrijf een karakterisatietest met een tabel met een MEMO-kolom op Access (op een kopie) die laat zien dat de waarde terugkomt; (c) pas daarna één plek per keer aan.

## Bewust geen actie

- **`form-controller.js` (13.503 regels, één klasse).** Het bestand laadt eenmalig en wordt gecachet (ETag, `max-age` 28 dagen, gzip), dus de omvang kost de gebruiker één keer bandbreedte. Splitsen is alleen nog een onderhoudsvraag, geen performancevraag. (Besluit gebruiker, 29-11-2026.)

## Lijstrenderaars: één DataController, één DataPresentation, vier gegevensvarianten

**Stand.** `TableService`, `JsonFormService`, `SubformService` en `TreeService` bouwen elk hun eigen tabel-HTML en JSON. Letterlijk gedeelde regels zijn beperkt (10–20%), maar het is dezelfde functie vier keer. Agent 1 heeft de methoden in `JsonFormService` (`getTableHtml` 826 → 242 regels, `getRowHtml`), `TreeService::getJsonFormTreeHtml` en `FormDataProvider::saveJsonFormRecord` opgedeeld, met snapshottests (`ListRenderSnapshotTest`, `RowRenderSnapshotTest`, `TreeRenderSnapshotTest`, `SaveRecordSnapshotTest`). `SubformService` (434 regels) en `TableService` (459) zijn nog niet aangeraakt: ze hebben geen testharnas.

**Doel (gebruiker, 29-11-2026).** Splitsen in een **DataController** (welke gegevens: query, filter, sortering, rechten, paginering, het ophalen en wegschrijven) en een **DataPresentation** (hoe ze eruitzien: tabel-HTML, JSON voor `lib-data-table`, boomweergave, rijen, cellen), en daarna de **vier varianten van data** (tabel, formulierlijst, subformulier, boom) als implementaties daarvan.

**Aanpak.**
1. Eerst karakteriseren: snapshottests voor `TableService` en `SubformService`, zoals die er nu voor de andere twee zijn. Zonder dat geen enkele stap.
2. De gedeelde delen eruit halen: kolomdefinitie, celopmaak per veldtype, rijattributen (`data-id`, `data-row-link`), de `lib-table`-wikkel en het JSON-formaat. Eén `DataPresentation` met een HTML- en een JSON-uitvoer.
3. Per variant een `DataController` die alleen weet welke rijen en kolommen er zijn, en niets over HTML. De vier services worden dunne implementaties die een controller en een presentatie samenvoegen.
4. De CMA is nog niet live (zie het plan voor statische klassen), dus dit mag zonder compatibiliteitslaag: nieuwe instanties met constructors in `Cma\`, aanroepers direct meeveranderen.

**Samenhang.** Hoort bij `plans/statische-klassen.md` (fase 6, nieuwe services als instanties) en bij de test-uitbreiding voor `ListService`. Eerst de tests (stap 1), dan pas de omvorming.

## Review cma/ en library/ (15 december 2026): nog open

Uitgevoerd in 1.59.273 (zie de commit). Nog te doen, elk eerst nagaan en meten:

- **Login**: wachtwoorden staan als platte tekst en worden hoofdletterongevoelig met `!=` vergeleken (`cma/login.php`); de sessie-GUID
  komt uit `mt_rand`. Bij geen beheerder maakt elke login-POST `Admin`/`Admin` aan, en de naam `admin` slaat de IP-controle over.
  Plan nodig (password_hash met herberekenen bij inloggen, random_bytes, seeding in een migratie).
- **Sessie zonder GUID-kolom**: `SecurityHelper::guidKlopt()` geeft true als `tblUsers.userGUID` ontbreekt (alleen CMAU is dan een sessie).
- **Rechtencache**: `CMA_access_*` en `CMA_form_rights_*` (Cache::retrieveFromFile) hebben geen vervaltijd en worden niet gewist als
  groepen of rechten wijzigen; lege uitkomsten worden nooit bewaard (elke keer een query).
- **SQL per query opnieuw ontleed** (`SQL::processSQL`, ~0,1 ms per query; bij een UPDATE twee tot drie keer): geheugen per request.
- **Login per request**: drie query's (kolomcheck, gebruiker, apart de GUID) in `SecurityHelper`.
- **Dashboardcijfers** (`api/dashboard_stats.php?action=all`, ~1 s): elke keer opnieuw, `apcu_cache_info()` somt alle sleutels op.
- **user_tips/login**: `SchemaHelper::getColumns` opent een tweede, niet-vaste ODBC-verbinding voor een kolom die een migratie al maakt.
- **`openRS`**: `error_log` bij elke `SELECT *` (ook door de CMA zelf gegenereerd); de Before/After-tekst voor debug wordt altijd gebouwd.
- **Cachelog** staat standaard aan (`cache_log_enabled`) en schrijft per `Cache::get` een regel in één bestand zonder rotatie.
- **Eigen codepaden naast de centrale**: `Cache::executeQuery`, `lib_openRS`, `safeExec`, `getFieldValue` (geen lock-retry, geen
  codering voor ODBC); `executeWithRetry` vangt de verkeerde uitzondering; native ODBC staat twee keer in `Database.php`.
- **`SQL::guidEquals`** plakt een niet-gecontroleerde waarde in de SQL; `quoteIdentifier` geeft voor Access een string in plaats van [naam].
- **Bestandscache** (`cache_directory` leeg) staat in de gedeelde TEMP-map zonder siteprefix.
- **lib-combo**: bouwt bij het laden en bij elke toets de hele lijst met DOM-escaping; de MutationObserver bouwt per parserblok opnieuw.
- **lib-table**: celwaarden 3 tot 4 keer gelezen bij de opbouw; groepen zoeken per hoofdregel in alle kinderen; sorteren verplaatst rij voor rij.
- **lib-data-table**: scrollen tekent bij elke gebeurtenis opnieuw en mist de laatste; escaping via de DOM.
- **lib-table verplaatsen** in de DOM: na opnieuw koppelen zijn de luisteraars weg (`_initialize` stopt bij `_initialized`).
- **class_table.inc**: drie inline handlers per rij, hover zet `className` opnieuw (wist extra klassen).
- **formval_nl.js**: impliciete globals (`objfield`, `strfieldname`, `pClassname`) en foutstatus gedeeld door alle formulieren.
- **lib_404.inc**: `fetch()` op de SQL-string in plaats van op de recordset (de map-404 faalt bij elke cachemisser).
- **lib_xmlsnippets.inc**: de cache-id gebruikt `Request::query($param)` met de waarde als sleutel (pagina's met andere parameters delen een snippet).
- **Dubbele onderdelen**: drie meldingen (Lib_ToonTopNotificatie, lib-toaster, lib-message), drie tooltips, twee uploaders, HTML-escaping
  op twaalf plekken; `TODO.md` en `todo.md` naast elkaar (op Windows hetzelfde bestand).
