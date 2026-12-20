<?php

namespace FKWCS\Gateway\Stripe;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Bizum Payment Gateway
 *
 * Bizum is a mobile payment service of Spanish banks. Customers enter the phone
 * number registered with Bizum and approve the payment in their banking app.
 *
 * Stripe Documentation: https://docs.stripe.com/payments/bizum
 *
 * Limitations:
 * - Currency: EUR only
 * - Country: Spain (ES)
 * - Amount Range: €0.50 to €5,000 per transaction
 * - No support for recurring payments/subscriptions
 * - No support for saved payment methods (single-use only)
 * - Manual capture not supported
 * - Stripe must approve the account for Bizum in live mode
 *
 * @class   Bizum
 * @extends LocalGateway
 * @package FKWCS\Gateway\Stripe
 */
#[\AllowDynamicProperties]
class Bizum extends LocalGateway {

	/**
	 * Highest order total Stripe accepts for Bizum, in EUR
	 */
	const MAX_AMOUNT = 5000;

	/**
	 * Lowest order total Stripe accepts for Bizum, in EUR
	 */
	const MIN_AMOUNT = 0.5;

	/**
	 * Gateway id
	 *
	 * @var string
	 */
	public $id = 'fkwcs_stripe_bizum';

	/**
	 * Stripe payment method type identifier
	 *
	 * @var string
	 */
	public $payment_method_types = 'bizum';

	/**
	 * Use Payment Element for checkout
	 *
	 * @var bool
	 */
	protected $payment_element = true;

	/**
	 * Intent already retrieved by verify_intent(), keyed by order ID
	 *
	 * @var array
	 */
	private $verified_intent = array();

	/**
	 * Setup general properties and settings
	 *
	 * @return void
	 */
	protected function init() {
		$this->method_title       = __( 'Bizum Gateway', 'funnelkit-stripe-woo-payment-gateway' );
		$this->method_description = __( 'Accepts payments via Bizum (Spain). In live mode Stripe must approve your account for Bizum: request it in your Stripe Dashboard under <a href="https://dashboard.stripe.com/account/payments/settings" target="_blank">payment methods</a>. Stripe asks for your tax ID, your business type and a website that shows your business registration number. <br/>Supported Currency: <strong>EUR</strong> | Supported Country: <strong>Spain</strong> | Order total: <strong>0.50 to 5,000.00 EUR</strong>', 'funnelkit-stripe-woo-payment-gateway' );
		$this->subtitle           = __( 'Bizum lets your customers in Spain pay with their phone number and approve the payment in their banking app', 'funnelkit-stripe-woo-payment-gateway' );
		$this->init_form_fields();
		$this->init_settings();
		$this->title          = $this->get_option( 'title' );
		$this->description    = $this->get_option( 'description' );
		$this->enabled        = $this->get_option( 'enabled' );
		$this->capture_method = 'automatic'; // Stripe refuses manual capture for Bizum
	}

	/**
	 * Override default gateway settings
	 *
	 * @return void
	 */
	protected function override_defaults() {
		$this->supported_currency          = array( 'EUR' );
		$this->specific_country            = array( 'ES' );
		$this->except_country              = array();
		$this->setting_enable_label        = __( 'Enable Bizum Gateway', 'funnelkit-stripe-woo-payment-gateway' );
		$this->setting_title_default       = __( 'Bizum', 'funnelkit-stripe-woo-payment-gateway' );
		$this->setting_description_default = __( 'Pay securely with Bizum. After you place the order, approve the payment in your banking app within 4 minutes.', 'funnelkit-stripe-woo-payment-gateway' );
		$this->icon_url                    = FKWCS_URL . 'assets/icons/bizum.svg';
	}

	/**
	 * Initialize gateway form fields for admin settings
	 *
	 * @return void
	 */
	public function init_form_fields() {

		$settings = array(
			'enabled'     => array(
				'label'   => ' ',
				'type'    => 'checkbox',
				'title'   => $this->setting_enable_label,
				'default' => 'no',
			),
			'title'       => array(
				'title'       => __( 'Title', 'funnelkit-stripe-woo-payment-gateway' ),
				'type'        => 'text',
				'description' => __( 'Change the payment gateway title that appears on the checkout.', 'funnelkit-stripe-woo-payment-gateway' ),
				'default'     => $this->setting_title_default,
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( 'Description', 'funnelkit-stripe-woo-payment-gateway' ),
				'type'        => 'textarea',
				'css'         => 'width:25em',
				'description' => __( 'Change the payment gateway description that appears on the checkout.', 'funnelkit-stripe-woo-payment-gateway' ),
				'default'     => $this->setting_description_default,
				'desc_tip'    => true,
			),
		);

		$countries_fields = $this->get_countries_admin_fields( $this->selling_country_type, $this->except_country, $this->specific_country );

		// Bizum is Spain only, so the "all" and "all except" choices make no sense
		if ( isset( $countries_fields['allowed_countries']['options']['all'] ) ) {
			unset( $countries_fields['allowed_countries']['options']['all'] );
		}

		if ( isset( $countries_fields['allowed_countries']['options']['all_except'] ) ) {
			unset( $countries_fields['allowed_countries']['options']['all_except'] );
		}

		if ( isset( $countries_fields['except_countries'] ) ) {
			unset( $countries_fields['except_countries'] );
		}

		$countries_fields['specific_countries']['options'] = $this->specific_country;
		$countries_fields['specific_countries']['default'] = array( 'ES' );

		$this->form_fields = apply_filters( $this->id . '_payment_form_fields', array_merge( $settings, $countries_fields ) );
	}

	/**
	 * Hide Bizum when the total is above what Stripe accepts.
	 *
	 * The shared country check returns before WooCommerce's own max_amount check runs,
	 * so the maximum is checked here.
	 *
	 * @return bool
	 */
	public function is_available() {
		$total = $this->get_current_total();
		if ( $total < self::MIN_AMOUNT || $total > self::MAX_AMOUNT || $this->is_paying_for_subscription() ) {
			return false;
		}

		return parent::is_available();
	}

	/**
	 * Whether the cart, or the order on the order pay page, holds a subscription.
	 *
	 * Stripe refuses Bizum for recurring payments. When manual renewals are accepted,
	 * WooCommerce Subscriptions offers every gateway, so a supports list without
	 * subscriptions does not hide Bizum on its own.
	 *
	 * @return bool
	 */
	protected function is_paying_for_subscription() {
		$order_id = absint( get_query_var( 'order-pay' ) );
		if ( 0 < $order_id ) {
			return $this->has_subscription( $order_id );
		}

		if ( class_exists( 'WC_Subscriptions_Cart' ) && function_exists( 'WC' ) && WC()->cart instanceof \WC_Cart ) {
			return \WC_Subscriptions_Cart::cart_contains_subscription() || ( function_exists( 'wcs_cart_contains_renewal' ) && false !== wcs_cart_contains_renewal() );
		}

		return false;
	}

	/**
	 * Total of the order being paid on the order pay page, otherwise of the cart
	 *
	 * @return float
	 */
	protected function get_current_total() {
		$order_id = absint( get_query_var( 'order-pay' ) );
		if ( 0 < $order_id ) {
			$order = wc_get_order( $order_id );

			return $order instanceof \WC_Order ? (float) $order->get_total() : 0;
		}

		if ( function_exists( 'WC' ) && WC()->cart instanceof \WC_Cart ) {
			return (float) WC()->cart->get_total( 'edit' );
		}

		return 0;
	}

	/**
	 * Refuse a phone number Bizum cannot use before the order is created
	 *
	 * Runs only when the checkout posts a billing phone. Without a phone field the
	 * Payment Element collects the number and Stripe validates it.
	 *
	 * @return bool
	 */
	public function validate_fields() {
		$phone = $this->get_posted_phone();
		if ( null === $phone ) {
			return true;
		}

		if ( ! self::is_valid_phone( self::format_phone( $phone ) ) ) {
			// The id links the notice to the phone field, which the checkout may label as optional.
			wc_add_notice( __( 'Bizum needs your mobile number. Enter the Spanish mobile number that is registered with Bizum in the billing phone field.', 'funnelkit-stripe-woo-payment-gateway' ), 'error', array( 'id' => 'billing_phone' ) );

			return false;
		}

		return true;
	}

	/**
	 * Billing phone posted by the checkout, as the JS reads it
	 *
	 * FunnelKit Checkout posts the number with its country code in a JSON field.
	 *
	 * @return string|null Null when the checkout has no phone field.
	 */
	protected function get_posted_phone() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, FKWCS.CodeAnalysis.FKWCSSpecific.MissingCapabilityCheck, FKWCS.CodeAnalysis.FunnelBuilderSpecific.MissingCapabilityCheck -- WooCommerce verifies the checkout nonce before it calls validate_fields()
		if ( isset( $_POST['wfacp_input_phone_field'] ) ) {
			$phone_data = json_decode( sanitize_text_field( wp_unslash( $_POST['wfacp_input_phone_field'] ) ), true );
			if ( is_array( $phone_data ) && ! empty( $phone_data['billing']['number'] ) ) {
				$code = ! empty( $phone_data['billing']['code'] ) ? '+' . $phone_data['billing']['code'] : '';

				return $code . $phone_data['billing']['number'];
			}
		}

		if ( ! isset( $_POST['billing_phone'] ) ) {
			return null;
		}

		return sanitize_text_field( wp_unslash( $_POST['billing_phone'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing, FKWCS.CodeAnalysis.FKWCSSpecific.MissingCapabilityCheck, FKWCS.CodeAnalysis.FunnelBuilderSpecific.MissingCapabilityCheck
	}

	/**
	 * Format a phone number in the E.164 form Stripe needs for Bizum
	 *
	 * Spanish buyers usually type the number without +34, which Stripe refuses.
	 * Keep in step with FKWCS_BIZUM.formatPhone() in assets/js/stripe-elements.js.
	 *
	 * @param string $phone Phone number as typed.
	 *
	 * @return string
	 */
	public static function format_phone( $phone ) {
		$phone = preg_replace( '/[\s.\-()]/', '', (string) $phone );

		if ( 0 === strpos( $phone, '00' ) ) {
			$phone = '+' . substr( $phone, 2 );
		}

		if ( preg_match( '/^[6-9]\d{8}$/', $phone ) ) {
			$phone = '+34' . $phone;
		}

		return $phone;
	}

	/**
	 * Whether a formatted phone number can be sent to Stripe for Bizum
	 *
	 * @param string $phone Phone number already passed through format_phone().
	 *
	 * @return bool
	 */
	public static function is_valid_phone( $phone ) {
		// Bizum takes Spanish mobile numbers only; Stripe refuses any other number at confirm.
		return 1 === preg_match( '/^\+34[6-9]\d{8}$/', $phone );
	}

	/**
	 * Verify the intent when the buyer returns from Stripe.js.
	 *
	 * LocalGateway::verify_intent() has no branch for requires_action or canceled.
	 * A Bizum intent still waits for the banking app approval at requires_action,
	 * and the payment_intent.succeeded webhook completes the order once approved.
	 *
	 * @return void
	 */
	public function verify_intent() {
		$order_id  = isset( $_GET['order'] ) ? absint( wp_unslash( $_GET['order'] ) ) : 0; //phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order_key = isset( $_GET['order_key'] ) ? sanitize_text_field( wp_unslash( $_GET['order_key'] ) ) : ''; //phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order     = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order || ! $order->key_is_valid( $order_key ) || ! $order->has_status( apply_filters( 'fkwcs_stripe_allowed_payment_processing_statuses', array( 'pending', 'failed' ), $order ) ) ) {
			parent::verify_intent();

			return;
		}

		try {
			$intent = $this->get_intent_from_order( $order );
		} catch ( \Throwable $e ) {
			$intent = false;
		}

		if ( is_object( $intent ) && 'payment_intent' === $intent->object ) {
			if ( 'requires_action' === $intent->status ) {
				wc_add_notice( __( 'Approve the payment in your banking app. Your order will update when the payment is approved.', 'funnelkit-stripe-woo-payment-gateway' ), 'notice' );
				Helper::log( sprintf( 'Bizum payment awaiting approval in the banking app for order %d', $order->get_id() ) );
				$this->redirect_to_checkout();
			}

			if ( 'canceled' === $intent->status ) {
				wc_add_notice( __( 'Unable to process this payment, please try again or use alternative method.', 'funnelkit-stripe-woo-payment-gateway' ), 'error' );
				if ( ! $order->has_status( 'failed' ) ) {
					$this->mark_order_failed( $order, __( 'Bizum payment was canceled or not approved in time.', 'funnelkit-stripe-woo-payment-gateway' ) );
				}
				$this->redirect_to_checkout();
			}

			$this->verified_intent = array( $order->get_id() => $intent );
		}

		parent::verify_intent();
	}

	/**
	 * Reuse the intent verify_intent() already retrieved, saving a second API call
	 *
	 * @param \WC_Order $order Order.
	 *
	 * @return false|mixed
	 * @throws \Exception
	 */
	public function get_intent_from_order( $order ) {
		if ( $order instanceof \WC_Order && isset( $this->verified_intent[ $order->get_id() ] ) ) {
			return $this->verified_intent[ $order->get_id() ];
		}

		return parent::get_intent_from_order( $order );
	}

	/**
	 * Send the buyer back to the checkout they paid from, then stop
	 *
	 * @return void
	 */
	protected function redirect_to_checkout() {
		$redirect_url = wc_get_checkout_url();
		if ( isset( $_GET['wfacp_id'] ) && isset( $_GET['wfacp_is_checkout_override'] ) && 'no' === $_GET['wfacp_is_checkout_override'] ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$redirect_url = get_the_permalink( absint( wp_unslash( $_GET['wfacp_id'] ) ) ); //phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		remove_all_actions( 'wp_redirect' );
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Add the approval message the checkout script shows while Stripe.js waits
	 *
	 * @param array $data Localized data.
	 *
	 * @return array
	 */
	public function localize_element_data( $data ) {
		if ( 'yes' !== $this->enabled ) {
			return $data;
		}

		$data['bizum_approval_message'] = __( 'Open your banking app and approve the Bizum payment within 4 minutes. Keep this page open.', 'funnelkit-stripe-woo-payment-gateway' );

		return parent::localize_element_data( $data );
	}

	/**
	 * Save the phone number from the charge for upsells
	 *
	 * @param \WC_Order $order Order object.
	 * @param object    $charge_response Charge response from Stripe.
	 *
	 * @return void
	 */
	public function save_payment_method_details( $order, $charge_response ) {
		try {
			if ( ! empty( $charge_response->billing_details->phone ) ) {
				$order->update_meta_data( '_fkwcs_bizum_phone', $charge_response->billing_details->phone );
				$order->save();
			}
		} catch ( \Throwable $e ) {
			Helper::log( 'Error saving Bizum payment method details: ' . $e->getMessage() );
		}
	}
}
