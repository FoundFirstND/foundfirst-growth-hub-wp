<?php
/**
 * Questions about this site's own address.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub;

defined( 'ABSPATH' ) || exit;

/**
 * Whether an address is a page of this site, and whether this is a local development site.
 */
final class SiteUrl {

	/** Host endings reserved for local development. */
	private const LOCAL_ENDINGS = array( '.test', '.local', '.localhost' );

	/**
	 * The address when it's a page of this site (same host and port), or ''.
	 *
	 * @param string $url An http(s) address, already through esc_url_raw().
	 */
	public static function own( string $url ): string {
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url() );

		if ( ! is_array( $parts ) || ! is_array( $home ) || '' === self::host( $home ) ) {
			return '';
		}
		if ( ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}

		return self::host( $parts ) === self::host( $home ) && self::port( $parts ) === self::port( $home ) ? $url : '';
	}

	/**
	 * Whether this is a local development site, where Growth Hub may be on plain http.
	 */
	public static function is_local(): bool {
		if ( 'local' === wp_get_environment_type() ) {
			return true;
		}

		$home = wp_parse_url( home_url() );
		$host = is_array( $home ) ? self::host( $home ) : '';
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true ) ) {
			return true;
		}

		foreach ( self::LOCAL_ENDINGS as $ending ) {
			if ( str_ends_with( $host, $ending ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The host, lowercase.
	 *
	 * @param array $parts From wp_parse_url().
	 */
	private static function host( array $parts ): string {
		return strtolower( (string) ( $parts['host'] ?? '' ) );
	}

	/**
	 * The port, or 0 for the usual ones (80 and 443).
	 *
	 * @param array $parts From wp_parse_url().
	 */
	private static function port( array $parts ): int {
		$port = (int) ( $parts['port'] ?? 0 );

		return in_array( $port, array( 80, 443 ), true ) ? 0 : $port;
	}
}
