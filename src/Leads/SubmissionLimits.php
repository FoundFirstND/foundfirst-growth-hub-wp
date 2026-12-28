<?php
/**
 * How many reports and email signups are accepted.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Leads;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Hourly limits per visitor and per site for the Google Profile Check's report form and the email
 * signup form. Contact and other form leads never come through here: they are never limited.
 *
 * Counts are short-lived transients (clearing them only starts the hour again). A visitor's address
 * is only used scrambled.
 */
final class SubmissionLimits {

	public const REPORT = 'report';
	public const SIGNUP = 'signup';

	/** Accepted per hour. */
	private const HOURLY = array(
		self::REPORT => array(
			'visitor' => 5,
			'site'    => 60,
		),
		self::SIGNUP => array(
			'visitor' => 10,
			'site'    => 100,
		),
	);

	/** Sent right away per minute, both forms together; the rest wait a minute in the queue. */
	private const SEND_NOW = 10;

	private const PREFIX = 'ffgh_limit_';

	/**
	 * Current time source.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Constructor.
	 *
	 * @param Closure|null $clock Returns the current Unix time (tests).
	 */
	public function __construct( ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn (): int => time();
	}

	/**
	 * Count a complete, valid submission. False when the visitor or the site is over its limit.
	 *
	 * @param string $form REPORT or SIGNUP.
	 * @param string $ip   Visitor's address, or '' when unknown (then only the site's limit applies).
	 */
	public function allow( string $form, string $ip ): bool {
		/**
		 * Filters the hourly limits for reports and email signups.
		 *
		 * @param array{visitor: int, site: int} $limits Accepted per hour.
		 * @param string                         $form   "report" or "signup".
		 */
		$limits = (array) apply_filters( 'ffgh_submission_limits', self::HOURLY[ $form ], $form );
		$hour   = intdiv( ( $this->clock )(), 3600 );
		$keys   = array( 'site' => $this->key( $form, 'site', $hour ) );
		if ( '' !== $ip ) {
			$keys['visitor'] = $this->key( $form, self::network( $ip ), $hour );
		}

		foreach ( $keys as $who => $key ) {
			if ( (int) get_transient( $key ) >= max( 1, (int) ( $limits[ $who ] ?? self::HOURLY[ $form ][ $who ] ) ) ) {
				return false;
			}
		}
		foreach ( $keys as $key ) {
			set_transient( $key, (int) get_transient( $key ) + 1, 3600 );
		}

		return true;
	}

	/**
	 * Whether an accepted one goes out right away, or waits a minute so form leads keep their room.
	 */
	public function send_now(): bool {
		$key  = $this->key( 'send', 'minute', intdiv( ( $this->clock )(), 60 ) );
		$sent = (int) get_transient( $key );
		if ( $sent >= self::SEND_NOW ) {
			return false;
		}

		set_transient( $key, $sent + 1, 120 );

		return true;
	}

	/**
	 * A counter's transient name.
	 *
	 * @param string $what   What is counted.
	 * @param string $who    Whose count.
	 * @param int    $period The hour or minute.
	 */
	private function key( string $what, string $who, int $period ): string {
		return self::PREFIX . substr( hash_hmac( 'sha256', $what . '|' . $who . '|' . $period, wp_salt( 'nonce' ) ), 0, 32 );
	}

	/**
	 * The address, or for IPv6 its /64 network (one household or phone has a whole /64).
	 *
	 * @param string $ip A valid address.
	 */
	private static function network( string $ip ): string {
		$packed = inet_pton( $ip );

		return is_string( $packed ) && 16 === strlen( $packed ) ? bin2hex( substr( $packed, 0, 8 ) ) : $ip;
	}
}
