<?php
/**
 * Products\ProductSync tests.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Tests\Unit;

use Brain\Monkey\Functions;
use FoundFirst\GrowthHub\Api\Response;
use FoundFirst\GrowthHub\Leads\RetryPolicy;
use FoundFirst\GrowthHub\Options;
use FoundFirst\GrowthHub\Products\ProductSettings;
use FoundFirst\GrowthHub\Products\ProductSync;
use FoundFirst\GrowthHub\Tests\Fakes\FakeHttpClient;
use FoundFirst\GrowthHub\Tests\Fakes\FakeUnit;
use FoundFirst\GrowthHub\Tests\TestCase;

final class ProductSyncTest extends TestCase {

	/** @var array<int, array<string, mixed>> Post meta by post ID. */
	private array $meta = array();

	private FakeUnit $unit;

	private FakeHttpClient $http;

	protected function setUp(): void {
		parent::setUp();

		$this->options[ Options::SITE_KEY ]        = 'ghk_testkey12345';
		$this->options[ ProductSettings::ENABLED ] = '1';
		$this->options[ ProductSettings::MAPPING ] = array( 'available_terms' => array( 'available' ) );

		$this->unit = new FakeUnit();
		$this->unit->stub();
		$this->http = new FakeHttpClient();

		Functions\when( 'get_post_meta' )->alias( fn ( $id, $key ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( $id, $key ) {
				unset( $this->meta[ $id ][ $key ] );
				return true;
			}
		);
	}

	private function sync(): ProductSync {
		return new ProductSync( $this->http, new RetryPolicy() );
	}

	public function test_saving_a_published_unit_schedules_one_send_a_minute_later(): void {
		ProductSync::schedule( 812 );
		ProductSync::schedule( 812 );

		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( ProductSync::SEND_HOOK, $this->scheduled[0][1] );
		$this->assertEqualsWithDelta( time() + ProductSync::DELAY, $this->scheduled[0][0], 2 );
	}

	public function test_nothing_is_scheduled_when_off_for_other_types_drafts_or_existing_units(): void {
		$this->options[ ProductSettings::ENABLED ] = '0';
		ProductSync::schedule( 812 );

		$this->options[ ProductSettings::ENABLED ] = '1';
		$this->unit->post_type                     = 'page';
		ProductSync::schedule( 812 );

		$this->unit->post_type = 'unit';
		$this->unit->status    = 'draft';
		ProductSync::schedule( 812 );

		$this->unit->status                        = 'publish';
		$this->meta[812][ ProductSync::META_SEEN ] = time();
		ProductSync::schedule( 812 );

		$this->assertSame( array(), $this->scheduled );
	}

	public function test_the_first_send_goes_once_published_and_available(): void {
		$this->http->push(
			new Response(
				202,
				array(
					'result' => 'started',
					'id'     => 1,
				)
			)
		);

		$this->sync()->send( 812 );

		$this->assertCount( 1, $this->http->requests );
		$this->assertSame( 'POST', $this->http->requests[0]['method'] );
		$this->assertSame( '/products', $this->http->requests[0]['path'] );
		$this->assertSame( 'unit:812', $this->http->requests[0]['body']['external_id'] );
		$this->assertNotEmpty( $this->meta[812][ ProductSync::META_SENT ] );
		$this->assertTrue( ProductSettings::last()['ok'] );
		$this->assertStringContainsString( 'sent (started)', ProductSettings::last()['message'] );
	}

	public function test_a_unit_that_isnt_available_yet_is_not_sent_until_it_is(): void {
		$this->unit->terms['unit_status'] = array(
			array(
				'slug' => 'coming-soon',
				'name' => 'Coming Soon',
			),
		);
		$this->sync()->send( 812 );
		$this->assertSame( array(), $this->http->requests );

		$this->unit->terms['unit_status'] = array(
			array(
				'slug' => 'available',
				'name' => 'Available',
			),
		);
		$this->http->push( new Response( 202, array( 'result' => 'started' ) ) );
		$this->sync()->send( 812 );
		$this->assertCount( 1, $this->http->requests );
	}

	public function test_the_same_details_again_are_not_sent_but_a_change_or_a_sale_is(): void {
		$this->http->push( new Response( 202, array( 'result' => 'started' ) ), new Response( 200, array( 'result' => 'redrafting' ) ), new Response( 200, array( 'result' => 'skipped' ) ) );

		$this->sync()->send( 812 );
		$this->sync()->send( 812 );
		$this->assertCount( 1, $this->http->requests );

		$this->unit->values['sale_price'] = '39995';
		$this->sync()->send( 812 );
		$this->assertSame( 39995.0, $this->http->requests[1]['body']['sale_price'] );

		$this->unit->terms['unit_status'] = array(
			array(
				'slug' => 'sold',
				'name' => 'Sold',
			),
		);
		$this->sync()->send( 812 );
		$this->assertFalse( $this->http->requests[2]['body']['available'] );
		$this->assertSame( 'Sold', $this->http->requests[2]['body']['status_label'] );
	}

	public function test_growth_hub_unreachable_is_retried_through_wp_cron(): void {
		$this->http->push( Response::transport_error( 'cURL error 28: timed out' ), new Response( 503 ), new Response( 202, array( 'result' => 'started' ) ) );

		$this->sync()->send( 812 );
		$this->assertSame( 1, $this->meta[812][ ProductSync::META_ATTEMPTS ] );
		$this->assertCount( 1, $this->scheduled );
		$this->assertEqualsWithDelta( time() + 60, $this->scheduled[0][0], 2 );
		$this->assertArrayNotHasKey( ProductSync::META_SENT, $this->meta[812] );

		$this->sync()->send( 812 );
		$this->assertEqualsWithDelta( time() + 300, $this->scheduled[1][0], 2 );

		$this->sync()->send( 812 );
		$this->assertNotEmpty( $this->meta[812][ ProductSync::META_SENT ] );
		$this->assertArrayNotHasKey( ProductSync::META_ATTEMPTS, $this->meta[812] );
	}

	public function test_a_refused_product_is_not_retried(): void {
		$this->http->push( new Response( 422, array( 'message' => 'The product link must be on this business\'s website.' ) ) );

		$this->sync()->send( 812 );

		$this->assertSame( array(), $this->scheduled );
		$this->assertArrayNotHasKey( ProductSync::META_SENT, $this->meta[812] ?? array() );
		$this->assertFalse( ProductSettings::last()['ok'] );
		$this->assertStringContainsString( 'HTTP 422', ProductSettings::last()['message'] );
	}

	public function test_retries_stop_after_a_day(): void {
		$this->meta[812][ ProductSync::META_FIRST ]    = time() - RetryPolicy::GIVE_UP_AFTER - 1;
		$this->meta[812][ ProductSync::META_ATTEMPTS ] = 20;
		$this->http->push( new Response( 500 ) );

		$this->sync()->send( 812 );

		$this->assertSame( array(), $this->scheduled );
		$this->assertStringContainsString( 'not sent', ProductSettings::last()['message'] );
	}

	public function test_without_a_site_key_or_switched_off_nothing_is_sent(): void {
		unset( $this->options[ Options::SITE_KEY ] );
		$this->sync()->send( 812 );

		$this->options[ Options::SITE_KEY ]        = 'ghk_testkey12345';
		$this->options[ ProductSettings::ENABLED ] = '0';
		$this->sync()->send( 812 );

		$this->assertSame( array(), $this->http->requests );
	}

	public function test_switching_on_marks_units_already_published_as_seen_and_they_are_never_sent(): void {
		Functions\when( 'get_posts' )->justReturn( array( 812, 813 ) );
		$this->meta[813][ ProductSync::META_SENT ] = time();

		$this->assertSame( 1, ProductSync::mark_existing_seen() );
		$this->assertNotEmpty( $this->meta[812][ ProductSync::META_SEEN ] );
		$this->assertArrayNotHasKey( ProductSync::META_SEEN, $this->meta[813] );

		$this->sync()->send( 812 );
		$this->assertSame( array(), $this->http->requests );
	}

	public function test_a_unit_without_a_photo_is_recorded_and_not_sent(): void {
		$this->unit->thumbnail         = 0;
		$this->unit->values['photo_1'] = '';

		$this->sync()->send( 812 );

		$this->assertSame( array(), $this->http->requests );
		$this->assertStringContainsString( 'No photo', ProductSettings::last()['message'] );
	}

	public function test_errors_never_escape_the_cron_run(): void {
		Functions\when( 'get_field_objects' )->alias(
			static function () {
				throw new \RuntimeException( 'ACF exploded' );
			}
		);

		$this->sync()->send( 812 );

		$this->assertSame( 'Error: ACF exploded', ProductSettings::last()['message'] );
	}
}
