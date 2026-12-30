<?php
declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Repository;

use KSV\KMM\Infrastructure\Repository\DisziplinRepository;
use PHPUnit\Framework\TestCase;

final class DisziplinSortierungTest extends TestCase {

	public function test_sortiert_numerisch_nach_kennzahl_und_nicht_nach_sortierfeld(): void {
		$erwartet = ['1.9', '1.10', '1.11', '1.56', '1.56S', '1.57', '1.58', '1.58 OG', '1.58 OS', '1.60', '2.03', '2.10', '6.10', '6.20', '7.10', '11.10', '12.10'];
		$zeilen = [];
		foreach (array_reverse($erwartet) as $i => $kennzahl) {
			$zeilen[] = ['kennzahl' => $kennzahl, 'sortierung' => $i];
		}
		$this->assertSame($erwartet, array_column(DisziplinRepository::nach_kennzahl($zeilen), 'kennzahl'));
	}
}
