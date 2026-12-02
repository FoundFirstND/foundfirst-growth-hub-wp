<?php
/**
 * Products\ProductPayload tests.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Tests\Unit;

use FoundFirst\GrowthHub\Products\ProductPayload;
use FoundFirst\GrowthHub\Products\ProductSettings;
use FoundFirst\GrowthHub\Tests\Fakes\FakeUnit;
use FoundFirst\GrowthHub\Tests\TestCase;

final class ProductPayloadTest extends TestCase {

	private FakeUnit $unit;

	protected function setUp(): void {
		parent::setUp();

		$this->options[ ProductSettings::MAPPING ] = array( 'available_terms' => array( 'available', 'in-stock' ) );
		$this->unit                                = new FakeUnit();
		$this->unit->stub();
	}

	/**
	 * Facts as label => value.
	 *
	 * @param array $payload Payload.
	 * @return array<string, string>
	 */
	private static function facts( array $payload ): array {
		return array_column( $payload['facts'], 'value', 'label' );
	}

	public function test_a_unit_becomes_the_documented_body(): void {
		$payload = ProductPayload::build( 812 )['payload'];

		$this->assertSame( 'unit:812', $payload['external_id'] );
		$this->assertSame( '2021 Bennington 22 SSBXP', $payload['title'] );
		$this->assertSame( 'https://blakesmarine.example/units/2021-bennington-22-ssbxp/', $payload['url'] );
		$this->assertSame( 'https://blakesmarine.example/wp-content/uploads/photo-55.jpg', $payload['image_url'] );
		$this->assertSame( 45995.0, $payload['price'] );
		$this->assertSame( 42995.0, $payload['sale_price'] );
		$this->assertFalse( $payload['call_for_price'] );
		$this->assertTrue( $payload['available'] );
		$this->assertSame( 'Available', $payload['status_label'] );
		$this->assertSame( array( 'Tritoon package', 'Bimini top' ), $payload['highlights'] );
	}

	public function test_facts_are_the_shown_fields_with_units_labels_and_the_fact_taxonomies(): void {
		$facts = self::facts( ProductPayload::build( 812 )['payload'] );

		$this->assertSame(
			array(
				'Stock #'             => 'B-1042',
				'Year'                => '2021',
				'Model'               => '22 SSBXP',
				'Length'              => '22 ft',
				'Beam'                => '8 ft 6 in',
				'Tubes'               => 'Tritoon',
				'Layout'              => 'Rear lounge',
				'Engine make / model' => 'Yamaha F150',
				'Horsepower'          => '150 HP',
				'Engine hours'        => '85 hrs',
				'Max persons'         => '12',
				'Trailer included'    => 'Yes',
				'Trailer details'     => 'Shoreland\'r tandem',
				'Fuel capacity'       => '32 gal',
				'Color'               => 'Champagne',
				'Make'                => 'Bennington',
				'Condition'           => 'Used',
				'Unit type'           => 'Pontoon',
			),
			$facts
		);
	}

	public function test_fields_hidden_for_the_current_spec_set_are_never_sent(): void {
		// Hull (Boat only), Heater and Size (SnoBear only) still hold values from before.
		$facts = self::facts( ProductPayload::build( 812 )['payload'] );

		$this->assertArrayNotHasKey( 'Hull', $facts );
		$this->assertArrayNotHasKey( 'Heater', $facts );
		$this->assertArrayNotHasKey( 'Size / model', $facts );

		// Switched to a SnoBear: the boat specs go, the SnoBear ones come.
		$this->unit->values['spec_set'] = 'snowbear';
		$this->unit->values['sb_size']  = '10x16';
		$facts                          = self::facts( ProductPayload::build( 812 )['payload'] );

		$this->assertArrayNotHasKey( 'Length', $facts );
		$this->assertArrayNotHasKey( 'Engine hours', $facts );
		$this->assertSame( '10x16', $facts['Size / model'] );
		$this->assertSame( 'Yes', $facts['Heater'] );
	}

	public function test_a_field_whose_controlling_field_is_hidden_is_hidden_too(): void {
		// Golf carts have no trailer box: its stale "Yes" must not show the trailer details.
		$this->unit->values['spec_set'] = 'golf_cart';
		$facts                          = self::facts( ProductPayload::build( 812 )['payload'] );

		$this->assertArrayNotHasKey( 'Trailer included', $facts );
		$this->assertArrayNotHasKey( 'Trailer details', $facts );
	}

	public function test_photos_links_prices_and_excluded_fields_are_not_facts(): void {
		$labels = array_keys( self::facts( ProductPayload::build( 812 )['payload'] ) );

		foreach ( array( 'Price', 'Sale price', 'Call for price', 'Feature on homepage', 'Photo 1', 'Walkaround video URL', 'Spec set', 'Highlights', 'Additional specs' ) as $label ) {
			$this->assertNotContains( $label, $labels );
		}
	}

	public function test_call_for_price_sends_no_price_at_all(): void {
		$this->unit->values['call_for_price'] = '1';

		$payload = ProductPayload::build( 812 )['payload'];

		$this->assertTrue( $payload['call_for_price'] );
		$this->assertNull( $payload['price'] );
		$this->assertNull( $payload['sale_price'] );
	}

	public function test_no_price_is_null(): void {
		$this->unit->values['price']      = '';
		$this->unit->values['sale_price'] = '';

		$payload = ProductPayload::build( 812 )['payload'];

		$this->assertNull( $payload['price'] );
		$this->assertNull( $payload['sale_price'] );
	}

	public function test_availability_comes_from_the_ticked_status_terms(): void {
		$this->unit->terms['unit_status'] = array(
			array(
				'slug' => 'sale-pending',
				'name' => 'Sale Pending',
			),
		);
		$payload                          = ProductPayload::build( 812 )['payload'];

		$this->assertFalse( $payload['available'] );
		$this->assertSame( 'Sale Pending', $payload['status_label'] );

		// Nothing ticked: nothing counts as available.
		$this->options[ ProductSettings::MAPPING ] = array( 'available_terms' => array() );
		$this->unit->terms['unit_status']          = array(
			array(
				'slug' => 'available',
				'name' => 'Available',
			),
		);
		$this->assertFalse( ProductPayload::build( 812 )['payload']['available'] );
	}

	public function test_without_a_featured_image_the_photo_field_is_used_and_with_neither_it_isnt_sent(): void {
		$this->unit->thumbnail = 0;
		$this->assertSame( 'https://blakesmarine.example/wp-content/uploads/photo-77.jpg', ProductPayload::build( 812 )['payload']['image_url'] );

		$this->unit->values['photo_1'] = '';
		$built                         = ProductPayload::build( 812 );
		$this->assertNull( $built['payload'] );
		$this->assertSame( 'No photo: set a Featured Image.', $built['problem'] );
	}

	public function test_titles_and_values_are_plain_text_within_the_api_limits(): void {
		$this->unit->title          = '2021 <b>Bennington</b> &amp; Trailer';
		$this->unit->values['beam'] = str_repeat( 'x', 400 );

		$payload = ProductPayload::build( 812 )['payload'];

		$this->assertSame( '2021 Bennington & Trailer', $payload['title'] );
		$this->assertSame( 300, mb_strlen( self::facts( $payload )['Beam'] ) );
	}

	public function test_visible_handles_not_equal_and_empty_rules(): void {
		$by_key = array(
			'field_a' => array(
				'key'   => 'field_a',
				'value' => '',
			),
		);
		$field  = static fn ( string $operator, string $value = '' ): array => array(
			'conditional_logic' => array(
				array(
					array(
						'field'    => 'field_a',
						'operator' => $operator,
						'value'    => $value,
					),
				),
			),
		);

		$this->assertTrue( ProductPayload::visible( $field( '==empty' ), $by_key ) );
		$this->assertFalse( ProductPayload::visible( $field( '!=empty' ), $by_key ) );
		$this->assertTrue( ProductPayload::visible( $field( '!=', 'boat' ), $by_key ) );
		$this->assertFalse( ProductPayload::visible( $field( '==', 'boat' ), $by_key ) );
	}
}
