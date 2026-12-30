# Ausgaben: DAVID21-Export und PDF-Meldelisten

Backend „KM-Portal → Meldelisten und Export“. Grundlage sind die neutralen Meldezeilen aus
`Application\ExportService::zeilen()`: Meldungen mit Startrecht, ohne offenen Konflikt,
nicht abgemeldet, standardmäßig nur aus **eingereichten** Vereinsmeldungen (Entwürfe
lassen sich zuschalten). Jeder Export wird in `kmm_export` mit Zeitstempel, Umfang,
Zeilenzahl und Benutzer protokolliert (Grundlage für „Änderungen seit Export“ in Phase 2)
und erscheint im Änderungsprotokoll.

## Meldungen für die Auswertung (DAVID21)

Laut NSSV-Anleitung „Durchführung einer Kreismeisterschaft“ (DAVID21+, Abschnitt IV.C) werden
Meldungen als Datei „Meldungen-VN-XXX“ je Verein eingelesen, gespeichert als TXT mit TAB;
DAVID kann ein ganzes Verzeichnis solcher Dateien auf einmal einlesen.

- **Format TXT (Standard):** fest wie die Beispieldatei: Tab, Windows-1252 (ANSI), CRLF,
  Kopfzeile, ganze Ringe als `1,0`, Verband = VN-Nummer, Nicht-Meldung leer oder 1, DAS 0,
  Mannschaft = Mannschaftsnummer oder leer (`David21Exporter::auswertung()`).
- **Format CSV:** wie bisher laut Einstellungen.
- **Dateien:** alle Vereine als ZIP mit je einer `Meldungen-VN-<VN-Nummer>.txt`
  (Standard, `meldungen-je-verein-km<Jahr>[-Kennzahl].zip`), nur ein Verein (z. B. nach
  Nachmeldung) oder alle Vereine in einer Datei.
- **Nur noch nicht verarbeitete Meldungen** (Häkchen, Standard aus): nimmt nur Meldungen mit
  Verarbeitungsstatus „ungeprüft“ auf, z. B. für Nachträge. Wird ein Mannschaftsschütze
  nachgemeldet, steht nur er in der Datei; die Mannschaft wird in DAVID zusammengeführt.
  Dateiname mit Zusatz `-nachtrag`, Protokolltyp `david_nachtrag`.
- **Disziplinen:** Auswahlliste zum Aufklappen (wie bei Schießständen), keine Auswahl = alle.
  Schnellwahl „alle Luftdruck“ / „alle Feuerwaffen“ für Gewehr und Pistole (getrennte
  Meldedateien); Zuordnung `Domain\Waffenart` (Luftdruck = Bezeichnung mit Luft/LG/LP,
  übrige 1.x/2.x = Feuerwaffe; Flinte, Vorderlader usw. bleiben außen vor). Auch bei den PDF-Meldelisten.
  Dateiname mit Kennzahl (eine) bzw. `<n>-disziplinen` (mehrere).
- Protokoll: Exporte eines einzelnen Vereins werden als `david_verein` protokolliert und
  setzen die Liste „Änderungen seit dem letzten DAVID21-Export“ nicht zurück.

## DAVID21-CSV

Exporter `Infrastructure\Export\David21Exporter` hinter `Domain\Export\ExporterInterface`;
kein anderer Teil des Codes kennt DAVID. Spalten wie im Muster:

| Spalte | Inhalt |
|---|---|
| Kennzahl | Disziplin + Nummer der Einzel-Startklasse (1.22.10); MixTeam je nach Einstellung der Disziplin Team- oder Geschlechterklasse |
| Name, Vorname | aus der Schützenliste |
| Verband | = VN-Nummer (Einstellung: VN-Nummer / leer / fester Wert) |
| VN-Nummer, VN-Name | Verein |
| Meldeergebnis | Zehntel mit Dezimalkomma (389,4); ganze Ringe als 375 oder 375,0 (Einstellung); leer wenn nicht angegeben |
| Geburtsdatum | TT.MM.JJJJ |
| Mitgliedsnummer | 9 Ziffern als Text |
| Nicht-Meldung | 1 oder leer (wie Beispieldatei; Checkbox „Nicht zur LM melden“ der Einzelmeldung; 1 = nicht zur Landesmeisterschaft weitermelden) |
| DAS | 0 |
| Mannschaft | Mannschaftsnummer je Verein und Disziplin oder leer |

Einstellungen (bis der Testimport sie klärt): Trennzeichen (`;`, `,`, Tab), Zeichensatz
(Windows-1252, UTF-8, UTF-8 mit BOM), Kopfzeile, ganze Ringe, Feld „Verband“. Zeilenende
CRLF, Felder mit Trennzeichen oder Anführungszeichen werden in Anführungszeichen gesetzt.
Bogen wird nicht exportiert. Umfang: gesamt oder eine Disziplin. Dateiname
`david21-km<Jahr>-<alle|Kennzahl>.csv`. Sortierung: Kennzahl, Startklasse, Verein, Name.

Kennzahlen mit Buchstaben (1.56S, 1.58 O, 2.03 F) werden unverändert übernommen
(1.56S.10); ob DAVID sie so erwartet, klärt der Testimport.

## Kontrolle „Nicht zur LM melden“

Vor dem Export soll der KSV einmal prüfen, ob der Haken überall richtig gesetzt ist
(`Application\LmKontrolle`, Abschnitt oben auf „Meldelisten und Export“, nur für Admins).

- Liste je Verein: Zahl der Meldungen, Zahl der Haken, Starter mit Haken, „Bearbeiten“
  (Admin-Modus). Grundlage sind dieselben Meldungen wie im DAVID21-Export.
- „Kontrolliert, alles richtig gesetzt“ speichert Zeitpunkt, Benutzer und eine Prüfsumme des
  Standes (Option `kmm_lm_kontrolle`) und schreibt einen Protokolleintrag. Kommen danach
  Meldungen dazu, fallen welche weg oder ändert sich ein Haken, ist die Kontrolle wieder offen.
- Solange sie offen ist, steht nach Meldeschluss ein Punkt unter „Als Nächstes“ in der
  Übersicht und ein Hinweis am Download-Knopf. Der Export wird nicht gesperrt.

## PDF-Meldelisten

`Application\PdfMeldelisten` (mPDF, A4 quer, `templates/pdf/meldelisten.php`), auch für Bogen.

- Umfang: alle Disziplinen, eine Wettbewerbsgruppe oder ausgewählte Disziplinen (Mehrfachauswahl); jede Disziplin
  beginnt auf einer neuen Seite.
- Vereine: optional ein oder mehrere Vereine auswählen (leer = alle); Titel und Dateiname
  nennen den Verein bzw. die Anzahl.
- Gruppierung nach Verein oder nach Startklasse; innerhalb alphabetisch nach Name.
- Spalten: Kennzahl, Name, Startklasse (bzw. Verein) mit eigentlicher Klasse in Klammern,
  Jahrgang, Mitgliedsnummer, Ergebnis, Mannschaftsnummer (bei Klassengruppierung mit
  VN-Nummer), Hinweis (Höhermeldung, Para-Klasse, Entwurf).
- Dateiname `meldeliste-km<Jahr>-<alle|Gruppe|Kennzahl>-nach-<verein|klasse>.pdf`.
