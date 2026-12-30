<?php
/**
 * Backend: Ergebnisse (übernommen aus dem bisherigen Ergebnis-Plugin).
 *
 * Reiter:
 *   - Hochladen: Plätze aus dem Disziplinplan des Jahres, je Platz hochladen, oder viele
 *     Dateien (auch ZIP) auf einmal ablegen und nach Dateinamen zuordnen lassen.
 *   - Archiv: alte Jahre einlesen (Probelauf zuerst), offene Dateien benennen.
 *
 * Unterlagen und Links stehen in InfosPage, die Einstellungen in ErgebnisseitePage.
 *
 * Hochladen und Verwalten darf, wer das Recht „Ergebnisse hochladen“ hat (Admin immer).
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Admin;

use KSV\KMM\Application\Ergebnisse\ErgebnisArchiv;
use KSV\KMM\Application\Ergebnisse\ErgebnisService;
use KSV\KMM\Auth\Rechte;
use KSV\KMM\Domain\Ergebnis\Kategorie;
use KSV\KMM\Domain\Ergebnis\Platz;
use KSV\KMM\Domain\Ergebnis\Platzliste;
use KSV\KMM\Domain\Ergebnis\UploadZuordnung;
use KSV\KMM\Infrastructure\Repository\ErgebnisRepository;
use KSV\KMM\Support\ErgebnisEinstellungen;

final class ErgebnissePage extends KmSeitePage {

	public const SLUG = 'kmm-ergebnisse';

	private const BERICHT_KEY = 'kmm_erg_bericht_';

	/** Aktionen, die nur Administratoren ausführen. */
	private const NUR_ADMIN = ['archiv_probelauf', 'archiv_einlesen'];

	protected static function verify(): void {
		$admin = in_array(self::action(), self::NUR_ADMIN, true);
		if ($admin ? !Rechte::ist_admin() : !ErgebnisService::darf_hochladen()) {
			wp_die(esc_html__('Keine Berechtigung.', 'ksv-km-meldeportal'));
		}
		check_admin_referer('kmm_' . self::SLUG);
	}

	/** Alte Adressen der Reiter, die eigene Seiten geworden sind (Lesezeichen). */
	public static function alte_adressen(): void {
		if (!isset($_GET['page'], $_GET['tab']) || $_GET['page'] !== self::SLUG) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$jahr = isset($_GET['jahr']) ? (int) $_GET['jahr'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$ziel = match ($_GET['tab']) { // phpcs:ignore WordPress.Security.NonceVerification
			'dokumente'     => Menu::url(InfosPage::SLUG, $jahr > 0 ? ['jahr' => $jahr] : []),
			'einstellungen' => Menu::url(ErgebnisseitePage::SLUG),
			default         => '',
		};
		if ($ziel !== '') {
			wp_safe_redirect($ziel);
			exit;
		}
	}

	public static function handle_post(): void {
		if (!self::is_own_post()) {
			return;
		}
		self::verify();
		$jahr = self::post_int('jahr');
		$tab = self::post_str('tab', 20);
		$zurueck = array_filter(['jahr' => $jahr, 'tab' => $tab]);
		$service = new ErgebnisService();
		try {
			switch (self::action()) {
				case 'platz':
					$datei = self::datei('datei');
					$platz = self::post_str('platz', 40);
					$r = $service->hochladen($jahr, $platz, $datei, self::post_bool('entwurf'));
					self::redirect(sprintf(__('Gespeichert: %s', 'ksv-km-meldeportal'), (string) $r['datei']), 'success', $zurueck, 'p-' . str_replace(':', '-', $platz));
				case 'eingang':
					if (!isset($_FILES['dateien']) || !is_array($_FILES['dateien'])) {
						throw new \InvalidArgumentException(__('Keine Datei ausgewählt.', 'ksv-km-meldeportal'));
					}
					$r = $service->eingang($jahr, $_FILES['dateien']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
					$hinweis = $r['abgelehnt'] !== [] ? __('Nicht übernommen:', 'ksv-km-meldeportal') . "\n" . implode("\n", $r['abgelehnt']) : __('Bitte die Zuordnung prüfen und übernehmen.', 'ksv-km-meldeportal');
					self::redirect($hinweis, $r['abgelehnt'] !== [] ? 'warning' : 'info', $zurueck + ['vorschau' => $r['token']], 'vorschau');
				case 'uebernehmen':
					$zuordnung = isset($_POST['zuordnung']) && is_array($_POST['zuordnung']) ? array_map(static fn($v): string => sanitize_text_field((string) $v), wp_unslash($_POST['zuordnung'])) : [];
					$r = $service->uebernehmen(self::post_str('token', 40), $zuordnung, self::post_bool('entwurf'));
					$text = sprintf(__('%1$d gespeichert (davon %2$d ersetzt), %3$d ausgelassen.', 'ksv-km-meldeportal'), $r['gespeichert'], $r['ersetzt'], $r['ausgelassen']);
					self::redirect($text . ($r['fehler'] !== [] ? "\n" . implode("\n", $r['fehler']) : ''), $r['fehler'] !== [] ? 'warning' : 'success', $zurueck);
				case 'verwerfen':
					$service->eingang_verwerfen(self::post_str('token', 40));
					self::redirect(__('Verworfen.', 'ksv-km-meldeportal'), 'info', $zurueck);
				case 'status':
					$service->status_setzen(self::post_int('id'), self::post_str('status', 20));
					self::redirect(__('Status geändert.', 'ksv-km-meldeportal'), 'success', $zurueck, self::post_str('anker', 60));
				case 'entfernen':
					$service->entfernen(self::post_int('id'));
					self::redirect(__('Entfernt. Die Datei liegt in der Sicherung.', 'ksv-km-meldeportal'), 'success', $zurueck, self::post_str('anker', 60));
				case 'klaeren':
					$service->klaeren(self::post_int('id'), self::post_str('kennzahl', 20), self::post_str('disziplin_text', 150), self::post_str('klasse_text', 150));
					self::redirect(__('Bezeichnung gespeichert; das Ergebnis ist sichtbar.', 'ksv-km-meldeportal'), 'success', ['tab' => 'archiv'], 'klaerung');
				case 'archiv_probelauf':
				case 'archiv_einlesen':
					$probe = self::action() === 'archiv_probelauf';
					if (!$probe && self::post_str('bestaetigung', 20) !== 'EINLESEN') {
						throw new \InvalidArgumentException(__('Zur Bestätigung bitte EINLESEN eintippen.', 'ksv-km-meldeportal'));
					}
					$bericht = (new ErgebnisArchiv())->einlesen($probe);
					set_transient(self::BERICHT_KEY . get_current_user_id(), $bericht, HOUR_IN_SECONDS);
					self::redirect($probe ? __('Probelauf fertig – es wurde nichts verändert.', 'ksv-km-meldeportal') : __('Archiv eingelesen.', 'ksv-km-meldeportal'), 'success', ['tab' => 'archiv'], 'bericht');
			}
		} catch (\RuntimeException | \InvalidArgumentException $e) {
			self::redirect($e->getMessage(), 'error', $zurueck);
		}
	}

	// ----- Ausgabe ----------------------------------------------------------------------------

	public static function render(): void {
		if (!Rechte::darf_lesen()) {
			wp_die(esc_html__('Keine Berechtigung.', 'ksv-km-meldeportal'));
		}
		$service = new ErgebnisService();
		$jahre = self::jahre($service);
		$jahr = isset($_GET['jahr']) ? (int) $_GET['jahr'] : self::standardjahr($jahre); // phpcs:ignore WordPress.Security.NonceVerification
		if (!in_array($jahr, $jahre, true) && $jahr >= 1990 && $jahr <= 2100) {
			$jahre[] = $jahr;
			rsort($jahre);
		}
		$tab = isset($_GET['tab']) ? sanitize_key((string) $_GET['tab']) : 'hochladen'; // phpcs:ignore WordPress.Security.NonceVerification
		$tabs = ['hochladen' => __('Hochladen', 'ksv-km-meldeportal'), 'archiv' => __('Archiv', 'ksv-km-meldeportal')];
		$tab = isset($tabs[ $tab ]) ? $tab : 'hochladen';

		echo '<div class="wrap kmm-admin kmm-erg">';
		Menu::page_header(__('Ergebnisse', 'ksv-km-meldeportal'));
		self::show_notices();
		self::hinweis_umstellung();
		echo '<nav class="nav-tab-wrapper">';
		foreach ($tabs as $k => $label) {
			echo '<a class="nav-tab' . ($k === $tab ? ' nav-tab-active' : '') . '" href="' . esc_url(self::url(['tab' => $k, 'jahr' => $jahr])) . '">' . esc_html($label) . '</a>';
		}
		echo '</nav>';
		match ($tab) {
			'archiv' => self::tab_archiv($service),
			default  => self::tab_hochladen($service, $jahr, $jahre),
		};
		echo '</div>';
	}

	private static function hinweis_umstellung(): void {
		if (ErgebnisEinstellungen::uebernommen()) {
			return;
		}
		echo '<div class="notice notice-info inline"><p>';
		if (ErgebnisEinstellungen::srd_aktiv()) {
			esc_html_e('Die öffentliche Anzeige läuft noch über das bisherige Ergebnis-Plugin. Hochgeladene Dateien liegen im selben Ordner und sind dort sofort sichtbar, sobald sie im alten Schema benannt sind. Umschalten unter „Einstellungen → Ergebnisseite“.', 'ksv-km-meldeportal');
		} else {
			esc_html_e('Die Anzeige über [srd_km] und die alten Adressen ist noch aus. Der Shortcode [kmm_ergebnisse] funktioniert bereits. Umschalten unter „Einstellungen → Ergebnisseite“.', 'ksv-km-meldeportal');
		}
		echo '</p></div>';
	}

	// ----- Reiter Hochladen -------------------------------------------------------------------

	/**
	 * @param list<int> $jahre
	 */
	private static function tab_hochladen(ErgebnisService $service, int $jahr, array $jahre): void {
		self::jahr_auswahl($jahr, $jahre, 'hochladen');
		$darf = ErgebnisService::darf_hochladen();
		$plaetze = $service->plaetze($jahr);
		$vorhanden = $service->vorhandene($jahr);
		$planjahr = ErgebnisService::sportjahr_fuer($jahr) !== null;

		if ($plaetze->alle() === []) {
			echo '<p>' . esc_html($jahr >= ErgebnisService::ERSTES_PLANJAHR
				? __('Für dieses Jahr gibt es noch kein Sportjahr mit Disziplinplan.', 'ksv-km-meldeportal')
				: __('Für dieses Archivjahr gibt es noch keine Plätze. Bitte zuerst unter „Archiv“ das Archiv einlesen.', 'ksv-km-meldeportal')) . '</p>';
			return;
		}
		foreach ($plaetze->warnungen() as $w) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html($w) . '</p></div>';
		}

		$token = isset($_GET['vorschau']) ? sanitize_text_field((string) $_GET['vorschau']) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ($darf && $token !== '') {
			self::vorschau($service, $token);
		} elseif ($darf) {
			self::ablageflaeche($jahr);
		}

		['belegt' => $belegt, 'gesamt' => $gesamt] = Platzliste::stand($plaetze->alle(), $vorhanden);
		echo '<h2>' . esc_html(sprintf(__('Plätze %d', 'ksv-km-meldeportal'), $jahr)) . '</h2>';
		echo '<p class="kmm-erg-stand"><progress max="' . (int) $gesamt . '" value="' . (int) $belegt . '"></progress> ';
		echo esc_html(sprintf(__('%1$d von %2$d Ergebnissen vorhanden', 'ksv-km-meldeportal'), $belegt, $gesamt));
		echo $planjahr ? '' : ' · <span class="description">' . esc_html__('Archivjahr: Plätze aus dem alten Katalog', 'ksv-km-meldeportal') . '</span>';
		echo '</p>';
		echo '<p class="kmm-erg-filter"><input type="search" class="kmm-erg-suche" placeholder="' . esc_attr__('Suchen, z. B. 1.10 oder Compound', 'ksv-km-meldeportal') . '"> ';
		echo '<label><input type="checkbox" class="kmm-erg-nur-offen"> ' . esc_html__('nur fehlende', 'ksv-km-meldeportal') . '</label> ';
		echo '<label title="' . esc_attr__('Mannschaftsergebnisse lassen sich auch hochladen, wenn der Disziplinplan keine Mannschaftswertung vorsieht. Per Dateiname (z. B. m6_20.pdf) klappt das immer.', 'ksv-km-meldeportal') . '"><input type="checkbox" class="kmm-erg-ausserplan"> ' . esc_html__('Mannschaften außer Plan zeigen', 'ksv-km-meldeportal') . '</label></p>';

		$sparte = null;
		foreach ($plaetze->nach_disziplin() as $gruppe) {
			$erster = $gruppe[0];
			if ($sparte !== $erster->kategorie()) {
				$sparte = $erster->kategorie();
				echo '<h3 class="kmm-erg-sparte">' . esc_html(Kategorie::label($sparte)) . '</h3>';
			}
			$stand = Platzliste::stand($gruppe, $vorhanden);
			$anzahl = $stand['gesamt'];
			$offen = $anzahl - $stand['belegt'];
			$suche = mb_strtolower($erster->kennzahl . ' ' . $erster->disziplin_text);
			echo '<details class="kmm-erg-disziplin" data-suche="' . esc_attr($suche) . '"' . ($offen > 0 && $offen < $anzahl ? ' open' : '') . '>';
			echo '<summary><span class="kmm-erg-kz">' . esc_html($erster->kennzahl) . '</span> ' . esc_html($erster->disziplin_text);
			echo ' <span class="kmm-erg-zahl' . ($offen === 0 ? ' is-voll' : '') . '">' . esc_html(sprintf(__('%1$d/%2$d', 'ksv-km-meldeportal'), $anzahl - $offen, $anzahl)) . '</span></summary>';
			echo '<table class="widefat striped kmm-erg-plaetze"><tbody>';
			foreach ($gruppe as $p) {
				$sammel = Platzliste::abgedeckt_durch($p, $vorhanden);
				self::platz_zeile($jahr, $p, $vorhanden[ $p->id() ] ?? null, $darf, $service, $sammel !== null ? $vorhanden[ $sammel ] : null);
			}
			echo '</tbody></table></details>';
		}
		self::script();
	}

	private static function ablageflaeche(int $jahr): void {
		echo '<div class="kmm-erg-ablage" id="ablage">';
		echo '<h2>' . esc_html__('Viele Dateien auf einmal', 'ksv-km-meldeportal') . '</h2>';
		echo '<p class="description">' . esc_html__('PDFs mit Namen wie e1_10_10.pdf, E1-10-10.pdf oder m1_10_10.pdf werden ihrem Platz zugeordnet; Sammel-PDFs ohne Klasse heißen z. B. e6_20.pdf. Auch eine ZIP-Datei geht. Vor dem Speichern kommt eine Vorschau.', 'ksv-km-meldeportal') . '</p>';
		self::form_open('eingang', 'enctype="multipart/form-data" class="kmm-erg-drop"');
		echo '<input type="hidden" name="jahr" value="' . (int) $jahr . '"><input type="hidden" name="tab" value="hochladen">';
		echo '<label class="kmm-erg-dropzone"><input type="file" name="dateien[]" multiple accept=".pdf,.zip' . (in_array('html', ErgebnisService::erlaubte_endungen($jahr), true) ? ',.html,.htm' : '') . '" required> <span>' . esc_html__('Dateien hierher ziehen oder auswählen', 'ksv-km-meldeportal') . '</span></label> ';
		submit_button(__('Weiter zur Vorschau', 'ksv-km-meldeportal'), 'primary', '', false);
		echo '</form></div>';
	}

	private static function vorschau(ErgebnisService $service, string $token): void {
		$v = $service->vorschau($token);
		echo '<div class="kmm-erg-ablage" id="vorschau">';
		if ($v === null) {
			echo '<p>' . esc_html__('Die Vorschau ist abgelaufen. Bitte die Dateien noch einmal hochladen.', 'ksv-km-meldeportal') . '</p></div>';
			return;
		}
		$jahr = $v['jahr'];
		echo '<h2>' . esc_html(sprintf(__('Vorschau: %d Dateien für %d', 'ksv-km-meldeportal'), count($v['zeilen']), $jahr)) . '</h2>';
		echo '<p class="description">' . esc_html__('Grün: Platz erkannt und noch frei. Gelb: ersetzt ein vorhandenes Ergebnis (das alte wird gesichert). Rot: nicht erkannt – bitte Platz wählen oder auslassen.', 'ksv-km-meldeportal') . '</p>';
		$optionen = ['' => __('— auslassen —', 'ksv-km-meldeportal')];
		foreach ($service->plaetze($jahr)->alle() as $p) {
			$optionen[ $p->id() ] = $p->beschriftung() . ($p->ausserplan ? ' ' . __('(außer Plan)', 'ksv-km-meldeportal') : '');
		}
		self::form_open('uebernehmen');
		echo '<input type="hidden" name="jahr" value="' . (int) $jahr . '"><input type="hidden" name="tab" value="hochladen"><input type="hidden" name="token" value="' . esc_attr($token) . '">';
		echo '<table class="widefat kmm-erg-vorschau"><thead><tr><th>' . esc_html__('Datei', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Platz', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Hinweis', 'ksv-km-meldeportal') . '</th></tr></thead><tbody>';
		foreach ($v['zeilen'] as $i => $z) {
			$gewaehlt = $z['platz'] !== null && $z['status'] !== UploadZuordnung::ROT ? $z['platz']->id() : '';
			echo '<tr class="kmm-ampel-' . esc_attr($z['status']) . '"><td><span class="kmm-ampel" aria-hidden="true"></span> ' . esc_html($z['datei']) . '</td>';
			echo '<td>' . self::select('zuordnung[' . (int) $i . ']', $optionen, $gewaehlt) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html($z['hinweis']) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p>' . self::checkbox('entwurf', false, __('als Entwurf speichern (noch nicht öffentlich)', 'ksv-km-meldeportal')) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		submit_button(__('Übernehmen', 'ksv-km-meldeportal'), 'primary', '', false);
		echo '</form>';
		self::form_open('verwerfen', 'class="kmm-inline"');
		echo '<input type="hidden" name="jahr" value="' . (int) $jahr . '"><input type="hidden" name="tab" value="hochladen"><input type="hidden" name="token" value="' . esc_attr($token) . '">';
		submit_button(__('Verwerfen', 'ksv-km-meldeportal'), 'secondary', '', false);
		echo '</form></div>';
	}

	/**
	 * @param array<string, mixed>|null $r
	 * @param array<string, mixed>|null $sammel Ergebnis „alle Klassen“, das den leeren Platz abdeckt
	 */
	private static function platz_zeile(int $jahr, Platz $p, ?array $r, bool $darf, ErgebnisService $service, ?array $sammel = null): void {
		$anker = 'p-' . $p->art . '-' . $p->schluessel;
		$status = $r !== null ? (string) $r['status'] : '';
		$frei = $p->ausserplan && $r === null;
		echo '<tr id="' . esc_attr($anker) . '" class="kmm-erg-platz' . ($r === null && !$p->ausserplan && $sammel === null ? ' is-offen' : '') . ($p->ist_sammel() ? ' is-sammel' : '') . ($frei ? ' is-ausserplan' : '') . '"' . ($frei ? ' hidden' : '') . '>';
		echo '<td class="kmm-erg-klasse">' . esc_html($p->klasse_text) . '</td>';
		echo '<td>' . esc_html($p->art_text()) . ($p->ausserplan ? ' <span class="description">' . esc_html__('(außer Plan)', 'ksv-km-meldeportal') . '</span>' : '') . '</td>';
		echo '<td class="kmm-erg-datei">';
		if ($r !== null) {
			$url = $service->ablage()->url((string) $r['datei']);
			echo '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html(basename((string) $r['datei'])) . '</a>';
			if ($status !== ErgebnisRepository::STATUS_SICHTBAR) {
				echo ' <span class="kmm-erg-status is-' . esc_attr($status) . '">' . esc_html(self::status_text($status)) . '</span>';
			}
		} elseif ($sammel !== null) {
			echo '<span class="description">' . esc_html(sprintf(__('enthalten in %s', 'ksv-km-meldeportal'), basename((string) $sammel['datei']))) . '</span>';
		} else {
			echo '<span class="description">' . esc_html(sprintf($p->ausserplan ? __('optional (%s)', 'ksv-km-meldeportal') : __('fehlt (%s)', 'ksv-km-meldeportal'), $p->dateiname())) . '</span>';
		}
		echo '</td><td class="kmm-erg-aktion">';
		if ($darf) {
			self::form_open('platz', 'enctype="multipart/form-data" class="kmm-inline"');
			echo '<input type="hidden" name="jahr" value="' . (int) $jahr . '"><input type="hidden" name="tab" value="hochladen"><input type="hidden" name="platz" value="' . esc_attr($p->id()) . '">';
			echo '<input type="file" name="datei" accept=".pdf' . (in_array('html', ErgebnisService::erlaubte_endungen($jahr), true) ? ',.html,.htm' : '') . '" required aria-label="' . esc_attr($p->beschriftung()) . '"> ';
			echo '<button class="button button-small">' . esc_html($r === null ? __('Hochladen', 'ksv-km-meldeportal') : __('Ersetzen', 'ksv-km-meldeportal')) . '</button>';
			echo '</form>';
			if ($r !== null) {
				self::zeilen_aktionen($jahr, $r, $anker, 'hochladen');
			}
		}
		echo '</td></tr>';
	}

	/**
	 * @param array<string, mixed> $r
	 */
	private static function zeilen_aktionen(int $jahr, array $r, string $anker, string $tab): void {
		$status = (string) $r['status'];
		$ziel = $status === ErgebnisRepository::STATUS_SICHTBAR ? ErgebnisRepository::STATUS_AUSGEBLENDET : ErgebnisRepository::STATUS_SICHTBAR;
		if ($status !== ErgebnisRepository::STATUS_UNGEKLAERT) {
			self::form_open('status', 'class="kmm-inline"');
			echo '<input type="hidden" name="jahr" value="' . (int) $jahr . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '"><input type="hidden" name="anker" value="' . esc_attr($anker) . '"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><input type="hidden" name="status" value="' . esc_attr($ziel) . '">';
			echo '<button class="button-link">' . esc_html($ziel === ErgebnisRepository::STATUS_SICHTBAR ? __('veröffentlichen', 'ksv-km-meldeportal') : __('ausblenden', 'ksv-km-meldeportal')) . '</button></form> · ';
		}
		self::form_open('entfernen', 'class="kmm-inline" data-kmm-gefahr="1" data-kmm-confirm="' . esc_attr__('Ergebnis entfernen? Die Datei wird gesichert, nicht gelöscht.', 'ksv-km-meldeportal') . '"');
		echo '<input type="hidden" name="jahr" value="' . (int) $jahr . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '"><input type="hidden" name="anker" value="' . esc_attr($anker) . '"><input type="hidden" name="id" value="' . (int) $r['id'] . '">';
		echo '<button class="button-link kmm-link-danger">' . esc_html__('entfernen', 'ksv-km-meldeportal') . '</button></form>';
	}

	private static function status_text(string $status): string {
		return match ($status) {
			ErgebnisRepository::STATUS_ENTWURF      => __('Entwurf', 'ksv-km-meldeportal'),
			ErgebnisRepository::STATUS_AUSGEBLENDET => __('ausgeblendet', 'ksv-km-meldeportal'),
			ErgebnisRepository::STATUS_UNGEKLAERT   => __('ungeklärt', 'ksv-km-meldeportal'),
			default                                 => __('sichtbar', 'ksv-km-meldeportal'),
		};
	}

	// ----- Reiter Archiv & Klärung ------------------------------------------------------------

	private static function tab_archiv(ErgebnisService $service): void {
		$repo = new ErgebnisRepository();
		$zaehlung = $repo->zaehlung();
		echo '<h2>' . esc_html__('Bestand', 'ksv-km-meldeportal') . '</h2>';
		echo '<p class="description">' . esc_html(sprintf(__('Ergebnisordner: %s', 'ksv-km-meldeportal'), $service->ablage()->basis())) . ($service->ablage()->vorhanden() ? '' : ' – <strong>' . esc_html__('nicht gefunden', 'ksv-km-meldeportal') . '</strong>') . '</p>';
		if ($zaehlung === []) {
			echo '<p>' . esc_html__('Noch keine Ergebnisse eingetragen.', 'ksv-km-meldeportal') . '</p>';
		} else {
			echo '<table class="widefat striped kmm-erg-bestand"><thead><tr><th>' . esc_html__('Jahr', 'ksv-km-meldeportal') . '</th>';
			foreach (ErgebnisRepository::STATUS as $s) {
				echo '<th>' . esc_html(self::status_text($s)) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ($zaehlung as $jahr => $je) {
				echo '<tr><td><a href="' . esc_url(self::url(['tab' => 'hochladen', 'jahr' => $jahr])) . '">' . (int) $jahr . '</a></td>';
				foreach (ErgebnisRepository::STATUS as $s) {
					echo '<td>' . (int) ($je[ $s ] ?? 0) . '</td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		if (Rechte::ist_admin()) {
			self::archiv_einlesen();
		}
		self::klaerung($repo);
	}

	private static function archiv_einlesen(): void {
		echo '<h2 id="bericht">' . esc_html__('Archiv einlesen', 'ksv-km-meldeportal') . '</h2>';
		echo '<p class="description">' . esc_html__('Liest die Jahresordner bis 2026, den Katalog des bisherigen Plugins, Lichtschießen-Dateien und die Ausschreibungen ein. Dateien werden nicht verschoben. Mehrfaches Einlesen ist unschädlich; hochgeladene Ergebnisse bleiben unberührt. Vorher bitte eine Sicherung (Duplicator) anlegen.', 'ksv-km-meldeportal') . '</p>';
		if (!ErgebnisArchiv::srd_tabelle_vorhanden()) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__('Die Tabelle des bisherigen Plugins fehlt; nur Dateien mit Katalogeintrag werden erkannt.', 'ksv-km-meldeportal') . '</p></div>';
		}
		$bericht = get_transient(self::BERICHT_KEY . get_current_user_id());
		if (is_array($bericht)) {
			self::bericht($bericht);
		}
		self::form_open('archiv_probelauf', 'class="kmm-inline"');
		echo '<input type="hidden" name="tab" value="archiv">';
		submit_button(__('Probelauf (ändert nichts)', 'ksv-km-meldeportal'), 'secondary', '', false);
		echo '</form> ';
		self::form_open('archiv_einlesen', 'class="kmm-inline"');
		echo '<input type="hidden" name="tab" value="archiv">';
		echo '<label>' . esc_html__('Zur Bestätigung EINLESEN eintippen:', 'ksv-km-meldeportal') . ' <input type="text" name="bestaetigung" size="10" autocomplete="off" required></label> ';
		submit_button(__('Jetzt einlesen', 'ksv-km-meldeportal'), 'primary', '', false);
		echo '</form>';
	}

	/**
	 * @param array<string, mixed> $b
	 */
	private static function bericht(array $b): void {
		echo '<div class="kmm-erg-bericht"><h3>' . esc_html(!empty($b['probelauf']) ? __('Ergebnis des Probelaufs', 'ksv-km-meldeportal') : __('Ergebnis des Einlesens', 'ksv-km-meldeportal')) . '</h3>';
		$k = (array) ($b['katalog'] ?? []);
		echo '<p>' . esc_html(sprintf(__('Katalog: %1$d Zeilen gelesen, %2$d neu. Lichtschießen: %3$d Dateien neu. Ausschreibungen: %4$d neu.', 'ksv-km-meldeportal'), (int) ($k['gelesen'] ?? 0), (int) ($k['neu'] ?? 0), (int) ($b['licht'] ?? 0), (int) ($b['dokumente'] ?? 0))) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ([__('Jahr', 'ksv-km-meldeportal'), __('Einzel', 'ksv-km-meldeportal'), __('Mannschaft', 'ksv-km-meldeportal'), __('neu', 'ksv-km-meldeportal'), __('Gruppen', 'ksv-km-meldeportal'), __('ungeklärt', 'ksv-km-meldeportal'), __('sonstige Dateien', 'ksv-km-meldeportal'), __('doppelt (HTML/PDF)', 'ksv-km-meldeportal')] as $h) {
			echo '<th>' . esc_html($h) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ((array) ($b['jahre'] ?? []) as $jahr => $j) {
			echo '<tr><td>' . (int) $jahr . '</td>';
			foreach (['e', 'm', 'neu', 'gruppen', 'ungeklaert', 'sonstige', 'doppelt'] as $f) {
				$wert = (int) ($j[ $f ] ?? 0);
				$liste = $f === 'ungeklaert' ? (array) ($j['ungeklaert_liste'] ?? []) : ($f === 'sonstige' ? (array) ($j['sonstige_liste'] ?? []) : []);
				echo '<td>' . ($liste !== [] ? '<details><summary>' . $wert . '</summary><small>' . esc_html(implode(', ', array_map('strval', $liste))) . '</small></details>' : (string) $wert) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function klaerung(ErgebnisRepository $repo): void {
		$offen = $repo->by_status(ErgebnisRepository::STATUS_UNGEKLAERT);
		echo '<h2 id="klaerung">' . esc_html(sprintf(__('Klärungsliste (%d)', 'ksv-km-meldeportal'), count($offen))) . '</h2>';
		if ($offen === []) {
			echo '<p>' . esc_html__('Keine offenen Dateien.', 'ksv-km-meldeportal') . '</p>';
			return;
		}
		echo '<p class="description">' . esc_html__('Dateien, deren Schlüssel im Katalog fehlt. Die Bezeichnung gilt für diesen Schlüssel in allen Archivjahren.', 'ksv-km-meldeportal') . '</p>';
		$darf = ErgebnisService::darf_hochladen();
		$ablage = (new ErgebnisService())->ablage();
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Jahr', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Datei', 'ksv-km-meldeportal') . '</th><th>' . esc_html__('Bezeichnung', 'ksv-km-meldeportal') . '</th></tr></thead><tbody>';
		foreach ($offen as $r) {
			$anker = 'k-' . (int) $r['id'];
			echo '<tr id="' . esc_attr($anker) . '"><td>' . (int) $r['jahr'] . '</td><td><a href="' . esc_url($ablage->url((string) $r['datei'])) . '" target="_blank" rel="noopener">' . esc_html(basename((string) $r['datei'])) . '</a></td><td>';
			if ($darf) {
				self::form_open('klaeren', 'class="kmm-erg-klaeren"');
				echo '<input type="hidden" name="id" value="' . (int) $r['id'] . '">';
				echo self::input('kennzahl', str_replace('_', '.', (string) $r['schluessel']), 'text', 'size="10" aria-label="' . esc_attr__('SpO-Nummer', 'ksv-km-meldeportal') . '"'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::input('disziplin_text', '', 'text', 'required placeholder="' . esc_attr__('Disziplin, z. B. Luftgewehr', 'ksv-km-meldeportal') . '"'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::input('klasse_text', '', 'text', 'placeholder="' . esc_attr__('Klasse, z. B. Herren I', 'ksv-km-meldeportal') . '"'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo ' <button class="button button-small">' . esc_html__('Speichern', 'ksv-km-meldeportal') . '</button></form>';
				self::zeilen_aktionen((int) $r['jahr'], $r, 'klaerung', 'archiv');
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function script(): void {
		echo '<script>(function(){
var suche=document.querySelector(".kmm-erg-suche"),offen=document.querySelector(".kmm-erg-nur-offen"),ap=document.querySelector(".kmm-erg-ausserplan");
function filtern(){
	var q=(suche&&suche.value||"").toLowerCase().trim(),nur=offen&&offen.checked,mitap=ap&&ap.checked;
	document.querySelectorAll(".kmm-erg-disziplin").forEach(function(d){
		var treffer=!q||d.dataset.suche.indexOf(q)!==-1,sichtbar=0;
		d.querySelectorAll(".kmm-erg-platz").forEach(function(r){
			var an=treffer||r.textContent.toLowerCase().indexOf(q)!==-1;
			if(nur&&!r.classList.contains("is-offen")){an=false;}
			if(!mitap&&r.classList.contains("is-ausserplan")){an=false;}
			r.hidden=!an;if(an){sichtbar++;}
		});
		d.hidden=sichtbar===0;if(q||nur){d.open=sichtbar>0;}
	});
}
if(suche){suche.addEventListener("input",filtern);}
if(offen){offen.addEventListener("change",filtern);}
if(ap){ap.addEventListener("change",filtern);}
if(location.hash){var z=document.getElementById(location.hash.slice(1));if(z){z.hidden=false;var d=z.closest("details");if(d){d.open=true;}z.classList.add("is-ziel");z.scrollIntoView({block:"center"});}}
})();</script>';
	}
}
