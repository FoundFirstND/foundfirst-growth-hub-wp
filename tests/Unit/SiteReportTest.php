<?php
/**
 * Reporting\SiteReport and Reporting\SiteReporter tests.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Tests\Unit;

use Brain\Monkey\Functions;
use FoundFirst\GrowthHub\Api\Response;
use FoundFirst\GrowthHub\Options;
use FoundFirst\GrowthHub\Reporting\SiteReport;
use FoundFirst\GrowthHub\Reporting\SiteReporter;
use FoundFirst\GrowthHub\Tests\Fakes\FakeHttpClient;
use FoundFirst\GrowthHub\Tests\TestCase;

final class SiteReportTest extends TestCase {

	/** @var array<string, mixed> */
	private array $site_transients = array();

	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			define( 'HOUR_IN_SECONDS', 3600 );
			define( 'MINUTE_IN_SECONDS', 60 );
		}

		$theme = new class() {
			public function get( string $field ): string {
				return array(
					'Name'    => 'Hello Elementor',
					'Version' => '3.4.4',
				)[ $field ] ?? '';
			}
		};

		Functions\when( 'wp_get_theme' )->justReturn( $theme );
		Functions\when( 'get_bloginfo' )->alias( fn ( $what ) => 'version' === $what ? '6.9.1' : '' );
		Functions\when( 'rest_url' )->alias( fn ( $path ) => 'https://example.test/wp-json/' . $path );
		Functions\when( 'get_site_transient' )->alias( fn ( $name ) => $this->site_transients[ $name ] ?? false );
		Functions\when( 'wp_schedule_event' )->alias(
			function ( $timestamp, $recurrence, $hook ) {
				$this->scheduled[] = array( $timestamp, $hook );
				return true;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( $hook ) {
				$this->scheduled = array_values( array_filter( $this->scheduled, fn ( $event ) => $event[1] !== $hook ) );
				return 1;
			}
		);
	}

	private function updates_waiting(): void {
		$this->site_transients['update_plugins'] = (object) array(
			'response' => array(
				'elementor/elementor.php'  => (object) array( 'slug' => 'elementor' ),
				'wordpress-seo/wp-seo.php' => (object) array( 'slug' => 'wordpress-seo' ),
				'hello.php'                => (object) array(),
			),
		);
		$this->site_transients['update_core']    = (object) array(
			'updates' => array(
				(object) array(
					'response' => 'upgrade',
					'current'  => '6.9.2',
				),
			),
		);
	}

	public function test_reports_versions_theme_and_reading_setting_without_plugin_names_by_default(): void {
		$this->options['blog_public'] = '1';

		$report = SiteReport::collect();

		$this->assertSame(
			array(
				'plugin_version'     => '0.0.0-test',
				'wp_version'         => '6.9.1',
				'php_version'        => PHP_VERSION,
				'site_url'           => 'https://example.test',
				'theme'              => 'Hello Elementor',
				'theme_version'      => '3.4.4',
				'plugin_updates'     => 0,
				'core_update'        => null,
				'search_discouraged' => false,
				'form_test_url'      => 'https://example.test/wp-json/ffgh/v1/form-test',
			),
			$report
		);
	}

	public function test_the_form_test_address_is_left_out_while_form_tests_are_off(): void {
		$this->options[ Options::FORM_TESTS ] = '0';

		$this->assertArrayNotHasKey( 'form_test_url', SiteReport::collect() );
	}

	public function test_counts_updates_from_the_cached_checks_and_names_them_only_when_allowed(): void {
		$this->updates_waiting();
		$this->options['blog_public'] = '0';

		$report = SiteReport::collect();
		$this->assertSame( 3, $report['plugin_updates'] );
		$this->assertSame( '6.9.2', $report['core_update'] );
		$this->assertTrue( $report['search_discouraged'] );
		$this->assertArrayNotHasKey( 'plugin_update_names', $report );

		$this->options[ Options::REPORT_NAMES ] = '1';
		$this->assertSame( array( 'elementor', 'wordpress-seo', 'hello' ), SiteReport::collect()['plugin_update_names'] );
	}

	public function test_an_up_to_date_core_is_no_update(): void {
		$this->site_transients['update_core'] = (object) array(
			'updates' => array(
				(object) array(
					'response' => 'latest',
					'current'  => '6.9.1',
				),
			),
		);

		$this->assertNull( SiteReport::collect()['core_update'] );
	}

	public function test_sends_the_report_with_a_short_timeout_and_records_success(): void {
		$this->options[ Options::SITE_KEY ] = 'ghk_abc';
		$client                             = ( new FakeHttpClient() )->push( new Response( 204 ) );

		( new SiteReporter( $client ) )->send();

		$this->assertSame( 'POST', $client->requests[0]['method'] );
		$this->assertSame( '/site-report', $client->requests[0]['path'] );
		$this->assertSame( 5, $client->requests[0]['timeout'] );
		$this->assertSame( '6.9.1', $client->requests[0]['body']['wp_version'] );
		$this->assertTrue( SiteReporter::last()['ok'] );
		$this->assertSame( 'Sent', SiteReporter::last()['message'] );
	}

	public function test_growth_hub_down_or_refusing_is_recorded_and_never_thrown(): void {
		$this->options[ Options::SITE_KEY ] = 'ghk_abc';

		( new SiteReporter( ( new FakeHttpClient() )->push( Response::transport_error( 'cURL error 28: timed out' ) ) ) )->send();
		$this->assertFalse( SiteReporter::last()['ok'] );
		$this->assertSame( 'cURL error 28: timed out', SiteReporter::last()['message'] );

		( new SiteReporter( ( new FakeHttpClient() )->push( new Response( 500, array( 'message' => 'Server Error' ) ) ) ) )->send();
		$this->assertSame( 'HTTP 500 Server Error', SiteReporter::last()['message'] );

		// A client that throws (it never should) still can't break the cron run.
		( new SiteReporter( new FakeHttpClient() ) )->send();
		$this->assertStringStartsWith( 'Error: Unexpected request', SiteReporter::last()['message'] );
	}

	public function test_no_site_key_sends_nothing(): void {
		$client = new FakeHttpClient();

		( new SiteReporter( $client ) )->send();

		$this->assertSame( array(), $client->requests );
		$this->assertNull( SiteReporter::last() );
	}

	public function test_schedules_a_daily_report_and_one_soon_once_and_unschedules_both(): void {
		SiteReporter::schedule();
		SiteReporter::schedule();
		SiteReporter::schedule_soon();
		SiteReporter::schedule_soon();

		$this->assertSame( array( SiteReporter::DAILY_HOOK, SiteReporter::SOON_HOOK ), array_column( $this->scheduled, 1 ) );

		SiteReporter::unschedule();
		$this->assertSame( array(), $this->scheduled );
	}
}
