<?php
/**
 * Rechenkern der Restverteilung: wer bekommt welchen freien Platz?
 *
 * Reine Rechnung ohne Datenbank, damit sie sich ohne WordPress prüfen lässt. Die
 * Startplatzvergabe liest den Tag ein (Plan), lässt hier rechnen und schreibt danach.
 *
 * Ziel: Starter eines Vereins möglichst zusammenhängend setzen.
 *
 * - Verteilt wird je Verein und Disziplin als Block; größere Blöcke zuerst, damit sie noch
 *   große Lücken vorfinden.
 * - Passt ein Block komplett in einen Durchgang, kommt er dorthin. Gibt es mehrere, gewinnt
 *   der Durchgang, in dem der Verein schon Starter hat, sonst der früheste.
 * - Passt er nirgends ganz, wird er auf möglichst wenige, direkt aufeinanderfolgende
 *   Durchgänge verteilt (z. B. 3 Plätze frei in DG 1, 4 Starter → 3 in DG 1, 1 in DG 2).
 * - Innerhalb des Durchgangs werden möglichst nebeneinanderliegende Plätze gewählt, nahe
 *   an bereits eingebuchten Vereinskollegen.
 * - Mannschaftsmitglieder stehen im Block hintereinander und werden so beim Teilen nicht
 *   ohne Not getrennt.
 * - Zulassung (Disziplin, Startklasse), Einheiten je Disziplin und Zeitüberschneidungen
 *   desselben Schützen (Mehrfachstarter, über alle Tage) werden für jeden Starter geprüft.
 *   Wer im gewählten Block-Durchgang nicht starten darf, bekommt einzeln den ersten
 *   passenden freien Platz.
 *
 * Plan-Struktur (siehe Startplatzvergabe::plan): durchgaenge (zeitlich sortiert, je
 * row/zulassungen/einheiten), einheiten (id => Zeile, in Standreihenfolge), belegt
 * [durchgang][einheit][position] => Verein-ID (0 = unbekannt), zeiten [schuetze] => Fenster.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Application;

use KSV\KMM\Infrastructure\Repository\EinheitRepository;

final class Restplanung {

	/**
	 * Alle Meldungen verteilen.
	 *
	 * @param list<array<string, mixed>> $meldungen offene Meldungen (mit _name)
	 * @param array<string, mixed>       $plan      wird fortgeschrieben (belegt, zeiten)
	 * @return array{zuteilungen: list<array{meldung: array<string, mixed>, platz: array<string, mixed>}>, offen: list<array<string, mixed>>}
	 */
	public static function verteilen(array $meldungen, array &$plan): array {
		$zuteilungen = [];
		$offen = [];
		foreach (self::bloecke($meldungen) as $block) {
			$rest = self::block_setzen($block, $plan, $zuteilungen);
			foreach ($rest as $em) {
				$platz = self::freien_platz_suchen($em, $plan);
				if ($platz === null) {
					$offen[] = $em;
					continue;
				}
				self::platz_vormerken($em, $platz, $plan);
				$zuteilungen[] = ['meldung' => $em, 'platz' => $platz];
			}
		}
		return ['zuteilungen' => $zuteilungen, 'offen' => $offen];
	}

	/**
	 * Meldungen zu Blöcken je Verein und Disziplin; große Blöcke zuerst. Im Block stehen
	 * Mannschaften beieinander, danach Einzelstarter, jeweils nach Name.
	 *
	 * @param list<array<string, mixed>> $meldungen
	 * @return list<list<array<string, mixed>>>
	 */
	public static function bloecke(array $meldungen): array {
		$bloecke = [];
		foreach ($meldungen as $em) {
			$bloecke[ (int) $em['disziplin_id'] . '|' . (int) $em['verein_id'] ][] = $em;
		}
		$bloecke = array_values($bloecke);
		foreach ($bloecke as &$b) {
			usort($b, static function (array $x, array $y): int {
				$mx = isset($x['mannschaft_id']) && $x['mannschaft_id'] !== null ? (int) $x['mannschaft_id'] : null;
				$my = isset($y['mannschaft_id']) && $y['mannschaft_id'] !== null ? (int) $y['mannschaft_id'] : null;
				return [$mx === null ? 1 : 0, (int) $mx, (string) ($x['_name'] ?? ''), (int) ($x['id'] ?? 0)]
					<=> [$my === null ? 1 : 0, (int) $my, (string) ($y['_name'] ?? ''), (int) ($y['id'] ?? 0)];
			});
		}
		unset($b);
		usort($bloecke, static function (array $x, array $y): int {
			return [-count($x), (int) $x[0]['disziplin_id'], (int) $x[0]['verein_id']]
				<=> [-count($y), (int) $y[0]['disziplin_id'], (int) $y[0]['verein_id']];
		});
		return $bloecke;
	}

	/**
	 * Einen Block in eine Kette aufeinanderfolgender Durchgänge setzen.
	 *
	 * @param list<array<string, mixed>> $block
	 * @param array<string, mixed>       $plan
	 * @param list<array{meldung: array<string, mixed>, platz: array<string, mixed>}> $zuteilungen
	 * @return list<array<string, mixed>> Starter, die in der Kette keinen Platz fanden
	 */
	private static function block_setzen(array $block, array &$plan, array &$zuteilungen): array {
		$disziplin_id = (int) $block[0]['disziplin_id'];
		$verein_id = (int) $block[0]['verein_id'];
		$n = count($plan['durchgaenge']);

		// Freie Plätze je Durchgang für diese Disziplin (in Standreihenfolge).
		$plaetze = [];
		for ($i = 0; $i < $n; $i++) {
			$plaetze[ $i ] = self::plaetze($plan, $i, $disziplin_id);
		}

		$beste = null;
		$beste_wert = null;
		for ($start = 0; $start < $n; $start++) {
			$kette = [];
			$rest = $block;
			for ($j = $start; $j < $n && $rest !== []; $j++) {
				$frei = count(array_filter($plaetze[ $j ], static fn (array $p): bool => $p['frei']));
				$nimmt = [];
				$bleibt = [];
				foreach ($rest as $em) {
					if (count($nimmt) < $frei && self::darf_starten($em, $plan['durchgaenge'][ $j ], $plan)) {
						$nimmt[] = $em;
					} else {
						$bleibt[] = $em;
					}
				}
				if ($nimmt === []) {
					if ($j === $start) {
						break;
					}
					continue;
				}
				$kette[ $j ] = $nimmt;
				$rest = $bleibt;
			}
			if ($kette === []) {
				continue;
			}
			$gesetzt = count($block) - count($rest);
			$verein_da = false;
			foreach ($plaetze[ $start ] as $p) {
				if (!$p['frei'] && $p['verein_id'] === $verein_id) {
					$verein_da = true;
					break;
				}
			}
			$luecken = (int) array_key_last($kette) - $start + 1 - count($kette);
			// Mehr gesetzt > weniger Durchgänge > ohne Lücke dazwischen > Verein schon da > früher.
			$wert = [-$gesetzt, count($kette), $luecken, $verein_da ? 0 : 1, $start];
			if ($beste_wert === null || $wert < $beste_wert) {
				$beste_wert = $wert;
				$beste = ['kette' => $kette, 'rest' => $rest];
			}
		}
		if ($beste === null) {
			return $block;
		}

		foreach ($beste['kette'] as $j => $starter) {
			$wahl = self::nebeneinander($plaetze[ $j ], count($starter), $verein_id);
			$d = $plan['durchgaenge'][ $j ];
			foreach ($starter as $k => $em) {
				$p = $plaetze[ $j ][ $wahl[ $k ] ];
				$platz = [
					'durchgang_id' => (int) $d['row']['id'],
					'einheit_id'   => $p['einheit_id'],
					'position'     => $p['position'],
					'durchgang'    => $d['row'],
					'einheit'      => $plan['einheiten'][ $p['einheit_id'] ],
				];
				self::platz_vormerken($em, $platz, $plan);
				$zuteilungen[] = ['meldung' => $em, 'platz' => $platz];
			}
		}
		return $beste['rest'];
	}

	/**
	 * Alle Plätze eines Durchgangs, die die Disziplin nutzen darf, in Standreihenfolge.
	 *
	 * @param array<string, mixed> $plan
	 * @return list<array{einheit_id: int, position: int, frei: bool, verein_id: int}>
	 */
	private static function plaetze(array $plan, int $i, int $disziplin_id): array {
		$d = $plan['durchgaenge'][ $i ];
		$did = (int) $d['row']['id'];
		$out = [];
		foreach ($d['einheiten'] as $eid) {
			$e = $plan['einheiten'][ $eid ];
			$nur = EinheitRepository::disziplin_ids($e);
			if ($nur !== [] && !in_array($disziplin_id, $nur, true)) {
				continue;
			}
			for ($p = 1; $p <= (int) $e['kapazitaet']; $p++) {
				$belegt = $plan['belegt'][ $did ][ $eid ][ $p ] ?? null;
				$out[] = ['einheit_id' => (int) $eid, 'position' => $p, 'frei' => $belegt === null, 'verein_id' => $belegt === null ? 0 : (int) $belegt];
			}
		}
		return $out;
	}

	/**
	 * Anzahl freie Plätze so wählen, dass sie möglichst dicht beieinander liegen (und nahe
	 * an Vereinskollegen); bei Gleichstand die vorderen.
	 *
	 * @param list<array{einheit_id: int, position: int, frei: bool, verein_id: int}> $plaetze
	 * @return list<int> Indizes in $plaetze
	 */
	public static function nebeneinander(array $plaetze, int $anzahl, int $verein_id): array {
		$frei = [];
		$kollegen = [];
		foreach ($plaetze as $i => $p) {
			if ($p['frei']) {
				$frei[] = $i;
			} elseif ($verein_id > 0 && $p['verein_id'] === $verein_id) {
				$kollegen[] = $i;
			}
		}
		$beste = null;
		$beste_wert = null;
		for ($s = 0; $s + $anzahl <= count($frei); $s++) {
			$von = $frei[ $s ];
			$bis = $frei[ $s + $anzahl - 1 ];
			$abstand = 0;
			if ($kollegen !== []) {
				$abstand = PHP_INT_MAX;
				foreach ($kollegen as $k) {
					$abstand = min($abstand, $k < $von ? $von - $k : ($k > $bis ? $k - $bis : 0));
				}
			}
			$wert = [$bis - $von, $abstand, $von];
			if ($beste_wert === null || $wert < $beste_wert) {
				$beste_wert = $wert;
				$beste = array_slice($frei, $s, $anzahl);
			}
		}
		return $beste ?? [];
	}

	/**
	 * Darf die Meldung in diesem Durchgang starten (Zulassung, keine Überschneidung)?
	 *
	 * @param array<string, mixed> $em
	 * @param array<string, mixed> $d    Durchgang aus dem Plan
	 * @param array<string, mixed> $plan
	 */
	private static function darf_starten(array $em, array $d, array $plan): bool {
		foreach ($d['zulassungen'] as $z) {
			if (StartplanService::passt($em, $z)) {
				return !self::zeitkonflikt($em, $d['row'], $plan);
			}
		}
		return false;
	}

	/**
	 * Ersten freien Platz für eine einzelne Meldung suchen (Zulassung, Einheit, Kapazität, Zeit).
	 *
	 * @param array<string, mixed> $em
	 * @param array<string, mixed> $plan
	 * @return array{durchgang_id: int, einheit_id: int, position: int, durchgang: array<string, mixed>, einheit: array<string, mixed>}|null
	 */
	public static function freien_platz_suchen(array $em, array $plan): ?array {
		$disziplin_id = (int) $em['disziplin_id'];
		foreach ($plan['durchgaenge'] as $d) {
			if (!self::darf_starten($em, $d, $plan)) {
				continue;
			}
			foreach ($d['einheiten'] as $eid) {
				$e = $plan['einheiten'][ $eid ];
				$nur = EinheitRepository::disziplin_ids($e);
				if ($nur !== [] && !in_array($disziplin_id, $nur, true)) {
					continue;
				}
				for ($p = 1; $p <= (int) $e['kapazitaet']; $p++) {
					if (!isset($plan['belegt'][ (int) $d['row']['id'] ][ $eid ][ $p ])) {
						return ['durchgang_id' => (int) $d['row']['id'], 'einheit_id' => (int) $eid, 'position' => $p, 'durchgang' => $d['row'], 'einheit' => $e];
					}
				}
			}
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $em
	 * @param array<string, mixed> $dg
	 * @param array<string, mixed> $plan
	 */
	public static function zeitkonflikt(array $em, array $dg, array $plan): bool {
		if ($em['schuetze_id'] === null) {
			return false;
		}
		foreach ($plan['zeiten'][ (int) $em['schuetze_id'] ] ?? [] as $z) {
			if ($z['beginn'] < (string) $dg['ende'] && (string) $dg['beginn'] < $z['ende']) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Platz im Plan als belegt merken, samt Zeitfenster des Schützen.
	 *
	 * @param array<string, mixed> $em
	 * @param array<string, mixed> $platz
	 * @param array<string, mixed> $plan
	 */
	public static function platz_vormerken(array $em, array $platz, array &$plan): void {
		$plan['belegt'][ $platz['durchgang_id'] ][ $platz['einheit_id'] ][ $platz['position'] ] = (int) $em['verein_id'];
		if ($em['schuetze_id'] !== null) {
			$plan['zeiten'][ (int) $em['schuetze_id'] ][] = ['beginn' => (string) $platz['durchgang']['beginn'], 'ende' => (string) $platz['durchgang']['ende']];
		}
	}

	/**
	 * Vorgemerkten Platz wieder freigeben (Zuteilung ist beim Schreiben gescheitert). Der
	 * Platz selbst bleibt belegt – ihn hat ja gerade jemand anderes genommen –, nur das
	 * Zeitfenster des Schützen wird gelöst, damit er woanders hin kann.
	 *
	 * @param array<string, mixed> $em
	 * @param array<string, mixed> $platz
	 * @param array<string, mixed> $plan
	 */
	public static function zeit_loesen(array $em, array $platz, array &$plan): void {
		if ($em['schuetze_id'] === null) {
			return;
		}
		$sid = (int) $em['schuetze_id'];
		foreach ($plan['zeiten'][ $sid ] ?? [] as $i => $z) {
			if ($z['beginn'] === (string) $platz['durchgang']['beginn'] && $z['ende'] === (string) $platz['durchgang']['ende']) {
				unset($plan['zeiten'][ $sid ][ $i ]);
				$plan['zeiten'][ $sid ] = array_values($plan['zeiten'][ $sid ]);
				return;
			}
		}
	}
}
