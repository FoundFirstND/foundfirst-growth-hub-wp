<?php
/**
 * The form test REST route Growth Hub calls.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\FormTest;

use FoundFirst\GrowthHub\Api\HttpClient;
use FoundFirst\GrowthHub\Options;

defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/ffgh/v1/form-test (API.md, "Plugin-verified form tests").
 *
 * Growth Hub sends a one-time token and nothing else. The plugin claims it from Growth Hub with
 * its site key; only the claim's answer says which form to run and with what values. So a
 * forged or replayed request can't run anything. The route is registered only while
 * "Allow Growth Hub form tests" is on.
 */
final class FormTestEndpoint {

	public const NAMESPACE = 'ffgh/v1';
	public const ROUTE     = '/form-test';

	/** Most well-formed requests an hour. */
	public const HOURLY_LIMIT = 3;

	/** Seconds Growth Hub's claim may take. */
	public const CLAIM_TIMEOUT = 10;

	/** Transient: the requests this hour (count and window start). */
	public const RATE = 'ffgh_form_test_rate';

	/** Transient prefix (+ sha256 of the token): a token already received this hour. */
	public const SEEN = 'ffgh_form_test_seen_';

	/**
	 * Constructor.
	 *
	 * @param HttpClient                                   $http Growth Hub API client.
	 * @param \Closure(array<string, mixed>): array<string, mixed> $run  Runs the claimed test (FormTestRunner::run).
	 */
	public function __construct( private HttpClient $http, private \Closure $run ) {}

	/**
	 * The form test address for the site report, or null while form tests are off.
	 */
	public static function url(): ?string {
		return Options::form_tests_enabled() ? rest_url( self::NAMESPACE . self::ROUTE ) : null;
	}

	/**
	 * rest_api_init: register the route while form tests are on.
	 */
	public function register(): void {
		if ( ! Options::form_tests_enabled() ) {
			return;
		}

		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				// Public: Growth Hub has no WordPress login. The claim is the check.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handle Growth Hub's request.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function handle( $request ): \WP_REST_Response {
		[ $status, $body ] = $this->answer( (string) ( $request->get_param( 'token' ) ?? '' ) );

		$response = new \WP_REST_Response( $body, $status );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * The status and body for a token. Never throws.
	 *
	 * @param string $token The token Growth Hub sent.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	public function answer( string $token ): array {
		$data = null;

		try {
			if ( 1 !== preg_match( '/^[A-Za-z0-9]{40}$/', $token ) ) {
				return array( 400, array( 'error' => 'bad_token' ) );
			}

			$seen = self::SEEN . hash( 'sha256', $token );
			if ( false !== get_transient( $seen ) ) {
				return array( 409, array( 'error' => 'seen' ) );
			}

			if ( ! $this->allow() ) {
				return array( 429, array( 'error' => 'rate_limited' ) );
			}

			set_transient( $seen, 1, HOUR_IN_SECONDS );

			if ( '' === Options::site_key() ) {
				return array( 503, array( 'error' => 'not_connected' ) );
			}

			$claim = $this->http->request( 'POST', '/form-tests/claim', array( 'token' => $token ), self::CLAIM_TIMEOUT );
			$data  = is_array( $claim->body['data'] ?? null ) ? $claim->body['data'] : null;

			if ( 200 !== $claim->status || null === $data || ! is_string( $data['ref'] ?? null ) ) {
				return array( 403, array( 'error' => 'claim_failed' ) );
			}

			$result = ( $this->run )( $data );
		} catch ( \Throwable $e ) {
			$result = array(
				'ran'          => array(),
				'skipped'      => array(),
				'errors'       => array(),
				'runner_error' => 'exception',
				'message'      => mb_substr( $e->getMessage(), 0, 300 ),
			);
		}

		self::remember( $data['ref'] ?? '', $result );

		return array(
			200,
			$result + array(
				'elementor_pro'  => defined( 'ELEMENTOR_PRO_VERSION' ) ? (string) ELEMENTOR_PRO_VERSION : null,
				'plugin_version' => (string) FFGH_VERSION,
			),
		);
	}

	/**
	 * The last form test, for the settings page.
	 *
	 * @return array{time: int, ref: string, message: string}|null
	 */
	public static function last(): ?array {
		$last = get_option( Options::LAST_FORM_TEST, null );

		return is_array( $last ) && isset( $last['time'], $last['message'] ) ? $last : null;
	}

	/**
	 * Count this request; false once there were HOURLY_LIMIT this hour.
	 */
	private function allow(): bool {
		$now  = time();
		$rate = get_transient( self::RATE );
		$rate = is_array( $rate ) && isset( $rate['count'], $rate['since'] ) && $now - (int) $rate['since'] < HOUR_IN_SECONDS
			? $rate
			: array(
				'count' => 0,
				'since' => $now,
			);

		if ( (int) $rate['count'] >= self::HOURLY_LIMIT ) {
			return false;
		}

		++$rate['count'];
		set_transient( self::RATE, $rate, HOUR_IN_SECONDS );

		return true;
	}

	/**
	 * Save a one-line summary of the test for the settings page.
	 *
	 * @param mixed                $ref    The test's ref.
	 * @param array<string, mixed> $result What ran.
	 */
	private static function remember( $ref, array $result ): void {
		if ( isset( $result['runner_error'] ) ) {
			$message = 'Couldn\'t run the form (' . $result['runner_error'] . ').';
		} elseif ( array() !== ( $result['errors'] ?? array() ) ) {
			$message = 'An action failed: ' . implode( ', ', array_column( $result['errors'], 'action' ) ) . '.';
		} else {
			$message = 'Ran ' . ( array() === $result['ran'] ? 'nothing' : implode( ', ', $result['ran'] ) ) . '.';
		}

		if ( array() !== ( $result['skipped'] ?? array() ) ) {
			$message .= ' Skipped ' . implode( ', ', $result['skipped'] ) . '.';
		}

		Options::set(
			Options::LAST_FORM_TEST,
			array(
				'time'    => time(),
				'ref'     => is_string( $ref ) ? $ref : '',
				'message' => $message,
			)
		);
	}
}
