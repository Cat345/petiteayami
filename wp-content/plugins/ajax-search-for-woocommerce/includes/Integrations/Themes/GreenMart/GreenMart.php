<?php

namespace DgoraWcas\Integrations\Themes\GreenMart;

use DgoraWcas\Abstracts\ThemeIntegration;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GreenMart extends ThemeIntegration {
	public function init() {
		// In the FiboSearch details panel, render WooCommerce's default quantity
		// field instead of GreenMart's custom +/- stepper. The theme's stepper is
		// much wider than a plain input and overflows the narrow panel's add-to-cart
		// row (clipping the "-" button). The default field is what the panel is
		// designed around; GreenMart's stepper stays on regular product pages.
		add_action( 'dgwt/wcas/details_panel/product/add_to_cart_before', [ $this, 'forceDefaultQuantityInput' ] );
		add_action( 'dgwt/wcas/details_panel/product_variation/add_to_cart_before', [ $this, 'forceDefaultQuantityInput' ] );
		add_action( 'dgwt/wcas/details_panel/product/add_to_cart_after', [ $this, 'restoreQuantityInput' ] );
		add_action( 'dgwt/wcas/details_panel/product_variation/add_to_cart_after', [ $this, 'restoreQuantityInput' ] );
	}

	/**
	 * Swap GreenMart's quantity-input override for WooCommerce's default one while
	 * the details panel's add-to-cart block is being rendered.
	 *
	 * @return void
	 */
	public function forceDefaultQuantityInput() {
		add_filter( 'woocommerce_locate_template', [ $this, 'locateDefaultQuantityTemplate' ], 99, 2 );
	}

	/**
	 * Remove the override once the add-to-cart block is rendered, so it only ever
	 * affects the panel's quantity field and nothing else in the request.
	 *
	 * @return void
	 */
	public function restoreQuantityInput() {
		remove_filter( 'woocommerce_locate_template', [ $this, 'locateDefaultQuantityTemplate' ], 99 );
	}

	/**
	 * @param string $template
	 * @param string $template_name
	 *
	 * @return string
	 */
	public function locateDefaultQuantityTemplate( $template, $template_name ) {
		if ( 'global/quantity-input.php' === $template_name && function_exists( 'WC' ) ) {
			$default = WC()->plugin_path() . '/templates/' . $template_name;
			if ( file_exists( $default ) ) {
				return $default;
			}
		}

		return $template;
	}

	public function extraFunctions() {
		// Disable the theme's own autocomplete (AJAX live search) so it does not
		// run alongside FiboSearch and produce a second suggestions dropdown.
		add_action( 'wp_enqueue_scripts', [ $this, 'disableNativeLiveSearch' ], 100 );
	}

	/**
	 * Dequeue the GreenMart live-search script.
	 *
	 * GreenMart binds its autocomplete to the "input[name=s]" field (directly and via
	 * delegated events on document.body). FiboSearch uses the same input name, so the
	 * theme script would also hook onto our field. Removing the init script stops the
	 * theme's dropdown entirely and leaves FiboSearch as the only live search.
	 *
	 * @return void
	 */
	public function disableNativeLiveSearch() {
		wp_dequeue_script( 'greenmart-autocomplete-js' );
	}
}
