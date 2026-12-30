<?php
/**
 * Disziplinen je Sportjahr.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Infrastructure\Repository;

final class DisziplinRepository extends Repository {

	protected const TABLE = 'disziplin';
	protected const INT_COLUMNS = ['id', 'mannschaft_groesse', 'sortierung'];
	protected const FLOAT_COLUMNS = ['tarif_override', 'mannschaft_startgeld'];
	protected const BOOL_COLUMNS = ['angeboten'];
	protected const NULLABLE_COLUMNS = ['tarif_override', 'mixteam_kennzahl_modus', 'hinweis'];

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function by_sportjahr(int $sportjahr_id): array {
		return $this->where(['sportjahr_id' => $sportjahr_id], 'sortierung ASC, kennzahl ASC');
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function by_kennzahl(int $sportjahr_id, string $kennzahl): ?array {
		return $this->first(['sportjahr_id' => $sportjahr_id, 'kennzahl' => $kennzahl]);
	}

	/**
	 * Reihenfolge der Kennzahl statt des gepflegten Sortierfelds, numerisch je
	 * Segment: 1.10 vor 1.11, 2.x vor 11.x, 1.58 vor 1.58 OS vor 1.60.
	 *
	 * @param array<int, array<string, mixed>> $disziplinen
	 * @return array<int, array<string, mixed>>
	 */
	public static function nach_kennzahl(array $disziplinen): array {
		usort($disziplinen, static fn(array $a, array $b): int => strcmp(self::kennzahl_schluessel((string) $a['kennzahl']), self::kennzahl_schluessel((string) $b['kennzahl'])));
		return $disziplinen;
	}

	private static function kennzahl_schluessel(string $kennzahl): string {
		$teile = preg_split('/[.\s]+/', trim($kennzahl)) ?: [];
		return implode('.', array_map(static fn(string $t): string => preg_match('/^(\d+)(.*)$/', $t, $m) === 1 ? sprintf('%05d%s', (int) $m[1], $m[2]) : $t, $teile));
	}
}
