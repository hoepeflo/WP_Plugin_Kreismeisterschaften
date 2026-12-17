<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Application;

use KSV\KMM\Application\Restplanung;
use PHPUnit\Framework\TestCase;

/**
 * Restverteilung: Starter eines Vereins möglichst zusammenhängend setzen.
 */
final class RestplanungTest extends TestCase {

	private const LG = 1;
	private const LP = 2;

	/**
	 * Plan mit einer Einheit „Stand“ je Platz (Kapazität 1), alle Durchgänge 1 h hintereinander.
	 *
	 * @param list<array{0: int, 1: list<int>}> $durchgaenge je Durchgang [Stände, Disziplinen]
	 * @param array<int, array<int, int>>       $belegt      [Durchgang-Nr][Stand] => Verein
	 * @param array<int, list<int>>             $nur         [Stand] => erlaubte Disziplinen
	 * @return array<string, mixed>
	 */
	private static function plan(array $durchgaenge, array $belegt = [], array $nur = []): array {
		$max = max(array_map(static fn (array $d): int => $d[0], $durchgaenge));
		$einheiten = [];
		for ($s = 1; $s <= $max; $s++) {
			$einheiten[ 100 + $s ] = ['id' => 100 + $s, 'bezeichnung' => 'Stand ' . $s, 'kapazitaet' => 1, 'disziplin_ids' => implode(',', $nur[ $s ] ?? [])];
		}
		$plan = ['durchgaenge' => [], 'einheiten' => $einheiten, 'belegt' => [], 'zeiten' => []];
		foreach ($durchgaenge as $i => [$staende, $dis]) {
			$nr = $i + 1;
			$plan['durchgaenge'][] = [
				'row'         => ['id' => $nr, 'nummer' => $nr, 'beginn' => sprintf('2027-03-06 %02d:00:00', 8 + $nr), 'ende' => sprintf('2027-03-06 %02d:00:00', 9 + $nr)],
				'zulassungen' => array_map(static fn (int $d): array => ['disziplin_id' => $d, 'startklasse_id' => null], $dis),
				'einheiten'   => array_map(static fn (int $s): int => 100 + $s, range(1, $staende)),
			];
			foreach ($belegt[ $nr ] ?? [] as $stand => $verein) {
				$plan['belegt'][ $nr ][ 100 + $stand ][1] = $verein;
			}
		}
		return $plan;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function em(int $id, int $verein, string $name, int $disziplin = self::LG, ?int $mannschaft = null, ?int $schuetze = null): array {
		return ['id' => $id, 'verein_id' => $verein, 'disziplin_id' => $disziplin, 'startklasse_id' => null, 'mannschaft_klasse_id' => null, 'mannschaft_id' => $mannschaft, 'schuetze_id' => $schuetze ?? $id, '_name' => $name];
	}

	/**
	 * @param array<string, mixed> $ergebnis
	 * @return array<int, array{0: int, 1: int}> Meldung => [Durchgang, Stand]
	 */
	private static function wo(array $ergebnis): array {
		$out = [];
		foreach ($ergebnis['zuteilungen'] as $z) {
			$out[ (int) $z['meldung']['id'] ] = [$z['platz']['durchgang_id'], $z['platz']['einheit_id'] - 100];
		}
		ksort($out);
		return $out;
	}

	/** @return list<array<string, mixed>> */
	private static function vier_von_verein_7(): array {
		return [self::em(1, 7, 'A'), self::em(2, 7, 'B'), self::em(3, 7, 'C'), self::em(4, 7, 'D')];
	}

	public function test_block_passt_komplett_in_einen_durchgang(): void {
		// DG1 hat 3 freie Plätze, DG2 hat 5: alle vier zusammen in DG2.
		$plan = self::plan([[3, [self::LG]], [5, [self::LG]]]);
		$r = Restplanung::verteilen(self::vier_von_verein_7(), $plan);
		$this->assertSame([1 => [2, 1], 2 => [2, 2], 3 => [2, 3], 4 => [2, 4]], self::wo($r));
		$this->assertSame([], $r['offen']);
	}

	public function test_block_wird_auf_aufeinanderfolgende_durchgaenge_geteilt(): void {
		// Je 3 freie Plätze: die ersten drei in DG1, der vierte direkt anschließend in DG2.
		$plan = self::plan([[3, [self::LG]], [3, [self::LG]]]);
		$r = Restplanung::verteilen(self::vier_von_verein_7(), $plan);
		$this->assertSame([1 => [1, 1], 2 => [1, 2], 3 => [1, 3], 4 => [2, 1]], self::wo($r));
	}

	public function test_teilung_bevorzugt_direkt_aufeinanderfolgende_durchgaenge(): void {
		// DG1: 2 frei, DG2: voll, DG3: 2 frei, DG4: 2 frei → DG3 + DG4 statt DG1 + DG3.
		$plan = self::plan([[2, [self::LG]], [2, [self::LG]], [2, [self::LG]], [2, [self::LG]]], [2 => [1 => 9, 2 => 9]]);
		$r = Restplanung::verteilen(self::vier_von_verein_7(), $plan);
		$this->assertSame([3, 3, 4, 4], array_map(static fn (array $w): int => $w[0], array_values(self::wo($r))));
	}

	public function test_nebeneinanderliegende_plaetze_statt_luecken(): void {
		// Stand 2 und 4 belegt: drei Starter auf 3, 5, 6 (dichteste Gruppe) statt 1, 3, 5.
		$plan = self::plan([[6, [self::LG]]], [1 => [2 => 9, 4 => 9]]);
		$r = Restplanung::verteilen([self::em(1, 7, 'A'), self::em(2, 7, 'B'), self::em(3, 7, 'C')], $plan);
		$this->assertSame([1 => [1, 3], 2 => [1, 5], 3 => [1, 6]], self::wo($r));
	}

	public function test_zu_eingebuchten_vereinskollegen(): void {
		// Verein 7 hat sich in DG2 schon auf Stand 6 eingebucht; beide Durchgänge hätten Platz.
		$plan = self::plan([[10, [self::LG]], [10, [self::LG]]], [2 => [6 => 7]]);
		$r = Restplanung::verteilen([self::em(1, 7, 'A'), self::em(2, 7, 'B')], $plan);
		$this->assertSame([1 => [2, 4], 2 => [2, 5]], self::wo($r), 'DG2, direkt neben Stand 6');
	}

	public function test_groessere_bloecke_zuerst(): void {
		// DG1: 3 frei, DG2: 2 frei. Verein 1 hat 2 Starter, Verein 2 hat 3: beide bleiben ganz.
		$plan = self::plan([[3, [self::LG]], [2, [self::LG]]]);
		$r = Restplanung::verteilen([self::em(1, 1, 'A'), self::em(2, 1, 'B'), self::em(3, 2, 'C'), self::em(4, 2, 'D'), self::em(5, 2, 'E')], $plan);
		$wo = self::wo($r);
		$this->assertSame([2, 2, 1, 1, 1], array_map(static fn (array $w): int => $w[0], array_values($wo)));
	}

	public function test_mannschaft_bleibt_beim_teilen_zusammen(): void {
		// Einzelstarter „Aaa“ alphabetisch vorn, Mannschaft 5 (B, C, D) bleibt trotzdem beisammen.
		$plan = self::plan([[3, [self::LG]], [3, [self::LG]]]);
		$r = Restplanung::verteilen([self::em(1, 7, 'Aaa'), self::em(2, 7, 'B', self::LG, 5), self::em(3, 7, 'C', self::LG, 5), self::em(4, 7, 'D', self::LG, 5)], $plan);
		$wo = self::wo($r);
		$this->assertSame(1, $wo[2][0]);
		$this->assertSame(1, $wo[3][0]);
		$this->assertSame(1, $wo[4][0]);
		$this->assertSame(2, $wo[1][0]);
	}

	public function test_mehrfachstarter_ohne_ueberschneidung(): void {
		// Schütze 3 startet um 09:00 schon woanders (DG1): er kommt in DG2, der Rest bleibt in
		// DG1. (DG2 hat nur 2 Plätze, der ganze Block passt dort nicht hinein.)
		$plan = self::plan([[3, [self::LG]], [2, [self::LG]]]);
		$plan['zeiten'][3] = [['beginn' => '2027-03-06 09:00:00', 'ende' => '2027-03-06 10:00:00']];
		$r = Restplanung::verteilen([self::em(1, 7, 'A'), self::em(2, 7, 'B'), self::em(3, 7, 'C')], $plan);
		$wo = self::wo($r);
		$this->assertSame([1, 1, 2], [$wo[1][0], $wo[2][0], $wo[3][0]]);
	}

	public function test_block_weicht_mehrfachstarter_geschlossen_aus(): void {
		// Passt der ganze Block in einen Durchgang ohne Überschneidung, geht er geschlossen dorthin.
		$plan = self::plan([[3, [self::LG]], [3, [self::LG]]]);
		$plan['zeiten'][3] = [['beginn' => '2027-03-06 09:00:00', 'ende' => '2027-03-06 10:00:00']];
		$r = Restplanung::verteilen([self::em(1, 7, 'A'), self::em(2, 7, 'B'), self::em(3, 7, 'C')], $plan);
		$this->assertSame([1 => [2, 1], 2 => [2, 2], 3 => [2, 3]], self::wo($r));
	}

	public function test_mehrfachstarter_ueber_disziplinen(): void {
		// Schütze 1 schießt LG und LP; beide Disziplinen nur in DG1 bzw. DG1+DG2 zugelassen.
		$plan = self::plan([[2, [self::LG, self::LP]], [2, [self::LP]]]);
		$r = Restplanung::verteilen([self::em(1, 7, 'A', self::LG, null, 50), self::em(2, 7, 'A', self::LP, null, 50)], $plan);
		$wo = self::wo($r);
		$this->assertSame(1, $wo[1][0]);
		$this->assertSame(2, $wo[2][0], 'LP nicht zeitgleich mit LG');
	}

	public function test_einheit_nur_fuer_andere_disziplin_bleibt_frei(): void {
		$plan = self::plan([[3, [self::LG, self::LP]]], [], [1 => [self::LP]]);
		$r = Restplanung::verteilen([self::em(1, 7, 'A'), self::em(2, 7, 'B'), self::em(3, 7, 'C')], $plan);
		$this->assertSame([1 => [1, 2], 2 => [1, 3]], self::wo($r));
		$this->assertCount(1, $r['offen']);
	}

	public function test_zulassung_fehlt(): void {
		$plan = self::plan([[3, [self::LP]]]);
		$r = Restplanung::verteilen([self::em(1, 7, 'A')], $plan);
		$this->assertSame([], $r['zuteilungen']);
		$this->assertCount(1, $r['offen']);
	}

	public function test_gleiches_ergebnis_bei_gleicher_ausgangslage(): void {
		$meldungen = [self::em(3, 2, 'C'), self::em(1, 1, 'A'), self::em(2, 1, 'B'), self::em(4, 2, 'D')];
		$p1 = self::plan([[3, [self::LG]], [3, [self::LG]]]);
		$p2 = $p1;
		$this->assertSame(self::wo(Restplanung::verteilen($meldungen, $p1)), self::wo(Restplanung::verteilen(array_reverse($meldungen), $p2)));
	}
}
