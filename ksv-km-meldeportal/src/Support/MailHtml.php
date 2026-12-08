<?php
/**
 * HTML-Fassung der Portal-Mails, erzeugt aus dem Text der Mail-Vorlage.
 *
 * Die Vorlagen unter templates/mail/ bleiben reiner Text. Manche Mail-Apps machen eine
 * Adresse im Text nicht von selbst klickbar – der Zugangslink war dort nur kopierbar.
 * Deshalb geht jede Mail als HTML mit echtem <a href> hinaus, der Text liegt als
 * Alternative bei (multipart/alternative) für Programme, die kein HTML zeigen.
 *
 * Reines PHP ohne WordPress, damit es sich als Unit-Test prüfen lässt.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Support;

final class MailHtml {

	/** Satzzeichen, die am Ende einer Adresse im Fließtext zum Satz gehören, nicht zur Adresse. */
	private const SATZENDE = '.,;:!?)';

	public static function aus_text(string $text, string $betreff = ''): string {
		$text = str_replace(["\r\n", "\r"], "\n", trim($text));
		$absaetze = preg_split('/\n{2,}/', $text) ?: [];
		$html = '';
		foreach ($absaetze as $absatz) {
			$zeilen = array_map([self::class, 'zeile'], explode("\n", $absatz));
			$html .= '<p style="margin:0 0 16px">' . implode("<br>\n", $zeilen) . "</p>\n";
		}
		$titel = $betreff !== '' ? '<title>' . self::esc($betreff) . '</title>' : '';
		return '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">' . $titel . '</head>'
			. '<body style="margin:0;padding:16px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#222">' . "\n"
			. $html
			. '</body></html>';
	}

	/** Eine Textzeile: maskieren und Adressen (http/https) als Link setzen. */
	private static function zeile(string $zeile): string {
		$teile = preg_split('#(https?://[^\s<>"]+)#u', $zeile, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$zeile];
		$aus = '';
		foreach ($teile as $i => $teil) {
			if ($i % 2 === 0) {
				$aus .= self::esc($teil);
				continue;
			}
			$rest = '';
			while ($teil !== '' && str_contains(self::SATZENDE, substr($teil, -1))) {
				$rest = substr($teil, -1) . $rest;
				$teil = substr($teil, 0, -1);
			}
			$aus .= '<a href="' . self::esc($teil) . '" style="color:#0b57a4;word-break:break-all">' . self::esc($teil) . '</a>' . self::esc($rest);
		}
		return $aus;
	}

	private static function esc(string $s): string {
		return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}
