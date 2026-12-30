<?php
/**
 * Backend: Einstellungen → Ergebnisseite (Ablageort, Seite, Adresse, Schalter
 * „Anzeige übernehmen“).
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Admin;

use KSV\KMM\Support\ErgebnisEinstellungen;

final class ErgebnisseitePage extends AdminPage {

	public const SLUG = 'kmm-ergebnisseite';

	public static function handle_post(): void {
		if (!self::is_own_post()) {
			return;
		}
		self::verify();
		if (self::action() !== 'einstellungen') {
			return;
		}
		ErgebnisEinstellungen::speichern([
			'pfad'                => self::post_str('pfad', 500),
			'url'                 => esc_url_raw(self::post_str('url', 500)),
			'seite_id'            => self::post_int('seite_id'),
			'slug'                => self::post_str('slug', 60),
			'anzeige_uebernehmen' => self::post_bool('anzeige_uebernehmen'),
		]);
		update_option('kmm_ergebnisse_rewrite_flush', 1, false);
		self::redirect(__('Einstellungen gespeichert.', 'ksv-km-meldeportal'));
	}

	public static function render(): void {
		self::require_manage();
		echo '<div class="wrap kmm-admin">';
		Menu::page_header(__('Einstellungen', 'ksv-km-meldeportal'));
		self::show_notices();
		SettingsPage::reiter(self::SLUG);
		self::formular();
		echo '</div>';
	}

	private static function formular(): void {
		$e = ErgebnisEinstellungen::all();
		self::form_open('einstellungen');
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row"><label for="kmm-erg-pfad">' . esc_html__('Ergebnisordner', 'ksv-km-meldeportal') . '</label></th><td>' . self::input('pfad', $e['pfad'], 'text', 'id="kmm-erg-pfad" class="large-text code"'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p class="description">' . esc_html(sprintf(__('Leer = %s. Der eine Ablageort für alle Ergebnisse, alte wie neue.', 'ksv-km-meldeportal'), ErgebnisEinstellungen::pfad())) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="kmm-erg-url">' . esc_html__('Adresse des Ordners', 'ksv-km-meldeportal') . '</label></th><td>' . self::input('url', $e['url'], 'url', 'id="kmm-erg-url" class="large-text code"'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p class="description">' . esc_html(sprintf(__('Leer = %s', 'ksv-km-meldeportal'), ErgebnisEinstellungen::url())) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="seite_id">' . esc_html__('Ergebnisseite', 'ksv-km-meldeportal') . '</label></th><td>';
		wp_dropdown_pages(['name' => 'seite_id', 'id' => 'seite_id', 'selected' => (int) $e['seite_id'], 'show_option_none' => '—', 'option_none_value' => '0']);
		echo '<p class="description">' . esc_html__('Seite mit [srd_km] oder [kmm_ergebnisse]; dorthin zeigen die Jahres- und Ergebnisadressen.', 'ksv-km-meldeportal') . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="kmm-erg-slug">' . esc_html__('Adresspräfix', 'ksv-km-meldeportal') . '</label></th><td>' . self::input('slug', $e['slug'], 'text', 'id="kmm-erg-slug" class="regular-text code"'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p class="description">' . esc_html(sprintf(__('z. B. %s/2025/e/1_10_10/', 'ksv-km-meldeportal'), home_url('/' . (string) $e['slug']))) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__('Anzeige übernehmen', 'ksv-km-meldeportal') . '</th><td>' . self::checkbox('anzeige_uebernehmen', (bool) $e['anzeige_uebernehmen'], __('Das KM-Portal bedient [srd_km] und die alten Adressen', 'ksv-km-meldeportal')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p class="description">';
		if (ErgebnisEinstellungen::srd_aktiv()) {
			echo '<strong>' . esc_html__('Das bisherige Ergebnis-Plugin ist noch aktiv.', 'ksv-km-meldeportal') . '</strong> ';
			esc_html_e('Solange es läuft, bleibt die Anzeige bei ihm, auch wenn der Schalter an ist. Erst nach dem Deaktivieren übernimmt das KM-Portal.', 'ksv-km-meldeportal');
		} else {
			esc_html_e('Das bisherige Ergebnis-Plugin ist nicht aktiv.', 'ksv-km-meldeportal');
		}
		echo '</p></td></tr>';
		echo '</tbody></table>';
		submit_button(__('Speichern', 'ksv-km-meldeportal'));
		echo '</form>';
	}
}
