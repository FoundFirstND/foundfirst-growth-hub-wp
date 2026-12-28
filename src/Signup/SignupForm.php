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
use FoundFirst\GrowthHub\Leads\SubmissionLimits;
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
 * - SubmissionLimits caps signups per visitor and per site each hour;
 * - Growth Hub rate-limits each site and, with Mailchimp, asks new people to confirm by email.
 *
 * Markup (override with these classes):
 *   form.ffgh-signup[.ffgh-signup--stacked|--inline][.ffgh-signup--no-name][.ffgh-signup--elementor]
 *     p.ffgh-signup__message[.ffgh-signup__message--error]
 *     p.ffgh-signup__field > label + input
 *     p.ffgh-signup__consent > label > input[type=checkbox] + span
 *     div.ffgh-signup__hp (hidden honeypot)
 *     div.ffgh-signup__actions > button.ffgh-signup__button
 *
 * With Elementor loaded, the actions div is also .elementor-button-wrapper and the button is
 * Elementor's (.elementor-button > .elementor-button-content-wrapper > .elementor-button-text),
 * so the site's global button style (Site Settings → Buttons) applies to it.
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
	public const BUSY    = 'busy';

	/** The layout option's values; anything else is stacked. */
	public const STACKED = 'stacked';
	public const INLINE  = 'inline';

	/**
	 * Forms rendered on this page so far, so each gets its own id and only the one that was
	 * submitted shows the result.
	 *
	 * @var int
	 */
	private int $rendered = 0;

	/**
	 * The form's limits.
	 *
	 * @var SubmissionLimits
	 */
	private SubmissionLimits $limits;

	/**
	 * Constructor.
	 *
	 * @param LeadSender            $sender Queues and sends the signup.
	 * @param SubmissionLimits|null $limits Limits (tests).
	 */
	public function __construct( private LeadSender $sender, ?SubmissionLimits $limits = null ) {
		$this->limits = $limits ?? new SubmissionLimits();
	}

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
	 * [growthhub_signup list="inventory-alerts" button_text="Sign up" consent="..." name="yes|no"
	 * thanks="..." class="extra-class" button_class="extra-class" layout="stacked|inline"]
	 *
	 * `button` is the 0.9.0 name for `button_text` and still works; `button_text` wins.
	 *
	 * Outputs nothing if anything goes wrong.
	 *
	 * @param array|string $atts Shortcode attributes.
	 */
	public function shortcode( $atts = array() ): string {
		try {
			$atts = shortcode_atts(
				array(
					'list'         => '',
					'button_text'  => '',
					'button'       => '',
					'consent'      => '',
					'name'         => 'yes',
					'thanks'       => __( 'Thanks for signing up!', 'foundfirst-growth-hub' ),
					'class'        => '',
					'button_class' => '',
					'layout'       => self::STACKED,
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

		$show_name = 'no' !== strtolower( trim( (string) $atts['name'] ) );
		$elementor = self::elementor_active();
		$layout    = self::INLINE === strtolower( trim( (string) $atts['layout'] ) ) ? self::INLINE : self::STACKED;
		$invalid   = self::INVALID === $result;
		$message   = $id . '-message';

		$classes = self::classes(
			array( 'ffgh-signup', 'ffgh-signup--' . $layout, $show_name ? '' : 'ffgh-signup--no-name', $elementor ? 'ffgh-signup--elementor' : '' ),
			(string) $atts['class']
		);

		$html = '<form id="' . esc_attr( $id ) . '" class="' . esc_attr( $classes ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';

		// The visitor comes back to this message (the redirect's #fragment), and it's focusable so
		// screen readers read it; role="alert" announces an error.
		if ( self::THANKS === $result ) {
			$html .= '<p id="' . esc_attr( $message ) . '" class="ffgh-signup__message" role="status" tabindex="-1">' . esc_html( (string) $atts['thanks'] ) . '</p>';
		} elseif ( $invalid ) {
			$html .= '<p id="' . esc_attr( $message ) . '" class="ffgh-signup__message ffgh-signup__message--error" role="alert" tabindex="-1">' . esc_html__( 'Please enter a valid email address and tick the box to sign up.', 'foundfirst-growth-hub' ) . '</p>';
		} elseif ( self::BUSY === $result ) {
			$html .= '<p id="' . esc_attr( $message ) . '" class="ffgh-signup__message ffgh-signup__message--error" role="alert" tabindex="-1">' . esc_html__( 'We couldn\'t sign you up right now. Please try again in an hour.', 'foundfirst-growth-hub' ) . '</p>';
		}

		$describe = $invalid ? ' aria-invalid="true" aria-describedby="' . esc_attr( $message ) . '"' : '';

		$html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		$html .= '<input type="hidden" name="ffgh_list" value="' . esc_attr( $list ) . '">';
		$html .= '<input type="hidden" name="ffgh_consent_text" value="' . esc_attr( $consent ) . '">';
		$html .= '<input type="hidden" name="ffgh_sig" value="' . esc_attr( self::sign( $list, $consent ) ) . '">';
		$html .= '<input type="hidden" name="ffgh_return" value="' . esc_url( $return ) . '">';
		$html .= '<input type="hidden" name="' . esc_attr( self::FORM_ARG ) . '" value="' . esc_attr( (string) $form ) . '">';

		if ( $show_name ) {
			$html .= '<p class="ffgh-signup__field ffgh-signup__field--name"><label for="' . esc_attr( $id ) . '-name">' . esc_html__( 'Name', 'foundfirst-growth-hub' ) . '</label>'
				. '<input id="' . esc_attr( $id ) . '-name" type="text" name="ffgh_name" autocomplete="name" maxlength="255"></p>';
		}

		$html .= '<p class="ffgh-signup__field ffgh-signup__field--email"><label for="' . esc_attr( $id ) . '-email">' . esc_html__( 'Email', 'foundfirst-growth-hub' ) . '</label>'
			. '<input id="' . esc_attr( $id ) . '-email" type="email" name="ffgh_email" autocomplete="email" maxlength="255" required' . $describe . '></p>';

		$html .= '<p class="ffgh-signup__consent"><label><input type="checkbox" name="ffgh_consent" value="1" required' . $describe . '> <span>' . esc_html( $consent ) . '</span></label></p>';

		$html .= '<div class="ffgh-signup__hp" aria-hidden="true"><label for="' . esc_attr( $id ) . '-website">' . esc_html__( 'Leave this empty', 'foundfirst-growth-hub' ) . '</label>'
			. '<input id="' . esc_attr( $id ) . '-website" type="text" name="' . esc_attr( self::HONEYPOT ) . '" tabindex="-1" autocomplete="off"></div>';

		$html .= self::button( self::button_text( $atts ), (string) $atts['button_class'], $elementor );

		return $html . '</form>';
	}

	/**
	 * The submit button, in Elementor's markup when Elementor is loaded.
	 *
	 * @param string $text      Button text.
	 * @param string $extra     Extra classes from the shortcode.
	 * @param bool   $elementor Whether Elementor is loaded.
	 */
	private static function button( string $text, string $extra, bool $elementor ): string {
		if ( ! $elementor ) {
			return '<div class="ffgh-signup__actions"><button type="submit" class="' . esc_attr( self::classes( array( 'ffgh-signup__button' ), $extra ) ) . '">' . esc_html( $text ) . '</button></div>';
		}

		return '<div class="ffgh-signup__actions elementor-button-wrapper">'
			. '<button type="submit" class="' . esc_attr( self::classes( array( 'ffgh-signup__button', 'elementor-button' ), $extra ) ) . '">'
			. '<span class="elementor-button-content-wrapper"><span class="elementor-button-text">' . esc_html( $text ) . '</span></span>'
			. '</button></div>';
	}

	/**
	 * The button text: button_text, else the 0.9.0 `button`, else "Sign up".
	 *
	 * @param array<string, string> $atts Shortcode attributes.
	 */
	private static function button_text( array $atts ): string {
		foreach ( array( 'button_text', 'button' ) as $key ) {
			if ( '' !== trim( (string) $atts[ $key ] ) ) {
				return (string) $atts[ $key ];
			}
		}

		return __( 'Sign up', 'foundfirst-growth-hub' );
	}

	/**
	 * Whether Elementor is loaded on this site, so its button classes and global styles apply.
	 */
	private static function elementor_active(): bool {
		return did_action( 'elementor/loaded' ) > 0;
	}

	/**
	 * The plugin's own classes plus the shortcode's extra ones, each sanitized.
	 *
	 * @param string[] $own   Classes the plugin adds ('' is skipped).
	 * @param string   $extra Space-separated classes from the shortcode.
	 */
	private static function classes( array $own, string $extra ): string {
		$extra = array_map( 'sanitize_html_class', preg_split( '/\s+/', $extra ) );

		return implode( ' ', array_unique( array_filter( array_merge( $own, $extra ), fn ( $name ) => '' !== $name ) ) );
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
		) . '#ffgh-signup-' . $result['form'] . '-message';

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

			$ip = VisitorIp::get();
			if ( ! $this->limits->allow( SubmissionLimits::SIGNUP, $ip ) ) {
				$result['status'] = self::BUSY;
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
			if ( '' !== $ip ) {
				$payload['ip'] = $ip;
			}

			if ( ! $this->sender->submit( $payload, '/subscribers', $this->limits->send_now() ) ) {
				$result['status'] = self::BUSY;
			}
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
