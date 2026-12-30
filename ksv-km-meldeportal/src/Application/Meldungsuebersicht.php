<?php
/**
 * Daten der öffentlichen Meldungsübersicht: je Verein Vereinsnummer, Status, Datum und gemeldete
 * Kategorien. Gibt bewusst keine Namen, Ansprechpartner, Anzahlen oder Startgelder heraus.
 *
 * Nicht enthalten sind inaktive Vereine und Testvereine. Kategorien erscheinen erst nach dem
 * Absenden, ein Entwurf verrät seinen Inhalt nicht.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Application;

use KSV\KMM\Domain\Meldekategorie;
use KSV\KMM\Infrastructure\RegelwerkLader;
use KSV\KMM\Infrastructure\Repository\EinzelmeldungRepository;
use KSV\KMM\Infrastructure\Repository\MeldungRepository;
use KSV\KMM\Infrastructure\Repository\VereinRepository;

final class Meldungsuebersicht {

	public const VERARBEITET = 'verarbeitet';

	/**
	 * @return array{
	 *   kategorien: array<string, string>,
	 *   vereine: list<array{id: int, name: string, vn_nummer: string, status: string, datum: string|null, wieder_geoeffnet: bool, kategorien: list<string>}>
	 * } Vereine nach Vereinsnummer sortiert; datum in UTC; kategorien enthält nur Spalten, die gemeldet werden können oder wurden
	 */
	public static function daten(int $sportjahr_id): array {
		$je_disziplin = [];
		$spalten = [];
		foreach (RegelwerkLader::laden($sportjahr_id)->disziplinen() as $d) {
			$k = Meldekategorie::fuer($d->kennzahl, $d->gruppe, $d->bezeichnung);
			if ($k === '' || $d->ist_bogen()) {
				continue;
			}
			$je_disziplin[ $d->id ] = $k;
			if ($d->ist_meldbar()) {
				$spalten[ $k ] = true;
			}
		}
		$einzel = [];
		foreach ((new EinzelmeldungRepository())->by_sportjahr($sportjahr_id) as $em) {
			$einzel[ (int) $em['verein_id'] ][] = $em;
		}
		$meldungen = (new MeldungRepository())->by_sportjahr($sportjahr_id);

		$zeilen = [];
		foreach ((new VereinRepository())->all_nach_vn(true) as $v) {
			// Fehlt die Spalte noch (Plugin aktualisiert, Migration steht aus), lieber nichts zeigen.
			if ($v['ist_test'] ?? true) {
				continue;
			}
			$zeile = self::zeile($meldungen[ (int) $v['id'] ] ?? null, $einzel[ (int) $v['id'] ] ?? [], $je_disziplin);
			foreach ($zeile['kategorien'] as $k) {
				$spalten[ $k ] = true;
			}
			$zeilen[] = ['id' => (int) $v['id'], 'name' => (string) $v['name'], 'vn_nummer' => (string) $v['vn_nummer']] + $zeile;
		}
		return ['kategorien' => array_intersect_key(Meldekategorie::ALLE, $spalten), 'vereine' => $zeilen];
	}

	/**
	 * @param array<string, mixed>|null  $meldung
	 * @param list<array<string, mixed>> $einzel       Einzelmeldungen des Vereins
	 * @param array<int, string>         $je_disziplin Disziplin-ID → Kategorie
	 * @return array{status: string, datum: string|null, wieder_geoeffnet: bool, kategorien: list<string>}
	 */
	public static function zeile(?array $meldung, array $einzel, array $je_disziplin): array {
		$status = VerarbeitungService::vereinsstatus($meldung !== null ? (string) $meldung['status'] : MeldungRepository::STATUS_OFFEN, $einzel);
		$out = ['status' => $status, 'datum' => null, 'wieder_geoeffnet' => false, 'kategorien' => []];
		if ($meldung === null || $status === MeldungRepository::STATUS_OFFEN) {
			return $out;
		}
		if ($status === MeldungRepository::STATUS_ENTWURF) {
			$out['datum'] = $meldung['wieder_geoeffnet_am'] !== null ? (string) $meldung['wieder_geoeffnet_am'] : null;
			$out['wieder_geoeffnet'] = $out['datum'] !== null;
			return $out;
		}
		$out['datum'] = $meldung['eingereicht_am'] !== null ? (string) $meldung['eingereicht_am'] : null;
		if ($status === self::VERARBEITET) {
			// Verarbeitet seit der letzten Prüfung; wurde danach noch einmal abgesendet, zählt das Absenden.
			$out['datum'] = max(array_merge([(string) $out['datum']], array_map(static fn(array $em): string => (string) $em['verarbeitet_am'], $einzel))) ?: null;
		}
		$gemeldet = [];
		foreach ($einzel as $em) {
			if ($em['abgemeldet_am'] === null && isset($je_disziplin[ (int) $em['disziplin_id'] ])) {
				$gemeldet[ $je_disziplin[ (int) $em['disziplin_id'] ] ] = true;
			}
		}
		$out['kategorien'] = array_keys(array_intersect_key(Meldekategorie::ALLE, $gemeldet));
		return $out;
	}
}
