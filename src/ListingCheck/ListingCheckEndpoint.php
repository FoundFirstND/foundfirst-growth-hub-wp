<?php
/**
 * The Google Profile Check's REST routes: the browser talks to these, they talk to Growth Hub.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\ListingCheck;

use FoundFirst\GrowthHub\Api\HttpClient;
use FoundFirst\GrowthHub\Api\Response;
use FoundFirst\GrowthHub\Leads\LeadPayload;
use FoundFirst\GrowthHub\Leads\LeadSender;
use FoundFirst\GrowthHub\Leads\Status;
use FoundFirst\GrowthHub\Leads\VisitorIp;

defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/ffgh/v1/listing-check         name, city, turnstile_token → Growth Hub's check
 * POST /wp-json/ffgh/v1/listing-check/match   uuid, place_id (optional) → "Not your business?"
 * POST /wp-json/ffgh/v1/listing-check/report  the report form → the lead queue (POST /leads)
 *
 * The site key stays on the server. Google's answers pass straight through to the browser with
 * Cache-Control: no-store: nothing is kept in WordPress (no transients, options or logs), because
 * Google's terms don't allow it. Every answer is one of a few known shapes, and anything
 * unexpected (Growth Hub down, a bad key) is the Busy message, never an error page.
 *
 * Public routes, no nonce: pages are cached longer than a nonce lives. Growth Hub checks the
 * Turnstile token and limits each visitor and site; the report form's consent wording is signed.
 */
final class ListingCheckEndpoint {

	public const NAMESPACE = 'ffgh/v1';
	public const ROUTE     = '/listing-check';

	/** Growth Hub may call Google three times while we wait (API.md: allow 15 seconds). */
	public const TIMEOUT = 15;

	/** The form name on the lead (Growth Hub uses the same default). */
	public const FORM_NAME = 'Google listing check';

	/** The hidden field people never see; bots fill it in. */
	public const HONEYPOT = 'website';

	private const UUID     = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
	private const PLACE_ID = '/^[A-Za-z0-9_-]{1,300}$/';

	/** Error codes passed on to the browser as they are; any other answer is "busy". */
	private const KNOWN_ERRORS = array( 'bot_check_failed', 'too_many_checks', 'too_many_tries', 'not_found', 'not_offered', 'busy' );

	/**
	 * Constructor.
	 *
	 * @param HttpClient $http   Growth Hub client.
	 * @param LeadSender $sender Queues the report form's lead.
	 */
	public function __construct( private HttpClient $http, private LeadSender $sender ) {}

	/**
	 * The check route's URL, for the form's markup.
	 */
	public static function url(): string {
		return rest_url( self::NAMESPACE . self::ROUTE );
	}

	/**
	 * Register the routes.
	 */
	public function register(): void {
		$routes = array(
			''        => 'check',
			'/match'  => 'match',
			'/report' => 'report',
		);

		foreach ( $routes as $suffix => $method ) {
			register_rest_route(
				self::NAMESPACE,
				self::ROUTE . $suffix,
				array(
					'methods'             => 'POST',
					'callback'            => fn ( $request ) => self::respond( $this->{$method}( self::params( $request ) ) ),
					// Public: visitors have no WordPress login. See the class comment.
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	/**
	 * A new check.
	 *
	 * @param array $params Request fields.
	 * @return array{0: int, 1: array}
	 */
	public function check( array $params ): array {
		try {
			if ( '' !== self::field( $params, self::HONEYPOT ) ) {
				return array( 422, array( 'error' => 'bot_check_failed' ) );
			}

			$name  = LeadPayload::text( sanitize_text_field( self::field( $params, 'name' ) ), 120 );
			$city  = LeadPayload::text( sanitize_text_field( self::field( $params, 'city' ) ), 120 );
			$token = LeadPayload::text( self::field( $params, 'turnstile_token' ), 2048 );

			if ( '' === $name || '' === $city ) {
				return array( 422, array( 'error' => 'invalid' ) );
			}
			if ( '' === $token ) {
				return array( 422, array( 'error' => 'bot_check_failed' ) );
			}

			$ip = VisitorIp::get();
			if ( '' === $ip ) {
				return self::busy();
			}

			$body = array(
				'name'            => $name,
				'city'            => $city,
				'turnstile_token' => $token,
				'ip'              => $ip,
			);

			$page = self::page_url( $params );
			if ( '' !== $page ) {
				$body['page_url'] = $page;
			}

			return self::relay( $this->http->request( 'POST', '/listing-checks', $body, self::TIMEOUT ) );
		} catch ( \Throwable $e ) {
			unset( $e );
			return self::busy();
		}
	}

	/**
	 * "Not your business?": the list of other listings, or the one picked from it.
	 *
	 * @param array $params Request fields.
	 * @return array{0: int, 1: array}
	 */
	public function match( array $params ): array {
		try {
			$uuid  = self::field( $params, 'uuid' );
			$place = self::field( $params, 'place_id' );

			if ( 1 !== preg_match( self::UUID, $uuid ) || ( '' !== $place && 1 !== preg_match( self::PLACE_ID, $place ) ) ) {
				return array( 422, array( 'error' => 'invalid' ) );
			}

			$body = '' !== $place ? array( 'place_id' => $place ) : array();

			return self::relay( $this->http->request( 'POST', '/listing-checks/' . strtolower( $uuid ) . '/match', $body, self::TIMEOUT ) );
		} catch ( \Throwable $e ) {
			unset( $e );
			return self::busy();
		}
	}

	/**
	 * The report form: queue the lead (an outage delays it, never loses it). A bot (honeypot) or
	 * a form whose consent wording doesn't match its signature gets the same "on the way" answer,
	 * and nothing is sent. A form without the SMS box (the default) sends no wording: the lead
	 * goes with no text consent.
	 *
	 * @param array $params Request fields.
	 * @return array{0: int, 1: array}
	 */
	public function report( array $params ): array {
		$done = array( 200, array( 'ok' => true ) );

		try {
			if ( '' !== self::field( $params, self::HONEYPOT ) ) {
				return $done;
			}

			$uuid    = self::field( $params, 'uuid' );
			$name    = LeadPayload::text( sanitize_text_field( self::field( $params, 'name' ) ), 255 );
			$email   = sanitize_email( self::field( $params, 'email' ) );
			$consent = self::field( $params, 'consent_text' );

			if ( 1 !== preg_match( self::UUID, $uuid ) || '' === $name || ! is_email( $email ) ) {
				return array( 422, array( 'error' => 'invalid' ) );
			}

			if ( '' !== $consent && ! hash_equals( self::sign( $consent ), self::field( $params, 'sig' ) ) ) {
				return $done;
			}

			$payload                  = LeadPayload::build(
				array(
					'idempotency_key' => wp_generate_uuid4(),
					'name'            => $name,
					'email'           => $email,
					'phone'           => sanitize_text_field( self::field( $params, 'phone' ) ),
					'page_url'        => self::page_url( $params ),
					'form_name'       => self::FORM_NAME,
					'sms_consent'     => '' !== $consent && in_array( self::field( $params, 'sms_consent' ), array( '1', 'true' ), true ),
					'consent_text'    => $consent,
					'submitted_at'    => wp_date( 'c' ),
					'ip'              => VisitorIp::get(),
				)
			);
			$payload['listing_check'] = strtolower( $uuid );

			$this->sender->submit( $payload );
		} catch ( \Throwable $e ) {
			Status::record_error( time(), 0, 'Google Profile Check report form error: ' . $e->getMessage() );
		}

		return $done;
	}

	/**
	 * The signature over the report form's consent wording. Stable across page caches (unlike a
	 * nonce); changes only if the site's salts do.
	 *
	 * @param string $consent Consent wording.
	 */
	public static function sign( string $consent ): string {
		return wp_hash( 'listing-check' . "\n" . $consent, 'nonce' );
	}

	/**
	 * Turn Growth Hub's answer into one of the shapes the browser knows. Only the answer's own
	 * fields go through, never the request or a message from the server.
	 *
	 * @param Response $response Growth Hub's answer.
	 * @return array{0: int, 1: array}
	 */
	public static function relay( Response $response ): array {
		$body = is_array( $response->body ) ? $response->body : array();

		if ( 200 === $response->status && is_array( $body['data'] ?? null ) ) {
			return array( 200, array( 'data' => $body['data'] ) );
		}

		$error   = is_string( $body['error'] ?? null ) ? $body['error'] : '';
		$contact = self::contact( $body['contact'] ?? null );

		if ( 422 === $response->status && isset( $body['errors'] ) ) {
			return array( 422, array( 'error' => 'invalid' ) );
		}

		if ( in_array( $response->status, array( 404, 422, 429, 503 ), true ) && in_array( $error, self::KNOWN_ERRORS, true ) ) {
			// "stale": the token was invalid, expired or used, so the browser may get a new one and try once more.
			$reason = 'bot_check_failed' === $error && 'stale' === ( $body['reason'] ?? null ) ? 'stale' : null;

			return array(
				$response->status,
				array_filter(
					array(
						'error'   => $error,
						'reason'  => $reason,
						'contact' => $contact,
					)
				),
			);
		}

		// not_enabled, a bad key, Growth Hub down or slow: the visitor sees the Busy message.
		return self::busy( $contact );
	}

	/**
	 * The Busy answer.
	 *
	 * @param array|null $contact The business's contact details, when Growth Hub sent them.
	 * @return array{0: int, 1: array}
	 */
	private static function busy( ?array $contact = null ): array {
		return array(
			503,
			array_filter(
				array(
					'error'   => 'busy',
					'contact' => $contact,
				)
			),
		);
	}

	/**
	 * The contact block's four text fields, or null.
	 *
	 * @param mixed $contact From Growth Hub.
	 */
	private static function contact( $contact ): ?array {
		if ( ! is_array( $contact ) ) {
			return null;
		}

		$out = array();
		foreach ( array( 'text_number', 'email', 'text_body', 'email_subject' ) as $key ) {
			$out[ $key ] = is_string( $contact[ $key ] ?? null ) ? LeadPayload::text( $contact[ $key ], 500 ) : null;
		}

		return $out;
	}

	/**
	 * The page the form is on, when it's this site's.
	 *
	 * @param array $params Request fields.
	 */
	private static function page_url( array $params ): string {
		$url = esc_url_raw( self::field( $params, 'page_url' ), array( 'http', 'https' ) );

		return '' !== $url && str_starts_with( $url, home_url() ) ? LeadPayload::text( $url, 2048 ) : '';
	}

	/**
	 * The request's fields (JSON body or form).
	 *
	 * @param mixed $request WP_REST_Request.
	 */
	private static function params( $request ): array {
		$params = is_object( $request ) && method_exists( $request, 'get_params' ) ? $request->get_params() : array();

		return is_array( $params ) ? $params : array();
	}

	/**
	 * A text field, trimmed; '' when missing or not text.
	 *
	 * @param array  $params Request fields.
	 * @param string $key    Field name.
	 */
	private static function field( array $params, string $key ): string {
		return isset( $params[ $key ] ) && is_scalar( $params[ $key ] ) ? trim( (string) $params[ $key ] ) : '';
	}

	/**
	 * The REST answer, never cached anywhere.
	 *
	 * @param array{0: int, 1: array} $answer Status and body.
	 */
	private static function respond( array $answer ): \WP_REST_Response {
		$response = new \WP_REST_Response( $answer[1], $answer[0] );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
