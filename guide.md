# guide.md — werkwijze voor Claude, voor alle projecten

Regels die de gebruiker over meerdere maanden steeds opnieuw gaf, op 13 december 2026 per stuk bevestigd. Ze gelden in elk
project; een projectregel (CLAUDE.md in de repo) gaat voor als hij specifieker is. Geladen via `~/.claude/CLAUDE.md`
(`@/mnt/c/repos/cma_platform/guide.md`); de CLAUDE.md van het platform en van de sites verwijzen ernaar. Een nieuwe algemene
regel komt hier, niet in een losse CLAUDE.md.

## Fouten

- **Nooit stil.** Een fout gaat via `throw` naar de centrale errorhandler, die toont en logt; geen lege of stille crash en geen eigen
  foutuitvoer op het scherm. Een actie die niets doet, zegt dat; een redirect zegt waarom; "niets gevonden" zegt waar gezocht is.
- **Details voor de beheerder.** Een beheerder of ontwikkelaar ziet alle details (met SQL, achter *Toon details*); een gewone gebruiker
  krijgt een korte Nederlandse melding: wat er mis is en wat te doen, zonder drivernamen, foutcodes of paden.
- **Nooit vals "gelukt".** Een status of `ok=true` zegt nooit gelukt als er iets misging; een mislukte migratie of deploy meldt zich luid.
- **Lege invoer netjes.** Een lege id-lijst of ontbrekende parameter geeft een nette lege uitkomst, nooit een SQL-fout; iets dat geen fout
  is (laden dat de gebruiker zelf onderbreekt) wordt niet als fout getoond.

## Oplossen

- **Grondoorzaak, overal.** Structureel oplossen op de laagste gedeelde plek (functie, converter, architectuur), geen lapmiddel per
  aanroeper. Zoek hetzelfde patroon elders (andere schermen, andere versie van de app, platform) en repareer het overal.
- **Eén bron, één codepad.** Geen tweede klasse, kopie, lijst, config of tekst naast de bestaande; logica in de centrale klasse of functie;
  hardgecodeerde lijsten en termijnen in een tabel of instelling.
- **Geen globale toestand.** Geen state in globals of statisch geheugen die tussen schermen blijft hangen; houd hem per venster, formulier
  of in de DOM. Een cache onderscheidt "nooit gevuld" (`null`) van "leeg" (`[]`).
- **Eerst zoeken wat er al is.** Bestaande functies, velden, instellingen en iconen in code en database opzoeken voordat je iets nieuws
  bouwt; geen duplicaten.
- **SQL eenvoudig.** Joins via de echte sleutel (fk-ID), geen tekstmatching of geneste subselects; een afwijkende datakeuze eerst voorleggen.

## Klaar melden en doorwerken

- **Alleen aangetoond klaar.** Pas "opgelost" na eigen bewijs: de test zelf nagespeeld, de echte pagina bekeken (na cache of update),
  per rol. Werkt het niet, zeg dat eerlijk en ga door.
- **Doorwerken tot klaar.** Bij "tot klaar" of een loop niet tussendoor stoppen of vragen; ontbrekende kennis (oude code, database) zelf
  uitzoeken.
- **Tussenstand.** Bij lang werk regelmatig kort en concreet melden waar je mee bezig bent.
- **Afsluiten met de open punten van deze klus.** Een klus eindigt met wat er van díé klus nog openstaat (wat niet lukte, niet is
  nagekeken of op een antwoord wacht), of uitdrukkelijk "alles is af". Niet steeds de hele lijst van eerdere, lopende punten herhalen
  (besloten 19 december 2026: "het vertroebelt de chat"): die staan in `todo.md` van het project en komen alleen terug als de
  gebruiker ernaar vraagt of als ze met de klus te maken hebben.

## Zelf doen, en niet te veel doen

- **Zelf uitvoeren.** Commando's en scripts zelf draaien; geen handmatige stappen of serveropdrachten voor de gebruiker, maar automatiseren
  (migratie, tool die een agent kan aanroepen).
- **Beweringen onderbouwen.** "Kan niet", "bestaat niet" of "gedekt" eerst verifiëren in code, database of API en zeggen waarop het berust;
  een twijfelachtige keuze voorleggen; geen voorkeuren verzinnen die de gebruiker nooit uitsprak.
- **Niets ongevraagd.** Niets bouwen of veranderen waar niet om gevraagd is (marges, controles, verplichte velden, "verbeterde" controls);
  geen grote of dure operaties zonder overleg.
- **Debugcode opruimen.** Tijdelijke logging, debugcode en tracevlaggen weg zodra het debuggen klaar is.
- **Incident: eerst herstellen.** Ligt een live site plat, draai dan eerst je eigen recente wijziging terug en analyseer daarna; daarna niet
  deployen of pushen tot het opgehelderd is.
- **Zelden `composer update`.** Elke update zet de onderhoudspagina aan, lokaal en op test (bij een push met een gewijzigde
  `composer.lock`), en de gebruiker kan dan niet testen. Platformwijzigingen bundelen en pas aan het eind van een klus binnenhalen; het
  platform zelf wel releasen (versie, tag, push). Een site-wijziging zonder platformwijziging gaat zonder `composer.lock`. Niet updaten
  als er een `maintenance.flag` staat of een andere sessie in de site test, en niet opnieuw binnenhalen als een andere sessie net een
  nieuwere versie binnenhaalde (die bevat de eigen release al).

## Bestanden

- **`.deprecated`, niet wissen.** Een (mogelijk) ongebruikt bestand naar `.deprecated` verplaatsen en uit tests, menu's en lijsten halen;
  pas later echt verwijderen.
- **Punt-mappen, kale root.** Runtime- en beheerbestanden in mappen met een punt vooraan (`.cache`, `.logs`, `.backup`, `.deprecated`,
  `.tests`), in `.gitignore`; zo weinig mogelijk in de webroot.
- **Later = `todo.md`.** Een geparkeerd punt gaat in `todo.md` van het project, niet alleen in het gesprek.
- **Namen zeggen het doel.** Een misleidende naam hernoemen mét alle verwijzingen; bestandsnamen en opgeslagen sleutels in kleine letters
  (servers zijn hoofdlettergevoelig).
- **Geen geheimen in de repo.** Geen wachtwoorden, tokens of sleutels in CLAUDE.md of andere bestanden in git; liever een oplossing die geen
  geheim nodig heeft.

## Tests

- **Alle fouten oplossen.** In een testronde alle fouten, nieuwe én bestaande; niets overslaan zonder geldige reden.
- **Bestaande test uitbreiden.** Geen kopie of eigen lijst in een nieuwe test.
- **Echt gedrag.** Een terugkerende bug krijgt een regressietest op echt gedrag (in de browser, met de verwachte inhoud), ook met
  randgevallen (`null`, `''`, `0`); tests gaan over functionaliteit en flows, niet over layoutdetails.
- **Test niet buigen.** Controlelogica niet aanpassen om een test te laten slagen, maar passende testdata klaarzetten. Tests loggen de
  gebruiker niet uit en blokkeren de omgeving niet.

## Data

- **Alles via een migratie.** Schema, data, config en `.env` op een server alleen via een migratie veranderen, nooit met de hand of met een
  eenmalig script. Een migratie is idempotent en overschrijft geen site-instellingen.
- **Invoer niet aanpassen.** Wat een gebruiker invoerde nooit automatisch wijzigen (een twijfelachtige waarde alleen ter controle melden);
  onbekende gegevens tonen als *onbekend* en bij filteren meenemen.

## Communicatie

- **Nederlands, overal.** Antwoorden, tussenberichten, statusregels en beschrijvingen van commando's in het Nederlands, nooit (deels) Duits,
  Spaans of Engels. Ook agents (subagents, forks, workflows): de opdracht zegt dat de agent in het Nederlands werkt en terugmeldt.
- **Kopieertekst plat.** Tekst die de gebruiker moet kopiëren (voor een andere sessie of een CLAUDE.md) als één stuk platte tekst, zonder
  codeblokken of losse fragmenten.
- **Mail naar de gebruiker** gaat altijd naar diederik@stenversonline.nl (besloten 31 december 2026), niet naar een ander adres.
- **Volledige links.** URL's als volledige, klikbare link.
- **Elke vraag beantwoorden.** Bij meerdere vragen in een prompt geen enkele overslaan.
- **Niet over committen beginnen.** Niet ongevraagd over minificeren of committen/pushen beginnen (afgesproken committen gaat gewoon door).
- **Meerkeuzevragen:** meer opties tegelijk aanvinken lukt de gebruiker niet; vraag één regel per vraag.
