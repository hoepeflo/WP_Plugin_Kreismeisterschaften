# Zugang der Vereine (Magic Link)

Vereine sind keine WordPress-Benutzer. Der Zugang läuft über einen persönlichen Link
je Verein und Sportjahr (`KSV\KMM\Application\Zugang`).

| Schritt | Ablauf |
|---|---|
| Link erzeugen | 32 Byte Zufall (`random_bytes`), hex-codiert im Link; in `kmm_magic_link` liegt der SHA-256-Hash (für die Prüfung) und das Token verschlüsselt (für „Link kopieren“, siehe unten). Gültig bis 31.12. des Sportjahres und nur solange das Sportjahr nicht abgeschlossen ist. |
| Versand | An alle Adressen des Vereins über `wp_mail()` (WP Mail SMTP greift). Betreff, Text: `templates/mail/magic-link.php`. Die Mail verlinkt die Anleitung für die Vereine (Einstellung „Anleitung für die Vereine“, leer = mitgelieferte PDF `assets/anleitung/KM-Portal-Anleitung-Vereine.pdf`). Wie alle Portal-Mails als HTML mit echtem Link (`KSV\KMM\Support\MailHtml`) und dem Text als Alternative, denn manche Mail-Apps machen Adressen im reinen Text nicht klickbar. Eintrag im Mail-Protokoll ohne Adressen. |
| „Neu senden“ (Backend) | widerruft alle bisherigen Links des Vereins im Sportjahr und beendet dessen Sitzungen. |
| „Link kopieren“ (Backend, Vereine) | Zeigt den neuesten gültigen Link des Vereins mit Kopier-Knopf, z. B. um ihn bei Support-Anfragen selbst zu testen oder per Hand weiterzugeben. Möglich für Links ab Version 1.8.7; ältere liegen nur als Hash vor. |
| „Kopierbaren Link erzeugen“ (Backend) | Für Vereine ohne anzeigbaren Link: legt einen zusätzlichen Link an (Anlass `support`), ohne Mail und ohne bestehende Links zu widerrufen. Eintrag im Protokoll. |
| Aufruf `/km-meldung/zugang/<token>/` | Hash-Vergleich mit `hash_equals`, Prüfung auf Widerruf, Ablauf, abgeschlossenes Sportjahr, inaktiven Verein. Dann Sitzung anlegen (eigenes 32-Byte-Token, nur Hash in `kmm_sitzung`) und Cookie `kmm_sitzung` setzen: HttpOnly, Secure bei HTTPS, SameSite=Lax, Pfad `/` (damit es auch die REST-Endpunkte unter `/wp-json/kmm/v1/` erreicht). Weiterleitung auf `/km-meldung/` ohne Token. |
| Sitzung | Dauer laut Einstellung (Standard 30 Tage), endet bei Abmelden, Widerruf des Links oder Abschluss des Sportjahres. Der Link darf mehrfach und auf mehreren Geräten verwendet werden. |
| „Link anfordern“ `/km-meldung/link-anfordern/` | Immer dieselbe Antwort. Ist die Adresse bei aktiven Vereinen hinterlegt, erhält jeder dieser Vereine einen neuen Link (bestehende Links bleiben gültig). Rate-Limit je IP und je Adresse (Einstellung, Standard 5 pro Stunde) über Transients `kmm_rl_*`. |

Schreibzugriff in der Vereinsoberfläche hängt nicht vom Zugang ab, sondern von der
Meldephase (Meldebeginn bis Meldeschluss) bzw. einer Nachmeldungs-Freischaltung.

Verschlüsselung des Tokens: libsodium secretbox (XSalsa20-Poly1305), Schlüssel per HMAC-SHA-256
aus `wp_salt('auth')` (`KSV\KMM\Support\Tokenschutz`). Der Schlüssel liegt in der
`wp-config.php`, nicht in der Datenbank: Ein Datenbank-Abzug oder eine Sicherung allein
verrät keine Links. Werden die Salts geändert, lassen sich bestehende Links nicht mehr
anzeigen (sie funktionieren aber weiter); dann hilft „Kopierbaren Link erzeugen“.
Wer selbst auf den Link klickt, meldet sich im eigenen Browser als Verein an. Zum Testen
deshalb ein privates Fenster nehmen.

Keine personenbezogenen Daten in URLs oder Logs: Der Link enthält nur das Token, das
Protokoll nur Vereins-IDs, das Mail-Protokoll nur die Anzahl der Empfänger.
