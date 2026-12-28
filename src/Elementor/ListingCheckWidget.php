<?php
/**
 * Elementor widget: Growth Hub Listing Check.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\Elementor;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;
use FoundFirst\GrowthHub\ListingCheck\ListingCheckForm;
use FoundFirst\GrowthHub\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The [growthhub_listing_check] Free Google Profile Check, with the same options. Works with free
 * Elementor.
 */
final class ListingCheckWidget extends Widget_Base {

	/** The widget's settings that map to shortcode options. */
	private const OPTIONS = array( 'heading', 'button', 'consent_box', 'consent', 'text_number', 'email' );

	/**
	 * Widget name (stored in page data).
	 */
	public function get_name() {
		return 'growthhub_listing_check';
	}

	/**
	 * Widget title.
	 */
	public function get_title() {
		return __( 'Growth Hub Listing Check', 'foundfirst-growth-hub' );
	}

	/**
	 * Widget icon.
	 */
	public function get_icon() {
		return 'eicon-search';
	}

	/**
	 * Widget categories.
	 */
	public function get_categories() {
		return array( 'general' );
	}

	/**
	 * Search keywords.
	 */
	public function get_keywords() {
		return array( 'google', 'profile', 'listing', 'check', 'score', 'growth hub', 'foundfirst' );
	}

	/**
	 * Styles to load.
	 */
	public function get_style_depends() {
		return array( ListingCheckForm::STYLE );
	}

	/**
	 * Scripts to load.
	 */
	public function get_script_depends() {
		return array( ListingCheckForm::TURNSTILE, ListingCheckForm::SCRIPT );
	}

	/**
	 * The admin-only note depends on who's looking, so keep it out of Elementor's element cache.
	 */
	protected function is_dynamic_content(): bool {
		return true;
	}

	/**
	 * Controls.
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'ffgh_listing_check',
			array( 'label' => __( 'Google Profile Check', 'foundfirst-growth-hub' ) )
		);

		$this->add_control(
			'heading',
			array(
				'label'   => __( 'Heading', 'foundfirst-growth-hub' ),
				'type'    => Controls_Manager::TEXT,
				'default' => __( 'Free Google Profile Check', 'foundfirst-growth-hub' ),
			)
		);

		$this->add_control(
			'button',
			array(
				'label'   => __( 'Button text', 'foundfirst-growth-hub' ),
				'type'    => Controls_Manager::TEXT,
				'default' => __( 'Check my Google Profile', 'foundfirst-growth-hub' ),
			)
		);

		$this->add_control(
			'consent_box',
			array(
				'label'        => __( 'Show text consent box', 'foundfirst-growth-hub' ),
				'type'         => Controls_Manager::SWITCHER,
				'label_on'     => __( 'Show', 'foundfirst-growth-hub' ),
				'label_off'    => __( 'Hide', 'foundfirst-growth-hub' ),
				'return_value' => 'yes',
				'default'      => '',
				'description'  => __( 'Off: the report form has no SMS box and the lead has no text consent. Turn it on only when the business\'s approved texting campaign covers this form (approved campaigns can\'t be edited).', 'foundfirst-growth-hub' ),
			)
		);

		$this->add_control(
			'consent',
			array(
				'label'       => __( 'SMS box wording', 'foundfirst-growth-hub' ),
				'type'        => Controls_Manager::TEXTAREA,
				'placeholder' => ListingCheckForm::default_consent(),
				'description' => __( 'Empty: the wording shown here. It must match the business\'s texting campaign.', 'foundfirst-growth-hub' ),
				'condition'   => array( 'consent_box' => 'yes' ),
			)
		);

		$this->add_control(
			'text_number',
			array(
				'label'       => __( '"Text us" number', 'foundfirst-growth-hub' ),
				'type'        => Controls_Manager::TEXT,
				'placeholder' => '701-599-0187',
				'description' => __( 'Empty: the number set for this business in Growth Hub.', 'foundfirst-growth-hub' ),
			)
		);

		$this->add_control(
			'email',
			array(
				'label'       => __( '"Email us" address', 'foundfirst-growth-hub' ),
				'type'        => Controls_Manager::TEXT,
				'placeholder' => 'info@example.com',
				'description' => __( 'Empty: the address set for this business in Growth Hub.', 'foundfirst-growth-hub' ),
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Front-end and editor output.
	 */
	protected function render() {
		echo Plugin::listing_check_form()->shortcode( self::options( $this->get_settings_for_display() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in ListingCheckForm::render().
	}

	/**
	 * Widget settings as shortcode options (empty ones left out, so the defaults apply).
	 *
	 * @param mixed $settings Widget settings.
	 */
	public static function options( $settings ): array {
		$settings = is_array( $settings ) ? $settings : array();
		$options  = array();

		foreach ( self::OPTIONS as $key ) {
			if ( isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) && '' !== trim( (string) $settings[ $key ] ) ) {
				$options[ $key ] = (string) $settings[ $key ];
			}
		}

		return $options;
	}
}
