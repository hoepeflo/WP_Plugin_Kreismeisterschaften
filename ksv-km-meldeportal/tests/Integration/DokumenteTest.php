<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Integration;

use KSV\KMM\Application\Ergebnisse\Dokumente;
use KSV\KMM\Infrastructure\Repository\DokumentRepository;

final class DokumenteTest extends IntegrationTestCase {

	private const JAHR = 2091;

	protected function tearDown(): void {
		if (defined('KMM_INTEGRATION') && KMM_INTEGRATION) {
			$repo = new DokumentRepository();
			foreach ([self::JAHR, self::JAHR + 1] as $jahr) {
				foreach ($repo->by_jahr($jahr) as $d) {
					$repo->delete((int) $d['id']);
				}
			}
		}
		parent::tearDown();
	}

	private function anlegen(int $jahr, string $typ, string $titel, int $sortierung): int {
		return (new DokumentRepository())->insert(['jahr' => $jahr, 'typ' => $typ, 'kategorie' => null, 'titel' => $titel, 'quelle' => 'url', 'attachment_id' => null, 'page_id' => null, 'url' => 'https://example.org/', 'sortierung' => $sortierung, 'herkunft' => 'manuell']);
	}

	/** @return list<string> */
	private function titel(int $jahr): array {
		return array_values(array_map(static fn(array $d): string => (string) $d['titel'], (new Dokumente())->by_jahr($jahr)));
	}

	public function test_tauscht_nachbarn_einer_gruppe_ueber_andere_eintraege_hinweg(): void {
		$a = $this->anlegen(self::JAHR, 'disziplinenplan', 'A', 1);
		$this->anlegen(self::JAHR, 'terminplan', 'B', 2);
		$c = $this->anlegen(self::JAHR, 'disziplinenplan', 'C', 3);
		(new Dokumente())->tauschen($a, $c);
		$this->assertSame(['C', 'B', 'A'], $this->titel(self::JAHR));
	}

	public function test_tauscht_nicht_ueber_jahre_hinweg(): void {
		$a = $this->anlegen(self::JAHR, 'ausschreibung', 'A', 1);
		$b = $this->anlegen(self::JAHR + 1, 'ausschreibung', 'B', 1);
		(new Dokumente())->tauschen($a, $b);
		$this->assertSame(['A'], $this->titel(self::JAHR));
		$this->assertSame(['B'], $this->titel(self::JAHR + 1));
	}
}
