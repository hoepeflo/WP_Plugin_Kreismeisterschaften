<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Admin;

use KSV\KMM\Admin\StammdatenPage;
use PHPUnit\Framework\TestCase;

final class RegelZielOptionenTest extends TestCase {

	private const GRUPPEN = [1 => 'freihand', 2 => 'blasrohr', 3 => 'para'];

	public function test_nur_klassen_der_disziplingruppe(): void {
		$this->assertSame(['' => '–', 20 => '10m Herren I', 21 => '11w Damen I'], $this->optionen(20, 0));
	}

	public function test_para_zeile_bietet_zusaetzlich_para_klassen(): void {
		$this->assertSame(
			['' => '–', 20 => '10m Herren I', 21 => '11w Damen I', 30 => 'para:92m Para A', 31 => 'para:93w Para B'],
			$this->optionen(31, 30)
		);
	}

	public function test_gespeichertes_ziel_aus_anderer_gruppe_bleibt_erhalten(): void {
		$optionen = $this->optionen(20, 10);
		$this->assertSame('freihand:10m Herren I', $optionen[10]);
		$this->assertCount(4, $optionen);
	}

	/** @return array<int|string, string> */
	private function optionen(int $zeile_id, int $ziel): array {
		$klassen = [];
		foreach ([[10, 1, 10, 'm', 'Herren I'], [20, 2, 10, 'm', 'Herren I'], [21, 2, 11, 'w', 'Damen I'], [30, 3, 92, 'm', 'Para A'], [31, 3, 93, 'w', 'Para B']] as [$id, $gruppe, $nummer, $geschlecht, $bezeichnung]) {
			$klassen[ $id ] = ['id' => $id, 'gruppe_id' => $gruppe, 'nummer' => $nummer, 'geschlecht' => $geschlecht, 'bezeichnung' => $bezeichnung, 'ist_para' => $gruppe === 3];
		}
		return StammdatenPage::ziel_optionen(array_values($klassen), self::GRUPPEN, 2, $klassen[ $zeile_id ], $ziel);
	}
}
