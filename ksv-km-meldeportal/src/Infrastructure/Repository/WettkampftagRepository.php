<?php
/**
 * Wettkampftage.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Infrastructure\Repository;

final class WettkampftagRepository extends Repository {

	protected const TABLE = 'wettkampftag';
	protected const INT_COLUMNS = ['id', 'sortierung'];
	protected const NULLABLE_COLUMNS = ['buchungsfrist', 'freigegeben_am', 'veroeffentlicht_am', 'ausgeblendet_am', 'beitrag_id', 'erinnerung_am', 'erinnerung_gesendet_am', 'hinweis', 'schiessstand_id', 'app_startplaetze_am', 'app_startplan_am'];

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function by_sportjahr(int $sportjahr_id): array {
		return $this->where(['sportjahr_id' => $sportjahr_id], 'datum ASC, sortierung ASC, id ASC');
	}

	/**
	 * Wettkampftage, mit denen ein Beitrag (Kalendertermin, Seite) verknüpft ist, das neueste Datum zuerst.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function by_beitrag(int $beitrag_id): array {
		if ($beitrag_id <= 0) {
			return [];
		}
		// Vor der Migration auf Schema 8 gibt es nur die einzelne beitrag_id.
		$mit_liste = (int) get_option(\KSV\KMM\Infrastructure\Database\Schema::OPTION_VERSION, 0) >= 8;
		$sql = $mit_liste
			? $this->db->prepare("SELECT * FROM {$this->table()} WHERE beitrag_id = %d OR FIND_IN_SET(%d, beitrag_ids) ORDER BY datum DESC, id ASC", $beitrag_id, $beitrag_id) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: $this->db->prepare("SELECT * FROM {$this->table()} WHERE beitrag_id = %d ORDER BY datum DESC, id ASC", $beitrag_id); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $this->db->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_map([$this, 'cast'], is_array($rows) ? $rows : []);
	}

	/**
	 * Alle verknüpften Kalendertermine, Seiten oder Beiträge eines Tages in der gewählten
	 * Reihenfolge. Ältere Datensätze ohne beitrag_ids liefern ihre einzelne beitrag_id.
	 *
	 * @param array<string, mixed> $tag
	 * @return list<int>
	 */
	public static function beitrag_ids(array $tag): array {
		$raw = trim((string) ($tag['beitrag_ids'] ?? ''));
		$ids = $raw !== '' ? explode(',', $raw) : [$tag['beitrag_id'] ?? 0];
		return self::bereinigen($ids);
	}

	/**
	 * Spaltenwerte für eine Liste von Beitrags-IDs: beitrag_ids mit allen, beitrag_id mit dem
	 * ersten (die KSV-App und ältere Auswertungen kennen nur einen Beitrag je Tag).
	 *
	 * @param array<int|string, mixed> $ids
	 * @return array{beitrag_id: int|null, beitrag_ids: string}
	 */
	public static function beitrag_spalten(array $ids): array {
		$ids = self::bereinigen($ids);
		return ['beitrag_id' => $ids[0] ?? null, 'beitrag_ids' => implode(',', $ids)];
	}

	/**
	 * @param array<int|string, mixed> $ids
	 * @return list<int> positive IDs ohne Doppelte, Reihenfolge bleibt
	 */
	private static function bereinigen(array $ids): array {
		$ergebnis = [];
		foreach ($ids as $id) {
			$id = (int) $id;
			if ($id > 0 && !in_array($id, $ergebnis, true)) {
				$ergebnis[] = $id;
			}
		}
		return $ergebnis;
	}

	/** Ausblenden des Abschlusses zurücknehmen (Sportjahr wieder geöffnet). */
	public function ausblenden_zuruecknehmen(int $sportjahr_id): int {
		$n = 0;
		foreach ($this->by_sportjahr($sportjahr_id) as $tag) {
			if ($tag['ausgeblendet_am'] !== null) {
				$this->update((int) $tag['id'], ['ausgeblendet_am' => null]);
				$n++;
			}
		}
		return $n;
	}
}
