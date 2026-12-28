<?php
/**
 * Email signup form tests: the markup, and what a submission queues for Growth Hub.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Tests\Unit;

use Brain\Monkey\Functions;
use FoundFirst\GrowthHub\Api\Response;
use FoundFirst\GrowthHub\Leads\FailureNotifier;
use FoundFirst\GrowthHub\Leads\LeadSender;
use FoundFirst\GrowthHub\Leads\RetryPolicy;
use FoundFirst\GrowthHub\Signup\SignupForm;
use FoundFirst\GrowthHub\Tests\Fakes\FakeHttpClient;
use FoundFirst\GrowthHub\Tests\Fakes\InMemoryQueue;
use FoundFirst\GrowthHub\Tests\TestCase;

final class SignupFormTest extends TestCase {

	private const CONSENT = 'Email me when new boats arrive. Unsubscribe anytime.';

	private FakeHttpClient $http;
	private InMemoryQueue $queue;
	private SignupForm $form;

	protected function setUp(): void {
		parent::setUp();

		$this->http  = new FakeHttpClient();
		$this->queue = new InMemoryQueue();
		$this->form  = new SignupForm( new LeadSender( $this->http, $this->queue, new RetryPolicy(), new FailureNotifier( $this->queue ) ) );

		Functions\when( 'shortcode_atts' )->alias( fn ( $defaults, $atts ) => array_merge( $defaults, array_intersect_key( $atts, $defaults ) ) );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'get_bloginfo' )->justReturn( 'Red River Marine' );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.test/inventory/' );
		Functions\when( 'sanitize_html_class' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( fn ( $key ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $key ) ) );
		Functions\when( 'absint' )->alias( fn ( $value ) => abs( (int) $value ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_hash' )->alias( fn ( $data ) => hash_hmac( 'sha256', $data, 'test-salt' ) );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_validate_redirect' )->alias( fn ( $url, $fallback ) => str_starts_with( $url, 'https://example.test/' ) ? $url : $fallback );
		Functions\when( 'remove_query_arg' )->alias( fn ( $keys, $url ) => $url );
		Functions\when( 'sanitize_email' )->alias( 'trim' );
		Functions\when( 'is_email' )->alias( fn ( $email ) => false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) );
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'wp_generate_uuid4' )->justReturn( '5d1c0b9e-0000-4000-8000-000000000001' );
		Functions\when( 'wp_date' )->justReturn( '2026-12-05T14:30:00-06:00' );

		$_GET    = array();
		$_SERVER = array_merge( $_SERVER, array( 'REMOTE_ADDR' => '203.0.113.9' ) );
	}

	protected function tearDown(): void {
		$_GET = array();
		parent::tearDown();
	}

	/**
	 * Pretend Elementor has loaded, as it does on a site running it.
	 */
	private static function load_elementor(): void {
		do_action( 'elementor/loaded' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- Elementor's own hook.
	}

	/**
	 * A submission of a form rendered with list "inventory-alerts" and self::CONSENT.
	 */
	private static function post( array $overrides = array() ): array {
		return array_merge(
			array(
				'ffgh_list'         => 'inventory-alerts',
				'ffgh_consent_text' => self::CONSENT,
				'ffgh_sig'          => SignupForm::sign( 'inventory-alerts', self::CONSENT ),
				'ffgh_return'       => 'https://example.test/inventory/',
				'ffgh_form'         => '1',
				'ffgh_name'         => 'Jane Doe',
				'ffgh_email'        => 'jane@example.com',
				'ffgh_consent'      => '1',
				'ffgh_website'      => '',
			),
			$overrides
		);
	}

	public function test_renders_name_email_an_unticked_consent_box_and_a_hidden_honeypot(): void {
		$html = $this->form->shortcode(
			array(
				'list'    => 'inventory-alerts',
				'consent' => self::CONSENT,
				'button'  => 'Notify me',
			)
		);

		$this->assertStringContainsString( 'action="https://example.test/wp-admin/admin-post.php"', $html );
		$this->assertStringContainsString( 'name="ffgh_name"', $html );
		$this->assertStringContainsString( 'type="email" name="ffgh_email"', $html );
		$this->assertStringContainsString( '<input type="checkbox" name="ffgh_consent" value="1" required> <span>' . self::CONSENT . '</span>', $html );
		$this->assertStringNotContainsString( 'checked', $html );
		$this->assertStringContainsString( 'name="ffgh_website" tabindex="-1"', $html );
		$this->assertStringContainsString( 'value="' . SignupForm::sign( 'inventory-alerts', self::CONSENT ) . '"', $html );
		$this->assertStringContainsString( '>Notify me</button>', $html );
	}

	public function test_without_wording_it_uses_the_default_with_the_site_name(): void {
		$html = $this->form->shortcode( array() );

		$this->assertStringContainsString( 'Yes, email me news and deals from Red River Marine. I can unsubscribe anytime.', $html );
	}

	public function test_the_wording_and_button_are_escaped(): void {
		$html = $this->form->shortcode(
			array(
				'consent' => 'Email me <script>alert(1)</script>',
				'button'  => '"><img src=x>',
			)
		);

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img src=x>', $html );
	}

	public function test_a_list_tag_growth_hub_would_reject_is_dropped(): void {
		$html = $this->form->shortcode( array( 'list' => 'New Boats!' ) );

		$this->assertStringContainsString( 'name="ffgh_list" value=""', $html );
	}

	public function test_a_signup_is_queued_for_growth_hub_with_the_signed_wording(): void {
		$this->http->push( new Response( 201 ) );

		$result = $this->form->process( self::post() );

		$this->assertSame( SignupForm::THANKS, $result['status'] );
		$this->assertSame( 'https://example.test/inventory/', $result['return'] );
		$this->assertSame( '/subscribers', $this->http->requests[0]['path'] );
		$this->assertSame(
			array(
				'idempotency_key' => '5d1c0b9e-0000-4000-8000-000000000001',
				'email'           => 'jane@example.com',
				'consent'         => true,
				'consent_text'    => self::CONSENT,
				'page_url'        => 'https://example.test/inventory/',
				'submitted_at'    => '2026-12-05T14:30:00-06:00',
				'name'            => 'Jane Doe',
				'list'            => 'inventory-alerts',
				'ip'              => '203.0.113.9',
			),
			$this->http->requests[0]['body']
		);
	}

	public function test_a_filled_honeypot_thanks_the_bot_and_sends_nothing(): void {
		$result = $this->form->process( self::post( array( 'ffgh_website' => 'http://spam.example' ) ) );

		$this->assertSame( SignupForm::THANKS, $result['status'] );
		$this->assertSame( array(), $this->http->requests );
		$this->assertSame( array(), $this->queue->rows );
	}

	public function test_changed_wording_or_list_is_never_sent(): void {
		$this->form->process( self::post( array( 'ffgh_consent_text' => 'Something the page never showed.' ) ) );
		$this->form->process( self::post( array( 'ffgh_list' => 'other-list' ) ) );

		$this->assertSame( array(), $this->http->requests );
	}

	public function test_an_unticked_box_or_a_bad_email_asks_again_and_sends_nothing(): void {
		$this->assertSame( SignupForm::INVALID, $this->form->process( self::post( array( 'ffgh_consent' => '' ) ) )['status'] );
		$this->assertSame( SignupForm::INVALID, $this->form->process( self::post( array( 'ffgh_email' => 'not-an-email' ) ) )['status'] );

		$this->assertSame( array(), $this->http->requests );
	}

	public function test_it_never_sends_the_visitor_to_another_site(): void {
		$this->http->push( new Response( 201 ) );

		$result = $this->form->process( self::post( array( 'ffgh_return' => 'https://evil.example/' ) ) );

		$this->assertSame( 'https://example.test', $result['return'] );
	}

	public function test_only_the_submitted_form_shows_the_thanks(): void {
		$_GET = array(
			SignupForm::RESULT_ARG => SignupForm::THANKS,
			SignupForm::FORM_ARG   => '2',
		);

		$first  = $this->form->shortcode( array( 'thanks' => 'You are on the list.' ) );
		$second = $this->form->shortcode( array( 'thanks' => 'You are on the list.' ) );

		$this->assertStringNotContainsString( 'You are on the list.', $first );
		$this->assertStringContainsString( 'You are on the list.', $second );
	}

	public function test_without_elementor_it_is_a_plain_stacked_form_with_a_plain_button(): void {
		$html = $this->form->shortcode( array() );

		$this->assertStringContainsString( 'class="ffgh-signup ffgh-signup--stacked"', $html );
		$this->assertStringContainsString( '<div class="ffgh-signup__actions"><button type="submit" class="ffgh-signup__button">Sign up</button></div>', $html );
		$this->assertStringNotContainsString( 'elementor', $html );
	}

	public function test_with_elementor_the_button_uses_elementors_button_markup(): void {
		self::load_elementor();

		$html = $this->form->shortcode( array( 'button_text' => 'Notify me' ) );

		$this->assertStringContainsString( 'class="ffgh-signup ffgh-signup--stacked ffgh-signup--elementor"', $html );
		$this->assertStringContainsString(
			'<div class="ffgh-signup__actions elementor-button-wrapper"><button type="submit" class="ffgh-signup__button elementor-button">'
				. '<span class="elementor-button-content-wrapper"><span class="elementor-button-text">Notify me</span></span></button></div>',
			$html
		);
	}

	public function test_button_text_wins_over_the_old_button_option(): void {
		$html = $this->form->shortcode(
			array(
				'button_text' => 'Join the list',
				'button'      => 'Notify me',
			)
		);

		$this->assertStringContainsString( '>Join the list</button>', $html );
		$this->assertStringNotContainsString( 'Notify me', $html );
	}

	public function test_custom_classes_go_on_the_form_and_the_button(): void {
		self::load_elementor();

		$html = $this->form->shortcode(
			array(
				'class'        => 'footer-signup dark',
				'button_class' => 'my-button',
			)
		);

		$this->assertStringContainsString( 'class="ffgh-signup ffgh-signup--stacked ffgh-signup--elementor footer-signup dark"', $html );
		$this->assertStringContainsString( 'class="ffgh-signup__button elementor-button my-button"', $html );
	}

	public function test_custom_classes_are_sanitized_and_escaped(): void {
		Functions\when( 'sanitize_html_class' )->alias( fn ( $name ) => preg_replace( '/[^A-Za-z0-9_-]/', '', $name ) );

		$html = $this->form->shortcode(
			array(
				'class'        => '"><script>',
				'button_class' => 'ok" onclick="x',
			)
		);

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( 'onclick=', $html );
		$this->assertStringContainsString( 'class="ffgh-signup ffgh-signup--stacked script"', $html );
		$this->assertStringContainsString( 'class="ffgh-signup__button ok onclickx"', $html );
	}

	public function test_the_inline_layout_and_a_form_without_the_name_field_are_marked(): void {
		$inline  = $this->form->shortcode( array( 'layout' => 'Inline' ) );
		$no_name = $this->form->shortcode(
			array(
				'layout' => 'inline',
				'name'   => 'no',
			)
		);
		$unknown = $this->form->shortcode( array( 'layout' => 'sideways' ) );

		$this->assertStringContainsString( 'class="ffgh-signup ffgh-signup--inline"', $inline );
		$this->assertStringContainsString( 'class="ffgh-signup ffgh-signup--inline ffgh-signup--no-name"', $no_name );
		$this->assertStringNotContainsString( 'name="ffgh_name"', $no_name );
		$this->assertStringContainsString( 'class="ffgh-signup ffgh-signup--stacked"', $unknown );
	}

	public function test_every_field_keeps_its_label(): void {
		$html = $this->form->shortcode( array( 'layout' => 'inline' ) );

		$this->assertStringContainsString( '<label for="ffgh-signup-1-name">Name</label><input id="ffgh-signup-1-name"', $html );
		$this->assertStringContainsString( '<label for="ffgh-signup-1-email">Email</label><input id="ffgh-signup-1-email"', $html );
		$this->assertMatchesRegularExpression( '#<label><input type="checkbox" name="ffgh_consent"[^>]*> <span>#', $html );
	}

	public function test_an_error_is_announced_and_tied_to_the_fields(): void {
		$_GET = array(
			SignupForm::RESULT_ARG => SignupForm::INVALID,
			SignupForm::FORM_ARG   => '1',
		);

		$html = $this->form->shortcode( array() );

		$this->assertStringContainsString( '<p id="ffgh-signup-1-message" class="ffgh-signup__message ffgh-signup__message--error" role="alert" tabindex="-1">', $html );
		$this->assertStringContainsString( 'name="ffgh_email" autocomplete="email" maxlength="255" required aria-invalid="true" aria-describedby="ffgh-signup-1-message"', $html );
		$this->assertStringContainsString( 'name="ffgh_consent" value="1" required aria-invalid="true" aria-describedby="ffgh-signup-1-message"', $html );
	}

	public function test_fields_are_not_marked_invalid_before_a_failed_signup(): void {
		$_GET = array(
			SignupForm::RESULT_ARG => SignupForm::THANKS,
			SignupForm::FORM_ARG   => '1',
		);

		$html = $this->form->shortcode( array() );

		$this->assertStringContainsString( 'role="status" tabindex="-1"', $html );
		$this->assertStringNotContainsString( 'aria-invalid', $html );
	}

	public function test_a_visitor_gets_ten_signups_an_hour_then_a_plain_message(): void {
		$this->http->push( ...array_fill( 0, 11, new Response( 201 ) ) );

		$results = array_map( fn () => $this->form->process( self::post() )['status'], range( 1, 11 ) );

		$this->assertSame( array_merge( array_fill( 0, 10, SignupForm::THANKS ), array( SignupForm::BUSY ) ), $results );
		$this->assertCount( 10, $this->http->requests );

		$_GET = array(
			'ffgh_signup' => SignupForm::BUSY,
			'ffgh_form'   => '1',
		);
		$this->assertStringContainsString( 'try again in an hour', ( new SignupForm( new LeadSender( $this->http, $this->queue, new RetryPolicy(), new FailureNotifier( $this->queue ) ) ) )->shortcode( array() ) );
	}

	public function test_signups_that_ask_again_do_not_count(): void {
		$this->http->push( new Response( 201 ) );
		foreach ( range( 1, 20 ) as $ignored ) {
			$this->form->process( self::post( array( 'ffgh_email' => 'nope' ) ) );
		}

		$this->assertSame( SignupForm::THANKS, $this->form->process( self::post() )['status'] );
		$this->assertCount( 1, $this->http->requests );
	}
}
