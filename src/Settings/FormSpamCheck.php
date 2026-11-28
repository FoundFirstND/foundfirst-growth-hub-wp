<?php
/**
 * Which connected Elementor forms have no spam protection.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Finds Elementor Pro forms that send to Growth Hub ("Send to Growth Hub" in their actions)
 * but have no honeypot, reCAPTCHA or Turnstile field. A spam bot filling in such a form
 * makes fake leads, and the text-back can text numbers that never asked. The settings page
 * lists them; nothing is blocked. Read only, and only on the settings page (cached an hour).
 */
final class FormSpamCheck {

	/** The Send to Growth Hub action's name in Elementor. */
	public const ACTION = 'growthhub';

	public const TRANSIENT = 'ffgh_form_spam_check';

	public const CACHE_TTL = 3600;

	/** Field types that count as spam protection (Elementor Pro's, and common add-ons'). */
	public const PROTECTION = array( 'honeypot', 'recaptcha', 'recaptcha_v3' );

	/**
	 * Unprotected connected forms on the site, cached for an hour.
	 *
	 * @return list<array{post_id: int, page: string, form: string}>
	 */
	public static function unprotected(): array {
		$cached = get_transient( self::TRANSIENT );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$found = array();

		foreach ( self::elementor_pages() as $post_id => $page ) {
			foreach ( self::unprotected_forms( $page['data'] ) as $form ) {
				$found[] = array(
					'post_id' => $post_id,
					'page'    => $page['title'],
					'form'    => $form,
				);
			}
		}

		set_transient( self::TRANSIENT, $found, self::CACHE_TTL );

		return $found;
	}

	/**
	 * Clear the cache (after the settings are saved, so a fixed form drops off the list).
	 */
	public static function flush(): void {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * The names of the forms in one page's Elementor data that send to Growth Hub without
	 * spam protection.
	 *
	 * @param string $elementor_data The page's `_elementor_data` (JSON).
	 * @return list<string>
	 */
	public static function unprotected_forms( string $elementor_data ): array {
		$elements = json_decode( $elementor_data, true );

		if ( ! is_array( $elements ) ) {
			return array();
		}

		$forms = array();
		self::walk( $elements, $forms );

		return $forms;
	}

	/**
	 * Whether a form's fields include spam protection.
	 *
	 * @param array<int, mixed> $fields The form's `form_fields`.
	 */
	public static function is_protected( array $fields ): bool {
		foreach ( $fields as $field ) {
			$type = is_array( $field ) ? strtolower( (string) ( $field['field_type'] ?? '' ) ) : '';

			if ( in_array( $type, self::PROTECTION, true ) || str_contains( $type, 'turnstile' ) || str_contains( $type, 'captcha' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Collect unprotected connected forms from an element tree.
	 *
	 * @param array<int|string, mixed> $elements Elements (each may have nested `elements`).
	 * @param list<string>             $forms    Found form names.
	 */
	private static function walk( array $elements, array &$forms ): void {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
			$actions  = is_array( $settings['submit_actions'] ?? null ) ? $settings['submit_actions'] : array();

			if ( 'form' === ( $element['widgetType'] ?? '' ) && in_array( self::ACTION, $actions, true ) ) {
				$fields = is_array( $settings['form_fields'] ?? null ) ? $settings['form_fields'] : array();

				if ( ! self::is_protected( $fields ) ) {
					$forms[] = '' !== trim( (string) ( $settings['form_name'] ?? '' ) ) ? (string) $settings['form_name'] : 'Form ' . (string) ( $element['id'] ?? '' );
				}
			}

			if ( is_array( $element['elements'] ?? null ) ) {
				self::walk( $element['elements'], $forms );
			}
		}
	}

	/**
	 * Published pages, posts and Elementor templates (popups included) whose Elementor data
	 * mentions the Growth Hub action, newest first, at most 200.
	 *
	 * @return array<int, array{title: string, data: string}>
	 */
	private static function elementor_pages(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin page only, cached above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, m.meta_value FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_key = '_elementor_data' AND m.meta_value LIKE %s AND p.post_status IN ('publish', 'private', 'future')
				ORDER BY p.post_modified DESC LIMIT 200",
				'%' . $wpdb->esc_like( '"' . self::ACTION . '"' ) . '%'
			)
		);

		$pages = array();

		foreach ( (array) $rows as $row ) {
			$pages[ (int) $row->ID ] = array(
				'title' => (string) $row->post_title,
				'data'  => (string) $row->meta_value,
			);
		}

		return $pages;
	}
}
