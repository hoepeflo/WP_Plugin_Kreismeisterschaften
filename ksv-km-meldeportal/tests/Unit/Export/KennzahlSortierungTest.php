<?php
declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Export;

use KSV\KMM\Application\ExportService;
use PHPUnit\Framework\TestCase;

final class KennzahlSortierungTest extends TestCase {

	public function test_kennzahl_mit_zusatz_steht_bei_ihrer_nummer(): void {
		$erwartet = ['1.10', '1.56', '1.56S', '1.57', '1.58 G', '1.58 O', '1.60', '2.03', '11.10', '12.10'];
		$liste = array_reverse($erwartet);
		usort($liste, static fn(string $a, string $b): int => ExportService::sortkey($a) <=> ExportService::sortkey($b));
		$this->assertSame($erwartet, $liste);
	}
}
