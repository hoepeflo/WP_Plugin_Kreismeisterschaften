# KSV KM-Portal (WordPress-Plugin)

Meldeportal der Vereine des Kreisschützenverbands Fallingbostel zur Kreisverbandsmeisterschaft. Das Plugin heißt im WordPress-Menü „KM-Portal"; Ordner, Text-Domain, Datenbanktabellen und Präfix bleiben unverändert (`ksv-km-meldeportal`, `kmm_`).
Plugin von Florian Höper (https://github.com/hoepeflo).

Verbindliche Grundlage ist das Konzept unter `docs/KM-Meldeportal_Konzept.md`.

## Ordner

| Ordner | Inhalt | Im ZIP |
|---|---|---|
| `ksv-km-meldeportal.php` | Plugin-Hauptdatei (Header, Konstanten, Bootstrap) | ja |
| `src/` | PHP-Klassen, Namespace `KSV\KMM` (PSR-4) | ja |
| `templates/` | Serverseitige Templates (Vereinsoberfläche, Mails) | ja |
| `assets/` | CSS/JS ohne Build-Schritt | ja |
| `languages/` | Text-Domain `ksv-km-meldeportal` | ja |
| `vendor/` | Composer-Laufzeitabhängigkeiten (mPDF für die PDF-Ausgaben) | ja, vom Build erzeugt |
| `docs/` | Konzept, Datenmodell, Installation, Quellen | nein |
| `tools/` | Konvertierungsskript, Build-Skript | nein |
| `tests/` | PHPUnit-Tests | nein |

## Kollisionsfreiheit zum Ergebnis-Plugin

| Bereich | Präfix / Name |
|---|---|
| PHP-Namespace | `KSV\KMM` |
| Datenbanktabellen | `{wp_}kmm_*` |
| Optionen, Transients | `kmm_*` |
| Hooks, Cron-Events | `kmm_*` |
| Capabilities | `kmm_manage`, `kmm_view` |
| REST-Namespace | `kmm/v1` (App-Schnittstelle: gemeinsamer Namespace `ksv-app/v1`, Route `/km`) |
| Query-Var / Route | `kmm_route`, Standard `/km-meldung/` |
| Text-Domain | `ksv-km-meldeportal` |
| Cookie | `kmm_sitzung` |
| Shortcode | `kmm_startplan`, `kmm_ergebnisse` (mit Schalter „Anzeige übernehmen“ auch `srd_km`, siehe `docs/ERGEBNISSE-INTEGRATION.md`) |

## Entwicklung

```bash
composer install          # Dev-Abhängigkeiten (PHPUnit, PHPStan, WordPress-Stubs)
composer test             # Unit-Tests
composer stan             # statische Analyse
composer lint             # php -l über alle Dateien
composer check            # alles zusammen
bash tools/build-zip.sh   # installierbares ZIP nach build/
```

## Vereinsoberfläche

Route `/km-meldung/` nach Anmeldung per Zugangslink: vier Schritte Schützen, Meldung, Mannschaften, Prüfen & Einreichen; PDF der eigenen Meldung unter `/km-meldung/pdf/`. Serverseitig gerendertes Gerüst (`templates/frontend/app.php`) plus Vanilla-JS (`assets/frontend/app.js`) über die REST-Endpunkte `kmm/v1` (`src/Http/RestApi.php`). Beschreibung in `docs/VEREINSOBERFLAECHE.md`.

## Backend

| Seite | Inhalt |
|---|---|
| Übersicht | Statusübersicht aller Vereine (Offen/Entwurf/Eingereicht, Einzelmeldungen, Mannschaften, fehlende Ergebnisse, Konflikte, Startgeld, Zugang), Details je Verein, Erinnerung jetzt senden |
| Vereine | Name, VN-Nummer, mehrere Adressen, aktiv; Zugangslink senden (einzeln / alle), aktuellen Vereinslink kopieren (Support), Linkstatus, Mailstatus |
| Meldungen prüfen | Verarbeitungsstatus je Einzelmeldung (ungeprüft / verarbeitet / nicht startberechtigt mit Grund), Filter nach Verein, Gruppe, Disziplin, Status; Entwürfe über den Statusfilter nur ansehen; Sammelaktion; Referenten nur im Zuständigkeitsbereich |
| Meldelisten und Export | DAVID21-Meldedateien (TXT mit Tab wie Musterdatei, ZIP je Verein / ein Verein / gesamt) und PDF-Meldelisten (Umfang, Gruppierung), Export-Protokoll |
| Belege | Buchhaltungsbelege je Verein (Startgeldpositionen, PDF), Vorschau auch für Entwürfe |
| Wettkampftage | Einheiten, Durchgänge, Zulassungen, Freigabe, Restverteilung, Startplan-Matrix mit Verschieben per Ziehen oder zwei Klicks, Veröffentlichung, PDF-Startplan |
| Schießstände | Stammdaten mit Standgruppen; am Wettkampftag nur noch ankreuzen |
| Infos und Downloads | Ausschreibungen, Pläne und Links je Jahr, gruppiert wie auf der öffentlichen KM-Seite |
| Ergebnisse | Ergebnisse hochladen (je Platz oder viele Dateien), Archiv (`docs/ERGEBNISSE-INTEGRATION.md`) |
| Sportjahre | anlegen (mit Klassensatz nach Konzept 4.1), Meldebeginn/-schluss/Erinnerung, aktivieren, ins Folgejahr kopieren, löschen |
| Disziplinen und Regeln | je Sportjahr: Klassen, Disziplinen, Regelmatrix je Disziplin, Startgeldtarife |
| Disziplinen und Regeln → Import / Export | Regeltabelle als JSON (Format siehe `docs/REGELTABELLE-FORMAT.md`) |
| Einstellungen | Route, offene Punkte aus Konzept 13 (Nicht-Meldung, FITASC, CSV-Format …), Mail-Absender |
| Einstellungen → Ergebnisseite | Ergebnisordner, Seite, Adresspräfix, Schalter „Anzeige übernehmen“ |
| Einstellungen → Referenten | beliebige WordPress-Benutzer mit Rechten und Zuständigkeit (Gruppe/Disziplin) |
| Protokoll und Sicherung | Änderungsprotokoll (wer, wann, was) mit Filtern nach Sportjahr, Verein, Akteur und Text |
| Protokoll und Sicherung → Sicherung | Verschlüsselte externe Sicherung aller Daten (täglich im Zeitraum, nach Meldungen und Startplan-Freigaben), Schlüsselpaar, Wiederherstellung (`docs/SICHERUNG.md`) |
| Protokoll und Sicherung → System | Schema-Version, Tabellen, Cron, Migration erneut ausführen |

Seiten mit „→“ haben keinen eigenen Menüpunkt, sondern sind über die Reiter der genannten
Seite erreichbar (`Menu::UNTERSEITEN`).

## App-Schnittstelle

Das Plugin ist ein App-Modul der App „KSV Fallingbostel“ (Flutter + Firebase).
**Verbindlich ist der API-Vertrag im Repository `APP_KSV-Fallingbostel`, Datei
`docs/API-VERTRAG.md`** (Abschnitte 1, 2 und 3.3). Änderungen an Endpunkt oder Ereignissen
werden zuerst dort eingetragen und erst dann hier umgesetzt; Datenmodell-Änderungen am
Sportjahr oder Wettkampftag immer gegen den Vertrag prüfen (Tests unter `tests/Unit/App/`).

| Teil | Umsetzung |
|---|---|
| `GET /wp-json/ksv-app/v1/km` | öffentlich, `src/Http/AppApi.php`; Inhalt aus `src/Application/App/KmAbbild.php`: aktives Sportjahr (oder `null`) mit `phase` aus `Meldephase`, nicht ausgeblendete Wettkampftage (`geplant` / `buchbar` / `veroeffentlicht`), `startplan_url` nur bei veröffentlichtem Tag mit veröffentlichtem Kalenderbeitrag, Links. ISO 8601 in der WordPress-Zeitzone, `ETag` + `Cache-Control: public, max-age=300`, `304` bei passendem `If-None-Match`. Keine Personendaten. |
| `links.startplaene` | erste veröffentlichte Seite mit `[kmm_startplan]` ohne `tag`-Attribut, sonst `null`; Filter `kmm_app_startplaene_url` |
| Ereignisse | `do_action('ksv_app_ereignis', …)` – ohne KSV App Connector wirkungslos. Texte in `src/Application/App/KmEreignis.php`, Entscheidung in `KmAusloeser.php`, Auslösen in `KmApp.php`. |
| `kmm.meldung_offen.<sportjahr_id>` | stündlicher Cron, sobald `meldung_beginn` des aktiven Sportjahres erreicht ist; Schalter „Push bei Meldebeginn“ am Sportjahr |
| `kmm.erinnerung.<sportjahr_id>` | stündlicher Cron zu `erinnerung_am` (vor Meldeschluss); Schalter „Push zur Erinnerung“. Ohne Erinnerungszeitpunkt keine Erinnerung (Hinweis im Backend). |
| `kmm.startplaetze.<tag_id>` / `kmm.startplan.<tag_id>` | `StartplanService::freigeben()` / `veroeffentlichen()`, Häkchen „Auch als Push-Nachricht senden“ (Standard an), nur für das aktive Sportjahr |
| `kmm.geaendert.<unixzeit>` | ohne Push, Abgleich `km`; einmal je Request nach Änderungen an Sportjahr, Wettkampftag oder Schießstand (über den Hook `kmm_protokolliert`); außerdem aus dem stündlichen Cron, sobald die Meldephase (`vor_beginn`/`offen`/`geschlossen`) allein durch die Uhr gewechselt hat (zuletzt gemeldeter Stand in der Option `kmm_app_phase`) |

Jedes Push-Ereignis wird je Sportjahr bzw. Wettkampftag nur einmal ausgelöst (Vermerk-Spalten,
Schema-Version 5). Zeitgesteuerte Ereignisse werden höchstens 24 Stunden nach dem Zeitpunkt
nachgeholt – beim ersten Einspielen des App-Moduls entstehen so keine Nachrichten für
längst Vergangenes. Ruhezeiten und Textvorlagen regelt der Connector.

## Veröffentlichter Startplan

Shortcode `[kmm_startplan]` für jeden Beitrag und jede Seite, auch für bestehende
Kalendertermine – unabhängig vom Kalender-Plugin:

```
[kmm_startplan tag="12"]                    ein Wettkampftag
[kmm_startplan tag="12" disziplin="1.10"]   nur eine Disziplin
[kmm_startplan]                             alle veröffentlichten Tage
```

Der Plan erscheint als Raster wie ein Stundenplan: Zeilen sind die Durchgänge mit ihrer
Uhrzeit, Spalten die Stände, in der Zelle Verein, Name und Startklasse. Die Disziplin
steht nur dann am einzelnen Startplatz, wenn es an dem Tag mehrere gibt – sonst reicht
die Kopfzeile. Er zeigt erst nach der Veröffentlichung Inhalte und nur Name,
Vorname, Verein, Startklasse, Einheit/Position und Uhrzeit. Dasselbe Raster gibt es als
PDF im Querformat für den Aushang. Beschreibung: `docs/STARTPLAN.md`.

## Öffentliche Meldungsübersicht

Shortcode `[kmm_meldungen]` auf einer beliebigen Seite: Tabelle aller aktiven Vereine
(mit Vereinsnummer, danach sortiert) mit Status (noch keine Meldung, Entwurf, abgesendet, verarbeitet), Datum und Haken je
gemeldeter Kategorie, im aktiven Sportjahr (oder `sportjahr="ID"`). Keine Namen, keine
Anzahlen; Kategorien erst nach dem Absenden. Die Seite wird vom Seitencache ausgenommen.

- Vereine mit dem Häkchen „Testverein“ (Backend → Vereine) erscheinen nicht.
- Die Kategorie ergibt sich aus Kennzahl, Wettbewerbsgruppe und Bezeichnung
  (`src/Domain/Meldekategorie.php`). Eine Spalte erscheint, wenn mindestens eine ihrer
  Disziplinen angeboten wird oder gemeldet wurde.
- „Verarbeitet“ ist derselbe abgeleitete Status wie im Backend. Ändert ein Verein nach dem
  Wiederöffnen eine verarbeitete Einzelmeldung (Ergebnis, Klasse, Mannschaft), steht sie
  wieder auf „ungeprüft“; Änderungen im Backend und „nicht startberechtigt“ bleiben stehen.

Das Widget „KM-Meldungen“ auf dem WordPress-Dashboard (`src/Admin/DashboardWidget.php`, nur
für Administratoren des Portals) zählt dieselben Vereine mit demselben Status und listet,
was noch zu verarbeiten ist. Auch die Kacheln der Seite
„Übersicht“ zählen Testvereine nicht mit.

## Testvereine

Ein Verein mit dem Häkchen „Testverein“ (Backend → Vereine) bleibt gespeichert, fehlt aber in
allen Auswertungen (`VereinRepository::test_ids`): Zahlen der Übersicht, „Meldungen prüfen“,
DAVID21-Export, PDF-Meldelisten, Belege, Startgeld, Startplan, Erinnerungsmails und Zahlen des
Jahresabschlusses. Zum Testen das Häkchen entfernen, danach erscheint alles wieder.

Startplan: Schon gebuchte Plätze eines Testvereins bleiben besetzt, damit niemand sie
überbucht. Im Backend steht dort „Testverein“, öffentlich und im PDF fehlen sie. Solange das
Häkchen gesetzt ist, kann der Verein nicht buchen, und die Restverteilung übergeht ihn.

Konvertierungsskript und Bogen-Vorlage: `tools/README.md`. Ergebnis für 2026: `docs/regeltabelle-2026.json`, `docs/pruefbericht-2026.md`, `docs/regeltabelle-2026-uebersicht.md`.

Installation, Caching-Ausschluss und Server-Cronjob: `docs/INSTALLATION.md`.
Datenmodell: `docs/DATENMODELL.md`. Regel-Engine: `docs/REGEL-ENGINE.md`. Zugang der Vereine: `docs/ZUGANG.md`. Vereinsoberfläche: `docs/VEREINSOBERFLAECHE.md`. Ausgaben: `docs/EXPORT.md`. Testlauf: `docs/CHECKLISTE-TESTLAUF.md`. Austauschformat der Regeltabelle: `docs/REGELTABELLE-FORMAT.md`.

Phase 2: Änderungen nach Meldeschluss `docs/AENDERUNGEN-NACH-MELDESCHLUSS.md`, Sammelmail `docs/SAMMELMAIL.md`, Belege `docs/BELEGE.md`, Referenten `docs/REFERENTEN.md`, Startplan `docs/STARTPLAN.md`, Abschluss und Anonymisierung `docs/ABSCHLUSS.md`, externe Sicherung `docs/SICHERUNG.md`, Ergebnisdienst `docs/ERGEBNISSE-INTEGRATION.md`.

Anleitungen zum Weitergeben: `assets/anleitung/KM-Portal-Anleitung-Vereine.pdf` (für die Vereine; wird mit dem Plugin ausgeliefert und in jeder Mail mit Zugangslink verlinkt) und `docs/KM-Portal-Anleitung-Administratoren.pdf` (für Administratoren und Referenten des KSV).
