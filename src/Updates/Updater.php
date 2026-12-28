<?php
/**
 * Self-updates from GitHub releases.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Updates;

use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

defined( 'ABSPATH' ) || exit;

/**
 * Uses plugin-update-checker to offer GitHub releases through the normal WordPress update screen.
 * Installs the zip attached to the latest release (it contains vendor/), never GitHub's source zip.
 * No attached zip means no update. The popup's changelog is the release's notes.
 */
final class Updater {

	public const REPOSITORY = 'https://github.com/FoundFirstND/foundfirst-growth-hub-wp/';

	/** The release file to install, by exact name. */
	public const ZIP = '/^foundfirst-growth-hub\.zip$/i';

	/** PUC's Api::REQUIRE_RELEASE_ASSETS: only ever install an attached zip. */
	private const REQUIRE_RELEASE_ASSETS = 2;

	/**
	 * Register the update checker.
	 */
	public static function register(): void {
		// A git checkout (the symlinked dev copy) must never be overwritten by an update.
		if ( file_exists( FFGH_DIR . '.git' ) || ! class_exists( PucFactory::class ) ) {
			return;
		}

		$checker = PucFactory::buildUpdateChecker( self::REPOSITORY, FFGH_FILE, 'foundfirst-growth-hub' );
		$checker->getVcsApi()->enableReleaseAssets( self::ZIP, self::REQUIRE_RELEASE_ASSETS );
		$checker->addFilter( 'vcs_update_detection_strategies', array( self::class, 'releases_only' ) );
	}

	/**
	 * Of the places the update checker can look (releases, tags, the branch), keep only releases.
	 *
	 * @param mixed $strategies Callables by name.
	 * @return array<string, callable>
	 */
	public static function releases_only( $strategies ): array {
		return array_intersect_key( is_array( $strategies ) ? $strategies : array(), array( 'latest_release' => true ) );
	}
}
