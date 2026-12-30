<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Integration;

use KSV\KMM\Application\BuchungService;
use KSV\KMM\Application\MeldungService;
use KSV\KMM\Application\PdfStartplan;
use KSV\KMM\Application\RegeltabelleImporter;
use KSV\KMM\Application\SchuetzeService;
use KSV\KMM\Application\SportjahrService;
use KSV\KMM\Application\StartplanAnsicht;
use KSV\KMM\Application\StartplanService;
use KSV\KMM\Application\Startplatzvergabe;
use KSV\KMM\Application\VereinService;
use KSV\KMM\Auth\Rechte;
use KSV\KMM\Domain\Regeltabelle\Dokument;
use KSV\KMM\Domain\WettkampftagStatus;
use KSV\KMM\Http\Shortcode;
use KSV\KMM\Infrastructure\RegelwerkLader;
use KSV\KMM\Infrastructure\Repository\BuchungRepository;
use KSV\KMM\Infrastructure\Repository\SportjahrRepository;
use KSV\KMM\Infrastructure\Repository\VereinRepository;
use KSV\KMM\Infrastructure\Repository\WettkampftagRepository;
use KSV\KMM\Support\Clock;

/**
 * Phase 2, Meilenstein 9: Restverteilung, Verschieben, Tauschen, Veröffentlichung (Konzept 12.5/12.6).
 */
final class RestverteilungTest extends IntegrationTestCase {

	private int $sid;
	/** @var array<string, array<string, mixed>> */
	private array $vereine = [];
	/** @var array<string, int> */
	private array $em = [];
	private int $lg;
	private int $lp;
	private int $tag;
	private int $dg1;
	private int $dg2;
	private int $dg3;
	/** @var list<int> */
	private array $staende = [];

	protected function setUp(): void {
		parent::setUp();
		Rechte::cache_leeren();
		$this->sid = (new SportjahrService())->anlegen(2027);
		(new SportjahrRepository())->update($this->sid, ['meldung_beginn' => '2026-01-01 00:00:00', 'meldeschluss' => '2099-01-10 22:59:00']);
		remove_all_actions('kmm_regeln_geaendert');
		(new RegeltabelleImporter())->importieren($this->sid, Dokument::fromJson((string) file_get_contents(dirname(__DIR__, 2) . '/docs/regeltabelle-2026.json')));
		RegelwerkLader::cache_leeren();
		add_filter('pre_wp_mail', static fn() => true);
		$rw = RegelwerkLader::engine($this->sid)->regelwerk();
		$this->lg = $rw->disziplin_nach_kennzahl('1.10')->id;
		$this->lp = $rw->disziplin_nach_kennzahl('2.10')->id;
		// Verein A: A1 (1.10 + 2.10), A2 (1.10). Verein B: B1, B2 (1.10).
		foreach ([['A', '12345', [['A1', ['1.10', '2.10']], ['A2', ['1.10']]]], ['B', '12346', [['B1', ['1.10']], ['B2', ['1.10']]]]] as [$name, $vn, $leute]) {
			$vid = (new VereinService())->speichern(0, 'SV ' . $name, $vn, [strtolower($name) . '@example.org'], true);
			$v = (array) (new VereinRepository())->find($vid);
			$v['sportjahr_id'] = $this->sid;
			$this->vereine[ $name ] = $v;
			$ss = new SchuetzeService($v, $this->sid);
			$ms = new MeldungService($v, $this->sid);
			foreach ($leute as $i => [$n, $dis]) {
				$s = $ss->speichern(0, ['nachname' => $n, 'vorname' => 'X', 'geburtsdatum' => '1990-01-01', 'geschlecht' => 'm', 'mitgliedsnummer' => $vn . '000' . ($i + 1)])['id'];
				foreach ($dis as $kz) {
					$this->em[ $n . '_' . $kz ] = $ms->einzel_anlegen($s, $rw->disziplin_nach_kennzahl($kz)->id)['id'];
				}
			}
			$ms->ansprechpartner_speichern(['name' => 'SL ' . $name, 'email' => 'sl-' . strtolower($name) . '@example.org']);
			$ms->einreichen();
		}
		// Tag mit zwei Ständen; DG1 09:00–10:30 (1.10), DG2 10:00–11:30 (2.10, überschneidet DG1),
		// DG3 12:00–13:00 (2.10, ohne Überschneidung).
		$sp = new StartplanService($this->sid);
		$this->tag = $sp->tag_speichern(0, ['datum' => '2027-03-06', 'bezeichnung' => 'KM Luftdruck', 'ort' => 'Bad Fallingbostel', 'buchungsfrist' => '2099-02-20 22:59:00']);
		$this->staende = [$sp->einheit_speichern(0, $this->tag, 'Stand 1', 1), $sp->einheit_speichern(0, $this->tag, 'Stand 2', 1)];
		$this->dg1 = $sp->durchgang_speichern(0, $this->tag, 1, '', Clock::local_to_utc('2027-03-06 09:00'), Clock::local_to_utc('2027-03-06 10:30'));
		$this->dg2 = $sp->durchgang_speichern(0, $this->tag, 2, '', Clock::local_to_utc('2027-03-06 10:00'), Clock::local_to_utc('2027-03-06 11:30'));
		$sp->zulassung_hinzufuegen($this->dg1, $this->lg, null);
		$this->dg3 = $sp->durchgang_speichern(0, $this->tag, 3, '', Clock::local_to_utc('2027-03-06 12:00'), Clock::local_to_utc('2027-03-06 13:00'));
		$sp->zulassung_hinzufuegen($this->dg2, $this->lp, null);
		$sp->zulassung_hinzufuegen($this->dg3, $this->lp, null);
		$sp->freigeben($this->tag);
	}

	protected function tearDown(): void {
		remove_all_filters('pre_wp_mail');
		wp_set_current_user(1);
		Rechte::cache_leeren();
	}

	/** Buchungsfrist auf die Vergangenheit setzen. */
	private function frist_beenden(): void {
		(new WettkampftagRepository())->update($this->tag, ['buchungsfrist' => '2020-01-01 00:00:00']);
	}

	public function test_restverteilung_erst_nach_der_frist(): void {
		$v = new Startplatzvergabe($this->sid);
		try {
			$v->restverteilung($this->tag);
			$this->fail('Restverteilung vor der Frist');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('Buchungsfrist läuft noch', $e->getMessage());
		}
		$this->frist_beenden();
		$r = $v->restverteilung($this->tag);
		$this->assertSame(3, $r['verteilt'], 'zwei von vier Startern in 1.10 und A1 in 2.10');
	}

	public function test_restverteilung_fuellt_freie_plaetze_und_meldet_den_rest(): void {
		$this->frist_beenden();
		$vergabe = new Startplatzvergabe($this->sid);
		$offen = $vergabe->ohne_platz($this->tag);
		$this->assertCount(5, $offen, 'vier Starter in 1.10 und einer in 2.10');

		$vorschau = $vergabe->restverteilung($this->tag, true);
		$this->assertSame(0, (new BuchungRepository())->count(['wettkampftag_id' => $this->tag]), 'Vorschau schreibt nichts');

		$r = $vergabe->restverteilung($this->tag);
		$this->assertSame($vorschau['verteilt'], $r['verteilt'], 'Vorschau und Lauf stimmen überein');
		$this->assertSame(3, $r['verteilt'], 'zwei Plätze in DG1 (1.10) und einer für A1 in 2.10');
		$this->assertCount(2, $r['offen'], 'zwei Starter aus 1.10 bleiben ohne Platz');
		$this->assertStringContainsString('kein freier Platz', $r['offen'][0]['grund']);
		$this->assertSame(3, (new BuchungRepository())->count(['wettkampftag_id' => $this->tag]));

		// A1 steht in DG1 (1.10); DG2 überschneidet sich damit, deshalb geht 2.10 in DG3.
		$nach_meldung = [];
		foreach ((new BuchungRepository())->by_wettkampftag($this->tag) as $b) {
			$nach_meldung[ (int) $b['einzelmeldung_id'] ] = (int) $b['durchgang_id'];
		}
		$this->assertSame($this->dg1, $nach_meldung[ $this->em['A1_1.10'] ] ?? 0);
		$this->assertSame($this->dg3, $nach_meldung[ $this->em['A1_2.10'] ] ?? 0, 'DG2 überschneidet sich, DG3 nicht');

		// Zweiter Lauf ändert nichts mehr.
		$this->assertSame(0, $vergabe->restverteilung($this->tag)['verteilt']);
	}

	public function test_restverteilung_beachtet_zeitueberschneidung(): void {
		$this->frist_beenden();
		// A1 bucht selbst 1.10 in DG1 – 2.10 in DG2 überschneidet sich und darf nicht zugeteilt werden.
		$admin = new BuchungService($this->vereine['A'], $this->sid, true);
		$admin->buchen($this->tag, $this->dg1, $this->staende[0], 1, $this->em['A1_1.10']);
		$r = (new Startplatzvergabe($this->sid))->restverteilung($this->tag);
		foreach ((new BuchungRepository())->by_wettkampftag($this->tag) as $b) {
			if ((int) $b['einzelmeldung_id'] === $this->em['A1_2.10']) {
				$this->assertSame($this->dg3, (int) $b['durchgang_id'], 'A1 darf nicht in den überschneidenden DG2, sondern nur in DG3');
			}
		}
		$this->assertGreaterThan(0, $r['verteilt']);
	}

	public function test_verschieben_auf_freien_platz(): void {
		$this->frist_beenden();
		$admin = new BuchungService($this->vereine['A'], $this->sid, true);
		$id = $admin->buchen($this->tag, $this->dg1, $this->staende[0], 1, $this->em['A2_1.10'])['buchung_id'];
		$r = (new Startplatzvergabe($this->sid))->verschieben($id, $this->dg1, $this->staende[1], 1);
		$this->assertFalse($r['getauscht']);
		$b = (array) (new BuchungRepository())->find($id);
		$this->assertSame($this->staende[1], (int) $b['einheit_id']);
	}

	public function test_verschieben_auf_belegten_platz_tauscht(): void {
		$this->frist_beenden();
		$a = new BuchungService($this->vereine['A'], $this->sid, true);
		$b = new BuchungService($this->vereine['B'], $this->sid, true);
		$id_a = $a->buchen($this->tag, $this->dg1, $this->staende[0], 1, $this->em['A2_1.10'])['buchung_id'];
		$id_b = $b->buchen($this->tag, $this->dg1, $this->staende[1], 1, $this->em['B1_1.10'])['buchung_id'];
		$r = (new Startplatzvergabe($this->sid))->verschieben($id_a, $this->dg1, $this->staende[1], 1);
		$this->assertTrue($r['getauscht']);
		$this->assertStringContainsString('B1', $r['mit']);
		$repo = new BuchungRepository();
		$this->assertSame($this->staende[1], (int) ((array) $repo->find($id_a))['einheit_id']);
		$this->assertSame($this->staende[0], (int) ((array) $repo->find($id_b))['einheit_id']);
		$this->assertSame(2, $repo->count(['wettkampftag_id' => $this->tag]), 'beide Buchungen bleiben erhalten');
	}

	public function test_verschieben_prueft_zulassung(): void {
		$this->frist_beenden();
		$a = new BuchungService($this->vereine['A'], $this->sid, true);
		$id = $a->buchen($this->tag, $this->dg1, $this->staende[0], 1, $this->em['A2_1.10'])['buchung_id'];
		try {
			(new Startplatzvergabe($this->sid))->verschieben($id, $this->dg2, $this->staende[0], 1);
			$this->fail('Verschieben in einen Durchgang ohne Zulassung');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('nicht zugelassen', $e->getMessage());
		}
	}

	public function test_matrix_zeigt_alle_plaetze_und_markiert_unzulaessige(): void {
		$this->frist_beenden();
		$a = new BuchungService($this->vereine['A'], $this->sid, true);
		$a->buchen($this->tag, $this->dg1, $this->staende[0], 1, $this->em['A2_1.10']);
		$m = (new Startplatzvergabe($this->sid))->matrix($this->tag);

		// Zwei Stände mit Kapazität 1 ergeben zwei Spalten – auch die freien.
		$this->assertCount(2, $m['spalten']);
		$this->assertSame('Stand 1', $m['spalten'][0]['label']);
		$this->assertCount(3, $m['durchgaenge'], 'DG1, DG2 und DG3');
		$this->assertSame(1, $m['gebucht']);
		$this->assertSame(6, $m['plaetze'], 'drei Durchgänge mal zwei Stände');

		$dg1 = $m['durchgaenge'][0];
		$key = (string) $m['spalten'][0]['key'];
		$this->assertSame('A2, X', $dg1['zellen'][ $key ]['name']);
		$this->assertSame('SV A', $dg1['zellen'][ $key ]['verein']);
		$this->assertArrayNotHasKey((string) $m['spalten'][1]['key'], $dg1['zellen'], 'Stand 2 ist frei');
		$this->assertTrue($dg1['erlaubt'][ $key ]);
		$this->assertTrue($dg1['zustaendig']);
		$this->assertSame('09:00', $dg1['beginn']);
		$this->assertStringContainsString('1.10', (string) $dg1['zulassungen']);
	}

	public function test_startplan_zeigt_disziplin_und_klasse_nur_wenn_sie_unterscheiden(): void {
		$this->frist_beenden();
		(new Startplatzvergabe($this->sid))->restverteilung($this->tag);
		(new StartplanService($this->sid))->veroeffentlichen($this->tag, false);

		// Zwei Disziplinen: die Kennzahl gehört in jede Zelle. Die Klasse steht immer dort.
		$plan = (array) StartplanAnsicht::plan($this->tag);
		$this->assertCount(2, $plan['disziplinen'], '1.10 und 2.10');
		$html = Shortcode::startplan(['tag' => (string) $this->tag]);
		$this->assertStringContainsString('Disziplinen:', $html, 'Kennzahlen werden in der Kopfzeile aufgeschlüsselt');
		$this->assertGreaterThan(1, substr_count($html, '1.10'), 'Kennzahl steht an jedem Startplatz');
		$this->assertGreaterThan(1, substr_count($html, 'Herren I'), 'Klasse steht an jedem Startplatz');
		$pdf = (new PdfStartplan())->html($plan);
		$this->assertGreaterThan(1, substr_count($pdf, '1.10'), 'auch im PDF');
		$this->assertGreaterThan(1, substr_count($pdf, 'Herren I'), 'auch im PDF an jedem Startplatz');

		// Mit Filter auf eine Disziplin bleibt nur eine übrig: dann reicht die Kopfzeile.
		$gefiltert = (array) StartplanAnsicht::plan($this->tag, '1.10');
		$this->assertCount(1, $gefiltert['disziplinen']);
		$html = Shortcode::startplan(['tag' => (string) $this->tag, 'disziplin' => '1.10']);
		$this->assertStringNotContainsString('Disziplinen:', $html);
		$this->assertSame(1, substr_count($html, '1.10'), 'Kennzahl nur noch in der Kopfzeile');
		$this->assertGreaterThan(1, substr_count($html, 'Herren I'), 'die Klasse bleibt am Startplatz');
	}

	public function test_veroeffentlichung_sperrt_die_buchung_und_bleibt_sichtbar(): void {
		$this->frist_beenden();
		$sp = new StartplanService($this->sid);
		try {
			$sp->veroeffentlichen($this->tag);
			$this->fail('Veröffentlichung ohne Buchungen');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('keine Buchung', $e->getMessage());
		}
		(new Startplatzvergabe($this->sid))->restverteilung($this->tag);
		$sp->veroeffentlichen($this->tag, false);
		$tag = (array) (new WettkampftagRepository())->find($this->tag);
		$this->assertSame(WettkampftagStatus::VEROEFFENTLICHT, (string) $tag['status']);
		$this->assertNotNull($tag['veroeffentlicht_am']);

		$verein = new BuchungService($this->vereine['A'], $this->sid);
		$tage = $verein->tage();
		$this->assertCount(1, $tage, 'veröffentlichte Tage bleiben für Vereine sichtbar');
		$this->assertFalse($tage[0]['buchbar']);
		$this->assertStringContainsString('veröffentlicht', $tage[0]['grund']);

		// Nach der Veröffentlichung sehen Vereine auch fremde Starter mit Namen (Konzept 12.6).
		$raster = (new BuchungService($this->vereine['B'], $this->sid))->raster($this->tag);
		$fremde = [];
		foreach ($raster['durchgaenge'] as $dg) {
			foreach ($dg['belegung'] as $plaetze) {
				foreach ($plaetze as $platz) {
					if (!$platz['eigen']) {
						$fremde[] = $platz;
					}
				}
			}
		}
		$this->assertNotSame([], $fremde, 'Verein B sieht Plätze von Verein A');
		$this->assertNotSame('', $fremde[0]['name'], 'mit Namen');
		$this->assertSame('SV A', $fremde[0]['verein']);

		$sp->veroeffentlichung_zuruecknehmen($this->tag);
		$raster = (new BuchungService($this->vereine['B'], $this->sid))->raster($this->tag);
		foreach ($raster['durchgaenge'] as $dg) {
			foreach ($dg['belegung'] as $plaetze) {
				foreach ($plaetze as $platz) {
					if (!$platz['eigen']) {
						$this->assertSame('', $platz['name'], 'vor der Veröffentlichung nur „belegt“');
					}
				}
			}
		}
		$this->assertSame(WettkampftagStatus::FREIGEGEBEN, (string) ((array) (new WettkampftagRepository())->find($this->tag))['status']);
	}

	/** Testvereine fehlen überall; ihr Platz bleibt gehalten und kommt mit dem Häkchen zurück. */
	public function test_testverein_fehlt_im_startplan_und_in_den_auswertungen(): void {
		$a = (int) $this->vereine['A']['id'];
		(new BuchungService($this->vereine['A'], $this->sid))->buchen($this->tag, $this->dg1, $this->staende[0], 1, $this->em['A1_1.10']);
		$stand = function (): array {
			$pruefung = (new \KSV\KMM\Application\Abschluss())->pruefen($this->sid);
			$vergabe = new Startplatzvergabe($this->sid);
			$u = (new StartplanService($this->sid))->uebersicht($this->tag);
			$vn = static fn(array $z): array => array_values(array_unique(array_map(static fn($x): string => $x->vn_name, $z)));
			return [
				'pruefliste' => array_values(array_unique(array_map(static fn(array $e): string => (string) $e['verein']['name'], (new \KSV\KMM\Application\VerarbeitungService($this->sid))->liste()))),
				'export'     => $vn((new \KSV\KMM\Application\ExportService())->zeilen($this->sid)),
				'ohne_platz' => array_column($vergabe->ohne_platz($this->tag), 'name'),
				'gebucht'    => [$u['buchungen'], $u['test_buchungen'], $vergabe->matrix($this->tag)['gebucht']],
				'starter'    => StartplanAnsicht::plan($this->tag, '', true)['starter'] ?? 0,
				'mail'       => array_map(static fn(array $b): string => (string) $b['verein']['name'], BuchungService::betroffene_vereine($this->sid, $this->tag)),
				'abschluss'  => [$pruefung['meldungen'], $pruefung['starter'], $pruefung['vereine_ohne_beleg']],
			];
		};
		$vorher = $stand();
		$this->assertSame([1, 0, 1], $vorher['gebucht']);
		$this->assertSame(1, $vorher['starter']);
		$this->assertSame(['SV A', 'SV B'], $vorher['mail']);
		$this->assertSame([2, 5, ['SV A', 'SV B']], $vorher['abschluss']);

		(new VereinRepository())->update($a, ['ist_test' => true]);
		$this->assertSame([
			'pruefliste' => ['SV B'],
			'export'     => ['SV B'],
			'ohne_platz' => ['B1, X', 'B2, X'],
			'gebucht'    => [0, 1, 0],
			'starter'    => 0,
			'mail'       => ['SV B'],
			'abschluss'  => [1, 2, ['SV B']],
		], $stand());
		$this->assertSame([], (new BuchungService((array) (new VereinRepository())->find($a), $this->sid))->tage(), 'Testverein kann nicht buchen');
		try {
			(new StartplanService($this->sid))->veroeffentlichen($this->tag, false, false);
			$this->fail('nur Testbuchungen: leerer Plan');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('noch keine Buchung', $e->getMessage());
		}

		$_GET = ['sportjahr' => $this->sid, 'tag' => $this->tag, 'tab' => 'startplan'];
		$seiten = [];
		foreach ([\KSV\KMM\Admin\WettkampftagePage::class, \KSV\KMM\Admin\ExportPage::class, \KSV\KMM\Admin\VerarbeitungPage::class] as $seite) {
			ob_start();
			$seite::render();
			$seiten[] = (string) ob_get_clean();
		}
		$_GET = [];
		$this->assertStringContainsString('Von Testvereinen gehalten: 1.', $seiten[0]);
		$this->assertStringNotContainsString('A1, X', $seiten[0]);
		$this->assertStringContainsString('1 Vereine eingereicht', $seiten[1]);
		$this->assertStringNotContainsString('SV A', $seiten[1] . $seiten[2]);

		// Der gehaltene Platz wird nicht überbucht: von zwei Plätzen in 1.10 bleibt einer.
		$zelle = (new Startplatzvergabe($this->sid))->matrix($this->tag)['durchgaenge'][0]['zellen'][ $this->staende[0] . '-1' ];
		$this->assertSame(['Testverein', 'Platz gehalten'], [$zelle['verein'], $zelle['name']]);
		$this->frist_beenden();
		$r = (new Startplatzvergabe($this->sid))->restverteilung($this->tag);
		$this->assertSame([1, 1], [$r['verteilt'], count($r['offen'])]);

		// Nach der Veröffentlichung sieht ein anderer Verein nur „belegt“, keinen Namen.
		(new StartplanService($this->sid))->veroeffentlichen($this->tag, false, false);
		$this->assertSame(1, StartplanAnsicht::plan($this->tag)['starter'] ?? 0);
		$belegt = (new BuchungService($this->vereine['B'], $this->sid))->raster($this->tag)['durchgaenge'][0]['belegung'][ $this->staende[0] ][1];
		$this->assertSame(['', ''], [$belegt['name'], $belegt['verein']]);

		(new VereinRepository())->update($a, ['ist_test' => false]);
		$nachher = $stand();
		$this->assertSame([2, 0, 2], $nachher['gebucht'], 'alte Buchung ist wieder da');
		$this->assertSame(2, $nachher['starter']);
		$this->assertSame($vorher['pruefliste'], $nachher['pruefliste']);
		$this->assertSame($vorher['export'], $nachher['export']);
		$this->assertSame($vorher['abschluss'], $nachher['abschluss']);
	}
}
