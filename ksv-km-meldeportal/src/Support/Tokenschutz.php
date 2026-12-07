<?php
/**
 * Umkehrbare Verschlüsselung von Zugangstoken für das Backend.
 *
 * Der Login prüft weiterhin nur den SHA-256-Hash. Zusätzlich liegt das Token mit
 * libsodium (XSalsa20-Poly1305, secretbox) verschlüsselt in der Datenbank, damit
 * Administratoren den aktuellen Link eines Vereins für den Support kopieren können.
 * Der Schlüssel wird aus den WordPress-Salts (wp-config.php) abgeleitet und liegt
 * damit nicht in der Datenbank: Ein Datenbank-Abzug allein verrät keine Links.
 *
 * @package KSV\KMM
 */

declare(strict_types=1);

namespace KSV\KMM\Support;

final class Tokenschutz {

	private const PRAEFIX = 'v1:';

	/** Schlüssel aus den Salts der Installation (32 Byte). */
	public static function schluessel(): string {
		return hash_hmac('sha256', 'kmm-zugangslink', wp_salt('auth'), true);
	}

	public static function verschluesseln(string $klartext, string $schluessel): string {
		$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
		return self::PRAEFIX . base64_encode($nonce . sodium_crypto_secretbox($klartext, $nonce, $schluessel));
	}

	/** Liefert null, wenn der Wert fehlt, beschädigt ist oder mit anderen Salts verschlüsselt wurde. */
	public static function entschluesseln(?string $wert, string $schluessel): ?string {
		if ($wert === null || !str_starts_with($wert, self::PRAEFIX)) {
			return null;
		}
		$roh = base64_decode(substr($wert, strlen(self::PRAEFIX)), true);
		if ($roh === false || strlen($roh) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
			return null;
		}
		$klartext = sodium_crypto_secretbox_open(
			substr($roh, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
			substr($roh, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
			$schluessel
		);
		return $klartext === false ? null : $klartext;
	}
}
