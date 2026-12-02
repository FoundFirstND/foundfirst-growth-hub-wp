<?php
/**
 * Runs when the plugin is deleted from the Plugins screen (not on deactivation).
 * Removes the queue table, every ffgh_ option and transient, the cron events, and the product
 * posts markers on each product.
 *
 * @package FoundFirst\GrowthHub
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

wp_clear_scheduled_hook( 'ffgh_process_queue' );
wp_clear_scheduled_hook( 'ffgh_queue_sweep' );
wp_clear_scheduled_hook( 'ffgh_site_report' );
wp_clear_scheduled_hook( 'ffgh_site_report_soon' );
wp_unschedule_hook( 'ffgh_send_product' );

// Product posts: what was sent or seen, per product.
foreach ( array( '_ffgh_product_seen', '_ffgh_product_sent_at', '_ffgh_product_hash', '_ffgh_product_attempts', '_ffgh_product_first_try' ) as $ffgh_meta_key ) {
	delete_post_meta_by_key( $ffgh_meta_key );
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ffgh_lead_queue" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( 'ffgh_' ) . '%',
		$wpdb->esc_like( '_transient_ffgh_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_ffgh_' ) . '%'
	)
);
// phpcs:enable

wp_cache_flush();
