<?php
/**
 * Plugin-Einstellungen (Option kmm_settings) mit Standardwerten.
 *
 * Offene Punkte aus Konzept Abschnitt 13 sind hier als Einstellung abgebildet,
 * nicht als feste Annahme.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Support;

final class Settings {

	public const OPTION = 'kmm_settings';

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			// Route der Vereinsoberfläche (ohne Slashes), z. B. "km-meldung".
			'route_slug'                     => 'km-meldung',
			// Vereinsoberfläche im Rahmen der Website (Kopf und Fuß des Themes) statt als eigene Seite.
			'portal_im_theme'                => false,
			// Checkbox „Nicht zur LM melden" (DAVID-Spalte Nicht-Meldung) in der Vereinsoberfläche anzeigen.
			'nicht_meldung_sichtbar'         => false,
			// FITASC: Schützinnen ab 56 starten in Damen (61) oder Senioren (62).
			'fitasc_damen_ab_56'             => 'damen',
			// Lichtschießen-Tarif vereinheitlichen (Disziplin-Tarifüberschreibung ignorieren).
			'tarif_override_ignorieren'      => false,
			// Löschregel Schützenliste: Jahre ohne Meldung (0 = nie löschen).
			'schuetzen_loeschfrist_jahre'    => 2,
			// Erinnerungsmail: Tage vor Meldeschluss (Standard, pro Sportjahr überschreibbar).
			'erinnerung_tage_vor_schluss'    => 7,
			// Magic-Link-/Sitzungs-Cookie.
			'sitzung_dauer_tage'             => 30,
			// Rate-Limit „Link anfordern": Versuche pro Stunde je IP bzw. Adresse.
			'link_anfordern_limit'           => 5,
			// DAVID21-CSV (bis der Testimport das Format klärt).
			'csv_trennzeichen'               => ';',
			'csv_zeichensatz'                => 'windows-1252',
			'csv_ganze_ringe_format'         => 'ganz',
			'csv_verband_modus'              => 'vn_nummer',
			'csv_verband_fest'               => '',
			'csv_kopfzeile'                  => true,
			// Absender für Mails (leer = WordPress-Standard).
			'mail_absender_name'             => '',
			'mail_absender_adresse'          => '',
			// Anleitung für die Vereine, verlinkt in der Mail mit dem Zugangslink
			// (leer = die mitgelieferte PDF unter assets/anleitung/).
			'anleitung_vereine_url'          => '',
			// Phase 2: tägliche Sammelmail an Vereine mit Änderungen nach Meldeschluss
			// (abschaltbar; Uhrzeit in der WordPress-Zeitzone, HH:MM).
			'sammelmail_aktiv'               => true,
			'sammelmail_uhrzeit'             => '18:00',
			// Kopie (CC) jeder Sammelmail an den KSV (leer = keine Kopie).
			'sammelmail_kopie'               => defined('KMM_KONTAKT_EMAIL') ? KMM_KONTAKT_EMAIL : '',
			// Phase 2: Erinnerung an Vereine mit Startern ohne Platz, Tage vor der Buchungsfrist.
			'buchung_erinnerung_tage'        => 3,
			// Phase 2: Aktualisierungsintervall des Buchungsrasters in Sekunden.
			'buchung_raster_intervall'       => 10,
			// Externe Sicherung (docs/SICHERUNG.md): Zeitraum (Y-m-d, leer = offen), Uhrzeit der
			// täglichen Sicherung, Briefkasten auf dem zweiten Webspace, öffentlicher Schlüssel.
			'sicherung_aktiv'                => false,
			'sicherung_von'                  => '',
			'sicherung_bis'                  => '',
			'sicherung_uhrzeit'              => '03:00',
			'sicherung_ziel_url'             => '',
			'sicherung_ziel_token'           => '',
			'sicherung_schluessel'           => '',
			'sicherung_lokal_tage'           => 14,
			// Deinstallation: Tabellen und Optionen löschen.
			'daten_bei_deinstallation_loeschen' => false,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored = get_option(self::OPTION, []);
		if (!is_array($stored)) {
			$stored = [];
		}
		return array_merge(self::defaults(), $stored);
	}

	public static function get(string $key): mixed {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public static function update(array $values): void {
		$current = self::all();
		$merged = array_merge($current, array_intersect_key($values, self::defaults()));
		update_option(self::OPTION, $merged, false);
	}

	/** Mitgelieferte Anleitung für die Vereine, relativ zum Plugin-Ordner. */
	public const ANLEITUNG_VEREINE_DATEI = 'assets/anleitung/KM-Portal-Anleitung-Vereine.pdf';

	/**
	 * Adresse der Anleitung für die Vereine: die Einstellung, sonst die mitgelieferte PDF.
	 * Leer nur, wenn weder eine Adresse eingetragen noch die Datei vorhanden ist.
	 */
	public static function anleitung_vereine_url(): string {
		$url = trim((string) self::get('anleitung_vereine_url'));
		if ($url !== '') {
			return $url;
		}
		if (!defined('KMM_PLUGIN_DIR') || !defined('KMM_PLUGIN_URL') || !is_readable(KMM_PLUGIN_DIR . self::ANLEITUNG_VEREINE_DATEI)) {
			return '';
		}
		return KMM_PLUGIN_URL . self::ANLEITUNG_VEREINE_DATEI;
	}

	public static function route_slug(): string {
		$slug = sanitize_title((string) self::get('route_slug'));
		return $slug !== '' ? $slug : 'km-meldung';
	}
}
