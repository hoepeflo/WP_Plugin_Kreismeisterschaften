<?php
/**
 * Stellt die neutralen Meldezeilen eines Sportjahres bereit und protokolliert Exporte.
 * Kennt kein Zielformat; das übernimmt der Exporter.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Application;

use KSV\KMM\Domain\Export\ExporterInterface;
use KSV\KMM\Domain\Export\Meldezeile;
use KSV\KMM\Domain\MixteamKennzahlModus;
use KSV\KMM\Infrastructure\Export\David21Exporter;
use KSV\KMM\Infrastructure\RegelwerkLader;
use KSV\KMM\Infrastructure\Repository\EinzelmeldungRepository;
use KSV\KMM\Infrastructure\Repository\ExportRepository;
use KSV\KMM\Infrastructure\Repository\MannschaftRepository;
use KSV\KMM\Infrastructure\Repository\MeldungRepository;
use KSV\KMM\Infrastructure\Repository\SchuetzeRepository;
use KSV\KMM\Infrastructure\Repository\SportjahrRepository;
use KSV\KMM\Infrastructure\Repository\VereinRepository;
use KSV\KMM\Support\Clock;
use KSV\KMM\Support\Settings;

final class ExportService {

	public const TYP_DAVID = 'david_csv';
	public const TYP_PDF   = 'pdf_liste';
	/** Export nur eines Vereins (z. B. nach Nachmeldung); zählt nicht als Gesamtexport. */
	public const TYP_DAVID_VEREIN = 'david_verein';
	/** Export nur noch nicht verarbeiteter Meldungen (Nachtrag); zählt nicht als Gesamtexport. */
	public const TYP_DAVID_NACHTRAG = 'david_nachtrag';

	public const FORMAT_TXT = 'txt';
	public const FORMAT_CSV = 'csv';

	public const AUFTEILUNG_GESAMT = 'gesamt';
	public const AUFTEILUNG_ZIP    = 'zip';
	public const AUFTEILUNG_VEREIN = 'verein';

	/**
	 * @param int|null $disziplin_id     nur diese Disziplin (null = alle)
	 * @param string|null $gruppe        nur diese Wettbewerbsgruppe (Code)
	 * @param bool $nur_eingereicht      Entwürfe ausschließen
	 * @param bool $ohne_bogen           Bogen-Disziplinen ausschließen (DAVID)
	 * @param bool $nur_unverarbeitet    nur Meldungen mit Verarbeitungsstatus „ungeprüft“
	 * @param list<int> $disziplin_ids   nur diese Disziplinen (leer = keine Einschränkung)
	 * @return list<Meldezeile>
	 */
	public function zeilen(int $sportjahr_id, ?int $disziplin_id = null, ?string $gruppe = null, bool $nur_eingereicht = true, bool $ohne_bogen = false, bool $nur_unverarbeitet = false, array $disziplin_ids = []): array {
		$rw = RegelwerkLader::laden($sportjahr_id);
		$vereine = [];
		foreach ((new VereinRepository())->all() as $v) {
			$vereine[ (int) $v['id'] ] = $v;
		}
		$meldungen = (new MeldungRepository())->by_sportjahr($sportjahr_id);
		$schuetzen = [];
		foreach ((new SchuetzeRepository())->where([]) as $s) {
			$schuetzen[ (int) $s['id'] ] = $s;
		}
		$mannschaften = [];
		foreach ((new MannschaftRepository())->where(['sportjahr_id' => $sportjahr_id]) as $m) {
			$mannschaften[ (int) $m['id'] ] = $m;
		}
		$zeilen = [];
		foreach ((new EinzelmeldungRepository())->by_sportjahr($sportjahr_id) as $em) {
			if (!$em['startrecht'] || $em['konflikt'] || $em['schuetze_id'] === null || $em['abgemeldet_am'] !== null || (string) $em['verarbeitungsstatus'] === \KSV\KMM\Domain\Verarbeitungsstatus::NICHT_STARTBERECHTIGT) {
				continue;
			}
			if ($nur_unverarbeitet && (string) $em['verarbeitungsstatus'] !== \KSV\KMM\Domain\Verarbeitungsstatus::UNGEPRUEFT) {
				continue;
			}
			$meldung = $meldungen[ (int) $em['verein_id'] ] ?? null;
			$status = $meldung !== null ? (string) $meldung['status'] : MeldungRepository::STATUS_OFFEN;
			if ($nur_eingereicht && $status !== MeldungRepository::STATUS_EINGEREICHT) {
				continue;
			}
			$d = $rw->disziplin((int) $em['disziplin_id']);
			$s = $schuetzen[ (int) $em['schuetze_id'] ] ?? null;
			$v = $vereine[ (int) $em['verein_id'] ] ?? null;
			if ($d === null || $s === null || $v === null) {
				continue;
			}
			if ($disziplin_id !== null && $d->id !== $disziplin_id) {
				continue;
			}
			if ($disziplin_ids !== [] && !in_array($d->id, $disziplin_ids, true)) {
				continue;
			}
			if ($gruppe !== null && $d->gruppe !== $gruppe) {
				continue;
			}
			if ($ohne_bogen && $d->ist_bogen()) {
				continue;
			}
			$klasse = $em['klasse_id'] !== null ? $rw->klasse((int) $em['klasse_id']) : null;
			$startklasse = $em['startklasse_id'] !== null ? $rw->klasse((int) $em['startklasse_id']) : null;
			$pool = $em['mannschaft_klasse_id'] !== null ? $rw->klasse((int) $em['mannschaft_klasse_id']) : null;
			$para = $em['para_klasse_id'] !== null ? $rw->klasse((int) $em['para_klasse_id']) : null;
			if ($d->ist_mixteam()) {
				$kz_klasse = $d->mixteam_kennzahl_modus === MixteamKennzahlModus::GESCHLECHT ? $klasse : $pool;
				$start = $pool;
			} else {
				$kz_klasse = $startklasse;
				$start = $startklasse;
			}
			if ($kz_klasse === null || $start === null) {
				continue;
			}
			$ma = $em['mannschaft_id'] !== null ? ($mannschaften[ (int) $em['mannschaft_id'] ] ?? null) : null;
			$zeilen[] = new Meldezeile(
				$d->kennzahl . '.' . $kz_klasse->nummer,
				$d->kennzahl,
				$d->bezeichnung,
				(string) $s['nachname'],
				(string) $s['vorname'],
				(string) $v['vn_nummer'],
				(string) $v['name'],
				$em['meldeergebnis'] !== null ? (float) $em['meldeergebnis'] : null,
				$d->ergebnis_format,
				(string) $s['geburtsdatum'],
				(string) $s['mitgliedsnummer'],
				(bool) $em['nicht_meldung'],
				$ma !== null ? (int) $ma['nummer'] : null,
				$klasse?->bezeichnung ?? '',
				$start->bezeichnung,
				$start->nummer,
				(string) $em['geschlecht'],
				$status,
				(bool) $em['hoehermeldung_angewendet'],
				$para?->bezeichnung,
				$pool?->bezeichnung ?? ''
			);
		}
		usort($zeilen, static fn(Meldezeile $a, Meldezeile $b): int => [self::sortkey($a->disziplin_kennzahl), $a->startklasse_nummer, $a->vn_name, $a->nachname, $a->vorname] <=> [self::sortkey($b->disziplin_kennzahl), $b->startklasse_nummer, $b->vn_name, $b->nachname, $b->vorname]);
		return $zeilen;
	}

	/**
	 * @return array<int, mixed>
	 */
	public static function sortkey(string $kennzahl): array {
		$out = [];
		foreach (preg_split('/[.\s]+/', $kennzahl) ?: [] as $t) {
			$out[] = preg_match('/^(\d+)(.*)$/', $t, $m) ? [(int) $m[1], $m[2]] : [9999, $t];
		}
		// Gleiche Länge, sonst vergleicht PHP zuerst die Anzahl und 1.58 O käme hinter 12.10.
		$out = array_pad($out, 4, [0, '']);
		return $out;
	}

	/** DAVID-Exporter mit den Einstellungen. */
	public static function david_exporter(): ExporterInterface {
		$s = Settings::all();
		return new David21Exporter(
			(string) $s['csv_trennzeichen'],
			(string) $s['csv_zeichensatz'],
			(string) $s['csv_ganze_ringe_format'],
			(string) $s['csv_verband_modus'],
			(string) ($s['csv_verband_fest'] ?? ''),
			(bool) ($s['csv_kopfzeile'] ?? true)
		);
	}

	/**
	 * DAVID-/Auswertungs-Export erzeugen und protokollieren.
	 *
	 * @param string      $format     txt (Auswertung: TAB, ANSI, wie „Meldungen-VN-XXX“) | csv (laut Einstellungen)
	 * @param string      $aufteilung gesamt (eine Datei) | zip (je Verein eine Datei) | verein (nur $vn_nummer)
	 * @param list<int>   $disziplin_ids    nur diese Disziplinen (leer = alle)
	 * @param bool        $nur_unverarbeitet nur Meldungen, die in der Verarbeitung noch „ungeprüft“ sind
	 * @return array{inhalt: string, dateiname: string, content_type: string, zeilen: int}
	 */
	public function david(int $sportjahr_id, array $disziplin_ids, bool $nur_eingereicht = true, string $format = self::FORMAT_CSV, string $aufteilung = self::AUFTEILUNG_GESAMT, ?string $vn_nummer = null, bool $nur_unverarbeitet = false): array {
		$sportjahr = (new SportjahrRepository())->find($sportjahr_id);
		if ($sportjahr === null) {
			throw new \RuntimeException('Sportjahr nicht gefunden.');
		}
		$exporter = $format === self::FORMAT_TXT ? David21Exporter::auswertung() : self::david_exporter();
		$zeilen = $this->zeilen($sportjahr_id, null, null, $nur_eingereicht, true, $nur_unverarbeitet, $disziplin_ids);
		$rw = RegelwerkLader::laden($sportjahr_id);
		$disziplin_id = count($disziplin_ids) === 1 ? $disziplin_ids[0] : null;
		$teil = self::disziplin_teil($rw, $disziplin_ids);
		$zusatz = ($teil !== 'alle' ? '-' . $teil : '') . ($nur_unverarbeitet ? '-nachtrag' : '');
		$jahr = (int) $sportjahr['jahr'];
		$typ = $nur_unverarbeitet ? self::TYP_DAVID_NACHTRAG : self::TYP_DAVID;
		$parameter = ['disziplin_ids' => $disziplin_ids, 'nur_eingereicht' => $nur_eingereicht, 'nur_unverarbeitet' => $nur_unverarbeitet, 'exporter' => $exporter->name(), 'format' => $format, 'aufteilung' => $aufteilung];

		if ($aufteilung === self::AUFTEILUNG_VEREIN) {
			$vn = (string) $vn_nummer;
			if ($vn === '') {
				throw new \RuntimeException('Bitte einen Verein wählen.');
			}
			$zeilen = array_values(array_filter($zeilen, static fn(Meldezeile $z): bool => $z->vn_nummer === $vn));
			if ($zeilen === []) {
				throw new \RuntimeException(sprintf($nur_unverarbeitet ? 'Für VN %s gibt es keine noch nicht verarbeiteten Meldungen.' : 'Für VN %s gibt es keine exportierbaren Meldungen (Entwürfe ggf. einbeziehen).', $vn));
			}
			$inhalt = $exporter->exportieren($zeilen);
			$dateiname = self::vereinsdatei($vn, $exporter->dateiendung());
			$typ = $nur_unverarbeitet ? self::TYP_DAVID_NACHTRAG : self::TYP_DAVID_VEREIN;
			$parameter['vn_nummer'] = $vn;
			$content_type = $exporter->content_type();
		} elseif ($aufteilung === self::AUFTEILUNG_ZIP) {
			$dateien = [];
			foreach (self::nach_verein($zeilen) as $vn => $vz) {
				$dateien[ self::vereinsdatei((string) $vn, $exporter->dateiendung()) ] = $exporter->exportieren($vz);
			}
			if ($dateien === []) {
				throw new \RuntimeException($nur_unverarbeitet ? 'Keine noch nicht verarbeiteten Meldungen.' : 'Keine exportierbaren Meldungen.');
			}
			$inhalt = self::zip($dateien);
			$dateiname = sprintf('meldungen-je-verein-km%d%s.zip', $jahr, $zusatz);
			$content_type = 'application/zip';
			$parameter['dateien'] = count($dateien);
		} else {
			$inhalt = $exporter->exportieren($zeilen);
			$dateiname = $format === self::FORMAT_TXT
				? sprintf('Meldungen-alle-km%d%s.%s', $jahr, $zusatz, $exporter->dateiendung())
				: sprintf('david21-km%d-%s.%s', $jahr, $teil . ($nur_unverarbeitet ? '-nachtrag' : ''), $exporter->dateiendung());
			$content_type = $exporter->content_type();
		}
		$this->protokollieren($sportjahr_id, $typ, $disziplin_id, null, $dateiname, count($zeilen), $parameter);
		return ['inhalt' => $inhalt, 'dateiname' => $dateiname, 'content_type' => $content_type, 'zeilen' => count($zeilen)];
	}

	/**
	 * Teil des Dateinamens für die Disziplinauswahl: „alle“, die Kennzahl oder „3-disziplinen“.
	 *
	 * @param list<int> $disziplin_ids
	 */
	public static function disziplin_teil(\KSV\KMM\Domain\Engine\Regelwerk $rw, array $disziplin_ids): string {
		if ($disziplin_ids === []) {
			return 'alle';
		}
		if (count($disziplin_ids) === 1) {
			$d = $rw->disziplin($disziplin_ids[0]);
			return $d !== null ? sanitize_file_name($d->kennzahl) : 'disziplin';
		}
		return count($disziplin_ids) . '-disziplinen';
	}

	/** Dateiname wie in der Anleitung: Meldungen-VN-<Vereinsnummer>.txt */
	public static function vereinsdatei(string $vn_nummer, string $endung): string {
		$vn = preg_replace('/[^0-9A-Za-z_-]/', '', $vn_nummer) ?? '';
		return 'Meldungen-VN-' . ($vn !== '' ? $vn : 'ohne') . '.' . $endung;
	}

	/**
	 * Meldezeilen je VN-Nummer, Reihenfolge der Zeilen bleibt erhalten; Vereine natürlich sortiert.
	 *
	 * @param list<Meldezeile> $zeilen
	 * @return array<string, list<Meldezeile>>
	 */
	public static function nach_verein(array $zeilen): array {
		$out = [];
		foreach ($zeilen as $z) {
			$out[ $z->vn_nummer ][] = $z;
		}
		uksort($out, static fn($a, $b): int => strnatcmp((string) $a, (string) $b));
		return $out;
	}

	/**
	 * @param array<string, string> $dateien Dateiname => Inhalt
	 */
	public static function zip(array $dateien): string {
		if (!class_exists('ZipArchive')) {
			throw new \RuntimeException('ZIP wird auf diesem Server nicht unterstützt. Bitte einzeln je Verein oder als eine Datei exportieren.');
		}
		$pfad = tempnam(sys_get_temp_dir(), 'kmm');
		if ($pfad === false) {
			throw new \RuntimeException('Temporäre Datei für das ZIP konnte nicht angelegt werden.');
		}
		$zip = new \ZipArchive();
		if ($zip->open($pfad, \ZipArchive::OVERWRITE) !== true) {
			@unlink($pfad);
			throw new \RuntimeException('ZIP konnte nicht erstellt werden.');
		}
		foreach ($dateien as $name => $inhalt) {
			$zip->addFromString($name, $inhalt);
		}
		$zip->close();
		$inhalt = (string) file_get_contents($pfad);
		@unlink($pfad);
		return $inhalt;
	}

	/**
	 * @param array<string, mixed> $parameter
	 */
	public function protokollieren(int $sportjahr_id, string $typ, ?int $disziplin_id, ?int $gruppe_id, string $dateiname, int $zeilen, array $parameter = []): int {
		$id = (new ExportRepository())->insert([
			'sportjahr_id' => $sportjahr_id,
			'typ'          => $typ,
			'disziplin_id' => $disziplin_id,
			'gruppe_id'    => $gruppe_id,
			'parameter'    => (string) json_encode($parameter, JSON_UNESCAPED_UNICODE),
			'dateiname'    => $dateiname,
			'zeilen'       => $zeilen,
			'erstellt_von' => get_current_user_id() > 0 ? get_current_user_id() : null,
			'erstellt_am'  => Clock::now_utc(),
		]);
		Protokoll::admin('export.' . $typ, sprintf('%s (%d Zeilen)', $dateiname, $zeilen), $sportjahr_id, null, 'export', $id, $parameter);
		return $id;
	}
}
