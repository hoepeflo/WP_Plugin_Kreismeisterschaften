<?php
/**
 * Aufbau eines Wettkampftags (Konzept 12.3): Wettkampftag → Einheiten (Stände, Scheiben,
 * Rotten mit Kapazität) → Durchgänge (Beginn, Ende, zugelassene Kombinationen Disziplin ×
 * Startklasse). Platz = Durchgang × Einheit × Position.
 *
 * Alles im Status „Entwurf“ ist für Vereine unsichtbar; Freigabe und Buchung folgen
 * (Meilenstein 8). Schreiben verlangt das Recht „Startplan bearbeiten“; Referenten
 * dürfen Zulassungen nur für Disziplinen ihres Zuständigkeitsbereichs setzen.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Application;

use KSV\KMM\Application\App\KmApp;
use KSV\KMM\Auth\Rechte;
use KSV\KMM\Domain\Engine\Disziplin;
use KSV\KMM\Domain\Engine\Klasse;
use KSV\KMM\Domain\RegelModus;
use KSV\KMM\Domain\Verarbeitungsstatus;
use KSV\KMM\Domain\WettkampftagStatus;
use KSV\KMM\Infrastructure\RegelwerkLader;
use KSV\KMM\Infrastructure\Repository\BuchungRepository;
use KSV\KMM\Infrastructure\Repository\DurchgangRepository;
use KSV\KMM\Infrastructure\Repository\DurchgangZulassungRepository;
use KSV\KMM\Infrastructure\Repository\EinheitRepository;
use KSV\KMM\Infrastructure\Repository\EinzelmeldungRepository;
use KSV\KMM\Infrastructure\Repository\MeldungRepository;
use KSV\KMM\Infrastructure\Repository\SportjahrRepository;
use KSV\KMM\Infrastructure\Repository\VereinRepository;
use KSV\KMM\Infrastructure\Repository\WettkampftagRepository;
use KSV\KMM\Http\Router;
use KSV\KMM\Support\Clock;
use KSV\KMM\Support\Settings;

final class StartplanService {

	private WettkampftagRepository $tage;
	private EinheitRepository $einheiten;
	private DurchgangRepository $durchgaenge;
	private DurchgangZulassungRepository $zulassungen;
	private BuchungRepository $buchungen;

	public function __construct(private readonly int $sportjahr_id) {
		$this->tage = new WettkampftagRepository();
		$this->einheiten = new EinheitRepository();
		$this->durchgaenge = new DurchgangRepository();
		$this->zulassungen = new DurchgangZulassungRepository();
		$this->buchungen = new BuchungRepository();
	}

	// ----- Rechte ---------------------------------------------------------------------------

	private function schreibrecht(): void {
		if (!Rechte::hat_recht(Rechte::RECHT_STARTPLAN)) {
			throw new \RuntimeException('Kein Recht, den Startplan zu bearbeiten.');
		}
		$sportjahr = (new SportjahrRepository())->find($this->sportjahr_id);
		if ($sportjahr === null) {
			throw new \RuntimeException('Sportjahr nicht gefunden.');
		}
		if ($sportjahr['abgeschlossen_am'] !== null) {
			throw new \RuntimeException('Das Sportjahr ist abgeschlossen.');
		}
	}

	/**
	 * Darf der Benutzer diesen Durchgang anfassen? Referenten nur, wenn alle zugelassenen
	 * Disziplinen in ihrem Bereich liegen (ein leerer Durchgang gehört allen).
	 */
	public function durchgang_zustaendig(int $durchgang_id): bool {
		if (Rechte::ist_admin()) {
			return true;
		}
		$rw = RegelwerkLader::laden($this->sportjahr_id);
		foreach ($this->zulassungen->by_durchgang($durchgang_id) as $z) {
			$d = $rw->disziplin((int) $z['disziplin_id']);
			if ($d === null || !Rechte::zustaendig($d)) {
				return false;
			}
		}
		return true;
	}

	// ----- Wettkampftag --------------------------------------------------------------------

	/**
	 * @return array<string, mixed>
	 */
	public function tag(int $id): array {
		$tag = $this->tage->find($id);
		if ($tag === null || (int) $tag['sportjahr_id'] !== $this->sportjahr_id) {
			throw new \RuntimeException('Wettkampftag nicht gefunden.');
		}
		return $tag;
	}

	/**
	 * @param array<string, mixed> $daten datum (Y-m-d), bezeichnung, ort, buchungsfrist (UTC|null), hinweis, beitrag_ids (Liste) oder beitrag_id, ergebnis_url
	 */
	public function tag_speichern(int $id, array $daten): int {
		$this->schreibrecht();
		$datum = trim((string) ($daten['datum'] ?? ''));
		$dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
		if ($dt === false || $dt->format('Y-m-d') !== $datum) {
			throw new \InvalidArgumentException('Bitte ein gültiges Datum angeben.');
		}
		// Schutz vor Tippfehlern wie „0027“ statt „2027“ (Datumsfeld nimmt jede Jahreszahl an).
		$jahr = (int) $dt->format('Y');
		if ($jahr < 2000 || $jahr > 2100) {
			throw new \InvalidArgumentException(sprintf('Das Jahr %d ist nicht plausibel. Bitte das Datum prüfen (z. B. 2027 statt 0027).', $jahr));
		}
		$satz = [
			'datum'        => $datum,
			'bezeichnung'  => mb_substr(trim((string) ($daten['bezeichnung'] ?? '')), 0, 150),
			'ort'          => mb_substr(trim((string) ($daten['ort'] ?? '')), 0, 150),
			'buchungsfrist' => $daten['buchungsfrist'] ?? null,
			'hinweis'      => $daten['hinweis'] ?? null,
			'schiessstand_id' => isset($daten['schiessstand_id']) && (int) $daten['schiessstand_id'] > 0 ? (int) $daten['schiessstand_id'] : null,
			'ergebnis_url' => isset($daten['ergebnis_url']) ? esc_url_raw((string) $daten['ergebnis_url']) : '',
			'sortierung'   => (int) ($daten['sortierung'] ?? 0),
			'updated_at'   => Clock::now_utc(),
		];
		// Mehrere Kalendertermine je Tag; ein einzelnes beitrag_id bleibt als Eingabe möglich.
		$beitraege = isset($daten['beitrag_ids']) && is_array($daten['beitrag_ids']) ? $daten['beitrag_ids'] : [$daten['beitrag_id'] ?? null];
		$satz += WettkampftagRepository::beitrag_spalten($beitraege);
		if ($satz['schiessstand_id'] !== null) {
			$stand = (new \KSV\KMM\Infrastructure\Repository\SchiessstandRepository())->find($satz['schiessstand_id']);
			if ($stand === null) {
				throw new \InvalidArgumentException('Schießstand nicht gefunden.');
			}
			if ($satz['ort'] === '') {
				$satz['ort'] = (string) $stand['bezeichnung'] . ((string) $stand['ort'] !== '' ? ', ' . (string) $stand['ort'] : '');
			}
		}
		if ($id > 0) {
			$this->tag($id);
			$this->tage->update($id, $satz);
			Protokoll::admin('wettkampftag.aendern', sprintf('%s %s', $datum, $satz['bezeichnung']), $this->sportjahr_id, null, 'wettkampftag', $id);
			return $id;
		}
		$satz += ['sportjahr_id' => $this->sportjahr_id, 'status' => WettkampftagStatus::ENTWURF, 'created_at' => Clock::now_utc()];
		$id = $this->tage->insert($satz);
		Protokoll::admin('wettkampftag.anlegen', sprintf('%s %s', $datum, $satz['bezeichnung']), $this->sportjahr_id, null, 'wettkampftag', $id);
		return $id;
	}

	public function tag_loeschen(int $id): void {
		$this->schreibrecht();
		if (!Rechte::ist_admin()) {
			throw new \RuntimeException('Wettkampftage löschen können nur Administratoren.');
		}
		$tag = $this->tag($id);
		if ($this->buchungen->count(['wettkampftag_id' => $id]) > 0) {
			throw new \RuntimeException('Der Wettkampftag hat Buchungen und kann nicht gelöscht werden.');
		}
		foreach ($this->durchgaenge->by_wettkampftag($id) as $dg) {
			$this->zulassungen->delete_where(['durchgang_id' => (int) $dg['id']]);
		}
		$this->durchgaenge->delete_where(['wettkampftag_id' => $id]);
		$this->einheiten->delete_where(['wettkampftag_id' => $id]);
		$this->tage->delete($id);
		Protokoll::admin('wettkampftag.loeschen', sprintf('%s %s', (string) $tag['datum'], (string) $tag['bezeichnung']), $this->sportjahr_id, null, 'wettkampftag', $id);
	}

	// ----- Einheiten ---------------------------------------------------------------------------

	/**
	 * @param int[] $disziplin_ids leer = alle Disziplinen
	 */
	public function einheit_speichern(int $id, int $tag_id, string $bezeichnung, int $kapazitaet, array $disziplin_ids = [], int $sortierung = 0): int {
		$this->schreibrecht();
		$this->tag($tag_id);
		$bezeichnung = mb_substr(trim($bezeichnung), 0, 100);
		if ($bezeichnung === '') {
			throw new \InvalidArgumentException('Bitte eine Bezeichnung angeben (z. B. Stand 1, Scheibe A, Rotte 1).');
		}
		if ($kapazitaet < 1 || $kapazitaet > 200) {
			throw new \InvalidArgumentException('Die Kapazität muss zwischen 1 und 200 liegen.');
		}
		$rw = RegelwerkLader::laden($this->sportjahr_id);
		$ids = [];
		foreach ($disziplin_ids as $did) {
			if ($rw->disziplin((int) $did) !== null) {
				$ids[] = (int) $did;
			}
		}
		$satz = ['wettkampftag_id' => $tag_id, 'bezeichnung' => $bezeichnung, 'kapazitaet' => $kapazitaet, 'disziplin_ids' => implode(',', array_unique($ids)), 'sortierung' => $sortierung];
		if ($id > 0) {
			$e = $this->einheiten->find($id);
			if ($e === null || (int) $e['wettkampftag_id'] !== $tag_id) {
				throw new \RuntimeException('Einheit nicht gefunden.');
			}
			$belegt = $this->buchungen->where(['einheit_id' => $id]);
			foreach ($belegt as $b) {
				if ((int) $b['position'] > $kapazitaet) {
					throw new \RuntimeException(sprintf('Position %d ist gebucht; die Kapazität kann nicht darunter gesenkt werden.', (int) $b['position']));
				}
			}
			$this->einheiten->update($id, $satz);
			return $id;
		}
		return $this->einheiten->insert($satz);
	}

	/**
	 * Einheiten des Tages aus den angekreuzten Ständen des Schießstands abgleichen:
	 * angekreuzte Nummern werden angelegt (falls noch nicht vorhanden), abgewählte entfernt
	 * (nur ohne Buchungen). Von Hand angelegte Einheiten bleiben unberührt.
	 *
	 * @param array<int, list<int>> $auswahl standgruppe_id => gewählte Nummern
	 * @return array{angelegt: int, entfernt: int, behalten: int}
	 */
	public function einheiten_aus_schiessstand(int $tag_id, array $auswahl): array {
		$this->schreibrecht();
		$tag = $this->tag($tag_id);
		if ($tag['schiessstand_id'] === null) {
			throw new \RuntimeException('Dem Wettkampftag ist kein Schießstand zugeordnet.');
		}
		$rw = RegelwerkLader::laden($this->sportjahr_id);
		$gruppen = new \KSV\KMM\Infrastructure\Repository\StandgruppeRepository();
		$angelegt = 0;
		$entfernt = 0;
		$behalten = 0;
		$vorhanden = $this->einheiten->by_wettkampftag($tag_id);
		$sortierung = 0;
		foreach ($gruppen->by_schiessstand((int) $tag['schiessstand_id']) as $g) {
			$gid = (int) $g['id'];
			$gewaehlt = array_map('intval', $auswahl[ $gid ] ?? []);
			$disziplin_ids = [];
			foreach (array_filter(array_map('trim', explode(',', (string) $g['disziplin_kennzahlen']))) as $kz) {
				$d = $rw->disziplin_nach_kennzahl($kz);
				if ($d !== null) {
					$disziplin_ids[] = $d->id;
				}
			}
			foreach (\KSV\KMM\Infrastructure\Repository\StandgruppeRepository::nummern($g) as $nr) {
				$sortierung++;
				$existiert = null;
				foreach ($vorhanden as $e) {
					if ($e['standgruppe_id'] !== null && (int) $e['standgruppe_id'] === $gid && (int) $e['nummer'] === $nr) {
						$existiert = $e;
					}
				}
				if (in_array($nr, $gewaehlt, true)) {
					if ($existiert === null) {
						$this->einheiten->insert(['wettkampftag_id' => $tag_id, 'bezeichnung' => \KSV\KMM\Infrastructure\Repository\StandgruppeRepository::bezeichnung($g, $nr), 'kapazitaet' => (int) $g['kapazitaet'], 'disziplin_ids' => implode(',', $disziplin_ids), 'standgruppe_id' => $gid, 'nummer' => $nr, 'sortierung' => $sortierung]);
						$angelegt++;
					} else {
						$behalten++;
					}
				} elseif ($existiert !== null) {
					if ($this->buchungen->count(['einheit_id' => (int) $existiert['id']]) > 0) {
						throw new \RuntimeException(sprintf('%s hat Buchungen und kann nicht abgewählt werden.', (string) $existiert['bezeichnung']));
					}
					$this->einheiten->delete((int) $existiert['id']);
					$entfernt++;
				}
			}
		}
		Protokoll::admin('wettkampftag.einheiten', sprintf('%s %s: %d Einheiten aus Schießstand freigegeben, %d entfernt', (string) $tag['datum'], (string) $tag['bezeichnung'], $angelegt, $entfernt), $this->sportjahr_id, null, 'wettkampftag', $tag_id);
		return ['angelegt' => $angelegt, 'entfernt' => $entfernt, 'behalten' => $behalten];
	}

	public function einheit_loeschen(int $id): void {
		$this->schreibrecht();
		$e = $this->einheiten->find($id);
		if ($e === null) {
			throw new \RuntimeException('Einheit nicht gefunden.');
		}
		$this->tag((int) $e['wettkampftag_id']);
		if ($this->buchungen->count(['einheit_id' => $id]) > 0) {
			throw new \RuntimeException('Die Einheit hat Buchungen und kann nicht gelöscht werden.');
		}
		$this->einheiten->delete($id);
	}

	// ----- Durchgänge --------------------------------------------------------------------------

	/**
	 * @param string $beginn_utc UTC-Datetime
	 * @param string $ende_utc   UTC-Datetime
	 */
	public function durchgang_speichern(int $id, int $tag_id, int $nummer, string $bezeichnung, ?string $beginn_utc, ?string $ende_utc, int $sortierung = 0): int {
		$this->schreibrecht();
		$tag = $this->tag($tag_id);
		if ($beginn_utc === null || $ende_utc === null) {
			throw new \InvalidArgumentException('Bitte Beginn und Ende angeben.');
		}
		if ($ende_utc <= $beginn_utc) {
			throw new \InvalidArgumentException('Das Ende muss nach dem Beginn liegen.');
		}
		if (Clock::format_local($beginn_utc, 'Y-m-d') !== (string) $tag['datum']) {
			$datum = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $tag['datum']);
			throw new \InvalidArgumentException(sprintf('Der Durchgang muss am Wettkampftag (%s) beginnen.', $datum !== false ? $datum->format('d.m.Y') : (string) $tag['datum']));
		}
		if ($id > 0 && !$this->durchgang_zustaendig($id)) {
			throw new \RuntimeException('Keine Berechtigung: Der Durchgang enthält Disziplinen außerhalb Ihrer Zuständigkeit.');
		}
		$satz = ['wettkampftag_id' => $tag_id, 'nummer' => max(0, $nummer), 'bezeichnung' => mb_substr(trim($bezeichnung), 0, 100), 'beginn' => $beginn_utc, 'ende' => $ende_utc, 'sortierung' => $sortierung];
		if ($id > 0) {
			$dg = $this->durchgaenge->find($id);
			if ($dg === null || (int) $dg['wettkampftag_id'] !== $tag_id) {
				throw new \RuntimeException('Durchgang nicht gefunden.');
			}
			$this->durchgaenge->update($id, $satz);
			return $id;
		}
		if ($nummer <= 0) {
			$satz['nummer'] = count($this->durchgaenge->by_wettkampftag($tag_id)) + 1;
		}
		return $this->durchgaenge->insert($satz);
	}

	/**
	 * Legt mehrere gleich lange Durchgänge in einem Schritt an: der erste von Beginn bis
	 * Ende, die weiteren jeweils im Anschluss mit der angegebenen Pause. Nummern zählen ab
	 * $nummer hoch (0 = hinten anhängen). Zulassungen bekommen die neuen Durchgänge noch
	 * keine. Entweder entstehen alle oder keiner.
	 *
	 * @param int $anzahl        Zahl der Durchgänge (1–50)
	 * @param int $pause_minuten Pause zwischen zwei Durchgängen (0–600)
	 * @return list<int> IDs der neuen Durchgänge in zeitlicher Folge
	 */
	public function durchgaenge_anlegen(int $tag_id, int $nummer, string $bezeichnung, ?string $beginn_utc, ?string $ende_utc, int $anzahl = 1, int $pause_minuten = 0): array {
		$this->schreibrecht();
		$this->tag($tag_id);
		if ($anzahl < 1 || $anzahl > 50) {
			throw new \InvalidArgumentException('Bitte 1 bis 50 Durchgänge angeben.');
		}
		if ($pause_minuten < 0 || $pause_minuten > 600) {
			throw new \InvalidArgumentException('Die Pause muss zwischen 0 und 600 Minuten liegen.');
		}
		if ($anzahl === 1) {
			return [$this->durchgang_speichern(0, $tag_id, $nummer, $bezeichnung, $beginn_utc, $ende_utc)];
		}
		$beginn = $beginn_utc !== null ? strtotime($beginn_utc . ' UTC') : false;
		$ende = $ende_utc !== null ? strtotime($ende_utc . ' UTC') : false;
		if ($beginn === false || $ende === false) {
			throw new \InvalidArgumentException('Bitte Beginn und Ende angeben.');
		}
		if ($ende <= $beginn) {
			throw new \InvalidArgumentException('Das Ende muss nach dem Beginn liegen.');
		}
		$dauer = $ende - $beginn;
		if ($nummer <= 0) {
			$nummer = count($this->durchgaenge->by_wettkampftag($tag_id)) + 1;
		}
		$neu = [];
		$this->durchgaenge->transaktion(function () use (&$neu, $tag_id, $nummer, $bezeichnung, $beginn, $dauer, $anzahl, $pause_minuten): void {
			$start = $beginn;
			for ($i = 0; $i < $anzahl; $i++) {
				try {
					$neu[] = $this->durchgang_speichern(0, $tag_id, $nummer + $i, $bezeichnung, gmdate(Clock::DB_FORMAT, $start), gmdate(Clock::DB_FORMAT, $start + $dauer));
				} catch (\InvalidArgumentException $e) {
					if ($i === 0) {
						throw $e;
					}
					// Ab dem zweiten kann nur noch der Tag nicht passen: Die Folge läuft über Mitternacht.
					throw new \InvalidArgumentException(sprintf('Durchgang %d von %d würde erst nach dem Wettkampftag beginnen. Es wurde nichts angelegt – bitte Anzahl, Dauer oder Pause verringern.', $i + 1, $anzahl), 0, $e);
				}
				$start += $dauer + $pause_minuten * 60;
			}
		});
		Protokoll::admin('durchgang.serie', sprintf('%d Durchgänge angelegt (je %d Minuten, %d Minuten Pause)', $anzahl, intdiv($dauer, 60), $pause_minuten), $this->sportjahr_id, null, 'wettkampftag', $tag_id);
		return $neu;
	}

	/**
	 * Durchgang duplizieren: gleiche Dauer, gleiche Bezeichnung und gleiche Zulassungen,
	 * zeitlich im Anschluss (mit optionaler Pause). Praktisch für Wettkampftage mit vielen
	 * gleichartigen Durchgängen.
	 *
	 * @param int $anzahl         Zahl der Kopien (1–50)
	 * @param int $pause_minuten  Pause zwischen den Durchgängen
	 * @return list<int> IDs der neuen Durchgänge
	 */
	public function durchgang_duplizieren(int $id, int $anzahl = 1, int $pause_minuten = 0): array {
		$this->schreibrecht();
		$dg = $this->durchgaenge->find($id);
		if ($dg === null) {
			throw new \RuntimeException('Durchgang nicht gefunden.');
		}
		$tag_id = (int) $dg['wettkampftag_id'];
		$this->tag($tag_id);
		if (!$this->durchgang_zustaendig($id)) {
			throw new \RuntimeException('Keine Berechtigung: Der Durchgang enthält Disziplinen außerhalb Ihrer Zuständigkeit.');
		}
		$anzahl = max(1, min(50, $anzahl));
		$pause_minuten = max(0, min(600, $pause_minuten));
		$beginn = strtotime((string) $dg['beginn'] . ' UTC');
		$ende = strtotime((string) $dg['ende'] . ' UTC');
		if ($beginn === false || $ende === false || $ende <= $beginn) {
			throw new \RuntimeException('Der Durchgang hat keine gültige Zeit.');
		}
		$dauer = $ende - $beginn;
		$zulassungen = $this->zulassungen->by_durchgang($id);
		$nummer = 0;
		$letztes_ende = $ende;
		foreach ($this->durchgaenge->by_wettkampftag($tag_id) as $vorhanden) {
			$nummer = max($nummer, (int) $vorhanden['nummer']);
			$vorhanden_ende = strtotime((string) $vorhanden['ende'] . ' UTC');
			if ($vorhanden_ende !== false) {
				$letztes_ende = max($letztes_ende, $vorhanden_ende);
			}
		}
		$neu = [];
		$start = $letztes_ende;
		for ($i = 1; $i <= $anzahl; $i++) {
			$start += $pause_minuten * 60;
			$neu_id = $this->durchgang_speichern(
				0,
				$tag_id,
				++$nummer,
				(string) $dg['bezeichnung'],
				gmdate(Clock::DB_FORMAT, $start),
				gmdate(Clock::DB_FORMAT, $start + $dauer),
				(int) $dg['sortierung']
			);
			foreach ($zulassungen as $z) {
				$this->zulassung_hinzufuegen($neu_id, (int) $z['disziplin_id'], $z['startklasse_id'] !== null ? (int) $z['startklasse_id'] : null);
			}
			$neu[] = $neu_id;
			$start += $dauer;
		}
		Protokoll::admin('durchgang.duplizieren', sprintf('Durchgang %d %s-fach kopiert (%d Zulassungen je Kopie)', (int) $dg['nummer'], $anzahl, count($zulassungen)), $this->sportjahr_id, null, 'wettkampftag', $tag_id);
		return $neu;
	}

	public function durchgang_loeschen(int $id): void {
		$this->schreibrecht();
		$dg = $this->durchgaenge->find($id);
		if ($dg === null) {
			throw new \RuntimeException('Durchgang nicht gefunden.');
		}
		$this->tag((int) $dg['wettkampftag_id']);
		if (!$this->durchgang_zustaendig($id)) {
			throw new \RuntimeException('Keine Berechtigung: Der Durchgang enthält Disziplinen außerhalb Ihrer Zuständigkeit.');
		}
		if ($this->buchungen->count(['durchgang_id' => $id]) > 0) {
			throw new \RuntimeException('Der Durchgang hat Buchungen und kann nicht gelöscht werden.');
		}
		$this->zulassungen->delete_where(['durchgang_id' => $id]);
		$this->durchgaenge->delete($id);
	}

	/**
	 * Startklassen einer Disziplin (Klassen mit eigener Wertung laut Regeltabelle).
	 *
	 * @return list<Klasse>
	 */
	public function startklassen(Disziplin $d): array {
		$rw = RegelwerkLader::laden($this->sportjahr_id);
		$out = [];
		foreach ($rw->regeln_der_disziplin($d->id) as $klasse_id => $regel) {
			if ($regel->einzel_modus === RegelModus::EIGEN || ($d->ist_mixteam() && $regel->mannschaft_modus === RegelModus::EIGEN)) {
				$k = $rw->klasse((int) $klasse_id);
				if ($k !== null) {
					$out[] = $k;
				}
			}
		}
		usort($out, static fn(Klasse $a, Klasse $b): int => [$a->gruppe, $a->nummer, $a->geschlecht] <=> [$b->gruppe, $b->nummer, $b->geschlecht]);
		return $out;
	}

	/** Zulassung hinzufügen (startklasse_id null = alle Startklassen der Disziplin). */
	public function zulassung_hinzufuegen(int $durchgang_id, int $disziplin_id, ?int $startklasse_id): void {
		$this->schreibrecht();
		$dg = $this->durchgaenge->find($durchgang_id);
		if ($dg === null) {
			throw new \RuntimeException('Durchgang nicht gefunden.');
		}
		$this->tag((int) $dg['wettkampftag_id']);
		$rw = RegelwerkLader::laden($this->sportjahr_id);
		$d = $rw->disziplin($disziplin_id);
		if ($d === null) {
			throw new \InvalidArgumentException('Disziplin nicht gefunden.');
		}
		if (!Rechte::zustaendig($d) || !$this->durchgang_zustaendig($durchgang_id)) {
			throw new \RuntimeException('Keine Berechtigung: Die Disziplin liegt außerhalb Ihrer Zuständigkeit.');
		}
		if ($startklasse_id !== null) {
			$erlaubt = array_map(static fn(Klasse $k): int => $k->id, $this->startklassen($d));
			if (!in_array($startklasse_id, $erlaubt, true)) {
				throw new \InvalidArgumentException('Die Klasse ist in dieser Disziplin keine Startklasse.');
			}
		}
		foreach ($this->zulassungen->by_durchgang($durchgang_id) as $z) {
			if ((int) $z['disziplin_id'] === $disziplin_id && ($z['startklasse_id'] === null ? null : (int) $z['startklasse_id']) === $startklasse_id) {
				return; // schon vorhanden
			}
		}
		$this->zulassungen->insert(['durchgang_id' => $durchgang_id, 'disziplin_id' => $disziplin_id, 'startklasse_id' => $startklasse_id]);
	}

	/**
	 * Legt in einem Schritt fest, welche Startklassen einer Disziplin im Durchgang buchen
	 * dürfen. Leere Liste = alle Startklassen. Danach stehen für die Disziplin genau diese
	 * Zulassungen: „alle“ und einzelne Klassen nie nebeneinander, nicht mehr gewählte
	 * Klassen entfallen. Bestehende Buchungen bleiben unberührt.
	 *
	 * Mit $weitere_durchgang_ids gilt dieselbe Auswahl zugleich für weitere Durchgänge
	 * desselben Wettkampftags. Geprüft wird alles vorab, geschrieben in einer Transaktion:
	 * entweder alle Durchgänge oder keiner.
	 *
	 * @param list<int> $startklasse_ids
	 * @param list<int> $weitere_durchgang_ids
	 * @return array{neu: int, entfernt: int, behalten: int, durchgaenge: int}
	 */
	public function zulassungen_setzen(int $durchgang_id, int $disziplin_id, array $startklasse_ids, array $weitere_durchgang_ids = []): array {
		$this->schreibrecht();
		$dg = $this->durchgaenge->find($durchgang_id);
		if ($dg === null) {
			throw new \RuntimeException('Durchgang nicht gefunden.');
		}
		$tag_id = (int) $dg['wettkampftag_id'];
		$this->tag($tag_id);
		$d = RegelwerkLader::laden($this->sportjahr_id)->disziplin($disziplin_id);
		if ($d === null) {
			throw new \InvalidArgumentException('Disziplin nicht gefunden.');
		}
		if (!Rechte::zustaendig($d)) {
			throw new \RuntimeException('Keine Berechtigung: Die Disziplin liegt außerhalb Ihrer Zuständigkeit.');
		}
		$startklasse_ids = array_values(array_unique(array_map('intval', $startklasse_ids)));
		$erlaubt = array_map(static fn(Klasse $k): int => $k->id, $this->startklassen($d));
		foreach ($startklasse_ids as $id) {
			if (!in_array($id, $erlaubt, true)) {
				throw new \InvalidArgumentException('Die Klasse ist in dieser Disziplin keine Startklasse.');
			}
		}
		// Wer alle Startklassen einzeln ankreuzt, meint „alle“ – auch für Klassen, die später dazukommen.
		$soll = $startklasse_ids === [] || count($startklasse_ids) === count($erlaubt) ? [null] : $startklasse_ids;

		$ids = array_values(array_unique(array_merge([$durchgang_id], array_map('intval', $weitere_durchgang_ids))));
		$weg = [];
		$neu = [];
		$behalten = 0;
		foreach ($ids as $id) {
			if ($id !== $durchgang_id) {
				$weiterer = $this->durchgaenge->find($id);
				if ($weiterer === null || (int) $weiterer['wettkampftag_id'] !== $tag_id) {
					throw new \InvalidArgumentException('Ein gewählter Durchgang gehört nicht zu diesem Wettkampftag.');
				}
			}
			if (!$this->durchgang_zustaendig($id)) {
				throw new \RuntimeException('Keine Berechtigung: Ein Durchgang enthält Disziplinen außerhalb Ihrer Zuständigkeit.');
			}
			$vorhanden = [];
			foreach ($this->zulassungen->by_durchgang($id) as $z) {
				if ((int) $z['disziplin_id'] === $disziplin_id) {
					$vorhanden[ (int) $z['id'] ] = $z['startklasse_id'] === null ? null : (int) $z['startklasse_id'];
				}
			}
			foreach ($vorhanden as $zid => $k) {
				if (in_array($k, $soll, true)) {
					$behalten++;
				} else {
					$weg[] = $zid;
				}
			}
			foreach ($soll as $k) {
				if (!in_array($k, $vorhanden, true)) {
					$neu[] = ['durchgang_id' => $id, 'disziplin_id' => $disziplin_id, 'startklasse_id' => $k];
				}
			}
		}
		$this->zulassungen->transaktion(function () use ($weg, $neu): void {
			foreach ($weg as $id) {
				$this->zulassungen->delete($id);
			}
			foreach ($neu as $satz) {
				$this->zulassungen->insert($satz);
			}
		});
		return ['neu' => count($neu), 'entfernt' => count($weg), 'behalten' => $behalten, 'durchgaenge' => count($ids)];
	}

	/**
	 * Nimmt eine Disziplin ganz aus einem Durchgang heraus (alle ihre Startklassen).
	 * Bestehende Buchungen bleiben unberührt.
	 *
	 * @return int Zahl der entfernten Zulassungen
	 */
	public function zulassungen_entfernen(int $durchgang_id, int $disziplin_id): int {
		$this->schreibrecht();
		$dg = $this->durchgaenge->find($durchgang_id);
		if ($dg === null) {
			throw new \RuntimeException('Durchgang nicht gefunden.');
		}
		$this->tag((int) $dg['wettkampftag_id']);
		$d = RegelwerkLader::laden($this->sportjahr_id)->disziplin($disziplin_id);
		if ($d !== null && !Rechte::zustaendig($d)) {
			throw new \RuntimeException('Keine Berechtigung: Die Disziplin liegt außerhalb Ihrer Zuständigkeit.');
		}
		$ids = [];
		foreach ($this->zulassungen->by_durchgang($durchgang_id) as $z) {
			if ((int) $z['disziplin_id'] === $disziplin_id) {
				$ids[] = (int) $z['id'];
			}
		}
		$this->zulassungen->transaktion(function () use ($ids): void {
			foreach ($ids as $id) {
				$this->zulassungen->delete($id);
			}
		});
		return count($ids);
	}

	/**
	 * Fasst Zulassungen je Disziplin zusammen, in der Reihenfolge ihres ersten Auftretens:
	 * „2.10 10m Luftpistole (Schüler m, Jugend m)“. Ohne Klassenangabe sind alle Startklassen
	 * zugelassen; das steht nur dabei, wenn $alle_nennen gesetzt ist.
	 *
	 * @param list<array{disziplin: string, startklasse: ?string}> $zulassungen startklasse null = alle
	 * @return list<string>
	 */
	public static function zulassungen_lesbar(array $zulassungen, bool $alle_nennen = false): array {
		$je_disziplin = [];
		foreach ($zulassungen as $z) {
			$je_disziplin[ $z['disziplin'] ] ??= ['alle' => false, 'klassen' => []];
			if ($z['startklasse'] === null) {
				$je_disziplin[ $z['disziplin'] ]['alle'] = true;
			} else {
				$je_disziplin[ $z['disziplin'] ]['klassen'][] = $z['startklasse'];
			}
		}
		$out = [];
		foreach ($je_disziplin as $disziplin => $e) {
			if ($e['alle']) {
				$out[] = $disziplin . ($alle_nennen ? ' (alle Startklassen)' : '');
			} else {
				$out[] = $disziplin . ' (' . implode(', ', $e['klassen']) . ')';
			}
		}
		return $out;
	}

	public function zulassung_entfernen(int $zulassung_id): void {
		$this->schreibrecht();
		$z = $this->zulassungen->find($zulassung_id);
		if ($z === null) {
			throw new \RuntimeException('Zulassung nicht gefunden.');
		}
		$d = RegelwerkLader::laden($this->sportjahr_id)->disziplin((int) $z['disziplin_id']);
		if ($d !== null && !Rechte::zustaendig($d)) {
			throw new \RuntimeException('Keine Berechtigung: Die Disziplin liegt außerhalb Ihrer Zuständigkeit.');
		}
		$this->zulassungen->delete($zulassung_id);
	}

	// ----- Auswertung ---------------------------------------------------------------------------

	/**
	 * Passt eine Einzelmeldung zu einer Zulassung?
	 *
	 * @param array<string, mixed> $em Einzelmeldung (Zeile)
	 * @param array<string, mixed> $z  Zulassung
	 */
	public static function passt(array $em, array $z): bool {
		if ((int) $em['disziplin_id'] !== (int) $z['disziplin_id']) {
			return false;
		}
		if ($z['startklasse_id'] === null) {
			return true;
		}
		$sk = $em['startklasse_id'] !== null ? (int) $em['startklasse_id'] : ($em['mannschaft_klasse_id'] !== null ? (int) $em['mannschaft_klasse_id'] : null);
		return $sk === (int) $z['startklasse_id'];
	}

	/**
	 * Buchbare Einzelmeldungen des Sportjahres (Startrecht, kein Konflikt, nicht abgemeldet,
	 * nicht „nicht startberechtigt“, Vereinsmeldung eingereicht, kein Testverein).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function buchbare_meldungen(): array {
		$meldungen = (new MeldungRepository())->by_sportjahr($this->sportjahr_id);
		$test = (new VereinRepository())->test_ids();
		$out = [];
		foreach ((new EinzelmeldungRepository())->by_sportjahr($this->sportjahr_id) as $em) {
			if (isset($test[ (int) $em['verein_id'] ])) {
				continue;
			}
			$m = $meldungen[ (int) $em['verein_id'] ] ?? null;
			if ($m === null || (string) $m['status'] === MeldungRepository::STATUS_ENTWURF || (string) $m['status'] === MeldungRepository::STATUS_OFFEN) {
				continue;
			}
			if (!$em['startrecht'] || $em['konflikt'] || $em['abgemeldet_am'] !== null || (string) $em['verarbeitungsstatus'] === Verarbeitungsstatus::NICHT_STARTBERECHTIGT) {
				continue;
			}
			$out[] = $em;
		}
		return $out;
	}

	/**
	 * Struktur eines Wettkampftags mit Kapazität und Bedarf je Durchgang.
	 *
	 * @return array<string, mixed>
	 */
	public function uebersicht(int $tag_id): array {
		$tag = $this->tag($tag_id);
		$rw = RegelwerkLader::laden($this->sportjahr_id);
		$einheiten = $this->einheiten->by_wettkampftag($tag_id);
		$buchbar = $this->buchbare_meldungen();
		// Buchungen von Testvereinen zählen nicht, halten ihren Platz aber besetzt.
		$test = (new VereinRepository())->test_ids();
		$test_buchungen = 0;
		$buchungen = [];
		foreach ($this->buchungen->where(['wettkampftag_id' => $tag_id]) as $b) {
			if (isset($test[ (int) $b['verein_id'] ])) {
				$test_buchungen++;
				continue;
			}
			$buchungen[ (int) $b['durchgang_id'] ][] = $b;
		}
		$durchgaenge = [];
		$gesamt_plaetze = 0;
		foreach ($this->durchgaenge->by_wettkampftag($tag_id) as $dg) {
			$zul = [];
			$disziplin_ids = [];
			foreach ($this->zulassungen->by_durchgang((int) $dg['id']) as $z) {
				$d = $rw->disziplin((int) $z['disziplin_id']);
				$k = $z['startklasse_id'] !== null ? $rw->klasse((int) $z['startklasse_id']) : null;
				$zul[] = ['id' => (int) $z['id'], 'disziplin_id' => (int) $z['disziplin_id'], 'startklasse_id' => $z['startklasse_id'] !== null ? (int) $z['startklasse_id'] : null, 'disziplin' => $d !== null ? $d->kennzahl . ' ' . $d->bezeichnung : '#' . (int) $z['disziplin_id'], 'startklasse' => $k?->bezeichnung ?? 'alle Startklassen', 'zustaendig' => $d !== null && Rechte::zustaendig($d), 'roh' => $z];
				$disziplin_ids[ (int) $z['disziplin_id'] ] = true;
			}
			$plaetze = 0;
			foreach ($einheiten as $e) {
				$erlaubt = EinheitRepository::disziplin_ids($e);
				if ($erlaubt === [] || array_intersect($erlaubt, array_keys($disziplin_ids)) !== []) {
					$plaetze += (int) $e['kapazitaet'];
				}
			}
			$bedarf = 0;
			foreach ($buchbar as $em) {
				foreach ($zul as $z) {
					if (self::passt($em, $z['roh'])) {
						$bedarf++;
						break;
					}
				}
			}
			$gesamt_plaetze += $plaetze;
			$durchgaenge[] = [
				'id'          => (int) $dg['id'],
				'nummer'      => (int) $dg['nummer'],
				'bezeichnung' => (string) $dg['bezeichnung'],
				'beginn'      => (string) $dg['beginn'],
				'ende'        => (string) $dg['ende'],
				'zeit'        => Clock::format_local((string) $dg['beginn'], 'H:i') . '–' . Clock::format_local((string) $dg['ende'], 'H:i'),
				'zulassungen' => $zul,
				'plaetze'     => $plaetze,
				'bedarf'      => $bedarf,
				'gebucht'     => count($buchungen[ (int) $dg['id'] ] ?? []),
				'zustaendig'  => $this->durchgang_zustaendig((int) $dg['id']),
			];
		}
		return ['tag' => $tag, 'einheiten' => $einheiten, 'durchgaenge' => $durchgaenge, 'plaetze' => $gesamt_plaetze, 'buchungen' => array_sum(array_map('count', $buchungen)), 'test_buchungen' => $test_buchungen];
	}

	// ----- Freigabe (Konzept 12.4) ------------------------------------------------------------------

	public static function register(): void {
		add_action('kmm_hourly_tasks', [self::class, 'cron_erinnerung']);
	}

	/**
	 * Wettkampftag freigeben: Buchung öffnet sich, alle Vereine mit passenden Startern
	 * erhalten eine Mail mit ihrem Link. Mit $push geht zusätzlich das App-Ereignis
	 * „Startplätze buchbar“ an den KSV App Connector (API-Vertrag 3.3).
	 *
	 * @return array{gesendet: int, vereine: int, fehler: string[], push: bool}
	 */
	public function freigeben(int $tag_id, bool $push = true): array {
		$this->schreibrecht();
		$tag = $this->tag($tag_id);
		if ((string) $tag['status'] !== WettkampftagStatus::ENTWURF) {
			throw new \RuntimeException('Der Wettkampftag ist bereits freigegeben.');
		}
		$u = $this->uebersicht($tag_id);
		if ($u['einheiten'] === [] || $u['durchgaenge'] === []) {
			throw new \RuntimeException('Vor der Freigabe braucht der Wettkampftag mindestens eine Einheit und einen Durchgang.');
		}
		foreach ($u['durchgaenge'] as $dg) {
			if (!$dg['zustaendig']) {
				throw new \RuntimeException('Keine Berechtigung: Der Wettkampftag enthält Durchgänge außerhalb Ihrer Zuständigkeit.');
			}
			if ($dg['zulassungen'] === []) {
				throw new \RuntimeException(sprintf('Durchgang %d hat keine Zulassung.', $dg['nummer']));
			}
		}
		$jetzt = Clock::now_utc();
		$erinnerung = null;
		$tage = (int) Settings::get('buchung_erinnerung_tage');
		if ($tag['buchungsfrist'] !== null && $tage > 0) {
			$erinnerung = gmdate(Clock::DB_FORMAT, (int) strtotime((string) $tag['buchungsfrist'] . ' UTC') - $tage * 86400);
		}
		$this->tage->update($tag_id, ['status' => WettkampftagStatus::FREIGEGEBEN, 'freigegeben_am' => $jetzt, 'erinnerung_am' => $erinnerung, 'erinnerung_gesendet_am' => null]);
		$tag = $this->tag($tag_id);
		$r = $this->mail_an_vereine($tag, 'freigabe', false);
		$r['push'] = KmApp::startplaetze($tag_id, $push);
		Protokoll::admin('wettkampftag.freigeben', sprintf('%s %s freigegeben, Mail an %d Vereine%s', (string) $tag['datum'], (string) $tag['bezeichnung'], $r['gesendet'], $r['fehler'] !== [] ? ', ' . count($r['fehler']) . ' Fehler' : ''), $this->sportjahr_id, null, 'wettkampftag', $tag_id, ['fehler' => $r['fehler']]);
		return $r;
	}

	/** Freigabe zurücknehmen (nur ohne Buchungen). */
	public function freigabe_zuruecknehmen(int $tag_id): void {
		$this->schreibrecht();
		$tag = $this->tag($tag_id);
		if ((string) $tag['status'] !== WettkampftagStatus::FREIGEGEBEN) {
			throw new \RuntimeException('Der Wettkampftag ist nicht im Status „freigegeben“.');
		}
		if ($this->buchungen->count(['wettkampftag_id' => $tag_id]) > 0) {
			throw new \RuntimeException('Es gibt schon Buchungen; die Freigabe kann nicht zurückgenommen werden.');
		}
		$this->tage->update($tag_id, ['status' => WettkampftagStatus::ENTWURF, 'freigegeben_am' => null, 'erinnerung_am' => null]);
		Protokoll::admin('wettkampftag.freigabe_zurueck', sprintf('%s %s zurück in Entwurf', (string) $tag['datum'], (string) $tag['bezeichnung']), $this->sportjahr_id, null, 'wettkampftag', $tag_id);
	}

	// ----- Veröffentlichung (Konzept 12.6) ------------------------------------------------------

	/**
	 * Startplan veröffentlichen: Vereine können nicht mehr selbst buchen, der Shortcode
	 * zeigt den Plan öffentlich. Spätere Änderungen des KSV sind sofort sichtbar. Mit $push
	 * geht zusätzlich das App-Ereignis „Startplan veröffentlicht“ an den KSV App Connector.
	 *
	 * @return array{gesendet: int, vereine: int, fehler: string[], push: bool}
	 */
	public function veroeffentlichen(int $tag_id, bool $benachrichtigen = true, bool $push = true): array {
		$this->schreibrecht();
		$tag = $this->tag($tag_id);
		if ((string) $tag['status'] === WettkampftagStatus::ENTWURF) {
			throw new \RuntimeException('Der Wettkampftag ist noch im Entwurf. Erst freigeben, dann veröffentlichen.');
		}
		if ((string) $tag['status'] === WettkampftagStatus::VEROEFFENTLICHT) {
			throw new \RuntimeException('Der Startplan ist bereits veröffentlicht.');
		}
		$u = $this->uebersicht($tag_id);
		foreach ($u['durchgaenge'] as $dg) {
			if (!$dg['zustaendig']) {
				throw new \RuntimeException('Keine Berechtigung: Der Wettkampftag enthält Durchgänge außerhalb Ihrer Zuständigkeit.');
			}
		}
		if ($u['buchungen'] === 0) {
			throw new \RuntimeException('Es gibt noch keine Buchung; ein leerer Startplan wird nicht veröffentlicht.');
		}
		$this->tage->update($tag_id, ['status' => WettkampftagStatus::VEROEFFENTLICHT, 'veroeffentlicht_am' => Clock::now_utc()]);
		$tag = $this->tag($tag_id);
		$r = ['gesendet' => 0, 'vereine' => 0, 'fehler' => []];
		if ($benachrichtigen) {
			$r = $this->mail_an_vereine($tag, 'startplan', false);
		}
		$r['push'] = KmApp::startplan($tag_id, $push);
		Protokoll::admin('wettkampftag.veroeffentlichen', sprintf('%s %s veröffentlicht%s', (string) $tag['datum'], (string) $tag['bezeichnung'], $benachrichtigen ? sprintf(', Mail an %d Vereine', $r['gesendet']) : ''), $this->sportjahr_id, null, 'wettkampftag', $tag_id, ['fehler' => $r['fehler']]);
		return $r;
	}

	/** Veröffentlichung zurücknehmen: der Plan verschwindet wieder aus der Öffentlichkeit. */
	public function veroeffentlichung_zuruecknehmen(int $tag_id): void {
		$this->schreibrecht();
		$tag = $this->tag($tag_id);
		if ((string) $tag['status'] !== WettkampftagStatus::VEROEFFENTLICHT) {
			throw new \RuntimeException('Der Startplan ist nicht veröffentlicht.');
		}
		$this->tage->update($tag_id, ['status' => WettkampftagStatus::FREIGEGEBEN, 'veroeffentlicht_am' => null]);
		Protokoll::admin('wettkampftag.veroeffentlichung_zurueck', sprintf('%s %s: Veröffentlichung zurückgenommen', (string) $tag['datum'], (string) $tag['bezeichnung']), $this->sportjahr_id, null, 'wettkampftag', $tag_id);
	}

	/**
	 * Mail an alle Vereine mit passenden Startern (Freigabe) bzw. mit Startern ohne Platz
	 * (Erinnerung vor der Buchungsfrist).
	 *
	 * @param array<string, mixed> $tag
	 * @return array{gesendet: int, vereine: int, fehler: string[]}
	 */
	private function mail_an_vereine(array $tag, string $template, bool $nur_ohne_platz): array {
		$adressen = new \KSV\KMM\Infrastructure\Repository\VereinEmailRepository();
		$meldungen = new MeldungRepository();
		$gesendet = 0;
		$fehler = [];
		$betroffene = BuchungService::betroffene_vereine($this->sportjahr_id, (int) $tag['id']);
		foreach ($betroffene as $b) {
			if ($nur_ohne_platz && $b['ohne_platz'] === 0) {
				continue;
			}
			$vid = (int) $b['verein']['id'];
			$empfaenger = $adressen->adressen($vid);
			$m = $meldungen->by_verein($vid, $this->sportjahr_id);
			if ($m !== null && is_email((string) $m['ansprechpartner_email'])) {
				array_unshift($empfaenger, (string) $m['ansprechpartner_email']);
			}
			$empfaenger = array_values(array_unique($empfaenger));
			if ($empfaenger === []) {
				$fehler[] = (string) $b['verein']['name'] . ': keine E-Mail-Adresse';
				continue;
			}
			try {
				$link = Zugang::link_erzeugen($vid, $this->sportjahr_id, $template, false);
			} catch (\RuntimeException $e) {
				$fehler[] = (string) $b['verein']['name'] . ': ' . $e->getMessage();
				continue;
			}
			$datum = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $tag['datum']);
			$ok = Mailer::senden(
				$empfaenger,
				match ($template) {
					'freigabe'  => sprintf('Startplätze buchen: %s am %s', (string) $tag['bezeichnung'], $datum !== false ? $datum->format('d.m.Y') : (string) $tag['datum']),
					'startplan' => sprintf('Startplan veröffentlicht: %s am %s', (string) $tag['bezeichnung'], $datum !== false ? $datum->format('d.m.Y') : (string) $tag['datum']),
					default     => sprintf('Erinnerung: Startplätze für %s bis %s buchen', (string) $tag['bezeichnung'], Clock::format_local((string) $tag['buchungsfrist'], 'd.m.Y H:i')),
				},
				$template,
				[
					'verein'     => $b['verein'],
					'tag'        => $tag,
					'datum'      => $datum !== false ? $datum->format('d.m.Y') : (string) $tag['datum'],
					'frist'      => $tag['buchungsfrist'] !== null ? Clock::format_local((string) $tag['buchungsfrist'], 'd.m.Y H:i') : '',
					'meldungen'  => $b['meldungen'],
					'ohne_platz' => $b['ohne_platz'],
					'url'        => $link['url'],
					'anfordern'  => Router::url('link-anfordern'),
				],
				match ($template) {
					'freigabe'  => Mailer::TYP_FREIGABE,
					'startplan' => Mailer::TYP_STARTPLAN,
					default     => Mailer::TYP_BUCHUNG_ERINNERUNG,
				},
				$this->sportjahr_id,
				$vid
			);
			if ($ok) {
				$gesendet++;
			} else {
				$fehler[] = (string) $b['verein']['name'] . ': Mailversand fehlgeschlagen';
			}
		}
		return ['gesendet' => $gesendet, 'vereine' => count($betroffene), 'fehler' => $fehler];
	}

	/** Cron: Erinnerung an Vereine mit Startern ohne Platz, einige Tage vor der Buchungsfrist. */
	public static function cron_erinnerung(): void {
		$jetzt = Clock::now_utc();
		$tage = new WettkampftagRepository();
		foreach ($tage->where(['status' => WettkampftagStatus::FREIGEGEBEN]) as $tag) {
			if ($tag['erinnerung_am'] === null || $tag['erinnerung_gesendet_am'] !== null || (string) $tag['erinnerung_am'] > $jetzt) {
				continue;
			}
			if ($tag['buchungsfrist'] !== null && (string) $tag['buchungsfrist'] <= $jetzt) {
				continue;
			}
			$tage->update((int) $tag['id'], ['erinnerung_gesendet_am' => $jetzt]); // zuerst vermerken: kein Doppelversand
			$service = new self((int) $tag['sportjahr_id']);
			$r = $service->mail_an_vereine($tag, 'buchung-erinnerung', true);
			Protokoll::system('wettkampftag.erinnerung', sprintf('%s %s: Erinnerung an %d Vereine mit Startern ohne Platz%s', (string) $tag['datum'], (string) $tag['bezeichnung'], $r['gesendet'], $r['fehler'] !== [] ? ', ' . count($r['fehler']) . ' Fehler' : ''), (int) $tag['sportjahr_id'], null, 'wettkampftag', (int) $tag['id'], ['fehler' => $r['fehler']]);
		}
	}
}
