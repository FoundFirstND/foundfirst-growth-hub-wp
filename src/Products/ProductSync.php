<?php
/**
 * Sends product posts to Growth Hub.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Products;

use FoundFirst\GrowthHub\Api\HttpClient;
use FoundFirst\GrowthHub\Api\Response;
use FoundFirst\GrowthHub\Leads\RetryPolicy;
use FoundFirst\GrowthHub\Options;

defined( 'ABSPATH' ) || exit;

/**
 * When a product (e.g. a Unit) is saved, a send is scheduled about a minute later through
 * WP-Cron, so ACF's fields and the taxonomy boxes have all been saved by then (the block editor
 * saves them in separate requests). The send then decides:
 *
 * - never sent before: sent only when it's published and available, so a unit goes to Growth
 *   Hub the first time it's both (a unit published as "Coming soon" goes when it turns
 *   Available);
 * - sent before: a change (a new price, sold, pending) is sent too, so Growth Hub can redraft
 *   it or skip a post that hasn't gone out yet; the same details again are not;
 * - units that already existed when product posts were switched on are marked as seen and
 *   never sent, so the existing inventory isn't posted.
 *
 * Nothing runs in a visitor's page view. A timeout, 429 or 5xx is retried with the lead
 * backoff (1, 5, 15, 60 minutes, then hourly) for up to a day; 401, 422 and other 4xx never are.
 */
final class ProductSync {

	/** Cron hook: send one product (args: post ID). */
	public const SEND_HOOK = 'ffgh_send_product';

	/** Seconds between a save and the send. */
	public const DELAY = 60;

	public const TIMEOUT = 10;

	/** Post meta. */
	public const META_SEEN     = '_ffgh_product_seen';
	public const META_SENT     = '_ffgh_product_sent_at';
	public const META_HASH     = '_ffgh_product_hash';
	public const META_ATTEMPTS = '_ffgh_product_attempts';
	public const META_FIRST    = '_ffgh_product_first_try';

	/**
	 * Constructor.
	 *
	 * @param HttpClient  $client API client.
	 * @param RetryPolicy $policy Retry rules (shared with leads).
	 */
	public function __construct( private HttpClient $client, private RetryPolicy $policy ) {}

	/**
	 * Save hooks call this: schedule a send for a product, once. Never throws.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function schedule( int $post_id ): void {
		try {
			if ( ! ProductSettings::enabled() || get_post_type( $post_id ) !== ProductSettings::get( 'post_type' ) || 'publish' !== get_post_status( $post_id ) ) {
				return;
			}

			if ( get_post_meta( $post_id, self::META_SEEN, true ) ) {
				return;
			}

			if ( false === wp_next_scheduled( self::SEND_HOOK, array( $post_id ) ) ) {
				wp_schedule_single_event( time() + self::DELAY, self::SEND_HOOK, array( $post_id ) );
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // Saving a post must never fail because of Growth Hub.
		}
	}

	/**
	 * Cron: send one product if it should go. Never throws.
	 *
	 * @param int $post_id Post ID.
	 */
	public function send( int $post_id ): void {
		try {
			$this->attempt( $post_id );
		} catch ( \Throwable $e ) {
			ProductSettings::record( 'Error: ' . $e->getMessage(), false );
		}
	}

	/**
	 * Mark every product already published as seen (never sent). Run when product posts are
	 * switched on or the post type changes. Returns how many were marked.
	 */
	public static function mark_existing_seen(): int {
		$ids = get_posts(
			array(
				'post_type'      => (string) ProductSettings::get( 'post_type' ),
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		$marked = 0;
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( ! get_post_meta( (int) $id, self::META_SENT, true ) && ! get_post_meta( (int) $id, self::META_SEEN, true ) ) {
				update_post_meta( (int) $id, self::META_SEEN, time() );
				++$marked;
			}
		}

		return $marked;
	}

	/**
	 * The send itself.
	 *
	 * @param int $post_id Post ID.
	 */
	private function attempt( int $post_id ): void {
		if ( ! ProductSettings::enabled() || '' === Options::site_key() ) {
			return;
		}

		if ( get_post_type( $post_id ) !== ProductSettings::get( 'post_type' ) || 'publish' !== get_post_status( $post_id ) || get_post_meta( $post_id, self::META_SEEN, true ) ) {
			return;
		}

		$built = ProductPayload::build( $post_id );
		if ( null === $built['payload'] ) {
			ProductSettings::record( self::title( $post_id ) . ': not sent. ' . $built['problem'], false );
			return;
		}

		$payload   = $built['payload'];
		$sent      = (bool) get_post_meta( $post_id, self::META_SENT, true );
		$hash      = md5( (string) wp_json_encode( $payload ) );
		$last_hash = (string) get_post_meta( $post_id, self::META_HASH, true );

		// First time: only while available. After that: only when something changed.
		if ( ( ! $sent && ! $payload['available'] ) || ( $sent && $hash === $last_hash ) ) {
			$this->clear_retries( $post_id );
			return;
		}

		$response = $this->client->request( 'POST', '/products', $payload, self::TIMEOUT );

		if ( $response->status >= 200 && $response->status < 300 ) {
			if ( ! $sent ) {
				update_post_meta( $post_id, self::META_SENT, time() );
			}
			update_post_meta( $post_id, self::META_HASH, $hash );
			$this->clear_retries( $post_id );

			$result = is_array( $response->body ) && is_string( $response->body['result'] ?? null ) ? $response->body['result'] : 'ok';
			ProductSettings::record( self::title( $post_id ) . ': sent (' . $result . ')', true );

			return;
		}

		$this->after_failure( $post_id, $response );
	}

	/**
	 * Retry a timeout, 429 or 5xx later; record anything else and stop.
	 *
	 * @param int      $post_id  Post ID.
	 * @param Response $response The failed response.
	 */
	private function after_failure( int $post_id, Response $response ): void {
		$attempts = (int) get_post_meta( $post_id, self::META_ATTEMPTS, true ) + 1;
		$first    = (int) get_post_meta( $post_id, self::META_FIRST, true );
		$first    = $first > 0 ? $first : time();

		[ $outcome, $next ] = $this->policy->decide( $response, $attempts, $first + RetryPolicy::GIVE_UP_AFTER, time() );

		if ( RetryPolicy::RETRY === $outcome ) {
			update_post_meta( $post_id, self::META_ATTEMPTS, $attempts );
			update_post_meta( $post_id, self::META_FIRST, $first );
			wp_schedule_single_event( $next, self::SEND_HOOK, array( $post_id ) );
			ProductSettings::record( self::title( $post_id ) . ': will retry (' . $response->describe() . ')', false );

			return;
		}

		$this->clear_retries( $post_id );
		ProductSettings::record( self::title( $post_id ) . ': not sent (' . $response->describe() . ')', false );
	}

	/**
	 * Forget retry counters.
	 *
	 * @param int $post_id Post ID.
	 */
	private function clear_retries( int $post_id ): void {
		delete_post_meta( $post_id, self::META_ATTEMPTS );
		delete_post_meta( $post_id, self::META_FIRST );
	}

	/**
	 * A product's title for the settings page.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function title( int $post_id ): string {
		$title = trim( wp_strip_all_tags( (string) get_post_field( 'post_title', $post_id ) ) );

		return '' !== $title ? $title : '#' . $post_id;
	}
}
