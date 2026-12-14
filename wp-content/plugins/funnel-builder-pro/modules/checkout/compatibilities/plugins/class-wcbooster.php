<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WFACP_Compatibility_With_Active_WCJ' ) ) {
	#[AllowDynamicProperties]
	class WFACP_Compatibility_With_Active_WCJ {

		public function __construct() {


			add_filter( 'wfacp_product_raw_data', [ $this, 'wfacp_product_raw_data' ], 10, 2 );
			add_filter( 'wfacp_custom_field_order_id', [ $this, 'add_invoice_field' ] );
		}

		public static function is_enable() {
			return class_exists( 'WC_Jetpack' );
		}

		/**
		 * Booster renders its invoice templates with the order id in the request. That id
		 * is visitor-controlled, so it gets the same entitlement check as the shortcode's
		 * own order_id (#10165).
		 *
		 * @param int $order_id Order id resolved by the shortcode.
		 *
		 * @return int
		 */
		public function add_invoice_field( $order_id ) {
			$invoice_order_id = isset( $_REQUEST['create_invoice_for_order_id'] ) ? absint( wp_unslash( $_REQUEST['create_invoice_for_order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, FunnelBuilder.CodeAnalysis.FunnelBuilderSpecific.MissingCapabilityCheck, FunnelBuilder.CodeAnalysis.FunnelBuilderSpecific.MissingNonceCheck -- absint() is the sanitization; the shortcode renders for logged-out customers, so entitlement is verified below instead of a nonce.
			if ( $invoice_order_id > 0 && WFACP_Common::current_request_can_view_order( $invoice_order_id ) ) {
				$order_id = $invoice_order_id;
			}

			return $order_id;
		}

		public function price_by_country_enabled() {
			return function_exists( 'wcj_get_option' ) && ( 'yes' == wcj_get_option( 'wcj_price_by_country_enabled', 'no' ) );
		}

		public function wfacp_product_raw_data( $raw_data, $pro ) {
			if ( did_action( 'wfac_qv_images' ) ) {
				return $raw_data;
			}
			if ( $this->price_by_country_enabled() ) {
				$raw_data['regular_price'] = $pro->get_regular_price();
				$raw_data['price']         = $pro->get_price();
			}

			return $raw_data;
		}
	}


	WFACP_Plugin_Compatibilities::register( new WFACP_Compatibility_With_Active_WCJ(), 'wcj' );

}