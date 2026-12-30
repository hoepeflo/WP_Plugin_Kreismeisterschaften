<?php
/**
 * Gemeinsames der Backend-Seiten „Ergebnisse“ und „Infos und Downloads“: Jahre
 * (Archivjahre und Sportjahre), Jahresauswahl, hochgeladene Datei.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Admin;

use KSV\KMM\Application\Ergebnisse\ErgebnisService;
use KSV\KMM\Infrastructure\Repository\SportjahrRepository;

abstract class KmSeitePage extends AdminPage {

	/**
	 * @return array{name: string, tmp_name: string, error: int}
	 */
	protected static function datei(string $feld): array {
		$f = $_FILES[ $feld ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if (!is_array($f) || is_array($f['name'] ?? null)) {
			throw new \InvalidArgumentException(__('Keine Datei ausgewählt.', 'ksv-km-meldeportal'));
		}
		return ['name' => (string) $f['name'], 'tmp_name' => (string) $f['tmp_name'], 'error' => (int) $f['error']];
	}

	/**
	 * Wählbare Jahre: Ordner im Ergebnisordner und Sportjahre ab 2027, neuestes zuerst.
	 *
	 * @return list<int>
	 */
	protected static function jahre(ErgebnisService $service): array {
		$jahre = $service->ablage()->jahre();
		foreach ((new SportjahrRepository())->all() as $sj) {
			if ((int) $sj['jahr'] >= ErgebnisService::ERSTES_PLANJAHR) {
				$jahre[] = (int) $sj['jahr'];
			}
		}
		$jahre = array_values(array_unique($jahre));
		rsort($jahre);
		return $jahre;
	}

	/**
	 * @param list<int> $jahre
	 */
	protected static function standardjahr(array $jahre): int {
		$aktiv = (new SportjahrRepository())->aktiv();
		if ($aktiv !== null && in_array((int) $aktiv['jahr'], $jahre, true)) {
			return (int) $aktiv['jahr'];
		}
		return $jahre[0] ?? (int) gmdate('Y');
	}

	/**
	 * @param list<int> $jahre
	 */
	protected static function jahr_auswahl(int $jahr, array $jahre, string $tab = ''): void {
		echo '<form method="get" class="kmm-erg-jahr kmm-sportjahr-wahl"><input type="hidden" name="page" value="' . esc_attr(static::SLUG) . '">' . ($tab !== '' ? '<input type="hidden" name="tab" value="' . esc_attr($tab) . '">' : '');
		echo '<label>' . esc_html__('Jahr', 'ksv-km-meldeportal') . ' ';
		echo self::select('jahr', array_combine($jahre, array_map('strval', $jahre)) ?: [], $jahr, 'onchange="this.form.submit()"'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</label> <noscript><button class="button">' . esc_html__('Anzeigen', 'ksv-km-meldeportal') . '</button></noscript></form>';
	}
}
