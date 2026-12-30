<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Ergebnis;

use KSV\KMM\Application\Ergebnisse\Dokumente;
use KSV\KMM\Domain\Ergebnis\Infobereich;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InfobereichTest extends TestCase {

	private const HOST = 'www.ksv-fallingbostel.de';

	/** @return array<string, array{string, string, string}> */
	public static function formate(): array {
		$basis = 'https://www.ksv-fallingbostel.de';
		return [
			'PDF'                   => [$basis . '/wp-content/uploads/a.PDF', 'jahrgangstabelle', 'pdf'],
			'Excel'                 => [$basis . '/wp-content/uploads/plan-v3.xlsx', 'disziplinenplan', 'excel'],
			'PDF mit Abfrage'       => [$basis . '/a.pdf?ver=2', 'kategorie', 'pdf'],
			'Terminplan als PDF'    => [$basis . '/termine.pdf', 'terminplan', 'pdf'],
			'Kalender'              => [$basis . '/termine/kategorie/wettbewerbe/', 'terminplan', 'kalender'],
			'einzelner Termin'      => [$basis . '/termin/meldeschluss/', 'ausschreibung', 'kalender'],
			'eigene Seite'          => [$basis . '/ausschreibung-2027/', 'ausschreibung', 'seite'],
			'eigene Seite ohne www' => ['https://ksv-fallingbostel.de/seite/', 'ausschreibung', 'seite'],
			'fremde Website'        => ['https://www.nssv-hannover.de/sport/', 'ausschreibung', 'website'],
		];
	}

	#[DataProvider('formate')]
	public function test_format_richtet_sich_nach_dem_ziel(string $url, string $typ, string $erwartet): void {
		$this->assertSame($erwartet, Infobereich::format($url, $typ, self::HOST));
		$this->assertNotSame('', Infobereich::format_label($erwartet));
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function titel(): array {
		return [
			'Zusatz und Jahr weg'     => ['Ausschreibung Bogen Halle (2027)', 'kategorie', 'pdf', 'Bogen Halle'],
			'anderes Jahr bleibt'     => ['Ausschreibung Bogen (2026)', 'kategorie', 'pdf', 'Bogen (2026)'],
			'nur Ausschreibung'       => ['Ausschreibung 2027', 'ausschreibung', 'pdf', 'Ausschreibung 2027'],
			'Allgemeine bleibt'       => ['Allgemeine Ausschreibung', 'ausschreibung', 'seite', 'Allgemeine Ausschreibung'],
			'Terminplan als Kalender' => ['Terminplan', 'terminplan', 'kalender', 'Wettkampftermine'],
			'Terminplan als PDF'      => ['Terminplan', 'terminplan', 'pdf', 'Terminplan'],
			'eigener Terminname'      => ['Termine Bogen', 'terminplan', 'kalender', 'Termine Bogen'],
			'andere Gruppen'          => ['Disziplinenplan 2027', 'disziplinenplan', 'pdf', 'Disziplinenplan 2027'],
		];
	}

	#[DataProvider('titel')]
	public function test_kurztitel(string $titel, string $typ, string $format, string $erwartet): void {
		$this->assertSame($erwartet, Infobereich::kurztitel($titel, $typ, $format, 2027));
	}

	public function test_jede_dokumentart_hat_eine_gruppe(): void {
		$gruppen = Infobereich::gruppen();
		foreach (array_keys(Dokumente::typen()) as $typ) {
			$this->assertArrayHasKey(Infobereich::gruppe($typ), $gruppen, $typ);
		}
		$this->assertSame(Infobereich::GRUPPE_TERMINE, Infobereich::gruppe(Dokumente::TYP_MELDESTAND));
		$this->assertSame(Infobereich::GRUPPE_DISZIPLINEN, Infobereich::gruppe(Dokumente::TYP_DISZIPLINENPLAN));
	}
}
