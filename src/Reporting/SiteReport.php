<?php
/**
 * What the daily site report says about this WordPress site.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Reporting;

use FoundFirst\GrowthHub\FormTest\FormTestEndpoint;
use FoundFirst\GrowthHub\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the POST /site-report body from what WordPress already knows: versions, the theme,
 * the cached update checks (no remote calls of our own), Settings → Reading, and the
 * Elementor Pro forms (FormReport) when Elementor Pro is active.
 */
final class SiteReport {

	/**
	 * The report, in the shape API.md documents.
	 *
	 * @return array<string, mixed>
	 */
	public static function collect(): array {
		$theme   = wp_get_theme();
		$updates = self::plugin_updates();

		$report = array(
			'plugin_version'     => self::limit( (string) FFGH_VERSION, 20 ),
			'wp_version'         => self::limit( (string) get_bloginfo( 'version' ), 20 ),
			'php_version'        => self::limit( PHP_VERSION, 20 ),
			'site_url'           => self::limit( (string) home_url(), 255 ),
			'theme'              => self::limit( (string) $theme->get( 'Name' ), 100 ),
			'theme_version'      => self::limit( (string) $theme->get( 'Version' ), 20 ),
			'plugin_updates'     => min( 1000, count( $updates ) ),
			'core_update'        => self::core_update(),
			'search_discouraged' => '0' === (string) get_option( 'blog_public', '1' ),
		);

		// Only while form tests are on: Growth Hub tests through the plugin only when it's here.
		$form_test_url = FormTestEndpoint::url();
		if ( null !== $form_test_url && strlen( $form_test_url ) <= 2048 ) {
			$report['form_test_url'] = $form_test_url;
		}

		if ( Options::report_plugin_names() ) {
			$report['plugin_update_names'] = array_slice( array_map( fn ( string $slug ): string => self::limit( $slug, 100 ), $updates ), 0, 100 );
		}

		// The form list is extra: if reading it fails, the rest of the report still goes.
		try {
			$forms = FormReport::collect();
		} catch ( \Throwable ) {
			$forms = null;
		}

		if ( null !== $forms ) {
			$report['forms'] = $forms;
		}

		return $report;
	}

	/**
	 * Slugs of plugins with an update waiting, from WordPress's own cached check.
	 *
	 * @return list<string>
	 */
	private static function plugin_updates(): array {
		$cached = get_site_transient( 'update_plugins' );

		if ( ! is_object( $cached ) || ! isset( $cached->response ) || ! is_array( $cached->response ) ) {
			return array();
		}

		$slugs = array();

		foreach ( $cached->response as $file => $update ) {
			$slug    = is_object( $update ) && isset( $update->slug ) ? (string) $update->slug : dirname( (string) $file );
			$slugs[] = '.' === $slug ? basename( (string) $file, '.php' ) : $slug;
		}

		return $slugs;
	}

	/**
	 * The WordPress version an update is waiting for, or null when WordPress is up to date.
	 */
	private static function core_update(): ?string {
		$cached = get_site_transient( 'update_core' );

		if ( ! is_object( $cached ) || ! isset( $cached->updates ) || ! is_array( $cached->updates ) ) {
			return null;
		}

		foreach ( $cached->updates as $update ) {
			if ( is_object( $update ) && 'upgrade' === ( $update->response ?? '' ) && ! empty( $update->current ) ) {
				return self::limit( (string) $update->current, 20 );
			}
		}

		return null;
	}

	/**
	 * Trim to the API's length limit.
	 *
	 * @param string $value Value.
	 * @param int    $max   Maximum length.
	 */
	private static function limit( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}
}
