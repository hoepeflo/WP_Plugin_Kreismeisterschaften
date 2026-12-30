<?php
/**
 * Backend: Infos und Downloads – Ausschreibungen, Pläne und Links je Jahr, so gruppiert,
 * wie sie auf der öffentlichen KM-Seite stehen (Domain\Ergebnis\Infobereich).
 *
 * Bearbeiten darf, wer das Recht „Ergebnisse hochladen“ hat (Admin immer).
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Admin;

use KSV\KMM\Application\Ergebnisse\Dokumente;
use KSV\KMM\Application\Ergebnisse\ErgebnisService;
use KSV\KMM\Auth\Rechte;
use KSV\KMM\Domain\Ergebnis\Infobereich;
use KSV\KMM\Domain\Ergebnis\Kategorie;
use KSV\KMM\Support\ErgebnisEinstellungen;

final class InfosPage extends KmSeitePage {

	public const SLUG = 'kmm-infos';

	protected static function verify(): void {
		if (!ErgebnisService::darf_hochladen()) {
			wp_die(esc_html__('Keine Berechtigung.', 'ksv-km-meldeportal'));
		}
		check_admin_referer('kmm_' . self::SLUG);
	}

	public static function handle_post(): void {
		if (!self::is_own_post()) {
			return;
		}
		self::verify();
		$jahr = self::post_int('jahr');
		$zurueck = $jahr > 0 ? ['jahr' => $jahr] : [];
		$dok = new Dokumente();
		try {
			switch (self::action()) {
				case 'speichern':
					$jahr = self::speichern($dok, $jahr);
					self::redirect(__('Eintrag gespeichert.', 'ksv-km-meldeportal'), 'success', ['jahr' => $jahr]);
				case 'loeschen':
					$dok->loeschen(self::post_int('id'));
					self::redirect(__('Eintrag entfernt (eine Datei bleibt in der Mediathek).', 'ksv-km-meldeportal'), 'success', $zurueck);
				case 'tauschen':
					$dok->tauschen(self::post_int('id'), self::post_int('mit'));
					self::redirect(__('Reihenfolge geändert.', 'ksv-km-meldeportal'), 'success', $zurueck);
			}
		} catch (\RuntimeException | \InvalidArgumentException $e) {
			// Das Formular bleibt offen, damit man es gleich noch einmal versuchen kann.
			$id = self::post_int('id');
			if (self::action() === 'speichern') {
				$zurueck += $id > 0 ? ['bearbeiten' => $id] : ['neu' => Infobereich::gruppe(self::post_str('typ', 20))];
			}
			self::redirect($e->getMessage(), 'error', $zurueck);
		}
	}

	/** Legt einen Eintrag an oder ändert ihn; gibt das Jahr zurück, in dem er jetzt steht. */
	private static function speichern(Dokumente $dok, int $jahr): int {
		$quelle = self::post_str('quelle', 10);
		$typ = self::post_str('typ', 20);
		$kategorie = self::post_int_or_null('kategorie');
		$titel = self::post_str('titel', 190);
		$id = self::post_int('id');
		$ziel = $quelle === Dokumente::QUELLE_SEITE ? (string) self::post_int('page_id') : self::post_str('url', 500);
		if ($id > 0) {
			$hat_datei = isset($_FILES['pdf']['error']) && (int) $_FILES['pdf']['error'] !== UPLOAD_ERR_NO_FILE;
			if ($quelle === Dokumente::QUELLE_PDF && !$hat_datei) {
				throw new \InvalidArgumentException(__('Bitte ein PDF auswählen oder „unverändert“ wählen.', 'ksv-km-meldeportal'));
			}
			$jahr = self::post_int('dok_jahr') ?: $jahr;
			$dok->bearbeiten($id, $jahr, $typ, $kategorie, $titel, $quelle, $ziel, $quelle === Dokumente::QUELLE_PDF ? self::datei('pdf') : null);
		} elseif ($quelle === Dokumente::QUELLE_PDF) {
			$dok->hochladen($jahr, $typ, $kategorie, $titel, self::datei('pdf'));
		} else {
			$dok->anlegen($jahr, $typ, $kategorie, $titel, $quelle, $ziel);
		}
		return $jahr;
	}

	public static function render(): void {
		if (!Rechte::darf_lesen()) {
			wp_die(esc_html__('Keine Berechtigung.', 'ksv-km-meldeportal'));
		}
		$dok = new Dokumente();
		$jahre = self::jahre(new ErgebnisService());
		$jahr = isset($_GET['jahr']) ? (int) $_GET['jahr'] : self::standardjahr($jahre); // phpcs:ignore WordPress.Security.NonceVerification
		$jahre = array_merge($jahre, $dok->jahre(), [(int) gmdate('Y') + 1]);
		if ($jahr >= 1990 && $jahr <= 2100) {
			$jahre[] = $jahr;
		}
		$jahre = array_values(array_unique($jahre));
		rsort($jahre);
		$darf = ErgebnisService::darf_hochladen();

		echo '<div class="wrap kmm-admin kmm-erg">';
		Menu::page_header(__('Infos und Downloads', 'ksv-km-meldeportal'));
		self::show_notices();
		self::jahr_auswahl($jahr, $jahre);

		$seite = (int) ErgebnisEinstellungen::get('seite_id');
		$adresse = $seite > 0 && get_post_status($seite) === 'publish' ? get_permalink($seite) : false;
		echo '<p class="description">' . esc_html(sprintf(
			/* translators: %d: Jahr */
			__('Alles, was auf der KM-Seite unter „Infos und Downloads %d“ steht: Dateien, Seiten und Links.', 'ksv-km-meldeportal'),
			$jahr
		));
		if (is_string($adresse)) {
			echo ' <a href="' . esc_url(add_query_arg('km_year', $jahr, $adresse)) . '" target="_blank" rel="noopener">' . esc_html__('Auf der Website ansehen', 'ksv-km-meldeportal') . '</a>';
		}
		echo '</p>';

		if ($darf) {
			$bearbeiten = isset($_GET['bearbeiten']) ? $dok->finde((int) $_GET['bearbeiten']) : null; // phpcs:ignore WordPress.Security.NonceVerification
			$neu = isset($_GET['neu']) ? sanitize_key((string) wp_unslash($_GET['neu'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			if ($bearbeiten !== null || $neu !== '') {
				self::formular($jahr, $jahre, $bearbeiten, $neu);
			}
		}

		$gruppen = [];
		foreach ($dok->by_jahr($jahr) as $d) {
			$gruppen[ Infobereich::gruppe((string) $d['typ']) ][] = $d;
		}
		foreach (Infobereich::gruppen() as $schluessel => $label) {
			$liste = $gruppen[ $schluessel ] ?? [];
			if ($schluessel === Infobereich::GRUPPE_STARTPLAN || ($schluessel === Infobereich::GRUPPE_LICHT && $liste === [])) {
				continue;
			}
			self::gruppe($jahr, $schluessel, $label, $liste, $darf);
		}
		echo '<p class="description">' . esc_html__('Startpläne erscheinen auf der KM-Seite von selbst, sobald ein Wettkampftag veröffentlicht ist. Leere Gruppen werden dort nicht angezeigt.', 'ksv-km-meldeportal') . '</p>';
		echo '</div>';
	}

	/**
	 * @param list<array<string, mixed>> $liste
	 */
	private static function gruppe(int $jahr, string $schluessel, string $label, array $liste, bool $darf): void {
		$host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
		echo '<section class="kmm-karte kmm-infos"><header><h2>' . esc_html($label) . '</h2>';
		if ($darf && $schluessel !== Infobereich::GRUPPE_LICHT) {
			echo '<a href="' . esc_url(self::url(['jahr' => $jahr, 'neu' => $schluessel])) . '" aria-label="' . esc_attr(sprintf(__('Eintrag hinzufügen: %s', 'ksv-km-meldeportal'), $label)) . '">+ ' . esc_html__('Eintrag', 'ksv-km-meldeportal') . '</a>';
		}
		echo '</header>';
		if ($liste === []) {
			echo '<p class="description">' . esc_html__('Noch kein Eintrag.', 'ksv-km-meldeportal') . '</p></section>';
			return;
		}
		echo '<ul>';
		foreach ($liste as $i => $d) {
			$typ = (string) $d['typ'];
			$url = Dokumente::aufloesen($d);
			$format = $url !== '' ? Infobereich::format($url, $typ, $host) : '';
			$titel = Infobereich::kurztitel(Dokumente::titel($d), $typ, $format, $jahr);
			echo '<li>';
			if ($darf) {
				echo '<span class="kmm-infos-pfeile">';
				self::pfeil($jahr, $d, $liste[ $i - 1 ] ?? null, '↑', sprintf(__('%s nach oben', 'ksv-km-meldeportal'), $titel));
				self::pfeil($jahr, $d, $liste[ $i + 1 ] ?? null, '↓', sprintf(__('%s nach unten', 'ksv-km-meldeportal'), $titel));
				echo '</span>';
			}
			echo '<strong>' . esc_html($titel) . '</strong>';
			echo '<span class="kmm-infos-format">' . ($url !== '' ? esc_html(Infobereich::format_label($format)) : '<span class="kmm-fail" title="' . esc_attr__('Wird auf der KM-Seite nicht angezeigt.', 'ksv-km-meldeportal') . '">' . esc_html__('Ziel fehlt', 'ksv-km-meldeportal') . '</span>') . '</span>';
			echo '<span class="kmm-infos-aktion">' . ($url !== '' ? '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html__('Öffnen', 'ksv-km-meldeportal') . '</a>' : '');
			if ($darf) {
				echo ' <a class="button button-small" href="' . esc_url(self::url(['jahr' => $jahr, 'bearbeiten' => (int) $d['id']])) . '">' . esc_html__('Bearbeiten', 'ksv-km-meldeportal') . '</a>';
			}
			echo '</span></li>';
		}
		echo '</ul></section>';
	}

	/**
	 * Tauscht mit dem Nachbarn in derselben Gruppe; am Rand bleibt der Platz leer.
	 *
	 * @param array<string, mixed>      $d
	 * @param array<string, mixed>|null $nachbar
	 */
	private static function pfeil(int $jahr, array $d, ?array $nachbar, string $zeichen, string $label): void {
		if ($nachbar === null) {
			echo '<span></span>';
			return;
		}
		self::form_open('tauschen');
		echo '<input type="hidden" name="jahr" value="' . (int) $jahr . '"><input type="hidden" name="id" value="' . (int) $d['id'] . '"><input type="hidden" name="mit" value="' . (int) $nachbar['id'] . '">';
		echo '<button class="button-link" aria-label="' . esc_attr($label) . '">' . esc_html($zeichen) . '</button></form>';
	}

	/**
	 * Formular zum Hinzufügen oder Bearbeiten eines Eintrags.
	 *
	 * @param list<int>                 $jahre
	 * @param array<string, mixed>|null $d      vorhandener Eintrag oder null für neu
	 * @param string                    $gruppe Gruppe, in der ein neuer Eintrag beginnt
	 */
	private static function formular(int $jahr, array $jahre, ?array $d, string $gruppe): void {
		$neu = $d === null;
		$typen = Dokumente::typen();
		if ($neu || $d['typ'] !== Dokumente::TYP_LICHT) {
			unset($typen[ Dokumente::TYP_LICHT ]);
		}
		$typ = $neu ? '' : (string) $d['typ'];
		$optionen = [];
		foreach (Infobereich::gruppen() as $schluessel => $label) {
			foreach ($typen as $k => $text) {
				if (Infobereich::gruppe($k) === $schluessel) {
					$optionen[ $k ] = $label . ' – ' . $text;
					$typ = $typ === '' && $schluessel === $gruppe ? $k : $typ;
				}
			}
		}
		$sparten = ['' => '—'];
		foreach (Kategorie::ALLE as $nr => $label) {
			$sparten[ $nr ] = $nr . ' ' . $label;
		}
		$row = static function (string $label, string $feld, string $hinweis = '', string $attr = ''): void {
			echo '<tr ' . $attr . '><th scope="row">' . esc_html($label) . '</th><td>' . $feld . ($hinweis !== '' ? '<p class="description">' . esc_html($hinweis) . '</p>' : '') . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		};

		echo '<h2>' . esc_html($neu ? sprintf(__('Neuer Eintrag für %d', 'ksv-km-meldeportal'), $jahr) : sprintf(__('Eintrag bearbeiten: %s', 'ksv-km-meldeportal'), Dokumente::titel($d))) . '</h2>';
		self::form_open('speichern', 'enctype="multipart/form-data" class="kmm-infos-form"');
		echo '<input type="hidden" name="jahr" value="' . (int) $jahr . '">';
		echo $neu ? '' : '<input type="hidden" name="id" value="' . (int) $d['id'] . '">';
		echo '<table class="form-table"><tbody>';
		if (!$neu) {
			$row(__('Jahr', 'ksv-km-meldeportal'), self::select('dok_jahr', array_combine($jahre, array_map('strval', $jahre)) ?: [], (int) $d['jahr'], 'aria-label="' . esc_attr__('Jahr', 'ksv-km-meldeportal') . '"'));
		}
		$row(__('Bereich und Art', 'ksv-km-meldeportal'), self::select('typ', $optionen, $typ, 'aria-label="' . esc_attr__('Bereich und Art', 'ksv-km-meldeportal') . '"'));
		$row(__('Sparte', 'ksv-km-meldeportal'), self::select('kategorie', $sparten, $neu ? '' : (string) ($d['kategorie'] ?? ''), 'aria-label="' . esc_attr__('Sparte', 'ksv-km-meldeportal') . '"'), __('Nur bei „Ausschreibung einer Sparte“.', 'ksv-km-meldeportal'), 'class="kmm-infos-sparte"');
		$row(__('Titel (optional)', 'ksv-km-meldeportal'), self::input('titel', $neu ? '' : (string) $d['titel'], 'text', 'class="regular-text" maxlength="190" aria-label="' . esc_attr__('Titel', 'ksv-km-meldeportal') . '"'), __('Leer = Name der Art, z. B. „Allgemeine Ausschreibung“.', 'ksv-km-meldeportal'));

		$quelle = $neu ? Dokumente::QUELLE_PDF : '';
		$wahl = static fn(string $wert, string $text): string => '<label><input type="radio" name="quelle" value="' . esc_attr($wert) . '"' . checked($quelle, $wert, false) . '> ' . esc_html($text) . '</label>';
		$felder = '';
		if (!$neu) {
			$url = Dokumente::aufloesen($d);
			$felder .= '<p>' . $wahl('', __('unverändert lassen', 'ksv-km-meldeportal')) . ($url !== '' ? ' (<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html__('öffnen', 'ksv-km-meldeportal') . '</a>)' : '') . '</p>';
		}
		$felder .= '<p>' . $wahl(Dokumente::QUELLE_PDF, $neu ? __('PDF hochladen', 'ksv-km-meldeportal') : __('neues PDF hochladen', 'ksv-km-meldeportal')) . ' <input type="file" name="pdf" accept=".pdf" aria-label="' . esc_attr__('PDF-Datei', 'ksv-km-meldeportal') . '"></p>';
		$seiten = wp_dropdown_pages(['name' => 'page_id', 'show_option_none' => '—', 'option_none_value' => '0', 'selected' => $neu ? 0 : (int) ($d['page_id'] ?? 0), 'echo' => 0]);
		$felder .= '<p>' . $wahl(Dokumente::QUELLE_SEITE, __('Seite dieser Website', 'ksv-km-meldeportal')) . ' ' . $seiten . '</p>';
		$adresse = !$neu && $d['quelle'] === Dokumente::QUELLE_URL ? (string) $d['url'] : '';
		$felder .= '<p>' . $wahl(Dokumente::QUELLE_URL, __('Link', 'ksv-km-meldeportal')) . ' ' . self::input('url', $adresse, 'url', 'class="regular-text" placeholder="https://" aria-label="' . esc_attr__('Adresse', 'ksv-km-meldeportal') . '"') . '</p>';
		$row(__('Was soll sich öffnen?', 'ksv-km-meldeportal'), '<fieldset>' . $felder . '</fieldset>', __('Andere Dateien wie Excel zuerst in die Mediathek laden und ihre Adresse als Link eintragen.', 'ksv-km-meldeportal'));
		echo '</tbody></table>';
		submit_button($neu ? __('Hinzufügen', 'ksv-km-meldeportal') : __('Speichern', 'ksv-km-meldeportal'), 'primary', '', false);
		echo ' <a class="button" href="' . esc_url(self::url(['jahr' => $jahr])) . '">' . esc_html__('Abbrechen', 'ksv-km-meldeportal') . '</a>';
		echo '</form>';
		if (!$neu) {
			self::form_open('loeschen', 'class="kmm-infos-loeschen" data-kmm-gefahr="1" data-kmm-confirm="' . esc_attr__('Eintrag entfernen? Eine Datei bleibt in der Mediathek.', 'ksv-km-meldeportal') . '"');
			echo '<input type="hidden" name="jahr" value="' . (int) $jahr . '"><input type="hidden" name="id" value="' . (int) $d['id'] . '">';
			echo '<button class="button-link kmm-danger">' . esc_html__('Eintrag entfernen', 'ksv-km-meldeportal') . '</button></form>';
		}
		self::script();
	}

	/** Sparte nur bei passender Art zeigen; wer ein Feld ausfüllt, wählt damit die Quelle. */
	private static function script(): void {
		echo '<script>(function(){
var f=document.querySelector(".kmm-infos-form");if(!f){return;}
var sparte=f.querySelector(".kmm-infos-sparte"),typ=f.elements.typ;
function zeigen(){sparte.hidden=typ.value!=="' . esc_js(Dokumente::TYP_KATEGORIE) . '";}
typ.addEventListener("change",zeigen);zeigen();
["pdf","page_id","url"].forEach(function(n){
	var feld=f.elements[n];if(!feld){return;}
	feld.addEventListener("input",function(){feld.closest("p").querySelector("input[type=radio]").checked=true;});
});
})();</script>';
	}
}
