<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Mail;

use KSV\KMM\Http\View;
use KSV\KMM\Support\MailHtml;
use KSV\KMM\Support\Settings;
use PHPUnit\Framework\TestCase;

final class MagicLinkMailTest extends TestCase {

	/** @return array<string, mixed> */
	private function daten(string $anleitung): array {
		return [
			'verein'       => ['name' => 'SV Musterhausen', 'vn_nummer' => '12345'],
			'sportjahr'    => ['jahr' => 2027],
			'url'          => 'https://example.org/km-meldung/zugang/' . str_repeat('ab', 32) . '/',
			'anfordern'    => 'https://example.org/km-meldung/link-anfordern/',
			'meldeschluss' => '31.01.2027 23:59',
			'anleitung'    => $anleitung,
		];
	}

	public function test_anleitung_steht_als_link_in_der_mail(): void {
		$pdf = 'https://example.org/wp-content/plugins/ksv-km-meldeportal/' . Settings::ANLEITUNG_VEREINE_DATEI;
		$text = View::capture('mail/magic-link', $this->daten($pdf));
		$this->assertStringContainsString("Anleitung für die Vereine (PDF):\n" . $pdf . "\n\n", $text);
		$this->assertStringContainsString('<a href="' . $pdf . '"', MailHtml::aus_text($text));
	}

	public function test_ohne_anleitung_keine_zeile(): void {
		$text = View::capture('mail/magic-link', $this->daten(''));
		$this->assertStringNotContainsString('Anleitung', $text);
		$this->assertStringContainsString(str_repeat('ab', 32), $text);
	}

	public function test_mitgelieferte_anleitung_liegt_im_paket(): void {
		$this->assertFileExists(dirname(__DIR__, 3) . '/' . Settings::ANLEITUNG_VEREINE_DATEI);
		$this->assertStringStartsNotWith('docs/', Settings::ANLEITUNG_VEREINE_DATEI, 'docs/ wird nicht ausgeliefert');
	}
}
