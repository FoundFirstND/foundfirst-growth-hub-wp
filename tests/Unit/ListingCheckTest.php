<?php
/**
 * Google Profile Check tests: the REST routes' answers, the report form's lead, the markup and
 * the widget.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Tests\Unit;

use Brain\Monkey\Functions;
use FoundFirst\GrowthHub\Api\Response;
use FoundFirst\GrowthHub\Elementor\ListingCheckWidget;
use FoundFirst\GrowthHub\Leads\FailureNotifier;
use FoundFirst\GrowthHub\Leads\LeadSender;
use FoundFirst\GrowthHub\Leads\RetryPolicy;
use FoundFirst\GrowthHub\ListingCheck\ListingCheckEndpoint;
use FoundFirst\GrowthHub\ListingCheck\ListingCheckForm;
use FoundFirst\GrowthHub\Options;
use FoundFirst\GrowthHub\Tests\Fakes\FakeHttpClient;
use FoundFirst\GrowthHub\Tests\Fakes\InMemoryQueue;
use FoundFirst\GrowthHub\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ListingCheckTest extends TestCase {

	private const UUID     = '9d1c7e7a-3f1e-4c8a-9a51-0b1f3e8c2d11';
	private const CONSENT  = 'Text me about my Google Profile Check. Reply STOP to opt out.';
	private const SITE_KEY = 'ghk_SECRETsecretSECRET123';

	private FakeHttpClient $http;
	private InMemoryQueue $queue;
	private ListingCheckEndpoint $endpoint;
	private bool $is_admin = false;

	protected function setUp(): void {
		parent::setUp();

		$this->http     = new FakeHttpClient();
		$this->queue    = new InMemoryQueue();
		$this->endpoint = new ListingCheckEndpoint( $this->http, new LeadSender( $this->http, $this->queue, new RetryPolicy(), new FailureNotifier( $this->queue ) ) );

		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'sanitize_email' )->alias( 'trim' );
		Functions\when( 'sanitize_html_class' )->returnArg();
		Functions\when( 'is_email' )->alias( fn ( $email ) => false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_hash' )->alias( fn ( $data ) => hash_hmac( 'sha256', $data, 'test-salt' ) );
		Functions\when( 'wp_generate_uuid4' )->justReturn( '5d1c0b9e-0000-4000-8000-000000000001' );
		Functions\when( 'wp_date' )->justReturn( '2026-12-22T14:30:00-06:00' );
		Functions\when( 'rest_url' )->alias( fn ( $path ) => 'https://example.test/wp-json/' . $path );
		Functions\when( 'get_bloginfo' )->justReturn( 'FoundFirst' );
		Functions\when( 'shortcode_atts' )->alias( fn ( $defaults, $atts ) => array_merge( $defaults, array_intersect_key( $atts, $defaults ) ) );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'current_user_can' )->alias( fn () => $this->is_admin );

		$_SERVER = array_merge( $_SERVER, array( 'REMOTE_ADDR' => '203.0.113.9' ) );
	}

	private function found(): array {
		return array(
			'uuid'     => self::UUID,
			'status'   => 'found',
			'business' => array(
				'name'     => 'Doe Plumbing LLC',
				'address'  => '123 Demers Ave',
				'maps_url' => 'https://maps.google.com/?cid=1',
				'credits'  => array(),
			),
			'score'    => 72,
		);
	}

	private static function report( array $overrides = array() ): array {
		return array_merge(
			array(
				'uuid'         => self::UUID,
				'name'         => 'Jane Doe',
				'email'        => 'jane@example.com',
				'phone'        => '701-555-0100',
				'sms_consent'  => '1',
				'consent_text' => self::CONSENT,
				'sig'          => ListingCheckEndpoint::sign( self::CONSENT ),
				'website'      => '',
				'page_url'     => 'https://example.test/google-check/',
			),
			$overrides
		);
	}

	// ---- The check ----

	public function test_a_check_goes_to_growth_hub_with_the_visitor_ip_and_comes_back_as_it_is(): void {
		$this->http->push( new Response( 200, array( 'data' => $this->found() ) ) );

		$answer = $this->endpoint->check(
			array(
				'name'            => ' Doe Plumbing ',
				'city'            => 'Grand Forks, ND',
				'turnstile_token' => 'XXXX.DUMMY.TOKEN.XXXX',
				'page_url'        => 'https://example.test/google-check/',
			)
		);

		$this->assertSame( array( 200, array( 'data' => $this->found() ) ), $answer );
		$this->assertSame( 'POST', $this->http->requests[0]['method'] );
		$this->assertSame( '/listing-checks', $this->http->requests[0]['path'] );
		$this->assertSame( 15, $this->http->requests[0]['timeout'] );
		$this->assertSame(
			array(
				'name'            => 'Doe Plumbing',
				'city'            => 'Grand Forks, ND',
				'turnstile_token' => 'XXXX.DUMMY.TOKEN.XXXX',
				'ip'              => '203.0.113.9',
				'page_url'        => 'https://example.test/google-check/',
			),
			$this->http->requests[0]['body']
		);
	}

	public function test_nothing_from_google_is_kept_in_wordpress(): void {
		$this->http->push( new Response( 200, array( 'data' => $this->found() ) ) );
		$options = $this->options;

		$this->endpoint->check(
			array(
				'name'            => 'Doe Plumbing',
				'city'            => 'Fargo, ND',
				'turnstile_token' => 'token',
			)
		);

		$this->assertSame( array(), $this->transients );
		$this->assertSame( $options, $this->options );
	}

	public function test_another_sites_page_address_is_not_sent(): void {
		$this->http->push( new Response( 200, array( 'data' => $this->found() ) ) );

		$this->endpoint->check(
			array(
				'name'            => 'A',
				'city'            => 'B',
				'turnstile_token' => 'token',
				'page_url'        => 'https://evil.example/',
			)
		);

		$this->assertArrayNotHasKey( 'page_url', $this->http->requests[0]['body'] );
	}

	public function test_a_bot_or_a_missing_field_never_reaches_growth_hub(): void {
		$this->assertSame(
			422,
			$this->endpoint->check(
				array(
					'name'            => 'A',
					'city'            => 'B',
					'turnstile_token' => 'token',
					'website'         => 'spam',
				)
			)[0]
		);
		$this->assertSame(
			array( 422, array( 'error' => 'bot_check_failed' ) ),
			$this->endpoint->check(
				array(
					'name' => 'A',
					'city' => 'B',
				)
			)
		);
		$this->assertSame(
			array( 422, array( 'error' => 'invalid' ) ),
			$this->endpoint->check(
				array(
					'name'            => 'A',
					'turnstile_token' => 'token',
				)
			)
		);

		$this->assertSame( array(), $this->http->requests );
	}

	#[DataProvider( 'growth_hub_answers' )]
	public function test_growth_hubs_answers_become_the_messages_the_page_knows( Response $response, int $status, array $body ): void {
		$this->http->push( $response );

		$this->assertSame(
			array( $status, $body ),
			$this->endpoint->check(
				array(
					'name'            => 'A',
					'city'            => 'B',
					'turnstile_token' => 'token',
				)
			)
		);
	}

	public static function growth_hub_answers(): array {
		$contact = array(
			'text_number'   => '+17015990187',
			'email'         => 'info@foundfirst.us',
			'text_body'     => 'Hi, I ran the Google Profile Check for A. Can you help?',
			'email_subject' => 'Google Profile Check: A',
		);

		return array(
			'growth hub down'  => array( Response::transport_error( 'cURL error 28' ), 503, array( 'error' => 'busy' ) ),
			'server error'     => array( new Response( 500, array( 'message' => 'Server Error' ) ), 503, array( 'error' => 'busy' ) ),
			'bad site key'     => array( new Response( 401, array( 'message' => 'Unauthenticated.' ) ), 503, array( 'error' => 'busy' ) ),
			'turned off'       => array(
				new Response(
					403,
					array(
						'error'   => 'not_enabled',
						'contact' => $contact,
					)
				),
				503,
				array(
					'error'   => 'busy',
					'contact' => $contact,
				),
			),
			'over the budget'  => array(
				new Response(
					503,
					array(
						'error'   => 'busy',
						'contact' => $contact + array( 'extra' => 'x' ),
					)
				),
				503,
				array(
					'error'   => 'busy',
					'contact' => $contact,
				),
			),
			'too many'         => array( new Response( 429, array( 'error' => 'too_many_checks' ) ), 429, array( 'error' => 'too_many_checks' ) ),
			'bot check failed' => array( new Response( 422, array( 'error' => 'bot_check_failed' ) ), 422, array( 'error' => 'bot_check_failed' ) ),
			'stale token'      => array(
				new Response(
					422,
					array(
						'error'  => 'bot_check_failed',
						'reason' => 'stale',
					)
				),
				422,
				array(
					'error'  => 'bot_check_failed',
					'reason' => 'stale',
				),
			),
			'other reason'     => array(
				new Response(
					422,
					array(
						'error'  => 'bot_check_failed',
						'reason' => '<b>x</b>',
					)
				),
				422,
				array( 'error' => 'bot_check_failed' ),
			),
			'reason elsewhere' => array(
				new Response(
					429,
					array(
						'error'  => 'too_many_checks',
						'reason' => 'stale',
					)
				),
				429,
				array( 'error' => 'too_many_checks' ),
			),
			'validation'       => array(
				new Response(
					422,
					array(
						'message' => 'The name field is required.',
						'errors'  => array(),
					)
				),
				422,
				array( 'error' => 'invalid' ),
			),
			'an unknown error' => array(
				new Response(
					429,
					array(
						'error'   => 'something_new',
						'message' => 'x',
					)
				),
				503,
				array( 'error' => 'busy' ),
			),
			'a strange 200'    => array( new Response( 200, array( 'message' => 'ok' ) ), 503, array( 'error' => 'busy' ) ),
		);
	}

	// ---- "Not your business?" ----

	public function test_not_your_business_lists_and_picks_through_growth_hub(): void {
		$list = array(
			'uuid'    => self::UUID,
			'matches' => array(),
			'credits' => array(),
		);
		$this->http->push( new Response( 200, array( 'data' => $list ) ), new Response( 200, array( 'data' => $this->found() ) ) );

		$this->assertSame( array( 200, array( 'data' => $list ) ), $this->endpoint->match( array( 'uuid' => strtoupper( self::UUID ) ) ) );
		$this->assertSame(
			200,
			$this->endpoint->match(
				array(
					'uuid'     => self::UUID,
					'place_id' => 'ChIJ_abc-123',
				)
			)[0]
		);

		$this->assertSame( '/listing-checks/' . self::UUID . '/match', $this->http->requests[0]['path'] );
		$this->assertSame( array(), $this->http->requests[0]['body'] );
		$this->assertSame( array( 'place_id' => 'ChIJ_abc-123' ), $this->http->requests[1]['body'] );
	}

	public function test_not_your_business_refuses_a_made_up_check_or_listing(): void {
		$this->assertSame( 422, $this->endpoint->match( array( 'uuid' => '../../leads' ) )[0] );
		$this->assertSame(
			422,
			$this->endpoint->match(
				array(
					'uuid'     => self::UUID,
					'place_id' => 'a/b?c',
				)
			)[0]
		);
		$this->assertSame( array(), $this->http->requests );

		$this->http->push( new Response( 429, array( 'error' => 'too_many_tries' ) ), new Response( 422, array( 'error' => 'not_offered' ) ) );
		$this->assertSame( array( 429, array( 'error' => 'too_many_tries' ) ), $this->endpoint->match( array( 'uuid' => self::UUID ) ) );
		$this->assertSame(
			array( 422, array( 'error' => 'not_offered' ) ),
			$this->endpoint->match(
				array(
					'uuid'     => self::UUID,
					'place_id' => 'ChIJx',
				)
			)
		);
	}

	// ---- The report form ----

	public function test_the_report_form_is_a_lead_with_the_check_and_the_signed_wording(): void {
		$this->http->push( new Response( 201 ) );

		$this->assertSame( array( 200, array( 'ok' => true ) ), $this->endpoint->report( self::report() ) );

		$this->assertSame( '/leads', $this->http->requests[0]['path'] );
		$body = $this->http->requests[0]['body'];
		$this->assertSame( self::UUID, $body['listing_check'] );
		$this->assertSame( 'Google listing check', $body['form_name'] );
		$this->assertSame( 'Jane Doe', $body['name'] );
		$this->assertSame( 'jane@example.com', $body['email'] );
		$this->assertSame( '701-555-0100', $body['phone'] );
		$this->assertTrue( $body['sms_consent'] );
		$this->assertSame( self::CONSENT, $body['consent_text'] );
		$this->assertSame( '203.0.113.9', $body['ip'] );
		$this->assertSame( 'https://example.test/google-check/', $body['page_url'] );
	}

	public function test_an_unticked_box_is_no_consent(): void {
		$this->http->push( new Response( 201 ) );

		$this->endpoint->report( self::report( array( 'sms_consent' => '' ) ) );

		$this->assertFalse( $this->http->requests[0]['body']['sms_consent'] );
		$this->assertArrayNotHasKey( 'consent_text', $this->http->requests[0]['body'] );
	}

	public function test_a_form_without_the_sms_box_is_a_lead_with_no_text_consent(): void {
		$this->http->push( new Response( 201 ), new Response( 201 ) );

		$without_box = self::report();
		unset( $without_box['sms_consent'], $without_box['consent_text'], $without_box['sig'] );
		$this->assertSame( array( 200, array( 'ok' => true ) ), $this->endpoint->report( $without_box ) );

		// A ticked box with no wording (a forged field) is still no consent.
		$this->endpoint->report(
			self::report(
				array(
					'consent_text' => '',
					'sig'          => '',
				)
			)
		);

		foreach ( $this->http->requests as $request ) {
			$this->assertSame( self::UUID, $request['body']['listing_check'] );
			$this->assertSame( '701-555-0100', $request['body']['phone'] );
			$this->assertFalse( $request['body']['sms_consent'] );
			$this->assertArrayNotHasKey( 'consent_text', $request['body'] );
		}
		$this->assertCount( 2, $this->http->requests );
	}

	public function test_a_bot_or_changed_wording_is_thanked_and_nothing_is_sent(): void {
		$this->assertSame( array( 200, array( 'ok' => true ) ), $this->endpoint->report( self::report( array( 'website' => 'http://spam.example' ) ) ) );
		$this->assertSame( array( 200, array( 'ok' => true ) ), $this->endpoint->report( self::report( array( 'consent_text' => 'Something the page never showed.' ) ) ) );

		$this->assertSame( array(), $this->http->requests );
		$this->assertSame( array(), $this->queue->rows );
	}

	public function test_a_bad_email_or_check_asks_again(): void {
		$this->assertSame( array( 422, array( 'error' => 'invalid' ) ), $this->endpoint->report( self::report( array( 'email' => 'not-an-email' ) ) ) );
		$this->assertSame( 422, $this->endpoint->report( self::report( array( 'uuid' => 'nope' ) ) )[0] );
		$this->assertSame( array(), $this->http->requests );
	}

	public function test_with_growth_hub_down_the_report_lead_waits_in_the_queue(): void {
		$this->http->push( Response::transport_error( 'cURL error 7' ) );

		$this->assertSame( array( 200, array( 'ok' => true ) ), $this->endpoint->report( self::report() ) );

		$this->assertCount( 1, $this->queue->rows );
		$this->assertSame( self::UUID, array_values( $this->queue->rows )[0]['payload']['listing_check'] );
	}

	// ---- The markup ----

	private function keys( string $turnstile = '0x4AAAAAAAtest_Key' ): void {
		$this->options[ Options::SITE_KEY ]      = self::SITE_KEY;
		$this->options[ Options::TURNSTILE_KEY ] = $turnstile;
	}

	public function test_without_a_turnstile_key_visitors_see_nothing_and_admins_a_note(): void {
		$this->options[ Options::SITE_KEY ] = self::SITE_KEY;
		$form                               = new ListingCheckForm();

		$this->assertSame( '', $form->shortcode( array() ) );

		$this->is_admin = true;
		$this->assertStringContainsString( 'Turnstile site key', $form->shortcode( array() ) );
	}

	public function test_the_form_has_the_signed_wording_and_turnstile_but_never_the_site_key(): void {
		$this->keys();

		$html = ( new ListingCheckForm() )->shortcode(
			array(
				'consent_box' => 'yes',
				'consent'     => self::CONSENT,
				'heading'     => 'Check yours',
			)
		);

		$this->assertStringContainsString( 'data-endpoint="https://example.test/wp-json/ffgh/v1/listing-check"', $html );
		$this->assertStringContainsString( 'data-sitekey="0x4AAAAAAAtest_Key"', $html );
		$this->assertStringContainsString( '<input type="checkbox" name="sms_consent" value="1"> <span>' . self::CONSENT . '</span>', $html );
		$this->assertStringContainsString( 'name="sig" value="' . ListingCheckEndpoint::sign( self::CONSENT ) . '"', $html );
		$this->assertStringContainsString( 'name="website" tabindex="-1"', $html );
		$this->assertStringContainsString( '<form class="ffgh-listing-check__form" hidden novalidate>', $html );
		$this->assertStringContainsString( '>Check yours</h2>', $html );
		$this->assertStringNotContainsString( 'checked', $html );
		$this->assertStringNotContainsString( self::SITE_KEY, $html );
		$this->assertStringNotContainsString( 'ghk_', $html );
	}

	public function test_the_default_wording_names_the_site(): void {
		$this->keys();

		$this->assertStringContainsString( 'receive text messages from FoundFirst at the number above', ( new ListingCheckForm() )->shortcode( array( 'consent_box' => 'yes' ) ) );
	}

	public function test_by_default_the_report_form_has_no_sms_box_and_an_optional_phone(): void {
		$this->keys();

		foreach ( array( array(), array( 'consent_box' => 'no' ), array( 'consent_box' => 'maybe' ) ) as $atts ) {
			$html = ( new ListingCheckForm() )->shortcode( $atts + array( 'consent' => self::CONSENT ) );

			$this->assertStringNotContainsString( 'sms_consent', $html );
			$this->assertStringNotContainsString( 'consent_text', $html );
			$this->assertStringNotContainsString( 'name="sig"', $html );
			$this->assertStringNotContainsString( self::CONSENT, $html );
			$this->assertStringContainsString( '>Phone (optional)</label>', $html );
			$this->assertStringContainsString( '>Get your full report by email</h3>', $html );
			$this->assertStringContainsString( '>Send my report</button>', $html );
			$this->assertStringContainsString( 'name="phone" autocomplete="tel" maxlength="50">', $html, 'not required' );
		}
	}

	public function test_without_javascript_visitors_get_the_two_buttons(): void {
		$this->keys();

		$html = ( new ListingCheckForm() )->shortcode(
			array(
				'text_number' => '(701) 599-0187',
				'email'       => 'info@foundfirst.us',
			)
		);

		$this->assertStringContainsString( 'data-text-number="+17015990187"', $html );
		$this->assertStringContainsString( '<noscript><div class="ffgh-listing-check__contact"><a class="ffgh-listing-check__button" href="sms:+17015990187">', $html );
		$this->assertStringContainsString( 'href="mailto:info@foundfirst.us">Email us</a>', $html );
		$this->assertStringContainsString( '>Text us</a>', $html );
	}

	public function test_the_shortcode_options_are_escaped(): void {
		$this->keys();

		$html = ( new ListingCheckForm() )->shortcode(
			array(
				'heading' => '<script>alert(1)</script>',
				'button'  => '"><img src=x>',
				'email'   => 'javascript:alert(1)',
			)
		);

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img src=x>', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
	}

	public function test_phone_numbers_are_us_numbers_or_nothing(): void {
		$this->assertSame( '+17015990187', ListingCheckForm::phone( '1-701-599-0187' ) );
		$this->assertSame( '', ListingCheckForm::phone( '599-0187' ) );
	}

	// ---- The widget ----

	public function test_the_widget_maps_its_settings_to_the_shortcode(): void {
		$widget = new ListingCheckWidget();

		$this->assertSame( 'growthhub_listing_check', $widget->get_name() );
		$this->assertSame( array( ListingCheckForm::TURNSTILE, ListingCheckForm::SCRIPT ), $widget->get_script_depends() );
		$this->assertSame(
			array(
				'heading'     => 'Check yours',
				'text_number' => '701-599-0187',
			),
			ListingCheckWidget::options(
				array(
					'heading'     => 'Check yours',
					'button'      => '',
					'consent_box' => '',
					'text_number' => '701-599-0187',
					'_css_id'     => 'ignored',
				)
			)
		);
		$this->assertSame( array( 'consent_box' => 'yes' ), ListingCheckWidget::options( array( 'consent_box' => 'yes' ) ) );
	}
}
