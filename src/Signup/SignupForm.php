<?php
/**
 * The [growthhub_signup] email list form.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Signup;

use FoundFirst\GrowthHub\Leads\LeadPayload;
use FoundFirst\GrowthHub\Leads\LeadSender;
use FoundFirst\GrowthHub\Leads\Status;
use FoundFirst\GrowthHub\Leads\VisitorIp;

defined( 'ABSPATH' ) || exit;

/**
 * An email signup form: name (optional), email and an unticked consent checkbox. It posts to
 * admin-post.php, which queues the signup for Growth Hub (POST /api/v1/subscribers, through the
 * same never-lose-it queue as leads) and sends the visitor back to the page with a thank-you.
 *
 * No nonce: pages with the form are often cached for longer than a nonce lives, and a stale one
 * would silently lose real signups. Instead:
 * - the list tag and consent wording travel signed (wp_hash), so the wording Growth Hub stores
 *   is the wording the page showed;
 * - a hidden honeypot field catches bots (they see the thank-you; nothing is sent);
 * - Growth Hub rate-limits each site and, with Mailchimp, asks new people to confirm by email.
 *
 * Markup (override with these classes):
 *   form.ffgh-signup
 *     p.ffgh-signup__message[.ffgh-signup__message--error]
 *     p.ffgh-signup__field > label + input
 *     p.ffgh-signup__consent > label > input[type=checkbox] + span
 *     div.ffgh-signup__hp (hidden honeypot)
 *     button.ffgh-signup__button
 */
final class SignupForm {

	public const SHORTCODE = 'growthhub_signup';
	public const ACTION    = 'ffgh_signup';
	public const STYLE     = 'ffgh-signup';

	/** Query args on the page after a signup. */
	public const RESULT_ARG = 'ffgh_signup';
	public const FORM_ARG   = 'ffgh_form';

	/** The honeypot input's name. People never see it; bots fill it in. */
	public const HONEYPOT = 'ffgh_website';

	public const THANKS  = 'thanks';
	public const INVALID = 'invalid';

	/**
	 * Forms rendered on this page so far, so each gets its own id and only the one that was
	 * submitted shows the result.
	 *
	 * @var int
	 */
	private int $rendered = 0;

	/**
	 * Constructor.
	 *
	 * @param LeadSender $sender Queues and sends the signup.
	 */
	public function __construct( private LeadSender $sender ) {}

	/**
	 * Register the shortcode and stylesheet.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		wp_register_style( self::STYLE, FFGH_URL . 'assets/signup.css', array(), FFGH_VERSION );
	}

	/**
	 * The consent wording when the shortcode doesn't give one.
	 */
	public static function default_consent(): string {
		/* translators: %s: the site's name. */
		return sprintf( __( 'Yes, email me news and deals from %s. I can unsubscribe anytime.', 'foundfirst-growth-hub' ), get_bloginfo( 'name' ) );
	}

	/**
	 * [growthhub_signup list="inventory-alerts" button="Sign up" consent="..." name="yes|no"
	 * thanks="..." class="extra-class"]
	 *
	 * Outputs nothing if anything goes wrong.
	 *
	 * @param array|string $atts Shortcode attributes.
	 */
	public function shortcode( $atts = array() ): string {
		try {
			$atts = shortcode_atts(
				array(
					'list'    => '',
					'button'  => __( 'Sign up', 'foundfirst-growth-hub' ),
					'consent' => '',
					'name'    => 'yes',
					'thanks'  => __( 'Thanks for signing up!', 'foundfirst-growth-hub' ),
					'class'   => '',
				),
				is_array( $atts ) ? $atts : array(),
				self::SHORTCODE
			);

			return $this->render( $atts );
		} catch ( \Throwable $e ) {
			unset( $e );
			return '';
		}
	}

	/**
	 * The form's HTML.
	 *
	 * @param array<string, string> $atts Shortcode attributes.
	 */
	private function render( array $atts ): string {
		wp_enqueue_style( self::STYLE );

		$form    = ++$this->rendered;
		$id      = 'ffgh-signup-' . $form;
		$list    = self::list_tag( (string) $atts['list'] );
		$consent = LeadPayload::text( '' !== trim( (string) $atts['consent'] ) ? $atts['consent'] : self::default_consent(), 1000 );
		$return  = get_permalink();
		$return  = is_string( $return ) && '' !== $return ? $return : home_url( '/' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$result = isset( $_GET[ self::RESULT_ARG ], $_GET[ self::FORM_ARG ] ) && absint( $_GET[ self::FORM_ARG ] ) === $form
			? sanitize_key( wp_unslash( $_GET[ self::RESULT_ARG ] ) )
			: '';
		// phpcs:enable

		$classes = trim( 'ffgh-signup ' . implode( ' ', array_map( 'sanitize_html_class', preg_split( '/\s+/', (string) $atts['class'] ) ) ) );

		$html = '<form id="' . esc_attr( $id ) . '" class="' . esc_attr( $classes ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';

		if ( self::THANKS === $result ) {
			$html .= '<p class="ffgh-signup__message" role="status">' . esc_html( (string) $atts['thanks'] ) . '</p>';
		} elseif ( self::INVALID === $result ) {
			$html .= '<p class="ffgh-signup__message ffgh-signup__message--error" role="alert">' . esc_html__( 'Please enter a valid email address and tick the box to sign up.', 'foundfirst-growth-hub' ) . '</p>';
		}

		$html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		$html .= '<input type="hidden" name="ffgh_list" value="' . esc_attr( $list ) . '">';
		$html .= '<input type="hidden" name="ffgh_consent_text" value="' . esc_attr( $consent ) . '">';
		$html .= '<input type="hidden" name="ffgh_sig" value="' . esc_attr( self::sign( $list, $consent ) ) . '">';
		$html .= '<input type="hidden" name="ffgh_return" value="' . esc_url( $return ) . '">';
		$html .= '<input type="hidden" name="' . esc_attr( self::FORM_ARG ) . '" value="' . esc_attr( (string) $form ) . '">';

		if ( 'no' !== strtolower( trim( (string) $atts['name'] ) ) ) {
			$html .= '<p class="ffgh-signup__field"><label for="' . esc_attr( $id ) . '-name">' . esc_html__( 'Name', 'foundfirst-growth-hub' ) . '</label>'
				. '<input id="' . esc_attr( $id ) . '-name" type="text" name="ffgh_name" autocomplete="name" maxlength="255"></p>';
		}

		$html .= '<p class="ffgh-signup__field"><label for="' . esc_attr( $id ) . '-email">' . esc_html__( 'Email', 'foundfirst-growth-hub' ) . '</label>'
			. '<input id="' . esc_attr( $id ) . '-email" type="email" name="ffgh_email" autocomplete="email" maxlength="255" required></p>';

		$html .= '<p class="ffgh-signup__consent"><label><input type="checkbox" name="ffgh_consent" value="1" required> <span>' . esc_html( $consent ) . '</span></label></p>';

		$html .= '<div class="ffgh-signup__hp" aria-hidden="true"><label for="' . esc_attr( $id ) . '-website">' . esc_html__( 'Leave this empty', 'foundfirst-growth-hub' ) . '</label>'
			. '<input id="' . esc_attr( $id ) . '-website" type="text" name="' . esc_attr( self::HONEYPOT ) . '" tabindex="-1" autocomplete="off"></div>';

		$html .= '<button type="submit" class="ffgh-signup__button">' . esc_html( (string) $atts['button'] ) . '</button>';

		return $html . '</form>';
	}

	/**
	 * admin-post.php handler (visitors and logged-in users): queue the signup, then send the
	 * visitor back to the form with the result.
	 */
	public function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- no nonce by design (cached pages); see the class comment.
		$post = is_array( $_POST ) ? wp_unslash( $_POST ) : array();

		$result = $this->process( is_array( $post ) ? $post : array() );
		$url    = add_query_arg(
			array(
				self::RESULT_ARG => $result['status'],
				self::FORM_ARG   => $result['form'],
			),
			$result['return']
		) . '#ffgh-signup-' . $result['form'];

		wp_safe_redirect( $url, 303 );
		exit;
	}

	/**
	 * Check a submitted form and queue the signup. Never throws, and never tells a bot it was
	 * caught: a honeypot or a tampered form gets the thank-you too.
	 *
	 * @param array $post Submitted fields (unslashed).
	 * @return array{status: string, form: int, return: string}
	 */
	public function process( array $post ): array {
		$form   = max( 1, absint( $post[ self::FORM_ARG ] ?? 1 ) );
		$return = remove_query_arg(
			array( self::RESULT_ARG, self::FORM_ARG ),
			wp_validate_redirect( esc_url_raw( self::field( $post, 'ffgh_return' ) ), home_url( '/' ) )
		);
		$result = array(
			'status' => self::THANKS,
			'form'   => $form,
			'return' => $return,
		);

		try {
			if ( '' !== self::field( $post, self::HONEYPOT ) ) {
				return $result;
			}

			$list    = self::field( $post, 'ffgh_list' );
			$consent = self::field( $post, 'ffgh_consent_text' );
			if ( ! hash_equals( self::sign( $list, $consent ), self::field( $post, 'ffgh_sig' ) ) ) {
				return $result;
			}

			$email = sanitize_email( self::field( $post, 'ffgh_email' ) );
			if ( ! is_email( $email ) || '1' !== self::field( $post, 'ffgh_consent' ) || '' === $consent ) {
				$result['status'] = self::INVALID;
				return $result;
			}

			$payload = array(
				'idempotency_key' => wp_generate_uuid4(),
				'email'           => LeadPayload::text( $email, 255 ),
				'consent'         => true,
				'consent_text'    => $consent,
				'page_url'        => LeadPayload::text( $return, 2048 ),
				'submitted_at'    => wp_date( 'c' ),
			);

			$name = LeadPayload::text( sanitize_text_field( self::field( $post, 'ffgh_name' ) ), 255 );
			if ( '' !== $name ) {
				$payload['name'] = $name;
			}
			if ( '' !== self::list_tag( $list ) ) {
				$payload['list'] = $list;
			}
			$ip = VisitorIp::get();
			if ( '' !== $ip ) {
				$payload['ip'] = $ip;
			}

			$this->sender->submit( $payload, '/subscribers' );
		} catch ( \Throwable $e ) {
			Status::record_error( time(), 0, 'Email signup error: ' . $e->getMessage() );
		}

		return $result;
	}

	/**
	 * The signature over a form's list tag and wording. Stable across page caches (unlike a
	 * nonce); changes only if the site's salts do.
	 *
	 * @param string $tag     List tag.
	 * @param string $consent Consent wording.
	 */
	public static function sign( string $tag, string $consent ): string {
		return wp_hash( $tag . "\n" . $consent, 'nonce' );
	}

	/**
	 * A list tag Growth Hub accepts, or '' (a typo in the shortcode must not lose signups to a 422).
	 *
	 * @param string $tag Shortcode value.
	 */
	public static function list_tag( string $tag ): string {
		$tag = trim( $tag );

		return 1 === preg_match( LeadPayload::LIST_TAG_PATTERN, $tag ) ? $tag : '';
	}

	/**
	 * A submitted text field, trimmed; '' when missing or not text.
	 *
	 * @param array  $post Submitted fields.
	 * @param string $key  Field name.
	 */
	private static function field( array $post, string $key ): string {
		return isset( $post[ $key ] ) && is_scalar( $post[ $key ] ) ? trim( (string) $post[ $key ] ) : '';
	}
}
