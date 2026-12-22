<?php
/**
 * The values a form test sends through a form.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\FormTest;

defined( 'ABSPATH' ) || exit;

/**
 * Fills an Elementor form's fields for a form test, from Growth Hub's marked values (API.md,
 * "What the plugin runs"). Pure: no WordPress calls.
 *
 * - The fields mapped in the form's Send to Growth Hub settings get the marked name, email and
 *   message (phone only when required).
 * - Other fields get a value by type, and only when required (email always).
 * - Acceptance and checkbox fields are never ticked, even when required: no consent is ever sent.
 */
final class FormEntry {

	/** Field types that are never filled. */
	private const NEVER = array( 'acceptance', 'checkbox', 'honeypot', 'recaptcha', 'recaptcha_v3', 'upload', 'step', 'html', 'password' );

	/**
	 * The entry, keyed by field ID (Elementor's `form_fields` post data).
	 *
	 * @param array<string, mixed>  $settings The form widget's settings (form_fields and the Growth Hub mapping).
	 * @param array<string, string> $values   Growth Hub's name, email, phone and message.
	 * @param string                $today    Today's date (Y-m-d), for date fields.
	 * @return array<string, string>
	 */
	public static function build( array $settings, array $values, string $today ): array {
		$mapped = array();
		foreach ( array( 'name', 'email', 'phone', 'message' ) as $key ) {
			$id = trim( (string) ( $settings[ 'ffgh_field_' . $key ] ?? '' ) );
			if ( '' !== $id ) {
				$mapped[ $id ] = $key;
			}
		}

		$entry  = array();
		$fields = is_array( $settings['form_fields'] ?? null ) ? $settings['form_fields'] : array();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || '' === (string) ( $field['custom_id'] ?? '' ) ) {
				continue;
			}

			$id       = (string) $field['custom_id'];
			$type     = strtolower( (string) ( $field['field_type'] ?? 'text' ) );
			$required = ! empty( $field['required'] );

			if ( in_array( $type, self::NEVER, true ) ) {
				$entry[ $id ] = '';
				continue;
			}

			if ( isset( $mapped[ $id ] ) ) {
				$key          = $mapped[ $id ];
				$entry[ $id ] = 'phone' === $key && ! $required ? '' : (string) ( $values[ $key ] ?? '' );
				continue;
			}

			$entry[ $id ] = self::by_type( $type, $field, $required, $values, $today );
		}

		return $entry;
	}

	/**
	 * A value for an unmapped field.
	 *
	 * @param string                $type     Field type.
	 * @param array<string, mixed>  $field    Field settings.
	 * @param bool                  $required Required.
	 * @param array<string, string> $values   Growth Hub's values.
	 * @param string                $today    Y-m-d.
	 */
	private static function by_type( string $type, array $field, bool $required, array $values, string $today ): string {
		if ( 'hidden' === $type ) {
			return (string) ( $field['field_value'] ?? '' );
		}

		if ( 'email' === $type ) {
			return (string) ( $values['email'] ?? '' );
		}

		if ( ! $required ) {
			return '';
		}

		return match ( $type ) {
			'textarea' => (string) ( $values['message'] ?? '' ),
			'tel' => (string) ( $values['phone'] ?? '' ),
			'select', 'radio' => self::first_option( (string) ( $field['field_options'] ?? '' ) ),
			'number' => is_numeric( $field['field_min'] ?? null ) ? (string) $field['field_min'] : '1',
			'date' => gmdate( 'Y-m-d', (int) strtotime( $today . ' +30 days' ) ),
			'time' => '10:00',
			'url' => 'https://example.com',
			default => (string) ( $values['name'] ?? '' ),
		};
	}

	/**
	 * The first option with a value from Elementor's options list ("Label|value" or "Label", one per line).
	 *
	 * @param string $options Options text.
	 */
	private static function first_option( string $options ): string {
		$lines = preg_split( '/\R/', $options );

		foreach ( false === $lines ? array() : $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			$parts = explode( '|', $line, 2 );
			$value = trim( $parts[1] ?? $parts[0] );

			// Skip a placeholder like "Choose one|" (no value): a required field refuses it.
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}
}
