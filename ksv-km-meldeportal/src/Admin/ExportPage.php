<?php
/**
 * Backend: DAVID21-Export und PDF-Meldelisten, Export-Protokoll.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Admin;

use KSV\KMM\Application\ExportService;
use KSV\KMM\Application\LmKontrolle;
use KSV\KMM\Application\Meldephase;
use KSV\KMM\Auth\Rechte;
use KSV\KMM\Application\Pdf;
use KSV\KMM\Application\PdfMeldelisten;
use KSV\KMM\Http\Router;
use KSV\KMM\Infrastructure\RegelwerkLader;
use KSV\KMM\Infrastructure\Repository\AenderungRepository;
use KSV\KMM\Infrastructure\Repository\ExportRepository;
use KSV\KMM\Infrastructure\Repository\GruppeRepository;
use KSV\KMM\Infrastructure\Repository\MeldungRepository;
use KSV\KMM\Infrastructure\Repository\VereinRepository;
use KSV\KMM\Support\Clock;
use KSV\KMM\Support\Settings;

final class ExportPage extends AdminPage {

	public const SLUG = 'kmm-export';
	/** Sprungziel der Kontrolle „Nicht zur LM melden“. */
	public const ANKER_LM = 'kmm-lm-kontrolle';

	public static function handle_post(): void {
		if (!self::is_own_post()) {
			return;
		}
		if (!Rechte::darf_lesen()) {
			wp_die(esc_html__('Keine Berechtigung.', 'ksv-km-meldeportal'), '', ['response' => 403]);
		}
		check_admin_referer('kmm_' . self::SLUG);
		$sid = self::post_int('sportjahr_id');
		$nur_eingereicht = !self::post_bool('entwuerfe');
		try {
			if (self::action() === 'david') {
				Rechte::nur_admin();
				$format = self::post_str('format') === ExportService::FORMAT_CSV ? ExportService::FORMAT_CSV : ExportService::FORMAT_TXT;
				$aufteilung = self::post_str('aufteilung');
				$aufteilung = in_array($aufteilung, [ExportService::AUFTEILUNG_GESAMT, ExportService::AUFTEILUNG_VEREIN], true) ? $aufteilung : ExportService::AUFTEILUNG_ZIP;
				$vn = self::post_str('vn_nummer', 20);
				$r = (new ExportService())->david($sid, self::post_id_liste('disziplin_ids'), $nur_eingereicht, $format, $aufteilung, $vn !== '' ? $vn : null, self::post_bool('nur_unverarbeitet'));
				self::download($r['inhalt'], $r['dateiname'], $r['content_type']);
			}
			if (self::action() === 'lm_abhaken') {
				Rechte::nur_admin();
				LmKontrolle::abhaken($sid, self::post_str('stand', 64));
				self::redirect(__('Kontrolle „Nicht zur LM melden“ abgehakt.', 'ksv-km-meldeportal'), 'success', ['sportjahr' => $sid]);
			}
			if (self::action() === 'lm_oeffnen') {
				Rechte::nur_admin();
				LmKontrolle::zuruecknehmen($sid);
				self::redirect(__('Kontrolle „Nicht zur LM melden“ wieder geöffnet.', 'ksv-km-meldeportal'), 'success', ['sportjahr' => $sid]);
			}
			if (self::action() === 'pdf') {
				$umfang = self::post_str('umfang');
				$gruppierung = self::post_str('gruppierung') === PdfMeldelisten::GRUPPIERUNG_KLASSE ? PdfMeldelisten::GRUPPIERUNG_KLASSE : PdfMeldelisten::GRUPPIERUNG_VEREIN;
				$disziplin_ids = self::post_id_liste('pdf_disziplin_ids');
				$umfang = in_array($umfang, ['disziplin', 'gruppe'], true) ? $umfang : 'alle';
				if ($umfang === 'alle' && $disziplin_ids !== []) {
					$umfang = 'disziplin'; // Disziplinen angehakt, Auswahlknopf vergessen
				}
				$gruppe = self::post_str('gruppe');
				$r = (new PdfMeldelisten())->erzeugen($sid, $umfang, $disziplin_ids, $gruppe !== '' ? $gruppe : null, $gruppierung, $nur_eingereicht, self::post_vn_liste('vn_nummern'));
				self::download($r['inhalt'], $r['dateiname'], 'application/pdf');
			}
		} catch (\RuntimeException $e) {
			self::redirect($e->getMessage(), 'error', ['sportjahr' => $sid]);
		}
	}

	/**
	 * @return list<int>
	 */
	private static function post_id_liste(string $key): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce in handle_post geprüft.
		$roh = isset($_POST[ $key ]) && is_array($_POST[ $key ]) ? wp_unslash($_POST[ $key ]) : [];
		$out = [];
		foreach ($roh as $id) {
			$id = (int) $id;
			if ($id > 0 && !in_array($id, $out, true)) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * @return list<string>
	 */
	private static function post_vn_liste(string $key): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce in handle_post geprüft.
		$roh = isset($_POST[ $key ]) && is_array($_POST[ $key ]) ? wp_unslash($_POST[ $key ]) : [];
		$out = [];
		foreach ($roh as $vn) {
			$vn = sanitize_text_field((string) $vn);
			if ($vn !== '') {
				$out[] = substr($vn, 0, 20);
			}
		}
		return $out;
	}

	private static function download(string $inhalt, string $dateiname, string $content_type): never {
		nocache_headers();
		header('Content-Type: ' . $content_type);
		header('Content-Disposition: attachment; filename="' . $dateiname . '"');
		header('Content-Length: ' . strlen($inhalt));
		echo $inhalt; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public static function render(): void {
		if (!Rechte::darf_lesen()) {
			wp_die(esc_html__('Keine Berechtigung.', 'ksv-km-meldeportal'));
		}
		$admin = Rechte::ist_admin();
		$sportjahr = self::current_sportjahr();
		echo '<div class="wrap kmm-admin">';
		Menu::page_header($admin ? __('Meldelisten und Export', 'ksv-km-meldeportal') : __('PDF-Meldelisten', 'ksv-km-meldeportal'));
		self::show_notices();
		if ($sportjahr === null) {
			self::no_sportjahr_notice();
			echo '</div>';
			return;
		}
		$sid = (int) $sportjahr['id'];
		self::sportjahr_selector($sportjahr);

		$rw = RegelwerkLader::laden($sid);
		$disziplinen = [];
		$disziplinen_ohne_bogen = [];
		$zustaendige = Rechte::zustaendige($rw->disziplinen());
		$gruppen_codes = [];
		foreach ($zustaendige as $d) {
			$option = ['wert' => (string) $d->id, 'kennzahl' => $d->kennzahl, 'bezeichnung' => $d->bezeichnung];
			$disziplinen[] = $option;
			$gruppen_codes[ $d->gruppe ] = true;
			if (!$d->ist_bogen()) {
				$disziplinen_ohne_bogen[] = $option;
			}
		}
		$gruppen = [];
		foreach ((new GruppeRepository())->by_sportjahr($sid) as $g) {
			if ($admin || isset($gruppen_codes[ (string) $g['code'] ])) {
				$gruppen[ (string) $g['code'] ] = (string) $g['bezeichnung'];
			}
		}
		$meldungen = (new MeldungRepository())->by_sportjahr($sid);
		$eingereicht = count(array_filter($meldungen, static fn(array $m): bool => $m['status'] === MeldungRepository::STATUS_EINGEREICHT));
		$entwuerfe = count($meldungen) - $eingereicht;
		$s = Settings::all();

		echo '<p class="description">' . esc_html(sprintf(__('%d Vereine eingereicht, %d im Entwurf. Exportiert werden Meldungen mit Startrecht und ohne offenen Konflikt.', 'ksv-km-meldeportal'), $eingereicht, $entwuerfe)) . ($admin ? '' : ' ' . esc_html__('Als Referent sehen Sie nur Ihren Zuständigkeitsbereich.', 'ksv-km-meldeportal')) . '</p>';

		$vereine = ['' => __('– Verein wählen –', 'ksv-km-meldeportal')];
		foreach ((new VereinRepository())->all_nach_vn() as $v) {
			$vereine[ (string) $v['vn_nummer'] ] = $v['vn_nummer'] . ' ' . $v['name'];
		}

		if ($admin) {
		$lm_offen = self::render_lm_kontrolle($sportjahr);
		echo '<h2>' . esc_html__('Meldungen für die Auswertung (DAVID21)', 'ksv-km-meldeportal') . '</h2>';
		echo '<p class="description">' . esc_html__('Laut Anleitung zur KM-Durchführung: je Verein eine Datei „Meldungen-VN-XXX.txt“, Tab-getrennt (ANSI), Mannschaftsschützen mit Mannschaftsnummer gekennzeichnet. Ohne Bogen. Jeder Export wird mit Zeitstempel protokolliert.', 'ksv-km-meldeportal') . '</p>';
		self::form_open('david');
		echo '<input type="hidden" name="sportjahr_id" value="' . $sid . '">';
		echo '<table class="form-table">';
		echo '<tr><th>' . esc_html__('Dateien', 'ksv-km-meldeportal') . '</th><td>';
		echo '<label><input type="radio" name="aufteilung" value="' . esc_attr(ExportService::AUFTEILUNG_ZIP) . '" checked> ' . esc_html__('alle Vereine als ZIP, je Verein eine Datei', 'ksv-km-meldeportal') . '</label><br>';
		echo '<label><input type="radio" name="aufteilung" value="' . esc_attr(ExportService::AUFTEILUNG_VEREIN) . '"> ' . esc_html__('nur ein Verein (z. B. nach Nachmeldung)', 'ksv-km-meldeportal') . '</label> ' . self::select('vn_nummer', $vereine, '') . '<br>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<label><input type="radio" name="aufteilung" value="' . esc_attr(ExportService::AUFTEILUNG_GESAMT) . '"> ' . esc_html__('alle Vereine in einer Datei', 'ksv-km-meldeportal') . '</label></td></tr>';
		echo '<tr><th>' . esc_html__('Format', 'ksv-km-meldeportal') . '</th><td>';
		echo '<label><input type="radio" name="format" value="' . esc_attr(ExportService::FORMAT_TXT) . '" checked> ' . esc_html__('TXT mit Tab wie „Meldungen-VN-XXX“ (Windows-1252, ganze Ringe als 375,0)', 'ksv-km-meldeportal') . '</label><br>';
		echo '<label><input type="radio" name="format" value="' . esc_attr(ExportService::FORMAT_CSV) . '"> ' . esc_html(sprintf(__('laut Einstellungen: Trennzeichen „%s“, %s, ganze Ringe als %s, Verband = %s, Kopfzeile %s', 'ksv-km-meldeportal'), $s['csv_trennzeichen'] === 'tab' ? 'Tab' : $s['csv_trennzeichen'], $s['csv_zeichensatz'], $s['csv_ganze_ringe_format'] === 'komma_null' ? '375,0' : '375', $s['csv_verband_modus'], ($s['csv_kopfzeile'] ?? true) ? 'ja' : 'nein')) . '</label> <a href="' . esc_url(Menu::url(SettingsPage::SLUG)) . '">' . esc_html__('Einstellungen', 'ksv-km-meldeportal') . '</a></td></tr>';
		echo '<tr><th>' . esc_html__('Disziplinen', 'ksv-km-meldeportal') . '</th><td>';
		self::disziplin_auswahl('disziplin_ids', $disziplinen_ohne_bogen, [], [
			'leer'    => __('Alle Disziplinen – zum Auswählen aufklappen', 'ksv-km-meldeportal'),
			'eine'    => __('%d Disziplin ausgewählt', 'ksv-km-meldeportal'),
			'mehrere' => __('%d Disziplinen ausgewählt', 'ksv-km-meldeportal'),
		], true);
		echo '</td></tr>';
		echo '<tr><th></th><td>' . self::checkbox('entwuerfe', false, __('Entwürfe (nicht eingereichte Meldungen) einbeziehen', 'ksv-km-meldeportal')) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<tr><th></th><td>' . self::checkbox('nur_unverarbeitet', false, __('nur noch nicht verarbeitete Meldungen (Status „ungeprüft“)', 'ksv-km-meldeportal')) . '<p class="description">' . esc_html__('Für Nachträge: Bereits verarbeitete Meldungen fehlen dann in der Datei. Wird ein Mannschaftsschütze nachgemeldet, steht nur er drin; die Mannschaft in DAVID zusammenführen.', 'ksv-km-meldeportal') . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</table>';
		if ($lm_offen) {
			echo '<p class="kmm-warn">' . esc_html__('„Nicht zur LM melden“ ist noch nicht kontrolliert. Der Export geht trotzdem.', 'ksv-km-meldeportal') . ' <a href="#' . esc_attr(self::ANKER_LM) . '">' . esc_html__('Zur Kontrolle', 'ksv-km-meldeportal') . '</a></p>';
		}
		submit_button(__('Meldungen herunterladen', 'ksv-km-meldeportal'), 'primary', 'submit', false);
		echo '</form>';
		}

		echo '<h2>' . esc_html__('PDF-Meldelisten', 'ksv-km-meldeportal') . '</h2>';
		if (!Pdf::verfuegbar()) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__('Die PDF-Bibliothek (mPDF) fehlt. Bitte das Plugin mit vendor/ ausliefern.', 'ksv-km-meldeportal') . '</p></div>';
		}
		self::form_open('pdf');
		echo '<input type="hidden" name="sportjahr_id" value="' . $sid . '">';
		echo '<table class="form-table">';
		echo '<tr><th>' . esc_html__('Umfang', 'ksv-km-meldeportal') . '</th><td>';
		echo '<label><input type="radio" name="umfang" value="alle" checked> ' . esc_html($admin ? __('alle Disziplinen', 'ksv-km-meldeportal') : __('alle Disziplinen meines Bereichs', 'ksv-km-meldeportal')) . '</label><br>';
		echo '<label><input type="radio" name="umfang" value="gruppe"> ' . esc_html__('Wettbewerbsgruppe', 'ksv-km-meldeportal') . '</label> ' . self::select('gruppe', $gruppen, 'freihand') . '<br>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<label><input type="radio" name="umfang" value="disziplin"> ' . esc_html__('ausgewählte Disziplinen', 'ksv-km-meldeportal') . '</label>';
		self::disziplin_auswahl('pdf_disziplin_ids', $disziplinen, [], [
			'leer'    => __('Disziplinen auswählen – aufklappen', 'ksv-km-meldeportal'),
			'eine'    => __('%d Disziplin ausgewählt', 'ksv-km-meldeportal'),
			'mehrere' => __('%d Disziplinen ausgewählt', 'ksv-km-meldeportal'),
		], true);
		echo '<p class="description">' . esc_html__('Jede Disziplin beginnt auf einer neuen Seite. Bogen ist enthalten.', 'ksv-km-meldeportal') . '</p></td></tr>';
		echo '<tr><th><label for="kmm-pdf-vereine">' . esc_html__('Vereine', 'ksv-km-meldeportal') . '</label></th><td><select name="vn_nummern[]" id="kmm-pdf-vereine" multiple size="6" style="min-width:22em">';
		foreach ($vereine as $vn => $label) {
			if ($vn !== '') {
				echo '<option value="' . esc_attr((string) $vn) . '">' . esc_html((string) $label) . '</option>';
			}
		}
		echo '</select><p class="description">' . esc_html__('Nichts ausgewählt = alle Vereine. Mehrere mit Strg (Mac: Cmd) anklicken.', 'ksv-km-meldeportal') . '</p></td></tr>';
		echo '<tr><th>' . esc_html__('Gruppierung', 'ksv-km-meldeportal') . '</th><td><label><input type="radio" name="gruppierung" value="verein" checked> ' . esc_html__('nach Verein', 'ksv-km-meldeportal') . '</label> &nbsp; <label><input type="radio" name="gruppierung" value="klasse"> ' . esc_html__('nach Startklasse', 'ksv-km-meldeportal') . '</label><p class="description">' . esc_html__('Innerhalb alphabetisch nach Name. Startklasse mit eigentlicher Klasse in Klammern, Mannschaftsnummern.', 'ksv-km-meldeportal') . '</p></td></tr>';
		echo '<tr><th></th><td>' . self::checkbox('entwuerfe', false, __('Entwürfe einbeziehen (in der Liste gekennzeichnet)', 'ksv-km-meldeportal')) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</table>';
		submit_button(__('PDF herunterladen', 'ksv-km-meldeportal'), 'primary', 'submit', false);
		echo '</form>';
		self::disziplin_auswahl_script();
		echo '<script>(function(){var c=document.querySelector(\'input[name="pdf_disziplin_ids[]"]\');var box=c?c.closest(".kmm-dis-auswahl"):null;if(!box){return;}box.addEventListener("change",function(){if(box.querySelector("input[type=checkbox]:checked")){var r=document.querySelector(\'input[name="umfang"][value="disziplin"]\');if(r){r.checked=true;}}});})();</script>';

		if (!$admin) {
			echo '</div>';
			return;
		}
		self::render_aenderungen($sid);

		echo '<h2>' . esc_html__('Bisherige Exporte', 'ksv-km-meldeportal') . '</h2>';
		$exporte = (new ExportRepository())->by_sportjahr($sid);
		if ($exporte === []) {
			echo '<p>' . esc_html__('Noch kein Export.', 'ksv-km-meldeportal') . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Zeitpunkt', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Typ', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Datei', 'ksv-km-meldeportal') . '</th><th class="r">' . esc_html__('Zeilen', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Durch', 'ksv-km-meldeportal') . '</th></tr></thead><tbody>';
			foreach ($exporte as $e) {
				$user = $e['erstellt_von'] !== null ? get_userdata((int) $e['erstellt_von']) : null;
				echo '<tr><td>' . esc_html(Clock::format_local($e['erstellt_am'], 'd.m.Y H:i:s')) . '</td><td>' . esc_html(match ((string) $e['typ']) { ExportService::TYP_DAVID => 'DAVID21 gesamt', ExportService::TYP_DAVID_VEREIN => 'DAVID21 ein Verein', ExportService::TYP_DAVID_NACHTRAG => 'DAVID21 Nachtrag', default => 'PDF-Liste' }) . '</td><td><code>' . esc_html((string) $e['dateiname']) . '</code></td><td class="r">' . (int) $e['zeilen'] . '</td><td>' . esc_html($user instanceof \WP_User ? $user->display_name : '') . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	/**
	 * Kontrolle des Hakens „Nicht zur LM melden“ vor dem Export: je Verein, wer nicht zur
	 * Landesmeisterschaft weitergemeldet wird, und der Vermerk „kontrolliert“. Sperrt nichts.
	 *
	 * @param array<string, mixed> $sportjahr
	 * @return bool Kontrolle steht noch aus
	 */
	private static function render_lm_kontrolle(array $sportjahr): bool {
		$sid = (int) $sportjahr['id'];
		$k = LmKontrolle::pruefen($sid);
		echo '<h2 id="' . esc_attr(self::ANKER_LM) . '">' . esc_html__('Vor dem Export: „Nicht zur Landesmeisterschaft melden“ kontrollieren', 'ksv-km-meldeportal') . '</h2>';
		if ($k['gesamt'] === 0) {
			echo '<p class="description">' . esc_html__('Noch keine eingereichten Meldungen.', 'ksv-km-meldeportal') . '</p>';
			return false;
		}
		$status = Meldephase::pruefen($sportjahr)['status'];
		$abgeschlossen = $status === 'abgeschlossen';
		$vermerk = $k['vermerk'] !== null ? sprintf(__('am %1$s durch %2$s', 'ksv-km-meldeportal'), Clock::format_local($k['vermerk']['am']), $k['vermerk']['von']) : '';
		if ($k['erledigt']) {
			$text = sprintf(__('Kontrolliert %s. Seitdem hat sich nichts geändert.', 'ksv-km-meldeportal'), $vermerk);
		} elseif ($k['vermerk'] !== null) {
			$text = sprintf(__('Zuletzt kontrolliert %s. Seitdem haben sich Meldungen oder Haken geändert, bitte noch einmal ansehen.', 'ksv-km-meldeportal'), $vermerk);
		} else {
			$text = __('Noch nicht kontrolliert. Bitte prüfen, ob der Haken überall richtig gesetzt ist.', 'ksv-km-meldeportal');
		}
		if (!$k['erledigt'] && $status !== 'geschlossen' && !$abgeschlossen) {
			$text .= ' ' . __('Sinnvoll ist das erst nach Meldeschluss, wenn alle Teilnehmer erfasst sind.', 'ksv-km-meldeportal');
		}
		echo '<div class="notice notice-' . ($k['erledigt'] ? 'success' : 'warning') . ' inline"><p>' . esc_html($text) . '</p></div>';
		if (!(bool) \KSV\KMM\Support\Settings::get('nicht_meldung_sichtbar')) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__('Das Feld „Nicht zur LM melden“ ist zurzeit ausgeblendet. Weder die Vereine noch Sie können es unter „Bearbeiten“ setzen.', 'ksv-km-meldeportal') . ' <a href="' . esc_url(Menu::url(SettingsPage::SLUG)) . '">' . esc_html__('In den Einstellungen einblenden', 'ksv-km-meldeportal') . '</a></p></div>';
		}

		$ids = [];
		foreach ((new VereinRepository())->all() as $v) {
			$ids[ (string) $v['vn_nummer'] ] = (int) $v['id'];
		}
		echo '<details' . ($k['erledigt'] ? '' : ' open') . '><summary>' . esc_html(sprintf(__('%1$d von %2$d Meldungen haben den Haken und werden nicht weitergemeldet', 'ksv-km-meldeportal'), $k['markiert'], $k['gesamt'])) . '</summary>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Verein', 'ksv-km-meldeportal') . '</th><th class="r">' . esc_html__('Meldungen', 'ksv-km-meldeportal') . '</th><th class="r">' . esc_html__('Nicht zur LM', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Starter mit Haken', 'ksv-km-meldeportal') . '</th><th></th></tr></thead><tbody>';
		foreach ($k['vereine'] as $v) {
			$starter = array_map(static fn(\KSV\KMM\Domain\Export\Meldezeile $z): string => esc_html($z->nachname . ', ' . $z->vorname) . ' <small>' . esc_html($z->kennzahl . ' ' . $z->disziplin) . '</small>', $v['markiert']);
			echo '<tr><td>' . esc_html($v['vn'] . ' ' . $v['name']) . '</td><td class="r">' . (int) $v['gesamt'] . '</td><td class="r">' . count($v['markiert']) . '</td><td>' . ($starter !== [] ? implode('<br>', $starter) : esc_html__('kein Haken gesetzt', 'ksv-km-meldeportal')) . '</td><td class="kmm-nowrap">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if (!$abgeschlossen && isset($ids[ $v['vn'] ])) {
				echo '<a class="button button-small" href="' . esc_url(add_query_arg('sportjahr', $sid, Router::url('admin/' . $ids[ $v['vn'] ]))) . '">' . esc_html__('Bearbeiten', 'ksv-km-meldeportal') . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></details>';

		if (!$abgeschlossen) {
			self::form_open($k['erledigt'] ? 'lm_oeffnen' : 'lm_abhaken');
			echo '<input type="hidden" name="sportjahr_id" value="' . $sid . '"><input type="hidden" name="stand" value="' . esc_attr($k['stand']) . '"><p>';
			submit_button($k['erledigt'] ? __('Kontrolle wieder öffnen', 'ksv-km-meldeportal') : __('Kontrolliert, alles richtig gesetzt', 'ksv-km-meldeportal'), 'secondary', 'submit', false);
			echo '</p></form>';
		}
		return !$k['erledigt'] && !$abgeschlossen;
	}

	/**
	 * Änderungen nach Meldeschluss seit dem letzten DAVID21-Export (Konzept 12.2): Nach-,
	 * Ab- und Ummeldungen, Statusänderungen, die im Wettkampfprogramm nachgezogen werden müssen.
	 */
	private static function render_aenderungen(int $sid): void {
		$letzter = (new ExportRepository())->letzter($sid, ExportService::TYP_DAVID);
		$aenderungen = (new AenderungRepository())->seit($sid, $letzter !== null ? (string) $letzter['erstellt_am'] : null);
		echo '<h2>' . esc_html__('Änderungen seit dem letzten DAVID21-Export', 'ksv-km-meldeportal') . '</h2>';
		if ($letzter === null) {
			echo '<p class="description">' . esc_html__('Noch kein DAVID21-Export; es werden alle Änderungen nach Meldeschluss angezeigt.', 'ksv-km-meldeportal') . '</p>';
		} else {
			echo '<p class="description">' . esc_html(sprintf(__('Letzter DAVID21-Export: %s (%s).', 'ksv-km-meldeportal'), Clock::format_local($letzter['erstellt_am'], 'd.m.Y H:i:s'), (string) $letzter['dateiname'])) . '</p>';
		}
		if ($aenderungen === []) {
			echo '<p>' . esc_html__('Keine Änderungen.', 'ksv-km-meldeportal') . '</p>';
			return;
		}
		$vereine = [];
		foreach ((new VereinRepository())->all() as $v) {
			$vereine[ (int) $v['id'] ] = (string) $v['name'];
		}
		$typen = [
			\KSV\KMM\Domain\AenderungTyp::STATUS      => __('Status', 'ksv-km-meldeportal'),
			\KSV\KMM\Domain\AenderungTyp::ABMELDUNG   => __('Abmeldung', 'ksv-km-meldeportal'),
			\KSV\KMM\Domain\AenderungTyp::NACHMELDUNG => __('Nachmeldung', 'ksv-km-meldeportal'),
			\KSV\KMM\Domain\AenderungTyp::KORREKTUR   => __('Korrektur', 'ksv-km-meldeportal'),
			\KSV\KMM\Domain\AenderungTyp::MANNSCHAFT  => __('Mannschaft', 'ksv-km-meldeportal'),
			\KSV\KMM\Domain\AenderungTyp::STARTPLAN   => __('Startplan', 'ksv-km-meldeportal'),
			\KSV\KMM\Domain\AenderungTyp::REGEL       => __('Regeländerung', 'ksv-km-meldeportal'),
		];
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Zeitpunkt', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Verein', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Art', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Änderung', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Sammelmail', 'ksv-km-meldeportal') . '</th></tr></thead><tbody>';
		foreach ($aenderungen as $a) {
			echo '<tr><td>' . esc_html(Clock::format_local($a['erstellt_am'], 'd.m.Y H:i')) . '</td><td>' . esc_html($vereine[ (int) $a['verein_id'] ] ?? ('#' . (int) $a['verein_id'])) . '</td><td>' . esc_html($typen[ (string) $a['typ'] ] ?? (string) $a['typ']) . '</td><td>' . esc_html((string) $a['text']) . '</td><td>' . esc_html($a['versendet_am'] !== null ? Clock::format_local($a['versendet_am'], 'd.m.Y H:i') : __('offen', 'ksv-km-meldeportal')) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html(sprintf(__('%d Änderungen. Nach einem neuen DAVID21-Export beginnt die Liste leer.', 'ksv-km-meldeportal'), count($aenderungen))) . '</p>';
	}
}
