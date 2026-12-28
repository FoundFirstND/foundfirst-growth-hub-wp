<?php
/**
 * Option names and accessors.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub;

defined( 'ABSPATH' ) || exit;

/**
 * All plugin options live here so uninstall.php and the settings page agree on names.
 * Every option is stored with autoload off: none of them are needed on normal page views.
 */
final class Options {

	public const BASE_URL       = 'ffgh_api_base_url';
	public const SITE_KEY       = 'ffgh_site_key';
	public const LAST_SUCCESS   = 'ffgh_last_success_at';
	public const LAST_ERROR     = 'ffgh_last_error';
	public const LAST_ALERT     = 'ffgh_last_alert_at';
	public const DB_VERSION     = 'ffgh_db_version';
	public const QUEUE_LOCK     = 'ffgh_queue_lock';
	public const PROMO_IMAGE    = 'ffgh_show_promo_image';
	public const ANALYTICS      = 'ffgh_analytics_events';
	public const REVIEWS_LAST   = 'ffgh_reviews_last_'; // + minimum rating: the last good reviews feed, for outages.
	public const REPORT_NAMES   = 'ffgh_report_plugin_names';
	public const LAST_REPORT    = 'ffgh_last_site_report';
	public const FORM_TESTS     = 'ffgh_form_tests';
	public const LAST_FORM_TEST = 'ffgh_last_form_test';
	public const TURNSTILE_KEY  = 'ffgh_turnstile_site_key'; // Public by design (it's in the page); not a secret.
	// Autoloaded (like DB_VERSION): maybe_upgrade() reads it on every request to notice an update.
	public const REPORTED_VERSION = 'ffgh_reported_version';

	public const DEFAULT_BASE_URL = 'https://app.foundfirst.us';

	/**
	 * API base URL without trailing slash, e.g. https://app.foundfirst.us. Always https, except on a
	 * local site.
	 */
	public static function base_url(): string {
		$url = (string) get_option( self::BASE_URL, '' );

		$url = '' !== $url ? $url : self::DEFAULT_BASE_URL;
		if ( ! SiteUrl::is_local() ) {
			$url = (string) preg_replace( '#^http://#i', 'https://', $url );
		}

		return untrailingslashit( $url );
	}

	/**
	 * The site key, or '' when none is saved. Never output this.
	 */
	public static function site_key(): string {
		return (string) get_option( self::SITE_KEY, '' );
	}

	/**
	 * Whether the promo banner shows the post's photo. Off unless turned on in the settings.
	 */
	public static function show_promo_image(): bool {
		return '1' === (string) get_option( self::PROMO_IMAGE, '0' );
	}

	/**
	 * Whether call clicks and form leads are sent to Google Analytics. On unless turned off in
	 * the settings, so sites updating from 0.2.x (no option saved yet) get it too.
	 */
	public static function analytics_enabled(): bool {
		return '0' !== (string) get_option( self::ANALYTICS, '1' );
	}

	/**
	 * Whether the daily site report lists which plugins have updates waiting (their slugs).
	 * Off unless turned on in the settings; the count is always sent.
	 */
	public static function report_plugin_names(): bool {
		return '1' === (string) get_option( self::REPORT_NAMES, '0' );
	}

	/**
	 * Whether Growth Hub may test the site's forms through the plugin (FormTest\FormTestEndpoint).
	 * On unless turned off in the settings, so sites updating from 0.10.x get it too.
	 */
	public static function form_tests_enabled(): bool {
		return '0' !== (string) get_option( self::FORM_TESTS, '1' );
	}

	/**
	 * The Cloudflare Turnstile site key for the Google Profile Check, or '' when none is saved.
	 * It's public: Cloudflare has it shown in the page. (The secret key lives only in Growth Hub.)
	 */
	public static function turnstile_site_key(): string {
		return (string) get_option( self::TURNSTILE_KEY, '' );
	}

	/**
	 * Whether the Google Profile Check can run: both its Turnstile key and the site key are saved.
	 */
	public static function listing_check_ready(): bool {
		return '' !== self::turnstile_site_key() && '' !== self::site_key();
	}

	/**
	 * Save an option with autoload off.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 */
	public static function set( string $name, $value ): void {
		update_option( $name, $value, false );
	}
}
