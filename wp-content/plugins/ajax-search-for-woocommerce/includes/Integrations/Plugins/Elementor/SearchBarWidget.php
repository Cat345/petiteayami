<?php

namespace DgoraWcas\Integrations\Plugins\Elementor;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Elementor wrapper for the classic "FiboSearch bar" WordPress widget
 * (DGWT_WCAS_Search_Widget).
 *
 * Elementor adds every registered WordPress widget to the editor's widget search
 * (\Elementor\Widget_WordPress::hide_on_search() returns false), so the classic
 * "FiboSearch bar" shows up next to our native "FiboSearch" widget and users don't
 * know which one to pick. Blacklisting it via `elementor/widgets/black_list` is not
 * an option - that unregisters the widget type, so any page or sidebar that already
 * uses it would stop rendering. Instead we re-register it with hide_on_search()
 * forced to true: it stays registered and renderable, but disappears from the search.
 */
class SearchBarWidget extends \Elementor\Widget_WordPress {
	public function hide_on_search() {
		return true;
	}
}
