<?php
/**
 * Runs an Elementor Pro form's actions for a form test.
 *
 * @package FoundFirst\GrowthHub
 */

namespace FoundFirst\GrowthHub\FormTest;

use ElementorPro\Modules\Forms\Classes\Ajax_Handler;
use ElementorPro\Modules\Forms\Classes\Form_Record;
use ElementorPro\Modules\Forms\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a form the way Elementor Pro's own handler does (Ajax_Handler::ajax_send_form, checked
 * against 3.23.3 and 3.33.1), except for validation (where CAPTCHAs, the honeypot and Akismet
 * hook in), field processing (file uploads), the actions_before filter, the new_record action,
 * the activity log and CF7DB. Only the actions ActionList allows run, and every email sent
 * meanwhile is marked as a test. See API.md, "What the plugin runs".
 *
 * Never throws: anything unexpected becomes a runner_error.
 */
final class FormTestRunner {

	/**
	 * Run the claimed form test.
	 *
	 * @param array<string, mixed> $claim Growth Hub's claim answer (ref, form_id, page_url, values, subject_prefix, notice).
	 * @return array{ran: list<string>, skipped: list<string>, errors: list<array{action: string, message: string}>, runner_error?: string, message?: string}
	 */
	public function run( array $claim ): array {
		$result = array(
			'ran'     => array(),
			'skipped' => array(),
			'errors'  => array(),
		);

		if ( ! class_exists( Module::class ) || ! class_exists( Ajax_Handler::class ) || ! class_exists( Form_Record::class ) || ! class_exists( '\Elementor\Plugin' ) ) {
			return $result + array( 'runner_error' => 'elementor_pro_missing' );
		}

		$old_post  = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- restored below, never read.
		$elementor = \Elementor\Plugin::$instance;
		$marker    = new MailMarker( (string) ( $claim['subject_prefix'] ?? '' ), (string) ( $claim['notice'] ?? '' ) );
		$switched  = false;

		try {
			$page_url = (string) ( $claim['page_url'] ?? '' );
			$form_id  = (string) ( $claim['form_id'] ?? '' );
			$found    = $this->find( $form_id, $page_url );

			if ( null === $found ) {
				return $result + array( 'runner_error' => 'form_not_found' );
			}

			[ $post_id, $form, $template_id ] = $found;

			$queried_id = $page_url ? url_to_postid( $page_url ) : 0;
			$queried_id = $queried_id > 0 ? $queried_id : $post_id;

			$elementor->db->switch_to_post( $queried_id );
			$switched = true;

			// Restore the widget's defaults, as Elementor does.
			$widget = $elementor->elements_manager->create_element_instance( $form );
			if ( ! $widget ) {
				return $result + array( 'runner_error' => 'form_not_found' );
			}

			$form['settings']                 = $widget->get_settings_for_display();
			$form['settings']['id']           = $form_id;
			$form['settings']['form_post_id'] = $template_id ? $template_id : $post_id;
			$form['settings']['edit_post_id'] = $post_id;

			if ( empty( $form['settings']['form_fields'] ) ) {
				return $result + array( 'runner_error' => 'form_not_found' );
			}

			$values = is_array( $claim['values'] ?? null ) ? array_map( 'strval', $claim['values'] ) : array();
			$entry  = FormEntry::build( $form['settings'], $values, gmdate( 'Y-m-d' ) );

			// The form record (page address and title) and Send to Growth Hub (page_url) read these.
			$_POST = array(
				'post_id'       => (string) $post_id,
				'form_id'       => $form_id,
				'queried_id'    => (string) $queried_id,
				'referrer'      => '' !== $page_url ? $page_url : (string) get_permalink( $queried_id ),
				'referer_title' => (string) get_the_title( $queried_id ),
				'form_fields'   => $entry,
			);

			$record  = new Form_Record( $entry, $form );
			$handler = new StandInHandler( $form );
			$actions = Module::instance()->actions_registrar->get();
			$names   = array();

			foreach ( $actions as $action ) {
				$names[] = (string) $action->get_name();
			}

			$split             = ActionList::split( $names, $form['settings']['submit_actions'] ?? array() );
			$result['skipped'] = $split['skip'];

			add_filter( 'wp_mail', array( $marker, 'filter' ), PHP_INT_MAX );

			foreach ( $actions as $action ) {
				$name = (string) $action->get_name();
				if ( ! in_array( $name, $split['run'], true ) ) {
					continue;
				}

				$result['ran'][] = $name;
				$before          = $handler->error_messages();
				$exception       = null;

				try {
					$action->run( $record, $handler );

					// Like Elementor: an action that added an error message without throwing failed too.
					$added = array_diff( $handler->error_messages(), $before );
					if ( array() !== $added ) {
						throw new \Exception( implode( ', ', $added ) );
					}
				} catch ( \Throwable $e ) {
					$exception          = $e instanceof \Exception ? $e : new \Exception( $e->getMessage() );
					$result['errors'][] = array(
						'action'  => $name,
						'message' => self::limit( wp_strip_all_tags( $e->getMessage() ), 300 ),
					);
				}

				// Elementor's own hook, fired after each action as in its handler (Collect Submissions records the outcome).
				do_action( 'elementor_pro/forms/actions/after_run', $action, $exception ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores
			}
		} catch ( \Throwable $e ) {
			return $result + array(
				'runner_error' => 'exception',
				'message'      => self::limit( $e->getMessage(), 300 ),
			);
		} finally {
			remove_filter( 'wp_mail', array( $marker, 'filter' ), PHP_INT_MAX );
			$_POST = $old_post;

			if ( $switched ) {
				$elementor->db->restore_current_post();
			}
		}

		return $result;
	}

	/**
	 * Find the form: the published post whose Elementor data has it (the page at page_url first),
	 * and, for a global widget, its template. As in Elementor's handler.
	 *
	 * @param string $form_id  The form widget's element ID.
	 * @param string $page_url The page it's on.
	 * @return array{0: int, 1: array<string, mixed>, 2: int|null}|null Post ID, form element, template ID.
	 */
	private function find( string $form_id, string $page_url ): ?array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,50}$/', $form_id ) ) {
			return null;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one form test a month or quarter.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_key = '_elementor_data' AND m.meta_value LIKE %s AND p.post_status = 'publish'
				ORDER BY p.post_modified DESC LIMIT 20",
				'%' . $wpdb->esc_like( '"id":"' . $form_id . '"' ) . '%'
			)
		);

		$ids  = array_map( 'intval', (array) $ids );
		$page = '' !== $page_url ? url_to_postid( $page_url ) : 0;
		if ( in_array( $page, $ids, true ) ) {
			$ids = array_values( array_unique( array_merge( array( $page ), $ids ) ) );
		}

		$documents = \Elementor\Plugin::$instance->documents;

		foreach ( $ids as $post_id ) {
			$document = $documents->get( $post_id );
			$form     = $document ? Module::find_element_recursive( $document->get_elements_data(), $form_id ) : false;
			$template = null;

			if ( ! is_array( $form ) ) {
				continue;
			}

			if ( ! empty( $form['templateID'] ) ) {
				$global = $documents->get( (int) $form['templateID'] );
				$data   = $global ? $global->get_elements_data() : array();
				if ( ! is_array( $data[0] ?? null ) ) {
					continue;
				}

				$template = (int) $global->get_id();
				$form     = $data[0];
			}

			if ( 'form' === ( $form['widgetType'] ?? '' ) ) {
				return array( $post_id, $form, $template );
			}
		}

		return null;
	}

	/**
	 * Trim to a length.
	 *
	 * @param string $value Value.
	 * @param int    $max   Maximum length.
	 */
	private static function limit( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}
}
