<?php
/**
 * Shortcode [kmm_meldungen] – öffentliche Meldungsübersicht: Tabelle aller Vereine mit
 * Status, Datum und Haken je gemeldeter Kategorie. Ohne JavaScript fehlt nur der Filter.
 *
 * Attribute:
 *   sportjahr ID des Sportjahres; leer = aktives Sportjahr
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Http;

use KSV\KMM\Application\Meldungsuebersicht;
use KSV\KMM\Infrastructure\Repository\MeldungRepository;
use KSV\KMM\Infrastructure\Repository\SportjahrRepository;
use KSV\KMM\Support\Asset;
use KSV\KMM\Support\Clock;

final class MeldungsuebersichtFrontend {

	public const TAG = 'kmm_meldungen';

	/** Status → Beschriftung in Anzeigereihenfolge. */
	private const STATUS = [
		MeldungRepository::STATUS_OFFEN       => 'Noch keine Meldung',
		MeldungRepository::STATUS_ENTWURF     => 'Entwurf',
		MeldungRepository::STATUS_EINGEREICHT => 'Abgesendet',
		Meldungsuebersicht::VERARBEITET       => 'Verarbeitet',
	];

	public static function register(): void {
		add_shortcode(self::TAG, [self::class, 'shortcode']);
		add_action('template_redirect', [self::class, 'template_redirect']);
		add_action('wp_enqueue_scripts', [self::class, 'assets']);
	}

	private static function ist_seite(): bool {
		$post = is_singular() ? get_queried_object() : null;
		return $post instanceof \WP_Post && has_shortcode($post->post_content, self::TAG);
	}

	/** Der Status soll aktuell sein: Seite nicht aus dem Seitencache ausliefern. */
	public static function template_redirect(): void {
		if (!self::ist_seite()) {
			return;
		}
		if (!defined('DONOTCACHEPAGE')) {
			define('DONOTCACHEPAGE', true);
		}
		nocache_headers();
	}

	public static function assets(): void {
		wp_register_style('kmm-meldungen', KMM_PLUGIN_URL . 'assets/frontend/meldungen.css', [], Asset::ver('assets/frontend/meldungen.css'));
		wp_register_script('kmm-meldungen', KMM_PLUGIN_URL . 'assets/frontend/meldungen.js', [], Asset::ver('assets/frontend/meldungen.js'), true);
		if (self::ist_seite()) {
			wp_enqueue_style('kmm-meldungen');
		}
	}

	/**
	 * @param array<string, string>|string $atts
	 */
	public static function shortcode($atts = []): string {
		$a = shortcode_atts(['sportjahr' => ''], is_array($atts) ? $atts : [], self::TAG);
		$repo = new SportjahrRepository();
		$sportjahr = (int) $a['sportjahr'] > 0 ? $repo->find((int) $a['sportjahr']) : $repo->aktiv();
		wp_enqueue_style('kmm-meldungen');
		if ($sportjahr === null) {
			return '<div class="kmm-mue" lang="de"><p class="kmm-mue-leer">' . esc_html__('Zurzeit gibt es keine Meldungsübersicht.', 'ksv-km-meldeportal') . '</p></div>';
		}
		wp_enqueue_script('kmm-meldungen');
		$daten = Meldungsuebersicht::daten((int) $sportjahr['id']);

		$titel = sprintf(__('Kreismeisterschaften %d', 'ksv-km-meldeportal'), (int) $sportjahr['jahr']);
		if ($sportjahr['meldeschluss'] !== null) {
			$titel .= sprintf((string) $sportjahr['meldeschluss'] > Clock::now_utc() ? __(', Meldeschluss %s', 'ksv-km-meldeportal') : __(', Meldeschluss war am %s', 'ksv-km-meldeportal'), Clock::format_local((string) $sportjahr['meldeschluss'], 'd.m.Y'));
		}
		$html = '<div class="kmm-mue" lang="de"><div class="kmm-mue-kopf"><h2>' . esc_html__('Meldungsübersicht', 'ksv-km-meldeportal') . '</h2><p>' . esc_html($titel) . '</p></div>';
		if ($daten['vereine'] === []) {
			return $html . '<p class="kmm-mue-leer">' . esc_html__('Es sind noch keine Vereine hinterlegt.', 'ksv-km-meldeportal') . '</p></div>';
		}
		$html .= self::filter($daten['vereine']) . self::tabelle($daten['kategorien'], $daten['vereine']);
		$html .= '<p class="kmm-mue-fuss">' . esc_html__('Verarbeitet heißt: Der KSV hat die gesamte Meldung geprüft. Angezeigt wird nur, ob und für welche Kategorien ein Verein gemeldet hat, keine Namen und keine Starterzahlen. Bogen wird aktuell nicht über das Meldeportal gemeldet.', 'ksv-km-meldeportal') . '</p>';
		return $html . '</div>';
	}

	/**
	 * @param list<array<string, mixed>> $vereine
	 */
	private static function filter(array $vereine): string {
		$anzahl = array_count_values(array_column($vereine, 'status'));
		// Sichtbar erst durch das Skript – ohne JavaScript hätten die Knöpfe keine Wirkung.
		$html = '<div class="kmm-mue-filter" role="group" aria-label="' . esc_attr__('Nach Status filtern', 'ksv-km-meldeportal') . '" hidden>';
		$html .= '<button type="button" data-status="" aria-pressed="true">' . esc_html__('Alle', 'ksv-km-meldeportal') . ' ' . count($vereine) . '</button>';
		foreach (self::STATUS as $status => $label) {
			$html .= '<button type="button" data-status="' . esc_attr($status) . '" aria-pressed="false"><i class="kmm-mue-punkt is-' . esc_attr($status) . '" aria-hidden="true"></i>' . esc_html($label) . ' ' . (int) ($anzahl[ $status ] ?? 0) . '</button>';
		}
		return $html . '</div>';
	}

	/**
	 * @param array<string, string>      $kategorien
	 * @param list<array<string, mixed>> $vereine
	 */
	private static function tabelle(array $kategorien, array $vereine): string {
		$haken = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="' . esc_attr__('gemeldet', 'ksv-km-meldeportal') . '"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>';
		$html = '<table class="kmm-mue-tabelle"><thead><tr><th scope="col" class="kmm-mue-verein">' . esc_html__('Verein', 'ksv-km-meldeportal') . '</th><th scope="col" class="kmm-mue-status">' . esc_html__('Status', 'ksv-km-meldeportal') . '</th>';
		foreach ($kategorien as $label) {
			$html .= '<th scope="col" class="kmm-mue-kat"><span>' . esc_html($label) . '</span></th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ($vereine as $v) {
			$status = (string) $v['status'];
			$html .= '<tr data-status="' . esc_attr($status) . '"><th scope="row" class="kmm-mue-verein">' . esc_html((string) $v['name']) . '<small>' . esc_html(sprintf(__('VN %s', 'ksv-km-meldeportal'), (string) $v['vn_nummer'])) . '</small></th>';
			$html .= '<td class="kmm-mue-status"><span class="kmm-mue-marke is-' . esc_attr($status) . '">' . esc_html(self::STATUS[ $status ] ?? $status) . '</span>';
			if ($v['datum'] !== null) {
				$datum = Clock::format_local((string) $v['datum'], 'd.m.Y');
				$html .= ' <span class="kmm-mue-datum">' . esc_html($v['wieder_geoeffnet'] ? sprintf(__('wieder geöffnet %s', 'ksv-km-meldeportal'), $datum) : $datum) . '</span>';
			}
			$html .= '</td>';
			if ($kategorien !== [] && ($status === MeldungRepository::STATUS_ENTWURF || $status === MeldungRepository::STATUS_OFFEN)) {
				$html .= '<td class="kmm-mue-hinweis" colspan="' . count($kategorien) . '">' . ($status === MeldungRepository::STATUS_ENTWURF ? esc_html__('Kategorien erscheinen nach dem Absenden', 'ksv-km-meldeportal') : '') . '</td>';
			} else {
				foreach (array_keys($kategorien) as $k) {
					$html .= '<td class="kmm-mue-kat">' . (in_array($k, $v['kategorien'], true) ? $haken : '<span class="kmm-mue-nein" role="img" aria-label="' . esc_attr__('nicht gemeldet', 'ksv-km-meldeportal') . '">–</span>') . '</td>';
				}
			}
			$html .= '</tr>';
		}
		return $html . '</tbody></table>';
	}
}
