<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Export;

use KSV\KMM\Application\ExportService;
use KSV\KMM\Domain\Export\Meldezeile;
use PHPUnit\Framework\TestCase;

final class ExportAufteilungTest extends TestCase {

	private function zeile(string $vn, string $name): Meldezeile {
		return new Meldezeile('1.10.10', '1.10', 'Luftgewehr', $name, 'Hans', $vn, 'Verein ' . $vn, 1.0, 'ganz', '2002-01-01', '1', false, null, 'Herren I', 'Herren I', 10, 'm', 'eingereicht');
	}

	public function test_nach_verein_gruppiert_und_sortiert(): void {
		$g = ExportService::nach_verein([$this->zeile('28100', 'A'), $this->zeile('28006', 'B'), $this->zeile('28100', 'C')]);
		$this->assertSame(['28006', '28100'], array_map('strval', array_keys($g)));
		$this->assertSame(['A', 'C'], array_map(static fn(Meldezeile $z): string => $z->nachname, $g['28100']));
	}

	public function test_vereinsdatei(): void {
		$this->assertSame('Meldungen-VN-28006.txt', ExportService::vereinsdatei('28006', 'txt'));
		$this->assertSame('Meldungen-VN-ohne.txt', ExportService::vereinsdatei('', 'txt'));
	}

	public function test_zip_enthaelt_dateien(): void {
		$zip = ExportService::zip(['Meldungen-VN-28006.txt' => "a\r\n", 'Meldungen-VN-28100.txt' => "b\r\n"]);
		$pfad = (string) tempnam(sys_get_temp_dir(), 't');
		file_put_contents($pfad, $zip);
		$z = new \ZipArchive();
		$this->assertTrue($z->open($pfad));
		$this->assertSame("a\r\n", $z->getFromName('Meldungen-VN-28006.txt'));
		$this->assertSame(2, $z->numFiles);
		$z->close();
		unlink($pfad);
	}
}
