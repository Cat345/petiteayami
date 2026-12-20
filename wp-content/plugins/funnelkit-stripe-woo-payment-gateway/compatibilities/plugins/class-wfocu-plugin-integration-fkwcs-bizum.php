<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use FKWCS\Gateway\Stripe\Bizum;
use FKWCS\Gateway\Stripe\Helper;

if ( ! class_exists( 'WFOCU_Plugin_Integration_Fkwcs_Bizum' ) && class_exists( 'WFOCU_Gateway' ) ) {
	/**
	 * One click upsells for Bizum.
	 *
	 * Bizum has no Stripe.js confirm function of its own, so the shared offer script
	 * (which calls one by name) cannot be used: this class prints its own, built on
	 * stripe.confirmPayment(). Each upsell is a new payment the buyer approves in the
	 * banking app.
	 */
	class WFOCU_Plugin_Integration_Fkwcs_Bizum extends FKWCS_LocalGateway_Upsell {
		protected static $instance     = null;
		public $key                    = 'fkwcs_stripe_bizum';
		protected $payment_method_type = 'bizum';

		public static function get_instance() {
			if ( is_null( self::$instance ) ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		/**
		 * Phone number for the upsell payment, in E.164
		 *
		 * The order billing phone first, then the phone saved from the parent charge.
		 *
		 * @param WC_Order $order Parent order.
		 *
		 * @return string
		 */
		protected function get_upsell_phone( $order ) {
			$phone = $order->get_billing_phone();

			if ( empty( $phone ) ) {
				$phone = $order->get_meta( '_fkwcs_bizum_phone' );
			}

			if ( empty( $phone ) ) {
				$intent_meta = Helper::get_meta( $order, '_fkwcs_intent_id' );
				if ( ! empty( $intent_meta['id'] ) ) {
					try {
						$gateway  = $this->get_wc_gateway();
						$response = $gateway->get_client()->payment_intents( 'retrieve', array( $intent_meta['id'] ) );
						$intent   = $gateway->handle_client_response( $response );
						if ( $intent && ! empty( $intent->charges->data[0]->billing_details->phone ) ) {
							$phone = $intent->charges->data[0]->billing_details->phone;
							$order->update_meta_data( '_fkwcs_bizum_phone', $phone );
							$order->save();
						}
					} catch ( \Throwable $e ) {
						Helper::log( 'Error retrieving Bizum phone number from payment intent: ' . $e->getMessage() );
					}
				}
			}

			return Bizum::format_phone( $phone );
		}

		public function process_client_payment() {
			check_ajax_referer( 'wfocu_front_charge', 'nonce' );

			$get_current_offer      = WFOCU_Core()->data->get( 'current_offer' );
			$get_current_offer_meta = WFOCU_Core()->offers->get_offer_meta( $get_current_offer );
			WFOCU_Core()->data->set( '_offer_result', true );
			$posted_data = WFOCU_Core()->process_offer->parse_posted_data( $_POST ); //phpcs:ignore WordPress.Security.NonceVerification.Missing, FKWCS.CodeAnalysis.FKWCSSpecific.MissingCapabilityCheck, FKWCS.CodeAnalysis.FunnelBuilderSpecific.MissingCapabilityCheck -- Nonce verified above, processing the offer charge request

			if ( false === WFOCU_AJAX_Controller::validate_charge_request( $posted_data ) ) {
				wp_send_json(
					array(
						'result' => 'error',
					)
				);
			}

			WFOCU_Core()->process_offer->execute( $get_current_offer_meta );

			$offer_package = WFOCU_Core()->data->get( '_upsell_package' );
			WFOCU_Core()->data->set( 'upsell_package', $offer_package, 'gateway' );
			WFOCU_Core()->data->save( 'gateway' );

			$order = WFOCU_Core()->data->get_parent_order();

			try {
				$gateway = $this->get_wc_gateway();
				$gateway->validate_minimum_order_amount( $order );

				$phone = $this->get_upsell_phone( $order );
				if ( ! Bizum::is_valid_phone( $phone ) ) {
					throw new Exception( 'No valid phone number for the Bizum upsell on order ' . $order->get_id() );
				}

				$customer_id     = $gateway->get_customer_id( $order );
				$idempotency_key = $order->get_order_key() . time();

				$data = array(
					'amount'               => Helper::get_formatted_amount( $offer_package['total'] ),
					'currency'             => $gateway->get_currency(),
					/* translators: 1: Site name, 2: Order number, 3: Current offer name */
					'description'          => sprintf( __( '%1$s - Order %2$s - 1 click upsell: %3$s', 'funnelkit-stripe-woo-payment-gateway' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $order->get_order_number(), WFOCU_Core()->data->get( 'current_offer' ) ),
					'payment_method_types' => array( $this->payment_method_type ),
					'customer'             => $customer_id,
					'capture_method'       => 'automatic',
				);

				$amount_data = $gateway->add_amount_details(
					$order,
					$this->payment_method_type,
					array(
						'products' => isset( $offer_package['products'] ) ? $offer_package['products'] : array(),
						'total'    => isset( $offer_package['total'] ) ? $offer_package['total'] : null,
					),
					true
				);
				if ( ! empty( $amount_data ) ) {
					$data = array_merge( $data, $amount_data );
				}

				$args = apply_filters( 'fkwcs_payment_intent_data', $data, $order );
				unset( $args['application_fee_amount'], $args['application_fee'], $args['transfer_data'], $args['on_behalf_of'], $args['setup_future_usage'] );
				$args        = array(
					array( $args ),
					array( 'idempotency_key' => $idempotency_key ),
				);
				$response    = $gateway->get_client()->payment_intents( 'create', $args );
				$intent_data = $gateway->handle_client_response( $response );

				/* translators: 1: Payment method title, 2: Order ID, 3: Order total */
				Helper::log( sprintf( __( 'Begin processing payment with %1$s for order %2$s for the amount of %3$s', 'funnelkit-stripe-woo-payment-gateway' ), $order->get_payment_method_title(), $order->get_id(), $order->get_total() ) );
			} catch ( \Throwable $e ) {
				Helper::log( 'Bizum upsell charge could not start: ' . $e->getMessage() );
				$intent_data = false;
			}

			if ( empty( $intent_data ) ) {
				wp_send_json(
					array(
						'result'        => 'fail',
						'intent_secret' => '',
						'response'      => WFOCU_Core()->process_offer->_handle_upsell_charge( false ),
					)
				);
			}

			$output           = array(
				'order'     => $order->get_id(),
				'order_key' => $order->get_order_key(),
				'gateway'   => $this->key,
			);
			$verification_url = add_query_arg( $output, WC_AJAX::get_endpoint( 'wfocu_front_handle_fkwcs_upsell_verify_intent' ) );
			$verification_url = WFOCU_Core()->public->maybe_add_wfocu_session_param( $verification_url );
			$order->update_meta_data( '_fkwcs_localgateway_upsell_payment_intent', $intent_data['id'] );
			$order->save();
			$this->remember_offer_intent( $intent_data['id'] );

			wp_send_json(
				array(
					'result'         => 'success',
					'intent_secret'  => $intent_data->client_secret,
					'response'       => array( 'redirect_url' => $verification_url ),
					'payment_method' => array(
						'type'            => $this->payment_method_type,
						'billing_details' => array(
							'name'  => trim( $order->get_formatted_billing_full_name() ),
							'email' => $order->get_billing_email(),
							'phone' => $phone,
						),
					),
				)
			);
		}

		public function maybe_render_in_offer_transaction_scripts() {
			$order = WFOCU_Core()->data->get_current_order();

			if ( ! $order instanceof WC_Order ) {
				return;
			}

			if ( $this->get_key() !== $order->get_payment_method() ) {
				return;
			}
			// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Stripe.js loaded directly; cannot use wp_enqueue_script for cross-origin PCI scripts
			?>
			<script src="https://js.stripe.com/v3/?ver=3.0" data-cookieconsent="ignore"></script>
			<?php
			// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript
			?>

			<script>
				(function ($) {
					"use strict";

					function initializeStripePayment() {
						let wfocuStripe = Stripe('<?php echo esc_js( $this->get_wc_gateway()->get_client_key() ); ?>');
						let homeURL = '<?php echo esc_url( site_url() ); ?>';
						let ajax_link = '<?php echo esc_attr( $this->ajax_action() ); ?>';

						let wfocuStripeJS = {
							bucket: null,

							goTo: function (data, fallbackCode, delay) {
								setTimeout(() => {
									if (typeof data.response !== "undefined" && typeof data.response.redirect_url !== 'undefined') {
										window.location = data.response.redirect_url;
									} else if (typeof wfocu_vars.order_received_url !== 'undefined') {
										window.location = wfocu_vars.order_received_url + (fallbackCode ? '&ec=' + fallbackCode : '');
									}
								}, delay);
							},

							initCharge: function () {
								let getBucketData = this.bucket.getBucketSendData();
								let postData = $.extend(getBucketData, {action: ajax_link, 'fkwcs_gateway': '<?php echo esc_js( $this->get_key() ); ?>'});
								let action = $.post(wfocu_vars.wc_ajax_url.toString().replace('%%endpoint%%', ajax_link), postData);

								action.done(function (data) {
									if (data.result !== "success" || !data.intent_secret) {
										wfocuStripeJS.bucket.swal.show({'text': wfocu_vars.messages.offer_msg_pop_failure, 'type': 'warning'});
										wfocuStripeJS.goTo(data, 'fkwcs_stripe_error', 1500);
										return;
									}

									/** The verify endpoint decides the offer result from the intent status */
									wfocuStripe.confirmPayment({
										clientSecret: data.intent_secret,
										confirmParams: {
											payment_method_data: data.payment_method,
											return_url: homeURL + data.response.redirect_url,
										},
										redirect: 'if_required'
									}).then((result) => {
										if (result.error || !result.paymentIntent || 'succeeded' !== result.paymentIntent.status) {
											wfocuStripeJS.bucket.swal.show({'text': wfocu_vars.messages.offer_msg_pop_failure, 'type': 'warning'});
											wfocuStripeJS.goTo(data, 'bizum_failed', 2000);
											return;
										}
										wfocuStripeJS.bucket.swal.show({'text': wfocu_vars.messages.offer_success_message_pop, 'type': 'success'});
										wfocuStripeJS.goTo(data, '', 1500);
									}).catch(() => {
										wfocuStripeJS.bucket.swal.show({'text': wfocu_vars.messages.offer_msg_pop_failure, 'type': 'warning'});
										wfocuStripeJS.goTo(data, 'bizum_failed', 2000);
									});
								});

								action.fail(function () {
									wfocuStripeJS.bucket.swal.show({'text': wfocu_vars.messages.offer_msg_pop_failure, 'type': 'warning'});
									wfocuStripeJS.goTo({}, 'stripe_error', 1500);
								});
							}
						};

						$(document).off('wfocuBucketCreated.bizumStripe');
						$(document).off('wfocu_external.bizumStripe');
						$(document).off('wfocuBucketConfirmationRendered.bizumStripe');
						$(document).off('wfocuBucketLinksConverted.bizumStripe');
						$(document).on('wfocuBucketCreated.bizumStripe', function (e, Bucket) {
							wfocuStripeJS.bucket = Bucket;
						});
						$(document).on('wfocu_external.bizumStripe', function (e, Bucket) {
							if (0 !== Bucket.getTotal()) {
								wfocuStripeJS.bucket = Bucket;
								Bucket.inOfferTransaction = true;
								wfocuStripeJS.initCharge();
							}
						});
						$(document).on('wfocuBucketConfirmationRendered.bizumStripe', function (e, Bucket) {
							wfocuStripeJS.bucket = Bucket;
						});
						$(document).on('wfocuBucketLinksConverted.bizumStripe', function (e, Bucket) {
							wfocuStripeJS.bucket = Bucket;
						});
						window.wfocuStripeJS = wfocuStripeJS;
					}

					$(document).ready(function () {
						if (typeof Stripe !== 'undefined') {
							initializeStripePayment();
							window.fkwcsBizumStripeInitialized = true;
						}
					});

					$(window).on('load', function () {
						if (!window.fkwcsBizumStripeInitialized && typeof Stripe !== 'undefined') {
							initializeStripePayment();
							window.fkwcsBizumStripeInitialized = true;
						}
					});
				})(jQuery);
			</script>
			<?php
		}
	}

	WFOCU_Plugin_Integration_Fkwcs_Bizum::get_instance();
}
