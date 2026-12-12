<?php
/** Adapter — Price Based on Country "Caching support" mode. */

namespace WFFN\Bundles\Includes\Compat\Price_Based_Country;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WFFN\Bundles\Includes\Compat\Integration;
use WFFN\Bundles\Includes\Frontend\Product_Display;
use WFFN\Bundles\Includes\Storage\Bundle_Repository;
use WFFN\Bundles\Includes\Storage\Bundle_Store;

/**
 * Re-renders the product page's bundle widgets for each visitor's pricing zone.
 *
 * With "Caching support" on, PBoC serves one cached page to every visitor and
 * then replaces, by AJAX, only the product prices it wrapped and the "refresh
 * areas" a page declares (`.wc-price-based-country-refresh-area`, answered on
 * `wc_price_based_country_ajax_geolocation_{area}_content`). The bundle widget
 * prints its prices itself, so it is declared as such an area. Prices are handled
 * by the currency adapter (Compat\Currency\Pboc); this class only refreshes markup.
 */
class Adapter implements Integration {

	/** The refresh-area type, PBoC's `data-area`. */
	const AREA = 'wffn_bundle';

	/** Script handle. */
	const HANDLE = 'wffn-bundles-price-based-country';

	/**
	 * Is PBoC's caching mode on?
	 *
	 * @return bool
	 */
	public function is_enable() {
		return function_exists( 'wcpbc_the_zone' ) && 'yes' === get_option( 'wc_price_based_country_caching_support', 'no' );
	}

	/**
	 * Register the adapter's hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'wffn_bundles_product_page_widget', array( $this, 'wrap' ), 10, 3 );
		add_filter( 'wc_price_based_country_ajax_geolocation_' . self::AREA . '_content', array( $this, 'area_content' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Declare a page widget as a refresh area.
	 *
	 * A product with a placed bundle gets the area even when nothing renders for
	 * the visitor who warmed the cache, so a visitor the bundle is for still gets it.
	 *
	 * @param string      $html    Widget markup.
	 * @param \WC_Product $product Product the page shows.
	 * @param string      $slot    Bundle_Store::SLOT_BUNDLE or Bundle_Store::SLOT_FBT.
	 * @return string
	 */
	public function wrap( $html, $product, $slot ) {
		if ( ! $product instanceof \WC_Product ) {
			return $html;
		}
		if ( '' === (string) $html && empty( Bundle_Repository::candidate_ids_for_product( $product->get_id() ) ) ) {
			return $html;
		}
		$slot = Bundle_Store::SLOT_FBT === $slot ? Bundle_Store::SLOT_FBT : Bundle_Store::SLOT_BUNDLE;
		return sprintf(
			'<div class="wc-price-based-country-refresh-area" data-area="%1$s" data-id="%2$s" data-options="%3$s">%4$s</div>',
			esc_attr( self::AREA ),
			esc_attr( $slot . '-' . $product->get_id() ),
			esc_attr(
				wp_json_encode(
					array(
						'product' => $product->get_id(),
						'slot'    => $slot,
					)
				)
			),
			$html
		);
	}

	/**
	 * The widget as this visitor's zone renders it, for PBoC's AJAX refresh.
	 *
	 * @param string $content Content so far.
	 * @param mixed  $area    The area's options, as the page declared them.
	 * @return string
	 */
	public function area_content( $content, $area ) {
		$area    = is_array( $area ) ? $area : array();
		$product = wc_get_product( absint( $area['product'] ?? 0 ) );
		if ( ! $product instanceof \WC_Product || 'publish' !== $product->get_status() || post_password_required( $product->get_id() ) ) {
			return $content;
		}
		$display = Product_Display::get_instance();
		$html    = Bundle_Store::SLOT_FBT === ( $area['slot'] ?? '' ) ? $display->render_fbt_product( $product ) : $display->render_product( $product );
		// Never empty: PBoC skips an empty answer, which would leave the cached widget in place.
		return '<div class="wc-price-based-country-refresh-area">' . $html . '</div>';
	}

	/**
	 * Load what any bundle placed on the product needs, and the re-init script.
	 *
	 * The cached page is served to visitors the warming visitor's gates did not
	 * render for, so every placed bundle's assets ride on it.
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$product_id = (int) get_queried_object_id();
		$display    = Product_Display::get_instance();
		foreach ( Bundle_Repository::candidate_ids_for_product( $product_id ) as $bundle_id ) {
			$bundle = Bundle_Store::get_config( $bundle_id );
			if ( is_array( $bundle ) && in_array( (int) ( $bundle['discountType'] ?? 0 ), Bundle_Store::accepted_types(), true ) ) {
				$display->enqueue_for_bundle( $bundle );
			}
		}
		$rel  = 'assets/compat/price-based-country.js';
		$path = WFFN_BUNDLES_DIR . '/' . $rel;
		wp_enqueue_script( self::HANDLE, WFFN_BUNDLES_URL . $rel, array(), (string) ( file_exists( $path ) ? filemtime( $path ) : '1' ), true );
	}
}
