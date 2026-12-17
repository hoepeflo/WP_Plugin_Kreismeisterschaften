<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Repository;

use KSV\KMM\Infrastructure\Repository\WettkampftagRepository;
use PHPUnit\Framework\TestCase;

/** Mehrere Kalendertermine je Wettkampftag (beitrag_ids) mit Rückfall auf beitrag_id. */
final class WettkampftagBeitraegeTest extends TestCase {

	public function test_liest_liste_in_gewaehlter_reihenfolge(): void {
		$this->assertSame([12, 7], WettkampftagRepository::beitrag_ids(['beitrag_id' => 12, 'beitrag_ids' => '12,7']));
	}

	public function test_alter_datensatz_liefert_einzelne_beitrag_id(): void {
		$this->assertSame([12], WettkampftagRepository::beitrag_ids(['beitrag_id' => 12, 'beitrag_ids' => '']));
		$this->assertSame([12], WettkampftagRepository::beitrag_ids(['beitrag_id' => '12']));
		$this->assertSame([], WettkampftagRepository::beitrag_ids(['beitrag_id' => null, 'beitrag_ids' => '']));
	}

	public function test_spalten_ohne_leere_und_doppelte(): void {
		$this->assertSame(['beitrag_id' => 7, 'beitrag_ids' => '7,12'], WettkampftagRepository::beitrag_spalten(['', '7', 0, '12', '7']));
		$this->assertSame(['beitrag_id' => null, 'beitrag_ids' => ''], WettkampftagRepository::beitrag_spalten(['', '']));
	}
}
