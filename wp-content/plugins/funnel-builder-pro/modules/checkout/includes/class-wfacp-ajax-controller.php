<?php
defined( 'ABSPATH' ) || exit;
if ( ! class_exists( 'WFACP_AJAX_Controller' ) ) {
	/**
	 * Class wfacp_AJAX_Controller
	 * Handles All the request came from front end or the backend
	 */
	#[AllowDynamicProperties]
	abstract class WFACP_AJAX_Controller {
		private static $bump_action_data = '';
		private static $output_resp      = array();
		public static $posted_data       = array();


		public static function init() {
			if ( is_admin() ) {
				$is_admin_enabled = ! class_exists( 'WFFN_Pro_Checkout_Support' )
					|| ! method_exists( 'WFFN_Pro_Checkout_Support', 'is_admin_enabled' )
					|| WFFN_Pro_Checkout_Support::is_admin_enabled();
				if ( $is_admin_enabled ) {
					self::handle_admin_ajax();
				}
			}
			self::handle_public_ajax();
		}


		public static function handle_admin_ajax() {
			add_action( 'wp_ajax_wfacp_save_global_settings', array( __CLASS__, 'save_global_settings' ) );
			add_action( 'wp_ajax_wfacp_preview_details', array( __CLASS__, 'preview_details' ) );
			add_action( 'wp_ajax_wfacp_add_checkout_page', array( __CLASS__, 'add_checkout_page' ) );
			add_action( 'wp_ajax_wfacp_update_page_status', array( __CLASS__, 'update_page_status' ) );
			add_action( 'wp_ajax_wfacp_add_product', array( __CLASS__, 'add_product' ) );
			add_action( 'wp_ajax_wfacp_remove_product', array( __CLASS__, 'remove_product' ) );
			add_action( 'wp_ajax_wfacp_product_search', array( __CLASS__, 'product_search' ) );
			add_action( 'wp_ajax_wfacp_save_products', array( __CLASS__, 'save_products' ) );
			add_action( 'wp_ajax_wfacp_save_layout', array( __CLASS__, 'save_layout' ) );
			add_action( 'wp_ajax_wfacp_add_field', array( __CLASS__, 'add_field' ) );
			add_action( 'wp_ajax_wfacp_delete_custom_field', array( __CLASS__, 'delete_custom_field' ) );
			add_action( 'wp_ajax_wfacp_update_custom_field', array( __CLASS__, 'update_custom_field' ) );
			add_action( 'wp_ajax_wfacp_save_design', array( __CLASS__, 'save_design' ) );
			add_action( 'wp_ajax_wfacp_remove_design', array( __CLASS__, 'remove_design' ) );
			add_action( 'wp_ajax_wfacp_save_settings', array( __CLASS__, 'save_settings' ) );
			add_action( 'wp_ajax_wfacp_make_wpml_duplicate', array( __CLASS__, 'make_wpml_duplicate' ) );
			add_action( 'wp_ajax_wfacp_hide_notification', array( __CLASS__, 'hide_notification' ) );
			add_action( 'wp_ajax_wfacp_import_template', array( __CLASS__, 'import_template' ) );
			add_action( 'wp_ajax_wfacp_activate_plugin', array( __CLASS__, 'activate_plugin' ) );

			add_action( 'wp_ajax_wfacp_get_form_data', array( __CLASS__, 'divi' ) );

			add_action( 'wfacp_template_removed', array( __CLASS__, 'ps_setting' ) );
			add_action( 'wp_ajax_wfacp_update_edit_url', array( __CLASS__, 'update_edit_url' ) );
		}

		public static function ps_setting( $pageiD ) {

			$page_product_setting = get_post_meta( $pageiD, '_wfacp_product_switcher_setting', true );

			if ( ! is_array( $page_product_setting ) || count( $page_product_setting ) == 0 || ! isset( $page_product_setting['settings'] ) ) {
				return;
			}
			update_post_meta( $pageiD, '_wfacp_product_switcher_setting', '' );
		}

		public static function handle_public_ajax() {

			add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'check_actions' ), - 10 );
			add_action( 'bwf_global_save_settings_wfacp', array( __CLASS__, 'update_global_settings_fields' ) );

			$endpoints = self::get_available_public_endpoints();
			foreach ( $endpoints as $action => $function ) {
				if ( method_exists( __CLASS__, $function ) ) {
					add_action( 'wc_ajax_' . $action, array( __CLASS__, $function ) );
				} else {
					do_action( 'wfacp_wc_ajax_' . $action, $function );
				}
			}
		}

		public static function check_actions( $data ) {
			if ( empty( $data ) ) {
				return;
			}
			parse_str( $data, $post_data );
			if ( empty( $post_data ) || ! isset( $post_data['wfacp_input_hidden_data'] ) || empty( $post_data['wfacp_input_hidden_data'] ) ) {
				return;
			}

			$bump_action_data = json_decode( $post_data['wfacp_input_hidden_data'], true );

			if ( empty( $bump_action_data ) ) {
				return;
			}
			self::$posted_data = $post_data;
			$action            = $bump_action_data['action'];

			/* fetching available payment method before modifying bump */

			$input_data = array();
			if ( isset( $bump_action_data['data'] ) ) {
				$input_data = $bump_action_data['data'];
			}
			$allowed_actions = array(
				'switch_product_addon',
				'addon_product',
				'remove_addon_product',
				'update_variation_data',
				'update_product_qty',
				'delete_last_item',
				'update_cart_item_quantity',
				'update_cart_multiple_page',
				'remove_cart_item',
				'undo_cart_item',
				'prep_fees',
			);

			if ( 'apply_coupon_field' == $action || 'apply_coupon_main' == $action ) {
				self::$output_resp = self::apply_coupon( $bump_action_data );
			} elseif ( 'remove_coupon_field' == $action || 'remove_coupon_main' == $action ) {
				self::$output_resp = self::remove_coupon( $bump_action_data );
			} elseif ( is_string( $action ) && in_array( $action, $allowed_actions, true ) && method_exists( __CLASS__, $action ) ) {
				self::$output_resp = self::$action( $input_data );
			}
			$aero_id                       = isset( $_REQUEST['wfacp_id'] ) ? $_REQUEST['wfacp_id'] : 0;
			$bump_action_data['wfacp_id']  = $aero_id;
			self::$bump_action_data        = $action;
			self::$output_resp['wfacp_id'] = $bump_action_data['wfacp_id'];
			// JS callback ID
			self::$output_resp['callback_id'] = isset( $bump_action_data['callback_id'] ) ? $bump_action_data['callback_id'] : '';

			add_filter( 'woocommerce_update_order_review_fragments', array( __CLASS__, 'merge_fragments' ), 999 );
		}


		public static function merge_fragments( $fragments ) {

			$data                         = array();
			$data['action']               = self::$bump_action_data;
			$data['analytics_data']       = WFACP_Common::analytics_checkout_data();
			$extra_data                   = WFACP_Common::ajax_extra_frontend_data();
			$data                         = array_merge( $extra_data, $data );
			$fragments['wfacp_ajax_data'] = array_merge( $data, self::$output_resp );

			return $fragments;
		}


		public static function get_available_public_endpoints() {
			$endpoints = array(
				'wfacp_get_divi_form_data'          => 'get_divi_form_data',
				'wfacp_get_divi_order_summary_data' => 'get_divi_order_summary_data',
				'wfacp_quick_view_ajax'             => 'wf_quick_view_ajax',
				'wfacp_analytics'                   => 'analytics',
			);

			return apply_filters( 'wfacp_public_endpoints', $endpoints );
		}

		public static function get_public_endpoints() {
			$endpoints        = array();
			$public_endpoints = self::get_available_public_endpoints();
			if ( count( $public_endpoints ) > 0 ) {
				foreach ( $public_endpoints as $key => $function ) {
					$endpoints[ $key ] = WC_AJAX::get_endpoint( $key );
				}
			}

			return $endpoints;
		}

		/**
		 * Create new checkout page OR Update checkout page
		 */
		public static function add_checkout_page() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => __( 'Checkout Page not found', 'woofunnels-aero-checkout' ),
				'status' => false,
			);
			if ( isset( $_POST['wfacp_name'] ) && $_POST['wfacp_name'] != '' ) {
				$post                = array();
				$post['post_title']  = sanitize_text_field( wp_unslash( $_POST['wfacp_name'] ) );
				$post['post_type']   = WFACP_Common::get_post_type_slug();
				$post['post_status'] = 'publish';
				$post['post_name']   = isset( $_POST['post_name'] ) ? sanitize_title( wp_unslash( $_POST['post_name'] ) ) : $post['post_title'];
				$post_description    = isset( $_POST['post_content'] ) ? $_POST['post_content'] : $post['post_content'];
				if ( ! empty( $post ) ) {

					if ( isset( $_POST['wfacp_id'] ) && $_POST['wfacp_id'] > 0 ) {
						$wfacp_id = absint( $_POST['wfacp_id'] );
						$status   = wp_update_post(
							array(
								'ID'         => $wfacp_id,
								'post_title' => $post['post_title'],
								'post_name'  => $post['post_name'],
							)
						);
						if ( ! is_wp_error( $status ) ) {

							update_post_meta( $wfacp_id, '_post_description', $post_description );
							$resp['status']       = true;
							$resp['new_url']      = get_the_permalink( $wfacp_id );
							$resp['redirect_url'] = '#';
							$resp['msg']          = __( 'Checkout Page Successfully Update', 'woofunnels-aero-checkout' );
						}
						self::send_resp( $resp );
					}
					$wfacp_id = wp_insert_post( $post );
					if ( $wfacp_id !== 0 && ! is_wp_error( $wfacp_id ) ) {

						$resp['status']       = true;
						$resp['redirect_url'] = add_query_arg(
							array(
								'page'     => 'wfacp',
								'section'  => 'design',
								'wfacp_id' => $wfacp_id,
							),
							admin_url( 'admin.php' )
						);
						$resp['msg']          = __( 'Checkout Page Successfully Created', 'woofunnels-aero-checkout' );
						update_post_meta( $wfacp_id, '_wfacp_version', WFACP_VERSION );
						update_post_meta( $wfacp_id, '_post_description', $post_description );
						update_post_meta( $wfacp_id, '_wp_page_template', 'default' );

					}
				}
			}
			self::send_resp( $resp );
		}

		/*
		 * Send Response back to checkout page builder
		 * With nonce security keys
		 * also delete transient of particular checkout page it page is found in request
		 */

		public static function check_nonce( $admin = false ) {
			$rsp = array(
				'status' => 'false',
				'msg'    => 'Invalid Call',
			);
			if ( isset( $_POST['post_data'] ) ) {
				$post_data = array();
				parse_str( $_POST['post_data'], $post_data );
				if ( ! empty( $post_data ) ) {
					WFACP_Common::$post_data = $post_data;
				}
			}

			if ( true === $admin ) {
				if ( false === WFACP_Core()->role->user_access( 'checkout', 'write' ) ) {
					wp_send_json( $rsp );
				}
				if ( ! isset( $_REQUEST['wfacp_nonce'] ) || ! wp_verify_nonce( $_REQUEST['wfacp_nonce'], 'wfacp_admin_secure_key' ) ) {
					wp_send_json( $rsp );
				}

				return;
			}

			if ( ! isset( $_REQUEST['wfacp_nonce'] ) || ! wp_verify_nonce( $_REQUEST['wfacp_nonce'], 'wfacp_secure_key' ) ) {
				wp_send_json( $rsp );
			}
		}

		/**
		 * Whether the current visitor may see this product's details
		 *
		 * A single-post WP_Query hides drafts and private posts from guests, but not a
		 * variation whose parent is unpublished (the variation itself stays 'publish'),
		 * and never a password-protected post, so both posts are checked here.
		 *
		 * @param int $product_id Product or variation ID.
		 *
		 * @return bool
		 */
		private static function is_product_viewable( $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product instanceof WC_Product ) {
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
		 * Whether the product belongs to what the quick view was opened from
		 *
		 * The product switcher sends the item key of a product configured on this checkout,
		 * and the order summary sends a product already in the cart. Anything else is
		 * refused, so a valid item key cannot be used to preview an arbitrary product.
		 *
		 * @param int    $wfacp_id   Checkout ID.
		 * @param string $item_key   Checkout product item key, empty from the order summary.
		 * @param int    $product_id Product or variation ID.
		 *
		 * @return bool
		 */
		private static function is_quick_view_product_allowed( $wfacp_id, $item_key, $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product instanceof WC_Product ) {
				return false;
			}
			$ids = array_filter( array( $product->get_id(), $product->get_parent_id() ) );

			$items = WFACP_Common::get_page_product( $wfacp_id );
			if ( '' !== $item_key && isset( $items[ $item_key ]['id'] ) && in_array( absint( $items[ $item_key ]['id'] ), $ids, true ) ) {
				return true;
			}

			if ( is_null( WC()->cart ) ) {
				return false;
			}
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				if ( isset( $cart_item['product_id'] ) && in_array( absint( $cart_item['product_id'] ), $ids, true ) ) {
					return true;
				}
			}

			return false;
		}

		public static function send_resp( $data = array() ) {
			if ( ! is_array( $data ) ) {
				$data = array();
			}
			wp_send_json( $data );
		}

		public static function product_search( $term = false, $return = false ) {
			self::check_nonce( true );
			$term = wc_clean( empty( $term ) ? wp_unslash( $_POST['term'] ) : $term );
			if ( empty( $term ) ) {
				wp_die();
			}
			$variations = true;
			$ids        = WFACP_Common::search_products( $term, $variations );

			/**
			 * Products types that are allowed in the offers
			 */
			$allowed_types   = apply_filters(
				'wfacp_offer_product_types',
				array(
					'simple',
					'variable',
					'course',
					'variation',
					'subscription',
					'variable-subscription',
					'subscription_variation',
					'virtual_subscription',
					'bundle',
					'yith_bundle',
					'woosb',
					'braintree-subscription',
					'braintree-variable-subscription',
				)
			);
			$product_objects = array_filter( array_map( 'wc_get_product', $ids ), 'wc_products_array_filter_editable' );

			$product_objects = array_filter(
				$product_objects,
				function ( $arr ) use ( $allowed_types ) {
					return $arr && is_a( $arr, 'WC_Product' ) && in_array( $arr->get_type(), $allowed_types );
				}
			);

			$products = array();
			/**
			 * @var $product_object WC_Product;
			 */
			foreach ( $product_objects as $product_object ) {
				$products[] = array(
					'id'      => $product_object->get_id(),
					'product' => rawurldecode( WFACP_Common::get_formatted_product_name( $product_object ) ),
				);
			}

			if ( class_exists( '\Sublium_WCS\Plugin', false ) ) {
				foreach ( $product_objects as $product_object ) {
					$plans = \Sublium_WCS\Includes\Main\Product::get_instance()->get_cached_plans_for_product( $product_object );
					if ( empty( $plans ) ) {
						continue;
					}
					$product_name = rawurldecode( WFACP_Common::get_formatted_product_name( $product_object ) );
					foreach ( $plans as $plan ) {
						$price = $plan->get_recurring_cart_price( $product_object->get_price(), $product_object );
						if ( $plan->get_billing_frequency() === 1 ) {
							$desc = '/ ' . $plan->get_billing_interval_string();
						} else {
							$desc = 'every ' . $plan->get_billing_frequency() . ' ' . $plan->get_billing_interval_string() . 's';
						}
						$products[] = array(
							'id'      => $product_object->get_id() . '-' . $plan->get_id(),
							'product' => $product_name . ' - (' . get_woocommerce_currency_symbol() . number_format( (float) $price, 2 ) . ' ' . $desc . ')',
						);
					}
				}
			}

			wp_send_json( apply_filters( 'wfacp_woocommerce_json_search_found_products', $products ) );
		}

		/**
		 * Add product to product list of Checkout page
		 */
		public static function add_product() {
			self::check_nonce( true );
			$resp = array(
				'msg'      => '',
				'status'   => false,
				'products' => array(),
			);
			if ( isset( $_POST['wfacp_id'] ) && isset( $_POST['products'] ) && is_array( $_POST['products'] ) && count( $_POST['products'] ) > 0 ) {
				$wfacp_id = absint( $_POST['wfacp_id'] );
				$products = wc_clean( wp_unslash( $_POST['products'] ) );

				$existing_product = WFACP_Common::get_page_product( $wfacp_id );

				foreach ( $products as $pid ) {
					$unique_id = uniqid( 'wfacp_' );
					$plan_id   = 0;
					if ( strpos( $pid, '-' ) !== false ) {
						list( $pid, $plan_id ) = explode( '-', $pid, 2 );
						$pid                   = absint( $pid );
						$plan_id               = absint( $plan_id );
					} else {
						$pid = absint( $pid );
					}
					$product = wc_get_product( $pid );
					if ( $product instanceof WC_Product ) {
						$product_type                    = $product->get_type();
						$image_id                        = $product->get_image_id();
						$default                         = WFACP_Common::get_default_product_config();
						$default['type']                 = $product_type;
						$default['id']                   = $product->get_id();
						$default['parent_product_id']    = $product->get_parent_id();
						$default['title']                = $product->get_title();
						$default['stock']                = $product->is_in_stock();
						$default['is_sold_individually'] = $product->is_sold_individually();
						$default['plan_id']              = $plan_id;

						$product_image_url = '';
						$images            = wp_get_attachment_image_src( $image_id );
						if ( is_array( $images ) && count( $images ) > 0 ) {
							$product_image_url = wp_get_attachment_image_src( $image_id )[0];
						}
						$default['image'] = apply_filters( 'wfacp_product_image', $product_image_url, $product );

						if ( $default['image'] == '' ) {
							$default['image'] = WFACP_PLUGIN_URL . '/admin/assets/img/product_default_icon.jpg';
						}

						if ( in_array( $product_type, WFACP_Common::get_variable_product_type() ) ) {
							$default['variable'] = 'yes';
							$default['price']    = $product->get_price_html();
						} else {
							if ( in_array( $product_type, WFACP_Common::get_variation_product_type() ) ) {
								$default['title'] = $product->get_name();
							}
							$row_data                 = $product->get_data();
							$sale_price               = $row_data['sale_price'];
							$default['price']         = wc_price( $row_data['price'] );
							$default['regular_price'] = wc_price( $row_data['regular_price'] );
							if ( '' != $sale_price ) {
								$default['sale_price'] = wc_price( $sale_price );
							}

							// A Sublium plan is attached (encoded as "product_id-plan_id" above): the
							// "Offer Price" basis for "on Sale Price" discount types must reflect the
							// plan's own recurring price (which already includes the plan's built-in
							// discount, e.g. Subscribe & Save 15%), not the product's raw WC sale price
							// (which is usually unset), so the admin table doesn't wrongly show the full
							// regular price as the offer price for a plan that's already discounted.
							if ( $plan_id > 0 && class_exists( '\Sublium_WCS\Plugin', false ) ) {
								$plan = \Sublium_WCS\Includes\Main\Plans::get_plan_by_id( $plan_id, $product );
								if ( ! is_null( $plan ) ) {
									$plan_price            = $plan->get_recurring_cart_price( $product->get_price(), $product );
									$default['sale_price'] = wc_price( $plan_price );
								}
							}
						}

						$resp['products'][ $unique_id ] = $default;
						$default                        = WFACP_Common::remove_product_keys( $default );
						$existing_product[ $unique_id ] = $default;
					}
				}
				WFACP_Common::update_page_product( $wfacp_id, $existing_product );
				if ( count( $resp['products'] ) > 0 ) {
					$resp['status'] = true;
				}
			}
			self::send_resp( $resp );
		}

		/**
		 * Remove a product from product list of checkout page
		 */
		public static function remove_product() {
			self::check_nonce( true );
			$resp = array(
				'status' => false,
				'msg'    => '',
			);
			if ( isset( $_POST['wfacp_id'] ) && $_POST['wfacp_id'] > 0 && isset( $_POST['product_key'] ) && is_string( $_POST['product_key'] ) && $_POST['product_key'] != '' ) {
				$wfacp_id         = absint( $_POST['wfacp_id'] );
				$product_key      = trim( $_POST['product_key'] );
				$existing_product = WFACP_Common::get_page_product( $wfacp_id );
				if ( isset( $existing_product[ $product_key ] ) ) {
					unset( $existing_product[ $product_key ] );
					WFACP_Common::update_page_product( $wfacp_id, $existing_product );
					$resp['status'] = true;
					$resp['msg']    = __( 'Product removed from checkout page' );
				}
			}
			self::send_resp( $resp );
		}

		/**
		 * Save product with product settings to checkout page
		 * Save checkout page
		 */
		public static function save_products() {
			self::check_nonce( true );
			$resp = array(
				'msg'      => __( 'Changes saved', 'woofunnels-aero-checkout' ),
				'status'   => false,
				'products' => array(),
			);
			if ( isset( $_POST['products'] ) && is_array( $_POST['products'] ) && count( $_POST['products'] ) > 0 ) {
				$products = wc_clean( wp_unslash( $_POST['products'] ) );
				$wfacp_id = $_POST['wfacp_id'];
				$settings = isset( $_POST['settings'] ) ? $_POST['settings'] : array();
				foreach ( $products as $key => $val ) {
					if ( isset( $products[ $key ]['variable'] ) ) {

						$pro                = WFACP_Common::wc_get_product( $products[ $key ]['id'], $key );
						$is_found_variation = WFACP_Common::get_default_variation( $pro );

						if ( count( $is_found_variation ) > 0 ) {
							$products[ $key ]['default_variation']      = $is_found_variation['variation_id'];
							$products[ $key ]['default_variation_attr'] = $is_found_variation['attributes'];
						}
					}
					$products[ $key ] = WFACP_Common::remove_product_keys( $products[ $key ] );
				}

				$old_settings = WFACP_Common::get_page_product_settings( $wfacp_id );
				if ( $old_settings['add_to_cart_setting'] !== $_POST['settings']['add_to_cart_setting'] ) {
					// unset default products
					$s = get_post_meta( $wfacp_id, '_wfacp_product_switcher_setting', true );
					if ( ! empty( $s ) ) {
						$s['default_products'] = array();
						update_post_meta( $wfacp_id, '_wfacp_product_switcher_setting', $s );
					}
				}
				WFACP_Common::update_page_product( $wfacp_id, $products );
				WFACP_Common::update_page_product_setting( $wfacp_id, $settings );
				$resp['status'] = true;
			}
			self::send_resp( $resp );
		}

		/**
		 * Save form fields of checkout page
		 */
		public static function save_layout() {
			self::check_nonce( true );
			$resp = array(
				'msg'      => '',
				'status'   => false,
				'products' => array(),
			);
			if ( isset( $_POST['wfacp_id'] ) ) {
				$wfacp_id = $_POST['wfacp_id'];
				WFACP_Common::set_id( $wfacp_id );
				WFACP_Common::update_page_layout( $wfacp_id, $_POST );
				$resp['status'] = true;
				$resp['msg']    = __( 'Changes saved', 'woofunnels-aero-checkout' );
			}
			self::send_resp( $resp );
		}

		/**
		 * Add custom field to current form
		 */
		public static function add_field() {
			self::check_nonce( true );
			$resp = array(
				'msg'      => '',
				'status'   => false,
				'products' => array(),
			);
			if ( isset( $_POST['wfacp_id'] ) && $_POST['wfacp_id'] > 0 ) {
				$wfacp_id                      = $_POST['wfacp_id'];
				$name                          = sanitize_text_field( wp_unslash( $_POST['fields']['name'] ) );
				$name                          = sanitize_title( $name );
				$label                         = sanitize_text_field( wp_unslash( $_POST['fields']['label'] ) );
				$placeholder                   = sanitize_text_field( wp_unslash( $_POST['fields']['placeholder'] ) );
				$cssready                      = $_POST['fields']['cssready'] != '' ? explode( ',', trim( $_POST['fields']['cssready'] ) ) : array();
				$field_type                    = sanitize_text_field( wp_unslash( $_POST['fields']['field_type'] ) );
				$section_type                  = sanitize_text_field( wp_unslash( $_POST['fields']['section_type'] ) );
				$show_custom_field_at_thankyou = sanitize_text_field( wp_unslash( $_POST['fields']['show_custom_field_at_thankyou'] ) );
				$show_custom_field_at_email    = sanitize_text_field( wp_unslash( $_POST['fields']['show_custom_field_at_email'] ) );
				$default                       = sanitize_text_field( wp_unslash( $_POST['fields']['default'] ) );
				$options                       = $_POST['fields']['options'] != '' ? ( explode( '|', trim( $_POST['fields']['options'] ) ) ) : array();

				$new_sanitize_option = array();
				if ( is_array( $options ) && count( $options ) > 0 ) {
					foreach ( $options as $key => $option ) {
						$key                         = sanitize_title( trim( $option ) );
						$new_sanitize_option[ $key ] = trim( $option );
					}
				}

				$required = trim( $_POST['fields']['required'] );
				$data     = array(
					'label'                         => $label,
					'data_label'                    => $label,
					'placeholder'                   => $placeholder,
					'cssready'                      => $cssready,
					'type'                          => $field_type,
					'required'                      => $required,
					'options'                       => $new_sanitize_option,
					'default'                       => $default,
					'show_custom_field_at_thankyou' => $show_custom_field_at_thankyou,
					'show_custom_field_at_email'    => $show_custom_field_at_email,
					'is_wfacp_field'                => true,
				);
				if ( 'multiselect' == $field_type ) {
					$data['multiselect_maximum']       = trim( $_POST['fields']['multiselect_maximum'] );
					$data['multiselect_maximum_error'] = trim( $_POST['fields']['multiselect_maximum_error'] );
				}
				if ( 'email' == $field_type ) {
					$data['validate'][] = 'email';
				}

				$custom_fields                           = WFACP_Common::get_page_custom_fields( $wfacp_id );
				$custom_fields[ $section_type ][ $name ] = $data;
				WFACP_Common::update_page_custom_fields( $wfacp_id, $custom_fields );
				$data['unique_id']  = $name;
				$data['field_type'] = $section_type;
				$resp['status']     = true;
				$resp['data']       = $data;
				$resp['msg']        = __( 'Field Added Saved', 'woofunnels-aero-checkout' );
			}
			self::send_resp( $resp );
		}

		/**
		 * Delete custom field from form of checkout page
		 */
		public static function delete_custom_field() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $_POST['wfacp_id'] ) && $_POST['wfacp_id'] > 0 ) {
				$wfacp_id     = absint( $_POST['wfacp_id'] );
				$section_type = isset( $_POST['section'] ) && is_string( $_POST['section'] ) ? sanitize_text_field( wp_unslash( $_POST['section'] ) ) : '';
				$index        = isset( $_POST['index'] ) && is_string( $_POST['index'] ) ? sanitize_text_field( wp_unslash( $_POST['index'] ) ) : '';
				if ( '' === $index || '' === $section_type ) {
					self::send_resp( $resp );
				}
				$custom_fields = WFACP_Common::get_page_custom_fields( $wfacp_id );
				if ( isset( $custom_fields[ $section_type ] ) && isset( $custom_fields[ $section_type ][ $index ] ) ) {

					unset( $custom_fields[ $section_type ][ $index ] );
					WFACP_Common::update_page_custom_fields( $wfacp_id, $custom_fields );
					$resp['status'] = true;
					$resp['msg']    = __( 'Field Deleted', 'woofunnels-aero-checkout' );
				}
			}
			self::send_resp( $resp );
		}

		/**
		 * Update custom field of checkout form
		 */
		public static function update_custom_field() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $_POST['wfacp_id'] ) && $_POST['wfacp_id'] > 0 ) {
				$wfacp_id     = absint( $_POST['wfacp_id'] );
				$field        = map_deep( wp_unslash( $_POST['field'] ), 'sanitize_text_field' );
				$section_type = trim( $_POST['section_type'] );
				$index        = $field['id'];
				unset( $field['label'] );
				unset( $field['placeholder'] );
				$custom_fields = WFACP_Common::get_page_custom_fields( $wfacp_id );
				if ( isset( $custom_fields[ $section_type ] ) && isset( $custom_fields[ $section_type ][ $index ] ) ) {
					$find_field                               = $custom_fields[ $section_type ][ $index ];
					$custom_fields[ $section_type ][ $index ] = wp_parse_args( $field, $find_field );
					$options                                  = ( isset( $_POST['field']['options'] ) && count( $_POST['field']['options'] ) > 0 ) ? $_POST['field']['options'] : array();
					if ( is_array( $options ) && count( $options ) > 0 ) {
						foreach ( $options as $key => $option ) {
							unset( $options[ $key ] );

							$key             = sanitize_title( trim( $key ) );
							$options[ $key ] = trim( $option );
						}
						$custom_fields[ $section_type ][ $index ]['options'] = $options;
					}

					WFACP_Common::update_page_custom_fields( $wfacp_id, $custom_fields );
					$resp['status'] = true;
					$resp['msg']    = __( 'Field Updated', 'woofunnels-aero-checkout' );
				}
			}
			self::send_resp( $resp );
		}

		/**
		 * Toggle status of checkout page from Admin page and Builder page
		 */
		public static function update_page_status() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $_POST['id'] ) && $_POST['id'] > 0 && isset( $_POST['post_status'] ) ) {
				$id = absint( $_POST['id'] );
				if ( get_post_type( $id ) !== WFACP_Common::get_post_type_slug() ) {
					self::send_resp( $resp );
					return;
				}
				$args = array(
					'ID'          => $id,
					'post_status' => 'true' == $_POST['post_status'] ? 'publish' : 'draft',
				);

				$meta = get_post_meta( $id, '_wp_page_template', true );
				wp_update_post( $args );

				update_post_meta( $id, '_wp_page_template', $meta );
				$resp = array(
					'msg'    => __( 'Checkout Page status updated', 'woofunnels-aero-checkout' ),
					'status' => true,
				);
			}
			self::send_resp( $resp );
		}

		/**
		 * Save selected design template against checkout page
		 */
		public static function save_design() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $_POST['wfacp_id'] ) && $_POST['wfacp_id'] > 0 ) {
				$wfacp_id = absint( $_POST['wfacp_id'] );
				WFACP_Common::update_page_design(
					$wfacp_id,
					array(
						'selected'        => $_POST['selected'],
						'selected_type'   => $_POST['selected_type'],
						'template_active' => $_POST['template_active'],
					)
				);

				$resp = array(
					'msg'    => __( 'Template imported', 'woofunnels-aero-checkout' ),
					'status' => true,
				);

			}
			self::send_resp( $resp );
		}

		public static function remove_design() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $_POST['wfacp_id'] ) && $_POST['wfacp_id'] > 0 ) {
				$wfacp_id = absint( $_POST['wfacp_id'] );

				$option = WFACP_SLUG . '_c_' . $wfacp_id;
				delete_option( $option );
				delete_post_meta( $wfacp_id, '_wfacp_selected_design' );
				do_action( 'wfacp_template_removed', $wfacp_id );

				// Remove Template Meta key
				global $wpdb;
				$wpdb->delete(
					$wpdb->postmeta,
					array(
						'meta_key' => '_et_pb_use_builder',
						'post_id'  => $wfacp_id,
					)
				);
				$wpdb->delete(
					$wpdb->postmeta,
					array(
						'meta_key' => 'tcb_editor_enabled',
						'post_id'  => $wfacp_id,
					)
				);

				$resp = array(
					'msg'    => __( 'Design Saved Successfully', 'woofunnels-aero-checkout' ),
					'status' => true,
				);
			}
			self::send_resp( $resp );
		}


		public static function find_and_removed_item_key( $item_key ) {
			$removed = WC()->cart->removed_cart_contents;
			if ( empty( $removed ) ) {
				return false;
			}

			$bump_id = '';
			foreach ( $removed as $key => $value ) {
				if ( isset( $value['_wfacp_product_key'] ) && $item_key == $value['_wfacp_product_key'] && isset( $value['_wfob_replace_by'] ) ) {
					unset( WC()->cart->removed_cart_contents[ $key ] );
					$bump_id = $value['_wfob_replace_by'];
				}
			}

			if ( empty( $bump_id ) ) {
				return false;
			}

			$cart_contents = WC()->cart->cart_contents;
			if ( empty( $cart_contents ) ) {
				return false;
			}
			foreach ( $cart_contents as $key => $value ) {
				if ( isset( $value['_wfob_product_key'] ) && $bump_id == $value['_wfob_product_key'] ) {
					unset( WC()->cart->cart_contents[ $key ] );
				}
			}

			return true;
		}

		/**
		 * Add product to cart from product switcher UI when checkbox is clicked
		 */
		public static function addon_product( $post ) {
			$resp      = array(
				'msg'    => '',
				'status' => false,
			);
			$success   = array();
			$cart_data = array();

			$item_key = trim( $post['item_key'] );

			$wfacp_id    = absint( $post['wfacp_id'] );
			$product_qty = ( isset( $post['quantity'] ) ? wc_stock_amount( $post['quantity'] ) : 1 );

			$product_variation_id = ( isset( $post['variation_id'] ) ? absint( $post['variation_id'] ) : 0 );

			$attributes = ( isset( $post['attributes'] ) && is_array( $post['attributes'] ) ) ? $post['attributes'] : array();

			if ( '' != $item_key ) {

				// Remove cart item if aero item key already attached with other cart items. Like Order Bump Swap
				self::find_and_removed_item_key( $item_key );
				$already_added = WFACP_Common::find_matched_item_by_product_key( $item_key );
				if ( false === $already_added ) {
					return $resp;
				}
				WFACP_Common::set_id( $wfacp_id );
				WFACP_Core()->public->get_page_data( $wfacp_id );
				WFACP_Common::disable_wcct_pricing();
				$save_product_list = WC()->session->get( 'wfacp_product_data_' . WFACP_Common::get_id() );
				do_action( 'wfacp_before_add_to_cart', $save_product_list );

				if ( isset( $save_product_list[ $item_key ] ) && count( $save_product_list[ $item_key ] ) > 0 ) {
					$product = $save_product_list[ $item_key ];

					$product_id   = absint( $product['id'] );
					$quantity     = ( $product['org_quantity'] );
					$variation_id = 0;
					if ( $product['parent_product_id'] && $product['parent_product_id'] > 0 ) {
						$product_id   = absint( $product['parent_product_id'] );
						$variation_id = absint( $product['id'] );
					}
					if ( $product_qty > 0 ) {
						$quantity = $quantity * $product_qty;
					}
					if ( $product_variation_id > 0 ) {
						$variation_id  = $product_variation_id;
						$product['id'] = $variation_id;
					}

					try {
						$product_obj = WFACP_Common::wc_get_product( $product_id, $item_key );

						if ( $variation_id > 0 ) {
							$is_found_variation = WFACP_Common::get_first_variation( $product_obj, $variation_id );
							if ( count( $attributes ) == 0 ) {
								$attributes = $is_found_variation['attributes'];
							}
						} elseif ( isset( $product['variable'] ) ) {
								$variation_id = absint( $product['default_variation'] );
								$attributes   = $product['default_variation_attr'];
								$manage_stock = WFACP_Common::check_manage_stock( wc_get_product( $variation_id ), $quantity );
							if ( false == $manage_stock ) {
								$dvar = WFACP_Common::get_default_variation( $product_obj );
								if ( count( $dvar ) > 0 ) {
									$variation_id = absint( $dvar['variation_id'] );
									$attributes   = $dvar['attributes'];
								}
							}
						}

						if ( $variation_id > 0 ) {
							$custom_data['wfacp_variable_attributes'] = $attributes;
							$product_obj                              = wc_get_product( $variation_id );
						}

						$stock_status = WFACP_Common::check_manage_stock( $product_obj, $quantity );

						if ( false == $stock_status ) {
							/* Add the wc Notice */
							$current_session_order_id = isset( WC()->session->order_awaiting_payment ) ? absint( WC()->session->order_awaiting_payment ) : 0;
							// Validate product object before calling WooCommerce stock functions
							if ( is_null( $product_obj ) || ! $product_obj instanceof WC_Product ) {
								$resp['error']  = __( 'Sorry, this product is no longer available. Please try again.', 'woocommerce' );
								$resp['qty']    = 1;
								$resp['status'] = false;

								return $resp;
							}
							$held_stock    = wc_get_held_stock_quantity( $product_obj, $current_session_order_id );
							$resp['error'] = sprintf( __( 'Sorry, we do not have enough "%1$s" in stock to fulfill your order (%2$s available). We apologize for any inconvenience caused.', 'woocommerce' ), $product_obj->get_name(), wc_format_stock_quantity_for_display( $product_obj->get_stock_quantity() - $held_stock, $product_obj ) );

							$resp['qty']    = 1;
							$resp['status'] = false;

							return $resp;
						}

						$custom_data['_wfacp_product']     = true;
						$custom_data['_wfacp_product_key'] = $item_key;
						$custom_data['_wfacp_options']     = $product;

						add_filter( 'wp_redirect', '__return_false', 100 );
						$cart_key = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation_id > 0 ? $attributes : array(), $custom_data );
						WFACP_Common::remove_item_remove_cart_item( $item_key );

						if ( is_string( $cart_key ) ) {
							$success[]              = $cart_key;
							$cart_data[ $item_key ] = WFACP_Common::analytics_item( $product_obj, WC()->cart->get_cart_item( $cart_key ) );
						} else {

							/* Add the wc Notice */
							$current_session_order_id = isset( WC()->session->order_awaiting_payment ) ? absint( WC()->session->order_awaiting_payment ) : 0;
							// Validate product object before calling WooCommerce stock functions
							if ( is_null( $product_obj ) || ! $product_obj instanceof WC_Product ) {
								$resp['error']  = __( 'Sorry, this product is no longer available. Please try again.', 'woocommerce' );
								$resp['status'] = false;

								return $resp;
							}
							$held_stock    = wc_get_held_stock_quantity( $product_obj, $current_session_order_id );
							$resp['error'] = sprintf( __( 'Sorry, we do not have enough "%1$s" in stock to fulfill your order (%2$s available). We apologize for any inconvenience caused.', 'woocommerce' ), $product_obj->get_name(), wc_format_stock_quantity_for_display( $product_obj->get_stock_quantity() - $held_stock, $product_obj ) );

							$resp['status'] = false;

							return $resp;
						}
						$save_product_list[ $item_key ]['quantity']      = $product_qty;
						$save_product_list[ $item_key ]['is_added_cart'] = $cart_key;
						WC()->session->set( 'wfacp_product_data_' . WFACP_Common::get_id(), $save_product_list );

					} catch ( Exception $e ) {
						$resp['error']  = $e->getMessage();
						$resp['status'] = false;

						return $resp;
					}
				}
				do_action( 'wfacp_after_add_to_cart' );
			}

			if ( count( $success ) > 0 ) {

				$resp = array(
					'cart_item'  => $cart_data,
					'item_key'   => $item_key,
					'attributes' => $attributes,
					'status'     => true,
				);
			}

			return ( $resp );
		}


		/**
		 * Remove item from cart when client uncheck the product checkbox
		 */
		public static function remove_addon_product( $post ) {
			$resp = array(
				'msg'      => '',
				'status'   => false,
				'products' => array(),
			);

			if ( isset( $post['item_key'] ) && '' != $post['item_key'] ) {
				$wfacp_id = absint( $post['wfacp_id'] );
				$cart_key = $post['item_key'];
				$items    = WC()->cart->get_cart();
				if ( 1 == WFACP_Common::get_cart_count( $items ) && false == WFACP_Common::enable_cart_deletion() ) {
					$resp             = WFACP_Common::last_item_delete_message( $resp, $cart_key );
					$resp['qty']      = isset( $post['old_qty'] ) ? absint( $post['old_qty'] ) : 1;
					$resp['status']   = false;
					$resp['item_key'] = $cart_key;

					return $resp;
				}

				WFACP_Common::set_id( $wfacp_id );
				WFACP_Core()->public->get_page_data( $wfacp_id );
				WFACP_Common::disable_wcct_pricing();
				$save_product_list = WC()->session->get( 'wfacp_product_data_' . WFACP_Common::get_id() );
				$cart_key          = trim( $cart_key );
				$cart_item         = WC()->cart->get_cart_item( $cart_key );
				if ( is_array( $cart_item ) && isset( $cart_item['_wfacp_product'] ) ) {
					do_action( 'wfacp_before_removing_cart_item', $cart_item );
					$item_key = $cart_item['_wfacp_product_key'];
					WC()->cart->remove_cart_item( $cart_key );
					$save_product_list[ $item_key ]['quantity'] = 1;
					unset( $save_product_list[ $item_key ]['is_added_cart'] );
					WC()->session->set( 'wfacp_product_data_' . WFACP_Common::get_id(), $save_product_list );
					do_action( 'wfacp_after_removing_cart_item', $cart_item );
					$resp['item_key'] = $item_key;
					$resp['status']   = true;
				}
			}

			return $resp;
		}


		public static function update_variation_data( $post ) {

			$resp = array(
				'msg'    => '',
				'status' => false,
			);

			if ( ! WFACP_Common::cart_has_removed_bumps() ) {
				WC()->cart->set_removed_cart_contents( array() );
			}

			$wfacp_id = absint( $post['wfacp_id'] );
			WFACP_Common::set_id( $wfacp_id );
			WFACP_Core()->public->get_page_data( $wfacp_id );
			WFACP_Common::disable_wcct_pricing();
			$product_variation_id = absint( isset( $post['variation_id'] ) ? $post['variation_id'] : 0 );
			$cart_key             = ( $post['cart_key'] );
			$attributes           = ( isset( $post['attributes'] ) && is_array( $post['attributes'] ) ) ? $post['attributes'] : array();
			$plan_id              = isset( $post['sublium-option-plan'] ) ? absint( $post['sublium-option-plan'] ) : 0;

			$cart = WC()->cart;
			if ( isset( $post['sublium-front-radio-input'] ) && $post['sublium-front-radio-input'] == 'one-time' ) {
				$plan_id = 0;
			}
			// Get the current cart item
			$cart_item = $cart->get_cart_item( $cart_key );
			if ( empty( $cart_item ) ) {
				return false;
			}

			// wp_send_json([$cart_item, $attributes]);

			// Only a variable product may carry variation attributes.
			if ( $product_variation_id < 1 && empty( $cart_item['variation_id'] ) ) {
				$attributes = array();
			}

			if ( isset( $attributes ) ) {
				foreach ( $attributes as $key => $value ) {
					$cart_item['attributes'][ $key ] = $value;
					// Also update individual attribute keys for compatibility
					$cart_item[ $key ] = $value;
				}
			}

			// Switching the variation must not change the item quantity: keep the quantity
			// already in the cart. The client-posted quantity is unreliable here — the
			// quick-view flow resolves the switcher row by a cart_key that can be stale
			// after cart updates and then falls back to 1, resetting the customer's choice.

			// Update variation data if variation_id is provided
			if ( $product_variation_id > 0 ) {
				$cart_item['variation_id'] = $product_variation_id;

				// Get the variation product object
				$variation_product = wc_get_product( $product_variation_id );
				if ( $variation_product && $variation_product->is_type( 'variation' ) ) {
					// Update variation attributes array
					$cart_item['variation'] = wc_get_product_variation_attributes( $product_variation_id );

					// Update the product data object
					$cart_item['data'] = $variation_product;

					// Update data_hash to prevent WooCommerce from removing the item
					$cart_item['data_hash'] = wc_get_cart_item_data_hash( $variation_product );
				}
			} elseif ( ! empty( $attributes ) && isset( $cart_item['variation_id'] ) && $cart_item['variation_id'] > 0 ) {
				// If attributes changed but variation_id didn't, still need to update hash
				$variation_product = $cart_item['data'];
				if ( $variation_product && $variation_product->is_type( 'variation' ) ) {
					// Update variation attributes array
					$cart_item['variation'] = $attributes;

					// Update data_hash to prevent WooCommerce from removing the item
					$cart_item['data_hash'] = wc_get_cart_item_data_hash( $variation_product );
				}
			}

			// The funnel discount cached in `_wfacp_item_discount` was computed from the
			// previous variation's price; empty it (keeping the key, which calculate_totals()
			// uses as its marker) so the discount recalculates against the new variation.
			if ( isset( $cart_item['_wfacp_item_discount'] ) ) {
				$cart_item['_wfacp_item_discount'] = array();
			}

			$cart->cart_contents[ $cart_key ] = $cart_item;
			$cart->set_session();
			$resp['status'] = true;

			return $resp;
		}

		/**
		 * Switch products it self other add to cart product
		 */
		public static function switch_product_addon( $post ) {
			$resp = array(
				'msg'    => '',
				'status' => false,
			);

			if ( ! WFACP_Common::cart_has_removed_bumps() ) {
				WC()->cart->set_removed_cart_contents( array() );
			}
			$cart_data = array();
			$wfacp_id  = absint( $post['wfacp_id'] );
			WFACP_Common::set_id( $wfacp_id );
			WFACP_Core()->public->get_page_data( $wfacp_id );
			WFACP_Common::disable_wcct_pricing();
			$save_product_list    = WC()->session->get( 'wfacp_product_data_' . WFACP_Common::get_id() );
			$product_qty          = ( isset( $post['quantity'] ) ? wc_stock_amount( $post['quantity'] ) : 1 );
			$field_type           = isset( $post['field_type'] ) ? $post['field_type'] : 'radio';
			$product_variation_id = absint( $post['variation_id'] );
			$attributes           = ( isset( $post['attributes'] ) && is_array( $post['attributes'] ) ) ? $post['attributes'] : array();
			$new_item             = array();
			// Remove Existing Item from cart
			$first_applied_coupons = WC()->cart->get_applied_coupons();
			$remove_cart_item      = null;
			$remove_item_key       = '';
			if ( isset( $post['remove_item_key'] ) && '' != $post['remove_item_key'] ) {
				$remove_item_key = trim( $post['remove_item_key'] );
				$quantity        = wc_stock_amount( $post['quantity'] );
				$cart_key        = $remove_item_key;
				if ( 0 == $quantity && false == WFACP_Common::enable_cart_deletion() ) {
					$resp           = WFACP_Common::last_item_delete_message( $resp, $remove_item_key );
					$resp['qty']    = isset( $post['old_qty'] ) ? $post['old_qty'] : 1;
					$resp['status'] = false;

					return $resp;
				}

				$remove_cart_item = WC()->cart->get_cart_item( $remove_item_key );
				if ( is_array( $remove_cart_item ) ) {
					if ( isset( $remove_cart_item['_wfacp_product'] ) ) {
						$p_item_key = $remove_cart_item['_wfacp_product_key'];
						add_action( 'woocommerce_cart_item_removed', 'WFACP_Common::remove_item_deleted_items', 10, 2 );
						WFACP_Common::order_bump_restored_start();
						WC()->cart->remove_cart_item( $remove_item_key );
						remove_action( 'woocommerce_cart_item_removed', 'WFACP_Common::remove_item_deleted_items', 10 );
						$save_product_list[ $p_item_key ]['quantity'] = 1;
						unset( $save_product_list[ $p_item_key ]['is_added_cart'] );
						$resp['remove_item_key'] = $p_item_key;
					}
				}
			}
			// Add new item to cart
			if ( isset( $post['new_item'] ) && '' != $post['new_item'] && $product_qty > 0 ) {
				$new_item = $post['new_item'];
				do_action( 'wfacp_before_add_to_cart', $save_product_list );
				if ( isset( $save_product_list[ $new_item ] ) ) {
					$product = $save_product_list[ $new_item ];

					// Remove cart item if aero item key already attached with other cart items. Like Order Bump Swap
					self::find_and_removed_item_key( $new_item );
					$already_added = WFACP_Common::find_matched_item_by_product_key( $new_item );
					if ( false === $already_added ) {
						return $resp;
					}

					$product_id   = absint( $product['id'] );
					$quantity     = ( $product['org_quantity'] );
					$variation_id = 0;
					if ( $product['parent_product_id'] && $product['parent_product_id'] > 0 ) {
						$product_id   = absint( $product['parent_product_id'] );
						$variation_id = absint( $product['id'] );
					}
					if ( $product_qty > 0 ) {
						$quantity = $quantity * $product_qty;
					}
					if ( $product_variation_id > 0 ) {
						$variation_id = $product_variation_id;
					}

					try {
						$custom_data = array();
						$product_obj = WFACP_Common::wc_get_product( $product_id, $new_item );

						if ( $variation_id > 0 ) {
							$is_found_variation = WFACP_Common::get_first_variation( $product_obj, $variation_id );
							if ( count( $attributes ) == 0 ) {
								$attributes = $is_found_variation['attributes'];
							}
						} elseif ( isset( $product['variable'] ) ) {
								$variation_id = absint( $product['default_variation'] );
								$attributes   = $product['default_variation_attr'];

								$manage_stock = WFACP_Common::check_manage_stock( wc_get_product( $variation_id ), $quantity );
							if ( false == $manage_stock ) {
								$dvar = WFACP_Common::get_default_variation( $product_obj );
								if ( count( $dvar ) > 0 ) {
									$variation_id = absint( $dvar['variation_id'] );
									$attributes   = $dvar['attributes'];
								}
							}
						}

						if ( $variation_id > 0 ) {
							$custom_data['wfacp_variable_attributes'] = $attributes;
							$product_obj                              = wc_get_product( $variation_id );

						}

						$custom_data['_wfacp_product']     = true;
						$custom_data['_wfacp_product_key'] = $new_item;
						$custom_data['_wfacp_options']     = $product;

						$custom_data = apply_filters( 'wfacp_switch_product_ajax_custom_data', $custom_data, $remove_cart_item, $product_obj, $post );

						$applied_coupons = WC()->cart->get_applied_coupons();
						// Validate product object before checking stock and calling methods
						if ( is_null( $product_obj ) || ! $product_obj instanceof WC_Product ) {
							if ( ! empty( $remove_item_key ) ) {
								WC()->cart->restore_cart_item( $remove_item_key );
							}
							$resp['error']  = __( 'Sorry, this product is no longer available. Please try again.', 'woocommerce' );
							$resp['status'] = false;

							return $resp;
						}
						$stock_status = WFACP_Common::check_manage_stock( $product_obj, $quantity );
						if ( false == $stock_status || ! $product_obj->is_purchasable() ) {
							if ( ! empty( $remove_item_key ) ) {
								WC()->cart->restore_cart_item( $remove_item_key );
							}
							/* Add the wc Notice */
							$current_session_order_id = isset( WC()->session->order_awaiting_payment ) ? absint( WC()->session->order_awaiting_payment ) : 0;
							$held_stock               = wc_get_held_stock_quantity( $product_obj, $current_session_order_id );
							$resp['error']            = sprintf( __( 'Sorry, we do not have enough "%1$s" in stock to fulfill your order (%2$s available). We apologize for any inconvenience caused.', 'woocommerce' ), $product_obj->get_name(), wc_format_stock_quantity_for_display( $product_obj->get_stock_quantity() - $held_stock, $product_obj ) );

							$resp['status'] = false;

							return $resp;
						} else {
							// if new item in stock then first make cart empty then add new item;
							if ( 'radio' === $field_type ) {
								WFACP_Common::make_cart_empty();
							}
						}
						add_filter( 'wp_redirect', '__return_false', 100 );
						$cart_key = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation_id > 0 ? $attributes : array(), $custom_data );
						WFACP_Common::order_bump_restored_end();
						if ( is_string( $cart_key ) ) {
							if ( ( 'radio' === $field_type && ( empty( $applied_coupons ) && ! empty( $first_applied_coupons ) ) ) || apply_filters( 'wfacp_reapply_coupon_for_switch_product', false, $cart_key, $first_applied_coupons, $field_type ) ) {
								do_action( 'wfacp_before_apply_coupon_switch_product', $cart_key, $first_applied_coupons, $field_type );
								$applied_coupons = $first_applied_coupons;
								add_filter(
									'woocommerce_coupon_message',
									function ( $msg, $msg_code ) {
										if ( 200 == $msg_code ) {
											return '';
										}

										return $msg;
									},
									10,
									2
								);

								if ( ! empty( $applied_coupons ) ) {
									foreach ( $applied_coupons as $cpn ) {
										WC()->cart->apply_coupon( $cpn );
									}
								}
								do_action( 'wfacp_after_apply_coupon_switch_product', $cart_key, $first_applied_coupons, $field_type );
							}

							$cart_data[ $new_item ]                          = WFACP_Common::analytics_item( $product_obj, WC()->cart->get_cart_item( $cart_key ) );
							$save_product_list[ $new_item ]['quantity']      = $product_qty;
							$save_product_list[ $new_item ]['is_added_cart'] = $cart_key;

						}
					} catch ( Exception $e ) {
						WC()->cart->restore_cart_item( $remove_item_key );
						$resp['error']  = $e->getMessage();
						$resp['status'] = false;

						return $resp;
					}
					do_action( 'wfacp_after_add_to_cart' );
				}
			}

			WC()->session->set( 'wfacp_product_data_' . WFACP_Common::get_id(), $save_product_list );
			if ( '' != $cart_key ) {
				$resp['cart_item']    = $cart_data;
				$resp['new_cart_key'] = $cart_key;
				$resp['attributes']   = $attributes;
				$resp['item_key']     = $new_item;
			}
			$resp['status'] = true;

			return $resp;
		}

		/**
		 * Update item from product switcher
		 */
		public static function update_product_qty( $post ) {

			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $post['item_key'] ) && isset( $post['cart_key'] ) && isset( $post['qty'] ) ) {
				$cart_key = $post['cart_key'];
				$item_key = $post['item_key'];
				$qty      = wc_stock_amount( $post['qty'] );
				$wfacp_id = absint( $post['wfacp_id'] );
				WFACP_Common::set_id( $wfacp_id );
				WFACP_Core()->public->get_page_data( $wfacp_id );
				WFACP_Common::disable_wcct_pricing();
				$save_product_list = WC()->session->get( 'wfacp_product_data_' . WFACP_Common::get_id() );
				if ( $qty > 0 && $save_product_list[ $item_key ] ) {
					$product_data = $save_product_list[ $item_key ];
					$org_qty      = absint( $product_data['org_quantity'] );
					if ( $org_qty > 0 ) {
						$new_qty   = $org_qty * $qty;
						$cart_item = WC()->cart->get_cart_item( $cart_key );
						if ( ! is_null( $cart_item ) ) {
							/**
							 * @var $product_obj WC_Product;
							 */
							$product_obj = $cart_item['data'];
							// Validate product object before checking stock and calling WooCommerce stock functions
							if ( is_null( $product_obj ) || ! $product_obj instanceof WC_Product ) {
								$resp['error']  = __( 'Sorry, this product is no longer available. Please try again.', 'woocommerce' );
								$resp['status'] = false;

								return ( $resp );
							}
							$stock_status = WFACP_Common::check_manage_stock( $product_obj, $new_qty );
							if ( false == $stock_status ) {

								$c_quantity = $cart_item['quantity'];

								/* Add the wc Notice */
								$current_session_order_id = isset( WC()->session->order_awaiting_payment ) ? absint( WC()->session->order_awaiting_payment ) : 0;
								$held_stock               = wc_get_held_stock_quantity( $product_obj, $current_session_order_id );
								$resp['error']            = sprintf( __( 'Sorry, we do not have enough "%1$s" in stock to fulfill your order (%2$s available). We apologize for any inconvenience caused.', 'woocommerce' ), $product_obj->get_name(), wc_format_stock_quantity_for_display( $product_obj->get_stock_quantity() - $held_stock, $product_obj ) );

								$resp['qty']      = absint( $c_quantity / $org_qty );
								$resp['item_key'] = $item_key;
								$resp['status']   = false;

								return ( $resp );
							}
							WC()->cart->set_quantity( $cart_key, $new_qty );
							$save_product_list[ $item_key ]['quantity'] = $qty;
							WC()->session->set( 'wfacp_product_data_' . WFACP_Common::get_id(), $save_product_list );
							$resp['status'] = true;

							return ( $resp );
						}
					}
				}
			}

			return ( $resp );
		}

		/**
		 * Save checkout page setting to checkout page
		 */
		public static function save_settings() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $_POST['wfacp_id'] ) && $_POST['wfacp_id'] > 0 ) {
				$wfacp_id = absint( $_POST['wfacp_id'] );
				$settings = wp_unslash( $_POST['settings'] );
				WFACP_Common::update_page_settings( $wfacp_id, $settings );
				$resp = array(
					'msg'    => __( 'Changes saved', 'woofunnels-aero-checkout' ),
					'status' => true,
				);
			}
			self::send_resp( $resp );
		}

		/**
		 * Save aero checkout global settings
		 */
		public static function save_global_settings() {
			self::check_nonce( true );

			$options = isset( $_POST['settings'] ) ? $_POST['settings'] : 0; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$resp    = self::update_global_settings_fields( $options );
			self::send_resp( $resp );
		}

		public static function update_global_settings_fields( $options ) {

			if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) {
				return array(
					'status' => false,
					'msg'    => __( 'Permission denied', 'woofunnels-aero-checkout' ),
				);
			}

			$options = ( is_array( $options ) && count( $options ) > 0 ) ? wp_unslash( $options ) : 0;
			$resp    = array(
				'status' => false,
				'msg'    => __( 'Changes saved', 'woofunnels-aero-checkout' ),
			);

			if ( ! is_array( $options ) || count( $options ) === 0 ) {
				return $resp;
			}

			$options['wfacp_checkout_global_css']    = isset( $options['wfacp_checkout_global_css'] ) ? WFACP_Common::sanitize_global_css( stripslashes_deep( $options['wfacp_checkout_global_css'] ) ) : '';
			$options['wfacp_global_external_script'] = isset( $options['wfacp_global_external_script'] ) ? WFACP_Common::sanitize_global_script( stripslashes_deep( $options['wfacp_global_external_script'] ) ) : '';

			update_option( '_wfacp_global_settings', $options, true );
			do_action( 'wfacp_global_settings_updated', $options );
			$resp['status'] = true;

			return $resp;
		}

		public static function preview_details() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $_POST['wfacp_id'] ) && ( $_POST['wfacp_id'] ) > 0 ) {
				$wfacp_id           = absint( $_POST['wfacp_id'] );
				$post_data          = get_post( $wfacp_id );
				$title              = $post_data->post_title;
				$post_status        = $post_data->post_status;
				$guid               = get_the_permalink( $wfacp_id );
				$productData        = WFACP_Common::get_page_product( $wfacp_id );
				$discount_type_keys = array(
					'fixed_discount_reg'    => __( 'on Regular Price', 'woofunnels-aero-checkout' ),
					'fixed_discount_sale'   => __( 'on Sale Price', 'woofunnels-aero-checkout' ),
					'percent_discount_reg'  => '% on Regular Price',
					'percent_discount_sale' => '% on Sale Price',
				);

				ob_start();
				?>
				<div class="wfacp-fp-wrap preview_sec product_preview">

					<?php
					if ( is_array( $productData ) && count( $productData ) > 0 ) {
						?>
						<h3><?php _e( 'Products', 'woocommerce' ); ?></h3>
						<div class="wfacp-sec">
							<div class="wfacp-fp-offer-products">
								<div class="wfacp_pop_table wfacp_popup_table_wrap">

									<?php
									foreach ( $productData as $product_key => $product_val ) {
										$discount_type   = $product_val['discount_type'];
										$discount_amount = $product_val['discount_amount'];
										$discounted_val  = __( '--', 'woofunnels-aero-checkout' );
										if ( $discount_amount > 0 ) {
											if ( false !== strpos( $discount_type, 'percent_discount_' ) ) {
												$discounted_val = $discount_amount . '' . $discount_type_keys[ $discount_type ];
											} else {
												$discounted_val = wc_price( $discount_amount ) . ' ' . $discount_type_keys[ $discount_type ];
											}
										}
										$strinCon = array();
										if ( isset( $product_val['title'] ) && $product_val['title'] != '' ) {
											$strinCon[] = $product_val['title'];
										}
										if ( isset( $product_val['quantity'] ) && $product_val['title'] != '' ) {
											$strinCon[] = 'x ' . $product_val['quantity'];
										}

										if ( isset( $discounted_val ) && $discounted_val > 0 ) {
											$strinCon[] = '@ ' . $discounted_val;
										}
										$popUptext = '';

										if ( is_array( $strinCon ) ) {
											$popUptext = implode( ' ', $strinCon );
										}

										if ( $popUptext != '' ) {
											echo "<p>$popUptext</p>";
										}
									}
									?>

								</div>
							</div>
						</div>
						<?php
					} else {

						?>
						<div class="wfacp-sec">
							<div class="wfacp-fp-offer-products">
								<div class="wfacp_pop_table wfacp_popup_table_wrap"><?php _e( 'No product is associated in the checkout form', 'woofunnels-aero-checkout' ); ?></div>
							</div>
						</div>
						<?php
					}
					?>
				</div>
				<?php
				$html                = ob_get_clean();
				$resp                = array(
					'msg'    => 'Settings Data saved',
					'status' => true,
				);
				$resp['wfacp_id']    = $post_data;
				$resp['post_name']   = $title;
				$resp['launch_url']  = $guid;
				$resp['post_status'] = $post_status;
				$resp['html']        = $html;
			}
			self::send_resp( $resp );
		}

		/**
		 * Generate the quick preview html
		 */
		public static function wf_quick_view_ajax() {
			self::check_nonce();
			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $_POST['data'] ) && ( $post = $_POST['data'] ) && isset( $post['wfacp_id'] ) && $post['wfacp_id'] > 0 && isset( $post['product_id'] ) && $post['product_id'] > 0 ) {
				$wfacp_id = absint( $post['wfacp_id'] );
				$item_key = isset( $post['item_key'] ) ? sanitize_text_field( $post['item_key'] ) : '';
				$cart_key = isset( $post['cart_key'] ) ? sanitize_text_field( $post['cart_key'] ) : '';
				WFACP_Common::set_id( $wfacp_id );

				$product_id = absint( $post['product_id'] );
				if ( ! self::is_product_viewable( $product_id ) || ! self::is_quick_view_product_allowed( $wfacp_id, $item_key, $product_id ) ) {
					self::send_resp( $resp );
				}
				$params = array(
					'p'         => $product_id,
					'post_type' => array( 'product', 'product_variation' ),
				);
				$query      = new WP_Query( $params );

				global $wfacp_product, $wfacp_post, $wfacp_qv_data;
				$wfacp_qv_data = $post;

				include_once __DIR__ . '/class-wfacp-quick-view-discounting.php';
				do_action( 'wfacp_before_quick_view_ajax', $post );
				if ( $query->have_posts() ) {
					while ( $query->have_posts() ) {
						$query->the_post();
						ob_start();
						global $post, $product;
						if ( in_array( $product->get_type(), WFACP_Common::get_variation_product_type() ) ) {
							$wfacp_product = $product;
							$wfacp_post    = $post;

							$parent_id = $product->get_parent_id();
							$product   = null;
							$post      = get_post( $parent_id );
							$product   = wc_get_product( $parent_id );

						}
						require_once WFACP_TEMPLATE_COMMON . '/quick-view/qv-template.php';
						$html           = ob_get_clean();
						$resp['status'] = true;
						$resp['html']   = $html;
						break;
					}
				}
				wp_reset_postdata();

				self::send_resp( $resp );
			}
		}


		public static function update_cart_item_quantity( $post ) {

			$resp     = array(
				'msg'    => '',
				'status' => false,
			);
			$quantity = wc_stock_amount( $post['quantity'] );

			if ( $quantity <= 0 ) {
				$quantity = 0;
			}

			$cart_key = $post['cart_key'];

			if ( $quantity == 0 ) {

				$items       = WC()->cart->get_cart();
				$deletion_by = $post['by'];
				if ( 'mini_cart' !== $deletion_by && 1 == WFACP_Common::get_cart_count( $items ) && false == WFACP_Common::enable_cart_deletion() ) {
					$resp             = WFACP_Common::last_item_delete_message( $resp, $cart_key );
					$resp['qty']      = isset( $post['old_qty'] ) ? $post['old_qty'] : 1;
					$resp['cart_key'] = $cart_key;
					$resp['status']   = false;

					return $resp;
				}
				WC()->cart->remove_cart_item( $cart_key );
				$resp['status'] = true;

				return ( $resp );

			}
			WFACP_Common::disable_wcct_pricing();
			$cart_item = WC()->cart->get_cart_item( $cart_key );
			if ( empty( $cart_item ) ) {

				return ( $resp );
			}
			/**
			 * @var $product_obj WC_Product;
			 */
			$save_product_list = WC()->session->get( 'wfacp_product_data_' . WFACP_Common::get_id(), array() );

			$new_qty  = $quantity;
			$aero_key = '';
			if ( isset( $cart_item['_wfacp_product_key'] ) ) {
				$aero_key     = $cart_item['_wfacp_product_key'];
				$product_data = $save_product_list[ $aero_key ];
				if ( isset( $save_product_list[ $aero_key ] ) ) {
					$org_qty = ( $product_data['org_quantity'] );
					if ( $org_qty > 0 ) {
						$new_qty = $org_qty * $quantity;
					}
				}
			}
			$product_obj = $cart_item['data'];
			if ( is_null( $product_obj ) || ! $product_obj instanceof WC_Product ) {
				return $resp;
			}
			$stock_status = WFACP_Common::check_manage_stock( $product_obj, $new_qty );
			if ( false == $stock_status ) {

				/* Add the wc Notice */
				$current_session_order_id = isset( WC()->session->order_awaiting_payment ) ? absint( WC()->session->order_awaiting_payment ) : 0;
				$held_stock               = wc_get_held_stock_quantity( $product_obj, $current_session_order_id );
				$resp['error']            = sprintf( __( 'Sorry, we do not have enough "%1$s" in stock to fulfill your order (%2$s available). We apologize for any inconvenience caused.', 'woocommerce' ), $product_obj->get_name(), wc_format_stock_quantity_for_display( $product_obj->get_stock_quantity() - $held_stock, $product_obj ) );

				$resp['qty']      = $cart_item['quantity'];
				$resp['status']   = false;
				$resp['cart_key'] = $cart_key;

				return ( $resp );
			}

			$set = WC()->cart->set_quantity( $cart_key, $new_qty );

			if ( $set ) {
				if ( '' !== $aero_key ) {
					$save_product_list[ $aero_key ]['quantity'] = $quantity;
					WC()->session->set( 'wfacp_product_data_' . WFACP_Common::get_id(), $save_product_list );
				}
				$resp['qty']    = $quantity;
				$resp['status'] = true;
			}

			return ( $resp );
		}

		public static function make_wpml_duplicate() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => __( 'Something went wrong', 'woofunnel-order-bump' ),
				'status' => false,
			);
			if ( isset( $_POST['trid'] ) && $_POST['trid'] > 0 && class_exists( 'SitePress' ) && method_exists( 'SitePress', 'get_original_element_id_by_trid' ) ) {
				$trid           = absint( $_POST['trid'] );
				$lang           = isset( $_POST['lang'] ) ? trim( $_POST['lang'] ) : '';
				$language_code  = isset( $_POST['language_code'] ) ? trim( $_POST['language_code'] ) : '';
				$lang           = empty( $lang ) ? $language_code : $lang;
				$master_post_id = SitePress::get_original_element_id_by_trid( $trid );
				if ( false !== $master_post_id ) {
					global $sitepress;
					$duplicate_id = $sitepress->make_duplicate( $master_post_id, $lang );
					if ( is_int( $duplicate_id ) && $duplicate_id > 0 ) {
						WFACP_Common::get_duplicate_data( $duplicate_id, $master_post_id );
						$new_post = get_post( $duplicate_id );
						if ( ! is_null( $new_post ) ) {
							$args['post_title'] = $new_post->post_title . ' - ' . __( 'Copy - ' . $lang, 'woofunnels-aero-checkout' );

							$args['ID'] = $duplicate_id;
							wp_update_post( $args );
							// Delete _icl_lang_duplicate_of meta_key because of this meta key enable the sync process with parent product
							delete_post_meta( $duplicate_id, '_icl_lang_duplicate_of' );
						}
						$resp['redirect_url'] = add_query_arg(
							array(
								'section'  => 'products',
								'wfacp_id' => $duplicate_id,
							),
							admin_url( 'admin.php?page=wfacp' )
						);
						$resp['duplicate_id'] = $duplicate_id;
						$resp['status']       = true;
					}
				}
			}
			self::send_resp( $resp );
		}

		public static function update_cart_multiple_page( $post ) {
			$resp              = array(
				'msg'    => '',
				'status' => false,
			);
			$success           = array();
			$switcher_products = $post['products'];
			if ( isset( $post['coupons'] ) ) {
				$coupons = $post['coupons'];
			}

			$wfacp_id = absint( $post['wfacp_id'] );
			if ( ! is_array( $switcher_products ) || empty( $switcher_products ) ) {
				return ( $resp );
			}

			do_action( 'wfacp_after_update_cart_multiple_page', $post, $success, $wfacp_id );

			WC()->cart->empty_cart();
			WFACP_Common::set_id( $wfacp_id );
			WFACP_Core()->public->get_page_data( $wfacp_id );

			if ( function_exists( 'WCCT_Core' ) && class_exists( 'WCCT_discount' ) ) {
				add_filter( 'wcct_force_do_not_run_campaign', array( WFACP_Core()->public, 'unset_wcct_campaign' ), 10, 2 );
			}

			$products = WFACP_Core()->public->get_product_list( $wfacp_id );
			do_action( 'wfacp_before_add_to_cart', $products );

			$added_products = array();
			foreach ( $products as $index => $data ) {

				$product_id   = absint( $data['id'] );
				$quantity     = absint( $data['quantity'] );
				$variation_id = 0;
				if ( $data['parent_product_id'] && $data['parent_product_id'] > 0 ) {
					$product_id   = absint( $data['parent_product_id'] );
					$variation_id = absint( $data['id'] );
				}
				$product_obj = WFACP_Common::wc_get_product( ( $variation_id > 0 ? $variation_id : $product_id ), $index );
				if ( ! $product_obj instanceof WC_Product ) {
					continue;
				}

				if ( ! $product_obj->is_purchasable() ) {
					unset( $products[ $index ] );
					continue;
				}
				$stock_status = WFACP_Common::check_manage_stock( $product_obj, $quantity );

				if ( false == $stock_status ) {
					unset( $products[ $index ] );
					continue;
				}
				$products[ $index ] = $data;
				$product_obj->add_meta_data( 'wfacp_data', $data );
				$added_products[ $index ] = $product_obj;
			}

			if ( count( $added_products ) > 0 ) {
				foreach ( $added_products as $index => $product_obj ) {
					if ( ! isset( $switcher_products[ $index ] ) ) {
						continue;
					}

					$data         = $product_obj->get_meta( 'wfacp_data' );
					$product_id   = absint( $data['id'] );
					$quantity     = isset( $data['org_quantity'] ) ? absint( $data['org_quantity'] ) : absint( $data['quantity'] );
					$variation_id = 0;
					if ( $data['parent_product_id'] && $data['parent_product_id'] > 0 ) {
						$product_id   = absint( $data['parent_product_id'] );
						$variation_id = absint( $data['id'] );
					}
					try {
						$attributes  = array();
						$custom_data = array();
						if ( isset( $data['variable'] ) ) {
							$variation_id                             = $data['default_variation'];
							$attributes                               = $data['default_variation_attr'];
							$custom_data['wfacp_variable_attributes'] = $attributes;
						}
						$custom_data['_wfacp_product']     = true;
						$custom_data['_wfacp_product_key'] = $index;
						$current_quantity                  = 1;
						if ( $switcher_products[ $index ] ) {
							$current_quantity = absint( $switcher_products[ $index ] );
							if ( $current_quantity > 0 ) {
								$quantity = $current_quantity * $quantity;
							}
						}
						$products[ $index ]['org_quantity'] = $products[ $index ]['quantity'];
						$products[ $index ]['quantity']     = $current_quantity;
						$custom_data['_wfacp_options']      = $data;
						$success[]                          = $cart_key = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $attributes, $custom_data );
						if ( is_string( $cart_key ) ) {

							$data['is_added_cart'] = $cart_key;
							$added_products[ $index ]->update_meta_data( 'wfacp_data', $data );

							$products[ $index ]['is_added_cart'] = $cart_key;

						} else {
							unset( $added_products[ $index ], $products[ $index ] );
						}
					} catch ( Exception $e ) {

					}
				}
			}
			do_action( 'wfacp_after_add_to_cart' );

			if ( count( $success ) > 0 ) {
				do_action( 'wfacp_before_update_cart_multiple_page', $post, $success, $wfacp_id );
				WC()->session->set( 'wfacp_id', WFACP_Common::get_id() );
				WC()->session->set( 'wfacp_cart_hash', md5( maybe_serialize( WC()->cart->get_cart_contents() ) ) );
				WC()->session->set( 'wfacp_product_objects_' . WFACP_Common::get_id(), $added_products );
				WC()->session->set( 'wfacp_product_data_' . WFACP_Common::get_id(), $products );
				if ( is_array( $coupons ) && ! empty( $coupons ) ) {
					remove_action( 'woocommerce_applied_coupon', array( WFACP_Core()->public, 'set_session_when_coupon_applied' ) );
					// WC()->cart->add_discount( $coupon );
					foreach ( $coupons as $coupon_id ) {
						$coupon_id = trim( $coupon_id );
						WC()->cart->add_discount( $coupon_id );
					}
				}
				WC()->session->__unset( 'wfacp_woocommerce_applied_coupon_' . WFACP_Common::get_id() );
				wc_clear_notices();
				$resp = array(
					'success' => $success,
					'status'  => true,
				);
			}
			do_action( 'wfacp_after_add_to_cart' );

			return ( $resp );
		}

		public static function apply_coupon( $bump_action_data ) {

			if ( isset( $bump_action_data['coupon_code'] ) ) {
				if ( isset( self::$posted_data['billing_email'] ) && is_email( self::$posted_data['billing_email'] ) ) {
					wc()->customer->set_billing_email( self::$posted_data['billing_email'] );
				}

				remove_all_filters( 'woocommerce_coupons_enabled' );
				do_action( 'wfacp_before_coupon_apply', $bump_action_data );
				add_filter(
					'woocommerce_coupon_message',
					function ( $msg, $msg_code ) {
						if ( 200 == $msg_code ) {
							return '';
						}

						return $msg;
					},
					10,
					2
				);
				$status = true;
				if ( apply_filters( 'wfacp_apply_coupon_via_ajax', true, $bump_action_data ) ) {
					$status = WC()->cart->add_discount( sanitize_text_field( $bump_action_data['coupon_code'] ) );
				} else {
					do_action( 'wfacp_apply_coupon_via_ajax_placeholder', $bump_action_data );
				}

				$all_notices  = WC()->session->get( 'wc_notices', array() );
				$notice_types = apply_filters( 'woocommerce_notice_types', array( 'error', 'success', 'notice' ) );
				$message      = array();
				foreach ( $notice_types as $notice_type ) {
					if ( isset( $all_notices[ $notice_type ] ) && count( $all_notices[ $notice_type ] ) > 0 ) {
						$message = array(
							$notice_type => $all_notices[ $notice_type ],
						);
					}
				}

				wc_clear_notices();

				WC()->cart->calculate_totals();
				do_action( 'wfacp_after_coupon_apply', $bump_action_data );

				$resp = array(
					'status'  => $status,
					'message' => $message,
				);
			} else {
				$resp = array(
					'status'  => false,
					'message' => array(
						'error' => array( 'Please provide a coupon code' ),
					),
				);
			}

			return $resp;
		}

		public static function remove_coupon( $bump_action_data ) {
			$coupon = isset( $bump_action_data['coupon_code'] ) ? wc_format_coupon_code( wp_unslash( $bump_action_data['coupon_code'] ) ) : false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			wc_clear_notices();
			do_action( 'wfacp_before_coupon_removed', $bump_action_data );
			$status = true;
			if ( empty( $coupon ) ) {
				$message = __( 'Sorry there was a problem removing this coupon.', 'woocommerce' );
				$status  = false;
			} else {
				WC()->cart->remove_coupon( $coupon );
				$message = apply_filters( 'wfacp_remove_coupon_message', __( 'Coupon has been removed.', 'woocommerce' ) );
				do_action( 'wfacp_after_coupon_removed', $bump_action_data );

			}

			$resp = array(
				'status'  => $status,
				'message' => $message,
			);

			wc_clear_notices();

			return $resp;
		}

		public static function prep_fees() {
			$fees = array();

			foreach ( WC()->cart->get_fees() as $fee ) {
				$out         = (object) array();
				$out->name   = $fee->name;
				$out->amount = ( 'excl' == WFACP_Common::get_tax_display_mode() ) ? wc_price( $fee->total ) : wc_price( $fee->total + $fee->tax );
				$fees[]      = $out;
			}

			return $fees;
		}

		public static function remove_cart_item( $post ) {

			$resp = array(
				'msg'    => '',
				'status' => false,
			);

			$wfacp_id = absint( $post['wfacp_id'] );
			if ( $wfacp_id == 0 ) {
				return ( $resp );
			}
			if ( isset( $post['cart_key'] ) && '' !== $post['cart_key'] ) {

				$items       = WC()->cart->get_cart();
				$deletion_by = $post['by'];
				if ( 'mini_cart' !== $deletion_by && 1 == WFACP_Common::get_cart_count( $items ) && false == WFACP_Common::enable_cart_deletion() ) {
					$resp             = WFACP_Common::last_item_delete_message( $resp, $post['cart_key'] );
					$resp['status']   = false;
					$resp['cart_key'] = $post['cart_key'];

					return ( $resp );
				}

				$cart_item_key = sanitize_text_field( wp_unslash( $post['cart_key'] ) );
				$cart_item     = WC()->cart->get_cart_item( $cart_item_key );
				if ( $cart_item ) {
					WFACP_Common::set_id( $wfacp_id );
					$status = WC()->cart->remove_cart_item( $cart_item_key );
					if ( $status ) {
						if ( isset( $cart_item['_wfacp_product'] ) ) {
							$p_item_key        = $cart_item['_wfacp_product_key'];
							$save_product_list = WC()->session->get( 'wfacp_product_data_' . WFACP_Common::get_id(), array() );
							add_action( 'woocommerce_cart_item_removed', 'WFACP_Common::remove_item_deleted_items', 10, 2 );
							WFACP_Common::order_bump_restored_start();
							remove_action( 'woocommerce_cart_item_removed', 'WFACP_Common::remove_item_deleted_items', 10 );
							unset( $save_product_list[ $p_item_key ]['is_added_cart'] );
							WC()->session->set( 'wfacp_product_data_' . WFACP_Common::get_id(), $save_product_list );

						}

						$product           = wc_get_product( $cart_item['product_id'] );
						$item_is_available = false;
						// Don't show undo link if removed item is out of stock.
						if ( $product && $product->is_in_stock() && $product->has_enough_stock( $cart_item['quantity'] ) ) {
							$item_is_available = true;
							$removed_notice    = '&nbsp;' . ' <a href="javascript:void(0)" class="wfacp_restore_cart_item" data-cart_key="' . esc_attr( $cart_item_key ) . '">' . __( 'Undo?', 'woocommerce' ) . '</a>';
						} else {
							$item_is_available = false;
							/* Translators: %s Product title. */
							$removed_notice = sprintf( __( '%s removed.', 'woocommerce' ), '' );
						}
						$resp['item_is_available'] = $item_is_available;
						$resp['status']            = true;
						$resp['remove_notice']     = $removed_notice;

						return ( $resp );
					}
				}
			}

			return ( $resp );
		}

		public static function undo_cart_item( $post ) {
			$resp = array(
				'msg'    => '',
				'status' => false,
			);

			if ( isset( $post['cart_key'] ) && '' !== $post['cart_key'] ) {
				// Undo Cart Item.
				$cart_item_key = sanitize_text_field( wp_unslash( $post['cart_key'] ) );
				WC()->cart->restore_cart_item( $cart_item_key );
				do_action( 'wfacp_restore_cart_item', $cart_item_key, $post );
				$item                 = WC()->cart->get_cart_item( $cart_item_key );
				$resp['restore_item'] = array();
				if ( is_array( $item ) && $item['data'] instanceof WC_Product ) {
					$data                 = array( 'type' => $item['data']->get_type() );
					$resp['restore_item'] = apply_filters( 'wfacp_restore_cart_item_data', $data, $item );
				}
				if ( isset( $item['_wfacp_product_key'] ) ) {
					$product_key       = $item['_wfacp_product_key'];
					$save_product_list = WC()->session->get( 'wfacp_product_data_' . WFACP_Common::get_id() );
					if ( isset( $save_product_list[ $product_key ] ) ) {
						$save_product_list[ $product_key ]['is_added_cart'] = $cart_item_key;
						WC()->session->set( 'wfacp_product_data_' . WFACP_Common::get_id(), $save_product_list );
					}
				}
				$resp['status'] = true;
			}

			return ( $resp );
		}


		public static function hide_notification() {
			self::check_nonce( true );
			$rsp = array(
				'status' => false,

			);

			if ( isset( $_POST['wfacp_id'] ) && isset( $_POST['index'] ) && isset( $_POST['message_type'] ) ) {
				$index        = sanitize_text_field( wp_unslash( $_POST['index'] ) );
				$wfacp_id     = absint( $_POST['wfacp_id'] );
				$message_type = sanitize_text_field( wp_unslash( $_POST['message_type'] ) );
				if ( 'global' == $message_type ) {
					$notification = get_option( 'wfacp_global_notifications', array() );
				} else {
					if ( get_post_type( $wfacp_id ) !== WFACP_Common::get_post_type_slug() ) {
						wp_send_json( $rsp );
					}
					$notification = get_post_meta( $wfacp_id, 'notifications', true );
				}
				if ( ! is_array( $notification ) ) {
					$notification = array();
				}

				$notification[ $index ] = true;
				if ( 'global' == $message_type ) {
					update_option( 'wfacp_global_notifications', $notification, 'no' );
				} else {
					update_post_meta( $wfacp_id, 'notifications', $notification );
				}
				$rsp['status'] = true;
			}
			wp_send_json( $rsp );
		}


		public static function import_template() {
			self::check_nonce( true );
			$resp     = array(
				'status' => false,
				'msg'    => __( 'Importing of template failed', 'woofunnels-aero-checkout' ),
			);
			$builder  = sanitize_text_field( wp_unslash( $_REQUEST['builder'] ) );
			$template = sanitize_text_field( wp_unslash( $_REQUEST['template'] ) );
			$wfacp_id = absint( $_REQUEST['wfacp_id'] );
			$is_multi = absint( $_REQUEST['is_multi'] );

			$response = WFACP_Core()->importer->import( $wfacp_id, $builder, $template, $is_multi );

			// sleep(100);
			if ( isset( $response['error'] ) ) {
				$resp['status'] = false;
				$resp['msg']    = $response['error'];
				self::send_resp( $resp );
			}
			if ( isset( $response['status'] ) && true == $response['status'] ) {
				$resp['status'] = true;
				$resp['msg']    = __( 'Importing of template finished', 'woofunnels-aero-checkout' );
				self::send_resp( $resp );
			}

			self::send_resp( $resp );
		}

		/**
		 * Ajax action to activate plugin
		 */
		public static function activate_plugin() {
			self::check_nonce( true );

			$resp        = array( 'success' => false );
			$plugin_init = isset( $_POST['plugin_init'] ) ? sanitize_text_field( $_POST['plugin_init'] ) : '';
			$activate    = activate_plugin( $plugin_init, '', false, true );

			if ( is_wp_error( $activate ) ) {
				$resp['message'] = $activate->get_error_message();
				$resp['init']    = $plugin_init;
			}

			$resp['success'] = true;
			$resp['message'] = __( 'Plugin Successfully Activated', 'woofunnels-aero-checkout' );
			$resp['init']    = $plugin_init;

			self::send_resp( $resp );
		}


		public static function get_divi_form_data() {

			// Divi's form module posts a raw JSON body, so wfacp_send_ajax() sends the nonce as an X-WP-Nonce header rather than in the URL.
			$nonce = isset( $_REQUEST['wfacp_nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['wfacp_nonce'] ) ) : '';
			if ( '' === $nonce && isset( $_SERVER['HTTP_X_WP_NONCE'] ) ) {
				$nonce = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) );
			}
			if ( ! wp_verify_nonce( $nonce, 'wfacp_secure_key' ) ) {
				wp_send_json_error( array( 'message' => __( 'Invalid security token.', 'funnel-builder' ) ), 403 );
			}

			if ( ! WFACP_Core()->role->user_access( 'checkout', 'read' ) ) {
				wp_send_json_error( array( 'message' => __( 'You do not have permission to access this resource.', 'funnel-builder' ) ), 403 );
			}

			if ( isset( $_REQUEST['wfacp_id'] ) ) {
				$post_id = absint( wp_unslash( $_REQUEST['wfacp_id'] ) );
				$post    = get_post( $post_id );
				if ( ! is_null( $post ) && $post->post_type == WFACP_Common::get_post_type_slug() ) {

					WFACP_Common::wc_ajax_get_refreshed_fragments();

				} else {
					return;
				}
			}

			$json = file_get_contents( 'php://input' );
			if ( '' !== $json ) {
				$json = json_decode( $json, true );
			} else {
				$json = array();
			}

			$template = wfacp_template();
			if ( ! $template ) {
				exit( 0 );
			}
			$id = 'wfacp_divi_checkout_form';
			WFACP_Common::set_session( $id, $json );
			$template->set_form_data( $json );
			do_action( 'wfacp_get_divi_form_data', $post, $json );
			if ( isset( $_COOKIE['wfacp_divi_open_page'] ) && wp_doing_ajax() ) {
				$cookie = sanitize_text_field( wp_unslash( $_COOKIE['wfacp_divi_open_page'] ) );
				$parts  = explode( '@', $cookie );
				if ( isset( $parts[1] ) ) {
					$template->set_current_open_step( sanitize_html_class( $parts[1] ) );
				}
			}
			include $template->wfacp_get_form();

			exit( 0 );
		}

		public static function get_divi_order_summary_data() {
			if ( isset( $_REQUEST['wfacp_id'] ) ) {
				$post_id = $_REQUEST['wfacp_id'];
				$post    = get_post( $post_id );
				if ( ! is_null( $post ) && $post->post_type == WFACP_Common::get_post_type_slug() ) {

					WFACP_Common::wc_ajax_get_refreshed_fragments();

				} else {
					return;
				}
			}

			$json = file_get_contents( 'php://input' );
			if ( '' !== $json ) {
				$json = json_decode( $json, true );
			}
			$template = wfacp_template();
			if ( ! $template ) {
				exit;
			}
			$key = 'wfacp_order_summary_widget';
			WFACP_Common::set_session( $key, $json );
			$template->get_mini_cart_widget( $key );
			exit;
		}

		public static function analytics() {
			self::check_nonce();
			$resp = array( 'status' => false );
			$data = isset( $_POST['data'] ) ? self::clean_event_payload( wp_unslash( $_POST['data'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce already verified in check_nonce(); sanitised by clean_event_payload()
			/*
			 * Events the checkout page is allowed to forward to the Conversions API.
			 *
			 * This is a public endpoint, so the list stays explicit: a visitor with a
			 * valid nonce must not be able to push a conversion event to the merchant's
			 * pixel. Purchase in particular is deliberately absent - it fires
			 * server-side from the WooCommerce order hooks only.
			 *
			 * Everything here is an event the checkout JS actually emits (see the
			 * this.fbq() calls in assets/js/public.js) and none of them carry a
			 * purchase value. The two custom ones are spelled exactly as the JS sends
			 * them - note WooFunnels_Checkout capitalises the F and Woofunnels_Bump
			 * does not - because the membership test below is strict.
			 */
			$allowed_events = array(
				'InitiateCheckout',
				'AddPaymentInfo',
				'AddToCart',
				'RemoveFromCart',
				'PageView',
				'WooFunnels_Checkout',
				'Woofunnels_Bump',
			);
			$event_data     = isset( $data['event_data'] ) && is_array( $data['event_data'] )
								? array_slice( $data['event_data'], 0, 5 )
								: array();
			$source         = isset( $data['source'] ) ? $data['source'] : '';

			if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
				$source = sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- HTTP_REFERER is URL; sanitized with sanitize_url()
			}
			$pixel        = WFACP_Analytics_Pixel::get_instance();
			$access_token = $pixel->get_conversion_api_access_token();

			$access_token = explode( ',', $access_token );
			if ( ! is_array( $access_token ) || empty( $access_token ) ) {
				self::send_resp( $resp );
			}

			$pixel->prepare_data();
			$get_all_fb_pixel  = $pixel->get_key();
			$get_each_pixel_id = explode( ',', $get_all_fb_pixel );

			if ( ! is_array( $get_each_pixel_id ) || empty( $get_each_pixel_id ) ) {
				self::send_resp( $resp );
			}

			$user_data                      = WFACP_Common::pixel_advanced_matching_data( true );
			$user_data['client_ip_address'] = ! empty( WC_Geolocation::get_ip_address() ) ? WC_Geolocation::get_ip_address() : '127.0.0.1';
			$user_data['client_user_agent'] = wc_get_user_agent();
			if ( isset( $_COOKIE['_fbp'] ) && ! empty( $_COOKIE['_fbp'] ) ) {
				$user_data['_fbp'] = wc_clean( $_COOKIE['_fbp'] ); //phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
			}
			if ( isset( $_COOKIE['_fbc'] ) && ! empty( $_COOKIE['_fbc'] ) ) {
				$user_data['_fbc'] = wc_clean( $_COOKIE['_fbc'] ); //phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
			} elseif ( isset( $_COOKIE['wffn_fbclid'] ) && isset( $_COOKIE['wffn_flt'] ) && ! empty( $_COOKIE['wffn_fbclid'] ) && ! empty( $_COOKIE['wffn_flt'] ) ) {
				$fbc_time = strtotime( get_gmt_from_date( sanitize_text_field( wp_unslash( $_COOKIE['wffn_flt'] ) ) ) );
				if ( $fbc_time > 0 ) {
					$user_data['_fbc'] = 'fb.1.' . ( $fbc_time * 1000 ) . '.' . sanitize_text_field( wp_unslash( $_COOKIE['wffn_fbclid'] ) );
				}
			}

			foreach ( $get_each_pixel_id as $key => $pixel_id ) {
				if ( empty( $access_token[ $key ] ) ) {
					continue;
				}

				BWF_Facebook_Sdk_Factory::setup( trim( $pixel_id ), trim( $access_token[ $key ] ) );

				$get_test = $pixel->get_conversion_api_test_event_code();
				$get_test = explode( ',', $get_test );

				$is_test_event = $pixel->admin_general_settings->get_option( 'is_fb_conv_enable_test' );
				if ( is_array( $is_test_event ) && count( $is_test_event ) > 0 && $is_test_event[0] === 'yes' && is_array( $get_test ) && count( $get_test ) > 0 ) {
					if ( isset( $get_test[ $key ] ) && ! empty( $get_test[ $key ] ) ) {
						BWF_Facebook_Sdk_Factory::set_test( trim( $get_test[ $key ] ) );
					}
				}
				BWF_Facebook_Sdk_Factory::set_partner( 'woofunnels' );
				$instance = BWF_Facebook_Sdk_Factory::create();
				if ( is_null( $instance ) ) {
					self::send_resp( $resp );
				}

				if ( is_array( $event_data ) && count( $event_data ) > 0 ) {
					foreach ( $event_data as $single_item ) {
						if ( ! isset( $single_item['event'] ) || ! in_array( $single_item['event'], $allowed_events, true ) ) {
							continue;
						}
						if ( empty( $single_item['event_id'] ) || ! is_scalar( $single_item['event_id'] ) ) {
							continue;
						}
						$instance->set_event_id( $single_item['event_id'] );
						$instance->set_user_data( $user_data );
						// The page URL captured with the event beats HTTP_REFERER, which a Referrer-Policy collapses to the homepage.
						$event_source_url = ! empty( $single_item['data']['event_url'] ) && is_string( $single_item['data']['event_url'] ) ? $single_item['data']['event_url'] : $source;

						/**
						 * Filters the event_source_url sent to the Meta Conversions API for a checkout event.
						 *
						 * @param string $event_source_url Page URL captured with the event, else HTTP_REFERER.
						 * @param string $event            Event name (PageView, InitiateCheckout, ...).
						 * @param array  $single_item      Full event payload.
						 */
						$instance->set_event_source_url( apply_filters( 'wfacp_conversion_api_event_source_url', $event_source_url, $single_item['event'], $single_item ) );

						$fb_single_data = isset( $single_item['data'] ) ? $single_item['data'] : array();
						if ( isset( $fb_single_data['contents'] ) ) {
							foreach ( $fb_single_data['contents'] as $ckey => $a ) {
								unset( $fb_single_data['contents'][ $ckey ]['value'] );
							}
						}
						$instance->set_event_data( $single_item['event'], $fb_single_data );
						$response = $instance->execute();
						WFACP_Common::maybe_insert_log( '----Facebook conversion API-----------' . print_r( $response, true ), $single_item['event'] ); //phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
					}
					$resp['status'] = true;
				}
			}

			self::send_resp( $resp );
		}

		/**
		 *
		 * add ct_inner in oxygen url
		 */
		public static function update_edit_url() {
			self::check_nonce( true );

			$id       = isset( $_POST['id'] ) ? wc_clean( $_POST['id'] ) : 0;//phpcs:ignore WordPress.Security.NonceVerification.Missing
			$url      = isset( $_POST['url'] ) ? wc_clean( $_POST['url'] ) : '';//phpcs:ignore WordPress.Security.NonceVerification.Missing
			$edit_url = '';

			if ( function_exists( 'oxygen_add_posts_quick_action_link' ) ) {
				$post = get_post( $id );
				if ( ! is_null( $post ) ) {
					$actions = oxygen_add_posts_quick_action_link( array(), $post, 'array' );
					if ( is_array( $actions ) && isset( $actions['url'] ) ) {
						$edit_url = $actions['url'];
					}
				}
			}

			if ( empty( $edit_url ) && absint( $id ) > 0 && ( $url !== '' ) ) {

				// Get post template
				$post_template = intval( get_post_meta( $id, 'ct_other_template', true ) );
				// Check if we should edit the post or it's template
				$post_editable  = false;
				$template_inner = false;
				if ( $post_template == 0 ) { // default template
					// Get default template
					$default_template = null;
					if ( get_option( 'page_for_posts' ) == $id || get_option( 'page_on_front' ) == $id ) {
						$default_template = ct_get_archives_template( $id );
					}
					if ( empty( $default_template ) ) {
						if ( function_exists( 'ct_get_posts_template' ) ) {
							$default_template = ct_get_posts_template( $id );
						}
					}
					if ( $default_template ) {
						$shortcodes = get_post_meta( $default_template->ID, WFACP_Common::oxy_get_meta_prefix( 'ct_builder_shortcodes' ), true );
						if ( $shortcodes && strpos( $shortcodes, '[ct_inner_content' ) !== false ) {
							$post_editable  = true;
							$template_inner = true;
						}
					} else {
						$post_editable = true;
					}
				} elseif ( $post_template == - 1 ) { // None
					$post_editable = true;
				} else { // Custom template
					$shortcodes = get_post_meta( $post_template, WFACP_Common::oxy_get_meta_prefix( 'ct_builder_shortcodes' ), true );
					if ( $shortcodes && strpos( $shortcodes, '[ct_inner_content' ) !== false ) {
						$post_editable  = true;
						$template_inner = true;
					}
				}
				// Generate edit link
				if ( $post_editable ) {
					if ( $template_inner ) {
						$url = add_query_arg( array( 'ct_inner' => 'true' ), $url );
					}
				}
			}

			$resp = array(
				'status' => true,
				'url'    => ! empty( $edit_url ) ? $edit_url : $url,
			);
			self::send_resp( $resp );
		}

		/**
		 * map_deep( 'sanitize_text_field' ), except that every `event_url` is sanitised as a URL:
		 * sanitize_text_field() deletes every %XX octet, so a non-ASCII permalink or an encoded
		 * query value would reach Meta as a URL that does not exist.
		 *
		 * @param mixed      $value Unslashed request data.
		 * @param string|int $key   Key $value sits under in its parent array.
		 *
		 * @return mixed
		 */
		private static function clean_event_payload( $value, $key = '' ) {
			if ( is_array( $value ) ) {
				foreach ( $value as $k => $v ) {
					$value[ $k ] = self::clean_event_payload( $v, $k );
				}

				return $value;
			}
			if ( 'event_url' === $key ) {
				return is_string( $value ) ? sanitize_url( $value ) : '';
			}

			return sanitize_text_field( $value );
		}
	}

	WFACP_AJAX_Controller::init();
}
