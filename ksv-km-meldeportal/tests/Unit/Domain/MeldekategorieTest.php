<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Domain;

use KSV\KMM\Domain\Meldekategorie;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MeldekategorieTest extends TestCase {

	/** @return array<string, array{string, string, string, string}> */
	public static function beispiele(): array {
		return [
			'Luftgewehr'           => ['1.10', 'freihand', 'Luftgewehr', 'luftdruck'],
			'LP Mehrkampf'         => ['2.17', 'freihand', '10m LP Mehrkampf', 'luftdruck'],
			'Zimmerstutzen'        => ['1.30', 'freihand', 'Zimmerstutzen', 'feuerwaffen'],
			'Ordonnanz'            => ['1.58 G', 'freihand', 'Ordonnanzgew. g. Visierung', 'feuerwaffen'],
			'Luftgewehr Auflage'   => ['1.11', 'auflage', 'Luftgewehr Auflage', 'auflage'],
			'KK aufgelegt'         => ['1.43', 'auflage', 'KK Gewehr 50 m Zielf.  aufgelegt', 'auflage'],
			'FITASC'               => ['3.30', 'fitasc', 'Compakt Sporting', 'flinte'],
			'Vorderlader Auflage'  => ['7.11', 'auflage', 'Perkussionsgewehr Auflage', 'vorderlader'],
			'Lichtgewehr Auflage'  => ['11.11', 'lichtschiessen', 'Lichtgewehr Auflage', 'lichtschiessen'],
			'Blasrohr'             => ['12.10', 'blasrohr', 'Blasrohrsport', 'blasrohr'],
			'Bogen'                => ['6.10', 'bogen', 'Recurve', ''],
		];
	}

	#[DataProvider('beispiele')]
	public function test_zuordnung(string $kennzahl, string $gruppe, string $bezeichnung, string $erwartet): void {
		$this->assertSame($erwartet, Meldekategorie::fuer($kennzahl, $gruppe, $bezeichnung));
	}

	public function test_jede_disziplin_2027_hat_eine_kategorie(): void {
		$doc = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/docs/regeltabelle-2027-entwurf.json'), true);
		$anzahl = [];
		foreach ($doc['disziplinen'] as $d) {
			$k = Meldekategorie::fuer($d['kennzahl'], $d['gruppe'], $d['bezeichnung']);
			$this->assertArrayHasKey($k, Meldekategorie::ALLE, $d['kennzahl']);
			$anzahl[ $k ] = ($anzahl[ $k ] ?? 0) + 1;
		}
		$this->assertEquals(['luftdruck' => 8, 'feuerwaffen' => 24, 'auflage' => 12, 'flinte' => 8, 'vorderlader' => 13, 'lichtschiessen' => 5, 'blasrohr' => 1], $anzahl);
	}
}
