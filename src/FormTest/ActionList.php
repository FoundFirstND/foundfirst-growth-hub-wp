<?php
/**
 * Which form actions a form test runs.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\FormTest;

defined( 'ABSPATH' ) || exit;

/**
 * Splits a form's Actions After Submit into the ones a form test runs and the ones it skips
 * (API.md, "What the plugin runs"). Only actions known to be safe run: email, chat and webhook
 * notifications, Collect Submissions and Send to Growth Hub. Marketing lists (they'd get a fake
 * contact), browser-only actions and anything unknown are skipped. Pure: no WordPress calls.
 */
final class ActionList {

	/** Actions a form test runs. */
	public const RUN = array( 'email', 'email2', 'webhook', 'slack', 'discord', 'save-to-database', 'growthhub' );

	/**
	 * Split the form's actions, in the order Elementor would run them (the registrar's order).
	 *
	 * @param list<string> $registered    Registered action names, in the registrar's order.
	 * @param mixed        $submit_actions The form's `submit_actions` setting.
	 * @return array{run: list<string>, skip: list<string>}
	 */
	public static function split( array $registered, $submit_actions ): array {
		$chosen = array_values( array_unique( array_filter( array_map( 'strval', is_array( $submit_actions ) ? $submit_actions : array() ) ) ) );
		$run    = array();

		foreach ( $registered as $name ) {
			if ( in_array( $name, $chosen, true ) && in_array( $name, self::RUN, true ) ) {
				$run[] = $name;
			}
		}

		return array(
			'run'  => $run,
			'skip' => array_values( array_diff( $chosen, $run ) ),
		);
	}
}
