<?php
/**
 * The signed proof that goes with a finished Google Profile Check.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\ListingCheck;

defined( 'ABSPATH' ) || exit;

/**
 * "{expiry}.{signature}" over the check's uuid, signed with the site's own salts. Everything needed
 * to check it is in the proof itself: nothing is stored, so clearing a cache changes nothing.
 */
final class Proof {

	/** Seconds a proof lasts (a day). */
	public const LIFETIME = 86400;

	/**
	 * A proof for a check.
	 *
	 * @param string $uuid The check, lowercase.
	 * @param int    $now  Current time.
	 */
	public static function issue( string $uuid, int $now ): string {
		$expires = $now + self::LIFETIME;

		return $expires . '.' . self::signature( $uuid, $expires );
	}

	/**
	 * Whether a proof is this site's, for this check, and still current.
	 *
	 * @param string $proof As sent by the browser.
	 * @param string $uuid  The check, lowercase.
	 * @param int    $now   Current time.
	 */
	public static function is_valid( string $proof, string $uuid, int $now ): bool {
		if ( 1 !== preg_match( '/^([0-9]{10})\.([0-9a-f]{64})$/D', $proof, $parts ) ) {
			return false;
		}

		$expires = (int) $parts[1];

		return hash_equals( self::signature( $uuid, $expires ), $parts[2] ) && $now < $expires;
	}

	/**
	 * The signature.
	 *
	 * @param string $uuid    The check.
	 * @param int    $expires When the proof ends.
	 */
	private static function signature( string $uuid, int $expires ): string {
		return hash_hmac( 'sha256', implode( "\n", array( 'ffgh-listing-check-proof', get_current_blog_id(), $uuid, $expires ) ), wp_salt( 'nonce' ) );
	}
}
