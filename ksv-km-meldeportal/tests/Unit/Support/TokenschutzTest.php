<?php

declare(strict_types=1);

namespace KSV\KMM\Tests\Unit\Support;

use KSV\KMM\Support\Tokenschutz;
use PHPUnit\Framework\TestCase;

final class TokenschutzTest extends TestCase {

	private function schluessel(string $salt = 'salt'): string {
		return hash_hmac('sha256', 'kmm-zugangslink', $salt, true);
	}

	public function test_hin_und_zurueck(): void {
		$token = bin2hex(random_bytes(32));
		$wert = Tokenschutz::verschluesseln($token, $this->schluessel());
		$this->assertStringStartsWith('v1:', $wert);
		$this->assertStringNotContainsString($token, $wert);
		$this->assertLessThanOrEqual(255, strlen($wert));
		$this->assertSame($token, Tokenschutz::entschluesseln($wert, $this->schluessel()));
	}

	public function test_jedes_mal_andere_nonce(): void {
		$this->assertNotSame(Tokenschutz::verschluesseln('abc', $this->schluessel()), Tokenschutz::verschluesseln('abc', $this->schluessel()));
	}

	public function test_falscher_schluessel_oder_kaputter_wert(): void {
		$wert = Tokenschutz::verschluesseln('abc', $this->schluessel());
		$this->assertNull(Tokenschutz::entschluesseln($wert, $this->schluessel('anders')));
		$this->assertNull(Tokenschutz::entschluesseln(null, $this->schluessel()));
		$this->assertNull(Tokenschutz::entschluesseln('', $this->schluessel()));
		$this->assertNull(Tokenschutz::entschluesseln('v1:kein-base64!', $this->schluessel()));
		$this->assertNull(Tokenschutz::entschluesseln('v1:' . base64_encode('zu kurz'), $this->schluessel()));
		$this->assertNull(Tokenschutz::entschluesseln(substr($wert, 0, -4) . 'AAAA', $this->schluessel()));
	}
}
