<?php
/**
 * Luftdruck oder Feuerwaffe für die Sparten Gewehr (1.x) und Pistole (2.x).
 *
 * Für den Meldeimport braucht die Auswertung getrennte Dateien für Luftdruck- und
 * Feuerwaffendisziplinen. Erkannt wird Luftdruck an der Bezeichnung (Luftgewehr,
 * Luftpistole, LG, LP); alle übrigen Gewehr- und Pistolendisziplinen gelten als
 * Feuerwaffe (auch Zimmerstutzen und Selbstladegewehr). Andere Sparten: keine Zuordnung.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Domain;

final class Waffenart {

	public const LUFTDRUCK  = 'luftdruck';
	public const FEUERWAFFE = 'feuerwaffe';

	/** @return string luftdruck | feuerwaffe | '' (keine Gewehr-/Pistolendisziplin) */
	public static function art(string $kennzahl, string $bezeichnung): string {
		$sparte = explode('.', trim($kennzahl))[0];
		if ($sparte !== '1' && $sparte !== '2') {
			return '';
		}
		return preg_match('/luft|\bLG\b|\bLP\b/iu', $bezeichnung) === 1 ? self::LUFTDRUCK : self::FEUERWAFFE;
	}
}
