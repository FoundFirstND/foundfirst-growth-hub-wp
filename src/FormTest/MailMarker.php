<?php
/**
 * Marks the emails a form test sends.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\FormTest;

defined( 'ABSPATH' ) || exit;

/**
 * A `wp_mail` filter that is on only while a form test runs: every email gets Growth Hub's
 * subject prefix and, above the body, its notice ("This is an automatic test…"). It works on
 * whatever the email actions send (Elementor's default subject, Email 2, BCC copies), which
 * editing the form's settings would miss.
 */
final class MailMarker {

	/**
	 * Constructor.
	 *
	 * @param string $subject_prefix Added before every subject (e.g. "[TEST] FoundFirst form check: ").
	 * @param string $notice         Put above every body.
	 */
	public function __construct( private string $subject_prefix, private string $notice ) {}

	/**
	 * The `wp_mail` filter.
	 *
	 * @param mixed $args wp_mail's arguments (to, subject, message, headers, attachments).
	 * @return mixed
	 */
	public function filter( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}

		$subject = (string) ( $args['subject'] ?? '' );
		if ( ! str_starts_with( $subject, $this->subject_prefix ) ) {
			$args['subject'] = $this->subject_prefix . $subject;
		}

		$message = (string) ( $args['message'] ?? '' );
		if ( '' !== $this->notice && ! str_contains( $message, $this->notice ) ) {
			$args['message'] = self::is_html( $args['headers'] ?? '' )
				? '<p><strong>' . esc_html( $this->notice ) . '</strong></p>' . $message
				: $this->notice . "\n\n" . $message;
		}

		return $args;
	}

	/**
	 * Whether the email is HTML (a Content-Type: text/html header).
	 *
	 * @param mixed $headers A string of header lines, or an array of them.
	 */
	private static function is_html( $headers ): bool {
		$text = is_array( $headers ) ? implode( "\n", array_map( 'strval', $headers ) ) : (string) $headers;

		return 1 === preg_match( '#content-type:\s*text/html#i', $text );
	}
}
