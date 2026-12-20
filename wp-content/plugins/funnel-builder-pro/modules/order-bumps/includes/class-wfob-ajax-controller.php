<?php
defined( 'ABSPATH' ) || exit;
if ( ! class_exists( 'WFOB_AJAX_Controller' ) ) {
	/**
	 * Class wfob_AJAX_Controller
	 * Handles All the request came from front end or the backend
	 */
	#[\AllowDynamicProperties]
	abstract class WFOB_AJAX_Controller {
		private static $bump_action_data = '';
		private static $output_resp      = array();
		private static $gateway_change   = array();

		public static function init() {
			/**
			 * Backend AJAX actions
			 */
			if ( is_admin() ) {
				$is_admin_enabled = ! class_exists( 'WFFN_Pro_Bump_Support' )
					|| ! method_exists( 'WFFN_Pro_Bump_Support', 'is_admin_enabled' )
					|| WFFN_Pro_Bump_Support::is_admin_enabled();
				if ( $is_admin_enabled ) {
					self::handle_admin_ajax();
				}
			}
			self::handle_public_ajax();
		}

		public static function handle_admin_ajax() {
			add_action( 'wp_ajax_wfob_global_save_settings', array( __CLASS__, 'save_global_settings' ) );
			add_action( 'wp_ajax_wfob_preview_details', array( __CLASS__, 'preview_details' ) );
			add_action( 'wp_ajax_wfob_create_bump', array( __CLASS__, 'create_bump' ) );
			add_action( 'wp_ajax_wfob_add_product', array( __CLASS__, 'add_product' ) );
			add_action( 'wp_ajax_wfob_remove_product', array( __CLASS__, 'remove_product' ) );
			add_action( 'wp_ajax_wfob_product_search', array( __CLASS__, 'product_search' ) );
			add_action( 'wp_ajax_wfob_save_products', array( __CLASS__, 'save_products' ) );
			add_action( 'wp_ajax_wfob_update_rules', array( __CLASS__, 'update_rules' ) );
			add_action( 'wp_ajax_wfob_save_design', array( __CLASS__, 'save_design' ) );
			add_action( 'wp_ajax_wfob_save_settings', array( __CLASS__, 'save_settings' ) );
			add_action( 'wp_ajax_wfob_update_page_status', array( __CLASS__, 'update_page_status' ) );
			add_action( 'wp_ajax_wfob_make_wpml_duplicate', array( __CLASS__, 'make_wpml_duplicate' ) );
		}

		public static function handle_public_ajax() {
			add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'check_bump_action' ), - 10 );
			add_action( 'bwf_global_save_settings_wfob', array( __CLASS__, 'update_global_settings_fields' ) );

			$endpoints = self::get_available_public_endpoints();
			foreach ( $endpoints as $action => $function ) {
				if ( method_exists( __CLASS__, $function ) ) {
					add_action( 'wc_ajax_' . $action, array( __CLASS__, $function ) );
				}
			}
		}

		public static function get_available_public_endpoints() {
			$endpoints = array(
				'wfob_quick_view_ajax' => 'wf_quick_view_ajax',
			);

			return $endpoints;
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
		 * Create BUmp is callback of Create bump ajax
		 */
		public static function create_bump() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);

			if ( isset( $_POST['wfob_name'] ) && '' !== $_POST['wfob_name'] ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$post                 = array();
				$post['post_title']   = sanitize_text_field( wp_unslash( $_POST['wfob_name'] ) ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$post['post_type']    = WFOB_Common::get_bump_post_type_slug();
				$post['post_status']  = 'publish';
				$post['post_name']    = isset( $_POST['post_name'] ) ? sanitize_text_field( wp_unslash( $_POST['post_name'] ) ) : ( isset( $_POST['post_title'] ) ? sanitize_text_field( wp_unslash( $_POST['post_title'] ) ) : '' ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$post['post_content'] = '';
				if ( ! empty( $post ) ) {
					if ( isset( $_POST['wfob_id'] ) && $_POST['wfob_id'] > 0 ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing
						$wfob_id = absint( $_POST['wfob_id'] ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
						$data    = array(
							'ID'         => $wfob_id,
							'post_title' => $post['post_title'],
							'post_name'  => $post['post_name'],
						);
						$status  = wp_update_post( $data );
						if ( ! is_wp_error( $status ) ) {
							update_post_meta( $wfob_id, '_wfob_version', WFOB_VERSION );
							$resp['status']       = true;
							$resp['new_url']      = get_the_permalink( $wfob_id );
							$resp['redirect_url'] = '#';
							$resp['msg']          = __( 'Order bump Successfully Update', 'woofunnels-order-bump' );

						}

						self::send_resp( $resp );
					}
					$menu_order = WFOB_Common::get_highest_menu_order();

					$post['menu_order'] = $menu_order + 1;
					$wfob_id            = wp_insert_post( $post );
					if ( 0 !== $wfob_id && ! is_wp_error( $wfob_id ) ) {
						update_post_meta( $wfob_id, '_wfob_version', WFOB_VERSION );
						$resp['status']       = true;
						$resp['redirect_url'] = add_query_arg(
							array(
								'page'    => 'wfob',
								'section' => 'products',
								'wfob_id' => $wfob_id,
							),
							admin_url( 'admin.php' )
						);
						$resp['msg']          = __( 'Order bump Successfully Created', 'woofunnels-order-bump' );
					} else {
						$resp['redirect_url'] = '#';
						$resp['msg']          = __( 'Order bump Successfully Updated', 'woofunnels-order-bump' );
					}
				}
			}

			self::send_resp( $resp );
		}

		public static function check_nonce( $admin = false ) {

			$rsp = array(
				'status' => 'false',
				'msg'    => 'Invalid Call',
			);

			if ( true === $admin ) {
				if ( false === WFOB_Core()->role->user_access( 'menu', 'read' ) ) {
					wp_send_json( $rsp );
				}
				if ( ! isset( $_REQUEST['wfob_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['wfob_nonce'] ) ), 'wfob_admin_secure_key' ) ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
					wp_send_json( $rsp );
				}

				return;
			}

			if ( ! isset( $_REQUEST['wfob_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['wfob_nonce'] ) ), 'wfob_secure_key' ) ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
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
		 * Whether the product is the bump item's product, or a variation of it
		 *
		 * Without this a valid item key could be used to preview any product.
		 *
		 * @param array $item       Bump item, as stored on the bump.
		 * @param int   $product_id Product or variation ID.
		 *
		 * @return bool
		 */
		private static function is_bump_item_product( $item, $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product instanceof WC_Product || empty( $item['id'] ) ) {
				return false;
			}

			return in_array( absint( $item['id'] ), array( $product->get_id(), $product->get_parent_id() ), true );
		}

		public static function send_resp( $data = array() ) {
			if ( ! is_array( $data ) ) {
				$data = array();
			}
			$data['nonce'] = wp_create_nonce( 'wfob_secure_key' );

			if ( isset( $_REQUEST['wfob_id'] ) && $_REQUEST['wfob_id'] > 0 ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
				WFOB_Common::delete_transient( absint( $_REQUEST['wfob_id'] ) ); //phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}

			wp_send_json( $data );
		}


		public static function product_search() {
			self::check_nonce( true );
			$term = wc_clean( isset( $_POST['term'] ) ? wp_unslash( $_POST['term'] ) : '' ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( empty( $term ) ) {
				wp_die();
			}
			$variations = true;
			$ids        = WFOB_Common::search_products( $term, $variations );
			/**
			 * Products types that are allowed in the offers
			 */
			$allowed_types   = apply_filters(
				'wfob_offer_product_types',
				array(
					'simple',
					'variable',
					'course',
					'variation',
					'subscription',
					'variable-subscription',
					'subscription_variation',
					'bundle',
					'yith_bundle',
					'woosb',
				)
			);
			$product_objects = array_filter( array_map( 'wc_get_product', $ids ), 'wc_products_array_filter_editable' );
			$product_objects = array_filter(
				$product_objects,
				function ( $arr ) use ( $allowed_types ) {
					return $arr && is_a( $arr, 'WC_Product' ) && in_array( $arr->get_type(), $allowed_types, true );
				}
			);
			$products        = array();
			/**
			 * @var $product_object WC_Product;
			 */
			foreach ( $product_objects as $product_object ) {
				$products[] = array(
					'id'      => $product_object->get_id(),
					'product' => rawurldecode( WFOB_Common::get_formatted_product_name( $product_object ) ),
				);
			}

			if ( class_exists( '\Sublium_WCS\Plugin', false ) ) {
				foreach ( $product_objects as $product_object ) {
					$plans = \Sublium_WCS\Includes\Main\Product::get_instance()->get_cached_plans_for_product( $product_object );
					if ( empty( $plans ) ) {
						continue;
					}
					$product_name = rawurldecode( WFOB_Common::get_formatted_product_name( $product_object ) );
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

			wp_send_json( apply_filters( 'wfob_woocommerce_json_search_found_products', $products ) );
		}

		public static function add_product() {
			self::check_nonce( true );
			$resp = array(
				'msg'      => '',
				'status'   => false,
				'products' => array(),
			);
			if ( isset( $_POST['wfob_id'] ) && isset( $_POST['products'] ) && count( $_POST['products'] ) > 0 ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$wfob_id          = absint( $_POST['wfob_id'] ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$products         = wc_clean( wp_unslash( $_POST['products'] ) ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$existing_product = WFOB_Common::get_bump_products( $wfob_id );
				foreach ( $products as $pid ) {
					$unique_id = uniqid( 'wfob_' );
					$plan_id   = 0;
					if ( strpos( $pid, '-' ) !== false ) {
						list( $pid, $plan_id ) = explode( '-', $pid, 2 );
						$pid     = absint( $pid );
						$plan_id = absint( $plan_id );
					}
					$product = wc_get_product( $pid );
					if ( $product instanceof WC_Product ) {
						$product_type = $product->get_type();
						$image_id     = $product->get_image_id();
						$default      = WFOB_Common::get_default_product_config();

						$product_image_url = '';
						$images            = wp_get_attachment_image_src( $image_id );
						if ( is_array( $images ) && count( $images ) > 0 ) {
							$product_image_url = wp_get_attachment_image_src( $image_id )[0];
						}
						$default['image'] = apply_filters( 'wfob_product_image', $product_image_url, $product );
						if ( '' === $default['image'] ) {
							$default['image'] = WFOB_PLUGIN_URL . '/admin/assets/img/product_default_icon.jpg';
						}

						$default['type']                 = $product_type;
						$default['id']                   = $product->get_id();
						$default['stock']                = $product->is_in_stock();
						$default['parent_product_id']    = $product->get_parent_id();
						$default['title']                = $product->get_title();
						$default['is_sold_individually'] = $product->is_sold_individually();
						$default['plan_id']              = $plan_id;
						if ( in_array( $product_type, WFOB_Common::get_variable_product_type(), true ) ) {
							$default['variable'] = 'yes';
							$default['price']    = $product->get_price_html();
						} else {
							if ( in_array( $product_type, WFOB_Common::get_variation_product_type(), true ) ) {
								$default['title'] = $product->get_name();
							}
							$row_data                 = $product->get_data();
							$sale_price               = $row_data['sale_price'];
							$default['price']         = wc_price( $row_data['price'] );
							$default['regular_price'] = wc_price( $row_data['regular_price'] );
							if ( '' !== $sale_price ) {
								$default['sale_price'] = wc_price( $sale_price );
							}
						}
						$resp['products'][ $unique_id ] = $default;
						$default                        = WFOB_Common::remove_product_keys( $default );
						$existing_product[ $unique_id ] = $default;
					}
				}

				WFOB_Common::update_page_product( $wfob_id, $existing_product );
				if ( count( $resp['products'] ) > 0 ) {
					$resp['status'] = true;
				}
			}

			self::send_resp( $resp );
		}

		public static function remove_product() {

			self::check_nonce( true );

			$resp = array(
				'status' => false,
				'msg'    => '',
			);
			if ( isset( $_POST['wfob_id'] ) && $_POST['wfob_id'] > 0 && isset( $_POST['product_key'] ) && '' !== $_POST['product_key'] ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$wfob_id          = absint( $_POST['wfob_id'] ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$product_key      = sanitize_text_field( wp_unslash( $_POST['product_key'] ) ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$existing_product = WFOB_Common::get_bump_products( $wfob_id );
				if ( isset( $existing_product[ $product_key ] ) ) {
					unset( $existing_product[ $product_key ] );
					WFOB_Common::update_page_product( $wfob_id, $existing_product );
					$resp['status'] = true;
					$resp['msg']    = __( 'Product removed from checkout page', 'woofunnels-order-bump' );
				}
			}
			self::send_resp( $resp );
		}

		public static function save_products() {

			self::check_nonce( true );

			$resp = array(
				'msg'      => __( 'Changes saved', 'woofunnels-order-bump' ),
				'products' => array(),
			);
			if ( isset( $_POST['products'] ) && isset( $_POST['wfob_id'] ) && count( $_POST['products'] ) > 0 ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$wfob_id          = absint( $_POST['wfob_id'] ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$product_settings = isset( $_POST['product_settings'] ) ? wc_clean( wp_unslash( $_POST['product_settings'] ) ) : array(); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$wfob_settings    = isset( $_POST['wfob_settings'] ) ? wc_clean( wp_unslash( $_POST['wfob_settings'] ) ) : array(); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$products         = wc_clean( wp_unslash( $_POST['products'] ) ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				foreach ( $products as $key => $val ) {
					if ( isset( $products[ $key ]['variable'] ) ) {
						$pro                = WFOB_Common::wc_get_product( $products[ $key ]['id'] );
						$is_found_variation = WFOB_Common::get_default_variation( $pro );
						if ( count( $is_found_variation ) > 0 ) {
							$products[ $key ]['default_variation']      = $is_found_variation['variation_id'];
							$products[ $key ]['default_variation_attr'] = $is_found_variation['attributes'];
						}
					}
					$products[ $key ] = WFOB_Common::remove_product_keys( $products[ $key ] );
				}
				WFOB_Common::update_page_product( $wfob_id, $products );
				WFOB_Common::update_product_settings( $wfob_id, $product_settings );
				WFOB_Common::update_setting_data( $wfob_id, $wfob_settings );
			}

			$resp['status'] = true;

			self::send_resp( $resp );
		}

		public static function update_rules() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);

			if ( isset( $_POST['wfob_id'] ) && $_POST['wfob_id'] > 0 && isset( $_POST['wfob_rule'] ) && ! empty( $_POST['wfob_rule'] ) > 0 ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$bump_id = absint( $_POST['wfob_id'] ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$rules   = wc_clean( wp_unslash( $_POST['wfob_rule'] ) ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$post    = get_post( $bump_id );

				if ( ! is_wp_error( $post ) ) {
					WFOB_Common::update_bump_rules( $bump_id, $rules );
					WFOB_Common::update_bump_time( $bump_id );
					$resp = array(
						'msg'    => __( 'Changes Saved' ),
						'status' => true,
					);
				}
			}
			self::send_resp( $resp );
		}

		public static function save_design() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);

			if ( isset( $_POST['wfob_id'] ) && $_POST['wfob_id'] > 0 && isset( $_POST['settings'] ) && count( $_POST['settings'] ) > 0 ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing

				$wfob_settings = map_deep( wp_unslash( $_POST['settings'] ), 'sanitize_text_field' ); //phpcs:ignore WordPress.Security.NonceVerification.Missing

				// Strip merge tags from social proof fields before saving
				foreach ( $wfob_settings as $key => $value ) {
					if ( is_string( $value ) && preg_match( '/^product_\d+_social_proof_(heading|content)$/', $key ) ) {
						$stripped              = preg_replace( '/\{\{[^}]+\}\}/', '', $value );
						$wfob_settings[ $key ] = ( null !== $stripped ) ? $stripped : $value;
					}
				}

				WFOB_Common::update_design_data( absint( $_POST['wfob_id'] ), $wfob_settings ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$resp = array(
					'msg'    => __( 'Changes saved' ),
					'status' => true,
				);
			}
			self::send_resp( $resp );
		}

		public static function save_settings() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $_POST['wfob_id'] ) && $_POST['wfob_id'] > 0 && isset( $_POST['settings'] ) && count( $_POST['settings'] ) > 0 ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing

				WFOB_Common::update_setting_data( absint( $_POST['wfob_id'] ), map_deep( wp_unslash( $_POST['settings'] ), 'sanitize_text_field' ) ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$resp = array(
					'msg'    => __( 'Changes saved' ),
					'status' => true,
				);
			}
			self::send_resp( $resp );
		}

		/**
		 * Save Order Bump global settings
		 */
		public static function save_global_settings() {
			self::check_nonce( true );
			$options = isset( $_POST['settings'] ) ? wc_clean( wp_unslash( $_POST['settings'] ) ) : 0; //phpcs:ignore WordPress.Security.NonceVerification.Missing
			$resp    = self::update_global_settings_fields( $options );
			self::send_resp( $resp );
		}

		public static function update_global_settings_fields( $options ) {
			$options = ( is_array( $options ) && count( $options ) > 0 ) ? wp_unslash( $options ) : 0;
			$resp    = array(
				'status' => false,
				'msg'    => __( 'Settings Saved Successfully', 'woofunnels-order-bump' ),
			);

			if ( ! is_array( $options ) || count( $options ) === 0 ) {
				return $resp;
			}

			$options['css'] = isset( $options['css'] ) ? stripslashes_deep( $options['css'] ) : '';
			update_option( '_wfob_global_settings', $options, false );
			$resp['status'] = true;

			return $resp;
		}

		public static function update_page_status() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $_POST['id'] ) && $_POST['id'] > 0 && isset( $_POST['post_status'] ) ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$args    = array(
					'ID'          => absint( $_POST['id'] ), //phpcs:ignore WordPress.Security.NonceVerification.Missing
					'post_status' => 'true' === $_POST['post_status'] ? 'publish' : 'draft', //phpcs:ignore WordPress.Security.NonceVerification.Missing
				);
				$post_id = wp_update_post( $args );

				$resp = array(
					'msg'     => __( 'Changes saved', 'woofunnels-order-bump' ),
					'status'  => true,
					'post_id' => $post_id,
				);
			}
			self::send_resp( $resp );
		}


		public static function _check_bump_action_for_global_data( $post_data ) {

			if ( isset( $post_data['wfob_input_hidden_data'] ) ) {
				$bump_action_data = json_decode( $post_data['wfob_input_hidden_data'], true );

				if ( ! empty( $bump_action_data ) ) {
					return;
				}
			}
			if ( ! isset( $post_data['wfob_input_bump_global_data'] ) ) {
				return;
			}

			$bump_global_data = json_decode( $post_data['wfob_input_bump_global_data'], true );
			if ( empty( $bump_global_data ) ) {
				return;
			}

			self::check_bump_items( $bump_global_data );
		}


		public static function check_bump_action( $data ) {
			if ( empty( $data ) ) {
				return;
			}
			parse_str( $data, $post_data );

			if ( ! isset( $post_data['woocommerce-process-checkout-nonce'] ) || ! wp_verify_nonce( sanitize_text_field( $post_data['woocommerce-process-checkout-nonce'] ), 'woocommerce-process_checkout' ) ) {
				return;
			}

			if ( empty( $post_data ) || ! isset( $post_data['wfob_input_hidden_data'] ) || empty( $post_data['wfob_input_hidden_data'] ) ) {
				return;
			}

			/* fetching available payment method before modifying bump */
			$available_before_gateways = WC()->payment_gateways()->get_available_payment_gateways();
			$before_needs_payment      = WC()->cart->needs_payment();

			$bump_action_data = json_decode( $post_data['wfob_input_hidden_data'], true );

			if ( empty( $bump_action_data ) ) {
				return;
			}
			$bump_global_data = json_decode( isset( $post_data['wfob_input_bump_global_data'] ) ? $post_data['wfob_input_bump_global_data'] : '{}', true );
			$action           = $bump_action_data['action'];
			if ( 'add_order_bump' === $action ) {
				self::$output_resp = self::add_order_bump_order( $bump_action_data );
			} elseif ( 'remove_order_bump' === $action ) {
				self::$output_resp = self::remove_order_bump( $bump_action_data );
			} elseif ( 'update_quantity' === $action ) {
				self::$output_resp = self::update_quantity( $bump_action_data );
			}
			if ( ! empty( $bump_global_data ) ) {
				$response                              = self::check_bump_items( $bump_global_data );
				self::$output_resp['response']         = $response;
				self::$output_resp['bump_global_data'] = $bump_global_data;
			}
			self::$bump_action_data                = $action;
			self::$output_resp['wfob_product_key'] = $bump_action_data['product_key'];
			self::$output_resp['wfob_id']          = $bump_action_data['wfob_id'];
			self::$output_resp['bump_action_data'] = $bump_action_data;
			self::$output_resp['callback_id']      = isset( $bump_action_data['callback_id'] ) ? $bump_action_data['callback_id'] : '';

			/* fetching available payment method after modifying bump */
			$available_after_gateways = WC()->payment_gateways()->get_available_payment_gateways();
			$after_needs_payment      = WC()->cart->needs_payment();

			self::$gateway_change = ( array_keys( $available_after_gateways ) !== array_keys( $available_before_gateways ) );
			if ( false === self::$gateway_change ) {
				self::$gateway_change = ( $before_needs_payment !== $after_needs_payment );
			}

			self::$gateway_change = apply_filters( 'wfob_need_payment_gateway_refresh', self::$gateway_change, $available_after_gateways, self::$output_resp, $bump_action_data );
			add_filter( 'woocommerce_update_order_review_fragments', array( __CLASS__, 'merge_fragments' ), 999 );
		}

		/**
		 * Try to add or remove order bump items from the cart
		 */
		public static function check_bump_items( $items ) {
			$response = array();
			try {

				$cart_product_map = array();
				foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
					// A bump can hold several lines under one key; the first is its lead, whose removal takes the rest with it.
					if ( ! empty( $cart_item['_wfob_product_key'] ) && ! isset( $cart_product_map[ $cart_item['_wfob_product_key'] ] ) ) {
						$cart_product_map[ $cart_item['_wfob_product_key'] ] = $cart_item_key;
					}
				}

				foreach ( $items as $item ) {
					$product_key = $item['product_key'];

					if ( $item['action'] === 'add_order_bump' ) {
						if ( ! isset( $cart_product_map[ $product_key ] ) ) {
							$_response = self::add_order_bump_order( $item );
							if ( isset( $_response['status'] ) && $_response['status'] === true ) {
								$response[ $product_key ] = $_response;
							}
						}
					} elseif ( $item['action'] === 'remove_order_bump' ) {
						if ( isset( $cart_product_map[ $product_key ] ) ) {
							$item['cart_key'] = $cart_product_map[ $product_key ];
							// Collect both item and cart_item_key
							WFOB_Common::remove_bump_from_cart( $item );

						}
					}
				}
			} catch ( Exception | Error $e ) {

			}

			return $response;
		}

		public static function merge_fragments( $fragments ) {
			// unset gateway fragment if gateways is not changed
			if ( false === self::$gateway_change && isset( $fragments['.woocommerce-checkout-payment'] ) ) {
				unset( $fragments['.woocommerce-checkout-payment'] );
			}

			$data                        = array();
			$data['action']              = self::$bump_action_data;
			$data['cart_is_empty']       = WC()->cart->is_empty();
			$data['cart_total']          = WC()->cart->get_total( 'edit' );
			$data['cart_is_virtual']     = WFOB_Common::is_cart_is_virtual();
			$data['analytics_data']      = WFOB_Common::analytics_checkout_data();
			$fragments['wfob_ajax_data'] = array_merge( $data, self::$output_resp );

			return $fragments;
		}

		private static function add_order_bump_order( $post ) {
			$resp = array(
				'msg'    => '',
				'status' => false,

			);
			if ( ! isset( $post['wfob_id'] ) || empty( $post['wfob_id'] ) ) {
				return $resp;
			}
			$wfob_id    = absint( $post['wfob_id'] );
			$posted_qty = wc_stock_amount( wc_clean( $post['qty'] ?? 0 ) );
			WFOB_Common::set_id( absint( $wfob_id ) );
			$products         = WFOB_Common::get_bump_products( absint( $wfob_id ) );
			$product_design   = WFOB_Common::get_design_data_meta( $wfob_id );
			$session_products = WC()->session->get( 'wfob_added_bump_product', array() );
			$remove_item_key  = ( isset( $post['remove_item_key'] ) ? trim( $post['remove_item_key'] ) : '' );
			$product_key      = $post['product_key'];

			// do not add to bump product if same bump present in cart.

			$contents = WC()->cart->get_cart_contents();
			if ( empty( $remove_item_key ) ) {
				$filter_item = array_filter(
					$contents,
					function ( $content ) use ( $product_key ) {
						return ( isset( $content['_wfob_product_key'] ) && ! empty( $product_key ) && $content['_wfob_product_key'] === $product_key );
					}
				);

				if ( ! empty( $filter_item ) ) {
					$resp['error']  = '';
					$resp['status'] = false;

					return $resp;
				}
			}

			do_action( 'wfob_before_add_to_cart', $post );
			if ( ! isset( $products[ $product_key ] ) || count( $products[ $product_key ] ) === 0 ) {
				self::refuse_add( $post );

				return $resp;
			}

			$remove_item_key = ( isset( $post['remove_item_key'] ) ? trim( $post['remove_item_key'] ) : '' );
			$swap_snapshot   = null;
			if ( '' !== $remove_item_key ) {
				$item = WC()->cart->get_cart_item( $remove_item_key );
				if ( is_array( $item ) && count( $item ) ) {
					// Removing the line can take other lines with it, so a failed swap puts back the whole cart.
					$swap_snapshot = self::swap_snapshot();
					$item_key      = $item['_wfob_product_key'];
					if ( isset( $session_products[ $wfob_id ] ) && $session_products[ $wfob_id ] [ $item_key ] ) {
						unset( $session_products[ $wfob_id ] [ $item_key ] );
						WC()->session->set( 'wfob_added_bump_product', $session_products );
					}
					WC()->cart->remove_cart_item( $remove_item_key );
				}
			}

			$product_variation_id = ( isset( $post['variation_id'] ) ? absint( $post['variation_id'] ) : 0 );
			// The row's discount is for its own product: a variation of any other product would carry it to that one.
			if ( $product_variation_id > 0 && ! self::is_row_variation( $products[ $product_key ], $product_variation_id ) ) {
				$product_variation_id = 0;
			}
			$attributes = ( isset( $post['attributes'] ) && is_array( $post['attributes'] ) ) ? $post['attributes'] : array();

			$product    = $products[ $product_key ];
			$product_id = absint( $product['id'] );
			$quantity   = absint( $product['quantity'] );
			if ( $posted_qty > 0 ) {
				$quantity *= $posted_qty;
			}
			$custom_data  = array();
			$variation_id = 0;
			if ( $product['parent_product_id'] && $product['parent_product_id'] > 0 && $product_variation_id > 0 ) {
				$product_id   = absint( $product['parent_product_id'] );
				$variation_id = absint( $product['id'] );
			}

			if ( $product_variation_id > 0 ) {
				$variation_id  = $product_variation_id;
				$product['id'] = $variation_id;
			}

			$product_obj = WFOB_Common::wc_get_product( $product_id );
			if ( ! $product_obj instanceof WC_Product || ! $product_obj->is_purchasable() ) {
				self::refuse_add( $post, $swap_snapshot );

				return $resp;
			}

			if ( $variation_id > 0 ) {
				// if variation_id found then we fetch attributes of variation from below function
				$is_found_variation = WFOB_Common::get_first_variation( $product_obj, $variation_id );
				if ( count( $attributes ) === 0 ) {
					$attributes = $is_found_variation['attributes'];
				}
			} elseif ( isset( $product['variable'] ) ) {
					$variation_id = absint( $product['default_variation'] );
					$attributes   = $product['default_variation_attr'];
			}
			if ( $variation_id > 0 ) {
				$custom_data['wfob_variable_attributes'] = $attributes;
				$product_obj                             = wc_get_product( $variation_id );
			}

			/**
			 * Filters whether the bump product's stock allows its add.
			 *
			 * A compatibility that adds other products in its place (a bundle) checks their stock itself.
			 *
			 * @since 1.28.0
			 *
			 * @param bool       $stock_status Whether the bump product has the stock.
			 * @param WC_Product $product_obj  Product the bump adds.
			 * @param int        $quantity     Quantity added.
			 * @param array      $post         The bump's posted data on a shopper's add; for an auto-added
			 *                                 (pre-checked) bump, array( 'wfob_id' => int, 'product_key' => string ).
			 *
			 * @return bool True allows the add. Any falsy value (false, null, 0, '') refuses it, so a
			 *              callback that returns nothing cannot let a sold-out bump through.
			 */
			$stock_status = apply_filters( 'wfob_bump_stock_ok', WFOB_Common::check_manage_stock( $product_obj, $quantity ), $product_obj, $quantity, $post );

			// Anything but a truthy answer refuses the add, so a callback that returns nothing cannot let a sold-out bump through.
			if ( ! $stock_status ) {

				$resp['error']  = __( 'Sorry, we do not have enough stock to fulfill your order. Please change quantity and try again. We apologize for any inconvenience caused.', 'woofunnels-order-bump' );
				$resp['status'] = false;
				self::refuse_add( $post, $swap_snapshot );

				return $resp;
			}

			$t_k = "product_{$product_key}";

			if ( isset( $product_design[ "{$t_k}_title" ] ) && '' !== $product_design[ "{$t_k}_title" ] ) {
				$product['title'] = $product_design[ "{$t_k}_title" ];
			}

			$custom_image_url = '';
			$featured_image   = wc_string_to_bool( isset( $product_design[ "{$t_k}_featured_image" ] ) ? $product_design[ "{$t_k}_featured_image" ] : 'false' );
			if ( true === $featured_image && isset( $product_design[ "{$t_k}_featured_image_options" ] ) && ! empty( $product_design[ "{$t_k}_featured_image_options" ] ) ) {
				$image_options = $product_design[ "{$t_k}_featured_image_options" ];
				if ( 'custom' === $image_options['type'] && ! empty( $image_options['custom_url'] ) ) {
					$custom_image_url = $image_options['custom_url'];
				}
			}

			$custom_data['_wfob_product']                 = true;
			$custom_data['_wfob_product_key']             = $product_key;
			$custom_data['_wfob_options']                 = $product;
			$custom_data['_wfob_options']['_wfob_id']     = $wfob_id;
			$custom_data['_wfob_options']['custom_image'] = $custom_image_url;
			$post['product_id']                          = $product_id;
			$custom_data['_wfob_options']['posted_data'] = $post;

			add_filter( 'woocommerce_add_cart_item', array( 'WFOB_Common', 'handle_swap_product' ), 10, 2 );
			// A failed add drops only the notices it raised, not the shopper's others.
			$notices_before = wc_get_notices();
			$success        = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation_id > 0 ? $attributes : array(), $custom_data );

			if ( '' === $success || false === $success ) {

				$resp['error']  = __( 'Sorry, we do not have enough stock to fulfill your order. Please change quantity and try again. We apologize for any inconvenience caused.', 'woofunnels-order-bump' );
				$resp['status'] = false;
				wc_set_notices( $notices_before );
				self::refuse_add( $post, $swap_snapshot );

				return $resp;
			}
			// A compatibility's add hook can take the line straight back out (a bundle with a sold-out member). The bump was then not added, so do not report it as accepted.
			if ( ! WC()->cart->get_cart_item( $success ) ) {
				$notices        = wc_get_notices( 'error' );
				$first_notice   = is_array( $notices ) && count( $notices ) ? reset( $notices ) : '';
				$first_notice   = is_array( $first_notice ) ? ( $first_notice['notice'] ?? '' ) : (string) $first_notice;
				$resp['error']  = '' !== $first_notice ? wp_strip_all_tags( $first_notice ) : __( 'Sorry, we do not have enough stock to fulfill your order. Please change quantity and try again. We apologize for any inconvenience caused.', 'woofunnels-order-bump' );
				$resp['status'] = false;
				wc_set_notices( $notices_before );
				self::refuse_add( $post, $swap_snapshot );

				return $resp;
			}
			$post['cart_key'] = $success;

			if ( '' !== $success ) {
				if ( ! isset( $session_products[ $wfob_id ] ) ) {
					$session_products[ $wfob_id ] = array();
				}
				$session_products[ $wfob_id ][ $product_key ]             = array();
				$session_products[ $wfob_id ][ $product_key ]['cart_key'] = $success;
				WC()->session->set( 'wfob_added_bump_product', $session_products );
				/**
				 * Fires after a shopper's bump is added to the cart. A refused add fires `wfob_add_to_cart_refused` instead.
				 *
				 * @since 1.0.0
				 *
				 * @param array $post The bump's posted data, with the new line's key as `cart_key`.
				 */
				do_action( 'wfob_after_add_to_cart', $post );
				$cart_data                 = array();
				$cart_data[ $product_key ] = WFOB_Common::analytics_item( $product_obj, WC()->cart->get_cart_item( $success ) );
				$cart_data                 = apply_filters( 'wfob_add_bump_order_analytics_data', $cart_data, $product_obj, WC()->cart->get_cart_item( $success ) );
				$resp                      = array(
					'new_item'  => $success,
					'cart_item' => $cart_data,
					'status'    => true,
				);
			}

			return $resp;
		}

		/**
		 * Undo a refused add's swap, then let what `wfob_before_add_to_cart` set up be cleared.
		 *
		 * @param array      $post     The bump's posted data.
		 * @param array|null $snapshot What swap_snapshot() returned, or null when the add swapped nothing.
		 * @return void
		 */
		private static function refuse_add( $post, $snapshot = null ) {
			self::undo_swap( $snapshot );
			/**
			 * Fires when a shopper's bump add is refused, after a failed swap has put the previous bump back.
			 *
			 * `wfob_after_add_to_cart` fires only for an added bump, so a callback that undoes what it set up
			 * on `wfob_before_add_to_cart` hooks both.
			 *
			 * @since 1.28.0
			 *
			 * @param array $post The bump's posted data.
			 */
			do_action( 'wfob_add_to_cart_refused', $post );
		}

		/**
		 * The cart, its coupons, its notices and the bump session entries a swap changes, taken before its old line is removed.
		 *
		 * @return array
		 */
		private static function swap_snapshot() {
			return array(
				'contents' => WC()->cart->get_cart_contents(),
				'removed'  => WC()->cart->get_removed_cart_contents(),
				'coupons'  => WC()->cart->get_applied_coupons(),
				'added'    => WC()->session->get( 'wfob_added_bump_product', array() ),
				'selected' => WC()->session->get( '_wfob_selected_bump', array() ),
				'notices'  => wc_get_notices(),
			);
		}

		/**
		 * Put back what swap_snapshot() took, so a swap whose new add fails keeps the shopper's previous bump.
		 *
		 * @param array|null $snapshot What swap_snapshot() returned, or null when the add swapped nothing.
		 * @return void
		 */
		private static function undo_swap( $snapshot ) {
			if ( ! is_array( $snapshot ) ) {
				return;
			}
			WC()->cart->set_cart_contents( $snapshot['contents'] );
			WC()->cart->set_removed_cart_contents( $snapshot['removed'] );
			// A coupon that needed the removed line was dropped with it; the line is back, so is the coupon.
			WC()->cart->set_applied_coupons( $snapshot['coupons'] );
			WC()->session->set( 'wfob_added_bump_product', $snapshot['added'] );
			WC()->session->set( '_wfob_selected_bump', $snapshot['selected'] );
			// A notice the removal raised (a set no longer discounted) would describe a line that is back.
			wc_set_notices( $snapshot['notices'] );
			WC()->cart->calculate_totals();
		}

		/**
		 * Whether a variation belongs to the product a bump row sells: the row's
		 * variable product, or the parent of the variation the row sells.
		 *
		 * @param array $row          Bump row.
		 * @param int   $variation_id Posted variation id.
		 *
		 * @return bool
		 */
		private static function is_row_variation( $row, $variation_id ) {
			if ( ! is_array( $row ) ) {
				return false;
			}
			$parent_id = ! empty( $row['parent_product_id'] ) ? absint( $row['parent_product_id'] ) : ( isset( $row['variable'] ) ? absint( $row['id'] ?? 0 ) : 0 );
			if ( $parent_id < 1 ) {
				return false;
			}
			$variation = wc_get_product( absint( $variation_id ) );

			return $variation instanceof WC_Product_Variation && absint( $variation->get_parent_id() ) === $parent_id;
		}

		private static function remove_order_bump( $post ) {
			$resp = array(
				'msg'           => '',
				'status'        => false,
				'cart_is_empty' => false,
				'products'      => array(),
			);

			$temp = WFOB_Common::remove_bump_from_cart( $post );
			if ( ! empty( $temp ) ) {
				$resp = $temp;
			}

			return $resp;
		}


		private static function update_quantity( $post ) {
			$resp        = array( 'status' => true );
			$qty         = wc_clean( $post['qty'] );
			$cart_key    = wc_clean( $post['cart_key'] );
			$product_key = wc_clean( $post['product_key'] );
			$qty         = wc_stock_amount( $qty );
			$wfob_id     = absint( wc_clean( $post['wfob_id'] ) );
			$products    = WFOB_Common::get_bump_products( absint( $wfob_id ) );
			if ( ! isset( $products[ $product_key ] ) ) {

				return $resp;
			}
			if ( $qty <= 0 ) {
				$temp = WFOB_Common::remove_bump_from_cart( $post );
				if ( ! empty( $temp ) ) {
					$resp = $temp;
				}
			} else {
				$org_quantity = $products[ $product_key ]['quantity'];

				$new_quantity = $qty * $org_quantity;
				$bump_data    = WFOB_Common::get_cart_item_key( $product_key );

				if ( is_null( $bump_data ) ) {
					return $resp;
				}
				$cart_key  = $bump_data[0];
				$cart_item = $bump_data[1];
				if ( empty( $cart_item ) ) {
					return $resp;
				}
				/**
				 * @var $product_obj WC_Product;
				 */
				$product_obj = $cart_item['data'];
				/**
				 * Filters whether the stock covers a bump line's new quantity.
				 *
				 * A line sold with others, such as a bundle's, can check that they have the stock too.
				 *
				 * @since 1.28.0
				 *
				 * @param bool       $ok           Whether the bump product has the stock.
				 * @param string     $cart_key     Cart key of the bump's line.
				 * @param int|float  $new_quantity The line's new quantity.
				 * @param WC_Product $product_obj  The bump product.
				 */
				$stock_status = apply_filters( 'wfob_bump_quantity_stock_ok', WFOB_Common::check_manage_stock( $product_obj, $new_quantity ), $cart_key, $new_quantity, $product_obj );
				// As on the add path: anything but a truthy answer refuses the increase.
				if ( ! $stock_status ) {
					$resp['error']    = __( 'Sorry, we do not have enough stock to fulfill your order. Please change quantity and try again. We apologize for any inconvenience caused.', 'woofunnels-order-bump' );
					$resp['qty']      = $cart_item['quantity'];
					$resp['status']   = false;
					$resp['cart_key'] = $cart_key;

					return $resp;
				}
				$set = WC()->cart->set_quantity( $cart_key, $new_quantity );
				if ( $set ) {
					wc_clear_notices();
					if ( class_exists( 'WFACP_Common' ) ) {
						WFACP_Common::wfob_order_bump_fragments();
					}
					$resp = array(
						'qty'    => $qty,
						'status' => true,
					);

				}
			}

			return $resp;
		}


		public static function wf_quick_view_ajax() {
			self::check_nonce();
			$resp = array(
				'msg'    => '',
				'status' => false,
			);

			if ( isset( $_POST['wfob_id'] ) && $_POST['wfob_id'] > 0 && isset( $_POST['product_id'] ) && $_POST['product_id'] > 0 ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$wfob_id           = absint( $_POST['wfob_id'] ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$item_key          = sanitize_text_field( wp_unslash( $_POST['item_key'] ?? '' ) ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$cart_key          = isset( $_POST['cart_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cart_key'] ) ) : ''; //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$save_product_list = WFOB_Common::get_bump_products( $wfob_id );
				if ( isset( $save_product_list[ $item_key ] ) ) {
					$product_id = absint( $_POST['product_id'] ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
					if ( ! self::is_product_viewable( $product_id ) || ! self::is_bump_item_product( $save_product_list[ $item_key ], $product_id ) ) {
						self::send_resp( $resp );
					}
					$params = array(
						'p'         => $product_id,
						'post_type' => array( 'product', 'product_variation' ),
					);
					$query      = new WP_Query( $params );

					global $wfob_product, $wfob_post, $wfob_qv_data;
					$wfob_qv_data = array_map( 'sanitize_text_field', wp_unslash( $_POST ) ); //phpcs:ignore WordPress.Security.NonceVerification.Missing

					if ( $query->have_posts() ) {
						while ( $query->have_posts() ) {
							$query->the_post();
							ob_start();
							global $post, $product;
							global $wfob_item_data;
							$wfob_item_data             = $save_product_list[ $item_key ];
							$wfob_item_data['item_key'] = $item_key;
							$wfob_item_data['cart_key'] = $cart_key;

							// checking for product is variation or subscription_variation variation

							if ( in_array( $product->get_type(), array( 'variation', 'subscription_variation' ), true ) ) {

								// stored child product object to our global variable
								// using this variable we
								$wfob_product = $product;
								$wfob_post    = $post;

								$parent_id = $product->get_parent_id();
								$product   = null; //phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
								$post      = get_post( $parent_id ); //phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
								$product   = wc_get_product( $parent_id ); //phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
								// we set global product  variable to parent product because of child product not description and title of of the product
								// i am using some woocommerce part like add-to-cart button quantity
								// this template using Global $product variation
							}

							$product->add_meta_data( 'wfob_cart_key', $cart_key );
							require_once __DIR__ . '/quick-view/qv-template.php';
							$html           = ob_get_clean();
							$resp['status'] = true;
							$resp['html']   = $html;
							break;
						}
					}
					wp_reset_postdata();
				}
				self::send_resp( $resp );
			}
		}

		public static function make_wpml_duplicate() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => __( 'Something went wrong', 'woofunnel-order-bump' ),
				'status' => false,
			);
			if ( isset( $_POST['trid'] ) && $_POST['trid'] > 0 && class_exists( 'SitePress' ) && method_exists( 'SitePress', 'get_original_element_id_by_trid' ) ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$trid          = absint( $_POST['trid'] ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$lang          = isset( $_POST['lang'] ) ? sanitize_text_field( wp_unslash( $_POST['lang'] ) ) : ''; //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$language_code = isset( $_POST['language_code'] ) ? sanitize_text_field( wp_unslash( $_POST['language_code'] ) ) : ''; //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$lang          = empty( $lang ) ? $language_code : $lang;

				$master_post_id = SitePress::get_original_element_id_by_trid( $trid );
				if ( false !== $master_post_id ) {
					global $sitepress;
					$duplicate_id = $sitepress->make_duplicate( $master_post_id, $lang );
					if ( is_int( $duplicate_id ) && $duplicate_id > 0 ) {
						WFOB_Common::get_duplicate_data( $duplicate_id, $master_post_id );

						$resp['redirect_url'] = add_query_arg(
							array(
								'section' => 'rules',
								'wfob_id' => $duplicate_id,
							),
							admin_url( 'admin.php?page=wfob' )
						);
						$resp['duplicate_id'] = $duplicate_id;
						$resp['status']       = true;
					}
				}
			}
			self::send_resp( $resp );
		}

		public static function preview_details() {
			self::check_nonce( true );
			$resp = array(
				'msg'    => '',
				'status' => false,
			);
			if ( isset( $_POST['wfob_id'] ) && absint( $_POST['wfob_id'] ) > 0 ) { //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$wfob_id            = absint( $_POST['wfob_id'] ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
				$post_data          = get_post( $wfob_id );
				$title              = $post_data->post_title;
				$post_status        = $post_data->post_status;
				$guid               = admin_url( 'admin.php?page=wfob&section=rules&wfob_id=' . $wfob_id );
				$productData        = WFOB_Common::get_bump_products( $wfob_id );
				$discount_type_keys = array(
					'fixed_discount_reg'    => __( 'on Regular Price', 'woofunnels-aero-checkout' ),
					'fixed_discount_sale'   => __( 'on Sale Price', 'woofunnels-aero-checkout' ),
					'percent_discount_reg'  => '% on Regular Price',
					'percent_discount_sale' => '% on Sale Price',
				);

				ob_start();
				?>
				<div class="wfob-fp-wrap preview_sec product_preview">

					<?php
					if ( is_array( $productData ) && count( $productData ) > 0 ) {
						?>
						<h3><?php esc_html_e( 'Products', 'woocommerce' ); ?></h3>
						<div class="wfob-sec">
							<div class="wfob-fp-offer-products">
								<?php
								foreach ( $productData as $product_val ) {
									$discount_type   = $product_val['discount_type'];
									$discount_amount = $product_val['discount_amount'];
									$discounted_val  = '';
									if ( $discount_amount > 0 ) {
										if ( false !== strpos( $discount_type, 'percent_discount_' ) ) {
											$discounted_val = $discount_amount . '' . $discount_type_keys[ $discount_type ];
										} else {
											$discounted_val = wc_price( $discount_amount ) . ' ' . $discount_type_keys[ $discount_type ];
										}
									}

									$string = $product_val['title'];
									if ( $product_val['quantity'] > 0 ) {
										$string .= ' x ' . $product_val['quantity'];
									}
									if ( '' !== $discounted_val ) {
										$string .= ' @ ' . $discounted_val;
									}
									echo '<p>' . esc_html( $string ) . '</p>';
								}
								?>

							</div>
						</div>
						<?php
					} else {
						echo '<p class="wfob-fp-offer-products">' . esc_html__( 'No Product Associated', 'woofunnels-order-bump' ) . '</p>';
					}
					?>
				</div>
				<?php
				$html                = ob_get_clean();
				$resp                = array(
					'msg'    => 'Settings Data saved',
					'status' => true,
				);
				$resp['wfob_id']     = $post_data;
				$resp['post_name']   = $title;
				$resp['launch_url']  = $guid;
				$resp['post_status'] = $post_status;
				$resp['html']        = $html;
			}
			self::send_resp( $resp );
		}

		public static function output_resp() {
			return self::$output_resp;
		}
	}

	WFOB_AJAX_Controller::init();
}
