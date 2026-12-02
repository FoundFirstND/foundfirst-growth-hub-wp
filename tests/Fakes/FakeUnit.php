<?php
/**
 * A Blake's Marine "Unit" for product tests.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Tests\Fakes;

use Brain\Monkey\Functions;

/**
 * Stubs ACF, taxonomies and post functions for one unit, shaped like the real "Unit Details"
 * field group (same names, types, keys and conditional logic). Change the public properties,
 * then call stub().
 */
final class FakeUnit {

	public int $id = 812;

	public string $title = '2021 Bennington 22 SSBXP';

	public string $status = 'publish';

	public string $post_type = 'unit';

	public int $thumbnail = 55;

	/** @var array<string, mixed> Raw values by field name. */
	public array $values = array(
		'stock_number'     => 'B-1042',
		'year'             => '2021',
		'model'            => '22 SSBXP',
		'price'            => '45995',
		'sale_price'       => '42995',
		'call_for_price'   => '0',
		'featured'         => '1',
		'highlights'       => "Tritoon package\nBimini top\n",
		'photo_1'          => '77',
		'video_url'        => 'https://youtu.be/abc',
		'spec_set'         => 'pontoon',
		'length'           => '22',
		'beam'             => '8 ft 6 in',
		'hull_material'    => 'aluminum',
		'tube_config'      => 'tritoon',
		'layout'           => 'rear_lounge',
		'engine'           => 'Yamaha F150',
		'horsepower'       => '150',
		'engine_hours'     => '85',
		'max_persons'      => '12',
		'sb_size'          => '',
		'heater'           => '1',
		'trailer_included' => '1',
		'trailer_details'  => 'Shoreland\'r tandem',
		'additional_specs' => "Fuel capacity: 32 gal\nnot a spec line\nColor: Champagne",
		// ACF taxonomy fields, stored as term IDs (as on Blake's site).
		'status_terms'     => 9,
		'make_term'        => 25,
		'condition_term'   => 7,
		'type_term'        => 31,
	);

	/** @var array<string, array<int, array{slug: string, name: string}>> Terms by taxonomy. */
	public array $terms = array(
		'unit_status'    => array(
			array(
				'slug' => 'available',
				'name' => 'Available',
			),
		),
		'unit_make'      => array(
			array(
				'slug' => 'bennington',
				'name' => 'Bennington',
			),
		),
		'unit_condition' => array(
			array(
				'slug' => 'used',
				'name' => 'Used',
			),
		),
		'unit_type'      => array(
			array(
				'slug' => 'pontoon',
				'name' => 'Pontoon',
			),
		),
	);

	/**
	 * The field group, in order: name => [type, label, extra settings].
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function fields(): array {
		$boat_or_pontoon = array( array( self::rule( 'spec_set', 'boat' ) ), array( self::rule( 'spec_set', 'pontoon' ) ) );

		return array(
			'stock_number'     => array(
				'type'  => 'text',
				'label' => 'Stock #',
			),
			'year'             => array(
				'type'  => 'number',
				'label' => 'Year',
			),
			'model'            => array(
				'type'  => 'text',
				'label' => 'Model',
			),
			'price'            => array(
				'type'    => 'number',
				'label'   => 'Price',
				'prepend' => '$',
			),
			'sale_price'       => array(
				'type'    => 'number',
				'label'   => 'Sale price',
				'prepend' => '$',
			),
			'call_for_price'   => array(
				'type'  => 'true_false',
				'label' => 'Call for price',
			),
			'featured'         => array(
				'type'  => 'true_false',
				'label' => 'Feature on homepage',
			),
			'highlights'       => array(
				'type'  => 'textarea',
				'label' => 'Highlights',
			),
			'photo_1'          => array(
				'type'  => 'image',
				'label' => 'Photo 1',
			),
			'video_url'        => array(
				'type'  => 'url',
				'label' => 'Walkaround video URL',
			),
			'spec_set'         => array(
				'type'    => 'button_group',
				'label'   => 'Spec set',
				'choices' => array(
					'boat'     => 'Boat',
					'pontoon'  => 'Pontoon',
					'snowbear' => 'SnoBear',
				),
			),
			'length'           => array(
				'type'              => 'number',
				'label'             => 'Length',
				'append'            => 'ft',
				'conditional_logic' => $boat_or_pontoon,
			),
			'beam'             => array(
				'type'              => 'text',
				'label'             => 'Beam',
				'conditional_logic' => $boat_or_pontoon,
			),
			'hull_material'    => array(
				'type'              => 'select',
				'label'             => 'Hull',
				'choices'           => array(
					'aluminum'   => 'Aluminum',
					'fiberglass' => 'Fiberglass',
				),
				'conditional_logic' => array( array( self::rule( 'spec_set', 'boat' ) ) ),
			),
			'tube_config'      => array(
				'type'              => 'select',
				'label'             => 'Tubes',
				'choices'           => array(
					'2_tube'  => '2-tube',
					'tritoon' => 'Tritoon',
				),
				'conditional_logic' => array( array( self::rule( 'spec_set', 'pontoon' ) ) ),
			),
			'layout'           => array(
				'type'              => 'select',
				'label'             => 'Layout',
				'choices'           => array(
					'fish'        => 'Fish',
					'rear_lounge' => 'Rear lounge',
				),
				'conditional_logic' => array( array( self::rule( 'spec_set', 'pontoon' ) ) ),
			),
			'engine'           => array(
				'type'              => 'text',
				'label'             => 'Engine make / model',
				'conditional_logic' => $boat_or_pontoon,
			),
			'horsepower'       => array(
				'type'              => 'number',
				'label'             => 'Horsepower',
				'append'            => 'HP',
				'conditional_logic' => $boat_or_pontoon,
			),
			'engine_hours'     => array(
				'type'              => 'number',
				'label'             => 'Engine hours',
				'append'            => 'hrs',
				'conditional_logic' => $boat_or_pontoon,
			),
			'max_persons'      => array(
				'type'              => 'number',
				'label'             => 'Max persons',
				'conditional_logic' => $boat_or_pontoon,
			),
			'sb_size'          => array(
				'type'              => 'text',
				'label'             => 'Size / model',
				'conditional_logic' => array( array( self::rule( 'spec_set', 'snowbear' ) ) ),
			),
			'heater'           => array(
				'type'              => 'true_false',
				'label'             => 'Heater',
				'conditional_logic' => array( array( self::rule( 'spec_set', 'snowbear' ) ) ),
			),
			'trailer_included' => array(
				'type'              => 'true_false',
				'label'             => 'Trailer included',
				'conditional_logic' => array_merge( $boat_or_pontoon, array( array( self::rule( 'spec_set', 'snowbear' ) ) ) ),
			),
			'trailer_details'  => array(
				'type'              => 'text',
				'label'             => 'Trailer details',
				'conditional_logic' => array( array( self::rule( 'trailer_included', '1' ) ) ),
			),
			'additional_specs' => array(
				'type'  => 'textarea',
				'label' => 'Additional specs',
			),
			'status_terms'     => array(
				'type'     => 'taxonomy',
				'label'    => 'Status',
				'taxonomy' => 'unit_status',
			),
			'make_term'        => array(
				'type'     => 'taxonomy',
				'label'    => 'Make',
				'taxonomy' => 'unit_make',
			),
			'condition_term'   => array(
				'type'     => 'taxonomy',
				'label'    => 'Condition',
				'taxonomy' => 'unit_condition',
			),
			'type_term'        => array(
				'type'     => 'taxonomy',
				'label'    => 'Unit type',
				'taxonomy' => 'unit_type',
			),
		);
	}

	/**
	 * An "==" rule on another field (by its key).
	 *
	 * @param string $field Field name.
	 * @param string $value Value.
	 * @return array<string, string>
	 */
	private static function rule( string $field, string $value ): array {
		return array(
			'field'    => 'field_blakes_' . $field,
			'operator' => '==',
			'value'    => $value,
		);
	}

	/**
	 * Field objects as ACF returns them.
	 *
	 * @param bool $formatted Formatted values (true) or raw.
	 * @return array<string, array<string, mixed>>
	 */
	public function field_objects( bool $formatted ): array {
		$objects = array();

		foreach ( self::fields() as $name => $field ) {
			$value = $this->values[ $name ] ?? null;

			if ( $formatted && 'true_false' === $field['type'] ) {
				$value = '1' === (string) $value;
			}

			// The real group returns labels for selects (return_format label).
			if ( $formatted && 'select' === $field['type'] && '' !== (string) $value ) {
				$value = $field['choices'][ $value ] ?? $value;
			}

			$objects[ $name ] = array_merge(
				array(
					'key'               => 'field_blakes_' . $name,
					'name'              => $name,
					'value'             => $value,
					'conditional_logic' => 0,
				),
				$field
			);
		}

		return $objects;
	}

	/**
	 * Stub WordPress and ACF for this unit.
	 */
	public function stub(): void {
		Functions\when( 'get_field_objects' )->alias( fn ( $post_id, $format ) => (int) $post_id === $this->id ? $this->field_objects( (bool) $format ) : false );
		Functions\when( 'get_post_field' )->alias( fn ( $field, $post_id ) => 'post_title' === $field && (int) $post_id === $this->id ? $this->title : '' );
		Functions\when( 'get_post_type' )->alias( fn ( $post_id ) => (int) $post_id === $this->id ? $this->post_type : 'post' );
		Functions\when( 'get_post_status' )->alias( fn ( $post_id ) => (int) $post_id === $this->id ? $this->status : 'draft' );
		Functions\when( 'get_permalink' )->justReturn( 'https://blakesmarine.example/units/2021-bennington-22-ssbxp/' );
		Functions\when( 'get_post_thumbnail_id' )->alias( fn () => $this->thumbnail );
		Functions\when( 'wp_get_attachment_image_url' )->alias( fn ( $id ) => $id > 0 ? "https://blakesmarine.example/wp-content/uploads/photo-{$id}.jpg" : false );
		Functions\when( 'wp_get_post_terms' )->alias(
			fn ( $post_id, $taxonomy ) => array_map( static fn ( array $term ) => (object) $term, $this->terms[ $taxonomy ] ?? array() )
		);
		Functions\when( 'get_taxonomy' )->justReturn( false );
		Functions\when( 'get_term' )->alias(
			fn ( $id ) => array(
				9  => (object) array(
					'term_id' => 9,
					'slug'    => 'available',
					'name'    => 'Available',
				),
				25 => (object) array(
					'term_id' => 25,
					'slug'    => 'bennington',
					'name'    => 'Bennington',
				),
				7  => (object) array(
					'term_id' => 7,
					'slug'    => 'used',
					'name'    => 'Used',
				),
				31 => (object) array(
					'term_id' => 31,
					'slug'    => 'pontoon',
					'name'    => 'Pontoon',
				),
				40 => (object) array(
					'term_id' => 40,
					'slug'    => 'snobear',
					'name'    => 'SnoBear',
				),
			)[ (int) $id ] ?? null
		);
		Functions\when( 'wp_strip_all_tags' )->alias( fn ( $text ) => strip_tags( (string) $text ) );
	}
}
