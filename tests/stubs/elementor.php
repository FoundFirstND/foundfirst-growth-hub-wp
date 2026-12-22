<?php
/**
 * Just enough of Elementor / Elementor Pro for the form action and widgets to load in tests.
 *
 * @package FoundFirst\GrowthHub
 */

// phpcs:disable

namespace Elementor {
	abstract class Widget_Base {
		public function get_settings_for_display() {
			return array();
		}

		public function get_data( $item = null ) {
			return null === $item ? array() : null;
		}
	}

	class Controls_Manager {
		const TEXT     = 'text';
		const TEXTAREA = 'textarea';
		const SWITCHER = 'switcher';
		const RAW_HTML = 'raw_html';
		const SELECT   = 'select';
		const NUMBER   = 'number';
	}
}

namespace ElementorPro\Modules\Forms\Classes {
	abstract class Action_Base {
		abstract public function get_name();
		abstract public function get_label();
		abstract public function run( $record, $ajax_handler );
		abstract public function register_settings_section( $widget );
		abstract public function on_export( $element );
	}
}
