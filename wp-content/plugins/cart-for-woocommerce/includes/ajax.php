<?php

namespace FKCart\Includes;

use FKCart\Includes\Traits\Instance;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( '\FKCart\Includes\Ajax' ) ) {
	#[\AllowDynamicProperties]
	class Ajax {

		use Instance;

		/**
		 * Constructor
		 */
		public function __construct() {
			add_filter( 'woocommerce_add_to_cart_fragments', [ $this, 'get_fragments' ], 99 );
			add_filter( 'woocommerce_update_order_review_fragments', [ $this, 'update_cookie' ], 10 );
			add_action( 'wp', [ $this, 'set_fkcart_cookies' ], 20 );
			add_action( 'woocommerce_cart_emptied', [ $this, 'reset_cookie' ], 10 );

			/**
			 * Read-side backstop for stores attacked before the input fix shipped.
			 * Neutralises malicious markup already stored as order item meta when it is rendered
			 * (admin order screen, order emails, order details). Runs on every request, admin included.
			 */
			add_filter( 'woocommerce_order_item_display_meta_value', [ __CLASS__, 'defang_order_item_meta_value' ], 1, 1 );

			$this->handle_public_ajax();
		}

		/**
		 * Attach fragments on add to cart
		 *
		 * @param $fragments
		 *
		 * @return mixed
		 */
		public function get_fragments( $fragments ) {
			$instance                  = \FKCart\Includes\Front::get_instance();
			$fragments['fkcart_qty']   = $instance->get_cart_content_count();
			$fragments['fkcart_total'] = urlencode( $instance->get_subtotal() );

			$this->set_cookie();

			$fragments['.fkcart-modal-container'] = fkcart_get_active_skin_html();
			$fragments['.fkcart-mini-toggler']    = fkcart_mini_cart_html();

			return $fragments;
		}

		public function handle_public_ajax() {
			$endpoints = self::get_available_public_endpoints();
			foreach ( $endpoints as $action => $function ) {
				add_action( 'wc_ajax_' . $action, [ $this, $function ] );
			}
		}

		/**
		 * Get WC public endpoints
		 *
		 * @param $query
		 *
		 * @return array
		 */
		public static function get_public_endpoints( $query = [] ) {
			$public_endpoints = self::get_available_public_endpoints();
			if ( empty( $public_endpoints ) || ! is_array( $public_endpoints ) ) {
				return [];
			}

			$endpoints = [];
			foreach ( $public_endpoints as $key => $function ) {
				$url = \WC_AJAX::get_endpoint( $key );
				$url = is_array( $query ) && count( $query ) > 0 ? add_query_arg( $query, $url ) : $url;

				$endpoints[ $key ] = $url;
			}

			return $endpoints;
		}

		/**
		 * Get wc ajax endpoints names
		 *
		 * @return string[]
		 */
		public static function get_available_public_endpoints() {
			return [
				'fkcart_get_slide_cart'    => 'fragments',
				'fkcart_add_item'          => 'add_cart_item',
				'fkcart_update_item'       => 'update_cart_item',
				'fkcart_remove_item'       => 'remove_cart_item',
				'fkcart_apply_coupon'      => 'apply_coupon',
				'fkcart_remove_coupon'     => 'remove_coupon',
				'fkcart_quick_view'        => 'item_quick_view',
				'fkcart_update_attributes' => 'update_variable_item_attributes',
				'fkcart_add_spl_addon'     => 'special_product_addon',
				'fkcart_remove_spl_addon'  => 'special_product_addon',
			];
		}

		/**
		 * Triggers when item is added to the cart
		 *
		 * @return void
		 * @throws \Exception
		 */
		public function add_cart_item() {
			$product_id   = isset( $_POST['fkcart_product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['fkcart_product_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint, accessible to anonymous users
			$variation_id = isset( $_POST['fkcart_variation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['fkcart_variation_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint
			$quantity     = isset( $_POST['fkcart_quantity'] ) ? sanitize_text_field( wp_unslash( $_POST['fkcart_quantity'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint
			$attributes   = isset( $_POST['attributes'] ) ? wp_unslash( $_POST['attributes'] ) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public WC AJAX endpoint

			$cart_item_key = isset( $_POST['fkcart-cart-key'] ) ? sanitize_text_field( wp_unslash( $_POST['fkcart-cart-key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint

			$fkcart_spl_product_id = isset( $_POST['fkcart_spl_product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['fkcart_spl_product_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint

			if ( ! empty( $cart_item_key ) ) {
				$this->update_variable_item_attributes();

				return;
			}

			$variation_id = ! is_null( $variation_id ) ? $variation_id : 0;

			$fkcart_single_product_add_to_cart = isset( $_POST['fkcart_single_product_add_to_cart'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint

			if ( empty( $product_id ) || empty( $quantity ) || ! is_numeric( $product_id ) || ! is_numeric( $quantity ) ) {
				$this->error_response();
			}

			$product_id = intval( $product_id );
			$quantity   = intval( $quantity );

			if ( is_null( WC()->cart ) ) {
				$this->error_response( __( 'Cart not defined', 'cart-for-woocommerce' ) );
			}

			$product = wc_get_product( $product_id );
			$error   = false;

			/**
			 * Only variable products may carry variation attributes; drop the array for every other
			 * product type so arbitrary client data can never be stored on a simple product's cart
			 * item (and later as order item meta). Mirrors WooCommerce core's add-to-cart handling.
			 */
			$attributes = $this->sanitize_variation_attributes( $attributes, $product );

			$cart_item_data = ! $fkcart_single_product_add_to_cart ? [ '_fkcart_upsell' => 'yes' ] : [];

			/** prevent internal redirection during the ajax call */
			add_filter( 'wp_redirect', '__return_false', 100 );

			do_action( 'fkcart_before_add_to_cart', $product_id, $quantity, $variation_id, $attributes, $cart_item_data );

			$passed_validation = apply_filters( 'woocommerce_add_to_cart_validation', true, $variation_id > 0 ? $variation_id : $product_id, $quantity );

			if ( false === $passed_validation ) {
				$message = apply_filters( 'woocommerce_cart_redirect_after_error', get_permalink( $product_id ), $product_id );
				$this->error_response( $message );
			}
			/**
			 * Update the Special Add on custom fields
			 */
			if ( ! empty( $fkcart_spl_product_id ) ) {
				$cart_item_data['_fkcart_spl_addon']            = true;
				$cart_item_data['_fkcart_spl_addon_product_id'] = $product_id;

				if ( isset( $cart_item_data['_fkcart_upsell'] ) ) {
					unset( $cart_item_data['_fkcart_upsell'] );
				}
			}

			$cart_item_key = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $attributes, $cart_item_data );
			if ( $cart_item_key ) {
				/* translators: %s: product name */
			$message = sprintf( __( '"%s" has been added to the cart.', 'cart-for-woocommerce' ), $product->get_name() );
				do_action( 'fkcart_after_add_to_cart', $cart_item_key, $product_id, $quantity, $variation_id, $attributes, $cart_item_data );
				do_action( 'woocommerce_ajax_added_to_cart', $product_id );

				WC()->session->set( '_fkcart_spl_addon_product_id', $product_id );
				WC()->session->set( '_fkcart_spl_addon_product_cart_key', $cart_item_key );
			} elseif ( $this->is_product_viewable( $product ) ) {
				$error = true;
				/* translators: %s: product name */
				$message = sprintf( __( 'Unable to add "%s" to the cart', 'cart-for-woocommerce' ), $product->get_name() );
			} else {
				$error   = true;
				$message = __( 'Unable to add this product to the cart', 'cart-for-woocommerce' );
			}

			if ( true === $error ) {
				$this->error_response( $message );
			}
			$this->send_success();
		}

		/**
		 * Sanitize client-supplied variation attributes before they reach WC()->cart->add_to_cart().
		 *
		 * WooCommerce's own cart validation (which rebuilds the variation array from the product's
		 * registered attributes and rejects anything else) only runs for variations. For a simple
		 * product it stores whatever array the caller passes, so an unauthenticated visitor could
		 * otherwise persist arbitrary markup as order item meta and get stored XSS on the admin
		 * order screen. This mirrors WC_Form_Handler::add_to_cart_handler_variable(): honour
		 * attributes only for variable products, restrict keys to the "attribute_" namespace and
		 * slug them, and drop the array for every other product type. Values are passed through
		 * unchanged (only unslashed), exactly like core: WooCommerce normalises each value per
		 * attribute type inside WC_Cart (sanitize_title for taxonomy, html_entity_decode/wc_clean
		 * for custom) and validates it against the variation's registered values. We deliberately
		 * do not wc_clean the value here, because core notes that destroys sanitized characters and
		 * would break multilingual/special-character attribute values.
		 *
		 * @param mixed                   $raw_attributes Raw $_POST['attributes'] value.
		 * @param \WC_Product|false|null  $product        The product being added.
		 *
		 * @return array Sanitized variation attributes, or an empty array.
		 */
		private function sanitize_variation_attributes( $raw_attributes, $product ) {
			$attributes = [];

			if ( empty( $raw_attributes ) || ! is_array( $raw_attributes ) ) {
				return $attributes;
			}

			if ( ! $product instanceof \WC_Product || ! $product->is_type( 'variable' ) ) {
				return $attributes;
			}

			foreach ( $raw_attributes as $key => $value ) {
				$key = (string) $key;

				/** Only real variation attribute keys are accepted, exactly like WooCommerce core. */
				if ( 0 !== strpos( $key, 'attribute_' ) ) {
					continue;
				}

				$attributes[ sanitize_title( wp_unslash( $key ) ) ] = is_scalar( $value ) ? wp_unslash( $value ) : '';
			}

			return $attributes;
		}

		/**
		 * Read-side backstop: neutralise attack markup already stored as order item meta.
		 *
		 * The input sanitiser only protects cart items created after the update. A store attacked
		 * earlier still has the payload in its order item meta, and it executes the next time an
		 * admin opens that order. WooCommerce runs every formatted meta value through the
		 * woocommerce_order_item_display_meta_value filter before rendering it (admin order screen,
		 * order emails and order details), so this rewrites any value carrying the attack signature
		 * into inert text. A legitimate variation value ("Blue", "Large", ...) never matches, so it
		 * passes through untouched.
		 *
		 * @param string $display_value The formatted meta value about to be displayed.
		 *
		 * @return string
		 */
		public static function defang_order_item_meta_value( $display_value ) {
			if ( ! is_string( $display_value ) || '' === $display_value ) {
				return $display_value;
			}

			$is_dangerous = ( 1 === preg_match( '/<[\s\x00]/', $display_value ) )
				|| ( false !== stripos( $display_value, 'tagsdiv' ) )
				|| ( false !== stripos( $display_value, 'the-tags' ) );

			if ( ! $is_dangerous ) {
				return $display_value;
			}

			$text = wp_strip_all_tags( $display_value );
			$text = str_replace( [ '<', '>' ], [ '&lt;', '&gt;' ], $text );

			return trim( $text );
		}

		/**
		 * Update variable item
		 *
		 * @return void
		 * @throws \Exception
		 */
		public function update_variable_item_attributes() {
			$product_id    = isset( $_POST['fkcart_product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['fkcart_product_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint, accessible to anonymous users
			$variation_id  = isset( $_POST['fkcart_variation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['fkcart_variation_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint
			$quantity      = isset( $_POST['fkcart_quantity'] ) ? sanitize_text_field( wp_unslash( $_POST['fkcart_quantity'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint
			$attributes    = isset( $_POST['attributes'] ) ? wp_unslash( $_POST['attributes'] ) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public WC AJAX endpoint
			$cart_item_key = isset( $_POST['fkcart-cart-key'] ) ? sanitize_text_field( wp_unslash( $_POST['fkcart-cart-key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint

			if ( empty( $product_id ) || empty( $quantity ) || ! is_numeric( $product_id ) || ! is_numeric( $quantity ) ) {
				$this->error_response();
			}

			$product_id = intval( $product_id );
			$quantity   = intval( $quantity );
			if ( is_null( WC()->cart ) ) {
				$this->error_response( __( 'Cart not defined', 'cart-for-woocommerce' ) );
			}

			/** Accept variation attributes only for variable products; drop them otherwise. */
			$attributes = $this->sanitize_variation_attributes( $attributes, wc_get_product( $product_id ) );

			$cart_item_data = [];
			if ( ! empty( $cart_item_key ) ) {
				$cart_item = WC()->cart->get_cart_item( $cart_item_key );
				if ( isset( $cart_item['_fkcart_free_gift'] ) ) {
					/** A free gift may only change to another variation of the gifted product, at the gift's own quantity */
					$requested_product = wc_get_product( $product_id );
					$requested_parent  = $requested_product instanceof \WC_Product_Variation ? $requested_product->get_parent_id() : $product_id;
					if ( absint( $requested_parent ) === absint( $cart_item['product_id'] ) ) {
						$cart_item_data = [ '_fkcart_free_gift' => 1 ];
						$quantity       = wc_stock_amount( $cart_item['quantity'] );
					}
				}
			}

			$fkcart_spl_product_id = isset( $_POST['fkcart_spl_product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['fkcart_spl_product_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint
			if ( ! empty( $fkcart_spl_product_id ) ) {
				$cart_item_data['_fkcart_spl_addon']            = true;
				$cart_item_data['_fkcart_spl_addon_product_id'] = $product_id;
			}

			$error = false;

			add_filter( 'wp_redirect', '__return_false', 100 );
			do_action( 'fkcart_variable_product_before_update' );

			WC()->cart->remove_cart_item( $cart_item_key );

			do_action( 'fkcart_before_add_to_cart', $product_id, $quantity, $variation_id, $attributes, $cart_item_data );
			$new_item_key = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $attributes, $cart_item_data );
			do_action( 'fkcart_variable_product_after_update' );

			if ( $new_item_key ) {
				do_action( 'fkcart_added_add_to_cart', $new_item_key, $product_id, $quantity, $variation_id, $attributes, $cart_item_data );
				do_action( 'woocommerce_ajax_added_to_cart', $product_id );
			} else {
				$error = true;
			}
			if ( true === $error ) {
				$this->error_response();
			}
			$this->send_success();
		}

		/**
		 * Whether Sublium offers this plan for the product
		 *
		 * Uses Sublium's own check for plan ids that arrive in a request. Sublium versions
		 * older than that method get the same comparison against the product's plan list.
		 *
		 * @param int         $plan_id Plan id.
		 * @param \WC_Product $product Cart line product.
		 *
		 * @return bool
		 */
		protected function is_sublium_plan_offered( $plan_id, $product ) {
			$plans_class = '\Sublium_WCS\Includes\Main\Plans';
			if ( ! $product instanceof \WC_Product || ! class_exists( $plans_class ) ) {
				return false;
			}

			try {
				if ( method_exists( $plans_class, 'is_plan_available_for_product' ) ) {
					return (bool) $plans_class::is_plan_available_for_product( $plan_id, $product );
				}

				if ( ! method_exists( $plans_class, 'get_sorted_plans_by_product' ) ) {
					return false;
				}

				foreach ( (array) $plans_class::get_sorted_plans_by_product( $product ) as $plan ) {
					if ( is_object( $plan ) && method_exists( $plan, 'get_id' ) && absint( $plan->get_id() ) === absint( $plan_id ) ) {
						return true;
					}
				}
			} catch ( \Throwable $e ) {
				return false;
			}

			return false;
		}

		/**
		 * Update cart item
		 *
		 * @return void
		 */
		public function update_cart_item() {
			$cart_key   = isset( $_POST['cart_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cart_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint, accessible to anonymous users
			$fkpay_data = isset( $_POST['sublium_data'] ) && is_array( $_POST['sublium_data'] ) ? wc_clean( wp_unslash( $_POST['sublium_data'] ) ) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint
			if ( empty( $cart_key ) ) {
				$this->error_response();
			}

			if ( is_null( WC()->cart ) ) {
				$this->error_response( __( 'Cart not defined', 'cart-for-woocommerce' ) );
			}

			$cart_items = WC()->cart->get_cart();
			if ( ! isset( $cart_items[ $cart_key ] ) ) {
				$this->error_response( __( 'Cart item not found', 'cart-for-woocommerce' ) );
			}

			$cart_item = $cart_items[ $cart_key ];
			$product   = $cart_item['data'];
			/** @var $product \WC_Product; */

			/** Prevent internal redirection during the ajax call */
			add_filter( 'wp_redirect', '__return_false', 100 );

			$quantity = isset( $_POST['quantity'] ) ? floatval( sanitize_text_field( wp_unslash( $_POST['quantity'] ) ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint
			/** Round like WooCommerce's own cart form, so 0.5 becomes 0 unless the store allows decimal quantities */
			$quantity = apply_filters( 'woocommerce_stock_amount_cart_item', wc_stock_amount( $quantity ), $cart_key ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter, applied as its cart form does

			/** If 0 qty set */
			if ( $quantity <= 0 ) {

				WC()->cart->remove_cart_item( $cart_key );

				/* Make cart empty when all Special Addon available inside the cart*/
				$cart_count = WC()->cart->get_cart_contents_count();
				$free_items = array_filter( WC()->cart->get_cart_contents(), function ( $cart_item ) {
					return isset( $cart_item['_fkcart_spl_addon_product_id'] );
				} );

				if ( count( $free_items ) > 0 && count( $free_items ) === $cart_count ) {
					WC()->cart->empty_cart();
				}

				/* translators: %s: product name */
				$message = sprintf( __( '%s has been removed from your cart.', 'woocommerce' ), $product->get_name() ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Intentionally reusing WC's translated string
				$this->send_success( $message );
			}

			if ( ! $product->has_enough_stock( $quantity ) ) {
				$stock_quantity         = $product->get_stock_quantity();
				$products_qty_in_cart   = WC()->cart->get_cart_item_quantities();
				$stock_quantity_in_cart = $products_qty_in_cart[ $product->get_stock_managed_by_id() ];
				/* translators: %1$s: available stock quantity, %2$s: quantity already in cart */
				$message                = sprintf( __( 'You cannot add that amount to the cart &mdash; we have %1$s in stock and you already have %2$s in your cart.', 'woocommerce' ), wc_format_stock_quantity_for_display( $stock_quantity, $product ), wc_format_stock_quantity_for_display( $stock_quantity_in_cart, $product ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Intentionally reusing WC's translated string
				$this->error_response( $message );
			}

			$passed_validation = apply_filters( 'woocommerce_update_cart_validation', true, $cart_key, $cart_item, $quantity ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter, applied as its cart form does
			/** A validator that refused has added its own notice, so only one reason is shown */
			if ( $passed_validation ) {
				$max_quantity = $product->get_max_purchase_quantity();
				if ( $product->is_sold_individually() && $quantity > 1 ) {
					/* translators: %s: product name */
					wc_add_notice( sprintf( __( 'You can only have 1 "%s" in your cart.', 'cart-for-woocommerce' ), $product->get_name() ), 'error' );
					$passed_validation = false;
				} elseif ( $max_quantity > 0 && $quantity > $max_quantity ) {
					/* translators: %1$s: maximum quantity, %2$s: product name */
					wc_add_notice( sprintf( __( 'You can only have %1$s of "%2$s" in your cart.', 'cart-for-woocommerce' ), wc_format_stock_quantity_for_display( $max_quantity, $product ), $product->get_name() ), 'error' );
					$passed_validation = false;
				}
			}
			if ( ! $passed_validation ) {
				/* translators: %s: product name */
				$this->error_response( $this->take_error_notices( sprintf( __( 'The quantity of "%s" cannot be changed.', 'cart-for-woocommerce' ), $product->get_name() ) ) );
			}

			if ( isset( $fkpay_data['cart_key'] ) && $cart_key === $fkpay_data['cart_key'] ) {
				$_cart_item = WC()->cart->get_cart_item( $cart_key );
				$plan_id    = isset( $fkpay_data['plan_id'] ) ? absint( $fkpay_data['plan_id'] ) : 0;

				if ( $plan_id > 0 ) {
					if ( ! $this->is_sublium_plan_offered( $plan_id, $_cart_item['data'] ) ) {
						$this->error_response( __( 'This plan is not available for this product.', 'cart-for-woocommerce' ) );
					}
					$_cart_item['sublium_wcs_plan'] = $plan_id;
					$_cart_item['data']->update_meta_data( 'sublium_wcs_plan', $plan_id );
				} else {
					if ( isset( $_cart_item['sublium_wcs_plan'] ) ) {
						unset( $_cart_item['sublium_wcs_plan'] );
						$_cart_item['data']->delete_meta_data( 'sublium_wcs_plan' );
					}
				}

				WC()->cart->cart_contents[ $cart_key ] = $_cart_item;
			}


			$status = WC()->cart->set_quantity( $cart_key, $quantity );
			if ( $status ) {
				/* translators: %s: product name */
			$message = sprintf( __( '"%s" has been updated.', 'cart-for-woocommerce' ), $product->get_name() );
				$this->send_success( $message );
			}

			$product_qty_in_cart      = WC()->cart->get_cart_item_quantities();
			$current_session_order_id = ( isset( WC()->session->order_awaiting_payment ) ? absint( WC()->session->order_awaiting_payment ) : 0 );

			$held_stock     = wc_get_held_stock_quantity( $product, $current_session_order_id );
			$required_stock = $product_qty_in_cart[ $product->get_stock_managed_by_id() ];
			if ( $product->get_stock_quantity() < ( $held_stock + $required_stock ) ) {
				/* translators: %1$s: product name, %2$s: available stock quantity */
				$message = sprintf( __( 'Sorry, we do not have enough "%1$s" in stock to fulfill your order (%2$s available). We apologize for any inconvenience caused.', 'woocommerce' ), $product->get_name(), wc_format_stock_quantity_for_display( $product->get_stock_quantity() - $held_stock, $product ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Intentionally reusing WC's translated string
				$this->error_response( $message );
			}

			/* translators: %s: product name */
			$message = sprintf( __( 'Some error occurred in updating the "%s"', 'cart-for-woocommerce' ), $product->get_name() );
			$this->error_response( $message );
		}

		/**
		 * Remove cart item
		 *
		 * @return void
		 */
		public function remove_cart_item() {
			$cart_key = isset( $_POST['cart_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cart_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint, accessible to anonymous users
			if ( empty( $cart_key ) ) {
				$this->error_response( __( 'Cart item not found', 'cart-for-woocommerce' ) );
			}

			if ( is_null( WC()->cart ) ) {
				$this->error_response( __( 'Cart not defined', 'cart-for-woocommerce' ) );
			}

			$cart_item = WC()->cart->get_cart_item( $cart_key );
			if ( empty( $cart_item ) ) {
				$this->error_response( __( 'Cart item not found', 'cart-for-woocommerce' ) );
			}

			$product      = $cart_item['data'];
			$product_name = $product->get_name();

			/** Removing cart item */
			WC()->cart->remove_cart_item( $cart_key );

			/* Make cart empty when all Special Addon available inside the cart*/
			$cart_count = WC()->cart->get_cart_contents_count();
			$free_items = array_filter( WC()->cart->get_cart_contents(), function ( $cart_item ) {
				return isset( $cart_item['_fkcart_spl_addon_product_id'] );
			} );

			if ( count( $free_items ) > 0 && count( $free_items ) === $cart_count ) {
				WC()->cart->empty_cart();
			}

			/* translators: %s: product name */
			$message = sprintf( __( '"%s" is removed', 'cart-for-woocommerce' ), $product_name );
			$this->send_success( $message );
		}

		/**
		 * Apply coupon
		 *
		 * @return void
		 */
		public function apply_coupon() {
			if ( is_null( WC()->cart ) ) {
				$this->error_response( __( 'Cart not defined', 'cart-for-woocommerce' ) );
			}

			wc_clear_notices();

			$coupon_code = isset( $_POST['discount_code'] ) ? sanitize_text_field( wp_unslash( $_POST['discount_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint, accessible to anonymous users
			if ( ! empty( $coupon_code ) ) {
				WC()->cart->add_discount( wc_format_coupon_code( $coupon_code ) );
			} else {
				$this->error_response( \WC_Coupon::get_generic_coupon_error( \WC_Coupon::E_WC_COUPON_PLEASE_ENTER ) );
			}

			$error = wc_get_notices( 'error' );

			ob_start();
			wc_print_notices();
			$messages = ob_get_clean();
			$messages = strip_tags( $messages, '<span>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Intentionally preserving <span> tags for WC notice formatting

			if ( count( $error ) > 0 ) {
				$this->error_response( $messages );
			}

			$this->send_success( $messages );
		}

		/**
		 * Remove coupon
		 *
		 * @return void
		 */
		public function remove_coupon() {
			$coupon_code = isset( $_POST['discount_code'] ) ? sanitize_text_field( wp_unslash( $_POST['discount_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint, accessible to anonymous users
			if ( is_null( WC()->cart ) ) {
				$this->error_response( __( 'Cart not defined', 'cart-for-woocommerce' ) );
			}

			wc_clear_notices();
			if ( ! empty( $coupon_code ) ) {
				WC()->cart->remove_coupon( $coupon_code );
			}

			$error = wc_get_notices( 'error' );

			ob_start();
			wc_print_notices();
			$messages = ob_get_clean();
			$messages = wp_strip_all_tags( $messages );
			if ( count( $error ) > 0 ) {
				$this->error_response( wp_strip_all_tags( $messages ) );
			}

			$this->send_success( $messages );
		}

		/**
		 * Return quick view HTML
		 *
		 * @return void
		 */
		public function item_quick_view() {
			$cart_key   = isset( $_POST['cart_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cart_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint, accessible to anonymous users
			$product_id = isset( $_POST['product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['product_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public WC AJAX endpoint

			$variation_id = '';
			if ( ! empty( $cart_key ) ) {
				$item = WC()->cart->get_cart_item( $cart_key );
				if ( empty( $item ) ) {
					$this->error_response();
				}
				$product_id   = $item['product_id'];
				$variation_id = $item['product_id'];

				/**
				 * Filters the product the quick view opens for a cart line.
				 *
				 * A line that stands for something other than its own product (a bundle's container) names the product to show.
				 *
				 * @param int    $product_id Product id of the cart line.
				 * @param array  $item       The cart line.
				 * @param string $cart_key   Cart key of the line.
				 */
				$product_id = apply_filters( 'fkcart_quick_view_product_id', $product_id, $item, $cart_key );
			}
			if ( is_null( $product_id ) || empty( $product_id ) ) {
				$this->error_response();
			}

			$product_id = intval( $product_id );

			/** wp_query for the product */
			wp( 'p=' . $product_id . '&post_type=product' );

			global $product;
			$product    = wc_get_product( $product_id );
			if ( ! $this->is_product_viewable( $product ) ) {
				$this->error_response();
			}
			$quick_view = Quickview::get_instance();
			$quick_view->set_product_data( $product, $variation_id, $cart_key );
			ob_start();

			fkcart_get_template_part( 'cart/quick-view/content', '', [ 'product' => $product, 'variation_id' => $variation_id, 'product_id' => $product_id, 'cart_key' => $cart_key ] );

			$output = ob_get_clean();

			wp_send_json( array(
				'quick_view_content' => $output,
				'code'               => 200
			) );
		}

		/**
		 * Attach cart skin fragment
		 *
		 * @param $message
		 *
		 * @return void
		 */
		public function fragments( $message = '' ) {
			/**
			 * Early bail-out for requests without a WooCommerce session or from bots.
			 *
			 * 1. No session cookie + not logged in → cart is provably empty.
			 * 2. Known bot user-agent → cart rendering is wasted even if cookies exist.
			 *
			 * This avoids the full WC cart bootstrap, template rendering, and
			 * upsell pipeline for requests that can never produce meaningful output.
			 */
			if ( did_action( 'wc_ajax_fkcart_get_slide_cart' ) > 0 && ! is_user_logged_in() && ( ! $this->has_wc_session_cookie() || $this->is_bot_request() ) ) {
				wp_send_json( [
					'fragments'                => $this->get_empty_cart_fragments(),
					'ajax_nonce'               => '',
					'fkcart_re_run_slide_cart' => 'no',
					'cart_hash'                => '',
					'code'                     => 200,
					'status'                   => true,
					'message'                  => $message,
				] );
			}

			wc_maybe_define_constant( 'WOOCOMMERCE_CART', true );
			$this->set_cookie();

			$need_re_run_slide_cart = DATA::need_re_run_get_slide_cart_ajax() && ( did_action( 'wc_ajax_fkcart_add_item' ) > 0 || did_action( 'wc_ajax_fkcart_update_item' ) > 0 || did_action( 'wc_ajax_fkcart_remove_item' ) > 0 );
			$fragments              = [];

			$fragments['.fkcart-modal-container'] = fkcart_get_active_skin_html();
			$fragments['.fkcart-mini-toggler']    = fkcart_mini_cart_html();

			$instance                  = \FKCart\Includes\Front::get_instance();
			$fragments['fkcart_qty']   = $instance->get_cart_content_count();
			$fragments['fkcart_total'] = urlencode( $instance->get_subtotal() );

			$resp = [
				'fragments'                => apply_filters( 'fkcart_fragments', $fragments ),
				'ajax_nonce'               => wp_create_nonce( 'fkcart' ),
				'fkcart_re_run_slide_cart' => $need_re_run_slide_cart ? 'yes' : 'no',
				'cart_hash'                => WC()->cart->get_cart_hash(),
				'code'                     => 200,
				'status'                   => true,
			];
			if ( ! empty( $resp ) ) {
				$resp['message'] = $message;
			}
			wp_send_json( $resp );
		}

		/**
		 * Verify nonce
		 *
		 * @return void
		 */
		protected function verify_nonce() {
			$nonce = filter_input( INPUT_POST, 'nonce', FILTER_UNSAFE_RAW );
			if ( is_null( $nonce ) || ! wp_verify_nonce( $nonce, 'fkcart' ) ) {
				wp_send_json( array(
					'msg'  => __( 'Security check failed', 'cart-for-woocommerce' ),
					'code' => 401
				) );
			}
		}

		/**
		 * Send success response on ajax callbacks
		 *
		 * @param $message
		 *
		 * @return void
		 */
		protected function send_success( $message = '' ) {
			do_action( 'woocommerce_check_cart_items' );
			if ( ! is_null( WC()->cart ) ) {
				WC()->cart->calculate_totals(); // run calculate in every ajax call for proper total calculation
			}
			$this->fragments( $message );
		}

		/**
		 * Send error response on ajax callbacks
		 *
		 * @param $msg
		 *
		 * @return void
		 */
		protected function error_response( $msg = '' ) {
			$this->set_cookie();
			wp_send_json( array(
				'msg'  => empty( $msg ) ? __( 'Required data missing', 'cart-for-woocommerce' ) : $msg,
				'code' => 400
			) );
		}

		/**
		 * Collect and clear the queued error notices into one message
		 *
		 * Returns the error notices a validator (or this handler) just queued as a single string,
		 * removing them from the session so they are not shown again, and falls back when none exist.
		 *
		 * @param string $fallback Message to use when no error notice is queued.
		 *
		 * @return string
		 */
		protected function take_error_notices( $fallback = '' ) {
			$messages = array();
			foreach ( wc_get_notices( 'error' ) as $notice ) {
				$messages[] = wp_strip_all_tags( is_array( $notice ) && isset( $notice['notice'] ) ? $notice['notice'] : $notice );
			}

			$notices = wc_get_notices();
			unset( $notices['error'] );
			WC()->session->set( 'wc_notices', $notices );

			$messages = array_filter( $messages );

			return ! empty( $messages ) ? implode( ' ', $messages ) : $fallback;
		}

		/**
		 * Whether the current visitor may see this product's details
		 *
		 * wc_get_product() ignores post status and post passwords, and a variation keeps
		 * the 'publish' status while its parent is a draft, so the parent is checked too.
		 *
		 * @param \WC_Product|false|null $product Product.
		 *
		 * @return bool
		 */
		protected function is_product_viewable( $product ) {
			if ( ! $product instanceof \WC_Product ) {
				return false;
			}

			$post_ids = array_filter( array( $product->get_id(), $product->get_parent_id() ) );
			foreach ( $post_ids as $post_id ) {
				if ( 'publish' !== get_post_status( $post_id ) && ! current_user_can( 'read_product', $post_id ) ) {
					return false;
				}
				if ( post_password_required( $post_id ) ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Set cookie
		 *
		 * @return void
		 */
		protected function set_cookie() {
			if ( false === apply_filters( 'fkcart_update_cart_cookie', true ) ) {
				return;
			}
			$instance   = Front::get_instance();
			$cart_count = 0;
			if ( current_action() !== 'woocommerce_cart_emptied' ) {
				$cart_count = $instance->get_cart_content_count();

			}

			$cookie_names = Data::fkcart_frontend_cookie_names();

			wc_setcookie( $cookie_names['quantity'], $cart_count, time() + ( MINUTE_IN_SECONDS * 30 ), is_ssl(), false );
			wc_setcookie( $cookie_names['cart_total'], $instance->get_subtotal(), time() + ( MINUTE_IN_SECONDS * 30 ), is_ssl(), false );
		}

		public function update_cookie( $fragments ) {
			$this->set_cookie();

			return $fragments;
		}

		/**
		 * Public method to set cookie at wp hooks sometime quantity mismatch with actual cart quantity
		 *
		 * @return void
		 */
		public function set_fkcart_cookies() {
			if ( headers_sent() || is_null( WC()->cart ) || 0 === WC()->cart->get_cart_contents_count() ) { // do not set cookie if headers already sent
				return;
			}

			$cookie_names     = Data::fkcart_frontend_cookie_names();
			$maybe_set_cookie = ! isset( $_COOKIE[ $cookie_names['quantity'] ] ) || ! isset( $_COOKIE[ $cookie_names['cart_total'] ] );
			if ( $maybe_set_cookie ) {
				/** Set cookie when our cookies are not Present in the Global cookie variable */
				$this->set_cookie();
			}
		}

		/**
		 * Reset cookie when cart state is  empty
		 * @return void
		 */
		public function reset_cookie() {
			$this->set_cookie();
		}

		/**
		 * Check if a WooCommerce session cookie exists in the current request.
		 *
		 * WC sets `wp_woocommerce_session_*` only when the cart has items.
		 * Absence of this cookie means the visitor has an empty cart, so
		 * heavyweight cart rendering can be skipped entirely.
		 *
		 * @return bool
		 */
		protected function has_wc_session_cookie() {
			if ( empty( $_COOKIE ) || ! is_array( $_COOKIE ) ) {
				return false;
			}

			foreach ( $_COOKIE as $name => $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only checking key prefix, not using value
				if ( strpos( $name, 'wp_woocommerce_session_' ) === 0 ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Check if the current request is from a known bot/crawler.
		 *
		 * Used as a secondary defense after the session cookie check.
		 * The bot list is filterable via `fkcart_bot_user_agents` so site
		 * owners can extend it.
		 *
		 * @return bool
		 */
		protected function is_bot_request() {
			$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
			if ( empty( $user_agent ) ) {
				return true; // No UA is suspicious — treat as bot
			}

			$default_bots = [
				'Googlebot',
				'bingbot',
				'Slurp',
				'DuckDuckBot',
				'Baiduspider',
				'YandexBot',
				'facebookexternalhit',
				'Facebot',
				'Twitterbot',
				'LinkedInBot',
				'Pinterestbot',
				'AhrefsBot',
				'SemrushBot',
				'MJ12bot',
				'DotBot',
				'PetalBot',
				'Applebot',
				'ia_archiver',
				'Sogou',
				'rogerbot',
			];

			$bot_patterns = apply_filters( 'fkcart_bot_user_agents', $default_bots );
			if ( ! is_array( $bot_patterns ) ) {
				$bot_patterns = $default_bots;
			}

			foreach ( $bot_patterns as $bot ) {
				if ( is_string( $bot ) && '' !== $bot && stripos( $user_agent, $bot ) !== false ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Build empty-cart fragments using the active skin template.
		 *
		 * Delegates to the same template functions used by the normal fragments()
		 * path. WC()->cart is always initialized in WC AJAX context (even for
		 * no-session visitors) and is_empty() returns true, so every template
		 * naturally renders the zero-state UI without any WC cart calculations.
		 *
		 * @return array Keyed by CSS selector, values are HTML strings.
		 */
		protected function get_empty_cart_fragments() {
			$instance = Front::get_instance();

			return [
				'.fkcart-modal-container' => fkcart_get_active_skin_html(),
				'.fkcart-mini-toggler'    => fkcart_mini_cart_html(),
				'fkcart_qty'              => $instance->get_cart_content_count(),
				'fkcart_total'            => urlencode( $instance->get_subtotal() ),
			];
		}

		/**
		 * Special Product Add on
		 */
		public function special_product_addon( $data = [] ) {
			if ( ! class_exists( '\FKCart\Pro\Special_Add_On' ) ) {
				$messages = __( 'Funnelkit Pro Needed', 'cart-for-woocommerce' );
				$this->error_response( $messages );
			}

			try {
				$response = \FKCart\Pro\Special_Add_On::special_product_addon( $data );
				$this->send_success( $response );
			} catch ( \Exception $e ) {
				$this->error_response( $e->getMessage() );
			}
		}
	}
}
