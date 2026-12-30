<?php
/**
 * Backend: Sportjahre anlegen, bearbeiten, aktivieren, kopieren, löschen.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Admin;

use KSV\KMM\Application\Abschluss;
use KSV\KMM\Application\Ergebnisse\Testjahr;
use KSV\KMM\Application\SportjahrService;
use KSV\KMM\Infrastructure\Repository\SportjahrRepository;
use KSV\KMM\Support\Clock;

final class SportjahrePage extends AdminPage {

	public const SLUG = 'kmm-sportjahre';

	public static function handle_post(): void {
		if (!self::is_own_post()) {
			return;
		}
		self::verify();
		$service = new SportjahrService();
		try {
			switch (self::action()) {
				case 'anlegen':
					$jahr = self::post_int('jahr');
					if ($jahr < 2000 || $jahr > 2100) {
						self::redirect(__('Bitte ein gültiges Jahr angeben.', 'ksv-km-meldeportal'), 'error');
					}
					$id = $service->anlegen($jahr, self::post_bool('mit_seed'), self::post_str('bezeichnung'));
					self::redirect(sprintf(__('Sportjahr %d angelegt.', 'ksv-km-meldeportal'), $jahr), 'success', ['edit' => $id]);
				case 'speichern':
					$id = self::post_int('id');
					$service->speichern($id, [
						'bezeichnung'    => self::post_str('bezeichnung', 100),
						'meldung_beginn' => Clock::local_to_utc(self::post_str('meldung_beginn')),
						'meldeschluss'   => Clock::local_to_utc(self::post_str('meldeschluss')),
						'erinnerung_am'  => Clock::local_to_utc(self::post_str('erinnerung_am')),
						'push_meldebeginn' => self::post_bool('push_meldebeginn'),
						'push_erinnerung'  => self::post_bool('push_erinnerung'),
					]);
					self::redirect(__('Sportjahr gespeichert.', 'ksv-km-meldeportal'));
				case 'aktivieren':
					$service->aktivieren(self::post_int('id'));
					self::redirect(__('Sportjahr aktiviert.', 'ksv-km-meldeportal'));
				case 'kopieren':
					$ziel = self::post_int('ziel_jahr');
					$neu = $service->kopieren(self::post_int('id'), $ziel);
					self::redirect(sprintf(__('Sportjahr %d als Kopie angelegt. Höhermeldungen wurden nicht übernommen.', 'ksv-km-meldeportal'), $ziel), 'success', ['edit' => $neu]);
				case 'loeschen':
					$service->loeschen(self::post_int('id'));
					self::redirect(__('Sportjahr gelöscht.', 'ksv-km-meldeportal'));
				case 'abschliessen':
					$r = (new Abschluss())->abschliessen(self::post_int('id'), self::post_bool('anonymisieren'));
					$text = __('Sportjahr abgeschlossen.', 'ksv-km-meldeportal');
					if ($r['anonymisiert'] !== []) {
						$text .= ' ' . sprintf(__('%d Meldungen anonymisiert.', 'ksv-km-meldeportal'), (int) ($r['anonymisiert']['einzelmeldung'] ?? 0));
					}
					if ((int) $r['schuetzen_geloescht'] > 0) {
						$text .= ' ' . sprintf(__('%d Schützen ohne Meldung aus den Vereinslisten gelöscht.', 'ksv-km-meldeportal'), (int) $r['schuetzen_geloescht']);
					}
					$text .= ' ' . ($r['sicherung'] !== '' ? sprintf(__('Sicherung: %s', 'ksv-km-meldeportal'), $r['sicherung']) : __('Achtung: Die Sicherung konnte nicht geschrieben werden.', 'ksv-km-meldeportal'));
					self::redirect($text, $r['sicherung'] !== '' ? 'success' : 'warning', ['abschluss' => self::post_int('id')]);
				case 'anonymisieren':
					$r = (new Abschluss())->nachtraeglich_anonymisieren(self::post_int('id'));
					self::redirect(sprintf(__('%d Meldungen anonymisiert.', 'ksv-km-meldeportal'), (int) ($r['einzelmeldung'] ?? 0)), 'success', ['abschluss' => self::post_int('id')]);
				case 'oeffnen':
					(new Abschluss())->oeffnen(self::post_int('id'));
					self::redirect(__('Sportjahr wieder geöffnet.', 'ksv-km-meldeportal'), 'success', ['abschluss' => self::post_int('id')]);
				case 'testjahr_entfernen':
					$r = (new Testjahr())->entfernen(self::post_int('sportjahr_id'), self::post_str('bestaetigung', 10));
					self::redirect(sprintf(__('Testjahr entfernt. Sicherung: %s', 'ksv-km-meldeportal'), $r['sicherung']));
			}
		} catch (\RuntimeException | \InvalidArgumentException $e) {
			self::redirect($e->getMessage(), 'error');
		}
	}

	public static function render(): void {
		self::require_manage();
		$repo = new SportjahrRepository();
		$all = $repo->all();
		$edit_id = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
		$edit = $edit_id > 0 ? $repo->find($edit_id) : null;

		echo '<div class="wrap kmm-admin">';
		Menu::page_header(__('Sportjahre', 'ksv-km-meldeportal'));
		self::show_notices();

		$aktiv = $repo->aktiv();
		if ($aktiv !== null && $aktiv['erinnerung_am'] === null && $aktiv['abgeschlossen_am'] === null) {
			echo '<div class="notice notice-warning"><p>' . esc_html(sprintf(__('Für das aktive Sportjahr %d ist kein Erinnerungszeitpunkt eingetragen. Ohne ihn gibt es keine Erinnerungsmail und keine Push-Nachricht „Meldeschluss naht“.', 'ksv-km-meldeportal'), (int) $aktiv['jahr'])) . '</p></div>';
		}

		if ($edit !== null) {
			self::render_edit_form($edit);
		}
		$abschluss_id = isset($_GET['abschluss']) ? (int) $_GET['abschluss'] : 0;
		$abschluss = $abschluss_id > 0 ? $repo->find($abschluss_id) : null;
		if ($abschluss !== null) {
			self::render_abschluss($abschluss);
		}

		echo '<h2>' . esc_html__('Vorhandene Sportjahre', 'ksv-km-meldeportal') . '</h2>';
		if ($all === []) {
			echo '<p>' . esc_html__('Noch kein Sportjahr angelegt.', 'ksv-km-meldeportal') . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr>';
			foreach ([__('Jahr', 'ksv-km-meldeportal'), __('Bezeichnung', 'ksv-km-meldeportal'), __('Meldebeginn', 'ksv-km-meldeportal'), __('Meldeschluss', 'ksv-km-meldeportal'), __('Erinnerung', 'ksv-km-meldeportal'), __('Status', 'ksv-km-meldeportal'), __('Aktionen', 'ksv-km-meldeportal')] as $h) {
				echo '<th>' . esc_html($h) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ($all as $row) {
				$id = (int) $row['id'];
				echo '<tr>';
				echo '<td><strong>' . (int) $row['jahr'] . '</strong></td>';
				echo '<td>' . esc_html((string) $row['bezeichnung']) . '</td>';
				echo '<td>' . esc_html(Clock::format_local($row['meldung_beginn'])) . '</td>';
				echo '<td>' . esc_html(Clock::format_local($row['meldeschluss'])) . '</td>';
				echo '<td>' . esc_html(Clock::format_local($row['erinnerung_am'])) . ($row['erinnerung_gesendet_am'] ? ' ✔' : '') . '</td>';
				$status = [];
				if ($row['ist_aktiv']) {
					$status[] = '<span class="kmm-ok">' . esc_html__('aktiv', 'ksv-km-meldeportal') . '</span>';
				}
				if ($row['abgeschlossen_am'] !== null) {
					$status[] = '<span class="kmm-badge kmm-badge-verarbeitet">' . esc_html__('abgeschlossen', 'ksv-km-meldeportal') . '</span>';
				}
				if ($row['anonymisiert_am'] !== null) {
					$status[] = '<span class="kmm-badge">' . esc_html__('anonymisiert', 'ksv-km-meldeportal') . '</span>';
				}
				echo '<td>' . implode(' ', $status) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td class="kmm-actions">';
				echo '<a class="button button-small" href="' . esc_url(self::url(['edit' => $id])) . '">' . esc_html__('Bearbeiten', 'ksv-km-meldeportal') . '</a> ';
				echo '<a class="button button-small" href="' . esc_url(Menu::url(StammdatenPage::SLUG, ['sportjahr' => $id])) . '">' . esc_html__('Disziplinen und Regeln', 'ksv-km-meldeportal') . '</a> ';
				if (!$row['ist_aktiv']) {
					self::form_open('aktivieren', 'class="kmm-inline-form"');
					echo '<input type="hidden" name="id" value="' . $id . '">';
					submit_button(__('Aktivieren', 'ksv-km-meldeportal'), 'small', 'submit', false);
					echo '</form> ';
				}
				self::form_open('kopieren', 'class="kmm-inline-form"');
				echo '<input type="hidden" name="id" value="' . $id . '">';
				echo '<input type="number" name="ziel_jahr" value="' . ((int) $row['jahr'] + 1) . '" min="2000" max="2100" style="width:5em"> ';
				submit_button(__('Kopieren nach', 'ksv-km-meldeportal'), 'small', 'submit', false);
				echo '</form> ';
				echo '<a class="button button-small" href="' . esc_url(self::url(['abschluss' => $id])) . '">' . esc_html($row['abgeschlossen_am'] !== null ? __('Abschluss', 'ksv-km-meldeportal') : __('Abschließen', 'ksv-km-meldeportal')) . '</a> ';
				self::form_open('loeschen', 'class="kmm-inline-form" data-kmm-confirm="' . esc_attr(__('Sportjahr mit allen Stammdaten löschen?', 'ksv-km-meldeportal')) . '" data-kmm-gefahr="1"');
				echo '<input type="hidden" name="id" value="' . $id . '">';
				submit_button(__('Löschen', 'ksv-km-meldeportal'), 'small kmm-danger', 'submit', false);
				echo '</form>';
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__('Neues Sportjahr', 'ksv-km-meldeportal') . '</h2>';
		self::form_open('anlegen');
		echo '<table class="form-table"><tr><th><label for="kmm-jahr">' . esc_html__('Jahr', 'ksv-km-meldeportal') . '</label></th><td>';
		$vorschlag = $all !== [] ? (int) $all[0]['jahr'] + 1 : (int) gmdate('Y') + 1;
		echo self::input('jahr', $vorschlag, 'number', 'id="kmm-jahr" min="2000" max="2100" required'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p class="description">' . esc_html__('Das Sportjahr bestimmt das Alter: Alter = Sportjahr − Geburtsjahr.', 'ksv-km-meldeportal') . '</p></td></tr>';
		echo '<tr><th><label for="kmm-bez">' . esc_html__('Bezeichnung', 'ksv-km-meldeportal') . '</label></th><td>' . self::input('bezeichnung', '', 'text', 'id="kmm-bez" class="regular-text" placeholder="KM ' . $vorschlag . '"') . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<tr><th>' . esc_html__('Klassensatz', 'ksv-km-meldeportal') . '</th><td>' . self::checkbox('mit_seed', true, __('Wettbewerbsgruppen, Klassen und Standardtarife nach Konzept einspielen', 'ksv-km-meldeportal')) . '<p class="description">' . esc_html__('Für ein Folgejahr besser „Kopieren nach“ verwenden, damit Disziplinen und Regeln mitkommen.', 'ksv-km-meldeportal') . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</table>';
		submit_button(__('Sportjahr anlegen', 'ksv-km-meldeportal'));
		echo '</form>';
		self::testjahr();
		echo '</div>';
	}

	private static function testjahr(): void {
		$kandidaten = Testjahr::kandidaten();
		if ($kandidaten === []) {
			return;
		}
		$t = new Testjahr();
		foreach ($kandidaten as $sj) {
			$n = $t->zaehlen((int) $sj['id']);
			echo '<div class="kmm-phase"><h2>' . esc_html(sprintf(__('Testjahr entfernen: %s', 'ksv-km-meldeportal'), (string) $sj['bezeichnung'])) . '</h2>';
			echo '<p>' . esc_html(sprintf(__('Entfernt das Sportjahr mit allen Meldungen, Wettkampftagen, Buchungen, Belegen, Zugängen und dem Protokoll dieses Jahres sowie Schützen, die nur hier vorkommen. Die Ergebnis-Dateien im Ordner km_%d bleiben unberührt. Vorher wird alles als JSON in den geschützten Archivordner gesichert.', 'ksv-km-meldeportal'), (int) $sj['jahr'])) . '</p>';
			$teile = [];
			foreach ($n as $tabelle => $anzahl) {
				if ($anzahl > 0) {
					$teile[] = $tabelle . ': ' . $anzahl;
				}
			}
			echo '<p class="description">' . esc_html(implode(' · ', $teile)) . '</p>';
			self::form_open('testjahr_entfernen');
			echo '<input type="hidden" name="sportjahr_id" value="' . (int) $sj['id'] . '">';
			echo '<label>' . esc_html(sprintf(__('Zur Bestätigung das Jahr %d eintippen:', 'ksv-km-meldeportal'), (int) $sj['jahr'])) . ' <input type="text" name="bestaetigung" size="6" autocomplete="off" required></label> ';
			submit_button(__('Testjahr endgültig entfernen', 'ksv-km-meldeportal'), 'delete', '', false);
			echo '</form></div>';
		}
	}

	/**
	 * Abschluss des Sportjahres mit Anonymisierung (Konzept 7.4).
	 *
	 * @param array<string, mixed> $row
	 */
	private static function render_abschluss(array $row): void {
		$id = (int) $row['id'];
		$service = new Abschluss();
		$p = $service->pruefen($id);
		echo '<h2>' . esc_html(sprintf(__('Sportjahr %d abschließen', 'ksv-km-meldeportal'), (int) $row['jahr'])) . '</h2>';
		echo '<div class="kmm-phase">';
		echo '<p>' . esc_html(sprintf(__('%1$d eingereichte Meldungen mit %2$d Startern.', 'ksv-km-meldeportal'), (int) $p['meldungen'], (int) $p['starter'])) . '</p>';
		$frist = (int) \KSV\KMM\Support\Settings::get('schuetzen_loeschfrist_jahre');
		echo '<p class="description">' . esc_html__('Der Abschluss schließt das Sportjahr: keine Änderungen mehr, Zugangslinks der Vereine werden ungültig, veröffentlichte Startpläne werden ausgeblendet. Mit der Anonymisierung werden zusätzlich Name, Vorname, Geburtsdatum, Mitgliedsnummer und Ansprechpartner aus den Meldungen, dem Änderungsprotokoll und dem Systemprotokoll dieses Jahres entfernt. Erhalten bleiben Verein, Disziplin, Klasse, Geschlecht, Mannschaft und Startgeld – die Statistik über die Jahre bleibt also möglich. Die Schützenlisten der Vereine werden nicht anonymisiert – sie bleiben für die Folgejahre bestehen.', 'ksv-km-meldeportal') . '</p>';
		echo '<p class="description">' . esc_html__('Vor dem Abschluss wird eine vollständige Sicherung aller Daten dieses Sportjahres als JSON-Datei in einem geschützten Ordner unter uploads/ abgelegt.', 'ksv-km-meldeportal') . ' <code>' . esc_html(Abschluss::ORDNER) . '/</code></p>';
		if ($frist > 0) {
			echo '<p class="description">' . esc_html(sprintf(__('Außerdem werden Schützen aus den Vereinslisten gelöscht, die seit %d Sportjahren nicht gemeldet wurden. Wer noch an einer Meldung hängt, bleibt erhalten. Die Frist steht in den Einstellungen.', 'ksv-km-meldeportal'), $frist)) . '</p>';
		}
		if ($p['hinweise'] !== []) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__('Vor dem Abschluss prüfen:', 'ksv-km-meldeportal') . '</strong></p><ul class="kmm-liste-kompakt">';
			foreach ($p['hinweise'] as $h) {
				echo '<li>' . esc_html($h) . '</li>';
			}
			echo '</ul></div>';
		}
		if ($row['abgeschlossen_am'] === null) {
			self::form_open('abschliessen', 'data-kmm-confirm="' . esc_attr(__('Sportjahr wirklich abschließen? Die Anonymisierung lässt sich nicht rückgängig machen.', 'ksv-km-meldeportal')) . '" data-kmm-gefahr="1" data-kmm-eingabe="' . (int) $row['jahr'] . '"');
			echo '<input type="hidden" name="id" value="' . $id . '">';
			echo '<p>' . self::checkbox('anonymisieren', true, __('Meldungen sofort anonymisieren (empfohlen)', 'ksv-km-meldeportal')) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			submit_button(__('Sportjahr abschließen', 'ksv-km-meldeportal'), 'primary', 'submit', false);
			echo '</form>';
		} else {
			echo '<p><strong>' . esc_html(sprintf(__('Abgeschlossen am %s.', 'ksv-km-meldeportal'), Clock::format_local((string) $row['abgeschlossen_am']))) . '</strong>';
			if ($row['anonymisiert_am'] !== null) {
				echo ' ' . esc_html(sprintf(__('Anonymisiert am %s.', 'ksv-km-meldeportal'), Clock::format_local((string) $row['anonymisiert_am'])));
			}
			if ((string) $row['abschluss_backup'] !== '') {
				echo ' ' . esc_html(sprintf(__('Sicherung: %s', 'ksv-km-meldeportal'), (string) $row['abschluss_backup']));
			}
			echo '</p>';
			if ($row['anonymisiert_am'] === null) {
				self::form_open('anonymisieren', 'class="kmm-inline-form" data-kmm-confirm="' . esc_attr(__('Meldungen jetzt anonymisieren? Das lässt sich nicht rückgängig machen.', 'ksv-km-meldeportal')) . '" data-kmm-gefahr="1" data-kmm-eingabe="' . (int) $row['jahr'] . '"');
				echo '<input type="hidden" name="id" value="' . $id . '">';
				submit_button(__('Jetzt anonymisieren', 'ksv-km-meldeportal'), 'primary', 'submit', false);
				echo '</form> ';
				self::form_open('oeffnen', 'class="kmm-inline-form"');
				echo '<input type="hidden" name="id" value="' . $id . '">';
				submit_button(__('Abschluss zurücknehmen', 'ksv-km-meldeportal'), 'secondary', 'submit', false);
				echo '</form>';
			}
		}
		echo '</div>';
	}

	/**
	 * Schalter des App-Moduls (API-Vertrag 3.3): Push bei Meldebeginn und zur Erinnerung.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function render_app_push(array $row): void {
		$zeilen = [
			'push_meldebeginn' => [__('Push bei Meldebeginn', 'ksv-km-meldeportal'), 'app_meldung_offen_am', __('App-Nachricht „Meldeportal geöffnet“, sobald der Meldebeginn erreicht ist.', 'ksv-km-meldeportal')],
			'push_erinnerung'  => [__('Push zur Erinnerung', 'ksv-km-meldeportal'), 'app_erinnerung_am', __('App-Nachricht „Meldeschluss naht“ zum Erinnerungszeitpunkt (derselbe wie für die Erinnerungsmail).', 'ksv-km-meldeportal')],
		];
		foreach ($zeilen as $feld => [$label, $vermerk, $beschreibung]) {
			$an = !array_key_exists($feld, $row) || (bool) $row[ $feld ];
			echo '<tr><th>' . esc_html($label) . '</th><td>' . self::checkbox($feld, $an, $beschreibung); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if (($row[ $vermerk ] ?? null) !== null) {
				echo '<p class="description">' . esc_html(sprintf(__('Gesendet am %s.', 'ksv-km-meldeportal'), Clock::format_local((string) $row[ $vermerk ]))) . '</p>';
			}
			if ($feld === 'push_erinnerung' && $row['erinnerung_am'] === null) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__('Kein Erinnerungszeitpunkt eingetragen: Es wird weder eine Erinnerungsmail noch eine Push-Nachricht „Meldeschluss naht“ gesendet.', 'ksv-km-meldeportal') . '</p></div>';
			}
			echo '</td></tr>';
		}
		echo '<tr><td colspan="2"><p class="description">' . esc_html__('Push-Nachrichten gehen über den KSV App Connector an die App „KSV Fallingbostel“, nur für das aktive Sportjahr und je Sportjahr nur einmal. Liegt ein Zeitpunkt schon mehr als 24 Stunden zurück, wird nichts nachgeholt.', 'ksv-km-meldeportal') . '</p></td></tr>';
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function render_edit_form(array $row): void {
		echo '<h2>' . sprintf(esc_html__('Sportjahr %d bearbeiten', 'ksv-km-meldeportal'), (int) $row['jahr']) . '</h2>';
		self::form_open('speichern');
		echo '<input type="hidden" name="id" value="' . (int) $row['id'] . '">';
		echo '<table class="form-table">';
		echo '<tr><th>' . esc_html__('Bezeichnung', 'ksv-km-meldeportal') . '</th><td>' . self::input('bezeichnung', $row['bezeichnung'], 'text', 'class="regular-text"') . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		foreach (['meldung_beginn' => __('Meldebeginn', 'ksv-km-meldeportal'), 'meldeschluss' => __('Meldeschluss', 'ksv-km-meldeportal'), 'erinnerung_am' => __('Erinnerungsmail am', 'ksv-km-meldeportal')] as $field => $label) {
			echo '<tr><th>' . esc_html($label) . '</th><td>' . self::input($field, Clock::utc_to_local_input($row[ $field ]), 'datetime-local') . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		self::render_app_push($row);
		echo '</table>';
		echo '<p class="description">' . esc_html__('Zeiten in der WordPress-Zeitzone. Bis zum Meldeschluss können Vereine melden und Meldungen wieder öffnen; Magic Links gelten bis zum Meldeschluss. Die Erinnerungsmail geht an Vereine mit Status Offen oder Entwurf.', 'ksv-km-meldeportal') . '</p>';
		submit_button(__('Speichern', 'ksv-km-meldeportal'), 'primary', 'submit', false);
		echo ' <a class="button" href="' . esc_url(self::url()) . '">' . esc_html__('Schließen', 'ksv-km-meldeportal') . '</a>';
		echo '</form><hr>';
	}
}
