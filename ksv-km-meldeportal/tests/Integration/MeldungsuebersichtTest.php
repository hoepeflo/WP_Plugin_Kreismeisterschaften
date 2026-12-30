<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Integration;

use KSV\KMM\Admin\DashboardWidget;
use KSV\KMM\Application\Meldungsuebersicht;
use KSV\KMM\Application\MeldungService;
use KSV\KMM\Application\RegeltabelleImporter;
use KSV\KMM\Application\SchuetzeService;
use KSV\KMM\Application\SportjahrService;
use KSV\KMM\Application\VerarbeitungService;
use KSV\KMM\Application\VereinService;
use KSV\KMM\Auth\Rechte;
use KSV\KMM\Domain\Regeltabelle\Dokument;
use KSV\KMM\Domain\Verarbeitungsstatus;
use KSV\KMM\Http\MeldungsuebersichtFrontend;
use KSV\KMM\Infrastructure\RegelwerkLader;
use KSV\KMM\Infrastructure\Repository\DisziplinRepository;
use KSV\KMM\Infrastructure\Repository\EinzelmeldungRepository;
use KSV\KMM\Infrastructure\Repository\SportjahrRepository;
use KSV\KMM\Infrastructure\Repository\VereinRepository;

final class MeldungsuebersichtTest extends IntegrationTestCase {

	private int $sid;
	/** @var array<string, mixed> */
	private array $verein;
	/** @var array<string, int> Kennzahl → Einzelmeldung */
	private array $em = [];
	private int $schuetze;

	protected function setUp(): void {
		parent::setUp();
		Rechte::cache_leeren();
		$this->sid = (new SportjahrService())->anlegen(2027);
		(new SportjahrRepository())->set_aktiv($this->sid);
		(new SportjahrRepository())->update($this->sid, ['meldung_beginn' => '2026-01-01 00:00:00', 'meldeschluss' => '2099-01-10 22:59:00']);
		remove_all_actions('kmm_regeln_geaendert');
		(new RegeltabelleImporter())->importieren($this->sid, Dokument::fromJson((string) file_get_contents(dirname(__DIR__, 2) . '/docs/regeltabelle-2027-entwurf.json')));
		RegelwerkLader::cache_leeren();
		add_filter('pre_wp_mail', '__return_true');
		$this->verein = $this->verein_anlegen('SV Test', '12345');
		$this->schuetze = $this->schuetze_anlegen('A', 1);
		foreach (['1.10', '1.35'] as $kz) {
			$this->em[ $kz ] = $this->ms()->einzel_anlegen($this->schuetze, $this->disziplin($kz))['id'];
		}
		$this->ms()->ansprechpartner_speichern(['name' => 'Geheime Person', 'email' => 'sl@example.org']);
	}

	protected function tearDown(): void {
		remove_all_filters('pre_wp_mail');
		wp_set_current_user(1);
		Rechte::cache_leeren();
	}

	/** @return array<string, mixed> */
	private function verein_anlegen(string $name, string $vn, bool $aktiv = true, ?bool $test = null): array {
		$id = (new VereinService())->speichern(0, $name, $vn, ['x' . $vn . '@example.org'], $aktiv, '', $test);
		return (array) (new VereinRepository())->find($id) + ['sportjahr_id' => $this->sid];
	}

	private function schuetze_anlegen(string $name, int $nr): int {
		return (new SchuetzeService($this->verein, $this->sid))->speichern(0, ['nachname' => $name, 'vorname' => 'X', 'geburtsdatum' => '1990-01-01', 'geschlecht' => 'm', 'mitgliedsnummer' => '12345000' . $nr])['id'];
	}

	private function disziplin(string $kz): int {
		return RegelwerkLader::engine($this->sid)->regelwerk()->disziplin_nach_kennzahl($kz)->id;
	}

	private function ms(bool $admin = false): MeldungService {
		return new MeldungService($this->verein, $this->sid, $admin);
	}

	/** @return array<string, mixed> */
	private function zeile(): array {
		foreach (Meldungsuebersicht::daten($this->sid)['vereine'] as $z) {
			if ($z['name'] === 'SV Test') {
				return $z;
			}
		}
		$this->fail('SV Test fehlt');
	}

	private function pruefstatus(string $kz): string {
		return (string) (new EinzelmeldungRepository())->find($this->em[ $kz ])['verarbeitungsstatus'];
	}

	public function test_testvereine_und_inaktive_fehlen(): void {
		$this->verein_anlegen('SV Musterhausen', '20001', true, true);
		$this->verein_anlegen('SV Inaktiv', '20002', false);
		$offen = $this->verein_anlegen('SV Offen', '20003');
		// Nach Vereinsnummer (12345 vor 20003), nicht nach Name.
		$this->assertSame(['SV Test', 'SV Offen'], array_column(Meldungsuebersicht::daten($this->sid)['vereine'], 'name'));

		// Speichern ohne Angabe lässt das Kennzeichen unverändert.
		$service = new VereinService();
		$service->speichern((int) $offen['id'], 'SV Offen', '20003', [], true, '', true);
		$service->speichern((int) $offen['id'], 'SV Offen', '20003', [], true);
		$this->assertTrue((new VereinRepository())->find((int) $offen['id'])['ist_test']);
	}

	public function test_status_datum_und_kategorien(): void {
		$z = $this->zeile();
		$this->assertSame(['entwurf', null, []], [$z['status'], $z['datum'], $z['kategorien']], 'Entwurf verrät keine Kategorien');

		$this->ms()->einreichen();
		$z = $this->zeile();
		$this->assertSame('eingereicht', $z['status']);
		$this->assertNotNull($z['datum']);
		$this->assertSame(['luftdruck', 'feuerwaffen'], $z['kategorien']);

		(new VerarbeitungService($this->sid))->sammel_verarbeitet([]);
		(new EinzelmeldungRepository())->update($this->em['1.10'], ['verarbeitet_am' => '2098-01-01 12:00:00']);
		$z = $this->zeile();
		$this->assertSame(['verarbeitet', '2098-01-01 12:00:00'], [$z['status'], $z['datum']]);

		$this->ms()->wieder_oeffnen();
		$z = $this->zeile();
		$this->assertSame(['entwurf', true, []], [$z['status'], $z['wieder_geoeffnet'], $z['kategorien']]);

		// Nichts geändert: nach dem Absenden gleich wieder verarbeitet.
		$this->ms()->einreichen();
		$this->assertSame('verarbeitet', $this->zeile()['status']);
	}

	public function test_nur_geaenderte_meldungen_werden_wieder_ungeprueft(): void {
		$this->ms()->einreichen();
		(new VerarbeitungService($this->sid))->sammel_verarbeitet([]);
		$this->ms()->wieder_oeffnen();
		$this->ms()->einzel_aendern($this->em['1.10'], ['meldeergebnis' => '']);
		$this->assertSame('verarbeitet', $this->pruefstatus('1.10'), 'gleicher Wert ist keine Änderung');
		$this->ms()->einzel_aendern($this->em['1.10'], ['meldeergebnis' => '300']);
		$this->assertSame('ungeprueft', $this->pruefstatus('1.10'));
		$this->assertNull((new EinzelmeldungRepository())->find($this->em['1.10'])['verarbeitet_am']);
		$this->assertSame('verarbeitet', $this->pruefstatus('1.35'));
		$this->ms()->einreichen();
		$this->assertSame('eingereicht', $this->zeile()['status']);
		(new VerarbeitungService($this->sid))->sammel_verarbeitet([]);
		$this->assertSame('verarbeitet', $this->zeile()['status']);
	}

	public function test_backend_und_ablehnung_bleiben_stehen(): void {
		$this->ms()->einreichen();
		$v = new VerarbeitungService($this->sid);
		$v->sammel_verarbeitet([]);
		$v->setzen($this->em['1.35'], Verarbeitungsstatus::NICHT_STARTBERECHTIGT, 'Grund');
		$this->ms(true)->einzel_aendern($this->em['1.10'], ['meldeergebnis' => '310']);
		$this->assertSame('verarbeitet', $this->pruefstatus('1.10'), 'Änderung im Backend');
		$this->ms()->wieder_oeffnen();
		$this->ms()->einzel_aendern($this->em['1.35'], ['meldeergebnis' => '250']);
		$this->assertSame('nicht_startberechtigt', $this->pruefstatus('1.35'));
	}

	public function test_mannschaft_und_schuetzendaten(): void {
		$lg = $this->disziplin('1.10');
		$ids = [$this->em['1.10']];
		foreach ([2, 3] as $nr) {
			$ids[] = $this->em[ 'LG' . $nr ] = $this->ms()->einzel_anlegen($this->schuetze_anlegen('S' . $nr, $nr), $lg)['id'];
		}
		$this->ms()->einreichen();
		$v = new VerarbeitungService($this->sid);
		$v->sammel_verarbeitet([]);
		$this->ms()->wieder_oeffnen();
		$ma = $this->ms()->mannschaft_speichern(null, $lg, $ids);
		$this->assertSame('ungeprueft', $this->pruefstatus('LG2'), 'neu in der Mannschaft');
		$this->assertSame('verarbeitet', $this->pruefstatus('1.35'));
		$this->ms()->einreichen();
		$v->sammel_verarbeitet([]);
		$this->ms()->wieder_oeffnen();
		$this->ms()->mannschaft_speichern((int) $ma['id'], $lg, array_slice($ids, 0, 2));
		$this->assertSame(['verarbeitet', 'ungeprueft'], [$this->pruefstatus('LG2'), $this->pruefstatus('LG3')], 'nur das entfernte Mitglied');
		$this->ms()->mannschaft_loeschen((int) $ma['id']);
		$this->assertSame('ungeprueft', $this->pruefstatus('LG2'));

		$daten = ['nachname' => 'A', 'vorname' => 'X', 'geburtsdatum' => '1960-01-01', 'geschlecht' => 'm', 'mitgliedsnummer' => '123450001'];
		(new SchuetzeService($this->verein, $this->sid, true))->speichern($this->schuetze, $daten);
		$this->assertSame('verarbeitet', $this->pruefstatus('1.35'), 'Backend setzt nicht zurück');
		(new SchuetzeService($this->verein, $this->sid))->speichern($this->schuetze, ['geburtsdatum' => '1990-01-01'] + $daten);
		$this->assertSame('ungeprueft', $this->pruefstatus('1.35'), 'andere Klasse');
	}

	public function test_spalte_blasrohr_folgt_dem_angebot(): void {
		$this->assertSame(['luftdruck', 'feuerwaffen', 'auflage', 'flinte', 'vorderlader', 'lichtschiessen', 'blasrohr'], array_keys(Meldungsuebersicht::daten($this->sid)['kategorien']));
		(new DisziplinRepository())->update($this->disziplin('12.10'), ['angeboten' => false]);
		RegelwerkLader::cache_leeren();
		$this->assertArrayNotHasKey('blasrohr', Meldungsuebersicht::daten($this->sid)['kategorien']);
	}

	public function test_dashboard_widget(): void {
		$this->verein_anlegen('SV Musterhausen', '20001', true, true);
		$this->verein_anlegen('SV Offen', '20003');
		$anzahl = fn(): array => array_map('count', DashboardWidget::daten($this->sid)['vereine']);
		$this->assertSame(['offen' => 1, 'entwurf' => 1, 'eingereicht' => 0, 'verarbeitet' => 0], $anzahl());
		$this->ms()->einreichen();
		$d = DashboardWidget::daten($this->sid);
		$this->assertSame([2, 2, 2, 0], [$d['gesamt'], $d['einzel'], $d['ungeprueft'], $d['konflikte']]);
		$this->assertSame(2, $d['vereine']['eingereicht'][0]['ungeprueft']);
		ob_start();
		DashboardWidget::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString('1 von 2 Vereinen haben abgesendet', $html);
		$this->assertStringContainsString('2 ungeprüft', $html);
		$this->assertStringNotContainsString('Musterhausen', $html);
		(new VerarbeitungService($this->sid))->sammel_verarbeitet([]);
		$this->assertSame(['offen' => 1, 'entwurf' => 0, 'eingereicht' => 0, 'verarbeitet' => 1], $anzahl());
	}

	public function test_shortcode_ohne_personendaten(): void {
		$this->ms()->einreichen();
		$this->verein_anlegen('SV <b>Fett</b>', '20004');
		$html = MeldungsuebersichtFrontend::shortcode();
		$this->assertStringContainsString('Kreismeisterschaften 2027', $html);
		$this->assertStringContainsString('Abgesendet', $html);
		$this->assertStringContainsString('SV Test<small>VN 12345</small>', $html);
		$this->assertSame(2, substr_count($html, 'aria-label="gemeldet"'));
		$this->assertStringNotContainsString('<b>Fett', $html);
		foreach (['Geheime Person', 'example.org', '123450001'] as $privat) {
			$this->assertStringNotContainsString($privat, $html);
		}
		(new SportjahrRepository())->update($this->sid, ['ist_aktiv' => false]);
		$this->assertStringContainsString('keine Meldungsübersicht', MeldungsuebersichtFrontend::shortcode());
	}
}
