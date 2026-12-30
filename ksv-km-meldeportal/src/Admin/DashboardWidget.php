<?php
/**
 * Widget „KM-Meldungen“ auf dem WordPress-Dashboard: Stand der Vereinsmeldungen im aktiven
 * Sportjahr und was als Nächstes zu tun ist. Dieselben Vereine und derselbe Status wie in
 * der öffentlichen Meldungsübersicht (ohne inaktive Vereine und Testvereine).
 *
 * Nur für Administratoren des KM-Portals: Referenten sehen im Portal nur ihren Bereich.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Admin;

use KSV\KMM\Application\Meldungsuebersicht;
use KSV\KMM\Auth\Rechte;
use KSV\KMM\Domain\Verarbeitungsstatus;
use KSV\KMM\Infrastructure\Repository\EinzelmeldungRepository;
use KSV\KMM\Infrastructure\Repository\MeldungRepository;
use KSV\KMM\Infrastructure\Repository\SportjahrRepository;
use KSV\KMM\Infrastructure\Repository\WettkampftagRepository;
use KSV\KMM\Support\Asset;
use KSV\KMM\Support\Clock;

final class DashboardWidget {

	public const ID = 'kmm_meldungen_widget';

	/** So viele Vereine stehen in der Liste „Noch zu verarbeiten“. */
	private const MAX_LISTE = 6;

	public static function register(): void {
		add_action('wp_dashboard_setup', [self::class, 'anmelden']);
		add_action('admin_enqueue_scripts', [self::class, 'assets']);
	}

	public static function anmelden(): void {
		if (Rechte::ist_admin()) {
			wp_add_dashboard_widget(self::ID, __('KM-Meldungen', 'ksv-km-meldeportal'), [self::class, 'render'], null, null, 'normal', 'high');
		}
	}

	public static function assets(string $hook): void {
		if ($hook === 'index.php' && Rechte::ist_admin()) {
			wp_enqueue_style('kmm-dashboard', KMM_PLUGIN_URL . 'assets/admin/dashboard.css', [], Asset::ver('assets/admin/dashboard.css'));
		}
	}

	/**
	 * @return array{
	 *   vereine: array<string, list<array<string, mixed>>>,
	 *   gesamt: int, einzel: int, ungeprueft: int, konflikte: int
	 * } vereine je Status; „eingereicht“ mit der ältesten Meldung zuerst und Anzahl ungeprüfter Einzelmeldungen
	 */
	public static function daten(int $sportjahr_id): array {
		$je_status = [MeldungRepository::STATUS_OFFEN => [], MeldungRepository::STATUS_ENTWURF => [], MeldungRepository::STATUS_EINGEREICHT => [], Meldungsuebersicht::VERARBEITET => []];
		$vereine = [];
		foreach (Meldungsuebersicht::daten($sportjahr_id)['vereine'] as $v) {
			$vereine[ $v['id'] ] = $v + ['ungeprueft' => 0];
		}
		$out = ['gesamt' => count($vereine), 'einzel' => 0, 'ungeprueft' => 0, 'konflikte' => 0];
		foreach ((new EinzelmeldungRepository())->by_sportjahr($sportjahr_id) as $em) {
			$vid = (int) $em['verein_id'];
			if (!isset($vereine[ $vid ])) {
				continue;
			}
			// Dieselbe Bedingung wie VerarbeitungService::vereinsstatus(), auch für Abmeldungen.
			if ($vereine[ $vid ]['status'] === MeldungRepository::STATUS_EINGEREICHT && (string) $em['verarbeitungsstatus'] === Verarbeitungsstatus::UNGEPRUEFT && !$em['konflikt']) {
				$out['ungeprueft']++;
				$vereine[ $vid ]['ungeprueft']++;
			}
			if ($em['abgemeldet_am'] !== null) {
				continue;
			}
			$out['einzel']++;
			if ($em['konflikt'] || !$em['startrecht']) {
				$out['konflikte']++;
			}
		}
		foreach ($vereine as $v) {
			$je_status[ $v['status'] ][] = $v;
		}
		usort($je_status[ MeldungRepository::STATUS_EINGEREICHT ], static fn(array $a, array $b): int => strcmp((string) $a['datum'], (string) $b['datum']));
		return ['vereine' => $je_status] + $out;
	}

	public static function render(): void {
		$sportjahr = (new SportjahrRepository())->aktiv();
		if ($sportjahr === null) {
			echo '<p>' . esc_html__('Kein aktives Sportjahr.', 'ksv-km-meldeportal') . ' <a href="' . esc_url(Menu::url(SportjahrePage::SLUG)) . '">' . esc_html__('Sportjahre öffnen', 'ksv-km-meldeportal') . '</a></p>';
			return;
		}
		$sid = (int) $sportjahr['id'];
		$d = self::daten($sid);
		$v = $d['vereine'];
		$uebersicht = Menu::url(UebersichtPage::SLUG, ['sportjahr' => $sid]);
		$verarbeitung = Menu::url(VerarbeitungPage::SLUG, ['sportjahr' => $sid, 'status' => Verarbeitungsstatus::UNGEPRUEFT]);

		echo '<div class="kmm-dash">';
		echo '<p class="kmm-dash-kopf"><strong>' . esc_html(sprintf(__('Kreismeisterschaften %d', 'ksv-km-meldeportal'), (int) $sportjahr['jahr'])) . '</strong> ' . esc_html(self::frist($sportjahr['meldeschluss'] !== null ? (string) $sportjahr['meldeschluss'] : null)) . '</p>';

		echo '<ul class="kmm-dash-zahlen">';
		foreach ([
			[MeldungRepository::STATUS_OFFEN, __('Noch keine Meldung', 'ksv-km-meldeportal'), $uebersicht],
			[MeldungRepository::STATUS_ENTWURF, __('Im Entwurf', 'ksv-km-meldeportal'), $uebersicht],
			[MeldungRepository::STATUS_EINGEREICHT, __('Noch zu verarbeiten', 'ksv-km-meldeportal'), $verarbeitung],
			[Meldungsuebersicht::VERARBEITET, __('Verarbeitet', 'ksv-km-meldeportal'), $uebersicht],
		] as [$status, $label, $url]) {
			echo '<li class="is-' . esc_attr($status) . '"><a href="' . esc_url($url) . '"><b>' . count($v[ $status ]) . '</b><span>' . esc_html($label) . '</span></a></li>';
		}
		echo '</ul>';

		$abgesendet = count($v[ MeldungRepository::STATUS_EINGEREICHT ]) + count($v[ Meldungsuebersicht::VERARBEITET ]);
		echo '<p class="kmm-dash-summe">' . esc_html(sprintf(__('%1$d von %2$d Vereinen haben abgesendet. Bisher %3$d Einzelmeldungen (mit Entwürfen).', 'ksv-km-meldeportal'), $abgesendet, $d['gesamt'], $d['einzel'])) . '</p>';
		if ($d['konflikte'] > 0) {
			echo '<p class="kmm-dash-warnung"><a href="' . esc_url($uebersicht) . '">' . esc_html(sprintf(_n('%d Einzelmeldung mit Konflikt oder ohne Startrecht', '%d Einzelmeldungen mit Konflikt oder ohne Startrecht', $d['konflikte'], 'ksv-km-meldeportal'), $d['konflikte'])) . '</a></p>';
		}

		self::zu_verarbeiten($v[ MeldungRepository::STATUS_EINGEREICHT ], $d['ungeprueft'], $sid);
		self::namen(__('Im Entwurf', 'ksv-km-meldeportal'), $v[ MeldungRepository::STATUS_ENTWURF ]);
		self::namen(__('Noch keine Meldung', 'ksv-km-meldeportal'), $v[ MeldungRepository::STATUS_OFFEN ]);
		self::naechster_tag($sid);
		echo '<p class="kmm-dash-fuss"><a class="button button-primary" href="' . esc_url($uebersicht) . '">' . esc_html__('Zum KM-Portal', 'ksv-km-meldeportal') . '</a> <span>' . esc_html__('Ohne Testvereine und inaktive Vereine', 'ksv-km-meldeportal') . '</span></p></div>';
	}

	private static function frist(?string $meldeschluss): string {
		if ($meldeschluss === null) {
			return __('Kein Meldeschluss eingetragen', 'ksv-km-meldeportal');
		}
		$datum = Clock::format_local($meldeschluss);
		if ($meldeschluss <= Clock::now_utc()) {
			return sprintf(__('Meldeschluss war am %s Uhr', 'ksv-km-meldeportal'), $datum);
		}
		// Kalendertage in der Website-Zeitzone, nicht angefangene 24 Stunden.
		$tage = (int) (new \DateTimeImmutable(wp_date('Y-m-d')))->diff(new \DateTimeImmutable(Clock::format_local($meldeschluss, 'Y-m-d')))->days;
		$rest = $tage === 0 ? __('heute', 'ksv-km-meldeportal') : sprintf(_n('noch %d Tag', 'noch %d Tage', $tage, 'ksv-km-meldeportal'), $tage);
		return sprintf(__('Meldeschluss %1$s Uhr (%2$s)', 'ksv-km-meldeportal'), $datum, $rest);
	}

	/**
	 * @param list<array<string, mixed>> $vereine
	 */
	private static function zu_verarbeiten(array $vereine, int $ungeprueft, int $sid): void {
		echo '<h3>' . esc_html__('Noch zu verarbeiten', 'ksv-km-meldeportal') . '</h3>';
		if ($vereine === []) {
			echo '<p>' . esc_html__('Alles erledigt, keine abgesendete Meldung wartet.', 'ksv-km-meldeportal') . '</p>';
			return;
		}
		echo '<ul class="kmm-dash-liste">';
		foreach (array_slice($vereine, 0, self::MAX_LISTE) as $z) {
			$url = Menu::url(VerarbeitungPage::SLUG, ['sportjahr' => $sid, 'verein_id' => (int) $z['id']]);
			echo '<li><a href="' . esc_url($url) . '">' . esc_html((string) $z['name']) . '</a><span>' . esc_html(sprintf(__('%1$d ungeprüft, abgesendet %2$s', 'ksv-km-meldeportal'), (int) $z['ungeprueft'], Clock::format_local((string) $z['datum'], 'd.m.Y'))) . '</span></li>';
		}
		echo '</ul>';
		$mehr = count($vereine) - self::MAX_LISTE;
		$text = sprintf(_n('Insgesamt %d ungeprüfte Einzelmeldung', 'Insgesamt %d ungeprüfte Einzelmeldungen', $ungeprueft, 'ksv-km-meldeportal'), $ungeprueft);
		if ($mehr > 0) {
			$text = sprintf(_n('und %d weiterer Verein.', 'und %d weitere Vereine.', $mehr, 'ksv-km-meldeportal'), $mehr) . ' ' . $text;
		}
		echo '<p class="kmm-dash-leise">' . esc_html($text) . '</p>';
	}

	/**
	 * Aufklappbare Namensliste, z. B. zum Nachhaken vor dem Meldeschluss.
	 *
	 * @param list<array<string, mixed>> $vereine
	 */
	private static function namen(string $titel, array $vereine): void {
		if ($vereine === []) {
			return;
		}
		echo '<details><summary>' . esc_html($titel . ' (' . count($vereine) . ')') . '</summary><p>' . esc_html(implode(', ', array_column($vereine, 'name'))) . '</p></details>';
	}

	private static function naechster_tag(int $sid): void {
		$heute = wp_date('Y-m-d');
		$tage = array_filter((new WettkampftagRepository())->by_sportjahr($sid), static fn(array $t): bool => (string) $t['datum'] >= $heute);
		if ($tage === []) {
			return;
		}
		usort($tage, static fn(array $a, array $b): int => strcmp((string) $a['datum'], (string) $b['datum']));
		$t = $tage[0];
		echo '<h3>' . esc_html__('Nächster Wettkampftag', 'ksv-km-meldeportal') . '</h3><p><a href="' . esc_url(Menu::url(WettkampftagePage::SLUG, ['sportjahr' => $sid])) . '">' . esc_html((new \DateTimeImmutable((string) $t['datum']))->format('d.m.Y') . ' ' . (string) $t['bezeichnung']) . '</a></p>';
	}
}
