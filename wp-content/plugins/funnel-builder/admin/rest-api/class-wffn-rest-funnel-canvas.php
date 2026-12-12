<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/**
 * Class WFFN_REST_Funnel_Canvas
 *
 * * @extends WP_REST_Controller
 */
if ( ! class_exists( 'WFFN_REST_Funnel_Canvas' ) ) {
	#[AllowDynamicProperties]
	class WFFN_REST_Funnel_Canvas extends WFFN_REST_Controller {

		public static $_instance = null;

		/**
		 * Route base.
		 *
		 * @var string
		 */

		protected $namespace = 'funnelkit-app';
		protected $rest_base = 'canvas/(?P<funnel_id>[\d]+)/nodes';

		public function __construct() {
			add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		}

		public static function get_instance() {
			if ( null === self::$_instance ) {
				self::$_instance = new self();
			}

			return self::$_instance;
		}

		/**
		 * Register the routes for taxes.
		 */
		public function register_routes() {
			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base,
				array(
					'args' => array(
						'funnel_id' => array(
							'description' => __( 'Unique funnel id.', 'funnel-builder' ),
							'type'        => 'integer',
						),
					),
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $this, 'get_nodes' ),
						'permission_callback' => array( $this, 'get_read_api_permission_check' ),
						'args'                => array(),
					),
				)
			);

			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . '/analytics',
				array(
					'args' => array(
						'funnel_id' => array(
							'description' => __( 'Unique funnel id.', 'funnel-builder' ),
							'type'        => 'integer',
						),
					),
					array(
						'methods'             => WP_REST_Server::EDITABLE,
						'callback'            => array( $this, 'get_analytics' ),
						'permission_callback' => array( $this, 'get_write_api_permission_check' ),
						'args'                => array(),
					),
				)
			);
		}

		public function get_read_api_permission_check() {
			return wffn_rest_api_helpers()->get_api_permission_check( 'funnel', 'read' );
		}

		public function get_write_api_permission_check() {
			return wffn_rest_api_helpers()->get_api_permission_check( 'funnel', 'write' );
		}

		/**
		 * @param WP_REST_Request $request
		 *
		 * @return WP_Error|WP_REST_Response
		 */
		public function get_nodes( $request ) {
			$funnel_id = $request->get_param( 'funnel_id' );

			$funnel = new WFFN_Funnel( $funnel_id );

			if ( ! $funnel instanceof WFFN_Funnel ) {
				return new WP_Error( 'woofunnels_rest_funnel_not_exists', __( 'Invalid funnel ID.', 'funnel-builder' ), array( 'status' => 404 ) );
			}
			$nodes_data  = $funnel->get_group_steps();
			$funnel_data = WFFN_REST_Funnels::get_instance()->get_funnel_data( $funnel_id );

			$nodes_data['steps_list'] = wffn_rest_api_helpers()->add_step_edit_details( $nodes_data['steps_list'] );
			$nodes_data['steps_list'] = apply_filters( 'wffn_rest_get_funnel_steps', $nodes_data['steps_list'], $funnel );

			return rest_ensure_response(
				array(
					'status'      => true,
					'data'        => $nodes_data,
					'funnel_data' => $funnel_data,
				)
			);
		}


		/**
		 * Callback for analytics endpoint
		 *
		 * @param WP_REST_Request $request
		 *
		 * @return WP_Error|WP_HTTP_Response|WP_REST_Response
		 */
		public function get_analytics( $request ) {
			$funnel_id = $request->get_param( 'funnel_id' );

			$funnel = new WFFN_Funnel( $funnel_id );

			if ( $funnel->get_id() === 0 ) {
				return new WP_Error( 'woofunnels_rest_funnel_not_exists', __( 'Invalid funnel ID.', 'funnel-builder' ), array( 'status' => 404 ) );
			}
			$data                     = $this->sanitize_custom( $request->get_body() );
			$nodes_data               = array();
			$nodes_data['steps_list'] = $this->prepare_analytics( $data['steps_list'] );

			return rest_ensure_response(
				array(
					'status' => true,
					'data'   => $nodes_data,
				)
			);
		}

		/**
		 * @param $type
		 * @param $step
		 *
		 * @return array|false|false[]
		 */
		public function get_node_analytics_data( $type, $step ) {
			if ( $type === 'optin' ) {
				return $this->get_optin_stats( $step );
			}
			if ( $type === 'optin_ty' ) {
				return $this->get_optin_ty_stats( $step );
			}
			if ( $type === 'landing' ) {
				return $this->get_landing_stats( $step );
			}
			if ( $type === 'wc_checkout' ) {
				return $this->get_checkout_stats( $step );
			}
			if ( $type === 'offer' ) {
				return $this->get_offer_stats( $step );
			}
			if ( $type === 'wc_thankyou' ) {
				return $this->get_ty_stats( $step );
			}
			if ( $type === 'bump' || 'wc_order_bump' === $type ) {
				return $this->get_bump_stats( $step );
			}

			return array();
		}

		/**
		 * @param $step_id
		 *
		 * @return int[]|void
		 */
		public function prepare_analytics( $steps ) {

			if ( ! is_array( $steps ) || 0 === count( $steps ) ) {
				return $steps;
			}

			global $wpdb;
			$data = array();

			/**
			 * Few third party plugins come in a way & customize our meta-query to get the variant IDs so we need to remove all filters associated to avoid these scenarios
			 */
			remove_all_filters( 'pre_get_posts' );

			$defult_args = array(
				'views'           => 0,
				'conversions'     => 0,
				'conversion_rate' => 0,
				'revenue'         => 0,
			);

			$get_all_data = $this->maybe_get_variants_ids( $steps );

			$steps = $get_all_data['steps'];

			foreach ( $steps as $step_id => $step ) {
				$data[ $step_id ] = $defult_args;
			}

			$ids = array_map( 'absint', array_keys( $steps ) );

			/*
			 * Get view and conversion data based on type
			 *
			 * 2 - Landing visited
			 * 3 - Landing converted
			 * 4 - Aero visited
			 * 5- Thank you visited
			 * 7 - Funnel session
			 * 8 - Optin visited
			 * 10 - Optin thank you visited
			 * 11 - Optin thank you converted
			 */
			$get_views = array();
			if ( count( $ids ) > 0 ) {
				/**
				 * View counts come from whoever records them. This plugin records
				 * none, so the default is an empty set and every step keeps the
				 * zeroes it was initialised with.
				 */
				$get_views = apply_filters(
					'wffn_report_views_rows',
					array(),
					array(
						'context'    => 'canvas_steps',
						'object_ids' => $ids,
					)
				);

				if ( is_array( $get_views ) && count( $get_views ) > 0 ) {
					foreach ( $get_views as $view_data ) {
						if ( isset( $data[ $view_data['object_id'] ] ) ) {
							$data[ $view_data['object_id'] ]['views']           = is_null( $view_data['views'] ) ? 0 : intval( $view_data['views'] );
							$data[ $view_data['object_id'] ]['conversions']    += empty( $view_data['converted'] ) ? 0 : intval( $view_data['converted'] );
							$data[ $view_data['object_id'] ]['revenue']        += empty( $view_data['revenue'] ) ? 0 : floatval( number_format( $view_data['revenue'], 2, '.', '' ) );
							$data[ $view_data['object_id'] ]['conversion_rate'] = $this->get_percentage( $data[ $view_data['object_id'] ]['views'], $data[ $view_data['object_id'] ]['conversions'] );
						}
					}
				}

				$data = $this->get_analytics_conversion_data( $data, $steps );

				/**
				 * merge variants analytics data in control and remove variants from step list
				 */
				if ( is_array( $get_all_data['variants'] ) && count( $get_all_data['variants'] ) > 0 ) {
					foreach ( $get_all_data['variants'] as $control_id => $item ) {
						if ( isset( $data[ $control_id ] ) ) {
							foreach ( $get_all_data['variants'][ $control_id ] as $v ) {
								if ( isset( $data[ $v ] ) ) {
									$data[ $control_id ]['views']           = $data[ $control_id ]['views'] + $data[ $v ]['views'];
									$data[ $control_id ]['conversions']    += $data[ $v ]['conversions'];
									$data[ $control_id ]['revenue']        += $data[ $v ]['revenue'];
									$data[ $control_id ]['conversion_rate'] = $this->get_percentage( $data[ $control_id ]['views'], $data[ $control_id ]['conversions'] );
									unset( $data[ $v ] );
								}
							}
						}
					}
				}

				return $data;
			}
		}

		/**
		 * get all variants ids for prepare analytics data
		 *
		 * @param $steps
		 *
		 * @return array
		 */
		public function maybe_get_variants_ids( $steps ) {
			$data = array(
				'steps'    => $steps,
				'variants' => array(),
			);
			if ( class_exists( 'WFFN_Pro_Core' ) ) {
				$op_ids = array_keys( $data['steps'], 'optin', true );
				foreach ( $op_ids as $op_id ) {
					$op_step = WFFN_Pro_Core()->steps->get_integration_object( 'optin' );
					if ( $op_step instanceof WFFN_Pro_Step ) {
						$op_variants = $op_step->maybe_get_ab_variants( $op_id );
						if ( is_array( $op_variants ) && count( $op_variants ) > 0 ) {
							$data['variants'][ $op_id ] = $op_variants;
							foreach ( $op_variants as $op_variant ) {
								$data['steps'][ $op_variant ] = 'optin';
							}
						}
					}
				}

				$opt_ids = array_keys( $data['steps'], 'optin_ty', true );
				foreach ( $opt_ids as $opt_id ) {
					$opt_step = WFFN_Pro_Core()->steps->get_integration_object( 'optin_ty' );
					if ( $opt_step instanceof WFFN_Pro_Step ) {
						$opt_variants = $opt_step->maybe_get_ab_variants( $opt_id );
						if ( is_array( $opt_variants ) && count( $opt_variants ) > 0 ) {
							$data['variants'][ $opt_id ] = $opt_variants;
							foreach ( $opt_variants as $opt_variant ) {
								$data['steps'][ $opt_variant ] = 'optin_ty';
							}
						}
					}
				}

				$lp_ids = array_keys( $data['steps'], 'landing', true );
				foreach ( $lp_ids as $lp_id ) {
					$lp_step = WFFN_Pro_Core()->steps->get_integration_object( 'landing' );
					if ( $lp_step instanceof WFFN_Pro_Step ) {
						$lp_variants = $lp_step->maybe_get_ab_variants( $lp_id );
						if ( is_array( $lp_variants ) && count( $lp_variants ) > 0 ) {
							$data['variants'][ $lp_id ] = $lp_variants;
							foreach ( $lp_variants as $lp_variant ) {
								$data['steps'][ $lp_variant ] = 'landing';
							}
						}
					}
				}

				$ch_ids = array_keys( $data['steps'], 'wc_checkout', true );
				foreach ( $ch_ids as $ch_id ) {
					$ch_step = WFFN_Pro_Core()->steps->get_integration_object( 'wc_checkout' );
					if ( $ch_step instanceof WFFN_Pro_Step ) {
						$ch_variants = $ch_step->maybe_get_ab_variants( $ch_id );
						if ( is_array( $ch_variants ) && count( $ch_variants ) > 0 ) {
							$data['variants'][ $ch_id ] = $ch_variants;
							foreach ( $ch_variants as $ch_variant ) {
								$data['steps'][ $ch_variant ] = 'wc_checkout';
							}
						}
					}
				}

				$ty_ids = array_keys( $data['steps'], 'wc_thankyou', true );
				foreach ( $ty_ids as $ty_id ) {
					$ty_step = WFFN_Pro_Core()->steps->get_integration_object( 'wc_thankyou' );
					if ( $ty_step instanceof WFFN_Pro_Step ) {
						$ty_variants = $ty_step->maybe_get_ab_variants( $ty_id );
						if ( is_array( $ty_variants ) && count( $ty_variants ) > 0 ) {
							$data['variants'][ $ty_id ] = $ty_variants;
							foreach ( $ty_variants as $ty_variant ) {
								$data['steps'][ $ty_variant ] = 'wc_thankyou';
							}
						}
					}
				}

				$ob_ids = array_keys( $data['steps'], 'wc_order_bump', true );
				foreach ( $ob_ids as $ob_id ) {
					$ob_step = WFFN_Pro_Core()->substeps->get_integration_object( 'wc_order_bump' );
					if ( $ob_step instanceof WFFN_Pro_Substep ) {
						$ob_variants = $ob_step->maybe_get_ab_variants( $ob_id );
						if ( is_array( $ob_variants ) && count( $ob_variants ) > 0 ) {
							$data['variants'][ $ob_id ] = $ob_variants;
							foreach ( $ob_variants as $ob_variant ) {
								$data['steps'][ $ob_variant ] = 'wc_order_bump';
							}
						}
					}
				}

				if ( class_exists( 'WFOCU_Common' ) ) {
					$of_ids = array_keys( $data['steps'], 'offer', true );
					foreach ( $of_ids as $of_id ) {
						$of_variants = $this->maybe_get_offer_ab_variants( $of_id );
						if ( is_array( $of_variants ) && count( $of_variants ) > 0 ) {
							$data['variants'][ $of_id ] = $of_variants;
							foreach ( $of_variants as $of_variant ) {
								$data['steps'][ $of_variant ] = 'offer';
							}
						}
					}
				}
			}

			return $data;
		}

		/**
		 * prepare analytics conversion data which steps data not store in report table
		 *
		 * @param $data
		 * @param $steps
		 *
		 * @return array
		 */
		public function get_analytics_conversion_data( $data, $steps ) {
			global $wpdb;
			$converted_data = array();
			/**
			 * get optin converted data
			 */
			$optin_ids = array_keys( $steps, 'optin', true );
			if ( count( $optin_ids ) > 0 ) {
				$optin_ids = array_map( 'absint', $optin_ids );

				$get_optin_record = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- direct core-table operation used for bulk/maintenance work where the per-row core APIs are prohibitive; request-scoped read, no persistent cache layer applies.
					$wpdb->prepare(
						"SELECT step_id as 'object_id', COUNT(id) as 'converted', 0 as 'revenue' FROM " . $wpdb->prefix . 'bwf_optin_entries WHERE step_id IN ( ' . implode( ', ', array_fill( 0, count( $optin_ids ), '%d' ) ) . ' ) GROUP BY step_id',
						$optin_ids
					),
					ARRAY_A
				);

				$db_error = WFFN_Common::maybe_wpdb_error( $wpdb );
				if ( true === $db_error['db_error'] ) {
					WFFN_Core()->logger->log( 'canvas optin analytics error : ' . wp_json_encode( $wpdb->last_error ) . '  query ' . wp_json_encode( $wpdb->last_query ), 'wffn-failed-query', true );
				} else {
					$converted_data = array_merge( $converted_data, $get_optin_record );
				}
			}

			/**
			 * get checkout converted and revenue data
			 */
			$checkout_ids = array_keys( $steps, 'wc_checkout', true );
			if ( count( $checkout_ids ) > 0 ) {
				$checkout_ids = array_map( 'absint', $checkout_ids );

				$get_checkout_record = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- direct core-table operation used for bulk/maintenance work where the per-row core APIs are prohibitive; request-scoped read, no persistent cache layer applies.
					$wpdb->prepare(
						"SELECT conv.step_id AS 'object_id', conv.source_id AS 'source_id', COUNT( conv.step_id ) AS 'converted', SUM(conv.checkout_total) AS 'revenue', SUM(conv.bump_total) AS 'bump_revenue', SUM(conv.offer_total) AS 'offer_revenue' FROM " . $wpdb->prefix . 'bwf_conversion_tracking AS conv WHERE type=2 AND conv.step_id IN ( ' . implode( ', ', array_fill( 0, count( $checkout_ids ), '%d' ) ) . ' ) GROUP BY conv.step_id, conv.source_id',
						$checkout_ids
					),
					ARRAY_A
				);

				$db_error = WFFN_Common::maybe_wpdb_error( $wpdb );
				if ( true === $db_error['db_error'] ) {
					WFFN_Core()->logger->log( 'canvas checkout analytics error : ' . wp_json_encode( $wpdb->last_error, true ) . '  query ' . wp_json_encode( $wpdb->last_query, true ), 'wffn-failed-query', true );
				} else {
					$converted_data = array_merge( $converted_data, $get_checkout_record );
				}
			}

			/**
			 * get offer view, converted and revenue data
			 */
			$offer_ids = array_keys( $steps, 'offer', true );
			if ( count( $offer_ids ) > 0 ) {
				$offer_ids = array_map( 'absint', $offer_ids );

				$get_offer_record = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- direct core-table operation used for bulk/maintenance work where the per-row core APIs are prohibitive; request-scoped read, no persistent cache layer applies.
					$wpdb->prepare(
						'SELECT object_id, COUNT(CASE WHEN action_type_id = 4 THEN 1 END) AS `converted`, COUNT(CASE WHEN action_type_id = 2 THEN 1 END) AS `views`, SUM(value) as revenue FROM ' . $wpdb->prefix . 'wfocu_event WHERE object_id IN ( ' . implode( ', ', array_fill( 0, count( $offer_ids ), '%d' ) ) . " ) AND (action_type_id = '2' OR action_type_id = '4' ) GROUP BY object_id",
						$offer_ids
					),
					ARRAY_A
				);

				$db_error = WFFN_Common::maybe_wpdb_error( $wpdb );
				if ( true === $db_error['db_error'] ) {
					WFFN_Core()->logger->log( 'canvas offer analytics error : ' . wp_json_encode( $wpdb->last_error ) . '  query ' . wp_json_encode( $wpdb->last_query ), 'wffn-failed-query', true );
				} else {
					$converted_data = array_merge( $converted_data, $get_offer_record );
				}
			}

			/**
			 * get bump view, converted and revenue data
			 */
			$bump_ids = array_keys( $steps, 'wc_order_bump', true );
			if ( count( $bump_ids ) > 0 ) {
				$get_bump_record = array();

				// Query each bump ID separately using wfob_stats table
				foreach ( $bump_ids as $bump_id ) {
					$bump_result = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- direct operation on the plugin's own custom table; WordPress provides no CRUD or object-cache API for it.
						$wpdb->prepare(
							"SELECT %d as 'object_id',
							COUNT(CASE WHEN bump.converted = 1 THEN 1 END) AS `converted`,
							COUNT(bump.ID) as views,
							SUM(CASE WHEN bump.converted = 1 THEN CAST(bump.total AS DECIMAL(10,2)) ELSE 0 END) as 'revenue'
							FROM {$wpdb->prefix}wfob_stats AS bump
							WHERE bump.bid = %d",
							$bump_id,
							$bump_id
						),
						ARRAY_A
					);
					if ( ! empty( $bump_result ) ) {
						$get_bump_record[] = $bump_result[0];
					}
				}

				$db_error = WFFN_Common::maybe_wpdb_error( $wpdb );
				if ( true === $db_error['db_error'] ) {
					WFFN_Core()->logger->log( 'canvas bump analytics error : ' . wp_json_encode( $wpdb->last_error ) . '  query ' . wp_json_encode( $wpdb->last_query ), 'wffn-failed-query', true );
				} else {
					$converted_data = array_merge( $converted_data, $get_bump_record );
				}
			}

			if ( count( $converted_data ) > 0 ) {
				foreach ( $converted_data as $item ) {
					if ( isset( $data[ $item['object_id'] ] ) ) {
						$data[ $item['object_id'] ]['views']           = empty( $item['views'] ) ? $data[ $item['object_id'] ]['views'] : intval( $item['views'] );
						$data[ $item['object_id'] ]['conversions']    += empty( $item['converted'] ) ? 0 : intval( $item['converted'] );
						$data[ $item['object_id'] ]['revenue']        += empty( $item['revenue'] ) ? 0 : floatval( number_format( $item['revenue'], 2, '.', '' ) );
						$data[ $item['object_id'] ]['conversion_rate'] = $this->get_percentage( $data[ $item['object_id'] ]['views'], $data[ $item['object_id'] ]['conversions'] );

						if ( isset( $item['source_id'] ) && array_key_exists( $item['source_id'], $data ) ) {
							/**
							 * Attributed Revenue: the landing/sales step (source_id) gets
							 * checkout + bump + offer, not just checkout -- bump_revenue/
							 * offer_revenue only exist on checkout-sourced $converted_data
							 * items (the only query that carries source_id at all; wfob_stats/
							 * wfocu_event have no source_id column to attribute by). The
							 * checkout term's own pre-existing fallback (empty revenue ->
							 * use the step's own just-updated revenue) is left exactly as it
							 * was -- bump/offer are purely additive on top of it, not a
							 * rewrite of that existing logic.
							 */
							$checkout_component = empty( $item['revenue'] ) ? $data[ $item['object_id'] ]['revenue'] : floatval( number_format( $item['revenue'], 2, '.', '' ) );
							$bump_component     = empty( $item['bump_revenue'] ) ? 0 : floatval( number_format( $item['bump_revenue'], 2, '.', '' ) );
							$offer_component    = empty( $item['offer_revenue'] ) ? 0 : floatval( number_format( $item['offer_revenue'], 2, '.', '' ) );

							$data[ $item['source_id'] ]['revenue'] = $data[ $item['source_id'] ]['revenue'] + $checkout_component + $bump_component + $offer_component;
						}
					}
				}
			}

			return $data;
		}

		/**
		 * @param $control_id
		 *
		 * @return array
		 */
		public function maybe_get_offer_ab_variants( $control_id ) {
			$variants = array();
			$args     = array(
				'post_type'      => WFOCU_Common::get_offer_post_type_slug(),
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => '-1',
				'meta_query'     => array( //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_bwf_ab_variation_of',
						'compare' => '=',
						'value'   => $control_id,
					),
				),
			);
			$q        = new WP_Query( $args );
			if ( $q->found_posts > 0 ) {
				foreach ( $q->posts as $variant ) {
					$variants[] = $variant->ID;
				}
			}

			return $variants;
		}

		/**
		 * @param $step_id
		 *
		 * @return array|false[]
		 */
		public function get_optin_stats( $step_id ) {
			global $wpdb;
			$ids        = array();
			$date_query = '';
			$view_type  = 8;

			$data = array(
				'views'           => 0,
				'conversions'     => 0,
				'conversion_rate' => 0,
				'revenue'         => 0,
			);

			if ( 0 === intval( $step_id ) ) {
				return $data;
			}

			if ( ! class_exists( 'WFOPP_Core' ) || ! class_exists( 'WFFN_Optin_Contacts_Analytics' ) ) {
				return $data;
			}

			if ( class_exists( 'WFFN_Pro_Core' ) ) {
				$get_step = WFFN_Pro_Core()->steps->get_integration_object( 'optin' );
				if ( $get_step instanceof WFFN_Pro_Step ) {
					$ids = $get_step->maybe_get_ab_variants( $step_id );
				}
			}

			$ids[] = $step_id;

			$ids = array_map( 'absint', $ids );

			$get_optin_record = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT COUNT(id) as cn FROM ' . $wpdb->prefix . 'bwf_optin_entries WHERE step_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) ORDER BY step_id ASC',
					$ids
				),
				ARRAY_A
			); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from $wpdb->prefix, ids bound via %d; direct operation on the plugin's own custom table; WordPress provides no CRUD or object-cache API for it.
			if ( method_exists( 'WFFN_Common', 'maybe_wpdb_error' ) ) {
				$db_error = WFFN_Common::maybe_wpdb_error( $wpdb );
				if ( true === $db_error['db_error'] ) {
					return $db_error;
				}
			}

			if ( is_array( $get_optin_record ) && count( $get_optin_record ) > 0 ) {
				$data['conversions'] = intval( $get_optin_record['cn'] );

			}

			/** Empty by default: this plugin records no views, so the zeroes stand. */
			$get_data = apply_filters(
				'wffn_report_views_row',
				array(),
				array(
					'context'    => 'step_stats',
					'object_ids' => $ids,
					'view_type'  => $view_type,
				)
			);

			if ( is_array( $get_data ) && count( $get_data ) > 0 ) {
				$data['views']           = is_null( $get_data['viewed'] ) ? 0 : intval( $get_data['viewed'] );
				$data['conversion_rate'] = $this->get_percentage( $get_data['viewed'], $data['conversions'] );
			}

			return $data;
		}

		/**
		 * @param $step_id
		 *
		 * @return array|false[]
		 */
		public function get_optin_ty_stats( $step_id ) {
			global $wpdb;
			$ids          = array();
			$date_query   = '';
			$view_type    = 10;
			$convert_type = 11;

			$data = array(
				'views'           => 0,
				'conversions'     => 0,
				'conversion_rate' => 0,
				'revenue'         => 0,
			);

			if ( ! class_exists( 'WFOPP_Core' ) || ! class_exists( 'WFFN_Optin_Contacts_Analytics' ) ) {
				return $data;
			}

			if ( 0 === intval( $step_id ) ) {
				return $data;
			}

			if ( class_exists( 'WFFN_Pro_Core' ) ) {
				$get_step = WFFN_Pro_Core()->steps->get_integration_object( 'optin_ty' );
				if ( $get_step instanceof WFFN_Pro_Step ) {
					$ids = $get_step->maybe_get_ab_variants( $step_id );
				}
			}
			$ids[]    = $step_id;
			$step_ids = implode( ',', $ids );

			/** Empty by default: this plugin records no views, so the zeroes stand. */
			$get_data = apply_filters(
				'wffn_report_views_row',
				array(),
				array(
					'context'      => 'step_stats',
					'object_ids'   => $ids,
					'view_type'    => $view_type,
					'convert_type' => $convert_type,
				)
			);

			if ( is_array( $get_data ) && count( $get_data ) > 0 ) {
				$data['views']           = is_null( $get_data['viewed'] ) ? 0 : intval( $get_data['viewed'] );
				$data['conversions']     = is_null( $get_data['converted'] ) ? 0 : intval( $get_data['converted'] );
				$data['conversion_rate'] = $this->get_percentage( $get_data['viewed'], $get_data['converted'] );
			}

			return $data;
		}

		/**
		 * @param $step_id
		 *
		 * @return array|false[]
		 */
		public function get_landing_stats( $step_id ) {

			global $wpdb;
			$ids          = array();
			$date_query   = '';
			$view_type    = 2;
			$convert_type = 3;

			$data = array(
				'views'           => 0,
				'conversions'     => 0,
				'conversion_rate' => 0,
				'revenue'         => 0,
			);

			if ( 0 === intval( $step_id ) ) {
				return $data;
			}

			if ( class_exists( 'WFFN_Pro_Core' ) ) {
				$get_step = WFFN_Pro_Core()->steps->get_integration_object( 'landing' );
				if ( $get_step instanceof WFFN_Pro_Step ) {
					$ids = $get_step->maybe_get_ab_variants( $step_id );
				}
			}

			$ids[] = $step_id;

			$step_ids = implode( ',', $ids );

			/** Empty by default: this plugin records no views, so the zeroes stand. */
			$get_data = apply_filters(
				'wffn_report_views_row',
				array(),
				array(
					'context'      => 'step_stats',
					'object_ids'   => $ids,
					'view_type'    => $view_type,
					'convert_type' => $convert_type,
				)
			);

			if ( is_array( $get_data ) && count( $get_data ) > 0 ) {
				$data['views']           = is_null( $get_data['viewed'] ) ? 0 : intval( $get_data['viewed'] );
				$data['conversions']     = is_null( $get_data['converted'] ) ? 0 : intval( $get_data['converted'] );
				$data['conversion_rate'] = $this->get_percentage( $get_data['viewed'], $get_data['converted'] );
			}

			return $data;
		}

		/**
		 * @param $step_id
		 *
		 * @return array|false[]
		 */
		public function get_checkout_stats( $step_id ) {
			global $wpdb;

			$data = array(
				'views'           => 0,
				'conversions'     => 0,
				'conversion_rate' => 0,
				'revenue'         => 0,
			);

			$date_query = '';
			$view_type  = 4;

			if ( 0 === intval( $step_id ) ) {
				return $data;
			}

			if ( ! class_exists( 'WFACP_Contacts_Analytics' ) || version_compare( WFACP_VERSION, '2.0.7', '<' ) || ( class_exists( 'WFOB_Core' ) && version_compare( WFOB_VERSION, '1.8,1', '<=' ) ) ) {
				return $data;
			}

			if ( class_exists( 'WFFN_Pro_Core' ) ) {
				$get_step = WFFN_Pro_Core()->steps->get_integration_object( 'wc_checkout' );
				if ( $get_step instanceof WFFN_Pro_Step ) {
					$ids = $get_step->maybe_get_ab_variants( $step_id );
				}
			}
			$ids[] = $step_id;

			$ids = array_map( 'absint', $ids );

			$get_all_checkout_records = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT SUM(total_revenue) as 'total_revenue',COUNT(ID) as cn FROM " . $wpdb->prefix . 'wfacp_stats WHERE wfacp_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) ORDER BY wfacp_id ASC',
					$ids
				),
				ARRAY_A
			); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from $wpdb->prefix, ids bound via %d; direct operation on the plugin's own custom table; WordPress provides no CRUD or object-cache API for it.
			if ( method_exists( 'WFFN_Common', 'maybe_wpdb_error' ) ) {
				$db_error = WFFN_Common::maybe_wpdb_error( $wpdb );
				if ( true === $db_error['db_error'] ) {
					return $db_error;
				}
			}

			if ( is_array( $get_all_checkout_records ) && count( $get_all_checkout_records ) > 0 ) {

				$data['revenue']     = is_null( $get_all_checkout_records['total_revenue'] ) ? 0 : floatval( number_format( $get_all_checkout_records['total_revenue'], 2, '.', '' ) );
				$data['conversions'] = intval( $get_all_checkout_records['cn'] );

			}

			/** Empty by default: this plugin records no views, so the zeroes stand. */
			$get_data = apply_filters(
				'wffn_report_views_row',
				array(),
				array(
					'context'    => 'step_stats',
					'object_ids' => $ids,
					'view_type'  => $view_type,
				)
			);

			if ( is_array( $get_data ) && count( $get_data ) > 0 ) {
				$data['views']           = is_null( $get_data['viewed'] ) ? 0 : intval( $get_data['viewed'] );
				$data['conversion_rate'] = $this->get_percentage( $get_data['viewed'], $data['conversions'] );
			}

			return $data;
		}

		/**
		 * @param $step_id
		 *
		 * @return array|false[]
		 */
		public function get_offer_stats( $step_id ) {
			global $wpdb;

			$data = array(
				'views'           => 0,
				'conversions'     => 0,
				'conversion_rate' => 0,
				'revenue'         => 0,
			);

			if ( 0 === intval( $step_id ) ) {
				return $data;
			}

			if ( ! class_exists( 'WFOCU_Core' ) || ! class_exists( 'WFOCU_Contacts_Analytics' ) || ! version_compare( WFOCU_VERSION, '2.2.0', '>=' ) ) {
				return $data;
			}

			$get_data = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(CASE WHEN action_type_id = 4 THEN 1 END) AS `converted`, COUNT(CASE WHEN action_type_id = 2 THEN 1 END) AS `viewed`, object_id  as 'offer', action_type_id, SUM(value) as revenue FROM " . $wpdb->prefix . "wfocu_event WHERE object_id = %d AND (action_type_id = '2' OR action_type_id = '4' ) GROUP BY object_id", absint( $step_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from $wpdb->prefix, ids bound via %d; direct operation on the plugin's own custom table; WordPress provides no CRUD or object-cache API for it.
			if ( method_exists( 'WFFN_Common', 'maybe_wpdb_error' ) ) {
				$db_error = WFFN_Common::maybe_wpdb_error( $wpdb );
				if ( true === $db_error['db_error'] ) {
					return $db_error;
				}
			}

			if ( is_array( $get_data ) && count( $get_data ) > 0 ) {
				$data['views']           = is_null( $get_data['viewed'] ) ? 0 : intval( $get_data['viewed'] );
				$data['conversions']     = is_null( $get_data['converted'] ) ? 0 : intval( $get_data['converted'] );
				$data['revenue']         = isset( $get_data['revenue'] ) && ! is_null( $get_data['revenue'] ) ? floatval( number_format( $get_data['revenue'], 2, '.', '' ) ) : 0;
				$data['conversion_rate'] = $this->get_percentage( $get_data['viewed'], $get_data['converted'] );

			}

			return $data;
		}

		/**
		 * @param $step_id
		 *
		 * @return array|false[]
		 */
		public function get_ty_stats( $step_id ) {
			global $wpdb;

			$data = array(
				'views'       => 0,
				'revenue'     => 0,
				'conversions' => 0,
			);

			$date_query = '';
			$view_type  = 5;

			if ( 0 === intval( $step_id ) ) {
				return $data;
			}

			if ( class_exists( 'WFFN_Pro_Core' ) ) {
				$get_step = WFFN_Pro_Core()->steps->get_integration_object( 'wc_thankyou' );
				if ( $get_step instanceof WFFN_Pro_Step ) {
					$ids = $get_step->maybe_get_ab_variants( $step_id );
				}
			}
			$ids[] = $step_id;

			$step_ids = implode( ',', $ids );

			/** Empty by default: this plugin records no views, so the zeroes stand. */
			$get_data = apply_filters(
				'wffn_report_views_row',
				array(),
				array(
					'context'    => 'step_stats',
					'object_ids' => $ids,
					'view_type'  => $view_type,
				)
			);

			if ( is_array( $get_data ) && count( $get_data ) > 0 ) {
				$data['views'] = is_null( $get_data['viewed'] ) ? 0 : intval( $get_data['viewed'] );
			}

			return $data;
		}

		/**
		 * @param $step_id
		 *
		 * @return array|false[]|int[]
		 */
		public function get_bump_stats( $step_id ) {

			global $wpdb;

			$data = array(
				'views'           => 0,
				'conversions'     => 0,
				'conversion_rate' => 0,
				'revenue'         => 0,
			);

			if ( 0 === intval( $step_id ) ) {
				return $data;
			}

			if ( ! class_exists( 'WFOB_Core' ) || version_compare( WFOB_VERSION, '1.8,1', '<=' ) ) {
				return $data;
			}

			$get_query = $wpdb->prepare(
				"SELECT
				COUNT(CASE WHEN bump.converted = 1 THEN 1 END) AS `converted`,
				COUNT(bump.ID) as viewed,
				SUM(CASE WHEN bump.converted = 1 THEN CAST(bump.total AS DECIMAL(10,2)) ELSE 0 END) as 'revenue'
				FROM " . $wpdb->prefix . 'wfob_stats' . ' AS bump
				WHERE bump.bid = %d',
				$step_id
			);

			$get_data = $wpdb->get_row( $get_query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- direct operation on the plugin's own custom table; WordPress provides no CRUD or object-cache API for it.
			if ( method_exists( 'WFFN_Common', 'maybe_wpdb_error' ) ) {
				$db_error = WFFN_Common::maybe_wpdb_error( $wpdb );
				if ( true === $db_error['db_error'] ) {
					return $db_error;
				}
			}

			if ( is_array( $get_data ) && count( $get_data ) > 0 ) {
				$data['views']           = is_null( $get_data['viewed'] ) ? 0 : intval( $get_data['viewed'] );
				$data['conversions']     = is_null( $get_data['converted'] ) ? 0 : intval( $get_data['converted'] );
				$data['revenue']         = isset( $get_data['revenue'] ) && ! is_null( $get_data['revenue'] ) ? floatval( number_format( $get_data['revenue'], 2, '.', '' ) ) : 0;
				$data['conversion_rate'] = $this->get_percentage( $get_data['viewed'], $get_data['converted'] );

			}

			return $data;
		}

		/**
		 * Prepare canvas data from list step
		 *
		 * @param $step
		 *
		 * @return array
		 */
		public function map_list_step( $step ) {

			if ( is_object( $step ) ) {
				$step = (array) $step;
			}

			if ( ! empty( $step['_data'] ) && is_object( $step['_data'] ) ) {
				$step['_data'] = (array) $step['_data'];
			}

			$view_link = ! empty( $step['_data']['view'] ) ? $step['_data']['view'] : '';

			if ( 'wc_order_bump' === $step['type'] && isset( $step['checkout_id'] ) ) {
				if ( 0 === absint( $step['checkout_id'] ) && function_exists( 'wc_get_checkout_url' ) ) {
					$view_link = wc_get_checkout_url();
				} else {
					$ch_post = get_post( $step['checkout_id'] );
					if ( $ch_post instanceof WP_Post ) {
						$view_link = $this->get_base_url( $ch_post );

					}
				}
			}

			return array(
				'type'  => ! empty( $step['type'] ) ? $step['type'] : '',
				'id'    => ! empty( $step['id'] ) ? $step['id'] : 0,
				'title' => ! empty( $step['_data']['title'] ) ? $step['_data']['title'] : '',
				'tags'  => ! empty( $step['tags'] ) ? $step['tags'] : array(),
				'links' => array(
					array(
						'title' => __( 'Edit', 'funnel-builder' ),
						'type'  => 'edit_link',
						'link'  => ! empty( $step['_data']['edit'] ) ? $step['_data']['edit'] : '',
					),
					array(
						'title'  => __( 'Preview', 'funnel-builder' ),
						'type'   => 'preview',
						'target' => '_blank',
						'link'   => $view_link,
					),
				),
				'stats' => array(
					'views'           => 0,
					'conversions'     => 0,
					'conversion_rate' => 0,
					'revenue'         => 0,
				),
				'_data' => ! empty( $step['_data'] ) ? $step['_data'] : array(),
			);
		}

		public function maybe_canvas_substeps_mode( $canvas_data, $new_step, $funnel ) {
			$step_data = array();
			if ( ! empty( $canvas_data ) ) {
				$funnel->maybe_update_canvas( $new_step['id'], $canvas_data );
				$prepare_data                                  = array();
				$prepare_data['steps_list']                    = array();
				$prepare_data['groups']                        = array();
				$prepare_data['steps_list'][ $new_step['id'] ] = self::get_instance()->map_list_step( $new_step );
				$prepare_data['groups'][0]                     = array(
					'type'     => $new_step['type'],
					'id'       => $new_step['id'],
					'substeps' => array(),
				);
				$prepare_data['steps_list']                    = wffn_rest_api_helpers()->add_step_edit_details( $prepare_data['steps_list'] );
				$prepare_data['steps_list']                    = apply_filters( 'wffn_rest_get_funnel_steps', $prepare_data['steps_list'], false );

				return $prepare_data;
			}

			return $step_data;
		}
	}


	return WFFN_REST_Funnel_Canvas::get_instance();
}
