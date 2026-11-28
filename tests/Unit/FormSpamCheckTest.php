<?php
/**
 * Settings\FormSpamCheck tests.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Tests\Unit;

use FoundFirst\GrowthHub\Settings\FormSpamCheck;
use FoundFirst\GrowthHub\Tests\TestCase;

final class FormSpamCheckTest extends TestCase {

	/**
	 * Elementor data for a page: a section > column > the given widgets.
	 *
	 * @param array<int, array> $widgets Widgets.
	 */
	private function page( array $widgets ): string {
		return (string) json_encode(
			array(
				array(
					'id'       => 'sec1',
					'elType'   => 'section',
					'elements' => array(
						array(
							'id'       => 'col1',
							'elType'   => 'column',
							'elements' => $widgets,
						),
					),
				),
			)
		);
	}

	/**
	 * An Elementor Pro form widget.
	 *
	 * @param string       $name    Form name.
	 * @param list<string> $actions Submit actions.
	 * @param list<string> $types   Field types.
	 */
	private function form( string $name, array $actions, array $types ): array {
		return array(
			'id'         => 'f' . md5( $name ),
			'elType'     => 'widget',
			'widgetType' => 'form',
			'settings'   => array(
				'form_name'      => $name,
				'submit_actions' => $actions,
				'form_fields'    => array_map( fn ( string $type ): array => array( 'field_type' => $type ), $types ),
			),
		);
	}

	public function test_lists_connected_forms_without_honeypot_recaptcha_or_turnstile(): void {
		$data = $this->page(
			array(
				$this->form( 'Quote request', array( 'email', 'growthhub' ), array( 'text', 'tel', 'email' ) ),
				$this->form( 'Contact', array( 'growthhub' ), array( 'text', 'honeypot' ) ),
				$this->form( 'Booking', array( 'growthhub' ), array( 'text', 'recaptcha_v3' ) ),
				$this->form( 'Newsletter', array( 'growthhub' ), array( 'email', 'cf_turnstile' ) ),
				$this->form( 'Careers', array( 'email' ), array( 'text' ) ),
			)
		);

		$this->assertSame( array( 'Quote request' ), FormSpamCheck::unprotected_forms( $data ) );
	}

	public function test_finds_forms_nested_in_popups_and_names_unnamed_ones(): void {
		$unnamed       = $this->form( '', array( 'growthhub' ), array( 'tel' ) );
		$unnamed['id'] = 'abc123';
		$nested        = array(
			'id'       => 'inner',
			'elType'   => 'container',
			'elements' => array( $unnamed ),
		);

		$this->assertSame( array( 'Form abc123' ), FormSpamCheck::unprotected_forms( $this->page( array( $nested ) ) ) );
	}

	public function test_bad_data_finds_nothing(): void {
		$this->assertSame( array(), FormSpamCheck::unprotected_forms( 'not json' ) );
		$this->assertSame( array(), FormSpamCheck::unprotected_forms( '""' ) );
	}

	public function test_the_list_is_cached_an_hour_and_flushed_on_save(): void {
		$this->transients[ FormSpamCheck::TRANSIENT ] = array(
			array(
				array(
					'post_id' => 12,
					'page'    => 'Contact us',
					'form'    => 'Quote request',
				),
			),
			FormSpamCheck::CACHE_TTL,
		);

		$this->assertSame( 'Quote request', FormSpamCheck::unprotected()[0]['form'] );

		FormSpamCheck::flush();
		$this->assertArrayNotHasKey( FormSpamCheck::TRANSIENT, $this->transients );
	}
}
