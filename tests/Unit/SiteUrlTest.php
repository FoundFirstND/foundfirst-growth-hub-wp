<?php
/**
 * Site address tests: this site's own pages, local sites, and https for Growth Hub.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Tests\Unit;

use Brain\Monkey\Functions;
use FoundFirst\GrowthHub\Options;
use FoundFirst\GrowthHub\Settings\SettingsPage;
use FoundFirst\GrowthHub\SiteUrl;
use FoundFirst\GrowthHub\Tests\TestCase;

final class SiteUrlTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'home_url' )->justReturn( 'https://redriversnow.com' );
	}

	public function test_own_pages_match_by_exact_host_whatever_the_case_or_scheme(): void {
		foreach ( array( 'https://redriversnow.com', 'http://redriversnow.com/a?b=1', 'https://RedRiverSnow.com:443/a' ) as $url ) {
			$this->assertSame( $url, SiteUrl::own( $url ) );
		}
		foreach ( array( 'https://redriversnow.com.au/', 'https://redriversnow.community/', 'https://x.redriversnow.com/', 'https://a:b@redriversnow.com/', '//redriversnow.com/', '/contact', '' ) as $url ) {
			$this->assertSame( '', SiteUrl::own( $url ) );
		}
	}

	public function test_a_live_site_only_takes_https_for_growth_hub(): void {
		$this->assertNull( SettingsPage::clean_base_url( 'http://app.foundfirst.us' ) );
		$this->assertNull( SettingsPage::clean_base_url( 'ftp://app.foundfirst.us' ) );
		$this->assertNull( SettingsPage::clean_base_url( 'https://' ) );
		$this->assertSame( 'https://app.foundfirst.us', SettingsPage::clean_base_url( ' https://app.foundfirst.us/api/v1/ ' ) );
		$this->assertSame( 'https://app.foundfirst.us', SettingsPage::clean_base_url( 'app.foundfirst.us' ) );
		$this->assertSame( Options::DEFAULT_BASE_URL, SettingsPage::clean_base_url( '' ) );

		$this->options[ Options::BASE_URL ] = 'http://app.foundfirst.us';
		$this->assertSame( 'https://app.foundfirst.us', Options::base_url() );
	}

	public function test_a_local_site_may_use_http(): void {
		foreach ( array( 'http://foundfirst-wp.test', 'http://site.local', 'http://localhost:8080' ) as $home ) {
			Functions\when( 'home_url' )->justReturn( $home );
			$this->assertTrue( SiteUrl::is_local() );
		}
		$this->assertSame( 'http://growth-hub.test', SettingsPage::clean_base_url( 'http://growth-hub.test' ) );

		Functions\when( 'home_url' )->justReturn( 'https://contest.com' );
		$this->assertFalse( SiteUrl::is_local() );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
		$this->assertTrue( SiteUrl::is_local() );
	}
}
