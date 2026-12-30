<?php
/**
 * Anlegen und Migrieren der kmm_-Tabellen über dbDelta() mit Schema-Version.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Infrastructure\Database;

final class Migrator {

	/**
	 * Führt die Migration aus, wenn die gespeicherte Schema-Version abweicht.
	 * Wird auf plugins_loaded aufgerufen (nur im Backend oder per Cron/CLI), damit
	 * ein per FTP aktualisiertes Plugin ohne erneute Aktivierung migriert.
	 */
	public static function maybe_migrate(): void {
		$installed = (int) get_option(Schema::OPTION_VERSION, 0);
		if ($installed === Schema::VERSION) {
			return;
		}
		self::migrate($installed);
	}

	/**
	 * Erzwingt die Migration (Aktivierung, Systemseite).
	 *
	 * @return array<string, string> dbDelta-Meldungen (Tabelle => Text).
	 */
	public static function migrate(?int $from_version = null): array {
		global $wpdb;

		if ($from_version === null) {
			$from_version = (int) get_option(Schema::OPTION_VERSION, 0);
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		self::run_steps($from_version, Schema::VERSION, 'before');

		$messages = [];
		foreach (Schema::definitions($wpdb->prefix, $wpdb->get_charset_collate()) as $table => $sql) {
			$result = dbDelta($sql);
			if (is_array($result) && $result !== []) {
				$messages[ $table ] = implode('; ', array_map('strval', $result));
			}
		}

		self::run_steps($from_version, Schema::VERSION, 'after');

		update_option(Schema::OPTION_VERSION, Schema::VERSION, true);

		return $messages;
	}

	/**
	 * Versionsgebundene Schritte, die dbDelta nicht abdeckt (Umbenennungen,
	 * Datenkonvertierungen). Jeder Schritt läuft genau einmal beim Übergang auf
	 * die jeweilige Version: before_N() vor dbDelta, step_N() danach.
	 */
	private static function run_steps(int $from, int $to, string $phase): void {
		for ($v = $from + 1; $v <= $to; $v++) {
			$method = ($phase === 'before' ? 'before_' : 'step_') . $v;
			if (method_exists(self::class, $method)) {
				self::$method();
			}
		}
	}

	/** Version 1: Erstanlage, keine Zusatzschritte. */
	private static function step_1(): void {
	}

	/**
	 * Version 2: Klassenschlüssel ist Gruppe + Nummer + Geschlecht (MixTeam-Teamklassen
	 * tragen dieselbe Nummer wie Junioren I bzw. Herren I). Alten Unique-Index entfernen,
	 * dbDelta legt den neuen an.
	 */
	private static function before_2(): void {
		global $wpdb;
		$table = Schema::table('klasse', $wpdb->prefix);
		$index = $wpdb->get_var($wpdb->prepare("SHOW INDEX FROM {$table} WHERE Key_name = %s", 'gruppe_nummer')); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ($index !== null) {
			$wpdb->query("ALTER TABLE {$table} DROP INDEX gruppe_nummer"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Version 3 (Phase 2): nur additive Tabellen und Spalten mit Standardwerten
	 * (dbDelta); Referenten-Rolle anlegen. Bestehende Daten werden nicht verändert.
	 */
	private static function step_3(): void {
		\KSV\KMM\Auth\Capabilities::add_to_roles();
	}

	/** Version 4: Schießstände und Standgruppen (nur neue Tabellen und optionale Spalten, keine Datenänderung). */
	private static function step_4(): void {
	}

	/**
	 * Version 5 (App-Modul): Push-Schalter je Sportjahr (Standard: an) und Vermerke, welche
	 * App-Ereignisse schon ausgelöst wurden (sportjahr, wettkampftag). Nur additive Spalten
	 * über dbDelta, keine Datenänderung.
	 */
	private static function step_5(): void {
	}

	/**
	 * Version 6 (Ergebnisse): neue Tabellen ergebnis, ergebnis_katalog, dokument und das
	 * Referentenrecht darf_ergebnisse. Nur additiv; der Ergebnisordner und die Tabellen des
	 * alten Ergebnis-Plugins werden nicht angefasst – das Einlesen startet erst von Hand.
	 */
	private static function step_6(): void {
	}

	/**
	 * Version 7: Spalte magic_link.token_verschluesselt (Vereinslink im Backend kopierbar).
	 * Nur additiv; ältere Links bleiben ohne Klartext und lassen sich nicht nachträglich anzeigen.
	 */
	private static function step_7(): void {
	}

	/**
	 * Version 8: Spalte wettkampftag.beitrag_ids – mehrere Kalendertermine je Wettkampftag
	 * (z. B. 25m Pistole Nachwuchs und Auflage am selben Tag). Die bisherige Verknüpfung
	 * wird übernommen; beitrag_id bleibt als erster Eintrag erhalten.
	 */
	private static function step_8(): void {
		global $wpdb;
		$table = Schema::table('wettkampftag', $wpdb->prefix);
		$wpdb->query("UPDATE {$table} SET beitrag_ids = CAST(beitrag_id AS CHAR) WHERE beitrag_id IS NOT NULL AND beitrag_id > 0 AND beitrag_ids = ''"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Version 9: Spalte verein.ist_test – Testvereine erscheinen nicht in der öffentlichen
	 * Meldungsübersicht. Nur additiv, kein Verein wird automatisch gekennzeichnet.
	 */
	private static function step_9(): void {
	}

	/**
	 * Version 10 (Infos und Downloads): Die Gruppe eines Eintrags folgt aus seiner Art.
	 * Disziplinenpläne einzelner Sparten waren bisher als „Ausschreibung einer Sparte“
	 * erfasst, der Link auf die Meldungsübersicht als „Allgemeine Ausschreibung“.
	 */
	private static function step_10(): void {
		global $wpdb;
		$table = Schema::table('dokument', $wpdb->prefix);
		$wpdb->query("UPDATE {$table} SET typ = 'disziplinenplan', kategorie = NULL WHERE typ = 'kategorie' AND titel LIKE 'Disziplinenplan%'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query("UPDATE {$table} SET typ = 'meldestand', titel = '' WHERE typ = 'ausschreibung' AND (titel = 'Kontrollseite Meldungen' OR page_id IN (SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_content LIKE '%[kmm\\_meldungen%'))"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Status aller Tabellen für die Systemseite.
	 *
	 * @return array<string, bool> Tabellenname => existiert.
	 */
	public static function table_status(): array {
		global $wpdb;
		$status = [];
		foreach (Schema::TABLES as $short) {
			$name = Schema::table($short, $wpdb->prefix);
			$found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $name));
			$status[ $name ] = is_string($found) && $found === $name;
		}
		return $status;
	}

	/**
	 * Löscht alle Tabellen (nur Deinstallation mit ausdrücklicher Zustimmung).
	 */
	public static function drop_all(): void {
		global $wpdb;
		foreach (array_reverse(Schema::TABLES) as $short) {
			$name = Schema::table($short, $wpdb->prefix);
			// Tabellenname stammt aus einer festen Liste, kein Nutzereingabewert.
			$wpdb->query("DROP TABLE IF EXISTS {$name}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		delete_option(Schema::OPTION_VERSION);
	}
}
