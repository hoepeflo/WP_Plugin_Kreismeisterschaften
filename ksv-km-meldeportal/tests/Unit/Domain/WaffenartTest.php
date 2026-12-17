<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Domain;

use KSV\KMM\Domain\Waffenart;
use PHPUnit\Framework\TestCase;

final class WaffenartTest extends TestCase {

	public function test_luftdruck(): void {
		foreach ([['1.10', 'Luftgewehr'], ['1.18', 'LG liegend'], ['1.20', '10m Luftgewehr 3-Stellung'], ['2.10', '10m Luftpistole'], ['2.12', '10m LP MixTeam'], ['2.17', '10m LP Mehrkampf']] as [$kz, $name]) {
			$this->assertSame(Waffenart::LUFTDRUCK, Waffenart::art($kz, $name), $kz);
		}
	}

	public function test_feuerwaffe(): void {
		foreach ([['1.22', 'Selbstladegewehr KK'], ['1.30', 'Zimmerstutzen'], ['1.56S', 'KK-Unterhebelrepetierer'], ['1.58 G', 'Ordonnanzgew. g. Visierung'], ['2.03', 'Single Acton Revolver'], ['2.20', '50m Pistole'], ['2.60', '25m Standardpistole']] as [$kz, $name]) {
			$this->assertSame(Waffenart::FEUERWAFFE, Waffenart::art($kz, $name), $kz);
		}
	}

	public function test_andere_sparten_ohne_zuordnung(): void {
		$this->assertSame('', Waffenart::art('3.10', 'Trap'));
		$this->assertSame('', Waffenart::art('6.10', 'Bogen Recurve'));
		$this->assertSame('', Waffenart::art('11.10', 'Lichtgewehr'));
	}
}
