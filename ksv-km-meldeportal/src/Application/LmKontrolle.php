<?php
/**
 * Kontrolle des Hakens „Nicht zur LM melden“ vor dem DAVID21-Export: Übersicht je Verein und
 * Vermerk „kontrolliert“. Der Vermerk gilt für den kontrollierten Stand; ändern sich danach
 * Meldungen oder Haken, ist die Kontrolle wieder offen. Sie sperrt nichts.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Application;

use KSV\KMM\Domain\Export\Meldezeile;
use KSV\KMM\Infrastructure\Repository\SportjahrRepository;
use KSV\KMM\Support\Clock;

final class LmKontrolle {

	/** Vermerke je Sportjahr: [sportjahr_id => ['am' => UTC, 'von' => Name, 'stand' => Prüfsumme]] */
	public const OPTION = 'kmm_lm_kontrolle';

	/**
	 * Stand der Kontrolle. Grundlage sind dieselben Meldungen wie im DAVID21-Export
	 * (eingereicht, mit Startrecht, ohne Konflikt, ohne Bogen).
	 *
	 * @return array{gesamt: int, markiert: int, vereine: list<array{vn: string, name: string, gesamt: int, markiert: list<Meldezeile>}>, stand: string, vermerk: array{am: string, von: string}|null, erledigt: bool}
	 */
	public static function pruefen(int $sportjahr_id): array {
		$zeilen = (new ExportService())->zeilen($sportjahr_id, null, null, true, true);
		$vereine = [];
		$markiert = 0;
		foreach ($zeilen as $z) {
			$vereine[ $z->vn_nummer ] ??= ['vn' => $z->vn_nummer, 'name' => $z->vn_name, 'gesamt' => 0, 'markiert' => []];
			$vereine[ $z->vn_nummer ]['gesamt']++;
			if ($z->nicht_meldung) {
				$vereine[ $z->vn_nummer ]['markiert'][] = $z;
				$markiert++;
			}
		}
		ksort($vereine);
		$stand = self::stand($zeilen);
		$v = self::vermerke()[ $sportjahr_id ] ?? null;
		return [
			'gesamt'   => count($zeilen),
			'markiert' => $markiert,
			'vereine'  => array_values($vereine),
			'stand'    => $stand,
			'vermerk'  => $v !== null ? ['am' => $v['am'], 'von' => $v['von']] : null,
			'erledigt' => $v !== null && $v['stand'] === $stand,
		];
	}

	/**
	 * Als kontrolliert vermerken.
	 *
	 * @param string $stand Prüfsumme der angezeigten Liste; weicht sie ab, wurde inzwischen etwas geändert
	 * @throws \RuntimeException
	 */
	public static function abhaken(int $sportjahr_id, string $stand): void {
		self::sportjahr_offen($sportjahr_id);
		$p = self::pruefen($sportjahr_id);
		if (!hash_equals($p['stand'], $stand)) {
			throw new \RuntimeException('Die Meldungen haben sich inzwischen geändert. Bitte die Liste noch einmal ansehen und dann abhaken.');
		}
		$user = wp_get_current_user();
		$vermerke = self::vermerke();
		$vermerke[ $sportjahr_id ] = ['am' => Clock::now_utc(), 'von' => (string) $user->display_name, 'stand' => $stand];
		update_option(self::OPTION, $vermerke, false);
		Protokoll::admin('lm_kontrolle.abgehakt', sprintf('„Nicht zur LM melden“ kontrolliert: %d von %d Meldungen mit Haken', $p['markiert'], $p['gesamt']), $sportjahr_id);
	}

	/** @throws \RuntimeException */
	public static function zuruecknehmen(int $sportjahr_id): void {
		self::sportjahr_offen($sportjahr_id);
		$vermerke = self::vermerke();
		if (!isset($vermerke[ $sportjahr_id ])) {
			return;
		}
		unset($vermerke[ $sportjahr_id ]);
		update_option(self::OPTION, $vermerke, false);
		Protokoll::admin('lm_kontrolle.zurueckgenommen', 'Kontrolle „Nicht zur LM melden“ wieder geöffnet', $sportjahr_id);
	}

	/**
	 * Prüfsumme über Starter, Kennzahl und Haken. Ergebnisse und Mannschaften zählen nicht mit,
	 * sie ändern an der Kontrolle nichts.
	 *
	 * @param list<Meldezeile> $zeilen
	 */
	public static function stand(array $zeilen): string {
		$teile = array_map(static fn(Meldezeile $z): string => implode('|', [$z->vn_nummer, $z->kennzahl, $z->nachname, $z->vorname, $z->geburtsdatum, $z->nicht_meldung ? '1' : '0']), $zeilen);
		sort($teile, SORT_STRING);
		return hash('sha256', implode("\n", $teile));
	}

	/** @throws \RuntimeException */
	private static function sportjahr_offen(int $sportjahr_id): void {
		$sportjahr = (new SportjahrRepository())->find($sportjahr_id);
		if ($sportjahr === null) {
			throw new \RuntimeException('Sportjahr nicht gefunden.');
		}
		if ($sportjahr['abgeschlossen_am'] !== null) {
			throw new \RuntimeException('Das Sportjahr ist abgeschlossen.');
		}
	}

	/**
	 * @return array<int, array{am: string, von: string, stand: string}>
	 */
	private static function vermerke(): array {
		$roh = get_option(self::OPTION, []);
		$out = [];
		foreach (is_array($roh) ? $roh : [] as $sid => $v) {
			if (is_array($v) && isset($v['am'], $v['von'], $v['stand'])) {
				$out[ (int) $sid ] = ['am' => (string) $v['am'], 'von' => (string) $v['von'], 'stand' => (string) $v['stand']];
			}
		}
		return $out;
	}
}
