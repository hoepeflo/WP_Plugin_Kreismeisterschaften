<?php
/**
 * Bereich „Infos und Downloads“ der öffentlichen KM-Seite: ordnet Dokumente nach Art in
 * Gruppen und erkennt am Ziel, was sich beim Anklicken öffnet (PDF, Excel, Seite …).
 * Reine Regeln ohne Datenbank, von Frontend und Backend nutzbar.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Domain\Ergebnis;

final class Infobereich {

	public const GRUPPE_AUSSCHREIBUNG = 'ausschreibung';
	public const GRUPPE_DISZIPLINEN   = 'disziplinen';
	public const GRUPPE_TERMINE       = 'termine';
	public const GRUPPE_STARTPLAN     = 'startplan';
	public const GRUPPE_LICHT         = 'licht';

	public const FORMAT_PDF      = 'pdf';
	public const FORMAT_EXCEL    = 'excel';
	public const FORMAT_WORD     = 'word';
	public const FORMAT_KALENDER = 'kalender';
	public const FORMAT_SEITE    = 'seite';
	public const FORMAT_WEBSITE  = 'website';

	private const DATEIEN = [
		'pdf'  => self::FORMAT_PDF,
		'xls'  => self::FORMAT_EXCEL,
		'xlsx' => self::FORMAT_EXCEL,
		'ods'  => self::FORMAT_EXCEL,
		'csv'  => self::FORMAT_EXCEL,
		'doc'  => self::FORMAT_WORD,
		'docx' => self::FORMAT_WORD,
		'odt'  => self::FORMAT_WORD,
	];

	/** Dokumentart (Dokumente::TYP_…) => Gruppe. */
	private const GRUPPE_JE_TYP = [
		'ausschreibung'    => self::GRUPPE_AUSSCHREIBUNG,
		'kategorie'        => self::GRUPPE_AUSSCHREIBUNG,
		'disziplinenplan'  => self::GRUPPE_DISZIPLINEN,
		'jahrgangstabelle' => self::GRUPPE_DISZIPLINEN,
		'terminplan'       => self::GRUPPE_TERMINE,
		'meldestand'       => self::GRUPPE_TERMINE,
		'licht'            => self::GRUPPE_LICHT,
	];

	/**
	 * Gruppen in Anzeigereihenfolge.
	 *
	 * @return array<string, string>
	 */
	public static function gruppen(): array {
		return [
			self::GRUPPE_AUSSCHREIBUNG => __('Ausschreibungen', 'ksv-km-meldeportal'),
			self::GRUPPE_DISZIPLINEN   => __('Disziplinen und Klassen', 'ksv-km-meldeportal'),
			self::GRUPPE_TERMINE       => __('Termine und Meldungen', 'ksv-km-meldeportal'),
			self::GRUPPE_STARTPLAN     => __('Startpläne', 'ksv-km-meldeportal'),
			self::GRUPPE_LICHT         => __('Lichtschießen', 'ksv-km-meldeportal'),
		];
	}

	public static function gruppe(string $typ): string {
		return self::GRUPPE_JE_TYP[ $typ ] ?? self::GRUPPE_AUSSCHREIBUNG;
	}

	/**
	 * Was öffnet sich? Dateiendung zuerst, sonst Kalender, eigene Seite oder fremde Website.
	 */
	public static function format(string $url, string $typ, string $eigener_host): string {
		$pfad = strtolower((string) parse_url($url, PHP_URL_PATH));
		$endung = pathinfo($pfad, PATHINFO_EXTENSION);
		if (isset(self::DATEIEN[ $endung ])) {
			return self::DATEIEN[ $endung ];
		}
		if ($typ === 'terminplan' || preg_match('~^/termine?(/|$)~', $pfad) === 1) {
			return self::FORMAT_KALENDER;
		}
		$host = self::host_ohne_www((string) parse_url($url, PHP_URL_HOST));
		return $host === '' || $host === self::host_ohne_www($eigener_host) ? self::FORMAT_SEITE : self::FORMAT_WEBSITE;
	}

	public static function format_label(string $format): string {
		return [
			self::FORMAT_PDF      => __('PDF', 'ksv-km-meldeportal'),
			self::FORMAT_EXCEL    => __('Excel', 'ksv-km-meldeportal'),
			self::FORMAT_WORD     => __('Word', 'ksv-km-meldeportal'),
			self::FORMAT_KALENDER => __('Kalender', 'ksv-km-meldeportal'),
			self::FORMAT_SEITE    => __('Seite', 'ksv-km-meldeportal'),
			self::FORMAT_WEBSITE  => __('Website', 'ksv-km-meldeportal'),
		][ $format ] ?? '';
	}

	/**
	 * Kurzer Titel innerhalb der Gruppe: „Ausschreibung Bogen Halle (2027)“ steht unter
	 * „Ausschreibungen“ und im Jahr 2027 nur als „Bogen Halle“. Der Terminplan heißt
	 * „Wettkampftermine“, wenn er auf den Kalender statt auf eine Datei zeigt.
	 */
	public static function kurztitel(string $titel, string $typ, string $format, int $jahr): string {
		if ($typ === 'terminplan' && $format === self::FORMAT_KALENDER && $titel === __('Terminplan', 'ksv-km-meldeportal')) {
			return __('Wettkampftermine', 'ksv-km-meldeportal');
		}
		if (self::gruppe($typ) !== self::GRUPPE_AUSSCHREIBUNG) {
			return $titel;
		}
		$kurz = (string) preg_replace('/^Ausschreibung\s+/u', '', $titel);
		$kurz = trim((string) preg_replace('/\s*(\(' . $jahr . '\)|\b' . $jahr . ')$/u', '', $kurz));
		return $kurz !== '' ? $kurz : $titel;
	}

	private static function host_ohne_www(string $host): string {
		return (string) preg_replace('/^www\./', '', strtolower($host));
	}
}
