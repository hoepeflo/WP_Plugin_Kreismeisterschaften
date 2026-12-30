<?php
/**
 * Kategorien der öffentlichen Meldungsübersicht. Jede Disziplin gehört zu höchstens einer
 * Kategorie; die Zuordnung ergibt sich aus Kennzahl, Wettbewerbsgruppe und Bezeichnung und
 * muss nicht gepflegt werden.
 *
 * Teil 1 und 2: Gruppe „auflage“ → Auflage, sonst Luftdruck oder Feuerwaffen (Waffenart).
 * Die übrigen Teile bleiben zusammen, auch mit Auflage-Disziplinen (7.11, 11.11, 11.51).
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Domain;

final class Meldekategorie {

	/** Schlüssel → Bezeichnung in Anzeigereihenfolge. */
	public const ALLE = [
		'luftdruck'      => 'Luftdruck',
		'feuerwaffen'    => 'Feuerwaffen',
		'auflage'        => 'Auflage',
		'flinte'         => 'Flinte',
		'vorderlader'    => 'Vorderlader',
		'lichtschiessen' => 'Lichtschießen',
		'blasrohr'       => 'Blasrohr',
	];

	private const TEILE = [
		'3'  => 'flinte',
		'7'  => 'vorderlader',
		'11' => 'lichtschiessen',
		'12' => 'blasrohr',
	];

	/** @return string Schlüssel aus ALLE oder '' (keine Kategorie, z. B. Bogen) */
	public static function fuer(string $kennzahl, string $gruppe, string $bezeichnung): string {
		$art = Waffenart::art($kennzahl, $bezeichnung);
		if ($art !== '') {
			if ($gruppe === 'auflage') {
				return 'auflage';
			}
			return $art === Waffenart::LUFTDRUCK ? 'luftdruck' : 'feuerwaffen';
		}
		return self::TEILE[ explode('.', trim($kennzahl))[0] ] ?? '';
	}
}
