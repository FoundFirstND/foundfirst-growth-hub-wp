<?php
/**
 * Reporting\FormReport tests.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Tests\Unit;

use Brain\Monkey\Functions;
use FoundFirst\GrowthHub\Reporting\FormReport;
use FoundFirst\GrowthHub\Tests\TestCase;

final class FormReportTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'get_permalink' )->alias( fn ( $id ) => 'https://example.test/?page_id=' . $id );
		$template_types = array(
			40 => 'popup',
			41 => 'loop-item',
		);

		Functions\when( 'get_post_meta' )->alias( fn ( $id, $key ) => '_elementor_template_type' === $key ? $template_types[ $id ] ?? '' : '' );
	}

	/**
	 * A database row: a post and its Elementor data (a container holding the widgets).
	 *
	 * @param int         $id      Post ID.
	 * @param string      $title   Post title.
	 * @param string      $type    Post type.
	 * @param list<array> $widgets Widgets.
	 */
	private function row( int $id, string $title, string $type, array $widgets ): object {
		return (object) array(
			'ID'         => $id,
			'post_title' => $title,
			'post_type'  => $type,
			'meta_value' => json_encode(
				array(
					array(
						'id'       => 'box1',
						'elType'   => 'container',
						'elements' => $widgets,
					),
				)
			),
		);
	}

	/**
	 * An Elementor Pro form widget.
	 *
	 * @param string               $id       Element ID.
	 * @param string               $name     Form name.
	 * @param list<string>         $actions  Submit actions.
	 * @param list<string>         $types    Field types.
	 * @param array<string, mixed> $settings Other settings.
	 */
	private function form( string $id, string $name, array $actions, array $types, array $settings = array() ): array {
		return array(
			'id'         => $id,
			'elType'     => 'widget',
			'widgetType' => 'form',
			'settings'   => array(
				'form_name'      => $name,
				'submit_actions' => $actions,
				'form_fields'    => array_map( fn ( string $type ): array => array( 'field_type' => $type ), $types ),
				...$settings,
			),
		);
	}

	public function test_lists_every_form_with_its_page_connection_and_spam_protection(): void {
		$heading = array(
			'id'         => 'h1',
			'elType'     => 'widget',
			'widgetType' => 'heading',
		);

		$forms = FormReport::from_rows(
			array(
				$this->row( 12, 'Contact', 'page', array( $heading, $this->form( 'abc123', 'Contact', array( 'email', 'growthhub' ), array( 'text', 'honeypot', 'cf_turnstile' ), array( 'akismet_enabled' => 'yes' ) ) ) ),
				$this->row( 40, 'Get a quote', 'elementor_library', array( $this->form( 'def456', '', array( 'email' ), array( 'text', 'recaptcha_v3' ) ) ) ),
				$this->row( 41, 'Listing card', 'elementor_library', array( $this->form( 'ghi789', 'Ask', array(), array( 'text', 'hcaptcha_field' ) ) ) ),
				$this->row( 13, 'About', 'page', array( $heading ) ),
			)
		);

		$this->assertSame(
			array(
				array(
					'page_url'            => 'https://example.test/?page_id=12',
					'location'            => 'Contact',
					'form_id'             => 'abc123',
					'form_name'           => 'Contact',
					'sends_to_growth_hub' => true,
					'spam_protection'     => array( 'honeypot', 'turnstile', 'akismet' ),
				),
				array(
					'page_url'            => null,
					'location'            => 'Popup: Get a quote',
					'form_id'             => 'def456',
					'form_name'           => null,
					'sends_to_growth_hub' => false,
					'spam_protection'     => array( 'recaptcha_v3' ),
				),
				array(
					'page_url'            => null,
					'location'            => 'Template: Listing card',
					'form_id'             => 'ghi789',
					'form_name'           => 'Ask',
					'sends_to_growth_hub' => false,
					'spam_protection'     => array( 'hcaptcha' ),
				),
			),
			$forms
		);
	}

	public function test_stops_at_the_api_limit_and_skips_bad_data(): void {
		$widgets = array_map( fn ( int $i ): array => $this->form( "f{$i}", "Form {$i}", array(), array( 'text' ) ), range( 1, 60 ) );
		$broken  = (object) array(
			'ID'         => 9,
			'post_title' => 'Broken',
			'post_type'  => 'page',
			'meta_value' => 'not json',
		);

		$forms = FormReport::from_rows( array( $broken, $this->row( 1, 'A', 'page', $widgets ), $this->row( 2, 'B', 'page', $widgets ) ) );

		$this->assertCount( FormReport::MAX_FORMS, $forms );
		$this->assertSame( 'f40', $forms[99]['form_id'] );
	}

	public function test_without_elementor_pro_there_is_no_form_list(): void {
		$this->assertNull( FormReport::collect() );
	}
}
