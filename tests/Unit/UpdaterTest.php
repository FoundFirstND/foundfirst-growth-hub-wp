<?php
/**
 * Update source and release zip tests.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Tests\Unit;

use Brain\Monkey\Functions;
use FoundFirst\GrowthHub\Tests\TestCase;
use FoundFirst\GrowthHub\Updates\Updater;
use YahnisElsts\PluginUpdateChecker\v5p7\Vcs\GitHubApi;

final class UpdaterTest extends TestCase {

	/**
	 * What the update checker finds when GitHub's latest release has these files.
	 *
	 * @param string[] $files Attached file names.
	 */
	private function latest( array $files ): ?object {
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->returnArg();
		Functions\when( 'add_query_arg' )->returnArg( 2 );
		Functions\when( 'wp_remote_get' )->alias(
			fn ( $url ) => json_encode(
				str_ends_with( $url, '/releases/latest' )
					? array(
						'tag_name'    => 'v9.0.0',
						'zipball_url' => 'https://api.github.com/source.zip',
						'created_at'  => '2026-12-28T00:00:00Z',
						'body'        => '**Better** forms',
						'assets'      => array_map(
							fn ( $name ) => array(
								'name'                 => $name,
								'browser_download_url' => 'https://github.com/download/' . $name,
								'download_count'       => 1,
							),
							$files
						),
					)
					: array(
						array(
							'name'        => 'v9.0.0',
							'zipball_url' => 'https://api.github.com/source.zip',
						),
					)
			)
		);

		$api = new GitHubApi( Updater::REPOSITORY );
		$api->enableReleaseAssets( Updater::ZIP, 2 );
		$strategies = ( new \ReflectionMethod( $api, 'getUpdateDetectionStrategies' ) )->invoke( $api, 'master' );
		$this->assertArrayHasKey( 'latest_release', $strategies );

		foreach ( Updater::releases_only( $strategies ) as $strategy ) {
			$found = $strategy();
			if ( $found ) {
				return $found;
			}
		}

		return null;
	}

	public function test_an_update_is_the_attached_zip_with_the_release_notes(): void {
		$found = $this->latest( array( 'notes.txt', 'foundfirst-growth-hub.zip' ) );

		$this->assertSame( 'https://github.com/download/foundfirst-growth-hub.zip', $found->downloadUrl );
		$this->assertSame( '9.0.0', $found->version );
		$this->assertStringContainsString( '<strong>Better</strong> forms', $found->changelog );
	}

	public function test_a_release_without_our_zip_is_no_update(): void {
		$this->assertNull( $this->latest( array() ) );
		$this->assertNull( $this->latest( array( 'other.zip', 'foundfirst-growth-hub.zip.txt' ) ) );
	}

	public function test_the_release_zip_leaves_the_repo_docs_out(): void {
		$script = (string) file_get_contents( FFGH_DIR . 'bin/build-zip.sh' );

		$this->assertMatchesRegularExpression( '/^\s*rm -rf .*\bREADME\.md\b.*\bCHANGELOG\.md\b/m', $script );
	}
}
