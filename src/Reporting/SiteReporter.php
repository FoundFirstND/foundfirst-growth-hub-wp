<?php
/**
 * Sends the daily site report to Growth Hub.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Reporting;

use FoundFirst\GrowthHub\Api\HttpClient;
use FoundFirst\GrowthHub\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Runs from WP-Cron only (daily, plus once soon after activation or an update), never in a
 * visitor's page view. Short timeout, no retries, and every error is swallowed: if Growth Hub
 * can't be reached, the site never notices and tomorrow's report tries again.
 */
final class SiteReporter {

	/** Daily event. */
	public const DAILY_HOOK = 'ffgh_site_report';

	/** One-off event shortly after activation or an update. */
	public const SOON_HOOK = 'ffgh_site_report_soon';

	public const TIMEOUT = 5;

	/**
	 * Constructor.
	 *
	 * @param HttpClient $client API client.
	 */
	public function __construct( private HttpClient $client ) {}

	/**
	 * Send today's report. Never throws.
	 */
	public function send(): void {
		if ( '' === Options::site_key() ) {
			return;
		}

		try {
			$response = $this->client->request( 'POST', '/site-report', SiteReport::collect(), self::TIMEOUT );
			// Growth Hub answers 204 No Content.
			$ok = $response->status >= 200 && $response->status < 300;

			self::record( $ok, $ok ? 'Sent' : $response->describe() );
		} catch ( \Throwable $e ) {
			self::record( false, 'Error: ' . $e->getMessage() );
		}
	}

	/**
	 * Make sure the daily report is scheduled (about an hour from now, then every day).
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Report once in a couple of minutes (after activation or an update), so Growth Hub sees the
	 * new version without waiting a day.
	 */
	public static function schedule_soon(): void {
		if ( false === wp_next_scheduled( self::SOON_HOOK ) ) {
			wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, self::SOON_HOOK );
		}
	}

	/**
	 * Stop reporting (deactivation and uninstall).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		wp_clear_scheduled_hook( self::SOON_HOOK );
	}

	/**
	 * The last report's outcome, for the settings page.
	 *
	 * @return array{time: int, ok: bool, message: string}|null
	 */
	public static function last(): ?array {
		$last = get_option( Options::LAST_REPORT, null );

		return is_array( $last ) && isset( $last['time'], $last['ok'], $last['message'] ) ? $last : null;
	}

	/**
	 * Remember how the last report went.
	 *
	 * @param bool   $ok      Whether Growth Hub took it.
	 * @param string $message What happened (never the site key).
	 */
	private static function record( bool $ok, string $message ): void {
		Options::set(
			Options::LAST_REPORT,
			array(
				'time'    => time(),
				'ok'      => $ok,
				'message' => substr( $message, 0, 200 ),
			)
		);
	}
}
