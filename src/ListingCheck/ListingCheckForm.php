<?php
/**
 * The [growthhub_listing_check] Free Google Profile Check.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\ListingCheck;

use FoundFirst\GrowthHub\Leads\LeadPayload;
use FoundFirst\GrowthHub\Options;

defined( 'ABSPATH' ) || exit;

/**
 * The check form, an empty result area that assets/listing-check.js fills from the plugin's REST
 * routes, and the report form. Its CSS, JS and Cloudflare Turnstile load only on pages that show it.
 *
 * Shown only with a Turnstile site key and a Growth Hub site key saved. Until then visitors see
 * nothing and admins see a note. Without JavaScript, visitors see the Text me / Email me buttons
 * (when the shortcode gives text_number or email).
 *
 * Markup (override with these classes):
 *   div.ffgh-listing-check[.ffgh-listing-check--elementor]
 *     form.ffgh-listing-check__form (hidden until the script runs)
 *       h2.ffgh-listing-check__heading, p.ffgh-listing-check__intro
 *       p.ffgh-listing-check__field > label + input (name, city)
 *       div.ffgh-listing-check__turnstile, div.ffgh-listing-check__hp
 *       div.ffgh-listing-check__actions > button.ffgh-listing-check__button
 *       p.ffgh-listing-check__fine
 *     div.ffgh-listing-check__result (filled by the script)
 *     form.ffgh-listing-check__report (shown after a score)
 *     div.ffgh-listing-check__done
 *     noscript > div.ffgh-listing-check__contact
 */
final class ListingCheckForm {

	public const SHORTCODE = 'growthhub_listing_check';
	public const STYLE     = 'ffgh-listing-check';
	public const SCRIPT    = 'ffgh-listing-check';
	public const TURNSTILE = 'ffgh-turnstile';

	private const TURNSTILE_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

	/**
	 * Forms rendered on this page so far, so each gets its own ids.
	 *
	 * @var int
	 */
	private int $rendered = 0;

	/**
	 * Register the shortcode and assets.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		wp_register_style( self::STYLE, FFGH_URL . 'assets/listing-check.css', array(), FFGH_VERSION );
		// Cloudflare asks that its script is loaded from its own address, unversioned. The form's script
		// renders the (usually invisible) Turnstile widget once the form is showing.
		wp_register_script(
			self::TURNSTILE,
			self::TURNSTILE_URL,
			array(),
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- see above.
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			self::SCRIPT,
			FFGH_URL . 'assets/listing-check.js',
			array(),
			FFGH_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * The default wording for the SMS box (the one on foundfirst.us/free-check/, with its own first sentence).
	 */
	public static function default_consent(): string {
		return sprintf(
			/* translators: %s: the site's name. */
			__( 'Text me about my Google Profile Check. By checking this box, you agree to receive text messages from %s at the number above. Message frequency varies. Msg and data rates may apply. Reply STOP to opt out or HELP for help. Consent is not a condition of purchase. See our SMS terms and privacy policy.', 'foundfirst-growth-hub' ),
			get_bloginfo( 'name' )
		);
	}

	/**
	 * [growthhub_listing_check heading="..." button="..." consent_box="no|yes" consent="..."
	 * text_number="+17015990187" email="info@example.com" class="extra-class"]
	 *
	 * consent_box="yes" shows the SMS box on the report form (off by default: turn it on only when
	 * the business's approved texting campaign covers this form). text_number and email win over
	 * the business's settings in Growth Hub. Outputs nothing if
	 * anything goes wrong.
	 *
	 * @param array|string $atts Shortcode attributes.
	 */
	public function shortcode( $atts = array() ): string {
		try {
			$atts = shortcode_atts(
				array(
					'heading'     => __( 'Free Google Profile Check', 'foundfirst-growth-hub' ),
					'button'      => __( 'Check my Google Profile', 'foundfirst-growth-hub' ),
					'consent_box' => 'no',
					'consent'     => '',
					'text_number' => '',
					'email'       => '',
					'class'       => '',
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
	 * The HTML.
	 *
	 * @param array<string, string> $atts Shortcode attributes.
	 */
	public function render( array $atts ): string {
		$turnstile = Options::turnstile_site_key();

		if ( '' === $turnstile || '' === Options::site_key() ) {
			return current_user_can( 'manage_options' )
				? '<p class="ffgh-listing-check__note">' . esc_html__( 'Google Profile Check: add the Turnstile site key (and the Growth Hub site key) in Settings → Growth Hub. Only admins see this note; visitors see nothing yet.', 'foundfirst-growth-hub' ) . '</p>'
				: '';
		}

		wp_enqueue_style( self::STYLE );
		wp_enqueue_script( self::TURNSTILE );
		wp_enqueue_script( self::SCRIPT );

		$id        = 'ffgh-listing-check-' . ( ++$this->rendered );
		$consent   = LeadPayload::text( '' !== trim( (string) $atts['consent'] ) ? $atts['consent'] : self::default_consent(), 1000 );
		$number    = self::phone( (string) $atts['text_number'] );
		$email     = sanitize_email( (string) $atts['email'] );
		$email     = is_email( $email ) ? $email : '';
		$elementor = did_action( 'elementor/loaded' ) > 0;
		$classes   = self::classes( array( 'ffgh-listing-check', $elementor ? 'ffgh-listing-check--elementor' : '' ), (string) $atts['class'] );

		$html = '<div id="' . esc_attr( $id ) . '" class="' . esc_attr( $classes ) . '" data-ffgh-listing-check'
			. ' data-endpoint="' . esc_url( ListingCheckEndpoint::url() ) . '"'
			. ' data-text-number="' . esc_attr( $number ) . '"'
			. ' data-email="' . esc_attr( $email ) . '"'
			. ' data-site="' . esc_attr( get_bloginfo( 'name' ) ) . '"'
			. ' data-analytics="' . ( Options::analytics_enabled() ? '1' : '0' ) . '"'
			. ' data-elementor="' . ( $elementor ? '1' : '0' ) . '">';

		// The check form.
		$html .= '<form class="ffgh-listing-check__form" hidden novalidate>';
		if ( '' !== trim( (string) $atts['heading'] ) ) {
			$html .= '<h2 class="ffgh-listing-check__heading">' . esc_html( (string) $atts['heading'] ) . '</h2>';
		}
		$html .= '<p class="ffgh-listing-check__intro">' . esc_html__( 'Type your business name and city. You\'ll get a score in a few seconds. No login.', 'foundfirst-growth-hub' ) . '</p>';
		$html .= self::input( $id . '-name', 'name', __( 'Business name', 'foundfirst-growth-hub' ), 'text', 'organization', 120, true );
		$html .= self::input( $id . '-city', 'city', __( 'City and state', 'foundfirst-growth-hub' ), 'text', 'address-level2', 120, true, __( 'Grand Forks, ND', 'foundfirst-growth-hub' ) );
		$html .= self::honeypot( $id );
		$html .= '<div class="ffgh-listing-check__turnstile" data-sitekey="' . esc_attr( $turnstile ) . '"></div>';
		$html .= '<p class="ffgh-listing-check__message" role="alert" hidden></p>';
		$html .= self::button( (string) $atts['button'], $elementor );
		$html .= '<p class="ffgh-listing-check__fine">' . esc_html__( 'We only look at your public Google Profile.', 'foundfirst-growth-hub' ) . '</p>';
		$html .= '</form>';

		// Filled by the script; focused when it changes, and announced.
		$html .= '<div class="ffgh-listing-check__result" aria-live="polite" tabindex="-1"></div>';

		// The report form, shown after a score.
		$html .= '<form class="ffgh-listing-check__report" hidden novalidate>';
		$html .= '<h3 class="ffgh-listing-check__subheading">' . esc_html__( 'Get your full report', 'foundfirst-growth-hub' ) . '</h3>';
		$html .= '<p>' . esc_html__( 'The 3 to 5 things to fix first, and how to do each one. We\'ll email it to you.', 'foundfirst-growth-hub' ) . '</p>';
		$html .= self::input( $id . '-your-name', 'name', __( 'Your name', 'foundfirst-growth-hub' ), 'text', 'name', 255, true );
		$html .= self::input( $id . '-email', 'email', __( 'Email', 'foundfirst-growth-hub' ), 'email', 'email', 255, true );
		$html .= self::input( $id . '-phone', 'phone', __( 'Phone (optional)', 'foundfirst-growth-hub' ), 'tel', 'tel', 50, false );
		if ( self::consent_box( (string) $atts['consent_box'] ) ) {
			$html .= '<p class="ffgh-listing-check__consent"><label><input type="checkbox" name="sms_consent" value="1"> <span>' . esc_html( $consent ) . '</span></label></p>';
			$html .= '<input type="hidden" name="consent_text" value="' . esc_attr( $consent ) . '">';
			$html .= '<input type="hidden" name="sig" value="' . esc_attr( ListingCheckEndpoint::sign( $consent ) ) . '">';
		}
		$html .= self::honeypot( $id . '-report' );
		$html .= '<p class="ffgh-listing-check__message" role="alert" hidden></p>';
		$html .= self::button( __( 'Email me my report', 'foundfirst-growth-hub' ), $elementor );
		$html .= '</form>';

		$html .= '<div class="ffgh-listing-check__done" role="status" tabindex="-1" hidden><p><strong>' . esc_html__( 'It\'s on the way.', 'foundfirst-growth-hub' ) . '</strong> '
			. esc_html(
				sprintf(
					/* translators: %s: the site's name. */
					__( 'Look for an email from %s in the next few minutes. Check spam if you don\'t see it.', 'foundfirst-growth-hub' ),
					get_bloginfo( 'name' )
				)
			) . '</p></div>';

		$html .= '<noscript>' . self::contact_buttons( $number, $email, $elementor ) . '</noscript>';

		return $html . '</div>';
	}

	/**
	 * The Text me / Email me buttons for visitors without JavaScript ('' with neither).
	 *
	 * @param string $number    E.164 number, or ''.
	 * @param string $email     Email, or ''.
	 * @param bool   $elementor Whether Elementor is loaded.
	 */
	private static function contact_buttons( string $number, string $email, bool $elementor ): string {
		if ( '' === $number && '' === $email ) {
			return '';
		}

		$class = 'ffgh-listing-check__button' . ( $elementor ? ' elementor-button' : '' );
		$html  = '<div class="ffgh-listing-check__contact">';

		if ( '' !== $number ) {
			$html .= '<a class="' . esc_attr( $class ) . '" href="' . esc_url( 'sms:' . $number, array( 'sms' ) ) . '">' . esc_html__( 'Text me about my score', 'foundfirst-growth-hub' ) . '</a>';
		}
		if ( '' !== $email ) {
			$html .= '<a class="' . esc_attr( $class ) . '" href="' . esc_url( 'mailto:' . $email, array( 'mailto' ) ) . '">' . esc_html__( 'Email me', 'foundfirst-growth-hub' ) . '</a>';
		}

		return $html . '</div>';
	}

	/**
	 * A labelled input.
	 *
	 * @param string $id           Element id.
	 * @param string $name         Field name.
	 * @param string $label        Label.
	 * @param string $type         Input type.
	 * @param string $autocomplete Autocomplete token.
	 * @param int    $max          Max length.
	 * @param bool   $required     Required.
	 * @param string $placeholder  Placeholder.
	 */
	private static function input( string $id, string $name, string $label, string $type, string $autocomplete, int $max, bool $required, string $placeholder = '' ): string {
		return '<p class="ffgh-listing-check__field ffgh-listing-check__field--' . esc_attr( $name ) . '"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
			. '<input id="' . esc_attr( $id ) . '" type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" autocomplete="' . esc_attr( $autocomplete ) . '" maxlength="' . esc_attr( (string) $max ) . '"'
			. ( '' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : '' )
			. ( $required ? ' required' : '' ) . '></p>';
	}

	/**
	 * The hidden honeypot field.
	 *
	 * @param string $id Element id prefix.
	 */
	private static function honeypot( string $id ): string {
		return '<div class="ffgh-listing-check__hp" aria-hidden="true"><label for="' . esc_attr( $id ) . '-website">' . esc_html__( 'Leave this empty', 'foundfirst-growth-hub' ) . '</label>'
			. '<input id="' . esc_attr( $id ) . '-website" type="text" name="' . esc_attr( ListingCheckEndpoint::HONEYPOT ) . '" tabindex="-1" autocomplete="off"></div>';
	}

	/**
	 * A submit button, in Elementor's markup when Elementor is loaded (so the site's button style applies).
	 *
	 * @param string $text      Button text.
	 * @param bool   $elementor Whether Elementor is loaded.
	 */
	private static function button( string $text, bool $elementor ): string {
		if ( ! $elementor ) {
			return '<div class="ffgh-listing-check__actions"><button type="submit" class="ffgh-listing-check__button">' . esc_html( $text ) . '</button></div>';
		}

		return '<div class="ffgh-listing-check__actions elementor-button-wrapper"><button type="submit" class="ffgh-listing-check__button elementor-button">'
			. '<span class="elementor-button-content-wrapper"><span class="elementor-button-text">' . esc_html( $text ) . '</span></span></button></div>';
	}

	/**
	 * Whether the shortcode turns the SMS box on ("yes", "on", "true" or "1"). Off otherwise.
	 *
	 * @param string $value consent_box as given.
	 */
	public static function consent_box( string $value ): bool {
		return in_array( strtolower( trim( $value ) ), array( 'yes', 'on', 'true', '1' ), true );
	}

	/**
	 * A US number as +1XXXXXXXXXX, or ''.
	 *
	 * @param string $number As typed in the shortcode.
	 */
	public static function phone( string $number ): string {
		$digits = (string) preg_replace( '/\D+/', '', $number );
		if ( 11 === strlen( $digits ) && str_starts_with( $digits, '1' ) ) {
			$digits = substr( $digits, 1 );
		}

		return 10 === strlen( $digits ) ? '+1' . $digits : '';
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
}
