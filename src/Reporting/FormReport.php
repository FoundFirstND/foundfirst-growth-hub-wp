<?php
/**
 * The site's Elementor Pro forms, for the daily site report.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Reporting;

use FoundFirst\GrowthHub\Settings\FormSpamCheck;

defined( 'ABSPATH' ) || exit;

/**
 * Lists every Elementor Pro form on published pages, posts and templates (popups, headers,
 * footers): where it is, its ID and name, whether "Send to Growth Hub" is one of its actions,
 * and its spam protection. Growth Hub's site crawl uses it to flag forms whose leads never
 * reach the inbox. Read only; runs from the daily report's WP-Cron event, never in a visit.
 */
final class FormReport {

	/** Most forms sent (API.md's limit). */
	public const MAX_FORMS = 100;

	/** Most pages and templates read. */
	public const MAX_POSTS = 200;

	/** Template types named in `location`; any other template is "Template". */
	private const TEMPLATE_TYPES = array(
		'popup'  => 'Popup',
		'header' => 'Header',
		'footer' => 'Footer',
		'widget' => 'Global widget',
	);

	/**
	 * The forms, or null when Elementor Pro isn't active (then the report leaves `forms` out).
	 *
	 * @return list<array{page_url: ?string, location: string, form_id: string, form_name: ?string, sends_to_growth_hub: bool, spam_protection: list<string>}>|null
	 */
	public static function collect(): ?array {
		if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) {
			return null;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once a day from WP-Cron.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_type, m.meta_value FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_key = '_elementor_data' AND m.meta_value LIKE %s AND p.post_status = 'publish'
				ORDER BY p.post_modified DESC LIMIT %d",
				'%' . $wpdb->esc_like( '"widgetType":"form"' ) . '%',
				self::MAX_POSTS
			)
		);

		return self::from_rows( (array) $rows );
	}

	/**
	 * The forms in these posts (each with ID, post_title, post_type and the Elementor data).
	 *
	 * @param array<int, object> $rows Database rows.
	 * @return list<array{page_url: ?string, location: string, form_id: string, form_name: ?string, sends_to_growth_hub: bool, spam_protection: list<string>}>
	 */
	public static function from_rows( array $rows ): array {
		$forms = array();

		foreach ( $rows as $row ) {
			$elements = json_decode( (string) ( $row->meta_value ?? '' ), true );

			if ( ! is_array( $elements ) ) {
				continue;
			}

			$found = array();
			self::walk( $elements, $found );

			if ( array() === $found ) {
				continue;
			}

			[ $page_url, $location ] = self::place( $row );

			foreach ( $found as $form ) {
				$forms[] = array(
					'page_url' => $page_url,
					'location' => $location,
					...$form,
				);

				if ( count( $forms ) >= self::MAX_FORMS ) {
					return $forms;
				}
			}
		}

		return $forms;
	}

	/**
	 * The spam protection on one form: its spam fields, and Akismet when its switch is on.
	 *
	 * @param array<string, mixed> $settings The form widget's settings.
	 * @return list<string>
	 */
	public static function protection( array $settings ): array {
		$found  = array();
		$fields = is_array( $settings['form_fields'] ?? null ) ? $settings['form_fields'] : array();

		foreach ( $fields as $field ) {
			$type = is_array( $field ) ? strtolower( (string) ( $field['field_type'] ?? '' ) ) : '';

			$found[] = match ( true ) {
				in_array( $type, array( 'honeypot', 'recaptcha', 'recaptcha_v3' ), true ) => $type,
				str_contains( $type, 'hcaptcha' ) => 'hcaptcha',
				str_contains( $type, 'turnstile' ) => 'turnstile',
				default => null,
			};
		}

		if ( 'yes' === ( $settings['akismet_enabled'] ?? '' ) ) {
			$found[] = 'akismet';
		}

		return array_values( array_unique( array_filter( $found ) ) );
	}

	/**
	 * Where a post's forms are: a page's address and title, or (no address) a template's type and title.
	 *
	 * @param object $row Database row.
	 * @return array{0: ?string, 1: string}
	 */
	private static function place( object $row ): array {
		$id    = (int) ( $row->ID ?? 0 );
		$title = self::limit( (string) ( $row->post_title ?? '' ), 100 );

		if ( 'elementor_library' === ( $row->post_type ?? '' ) ) {
			$type  = (string) get_post_meta( $id, '_elementor_template_type', true );
			$label = self::TEMPLATE_TYPES[ $type ] ?? 'Template';

			return array( null, self::limit( $label . ': ' . $title, 150 ) );
		}

		$url = get_permalink( $id );

		return array( is_string( $url ) && strlen( $url ) <= 2048 ? $url : null, $title );
	}

	/**
	 * Collect the form widgets in an element tree.
	 *
	 * @param array<int|string, mixed> $elements Elements (each may have nested `elements`).
	 * @param list<array>              $forms    Found forms.
	 */
	private static function walk( array $elements, array &$forms ): void {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
			$id       = (string) ( $element['id'] ?? '' );

			if ( 'form' === ( $element['widgetType'] ?? '' ) && '' !== $id ) {
				$name    = trim( (string) ( $settings['form_name'] ?? '' ) );
				$actions = is_array( $settings['submit_actions'] ?? null ) ? $settings['submit_actions'] : array();

				$forms[] = array(
					'form_id'             => self::limit( $id, 50 ),
					'form_name'           => '' === $name ? null : self::limit( $name, 100 ),
					'sends_to_growth_hub' => in_array( FormSpamCheck::ACTION, $actions, true ),
					'spam_protection'     => self::protection( $settings ),
				);
			}

			if ( is_array( $element['elements'] ?? null ) ) {
				self::walk( $element['elements'], $forms );
			}
		}
	}

	/**
	 * Trim to the API's length limit.
	 *
	 * @param string $value Value.
	 * @param int    $max   Maximum length.
	 */
	private static function limit( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}
}
