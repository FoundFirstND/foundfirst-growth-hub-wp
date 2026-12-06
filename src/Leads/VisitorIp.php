<?php
/**
 * The visitor's IP address for leads and signups.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Leads;

defined( 'ABSPATH' ) || exit;

/**
 * Uses REMOTE_ADDR only, because forwarded headers can be faked; sites behind Cloudflare or a
 * proxy can use the ffgh_visitor_ip filter.
 */
final class VisitorIp {

	/**
	 * The visitor's IP, or '' when it isn't a valid address.
	 */
	public static function get(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Filters the visitor IP sent with leads and email signups.
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'ffgh_visitor_ip', $ip );

		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
