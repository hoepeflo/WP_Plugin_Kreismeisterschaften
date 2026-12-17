# Anleitung für die Vereine

`../../assets/anleitung/KM-Portal-Anleitung-Vereine.pdf` ist die fertige Anleitung zum Weitergeben an die
Vereine. Quelle ist `anleitung-vereine.html` in diesem Ordner, die Screenshots liegen
daneben. Alle abgebildeten Namen, Vereine und Ergebnisse sind Musterdaten.

## Neu erzeugen

1. Musterdaten in einer Testinstallation anlegen (Sportjahr mit laufender Meldephase,
   Verein „SV Musterhausen“, einige Schützen mit Meldungen und Mannschaft, Schießstand mit
   12 Ständen, freigegebener Wettkampftag).
2. Screenshots in diesen Ordner legen (Dateinamen wie in der HTML-Datei, Breite 1100 px,
   doppelte Pixeldichte, mobile Ansicht 420 px).
3. Version und Stand in `anleitung-vereine.html` anpassen.
4. PDF drucken, zum Beispiel über den Druckdialog des Browsers (A4, Hintergrundgrafiken
   aktivieren, Ränder 18/16 mm) oder per Kommandozeile mit Chromium/Playwright.

Das Gegenstück für den KSV liegt unter `../anleitung-admin/`.

Die fertige PDF liegt unter `assets/`, damit sie mit dem Plugin ausgeliefert wird: Die Mail mit
dem Zugangslink verlinkt sie (Einstellungen > Mails & Erinnerungen > „Anleitung für die
Vereine“; dort lässt sich stattdessen auch eine Adresse aus der Mediathek eintragen). Nach dem
Neu-Erzeugen die PDF dort ersetzen.
