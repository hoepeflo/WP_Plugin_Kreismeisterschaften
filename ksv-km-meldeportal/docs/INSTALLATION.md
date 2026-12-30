# Installation und Betrieb

## Voraussetzungen

- WordPress ab 6.4, PHP 8.1 oder neuer (Ziel: 8.3)
- Permalinks nicht auf „Einfach" (die Route `/km-meldung/` braucht Rewrite-Regeln)
- Mailversand über WP Mail SMTP (das Plugin nutzt ausschließlich `wp_mail()`)
- PHP-Erweiterungen mbstring und gd (für mPDF); das Plugin wird mit `vendor/` ausgeliefert (Build-Skript oder Deploy-Job erledigen `composer install --no-dev`)
- Schreibrecht auf `wp-content/uploads/kmm-tmp/` (temporäre Dateien von mPDF, wird automatisch angelegt)

## Installation

1. ZIP mit `bash tools/build-zip.sh` erzeugen (oder aus dem Release nehmen).
2. Im Backend unter „Plugins → Installieren → Plugin hochladen" das ZIP hochladen und aktivieren.
   Alternativ den Ordner `ksv-km-meldeportal/` per FTP nach `wp-content/plugins/` legen.
3. Bei der Aktivierung werden die Tabellen `wp_kmm_*` angelegt, die Rewrite-Regeln
   aktualisiert und das Cron-Ereignis `kmm_hourly` geplant.
4. Unter „KM-Portal → Protokoll und Sicherung → System" prüfen: alle Tabellen „vorhanden", Schema-Version
   gleich der Code-Version.

## Auslieferung per GitHub Actions

Jeder Push auf `main` startet `.github/workflows/deploy.yml`. Der Job „KM-Portal per SFTP"
baut das Plugin (Composer ohne Dev-Pakete, nur die DejaVu-Schriften von mPDF) und lädt es
mit `tools/deploy-sftp.sh` in den Plugin-Ordner der Website.

- **Eigener SFTP-Benutzer** (IONOS: „SFTP & SSH"), Startverzeichnis
  `wp-content/plugins/ksv-km-meldeportal/`. Hinterlegt als Secrets `KMM_FTP_HOST`,
  `KMM_FTP_USER` und `KMM_FTP_PASS` – die Namen stammen aus der FTP-Zeit, gemeint ist
  SFTP auf Port 22 (abweichend: Repository-Variable `KMM_FTP_PORT`). Der FTP-Zugang des
  Ergebnis-Plugins taugt dafür nicht, er startet in dessen Ordner.
- **Schutz:** Vor dem Upload prüft das Skript, dass im Ziel `ksv-km-meldeportal.php` liegt
  und es kein WordPress-Hauptordner ist. Sonst bricht es ab, ohne etwas zu verändern, und
  nennt den Grund (Anmeldung abgelehnt, falscher Ordner, Server nicht erreichbar).
  Fehlen die Secrets, wird der Upload mit einer Warnung übersprungen.
- **Nur Änderungen:** Auf dem Server liegt `.kmm-deploy-state` mit den Prüfsummen des
  letzten Uploads. Hochgeladen wird, was davon abweicht; gelöscht wird nur, was ein
  früherer Upload selbst angelegt hat. Die Hauptdatei mit der Versionsnummer geht zuletzt
  hoch, damit die Seite erst auf neue Stylesheets verweist, wenn sie da sind.
- **ZIP:** Dasselbe Paket hängt 30 Tage als Artefakt am Lauf (GitHub → Actions → Lauf →
  „Artifacts"). Es enthält den Ordner `ksv-km-meldeportal/` und lässt sich im Backend
  unter „Plugins → Installieren → Plugin hochladen" einspielen.
- Weicht der Zielordner vom Startverzeichnis ab, die Repository-Variable
  `KMM_FTP_SERVER_DIR` setzen.

Der erste Lauf in einen Ordner lädt alle Dateien hoch; danach nur noch die geänderten.
Das Skript lässt sich auch von Hand starten: `KMM_SFTP_HOST=… KMM_SFTP_USER=…
KMM_SFTP_PASS=… bash tools/deploy-sftp.sh <Ordner mit dem gebauten Plugin>`.

## Darstellung: eigene Seite oder im Rahmen der Website

Unter „KM-Portal → Einstellungen → Darstellung" lässt sich die Vereinsoberfläche in den
Rahmen der Website setzen (Kopf, Menü und Fuß des Themes). Standard ist aus: Dann läuft das
Portal als eigene Seite im Erscheinungsbild der Website, und auf der Meldeseite läuft nur
Code des Plugins.

Nach dem Einschalten einmal prüfen – am PC und am Handy, angemeldet über einen Zugangslink:

1. Kopf und Fuß der Website erscheinen wie auf den übrigen Seiten.
2. Schrift, Knöpfe, Tabelle und Eingabefelder des Portals sehen aus wie vorher.
3. Dialoge („Neuer Schütze", „Neue Mannschaft") liegen über dem Kopf der Website.
4. Nach einem Tabwechsel weiter unten auf der Seite stehen die Tabs unter dem Kopf, nicht dahinter.
5. Cookie-Banner, Pop-ups oder Chat-Fenster der Website stören die Meldung nicht.

Stimmt etwas nicht, den Haken wieder entfernen – die eigene Seite ist sofort zurück.
Adresse, Zugangslinks und die Cache-Ausschlussregel ändern sich in keinem Fall.

Updates per FTP (ohne erneute Aktivierung) werden erkannt: Weicht die gespeicherte
Schema-Version vom Code ab, läuft die Migration beim nächsten Backend-Aufruf
automatisch. Auf der Systemseite kann sie jederzeit erneut angestoßen werden.

## Caching: WP Fastest Cache

Die Meldeseiten dürfen nie aus dem Seitencache kommen, sonst könnte Verein A die Seite
von Verein B sehen. Das Plugin setzt auf allen Seiten unter `/km-meldung/`
`DONOTCACHEPAGE`, `nocache_headers()` und `Cache-Control: no-store`. Zusätzlich muss
die Route im Caching-Plugin ausgeschlossen werden:

WP Fastest Cache → Reiter „Exclude" → „Add New Rule":

| Feld | Wert |
|---|---|
| Typ | Pages |
| Bedingung | Start With |
| Wert | `km-meldung` |

Außerdem unter „Exclude" eine Cookie-Regel anlegen, damit Besucher mit Sitzung nie
gecachte Seiten erhalten:

| Feld | Wert |
|---|---|
| Typ | Cookies |
| Bedingung | Contains |
| Wert | `kmm_sitzung` |

Nach dem Anlegen der Regeln den Cache einmal komplett leeren („Delete Cache and Minified
CSS/JS"). Falls ein anderer Slug als `km-meldung` eingestellt wird (Einstellung
`route_slug`), die Regel entsprechend anpassen.

Bei Ausschluss über `.htaccess`-Regeln von WP Fastest Cache (Premium/„Preload") ist
`/km-meldung/` ebenfalls auszunehmen. Ein CDN- oder Server-Cache (z. B. beim Hoster)
muss `Cache-Control: no-store` respektieren; das ist im Testlauf zu prüfen.

## WP-Cron über echten Server-Cronjob

WP-Cron läuft standardmäßig nur bei Seitenaufrufen. Für Erinnerungsmails (und in
Phase 2 die tägliche Sammelmail) soll ein echter Cronjob den Aufruf übernehmen:

1. In `wp-config.php` eintragen:
   ```php
   define('DISABLE_WP_CRON', true);
   ```
2. Im Hosting-Panel einen Cronjob anlegen, der alle 5 Minuten läuft:
   ```
   */5 * * * * curl -s -o /dev/null https://ksv-fallingbostel.de/wp-cron.php?doing_wp_cron
   ```
   Alternativ mit PHP-CLI (Pfad zum WordPress-Root anpassen):
   ```
   */5 * * * * php /pfad/zu/wordpress/wp-cron.php > /dev/null 2>&1
   ```
3. Auf der Systemseite steht bei „WP-Cron" dann „deaktiviert (Server-Cronjob erwartet)",
   und „Nächster Cron-Lauf" liegt maximal eine Stunde in der Zukunft. „Nächste Sammelmail"
   zeigt den täglichen Lauf zur eingestellten Uhrzeit (Einstellungen → Mail; Phase 2,
   `docs/SAMMELMAIL.md`).

Das Plugin plant ein stündliches Ereignis `kmm_hourly`; die Erinnerungsmail prüft darin,
ob ihr eingestellter Zeitpunkt (Feld „Erinnerungsmail am“ des Sportjahres) erreicht ist.
Sie geht einmalig an aktive Vereine mit Status Offen oder Entwurf und Adresse, enthält einen
neuen Zugangslink (alte bleiben gültig) und wird nach dem Meldeschluss nicht mehr versandt.
In der Übersicht lässt sie sich jederzeit manuell auslösen; „Versandvermerk zurücksetzen“
erlaubt einen zweiten automatischen Versand zu einem neuen Zeitpunkt.

## Zeitzone

Alle Zeitstempel werden in UTC gespeichert und mit der WordPress-Zeitzone
(Einstellungen → Allgemein) angezeigt. Meldebeginn und Meldeschluss werden im Backend
in Ortszeit eingegeben.

## Deinstallation

Beim Löschen des Plugins bleiben Tabellen und Daten erhalten, sofern nicht die
Einstellung „Daten bei Deinstallation löschen" gesetzt ist.

## Tests lokal ausführen

```bash
cd ksv-km-meldeportal
composer install
composer test    # PHPUnit (reines PHP, kein WordPress nötig)
composer stan    # PHPStan mit WordPress-Stubs
```

Die Regel-Engine (ab Meilenstein 4) ist vollständig ohne WordPress testbar.

Integrationstests (Repositories, Sportjahr kopieren, Import/Export) laufen gegen eine
echte WordPress-Installation mit **Test-Datenbank** (die Tests leeren alle kmm_-Tabellen!):

```bash
KMM_WP_ROOT=/pfad/zu/test-wordpress composer test
```

Ohne `KMM_WP_ROOT` werden sie übersprungen. Für einen reinen SQL-Check genügt eine
lokale MariaDB/MySQL; die CREATE-TABLE-Anweisungen lassen sich mit

```bash
php -r 'require "src/Autoloader.php"; KSV\KMM\Autoloader::register("src/");
  echo implode("\n", KSV\KMM\Infrastructure\Database\Schema::definitions("wp_", "DEFAULT CHARACTER SET utf8mb4"));' \
  | mysql -u root testdb
```

direkt ausführen.
