<?php
/**
 * The secret and challenge the plugin proves itself with when it fetches its key.
 *
 * @package Nayvara\Flow
 */

namespace Nayvara\Flow;

defined( 'ABSPATH' ) || exit;

/**
 * Flow hands the key only to whoever knows the secret behind the challenge that was sent along
 * when the shop's admin went to approve. So a code seen in the browser's address is not enough.
 */
final class Pkce {

	private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

	/**
	 * A random string of letters and digits.
	 *
	 * @param int $length How many characters.
	 */
	public static function random( int $length ): string {
		$out = '';
		$max = strlen( self::ALPHABET ) - 1;
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= self::ALPHABET[ random_int( 0, $max ) ];
		}
		return $out;
	}

	/**
	 * The challenge for a secret: base64url( sha256( secret ) ), without padding.
	 *
	 * @param string $verifier The secret.
	 */
	public static function challenge( string $verifier ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding a hash, as PKCE specifies.
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}
}
