<?php
/** Adapter — Country Based Restrictions for WooCommerce (Zorem) compatibility. */

namespace WFFN\Bundles\Includes\Compat\Country_Restrictions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WFFN\Bundles\Includes\Compat\Integration;

/**
 * Tells the bundle gate which products Country Based Restrictions withholds from the visitor.
 *
 * Depending on its "Product visibility" setting, the plugin either makes a
 * restricted product unpurchasable, which the gate already sees, or only hides it
 * from the catalog and leaves it purchasable. Its own `is_restricted()` answers in
 * every mode, for the country it resolves for this visitor.
 */
class Adapter implements Integration {

	/**
	 * Is the plugin loaded?
	 *
	 * Its restriction class is built on `plugins_loaded`, after adapters start, so
	 * the main class decides and the restriction class is looked up when asked.
	 *
	 * @return bool
	 */
	public function is_enable() {
		return class_exists( '\ZH_Product_Country_Restrictions' );
	}

	/**
	 * Register the adapter's hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'wffn_bundles_item_restricted', array( $this, 'restricted' ), 10, 2 );
	}

	/**
	 * Add the plugin's own verdict to the bundle gate's.
	 *
	 * @param bool        $restricted Whether the product is withheld so far.
	 * @param \WC_Product $product    Product being tested.
	 * @return bool
	 */
	public function restricted( $restricted, $product ) {
		if ( $restricted || ! $product instanceof \WC_Product || ! class_exists( '\CBR_Product_Restriction' ) || ! method_exists( '\CBR_Product_Restriction', 'get_instance' ) ) {
			return (bool) $restricted;
		}
		try {
			$rules = \CBR_Product_Restriction::get_instance();
			if ( is_object( $rules ) && method_exists( $rules, 'is_restricted' ) && $rules->is_restricted( $product ) ) {
				return true;
			}
		} catch ( \Throwable $e ) {
			return false;
		}
		// The plugin's own extension point, read where its purchasable check reads it.
		return (bool) apply_filters( 'cbr_is_restricted', false, $product );
	}
}
