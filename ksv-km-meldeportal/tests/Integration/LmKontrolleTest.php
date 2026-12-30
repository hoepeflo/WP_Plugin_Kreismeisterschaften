<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Integration;

use KSV\KMM\Admin\ExportPage;
use KSV\KMM\Admin\UebersichtPage;
use KSV\KMM\Application\LmKontrolle;
use KSV\KMM\Application\MeldungService;
use KSV\KMM\Application\RegeltabelleImporter;
use KSV\KMM\Application\SchuetzeService;
use KSV\KMM\Application\SportjahrService;
use KSV\KMM\Application\VereinService;
use KSV\KMM\Domain\Regeltabelle\Dokument;
use KSV\KMM\Infrastructure\RegelwerkLader;
use KSV\KMM\Infrastructure\Repository\EinzelmeldungRepository;
use KSV\KMM\Infrastructure\Repository\ProtokollRepository;
use KSV\KMM\Infrastructure\Repository\SportjahrRepository;
use KSV\KMM\Infrastructure\Repository\VereinRepository;

final class LmKontrolleTest extends IntegrationTestCase {

	private static function seite(callable $render): string {
		ob_start();
		$render();
		return (string) ob_get_clean();
	}

	public function test_kontrolle_abhaken_und_nach_aenderung_wieder_offen(): void {
		delete_option(LmKontrolle::OPTION);
		add_filter('pre_wp_mail', static fn() => true);
		remove_all_actions('kmm_regeln_geaendert');
		$sid = (new SportjahrService())->anlegen(2027);
		$jahre = new SportjahrRepository();
		$jahre->set_aktiv($sid);
		$jahre->update($sid, ['meldung_beginn' => '2026-01-01 00:00:00', 'meldeschluss' => '2099-01-10 22:59:00']);
		(new RegeltabelleImporter())->importieren($sid, Dokument::fromJson((string) file_get_contents(dirname(__DIR__, 2) . '/docs/regeltabelle-2026.json')));
		RegelwerkLader::cache_leeren();

		$vid = (new VereinService())->speichern(0, 'SV Test', '12345', ['test@example.org'], true);
		$verein = (array) (new VereinRepository())->find($vid);
		$verein['sportjahr_id'] = $sid;
		$schuetzen = new SchuetzeService($verein, $sid);
		$ms = new MeldungService($verein, $sid);
		$lg = RegelwerkLader::engine($sid)->regelwerk()->disziplin_nach_kennzahl('1.10')->id;
		$ids = [];
		foreach (['Müller', 'Beta'] as $i => $name) {
			$s = $schuetzen->speichern(0, ['nachname' => $name, 'vorname' => 'Hans', 'geburtsdatum' => '1985-06-15', 'geschlecht' => 'm', 'mitgliedsnummer' => '12345000' . ($i + 1)])['id'];
			$ids[] = (int) $ms->einzel_anlegen($s, $lg)['id'];
		}
		$ms->einzel_aendern($ids[0], ['nicht_meldung' => true]);
		$ms->ansprechpartner_speichern(['name' => 'SL', 'email' => 'sl@example.org']);
		$this->assertSame(0, LmKontrolle::pruefen($sid)['gesamt'], 'Entwürfe zählen nicht');
		$ms->einreichen();

		$punkt = 'melden“ kontrollieren</strong>';
		$this->assertStringNotContainsString($punkt, self::seite([UebersichtPage::class, 'render']), 'vor Meldeschluss kein Hinweis');
		$jahre->update($sid, ['meldeschluss' => '2026-01-10 22:59:00']);

		$k = LmKontrolle::pruefen($sid);
		$this->assertSame([2, 1, false, null], [$k['gesamt'], $k['markiert'], $k['erledigt'], $k['vermerk']]);
		$this->assertStringContainsString($punkt, self::seite([UebersichtPage::class, 'render']));
		$html = self::seite([ExportPage::class, 'render']);
		$this->assertStringContainsString('Müller, Hans', $html);
		$this->assertStringNotContainsString('Beta, Hans', $html);
		$this->assertStringContainsString('noch nicht kontrolliert', $html);
		$this->assertStringContainsString('Meldungen herunterladen', $html, 'Export bleibt möglich');

		LmKontrolle::abhaken($sid, $k['stand']);
		$this->assertTrue(LmKontrolle::pruefen($sid)['erledigt']);
		$this->assertCount(1, (new ProtokollRepository())->where(['aktion' => 'lm_kontrolle.abgehakt']));
		$this->assertStringNotContainsString($punkt, self::seite([UebersichtPage::class, 'render']));
		$this->assertStringNotContainsString('noch nicht kontrolliert', self::seite([ExportPage::class, 'render']));

		$einzel = new EinzelmeldungRepository();
		$einzel->update($ids[1], ['meldeergebnis' => 380.0]);
		$this->assertTrue(LmKontrolle::pruefen($sid)['erledigt'], 'Ergebnis ändert nichts an der Kontrolle');
		$einzel->update($ids[1], ['nicht_meldung' => true]);
		$neu = LmKontrolle::pruefen($sid);
		$this->assertFalse($neu['erledigt'], 'geänderter Haken öffnet die Kontrolle wieder');
		$this->assertNotNull($neu['vermerk']);
		$this->assertStringContainsString('Änderungen seit der Kontrolle', self::seite([UebersichtPage::class, 'render']));

		try {
			LmKontrolle::abhaken($sid, $k['stand']);
			$this->fail('Veraltete Liste darf nicht abgehakt werden');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('inzwischen geändert', $e->getMessage());
		}
		LmKontrolle::abhaken($sid, $neu['stand']);
		LmKontrolle::zuruecknehmen($sid);
		$this->assertNull(LmKontrolle::pruefen($sid)['vermerk']);

		// Testvereine fehlen in der Kontrolle und im Entwurfsfilter von „Meldungen prüfen“.
		$vereine = new VereinRepository();
		$vereine->update($vid, ['ist_test' => true]);
		$this->assertSame([0, []], [LmKontrolle::pruefen($sid)['gesamt'], LmKontrolle::pruefen($sid)['vereine']]);
		$this->assertStringNotContainsString($punkt, self::seite([UebersichtPage::class, 'render']));
		$this->assertStringNotContainsString('SV Test', self::seite([ExportPage::class, 'render']));
		$meldungen = new \KSV\KMM\Infrastructure\Repository\MeldungRepository();
		$meldungen->update((int) $meldungen->by_verein($vid, $sid)['id'], ['status' => 'entwurf']);
		$pruefung = new \KSV\KMM\Application\VerarbeitungService($sid);
		$filter = ['status' => \KSV\KMM\Application\VerarbeitungService::FILTER_ENTWURF];
		$this->assertCount(0, $pruefung->liste($filter));
		$vereine->update($vid, ['ist_test' => false]);
		$this->assertCount(2, $pruefung->liste($filter));
	}
}
