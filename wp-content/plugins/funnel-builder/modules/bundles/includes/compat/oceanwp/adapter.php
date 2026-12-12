<?php
/** Adapter — OceanWP theme compatibility. */
namespace WFFN\Bundles\Includes\Compat\Oceanwp;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WFFN\Bundles\Includes\Compat\Integration;

/**
 * Lets OceanWP's "Borders color" setting recolour the rule the theme sheet draws above a bundle.
 *
 * assets/skins/compatibility/themes/oceanwp.css moves the rule OceanWP draws at the top of
 * `form.cart` onto a widget placed ahead of the form. OceanWP prints the merchant's border
 * colour for a list of selectors it builds through `ocean_border_color_elements`, `form.cart`
 * among them; adding the widget to that list keeps the two rules the same colour.
 */
class Adapter implements Integration {

	/**
	 * Printed by OceanWP inside one comma-joined rule, so it stays a plain selector: one that
	 * a browser cannot parse would drop the theme's whole rule with it.
	 */
	const SELECTOR = '.woocommerce div.product .wffn-bundles';

	/**
	 * Is OceanWP, or a child of it, the active theme?
	 *
	 * @return bool
	 */
	public function is_enable() {
		return 'oceanwp' === get_template();
	}

	/**
	 * Register the adapter's hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'ocean_border_color_elements', array( $this, 'border_color_elements' ) );
	}

	/**
	 * Add the widget to the selectors OceanWP gives the merchant's border colour.
	 *
	 * @param mixed $elements Selectors from OceanWP and the filters before this one.
	 * @return mixed
	 */
	public function border_color_elements( $elements ) {
		if ( ! is_array( $elements ) ) {
			return $elements;
		}
		$elements[] = self::SELECTOR;

		return $elements;
	}
}
