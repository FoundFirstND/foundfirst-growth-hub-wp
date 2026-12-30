<?php
/**
 * Product posts settings.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Products;

use FoundFirst\GrowthHub\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Which posts are products and how their ACF fields and taxonomies map to the Growth Hub
 * product fields. The defaults are a boat dealer's "Units" (post type `unit`, field group
 * "Unit Details"), so a site set up that way works with the switch alone.
 */
final class ProductSettings {

	/** Option holding the mapping (an array, autoload off). */
	public const MAPPING = 'ffgh_products_mapping';

	/** Option: '1' when product posts are on. */
	public const ENABLED = 'ffgh_products_enabled';

	/** Option: the last send's outcome, for the settings page. */
	public const LAST = 'ffgh_products_last';

	/**
	 * The default mapping.
	 *
	 * @var array<string, mixed>
	 */
	public const DEFAULTS = array(
		'post_type'        => 'unit',
		'price_field'      => 'price',
		'sale_price_field' => 'sale_price',
		'call_field'       => 'call_for_price',
		'image_field'      => 'photo_1',
		'model_field'      => 'sb_size',
		'highlights_field' => 'highlights',
		'specs_field'      => 'additional_specs',
		'status_taxonomy'  => 'unit_status',
		'available_terms'  => array(),
		'fact_taxonomies'  => array( 'unit_make', 'unit_condition', 'unit_type' ),
		'excluded_fields'  => array( 'featured', 'video_url', 'spec_set' ),
		'taxonomy_labels'  => array(
			'unit_make'      => 'Make',
			'unit_condition' => 'Condition',
			'unit_type'      => 'Unit type',
		),
	);

	/**
	 * Whether product posts are on.
	 */
	public static function enabled(): bool {
		return '1' === (string) get_option( self::ENABLED, '0' );
	}

	/**
	 * The saved mapping over the defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function mapping(): array {
		$saved = get_option( self::MAPPING, array() );

		return array_merge( self::DEFAULTS, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * One mapping value.
	 *
	 * @param string $key Mapping key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		return self::mapping()[ $key ] ?? null;
	}

	/**
	 * Save the mapping (only known keys, sanitized).
	 *
	 * @param array<string, mixed> $mapping Mapping from the settings form.
	 */
	public static function save( array $mapping ): void {
		$clean = array();

		foreach ( array( 'post_type', 'price_field', 'sale_price_field', 'call_field', 'image_field', 'model_field', 'highlights_field', 'specs_field', 'status_taxonomy' ) as $key ) {
			$clean[ $key ] = sanitize_key( (string) ( $mapping[ $key ] ?? '' ) );
		}

		foreach ( array( 'available_terms', 'fact_taxonomies', 'excluded_fields' ) as $key ) {
			$values        = is_array( $mapping[ $key ] ?? null ) ? $mapping[ $key ] : array();
			$clean[ $key ] = array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $values ) ) ) ) );
		}

		$labels                   = is_array( $mapping['taxonomy_labels'] ?? null ) ? $mapping['taxonomy_labels'] : array();
		$clean['taxonomy_labels'] = array();
		foreach ( $labels as $taxonomy => $label ) {
			$label = trim( sanitize_text_field( (string) $label ) );
			if ( '' !== $label ) {
				$clean['taxonomy_labels'][ sanitize_key( (string) $taxonomy ) ] = mb_substr( $label, 0, 60 );
			}
		}

		Options::set( self::MAPPING, $clean );
	}

	/**
	 * Remember how the last product send went.
	 *
	 * @param string $message What happened (never the site key).
	 * @param bool   $ok      Whether Growth Hub took it.
	 */
	public static function record( string $message, bool $ok ): void {
		Options::set(
			self::LAST,
			array(
				'time'    => time(),
				'ok'      => $ok,
				'message' => mb_substr( $message, 0, 200 ),
			)
		);
	}

	/**
	 * The last send's outcome.
	 *
	 * @return array{time: int, ok: bool, message: string}|null
	 */
	public static function last(): ?array {
		$last = get_option( self::LAST, null );

		return is_array( $last ) && isset( $last['time'], $last['ok'], $last['message'] ) ? $last : null;
	}
}
