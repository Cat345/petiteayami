<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( 'WFACP_Analytics_GADS' ) ) {
	#[AllowDynamicProperties]
	class WFACP_Analytics_GADS extends WFACP_Analytics_GA {
		private static $self = null;
		protected $slug = 'google_ads';

		protected function __construct() {
			parent::__construct();
		}

		public static function get_instance() {
			if ( is_null( self::$self ) ) {
				self::$self = new self;
			}

			return self::$self;
		}

		public function get_key() {
			$get_ga_key = apply_filters( 'wfacp_get_gad_key', $this->admin_general_settings->get_option( 'gad_key' ) );

			return empty( $get_ga_key ) ? '' : $get_ga_key;
		}

		public function get_add_to_cart_label() {
			$get_label = apply_filters( 'wfacp_get_gad_add_to_cart_label', $this->admin_general_settings->get_option( 'gad_addtocart_checkout_conversion_label' ) );

			return empty( $get_label ) ? '' : $get_label;
		}

		public function get_prepare_data() {
			$options = $this->get_options();
			if ( ! isset( $options['id'] ) || empty( $options['id'] ) ) {
				return $options;
			}

			$data = $this->get_items_data();

			if ( wc_string_to_bool( $options['settings']['add_to_cart'] ) ) {
				$this->add_to_cart_data = $data;
				$options['add_to_cart'] = $data;
			}

			$data = $this->get_items_data();
			$this->checkout_data = $data;
			$options['checkout'] = $data;

			return $options;
		}

		public function get_item( $product, $cart_item ) {
			if ( ! $product instanceof WC_Product ) {
				return parent::get_item( $product, $cart_item );
			}
			$product_id = $this->get_cart_item_id( $cart_item );
			$content_id = $this->get_product_content_id( $product_id );

			// Line total after discounts. Google takes the unit price and the quantity separately.
			$price = isset( $cart_item['line_total'] ) ? $cart_item['line_total'] : 0;
			if ( ! wc_string_to_bool( $this->exclude_tax ) ) {
				$price += isset( $cart_item['line_tax'] ) ? $cart_item['line_tax'] : 0;
			}
			$quantity = ! empty( $cart_item['quantity'] ) ? (float) $cart_item['quantity'] : 1;

			/**
			 * Google Ads groups every item under one of its fixed business verticals
			 * (retail, education, hotels, ...). WooCommerce carts are general retail unless
			 * told otherwise.
			 *
			 * @param string $vertical
			 */
			$vertical = apply_filters( 'wfacp_gad_business_vertical', 'retail' );

			$event_data = [
				'value'        => $price,
				'content_type' => 'product',
				'currency'     => get_woocommerce_currency(),
				'items'        => [
					[
						'id'                       => $content_id,
						'google_business_vertical' => $vertical,
						'quantity'                 => $quantity,
						'price'                    => $this->number_format( $price / $quantity ),
					],
				],
				'user_roles'   => WFACP_Common::get_current_user_role(),
			];

			return $event_data;
		}

		public function remove_item( $product_obj, $cart_item ) {
			return $this->get_item( $product_obj, $cart_item );
		}

		public function get_items_data( $is_cart = false ) {

			$items = array();
			if ( is_null( WC()->cart ) ) {
				return $items;
			}
			foreach ( WC()->cart->cart_contents as $cart_item ) {
				if ( $cart_item['data'] instanceof WC_Product ) {
					$product_id = $this->get_cart_item_id( $cart_item );
					$product    = wc_get_product( $product_id );
					$item       = $this->get_item( $product, $cart_item );

					if ( empty( $item ) ) {
						continue;
					}

					$items[] = $item;
				}
			}


			return $items;
		}

		public function enable_custom_event() {
			return $this->admin_general_settings->get_option( 'is_gad_custom_events' );
		}

		public function is_global_pageview_enabled() {
			return wc_string_to_bool( $this->admin_general_settings->get_option( 'is_gad_page_view_global' ) );
		}

		public function is_global_add_to_cart_enabled() {
			return wc_string_to_bool( $this->admin_general_settings->get_option( 'is_gad_add_to_cart_global' ) );
		}

		public function is_checkout_enabled() {
			return wc_string_to_bool( $this->admin_general_settings->get_option( 'google_ads_initiate_checkout_event' ) );
		}

		public function get_checkout_data() {
			$options = $this->get_options();
			if ( ! isset( $options['id'] ) || empty( $options['id'] ) ) {
				return $this->checkout_data;
			}
			$data = $this->get_items_data();
			if ( wc_string_to_bool( $options['settings']['checkout'] ) ) {
				$this->checkout_data = $data;
			}

			return $this->checkout_data;
		}
	}
}