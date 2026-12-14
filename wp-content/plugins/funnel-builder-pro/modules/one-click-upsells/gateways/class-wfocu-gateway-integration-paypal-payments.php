<?php
if ( ! class_exists( 'WFOCU_Gateway_Integration_PayPal_Payments' ) ) {
	/**
	 * Integration of PayPal Payments gateway with upsells
	 */
	#[AllowDynamicProperties]
	class WFOCU_Gateway_Integration_PayPal_Payments extends WFOCU_Gateway {
		protected $key            = 'ppcp-gateway';
		protected static $ins     = null;
		protected $container      = null;
		protected $payal_order_id = null;

		public function __construct() {
			parent::__construct();

			add_action( 'wfocu_footer_before_print_scripts', array( $this, 'maybe_render_in_offer_transaction_scripts' ), 999 );
			add_filter( 'wfocu_allow_ajax_actions_for_charge_setup', array( $this, 'allow_action' ) );
			/**
			 * Hook for PayPal Payments plugin when orders are created manually via wc_create_order()
			 * This hook fires specifically when PayPal creates orders in ApproveOrderEndpoint
			 *
			 * @see WooCommerce\PayPalCommerce\Button\Helper\WooCommerceOrderCreator::create_from_paypal_order()
			 */
			add_action( 'woocommerce_paypal_payments_woocommerce_order_created_from_cart', array( $this, 'maybe_decide_funnel_on_paypal_order' ), 99, 2 );
			$this->refund_supported = true;
		}

		public static function get_instance() {
			if ( null === self::$ins ) {
				self::$ins = new self();
			}

			return self::$ins;
		}

		public function maybe_render_in_offer_transaction_scripts() {
			$order = WFOCU_Core()->data->get_current_order();

			if ( ! $order instanceof WC_Order ) {
				return;
			}

			if ( $this->get_key() !== $order->get_payment_method() ) {
				return;
			}
			if ( ! $this->is_enabled() ) {
				return;
			}
			?>
			<script>
				(
					function ($) {
						"use strict";


						$(document).on('wfocu_external', function (e, Bucket) {

							/**
							 * Check if we need to mark inoffer transaction to prevent default behavior of page
							 */
							if (0 !== Bucket.getTotal()) {

								Bucket.inOfferTransaction = true;
								var getBucketData = Bucket.getBucketSendData();

								var postData = $.extend(getBucketData, {action: 'wfocu_front_handle_paypal_payments'});


								if (typeof wfocu_vars.wc_ajax_url !== "undefined") {
									var action = $.post(wfocu_vars.wc_ajax_url.toString().replace('%%endpoint%%', 'wfocu_front_handle_paypal_payments'), postData);

								} else {
									var action = $.post(wfocu_vars.ajax_url, postData);

								}

								action.done(function (data) {

									if (data.status === true) {
										window.location = data.redirect_url;
									} else {
										Bucket.swal.show({'text': wfocu_vars.messages.offer_msg_pop_failure, 'type': 'warning'});
										if (typeof data.redirect_url !== 'undefined') {
											window.location = data.redirect_url;
										} else if (typeof wfocu_vars.order_received_url !== 'undefined') {
											window.location = wfocu_vars.order_received_url + '&ec=ppec_token_not_found';
										}
									}

								});

								action.fail(function () {
									Bucket.swal.show({'text': wfocu_vars.messages.offer_msg_pop_failure, 'type': 'warning'});
									/** move to order received page */
									if (typeof wfocu_vars.order_received_url !== 'undefined') {

										window.location = wfocu_vars.order_received_url;

									}

								});

							}


						});


					})
				(jQuery);
			</script> 
			<?php
		}

		public function is_run_without_token() {
			return true;
		}


		/**
		 * Process the client order from the JS and try to create order using PayPal REST API
		 */
		public function process_client_order() {
			check_ajax_referer( 'wfocu_front_charge', 'nonce' );

			$get_current_offer      = WFOCU_Core()->data->get( 'current_offer' );
			$get_current_offer_meta = WFOCU_Core()->offers->get_offer_meta( $get_current_offer );
			WFOCU_Core()->data->set( '_offer_result', true );
			$posted_data = WFOCU_Core()->process_offer->parse_posted_data( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing , FunnelBuilder.CodeAnalysis.FunnelBuilderSpecific.MissingCapabilityCheck

			if ( true === WFOCU_AJAX_Controller::validate_charge_request( $posted_data ) ) {

				WFOCU_Core()->process_offer->execute( $get_current_offer_meta );
				$get_order = WFOCU_Core()->data->get_parent_order();

				$offer_package = WFOCU_Core()->data->get( '_upsell_package' );

				WFOCU_Core()->data->set( 'upsell_package', $offer_package, 'paypal' );
				WFOCU_Core()->data->save( 'paypal' );
				WFOCU_Core()->data->save();
				$data = array(
					'intent'              => 'CAPTURE',
					'purchase_units'      => $this->get_purchase_units( $get_order, $offer_package ),
					'application_context' => array(
						'user_action'  => 'CONTINUE',
						'landing_page' => 'NO_PREFERENCE',
						'brand_name'   => html_entity_decode( get_bloginfo( 'name' ), ENT_NOQUOTES, 'UTF-8' ),
						'return_url'   => add_query_arg( array( 'wfocu-si' => WFOCU_Core()->data->get_transient_key() ), WC()->api_request_url( 'wfocu_paypal_payments' ) ),
						'cancel_url'   => add_query_arg( array( 'wfocu-si' => WFOCU_Core()->data->get_transient_key() ), WFOCU_Core()->public->get_the_upsell_url( WFOCU_Core()->data->get_current_offer() ) ),

					),
					'payment_method'      => array(
						'payee_preferred' => 'UNRESTRICTED',
						'payer_selected'  => 'PAYPAL',
					),
					'payment_instruction' => array(
						'disbursement_mode' => 'INSTANT',

					),

				);
				WFOCU_Core()->log->log( 'Order: #' . $get_order->get_id() . ' paypal args: ' . wp_json_encode( $data ) );
				$arguments = apply_filters(
					'wfocu_ppcp_gateway_process_client_order_api_args',
					array(
						'method'  => 'POST',
						'headers' => array(
							'Content-Type'  => 'application/json',
							'Authorization' => 'Bearer ' . $this->get_bearer( $get_order ),
							'PayPal-Partner-Attribution-Id' => 'BWF_PPCP',
						),
						'body'    => $data,
						'timeout' => 30,
					),
					$get_order,
					$posted_data,
					$offer_package
				);

				$arguments['body'] = wp_json_encode( $arguments['body'] );
				WFOCU_Core()->log->log( 'Order: #' . $get_order->get_id() . ' paypal args: ' . wp_json_encode( $arguments ) );

				$payment_env = $get_order->get_meta( '_ppcp_paypal_payment_mode' );
				// Refer https://developer.paypal.com/docs/api/orders/v2/ documentation to generate create order endpoint.
				$url = $this->get_api_base( $payment_env ) . 'v2/checkout/orders';

				$ppcp_resp = wp_remote_get( $url, $arguments ); //phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions
				if ( is_wp_error( $ppcp_resp ) ) {

					$data = WFOCU_Core()->process_offer->_handle_upsell_charge( false );

					$json_response = array(
						'status'       => false,
						'redirect_url' => $data['redirect_url'],
					);

					WFOCU_Core()->log->log( 'Order #' . WFOCU_WC_Compatibility::get_order_id( $get_order ) . ': Unable to create paypal Order refer error below' . print_r( $ppcp_resp, true ) );  // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

					wp_send_json( $json_response );

				} else {

					$retrived_body = wp_remote_retrieve_body( $ppcp_resp );

					$response = json_decode( $retrived_body );

					/*
					 * The call to Orders API to create or initiate a charge using a PayPal account as the payment source results in a PAYER_ACTION_REQUIRED contingency.
					 * Once the buyer has identified their PayPal account, authenticated, and been redirected
					 */
					if ( 'CREATED' === $response->status || 'PAYER_ACTION_REQUIRED' === $response->status ) {

						$approve_link = $response->links[1]->href;

						// Update Order Created ID (PayPal Order ID) in the order.
						$get_order->update_meta_data( 'wfocu_ppcp_order_current', $response->id );
						$get_order->save();

						WFOCU_Core()->log->log( 'Order #' . WFOCU_WC_Compatibility::get_order_id( $get_order ) . ': PayPal Order successfully created' );  // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

						$json_response = array(
							'status'       => true,
							'redirect_url' => $approve_link,
						);

					} else {
						$data = WFOCU_Core()->process_offer->_handle_upsell_charge( false );

						$json_response = array(
							'status'       => false,
							'redirect_url' => $data['redirect_url'],
						);

						WFOCU_Core()->log->log( 'Order #' . WFOCU_WC_Compatibility::get_order_id( $get_order ) . ': Unable to create paypal Order refer error below' . print_r( $ppcp_resp, true ) );  // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

						wp_send_json( $json_response );
					}
				}

				wp_send_json( $json_response );

			}
		}

		/**
		 * Retrieves token for payment.
		 *
		 * @param object $order order details.
		 *
		 * @return string
		 */
		public function get_bearer( $order ) {

			$token = '';

			/**        $bearer = get_option( '_transient_ppcp-paypal-bearerppcp-bearer' );
			 *
			 * if ( ! empty( $bearer ) )   {
			 * $bearer = json_decode( $bearer );
			 * $token  = $bearer->access_token;
			 * } */

			// Generate new token if token does not exists.
			if ( empty( $token ) ) {
				$payment_env   = $order->get_meta( '_ppcp_paypal_payment_mode' );
				$ppcp_settings = $this->get_paypal_options();
				if ( function_exists( 'WFOCU_Core' ) && isset( WFOCU_Core()->log ) ) {
					WFOCU_Core()->log->log(
						'PayPal get_bearer ppcp_settings: ' . print_r( $ppcp_settings, true ) // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
					);
				}
				if ( ! isset( $ppcp_settings['client_id'] ) || empty( $ppcp_settings['client_id'] ) || ! isset( $ppcp_settings['client_secret'] ) || empty( $ppcp_settings['client_secret'] ) ) {
					$ppcp_settings = $this->get_paypal_settings();
				}

				if ( function_exists( 'WFOCU_Core' ) && isset( WFOCU_Core()->log ) ) {
					WFOCU_Core()->log->log(
						'PayPal get_bearer ppcp_settings: ' . print_r( $ppcp_settings, true ) // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
					);
				}
				$client_id  = $ppcp_settings['client_id'];
				$secret_key = $ppcp_settings['client_secret'];
				$url        = $this->get_api_base( $payment_env ) . 'v1/oauth2/token?grant_type=client_credentials';
				$args       = array(
					'method'  => 'POST',
					'timeout' => 30,
					'headers' => array(
						// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
						'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $secret_key ),
					),
				);

				$response = wp_remote_get( $url, $args ); //phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions
				if ( function_exists( 'WFOCU_Core' ) && isset( WFOCU_Core()->log ) ) {
					WFOCU_Core()->log->log(
						'PayPal get_bearer response: ' . print_r( $response, true ) // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
					);
				}

				if ( ! is_wp_error( $response ) ) {
					$res_body = json_decode( $response['body'] );
					$token    = $res_body->access_token;
				}
			}

			return $token;
		}
		/**
		 * Retrieve a PayPal option by key, checking both get_paypal_settings and get_paypal_options.
		 *
		 * @param string $key The option key to retrieve.
		 * @return mixed|null The option value if found, or null.
		 */
		public function get_paypal_option_by_key( $key ) {
			$value = null;

			// Check new/authoritative store first (woocommerce-ppcp-data-common) to match get_bearer() resolution order
			if ( method_exists( $this, 'get_paypal_options' ) ) {
				$options = $this->get_paypal_options();
				if ( is_array( $options ) && array_key_exists( $key, $options ) && ! empty( $options[ $key ] ) ) {
					$value = $options[ $key ];
				}
			}

			if ( null === $value && method_exists( $this, 'get_paypal_settings' ) ) {
				$settings = $this->get_paypal_settings();
				if ( is_array( $settings ) && array_key_exists( $key, $settings ) && ! empty( $settings[ $key ] ) ) {
					$value = $settings[ $key ];
				}
			}

			return $value;
		}


		/**
		 * Create purchase unite for create order.
		 *
		 * @param WC_Order $order WC Order.
		 * @param array    $offer_product upsell/downsell product.
		 * @param object   $args Posted and payment gateway setting data.
		 *
		 * @return array $purchase_unit.
		 */
		public function get_purchase_units( $order, $package ) {

			$prefix       = $this->get_paypal_option_by_key( 'prefix' );
			$order_number = $this->get_order_number( $order );
			$invoice_id   = $prefix . '-wfocu-' . $order_number;

			/**
			 * Filter the invoice ID for PayPal Payments gateway.
			 *
			 * @param string $invoice_id The invoice ID.
			 * @param WC_Order $order The WooCommerce order object.
			 * @param string $prefix The invoice prefix from PayPal settings.
			 *
			 * @since 1.0.0
			 */
			$invoice_id = apply_filters( 'wfocu_ppcp_gateway_invoice_id', $invoice_id, $order, $prefix );

			// Get breakdown first to calculate the correct total
			$breakdown = $this->get_item_breakdown( $order, $package );

			// Calculate total from breakdown components to ensure accuracy
			$calculated_total  = 0;
			$calculated_total += (float) $breakdown['item_total']['value'];
			$calculated_total += (float) $breakdown['tax_total']['value'];

			// Add shipping if present
			if ( isset( $breakdown['shipping'] ) ) {
				$calculated_total += (float) $breakdown['shipping']['value'];
			}

			// Subtract shipping discount if present
			if ( isset( $breakdown['shipping_discount'] ) ) {
				$calculated_total -= (float) $breakdown['shipping_discount']['value'];
			}

			// Use the calculated total to ensure PayPal validation passes
			$total_amount = $this->round( $calculated_total );

			// If there's a significant discrepancy, adjust the breakdown to match package total
			$package_total = $this->round( $package['total'] );
			$discrepancy   = abs( $total_amount - $package_total );

			if ( $discrepancy > 0.01 ) { // Allow for small rounding differences
				// Adjust tax to match the package total
				$tax_adjustment = $package_total - $calculated_total;
				$new_tax        = (float) $breakdown['tax_total']['value'] + $tax_adjustment;

				if ( $new_tax >= 0 ) {
					$breakdown['tax_total']['value'] = (string) $this->round( $new_tax );
					$total_amount                    = $package_total;
					WFOCU_Core()->log->log( "PayPal amount adjusted - Tax adjusted by: {$tax_adjustment}, New tax: {$breakdown['tax_total']['value']}, Final total: {$total_amount}" );
				}
			}

			// Log the calculation for debugging
			WFOCU_Core()->log->log( "PayPal amount calculation - Item total: {$breakdown['item_total']['value']}, Tax total: {$breakdown['tax_total']['value']}, Calculated total: {$total_amount}, Original package total: {$package['total']}" );

			$purchase_unit = array(
				'reference_id' => 'default',
				'amount'       => array(
					'currency_code' => $order->get_currency(),
					'value'         => (string) $total_amount,
					'breakdown'     => $breakdown,
				),
				'description'  => __( 'Special offer OTO', 'woocommerce-one-click-upsells' ), // phpcs:ignore
				'items'        => $this->add_offer_item_data( $order, $package ),
				'payee'        => array(
					'email_address' => $this->get_paypal_option_by_key( 'merchant_email' ),
					'merchant_id'   => $this->get_paypal_option_by_key( 'merchant_id' ),
				),
				'shipping'     => array(
					'name' => array(
						'full_name' => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
					),
				),
				'custom_id'    => $invoice_id,
				'invoice_id'   => $invoice_id,
			);

			return array( $purchase_unit );
		}

		/**
		 * Create breakdown for item amount.
		 *
		 * @param WC_Order $order WC Order.
		 * @param array    $offer_product upsell/downsell product.
		 *
		 * @return array $breakdown item amount breakdown.
		 */
		public function get_item_breakdown( $order, $offer_package ) {

			$breakdown      = array();
			$order_subtotal = 0.00;

			// Calculate item total from individual product prices
			foreach ( $offer_package['products'] as $item ) {
				$order_subtotal += $item['price'];
			}

			$breakdown['item_total'] = array(
				'currency_code' => $order->get_currency(),
				'value'         => (string) $this->round( $order_subtotal ),
			);

			// Calculate tax more accurately
			$tax_amount = 0;
			if ( isset( $offer_package['taxes'] ) && ! empty( $offer_package['taxes'] ) ) {
				$tax_amount = $this->validate_tax( $offer_package );
			}

			$breakdown['tax_total'] = array(
				'currency_code' => $order->get_currency(),
				'value'         => (string) $this->round( $tax_amount ),
			);

			// Handle shipping
			if ( ( isset( $offer_package['shipping'] ) && isset( $offer_package['shipping']['diff'] ) ) ) {
				/**
				 * It means we have shipping to pass
				 */
				$shipping_cost = $offer_package['shipping']['diff']['cost'];

				if ( 0 <= $shipping_cost ) {
					if ( ! empty( $shipping_cost ) && 0 < $shipping_cost ) {
						$breakdown['shipping'] = array(
							'currency_code' => $order->get_currency(),
							'value'         => (string) $this->round( $shipping_cost ),
						);
					}
				} else {
					// Negative shipping cost means discount
					$breakdown['shipping_discount'] = array(
						'currency_code' => $order->get_currency(),
						'value'         => (string) $this->round( abs( $shipping_cost ) ),
					);
					$breakdown['shipping']          = array(
						'currency_code' => $order->get_currency(),
						'value'         => '0.00',
					);
				}
			}

			return $breakdown;
		}

		public function allow_action( $actions ) {
			array_push( $actions, 'wfocu_front_handle_paypal_payments' );

			return $actions;
		}

		/**
		 * Add product's item data.
		 *
		 * @param object $order WC Order.
		 * @param array  $offer_product upsell/downsell product.
		 *
		 * @return array $offer_items item data.
		 */
		public function add_offer_item_data( $order, $offer_package ) {

			$order_items = array();
			foreach ( $offer_package['products'] as $item ) {

				$product = $item['data'];

				try {
					$title = $product->get_title();
					if ( strlen( $title ) > 127 ) {
						$title = substr( $title, 0, 124 ) . '...';
					}
					$order_items[] = array(
						'name'        => $title,
						'unit_amount' => array(
							'currency_code' => $order->get_currency(),
							'value'         => (string) $this->round( $item['price'] ),
						),
						'quantity'    => 1,
						'description' => $this->get_item_description( $product ),
					);
				} catch ( Throwable $e ) {
					WFOCU_Core()->log->log( 'Error processing product data in PayPal payments gateway: ' . $e->getMessage() );
					continue;
				}
			}

			return $order_items;
		}

		/**
		 * Helper method to return the item description, which is composed of item
		 * meta flattened into a comma-separated string, if available. Otherwise the
		 * product SKU is included.
		 *
		 * The description is automatically truncated to the 127 char limit.
		 *
		 * @param array       $item cart or order item
		 * @param \WC_Product $product product data
		 *
		 * @return string
		 * @since 2.0
		 */
		private function get_item_description( $product_or_str ) {

			if ( is_string( $product_or_str ) ) {
				$str = $product_or_str;
			} else {
				$str = $product_or_str->get_short_description();
			}
			$item_desc = wp_strip_all_tags( wp_specialchars_decode( wp_staticize_emoji( $str ) ) );
			$item_desc = preg_replace( '/[\x00-\x1F\x80-\xFF]/', '', $item_desc );
			$item_desc = str_replace( "\n", ', ', rtrim( $item_desc ) );
			if ( strlen( $item_desc ) > 127 ) {
				$item_desc = substr( $item_desc, 0, 124 ) . '...';
			}

			return html_entity_decode( $item_desc, ENT_NOQUOTES, 'UTF-8' );
		}

		/**
		 * Round a float
		 *
		 * @param float $number
		 * @param int   $precision Optional. The number of decimal digits to round to.
		 *
		 * @since 2.0.9
		 */
		private function round( $number, $precision = 2 ) {
			return round( (float) $number, $precision );
		}

		/**
		 * Handle API calls
		 * 1. customer return after payment
		 */
		public function handle_api_calls() {
			if ( false === WFOCU_Core()->data->has_valid_session() ) {
				return;
			}
			/**
			 * Setting up necessary data for this api call
			 */
			add_filter( 'wfocu_valid_state_for_data_setup', '__return_true' );
			WFOCU_Core()->template_loader->set_offer_id( WFOCU_Core()->data->get_current_offer() );

			WFOCU_Core()->template_loader->maybe_setup_offer();

			$get_order = WFOCU_Core()->data->get_parent_order();

			if ( ! $get_order instanceof WC_Order ) {
				return;
			}

			$paypal_order_id = $get_order->get_meta( 'wfocu_ppcp_order_current' );

			/**
			 * The buyer can open this return address more than once (for example the "click here if you are not
			 * redirected" link on the PayPal page). A PayPal order that was already captured and processed must not
			 * be captured or turned into another order again: only send the buyer on.
			 */
			$captured_orders = $get_order->get_meta( 'wfocu_ppcp_captured_orders' );
			$captured_orders = is_array( $captured_orders ) ? $captured_orders : array();
			if ( ! empty( $paypal_order_id ) && in_array( $paypal_order_id, $captured_orders, true ) ) {
				WFOCU_Core()->log->log( 'Order #' . WFOCU_WC_Compatibility::get_order_id( $get_order ) . ': PayPal return link opened again for PayPal order ' . $paypal_order_id . ', redirecting without capturing' );
				$current_offer = WFOCU_Core()->data->get_current_offer();
				// Without a current offer the funnel has ended: go to the order received page without firing the funnel ended event again.
				wp_redirect( empty( $current_offer ) ? WFOCU_Core()->public->get_clean_order_received_url( false ) : WFOCU_Core()->public->get_the_upsell_url( $current_offer ) );
				exit;
			}

			// Remember this PayPal order before capturing, so an overlapping open of the return link is stopped too. Undone below if the capture fails.
			$forget_capture = function () use ( $get_order, $captured_orders ) {
				$get_order->update_meta_data( 'wfocu_ppcp_captured_orders', $captured_orders );
				$get_order->save_meta_data();
			};
			if ( ! empty( $paypal_order_id ) ) {
				$get_order->update_meta_data( 'wfocu_ppcp_captured_orders', array_merge( $captured_orders, array( $paypal_order_id ) ) );
				$get_order->save_meta_data();
			}

			$token           = $this->get_bearer( $get_order );
			$environment     = $get_order->get_meta( '_ppcp_paypal_payment_mode' );
			$capture_args    = array(
				'method'  => 'POST',
				'timeout' => 30,
				'headers' => array(
					'Authorization'                 => 'Bearer ' . $token,
					'Content-Type'                  => 'application/json',
					'Prefer'                        => 'return=representation',
					'PayPal-Partner-Attribution-Id' => 'BWF_PPCP',
				),
			);

			$capture_url = $this->get_api_base( $environment ) . 'v2/checkout/orders/' . $paypal_order_id . '/capture';

			$captured_resp = wp_remote_get( $capture_url, $capture_args ); //phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions

			$existing_package = WFOCU_Core()->data->get( 'upsell_package', '', 'paypal' );
			WFOCU_Core()->data->set( '_upsell_package', $existing_package );

			if ( is_wp_error( $captured_resp ) ) {

				$forget_capture();
				$data = WFOCU_Core()->process_offer->_handle_upsell_charge( false );
				WFOCU_Core()->log->log( 'Order #' . WFOCU_WC_Compatibility::get_order_id( $get_order ) . ': Unable to capture paypal Order refer error below' . print_r( $captured_resp, true ) );  // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

				if ( isset( $data->details ) && is_array( $data->details ) && ! empty( $data->details[0]->issue ) ) {
					$this->handle_api_error( esc_attr__( 'Offer payment failed. Reason: ' . $data->details[0]->description, 'woofunnels-upstroke-one-click-upsell' ), '', $get_order ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
				}
			} else {

				$retrived_body = wp_remote_retrieve_body( $captured_resp );

				$resp_body = json_decode( $retrived_body );

				if ( isset( $resp_body->status ) && 'COMPLETED' === $resp_body->status ) {
					if ( isset( $resp_body->payment_source->paypal->attributes->vault->id ) && isset( $resp_body->payment_source->paypal->attributes->vault->status ) && in_array( $resp_body->payment_source->paypal->attributes->vault->status, array( 'CREATED', 'VAULTED' ), true ) ) {
						/*
						 * Successfully created vault token
						 * This token can be used in subsequent transactions to charge the buyer's PayPal account, than requiring them to identify and log in for every purchase.
						 */
						$txn_id = $resp_body->purchase_units[0]->payments->captures[0]->id;

						$get_order->update_meta_data( 'wfocu_ppcp_renewal_payment_token', $resp_body->payment_source->paypal->attributes->vault->id );
						$get_order->save_meta_data();
						WFOCU_Core()->log->log( 'Order #' . WFOCU_WC_Compatibility::get_order_id( $get_order ) . ': vault token created' );  // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

					} else {
						$txn_id = $resp_body->purchase_units[0]->payments->captures[0]->id;

						/**
						 * Vault was requested but PayPal returned no token yet (status APPROVED), reuse the token vaulted at checkout for renewals
						 */
						if ( isset( $resp_body->payment_source->paypal->attributes->vault ) && empty( $get_order->get_meta( 'wfocu_ppcp_renewal_payment_token' ) ) ) {
							$checkout_vault_id = $this->get_checkout_vault_id( $get_order, $token, $environment );
							if ( ! empty( $checkout_vault_id ) ) {
								$get_order->update_meta_data( 'wfocu_ppcp_renewal_payment_token', $checkout_vault_id );
								$get_order->save_meta_data();
								WFOCU_Core()->log->log( 'Order #' . WFOCU_WC_Compatibility::get_order_id( $get_order ) . ': vault token taken from checkout PayPal order' );
							}
						}
					}

					// Extract and store PayPal fees from the capture response.
					$this->update_paypal_fees( $get_order, $resp_body );

					WFOCU_Core()->data->set( '_transaction_id', $txn_id );
					add_action( 'wfocu_db_event_row_created_' . WFOCU_DB_Track::OFFER_ACCEPTED_ACTION_ID, array( $this, 'add_order_id_as_meta' ) );
					add_action( 'wfocu_offer_new_order_created_' . $this->get_key(), array( $this, 'add_paypal_meta_in_new_order' ), 10, 2 );
					add_action( 'wfocu_offer_new_order_created_' . $this->get_key(), array( $this, 'add_paypal_payouts_to_order' ), 10, 1 );

					$this->payal_order_id = $paypal_order_id;
					$data                 = WFOCU_Core()->process_offer->_handle_upsell_charge( true );

				} elseif ( isset( $resp_body->details ) && is_array( $resp_body->details ) && ( 'ORDER_ALREADY_CAPTURED' === $resp_body->details[0]->issue ) ) {
					$get_offer            = WFOCU_Core()->offers->get_the_next_offer();
					$data                 = array();
					$data['redirect_url'] = WFOCU_Core()->public->get_the_upsell_url( $get_offer );

				} else {
					$forget_capture();
					$data = WFOCU_Core()->process_offer->_handle_upsell_charge( false );
					WFOCU_Core()->log->log( 'Order #' . WFOCU_WC_Compatibility::get_order_id( $get_order ) . ': Unable to capture paypal Order refer error below' . print_r( $resp_body, true ) );  // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

					if ( isset( $data->details ) && is_array( $data->details ) && ! empty( $data->details[0]->issue ) ) {
						$this->handle_api_error( esc_attr__( 'Offer payment failed. Reason: ' . $data->details[0]->description, 'woofunnels-upstroke-one-click-upsell' ), '', $get_order ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
					}
				}
			}

			wp_redirect( $data['redirect_url'] );
			exit;
		}

		public function get_api_base( $mode ) {
			$live_url    = 'https://api-m.paypal.com/';
			$sandbox_url = 'https://api-m.sandbox.paypal.com/';

			// If mode is provided, return URL based on mode
			if ( ! empty( $mode ) ) {
				return ( 'live' === $mode ) ? $live_url : $sandbox_url;
			}

			// Check primary settings
			$ppcp_settings = $this->get_paypal_settings();
			if ( is_array( $ppcp_settings ) && count( $ppcp_settings ) > 0 && isset( $ppcp_settings['sandbox_on'] ) ) {
				return ( true !== $ppcp_settings['sandbox_on'] ) ? $live_url : $sandbox_url;
			}

			// Check secondary settings
			$ppcp_settings = $this->get_paypal_options();
			if ( is_array( $ppcp_settings ) && count( $ppcp_settings ) > 0 && isset( $ppcp_settings['sandbox_on'] ) ) {
				return ( true !== $ppcp_settings['sandbox_on'] ) ? $live_url : $sandbox_url;
			}

			// Default to live URL if no settings found
			return $live_url;
		}

		public function add_order_id_as_meta( $event ) {
			if ( ! empty( $this->payal_order_id ) ) {
				WFOCU_Core()->track->add_meta( $event, '_paypal_order_id', $this->payal_order_id );
			}
		}

		public function add_paypal_meta_in_new_order( $get_order ) {
			if ( ! empty( $this->payal_order_id ) ) {
				$get_order->update_meta_data( '_ppcp_paypal_order_id', $this->payal_order_id );
				$get_order->update_meta_data( '_ppcp_paypal_intent', 'CAPTURE' );
				$get_order->save_meta_data();
			}
		}

		/**
		 * Get the PayPal vault token created during checkout for the parent order.
		 *
		 * @param WC_Order $order The parent order.
		 * @param string   $token Bearer token.
		 * @param string   $environment Payment mode.
		 *
		 * @return string
		 */
		public function get_checkout_vault_id( $order, $token, $environment ) {
			$checkout_paypal_order_id = $order->get_meta( '_ppcp_paypal_order_id' );
			if ( empty( $checkout_paypal_order_id ) ) {
				return '';
			}

			$response = wp_remote_get( $this->get_api_base( $environment ) . 'v2/checkout/orders/' . $checkout_paypal_order_id, array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
			) );
			if ( is_wp_error( $response ) ) {
				return '';
			}

			$body = json_decode( wp_remote_retrieve_body( $response ) );

			return isset( $body->payment_source->paypal->attributes->vault->id ) ? $body->payment_source->paypal->attributes->vault->id : '';
		}

		/**
		 * Extract and store PayPal fees from the capture response.
		 *
		 * @param WC_Order $order The WooCommerce order.
		 * @param object   $resp_body The PayPal capture response.
		 *
		 * @return void
		 */
		public function update_paypal_fees( $order, $resp_body ) {
			try {
				// Get the capture from the response.
				if ( ! isset( $resp_body->purchase_units[0]->payments->captures[0] ) ) {
					return;
				}

				$capture = $resp_body->purchase_units[0]->payments->captures[0];

				// Check if seller_receivable_breakdown exists.
				if ( ! isset( $capture->seller_receivable_breakdown ) ) {
					return;
				}

				$breakdown = $capture->seller_receivable_breakdown;

				$fees_data = array();

				// Extract PayPal fee.
				if ( isset( $breakdown->paypal_fee ) ) {
					$fees_data['paypal_fee'] = array(
						'value'         => $breakdown->paypal_fee->value,
						'currency_code' => $breakdown->paypal_fee->currency_code,
					);
				}

				// Extract net amount (payout).
				if ( isset( $breakdown->net_amount ) ) {
					$fees_data['net_amount'] = array(
						'value'         => $breakdown->net_amount->value,
						'currency_code' => $breakdown->net_amount->currency_code,
					);
				}

				// Extract gross amount.
				if ( isset( $breakdown->gross_amount ) ) {
					$fees_data['gross_amount'] = array(
						'value'         => $breakdown->gross_amount->value,
						'currency_code' => $breakdown->gross_amount->currency_code,
					);
				}

				if ( ! empty( $fees_data ) ) {
					// Store fees data in WFOCU data store for later use.
					WFOCU_Core()->data->set( 'wfocu_ppcp_fees', $fees_data );

					// Get existing fees from order if batching is enabled.
					$order_behavior = WFOCU_Core()->funnels->get_funnel_option( 'order_behavior' );
					$is_batching_on = ( 'batching' === $order_behavior );

					if ( $is_batching_on ) {
						$existing_fees = $order->get_meta( '_ppcp_paypal_fees' );

						if ( is_array( $existing_fees ) && ! empty( $existing_fees ) ) {
							// Add upsell fees to existing fees.
							if ( isset( $existing_fees['paypal_fee'] ) && isset( $fees_data['paypal_fee'] ) ) {
								$fees_data['paypal_fee']['value'] = (string) ( (float) $existing_fees['paypal_fee']['value'] + (float) $fees_data['paypal_fee']['value'] );
							}
							if ( isset( $existing_fees['net_amount'] ) && isset( $fees_data['net_amount'] ) ) {
								$fees_data['net_amount']['value'] = (string) ( (float) $existing_fees['net_amount']['value'] + (float) $fees_data['net_amount']['value'] );
							}
							if ( isset( $existing_fees['gross_amount'] ) && isset( $fees_data['gross_amount'] ) ) {
								$fees_data['gross_amount']['value'] = (string) ( (float) $existing_fees['gross_amount']['value'] + (float) $fees_data['gross_amount']['value'] );
							}
						}

						// Update the order meta with combined fees.
						$order->update_meta_data( '_ppcp_paypal_fees', $fees_data );
						$order->save_meta_data();
					}

					WFOCU_Core()->log->log( 'Order #' . WFOCU_WC_Compatibility::get_order_id( $order ) . ': PayPal fees extracted - ' . wp_json_encode( $fees_data ) );
				}
			} catch ( Throwable $e ) {
				WFOCU_Core()->log->log( 'Order #' . WFOCU_WC_Compatibility::get_order_id( $order ) . ': Error extracting PayPal fees - ' . $e->getMessage() );
			}
		}

		/**
		 * Add PayPal payouts to new upsell order.
		 *
		 * @param WC_Order $order The new upsell order.
		 *
		 * @return void
		 */
		public function add_paypal_payouts_to_order( $order ) {
			try {
				$fees_data = WFOCU_Core()->data->get( 'wfocu_ppcp_fees' );

				if ( empty( $fees_data ) || ! is_array( $fees_data ) ) {
					return;
				}

				// Update the new order with PayPal fees.
				$order->update_meta_data( '_ppcp_paypal_fees', $fees_data );
				$order->save_meta_data();

				WFOCU_Core()->log->log( 'Upsell Order #' . WFOCU_WC_Compatibility::get_order_id( $order ) . ': PayPal fees added - ' . wp_json_encode( $fees_data ) );
			} catch ( Throwable $e ) {
				WFOCU_Core()->log->log( 'Upsell Order #' . WFOCU_WC_Compatibility::get_order_id( $order ) . ': Error adding PayPal fees - ' . $e->getMessage() );
			}
		}

		/**
		 * Handling refund offer request
		 *
		 * @param $order
		 *
		 * @return bool
		 */
		public function process_refund_offer( $order ) {

			$refund_data = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing , FunnelBuilder.CodeAnalysis.FunnelBuilderSpecific.MissingCapabilityCheck
			$order_id    = WFOCU_WC_Compatibility::get_order_id( $order );
			$amount      = isset( $refund_data['amt'] ) ? $refund_data['amt'] : '';
			$event_id    = isset( $refund_data['event_id'] ) ? $refund_data['event_id'] : '';
			$txn_id      = isset( $refund_data['txn_id'] ) ? $refund_data['txn_id'] : '';
			$response    = false;

			if ( ! empty( $event_id ) && ! empty( $order_id ) && ! empty( $txn_id ) ) {
				if ( ! is_null( $amount ) ) {
					$environment = $order->get_meta( '_ppcp_paypal_payment_mode' );
					$api_url     = $this->get_api_base( $environment ) . 'v2/payments/captures/' . $txn_id . '/refund';

					$data      = array(
						'amount' => array(
							'currency_code' => $order->get_currency(),
							'value'         => (string) $this->round( $amount ),
						),
					);
					$arguments = array(
						'method'  => 'POST',
						'headers' => array(
							'Content-Type'  => 'application/json',
							'Authorization' => 'Bearer ' . $this->get_bearer( $order ),
							'PayPal-Partner-Attribution-Id' => 'BWF_PPCP',
						),
						'body'    => wp_json_encode( $data ),
					);
					$resp      = wp_remote_post( $api_url, $arguments );
					if ( is_wp_error( $resp ) ) {
						return false;
					}

					$retrived_body = wp_remote_retrieve_body( $resp );

					$resp_body = json_decode( $retrived_body );
					if ( isset( $resp_body->status ) && 'COMPLETED' === $resp_body->status ) {
						return $resp_body->id;
					}
				}
			}

			return $response;
		}

		/**
		 * validate tax amount some time total of items and tax amount mismatch
		 *
		 * @param $offer_package
		 *
		 * @return float|int
		 */
		public function validate_tax( $offer_package ) {
			$tax = $this->round( $offer_package['taxes'] );

			$total_amount = (float) $offer_package['total'];
			$shipping     = ( isset( $offer_package['shipping'] ) && isset( $offer_package['shipping']['diff'] ) ) ? (float) $offer_package['shipping']['diff']['cost'] : 0;

			$item_total = 0;
			foreach ( $offer_package['products'] as $item ) {
				$item_total += $this->round( $item['price'] );
			}

			// Calculate expected total: item_total + tax + shipping
			$expected_total = $item_total + $tax + $shipping;

			// If totals match, return the tax as is
			if ( $this->round( $total_amount ) === $this->round( $expected_total ) ) {
				return $tax;
			}

			// If there's a discrepancy, adjust tax to match the total
			$tax_adjustment = $total_amount - $expected_total;
			$adjusted_tax   = $tax + $tax_adjustment;

			// Ensure tax is not negative
			if ( $adjusted_tax < 0 ) {
				return $this->round( 0 );
			}

			return $this->round( $adjusted_tax );
		}

		public function get_paypal_settings() {
			return get_option( 'woocommerce-ppcp-settings' );
		}

		public function get_paypal_options() {
			return get_option( 'woocommerce-ppcp-data-common' );
		}

		/**
		 * Handles funnel decision for PayPal Payments plugin when orders are created manually.
		 * This hook fires when PayPal creates orders via WooCommerceOrderCreator::create_from_paypal_order()
		 *
		 * @param WC_Order $wc_order WooCommerce order object.
		 * @param WC_Cart  $wc_cart WooCommerce cart object.
		 */
		public function maybe_decide_funnel_on_paypal_order( $wc_order, $wc_cart ) {
			// Prevent duplicate execution if already processed via woocommerce_checkout_order_processed.
			if ( did_action( 'woocommerce_checkout_order_processed' ) ) {
				return;
			}

			if ( ! $wc_order instanceof WC_Order ) {
				return;
			}

			// Skip if this is an upsell order (has a parent order).
			$parent_order_id = $wc_order->get_meta( '_wfocu_parent_order' );
			if ( ! empty( $parent_order_id ) ) {
				return;
			}

			// Only process if this is a PayPal Payments order.
			if ( $this->get_key() !== $wc_order->get_payment_method() ) {
				return;
			}

			$order_id = $wc_order->get_id();

			// Extract posted data from order object for rule matching.
			$posted_data = array(
				'billing_first_name' => $wc_order->get_billing_first_name(),
				'billing_last_name'  => $wc_order->get_billing_last_name(),
				'billing_email'      => $wc_order->get_billing_email(),
				'billing_phone'      => $wc_order->get_billing_phone(),
				'billing_country'    => $wc_order->get_billing_country(),
				'billing_state'      => $wc_order->get_billing_state(),
				'billing_city'       => $wc_order->get_billing_city(),
				'billing_postcode'   => $wc_order->get_billing_postcode(),
				'billing_address_1'  => $wc_order->get_billing_address_1(),
				'billing_address_2'  => $wc_order->get_billing_address_2(),
			);

			// Call the public method to decide funnel.
			if ( method_exists( WFOCU_Public::get_instance(), 'maybe_decide_funnel_on_order' ) ) {
				WFOCU_Public::get_instance()->maybe_decide_funnel_on_order( $order_id, $posted_data );
			}
		}
	}

	WFOCU_Gateway_Integration_PayPal_Payments::get_instance();


}
