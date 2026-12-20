<?php
/**
 * FunnelKit Stripe — TWINT one-click upsell (PaymentIntent + confirmTwintPayment + redirect).
 *
 * @package funnelkit-stripe-woo-payment-gateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WFOCU_Plugin_Integration_Fkwcs_Twint' ) && class_exists( 'WFOCU_Gateway' ) ) {
	class WFOCU_Plugin_Integration_Fkwcs_Twint extends FKWCS_LocalGateway_Upsell {
		protected static $instance           = null;
		public $key                          = 'fkwcs_stripe_twint';
		protected $payment_method_type       = 'twint';
		protected $stripe_verify_js_callback = 'confirmTwintPayment';

		public function __construct() {
			parent::__construct();

			add_action( 'fkwcs_twint_requires_action', array( $this, 'maybe_setup_upsell_on_twint_requires_action' ), 99, 3 );
		}

		public static function get_instance() {
			if ( is_null( self::$instance ) ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		/**
		 * Set up the upsell when the buyer returns while the TWINT payment is still waiting for Stripe (same as P24)
		 *
		 * @param object   $intent   The payment intent object.
		 * @param int      $order_id The order ID.
		 * @param WC_Order $order    The order object.
		 *
		 * @return void
		 */
		public function maybe_setup_upsell_on_twint_requires_action( $intent, $order_id, $order ) {
			if ( ! $this->is_enabled() ) {
				return;
			}
			WFOCU_Core()->public->maybe_setup_upsell( $order_id );
			WFOCU_Core()->orders->maybe_set_funnel_running_status( $order );
		}
	}

	WFOCU_Plugin_Integration_Fkwcs_Twint::get_instance();
}
