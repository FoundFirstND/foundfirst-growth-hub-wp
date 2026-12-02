<?php
/**
 * A product's POST /products body.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Products;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the body for POST /api/v1/products (see API.md) from a product post's ACF fields and
 * taxonomies, using the mapping in ProductSettings. Growth Hub writes captions from these
 * facts only, so:
 *
 * - only fields shown for the product's current choices are sent: ACF keeps the values of
 *   fields hidden by conditional logic (a unit switched from Boat to Pontoon still has its old
 *   Hull), and those must never reach a caption;
 * - numbers keep their units ("22 ft", "150 HP"), choices are sent as their labels, a ticked
 *   true/false field is "Yes" (an unticked one is left out), and "Label: Value" lines in the
 *   additional specs field become facts of their own;
 * - ACF taxonomy fields are sent as term names, never IDs; the availability taxonomy (Status)
 *   is never a fact; each label is sent once (the first wins);
 * - the model field (e.g. a SnoBear's "Size / model"), when filled in, is sent as "Model", so
 *   Growth Hub can show "Year Make Model";
 * - with call for price, no price is sent at all.
 */
final class ProductPayload {

	public const MAX_FACTS      = 40;
	public const MAX_HIGHLIGHTS = 10;

	/** Field types that are never facts. */
	private const SKIPPED_TYPES = array( 'image', 'gallery', 'file', 'url', 'link', 'message', 'tab', 'accordion', 'group', 'repeater', 'flexible_content', 'clone', 'post_object', 'page_link', 'relationship', 'user', 'google_map', 'oembed', 'wysiwyg', 'password' );

	/**
	 * The body for a product post, or why it can't be sent.
	 *
	 * @param int $post_id Product post ID.
	 * @return array{payload: ?array<string, mixed>, problem: ?string}
	 */
	public static function build( int $post_id ): array {
		if ( ! function_exists( 'get_field_objects' ) ) {
			return array(
				'payload' => null,
				'problem' => 'Advanced Custom Fields is not active.',
			);
		}

		$mapping   = ProductSettings::mapping();
		$formatted = get_field_objects( $post_id, true );
		$raw       = get_field_objects( $post_id, false );
		$formatted = is_array( $formatted ) ? $formatted : array();
		$raw       = is_array( $raw ) ? $raw : array();

		$raw_by_key = array();
		foreach ( $raw as $field ) {
			if ( isset( $field['key'] ) ) {
				$raw_by_key[ $field['key'] ] = $field;
			}
		}

		$image = self::image_url( $post_id, $raw[ $mapping['image_field'] ]['value'] ?? null );
		if ( '' === $image ) {
			return array(
				'payload' => null,
				'problem' => 'No photo: set a Featured Image.',
			);
		}

		$call_for_price = ! empty( $raw[ $mapping['call_field'] ]['value'] ?? null );
		$statuses       = self::terms( $post_id, (string) $mapping['status_taxonomy'] );
		$available      = array() !== array_intersect( array_keys( $statuses ), (array) $mapping['available_terms'] );

		$payload = array(
			'external_id'    => $mapping['post_type'] . ':' . $post_id,
			'title'          => mb_substr( self::plain( (string) get_post_field( 'post_title', $post_id ) ), 0, 200 ),
			'url'            => (string) get_permalink( $post_id ),
			'image_url'      => $image,
			'price'          => $call_for_price ? null : self::money( $raw[ $mapping['price_field'] ]['value'] ?? null ),
			'sale_price'     => $call_for_price ? null : self::money( $raw[ $mapping['sale_price_field'] ]['value'] ?? null ),
			'call_for_price' => $call_for_price,
			'available'      => $available,
			'status_label'   => array() !== $statuses ? mb_substr( (string) reset( $statuses ), 0, 100 ) : null,
			'facts'          => array_slice( self::facts( $post_id, $formatted, $raw_by_key, $mapping ), 0, self::MAX_FACTS ),
			'highlights'     => self::lines( $formatted[ $mapping['highlights_field'] ]['value'] ?? '', self::MAX_HIGHLIGHTS, 200 ),
		);

		return array(
			'payload' => $payload,
			'problem' => null,
		);
	}

	/**
	 * The facts: visible ACF fields in their order, then the fact taxonomies.
	 *
	 * @param int                  $post_id    Product post ID.
	 * @param array                $formatted  Field objects with formatted values, by name.
	 * @param array                $raw_by_key Field objects with raw values, by field key.
	 * @param array<string, mixed> $mapping    Mapping.
	 * @return list<array{label: string, value: string}>
	 */
	private static function facts( int $post_id, array $formatted, array $raw_by_key, array $mapping ): array {
		$skip  = array_merge(
			array( $mapping['price_field'], $mapping['sale_price_field'], $mapping['call_field'], $mapping['image_field'], $mapping['highlights_field'], $mapping['model_field'] ),
			(array) $mapping['excluded_fields']
		);
		$facts = array();

		// The model field (e.g. a SnoBear's "Size / model"), when shown and filled in, is the model.
		$model_field = $formatted[ $mapping['model_field'] ] ?? null;
		$model       = is_array( $model_field ) && self::visible( $model_field, $raw_by_key ) ? self::display( $model_field ) : '';
		if ( '' !== $model ) {
			$facts[] = self::fact( 'Model', $model );
		}

		foreach ( $formatted as $name => $field ) {
			$type = (string) ( $field['type'] ?? '' );

			if ( in_array( $name, $skip, true ) || in_array( $type, self::SKIPPED_TYPES, true ) || ! self::visible( $field, $raw_by_key ) ) {
				continue;
			}

			// ACF taxonomy fields: term names only (never IDs), and never the availability taxonomy.
			if ( 'taxonomy' === $type ) {
				$taxonomy = (string) ( $field['taxonomy'] ?? '' );
				$names    = $taxonomy !== $mapping['status_taxonomy'] ? self::term_names( $field['value'] ?? null, $taxonomy ) : array();
				if ( array() !== $names ) {
					$facts[] = self::fact( (string) ( $field['label'] ?? $name ), implode( ', ', $names ) );
				}
				continue;
			}

			if ( $name === $mapping['specs_field'] ) {
				foreach ( self::lines( $field['value'] ?? '', self::MAX_FACTS, 400 ) as $line ) {
					$parts = explode( ':', $line, 2 );
					if ( 2 === count( $parts ) && '' !== trim( $parts[0] ) && '' !== trim( $parts[1] ) ) {
						$facts[] = self::fact( $parts[0], $parts[1] );
					}
				}
				continue;
			}

			$value = self::display( $field );
			if ( '' !== $value ) {
				$facts[] = self::fact( (string) ( $field['label'] ?? $name ), $value );
			}
		}

		$labels = (array) $mapping['taxonomy_labels'];
		foreach ( (array) $mapping['fact_taxonomies'] as $taxonomy ) {
			$terms = self::terms( $post_id, $taxonomy );
			if ( array() !== $terms && $taxonomy !== $mapping['status_taxonomy'] ) {
				$facts[] = self::fact( self::taxonomy_label( $taxonomy, $labels ), implode( ', ', $terms ) );
			}
		}

		return self::unique( $facts, self::status_labels( $mapping ) );
	}

	/**
	 * Facts with each label once (the first wins), without any that is really the status.
	 *
	 * @param list<array{label: string, value: string}> $facts         Facts.
	 * @param list<string>                              $status_labels Lowercase labels of the status.
	 * @return list<array{label: string, value: string}>
	 */
	private static function unique( array $facts, array $status_labels ): array {
		$seen   = array();
		$unique = array();

		foreach ( $facts as $fact ) {
			$key = mb_strtolower( $fact['label'] );
			if ( isset( $seen[ $key ] ) || in_array( $key, $status_labels, true ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$unique[]     = $fact;
		}

		return $unique;
	}

	/**
	 * Labels the availability taxonomy goes by ("Status", its names, a saved label), lowercase.
	 * Never sent as a fact: it only decides available or not.
	 *
	 * @param array<string, mixed> $mapping Mapping.
	 * @return list<string>
	 */
	private static function status_labels( array $mapping ): array {
		$taxonomy = (string) $mapping['status_taxonomy'];
		$labels   = array( 'status', 'statuses' );

		if ( '' !== $taxonomy ) {
			$labels[] = mb_strtolower( self::taxonomy_label( $taxonomy, (array) $mapping['taxonomy_labels'] ) );
			$object   = function_exists( 'get_taxonomy' ) ? get_taxonomy( $taxonomy ) : false;
			if ( $object ) {
				$labels[] = mb_strtolower( (string) $object->labels->name );
				$labels[] = mb_strtolower( (string) $object->labels->singular_name );
			}
		}

		return array_values( array_unique( $labels ) );
	}

	/**
	 * A taxonomy's fact label: the saved one, else its singular name.
	 *
	 * @param string               $taxonomy Taxonomy.
	 * @param array<string, mixed> $labels   Saved labels.
	 */
	private static function taxonomy_label( string $taxonomy, array $labels ): string {
		if ( isset( $labels[ $taxonomy ] ) ) {
			return (string) $labels[ $taxonomy ];
		}

		$object = function_exists( 'get_taxonomy' ) ? get_taxonomy( $taxonomy ) : false;

		return $object ? (string) $object->labels->singular_name : $taxonomy;
	}

	/**
	 * Term names from an ACF taxonomy field's value (term objects, IDs, or arrays of either).
	 * IDs are looked up; anything that isn't a named term is dropped, so an ID is never sent.
	 *
	 * @param mixed  $value    Field value.
	 * @param string $taxonomy The field's taxonomy.
	 * @return list<string>
	 */
	private static function term_names( $value, string $taxonomy ): array {
		$names = array();

		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			if ( is_numeric( $item ) ) {
				$item = get_term( (int) $item, $taxonomy );
			}

			if ( is_object( $item ) && isset( $item->name ) && ! ( function_exists( 'is_wp_error' ) && is_wp_error( $item ) ) ) {
				$name = self::plain( (string) $item->name );
				if ( '' !== $name && ! is_numeric( $name ) ) {
					$names[] = $name;
				}
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Whether ACF would show this field for the post's current values: one rule group (OR) whose
	 * rules all match (AND), and the fields those rules depend on are shown too.
	 *
	 * @param array $field      Field object.
	 * @param array $raw_by_key Field objects with raw values, by key.
	 * @param int   $depth      Guard against rule loops.
	 */
	public static function visible( array $field, array $raw_by_key, int $depth = 0 ): bool {
		$logic = $field['conditional_logic'] ?? 0;

		if ( ! is_array( $logic ) || array() === $logic || $depth > 5 ) {
			return true;
		}

		foreach ( $logic as $group ) {
			$all = true;

			foreach ( (array) $group as $rule ) {
				$controller = $raw_by_key[ $rule['field'] ?? '' ] ?? null;

				if ( null === $controller || ! self::visible( $controller, $raw_by_key, $depth + 1 ) || ! self::matches( $rule, $controller['value'] ?? null ) ) {
					$all = false;
					break;
				}
			}

			if ( $all ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * One conditional logic rule against the controlling field's raw value. Unknown operators
	 * count as a match (show the field), like a rule ACF can't judge.
	 *
	 * @param array $rule  Rule (field, operator, value).
	 * @param mixed $value Raw value.
	 */
	private static function matches( array $rule, $value ): bool {
		$values = array_map( static fn ( $item ): string => is_bool( $item ) ? ( $item ? '1' : '0' ) : (string) $item, is_array( $value ) ? $value : array( $value ) );
		$values = array_values( array_filter( $values, static fn ( string $item ): bool => '' !== $item ) );
		$want   = (string) ( $rule['value'] ?? '' );

		switch ( $rule['operator'] ?? '==' ) {
			case '==':
				return in_array( $want, $values, true ) || ( '0' === $want && array() === $values );
			case '!=':
				return ! in_array( $want, $values, true ) && ! ( '0' === $want && array() === $values );
			case '==empty':
				return array() === $values;
			case '!=empty':
				return array() !== $values;
			case '==contains':
				return '' !== $want && str_contains( implode( ' ', $values ), $want );
			case '!=contains':
				return '' === $want || ! str_contains( implode( ' ', $values ), $want );
			default:
				return true;
		}
	}

	/**
	 * A field's value as people read it, or '' to leave it out.
	 *
	 * @param array $field Field object with its formatted value.
	 */
	private static function display( array $field ): string {
		$value = $field['value'] ?? null;

		switch ( $field['type'] ?? '' ) {
			case 'true_false':
				return $value ? 'Yes' : '';

			case 'number':
			case 'range':
				if ( ! is_numeric( $value ) ) {
					return '';
				}
				$number = rtrim( rtrim( number_format( (float) $value, 2, '.', '' ), '0' ), '.' );
				$number = (float) $value >= 10000 ? number_format( (float) $number ) : $number;
				$year   = 4 === strlen( $number ) && ctype_digit( $number ) ? $number : null;

				return trim( (string) ( $field['prepend'] ?? '' ) . ( $year ?? $number ) . ' ' . (string) ( $field['append'] ?? '' ) );

			case 'select':
			case 'radio':
			case 'button_group':
			case 'checkbox':
				$choices = is_array( $field['choices'] ?? null ) ? $field['choices'] : array();
				$labels  = array();
				foreach ( is_array( $value ) && ! isset( $value['label'] ) ? $value : array( $value ) as $item ) {
					if ( is_array( $item ) ) {
						$item = $item['label'] ?? '';
					}
					$item = (string) $item;
					if ( '' !== $item ) {
						$labels[] = (string) ( $choices[ $item ] ?? $item );
					}
				}

				return self::plain( implode( ', ', $labels ) );

			default:
				return is_scalar( $value ) ? self::plain( str_replace( array( "\r\n", "\n" ), '; ', trim( (string) $value ) ) ) : '';
		}
	}

	/**
	 * A fact within the API's limits.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @return array{label: string, value: string}
	 */
	private static function fact( string $label, string $value ): array {
		return array(
			'label' => mb_substr( self::plain( $label ), 0, 60 ),
			'value' => mb_substr( self::plain( $value ), 0, 300 ),
		);
	}

	/**
	 * Non-empty lines, at most `$max`, each cut to `$length` characters.
	 *
	 * @param mixed $text   Text.
	 * @param int   $max    Lines.
	 * @param int   $length Characters per line.
	 * @return list<string>
	 */
	private static function lines( $text, int $max, int $length ): array {
		if ( ! is_string( $text ) ) {
			return array();
		}

		$split = preg_split( '/\R/', $text );
		$lines = array_filter( array_map( static fn ( string $line ): string => self::plain( $line ), false === $split ? array() : $split ) );

		return array_values( array_map( static fn ( string $line ): string => mb_substr( $line, 0, $length ), array_slice( $lines, 0, $max ) ) );
	}

	/**
	 * Term names by slug for one taxonomy.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy.
	 * @return array<string, string>
	 */
	private static function terms( int $post_id, string $taxonomy ): array {
		if ( '' === $taxonomy ) {
			return array();
		}

		$terms = wp_get_post_terms( $post_id, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return array();
		}

		$names = array();
		foreach ( $terms as $term ) {
			$names[ (string) $term->slug ] = self::plain( (string) $term->name );
		}

		return $names;
	}

	/**
	 * The Featured Image, or the fallback image field, as a full-size URL ('' for none).
	 *
	 * @param int   $post_id  Post ID.
	 * @param mixed $fallback The fallback field's raw value (an attachment ID).
	 */
	private static function image_url( int $post_id, $fallback ): string {
		$id = (int) get_post_thumbnail_id( $post_id );

		if ( $id <= 0 && is_numeric( $fallback ) ) {
			$id = (int) $fallback;
		}

		$url = $id > 0 ? wp_get_attachment_image_url( $id, 'full' ) : false;

		return is_string( $url ) ? $url : '';
	}

	/**
	 * A price as a number, or null for none.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function money( $value ): ?float {
		return is_numeric( $value ) && (float) $value > 0 ? round( (float) $value, 2 ) : null;
	}

	/**
	 * Text without tags or entities, on one line.
	 *
	 * @param string $text Text.
	 */
	private static function plain( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) ) );
	}
}
