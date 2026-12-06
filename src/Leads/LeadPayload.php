<?php
/**
 * Builds the POST /leads body.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Leads;

defined( 'ABSPATH' ) || exit;

/**
 * Turns raw lead data into a body that fits API.md's limits, so a long message or an odd
 * field never turns into a 422 (which is never retried, so the lead would be lost).
 */
final class LeadPayload {

	private const MAX_FIELDS       = 50;
	private const MAX_FIELD_NAME   = 100;
	private const MAX_FIELD_VALUE  = 2000;
	private const MAX_CONSENT_TEXT = 1000;

	/** A list tag Growth Hub accepts (API.md), e.g. "inventory-alerts". */
	public const LIST_TAG_PATTERN = '/^[a-z0-9-]{1,50}$/';

	/**
	 * Build the request body.
	 *
	 * @param array $input Keys: idempotency_key, name, email, phone, message, fields (label => value),
	 *                     page_url, form_name, sms_consent, consent_text, marketing_consent,
	 *                     marketing_consent_text, age_confirmed, age_confirmation_text, email_consent,
	 *                     email_consent_text, email_list, submitted_at, ip.
	 * @return array
	 */
	public static function build( array $input ): array {
		$fields = is_array( $input['fields'] ?? null ) ? $input['fields'] : array();

		$body = array(
			'idempotency_key' => self::text( $input['idempotency_key'] ?? '', 100 ),
			'name'            => self::text( $input['name'] ?? '', 255 ),
			'email'           => self::text( $input['email'] ?? '', 255 ),
			'phone'           => self::text( $input['phone'] ?? '', 50 ),
			'message'         => self::text( $input['message'] ?? '', 5000 ),
			'page_url'        => self::text( $input['page_url'] ?? '', 2048 ),
			'form_name'       => self::text( $input['form_name'] ?? '', 255 ),
			'submitted_at'    => self::text( $input['submitted_at'] ?? '', 64 ),
			'ip'              => self::text( $input['ip'] ?? '', 64 ),
		);

		// An email the API would reject must not sink the whole lead: keep what was typed as an extra field.
		if ( '' !== $body['email'] && false === filter_var( $body['email'], FILTER_VALIDATE_EMAIL ) ) {
			$fields        = array( 'Email (as typed)' => $body['email'] ) + $fields;
			$body['email'] = '';
		}

		if ( '' !== $body['page_url'] && ! preg_match( '#^https?://#i', $body['page_url'] ) ) {
			$body['page_url'] = '';
		}

		if ( '' !== $body['ip'] && false === filter_var( $body['ip'], FILTER_VALIDATE_IP ) ) {
			$body['ip'] = '';
		}

		$body = array_filter( $body, static fn ( $value ) => '' !== $value );

		// Each box is true only when strictly true and sent with its wording (API.md: the wording is
		// required when true, and a 422 is never retried). Otherwise false, with no wording.
		$boxes = array(
			'sms_consent'       => 'consent_text',
			'marketing_consent' => 'marketing_consent_text',
			'age_confirmed'     => 'age_confirmation_text',
		);
		foreach ( $boxes as $flag => $text_key ) {
			$text = self::text( $input[ $text_key ] ?? '', self::MAX_CONSENT_TEXT );
			if ( true === ( $input[ $flag ] ?? false ) && '' !== $text ) {
				$body[ $flag ]     = true;
				$body[ $text_key ] = $text;
			} else {
				$body[ $flag ] = false;
			}
		}

		// The email box needs an email to add (API.md: required when email_consent is true).
		$email_text = self::text( $input['email_consent_text'] ?? '', self::MAX_CONSENT_TEXT );
		if ( true === ( $input['email_consent'] ?? false ) && '' !== $email_text && isset( $body['email'] ) ) {
			$body['email_consent']      = true;
			$body['email_consent_text'] = $email_text;

			$list = self::text( $input['email_list'] ?? '', 50 );
			if ( 1 === preg_match( self::LIST_TAG_PATTERN, $list ) ) {
				$body['email_list'] = $list;
			}
		} else {
			$body['email_consent'] = false;
		}

		$extra = self::fields( $fields );
		if ( array() !== $extra ) {
			$body['fields'] = $extra;
		}

		return $body;
	}

	/**
	 * Trim extra fields to the API's limits: max 50 entries, names max 100 chars, values
	 * text/number/bool max 2000 chars. Arrays are joined with ", ".
	 *
	 * @param array $fields Label => value.
	 * @return array
	 */
	private static function fields( array $fields ): array {
		$out = array();

		foreach ( $fields as $label => $value ) {
			if ( count( $out ) >= self::MAX_FIELDS ) {
				break;
			}

			if ( is_array( $value ) ) {
				$value = implode( ', ', array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ), 'strlen' ) );
			}

			if ( is_string( $value ) ) {
				$value = self::text( $value, self::MAX_FIELD_VALUE );
				if ( '' === $value ) {
					continue;
				}
			} elseif ( ! is_int( $value ) && ! is_float( $value ) && ! is_bool( $value ) ) {
				continue;
			}

			$name = self::text( (string) $label, self::MAX_FIELD_NAME );
			if ( '' === $name ) {
				continue;
			}

			$out[ $name ] = $value;
		}

		return $out;
	}

	/**
	 * Trimmed string cut to a maximum length.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Max characters.
	 */
	public static function text( $value, int $max ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		return mb_substr( trim( (string) $value ), 0, $max );
	}
}
