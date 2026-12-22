<?php
/**
 * Elementor's AJAX form handler, for a form test.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\FormTest;

use ElementorPro\Modules\Forms\Classes\Ajax_Handler;

defined( 'ABSPATH' ) || exit;

/**
 * Stands in for Elementor Pro's Ajax_Handler while a form test runs the form's actions. Actions
 * add their messages and response data to it as usual (Collect Submissions also reads the form
 * from it), but it never hooks the AJAX action and never sends a JSON answer.
 *
 * Only loaded by FormTestRunner after it checks that Elementor Pro's classes exist.
 */
final class StandInHandler extends Ajax_Handler {

	/**
	 * The form being tested (its element data, with the settings Elementor would use).
	 *
	 * @var array<string, mixed>
	 */
	private array $form;

	/**
	 * Constructor. Doesn't call Elementor's, which hooks the AJAX submission.
	 *
	 * @param array<string, mixed> $form The form element.
	 */
	public function __construct( array $form ) { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod
		$this->form = $form;
	}

	/**
	 * The form being tested.
	 *
	 * @return array<string, mixed>
	 */
	public function get_current_form() {
		return $this->form;
	}

	/**
	 * Never answer the request: the form test endpoint answers Growth Hub itself.
	 */
	public function send() {
	}

	/**
	 * Every error message the actions have added so far (visitor and admin ones).
	 *
	 * @return list<string>
	 */
	public function error_messages(): array {
		return array_values( array_map( 'strval', array_merge( (array) $this->messages['error'], (array) $this->messages['admin_error'] ) ) );
	}
}
