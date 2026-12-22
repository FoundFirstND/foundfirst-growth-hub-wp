<?php
/**
 * FormTest tests: the entry, the action lists, the email marking and the endpoint.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Tests\Unit;

use Brain\Monkey\Functions;
use FoundFirst\GrowthHub\Api\Response;
use FoundFirst\GrowthHub\FormTest\ActionList;
use FoundFirst\GrowthHub\FormTest\FormEntry;
use FoundFirst\GrowthHub\FormTest\FormTestEndpoint;
use FoundFirst\GrowthHub\FormTest\MailMarker;
use FoundFirst\GrowthHub\Options;
use FoundFirst\GrowthHub\Tests\Fakes\FakeHttpClient;
use FoundFirst\GrowthHub\Tests\TestCase;

final class FormTestTest extends TestCase {

	private const TOKEN = 'K7Q2M9XB4TK7Q2M9XB4TK7Q2M9XB4TK7Q2M9XB4T';

	private const VALUES = array(
		'name'    => 'FoundFirst form check (ref K7Q2M9XB4T)',
		'email'   => 'formcheck@foundfirst.us',
		'phone'   => '701-555-0100',
		'message' => 'Automated form check – please ignore (ref K7Q2M9XB4T)',
	);

	private FakeHttpClient $http;

	/** @var list<array<string, mixed>> Claims passed to the runner. */
	private array $runs = array();

	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			define( 'HOUR_IN_SECONDS', 3600 );
			define( 'MINUTE_IN_SECONDS', 60 );
		}

		Functions\when( 'rest_url' )->alias( fn ( $path ) => 'https://example.test/wp-json/' . $path );
		Functions\when( 'esc_html' )->returnArg();

		$this->options[ Options::SITE_KEY ] = 'ghk_test';
		$this->http                         = new FakeHttpClient();
	}

	private function endpoint( ?array $result = null ): FormTestEndpoint {
		return new FormTestEndpoint(
			$this->http,
			function ( array $claim ) use ( $result ): array {
				$this->runs[] = $claim;

				return $result ?? array(
					'ran'     => array( 'growthhub', 'email' ),
					'skipped' => array( 'mailchimp' ),
					'errors'  => array(),
				);
			}
		);
	}

	private function claimed(): Response {
		return new Response(
			200,
			array(
				'data' => array(
					'ref'            => 'K7Q2M9XB4T',
					'form_id'        => 'a1b2c3d',
					'page_url'       => 'https://example.test/contact/',
					'values'         => self::VALUES,
					'subject_prefix' => '[TEST] FoundFirst form check: ',
					'notice'         => 'This is an automatic test (ref K7Q2M9XB4T).',
				),
			)
		);
	}

	public function test_a_claimed_test_runs_and_answers_what_ran(): void {
		$this->http->push( $this->claimed() );

		[ $status, $body ] = $this->endpoint()->answer( self::TOKEN );

		$this->assertSame( 200, $status );
		$this->assertSame( array( 'growthhub', 'email' ), $body['ran'] );
		$this->assertSame( array( 'mailchimp' ), $body['skipped'] );
		$this->assertSame( '0.0.0-test', $body['plugin_version'] );
		$this->assertSame( 'K7Q2M9XB4T', $this->runs[0]['ref'] );
		$this->assertSame(
			array(
				'method'  => 'POST',
				'path'    => '/form-tests/claim',
				'body'    => array( 'token' => self::TOKEN ),
				'timeout' => 10,
			),
			$this->http->requests[0]
		);
		$this->assertSame( 'Ran growthhub, email. Skipped mailchimp.', FormTestEndpoint::last()['message'] );
	}

	public function test_nothing_runs_for_a_bad_or_seen_token_or_without_a_key(): void {
		$this->assertSame( array( 400, array( 'error' => 'bad_token' ) ), $this->endpoint()->answer( 'short' ) );
		$this->assertSame( array( 400, array( 'error' => 'bad_token' ) ), $this->endpoint()->answer( str_repeat( 'a', 39 ) . '!' ) );

		$this->http->push( $this->claimed() );
		$this->endpoint()->answer( self::TOKEN );
		$this->assertSame( array( 409, array( 'error' => 'seen' ) ), $this->endpoint()->answer( self::TOKEN ) );

		unset( $this->options[ Options::SITE_KEY ] );
		$this->assertSame( array( 503, array( 'error' => 'not_connected' ) ), $this->endpoint()->answer( str_repeat( 'B', 40 ) ) );

		$this->assertCount( 1, $this->http->requests );
		$this->assertCount( 1, $this->runs );
	}

	public function test_a_failed_claim_runs_nothing_and_is_never_retried(): void {
		$this->http->push( new Response( 404, array( 'message' => 'Not found.' ) ), Response::transport_error( 'timed out' ) );

		$this->assertSame( array( 403, array( 'error' => 'claim_failed' ) ), $this->endpoint()->answer( self::TOKEN ) );
		$this->assertSame( array( 403, array( 'error' => 'claim_failed' ) ), $this->endpoint()->answer( str_repeat( 'C', 40 ) ) );
		$this->assertCount( 2, $this->http->requests );
		$this->assertSame( array(), $this->runs );
	}

	public function test_the_fourth_request_in_an_hour_is_refused(): void {
		$this->http->push( new Response( 404 ), new Response( 404 ), new Response( 404 ) );

		foreach ( array( 'D', 'E', 'F' ) as $letter ) {
			$this->assertSame( 403, $this->endpoint()->answer( str_repeat( $letter, 40 ) )[0] );
		}

		$this->assertSame( array( 429, array( 'error' => 'rate_limited' ) ), $this->endpoint()->answer( str_repeat( 'G', 40 ) ) );
		$this->assertCount( 3, $this->http->requests );
	}

	public function test_a_runner_that_throws_answers_a_runner_error(): void {
		$this->http->push( $this->claimed() );
		$endpoint = new FormTestEndpoint(
			$this->http,
			function (): array {
				throw new \RuntimeException( 'Elementor broke' );
			}
		);

		[ $status, $body ] = $endpoint->answer( self::TOKEN );

		$this->assertSame( 200, $status );
		$this->assertSame( 'exception', $body['runner_error'] );
		$this->assertSame( 'Elementor broke', $body['message'] );
		$this->assertSame( 'Couldn\'t run the form (exception).', FormTestEndpoint::last()['message'] );
	}

	public function test_the_route_and_report_address_exist_only_while_the_switch_is_on(): void {
		$registered = array();
		Functions\when( 'register_rest_route' )->alias(
			function ( $namespace, $route ) use ( &$registered ) {
				$registered[] = $namespace . $route;
				return true;
			}
		);

		$this->endpoint()->register();
		$this->assertSame( array( 'ffgh/v1/form-test' ), $registered );
		$this->assertSame( 'https://example.test/wp-json/ffgh/v1/form-test', FormTestEndpoint::url() );

		$this->options[ Options::FORM_TESTS ] = '0';
		$this->endpoint()->register();
		$this->assertCount( 1, $registered );
		$this->assertNull( FormTestEndpoint::url() );
	}

	public function test_the_entry_fills_mapped_and_required_fields_and_never_ticks_a_box(): void {
		$settings = array(
			'ffgh_field_name'        => 'name',
			'ffgh_field_email'       => 'email',
			'ffgh_field_phone'       => 'phone',
			'ffgh_field_message'     => 'message',
			'ffgh_field_sms_consent' => 'sms_consent',
			'form_fields'            => array(
				array(
					'custom_id'  => 'name',
					'field_type' => 'text',
					'required'   => 'true',
				),
				array(
					'custom_id'  => 'email',
					'field_type' => 'email',
				),
				array(
					'custom_id'  => 'phone',
					'field_type' => 'tel',
				),
				array(
					'custom_id'  => 'message',
					'field_type' => 'textarea',
				),
				array(
					'custom_id'  => 'company',
					'field_type' => 'text',
				),
				array(
					'custom_id'  => 'city',
					'field_type' => 'text',
					'required'   => 'true',
				),
				array(
					'custom_id'     => 'service',
					'field_type'    => 'select',
					'required'      => 'true',
					'field_options' => "Choose one|\nLawn care|lawn\nSnow",
				),
				array(
					'custom_id'  => 'guests',
					'field_type' => 'number',
					'required'   => 'true',
					'field_min'  => '2',
				),
				array(
					'custom_id'  => 'when',
					'field_type' => 'date',
					'required'   => 'true',
				),
				array(
					'custom_id'   => 'source',
					'field_type'  => 'hidden',
					'field_value' => 'ads',
				),
				array(
					'custom_id'  => 'sms_consent',
					'field_type' => 'acceptance',
					'required'   => 'true',
				),
				array(
					'custom_id'     => 'vip',
					'field_type'    => 'checkbox',
					'required'      => 'true',
					'field_options' => 'Join',
				),
				array(
					'custom_id'  => 'hp',
					'field_type' => 'honeypot',
				),
			),
		);

		$this->assertSame(
			array(
				'name'        => self::VALUES['name'],
				'email'       => self::VALUES['email'],
				'phone'       => '',
				'message'     => self::VALUES['message'],
				'company'     => '',
				'city'        => self::VALUES['name'],
				'service'     => 'lawn',
				'guests'      => '2',
				'when'        => '2026-12-31',
				'source'      => 'ads',
				'sms_consent' => '',
				'vip'         => '',
				'hp'          => '',
			),
			FormEntry::build( $settings, self::VALUES, '2026-12-01' )
		);
	}

	public function test_a_required_mapped_phone_gets_the_test_number(): void {
		$settings = array(
			'ffgh_field_phone' => 'phone',
			'form_fields'      => array(
				array(
					'custom_id'  => 'phone',
					'field_type' => 'tel',
					'required'   => 'true',
				),
			),
		);

		$this->assertSame( array( 'phone' => '701-555-0100' ), FormEntry::build( $settings, self::VALUES, '2026-12-01' ) );
	}

	public function test_only_safe_actions_run_in_elementors_order(): void {
		$registered = array( 'save-to-database', 'growthhub', 'email', 'email2', 'redirect', 'webhook', 'mailchimp', 'slack', 'some-addon' );

		$this->assertSame(
			array(
				'run'  => array( 'save-to-database', 'growthhub', 'email', 'webhook' ),
				'skip' => array( 'mailchimp', 'redirect', 'some-addon', 'popup' ),
			),
			ActionList::split( $registered, array( 'email', 'mailchimp', 'redirect', 'growthhub', 'webhook', 'some-addon', 'save-to-database', 'popup' ) )
		);
		$this->assertSame(
			array(
				'run'  => array(),
				'skip' => array(),
			),
			ActionList::split( $registered, null )
		);
	}

	public function test_emails_get_the_test_subject_and_notice_once(): void {
		$marker = new MailMarker( '[TEST] FoundFirst form check: ', 'This is an automatic test (ref K7Q2M9XB4T).' );

		$plain = $marker->filter(
			array(
				'subject' => 'New lead',
				'message' => "Name: Pat\n",
				'headers' => '',
			)
		);
		$this->assertSame( '[TEST] FoundFirst form check: New lead', $plain['subject'] );
		$this->assertSame( "This is an automatic test (ref K7Q2M9XB4T).\n\nName: Pat\n", $plain['message'] );
		$this->assertSame( $plain, $marker->filter( $plain ) );

		$html = $marker->filter(
			array(
				'subject' => '',
				'message' => 'Name: Pat<br>',
				'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
			)
		);
		$this->assertSame( '[TEST] FoundFirst form check: ', $html['subject'] );
		$this->assertSame( '<p><strong>This is an automatic test (ref K7Q2M9XB4T).</strong></p>Name: Pat<br>', $html['message'] );
	}
}
