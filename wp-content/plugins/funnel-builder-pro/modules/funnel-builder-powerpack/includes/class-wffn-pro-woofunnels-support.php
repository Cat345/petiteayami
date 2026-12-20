<?php
defined( 'ABSPATH' ) || exit;
if ( ! class_exists( 'WFFN_Pro_WooFunnels_Support' ) ) {
	#[AllowDynamicProperties]
	class WFFN_Pro_WooFunnels_Support {

		public static $_instance = null;
		/** Can't be change this further, as is used for license activation */
		public $full_name = '';
		public $is_license_needed = true;
		/**
		 * @var WooFunnels_License_check
		 */
		public $license_instance;
		protected $encoded_basename = '';

		public function __construct() {

			$this->encoded_basename = sha1( WFFN_PRO_PLUGIN_BASENAME );
			$this->full_name        = WFFN_PRO_FULL_NAME;

			add_filter( 'woofunnels_plugins_license_needed', array( $this, 'add_license_support' ), 10 );
			add_action( 'init', array( $this, 'init_licensing' ), 12 );
			add_action( 'woofunnels_licenses_submitted', array( $this, 'process_licensing_form' ) );
			add_action( 'woofunnels_deactivate_request', array( $this, 'maybe_process_deactivation' ) );

			add_filter( 'woofunnels_default_reason_' . WFFN_PRO_PLUGIN_BASENAME, function () {
				return 1;
			} );
			add_filter( 'woofunnels_default_reason_default', function () {
				return 1;
			} );

		add_action( 'admin_menu', array( $this, 'add_menus' ), 81 );

		// Register Pro usage collector filter hook with higher priority than Lite (10) and Basic (20)
		// This ensures Pro can override Lite/Basic registration
		// Use wrapper function to prevent "class not found" errors
		add_filter( 'woofunnels_register_usage_collectors', array( $this, 'register_pro_usage_collector' ), 50, 1 );

		/**
		 * Payload-completeness override for Pro. Not a consent gate -- see the
		 * method's docblock for the difference. Consent lives in WFFN_Pro_DB,
		 * which writes the opt-in once and then leaves it to the site.
		 *
		 * Registered here rather than from a collector, because this class is
		 * instantiated on plugins_loaded in every request context -- admin, REST,
		 * WP-CLI and cron. The gate is read from cron, including from the
		 * per-collector `fk_tracker_collect` events, and each of those runs in its
		 * own request that instantiates only its own collector. A filter added in a
		 * collector constructor is therefore absent in every event except that one
		 * collector's, which is how the cutoff override came to be missing for the
		 * WooCommerce and Bundles collectors.
		 */
		add_filter( 'woofunnels_should_collect_plugin_usage_data', array( $this, 'override_plugin_usage_data_check' ), 999 );

	}

		/**
		 * @return WFFN_Pro_WooFunnels_Support|null
		 */
		public static function get_instance() {
			if ( null === self::$_instance ) {
				self::$_instance = new self;
			}

			return self::$_instance;
		}

		/**
		 * Pro collects plugin-specific usage data on every install, with no cutoff.
		 *
		 * WFFN_Usage_Collector::should_collect_plugin_usage_data() otherwise returns
		 * false for any install whose fk_fb_active_date['lite'] is missing or falls on
		 * or before the Lite cutoff date -- which is every install that was already
		 * active before that option started being written. That silently drops the
		 * funnel-builder, WooCommerce-advanced and Bundles blocks from the payload,
		 * and a payload with no funnel-builder block is classified v1.0 by the
		 * importer, which then stops updating the site's row altogether.
		 *
		 * @param bool $should_collect Whether the host plugin's rule allows collection.
		 *
		 * @return bool
		 */
		public function override_plugin_usage_data_check( $should_collect ) {
			return defined( 'WFFN_PRO_VERSION' ) ? true : (bool) $should_collect;
		}

		/**
		 * Register Pro usage collector via filter hook
		 * Wrapper function that loads class file if needed
		 * Core filter already handles compatibility checks
		 *
		 * @param array $collectors Existing collectors
		 * @return array
		 */
		public function register_pro_usage_collector( $collectors ) {
			// Try to load the class file if it hasn't been loaded yet
			if ( ! class_exists( 'WFFN_Usage_Collector_Pro' ) ) {
				// Try to load the Pro usage collector class file
				$usage_collector_file = defined( 'WFFN_PRO_PLUGIN_DIR' ) ? WFFN_PRO_PLUGIN_DIR . '/includes/class-wffn-usage-collector-pro.php' : '';
				if ( empty( $usage_collector_file ) ) {
					$usage_collector_file = WP_PLUGIN_DIR . '/funnel-builder-pro/modules/funnel-builder-powerpack/includes/class-wffn-usage-collector-pro.php';
				}

				if ( file_exists( $usage_collector_file ) ) {
					require_once $usage_collector_file;
				}
			}

			// Register if Pro usage collector class exists
			// Core filter already handles compatibility checks
			if ( class_exists( 'WFFN_Usage_Collector_Pro' ) ) {
				return WFFN_Usage_Collector_Pro::add_to_registry( $collectors );
			}
			return $collectors;
		}

		public function woofunnels_page() {
			if ( null === filter_input( INPUT_GET, 'tab', FILTER_UNSAFE_RAW ) ) {
				WooFunnels_dashboard::$selected = 'licenses';
			}
			WooFunnels_dashboard::load_page();
		}

		/**
		 * License management helper function to create a slug that is friendly with edd
		 *
		 * @param $name
		 *
		 * @return string|string[]|null
		 */
		public function slugify_module_name( $name ) {
			return preg_replace( '/[^a-zA-Z0-9_\s]/', '', str_replace( ' ', '_', strtolower( $name ) ) );
		}

		public function add_license_support( $plugins ) {
			$status  = 'invalid';
			$renew   = 'Please Activate';
			$license = array(
				'key'     => '',
				'email'   => '',
				'expires' => '',
			);

			$plugins_in_database = WooFunnels_License_check::get_plugins();

			if ( is_array( $plugins_in_database ) && isset( $plugins_in_database[ $this->encoded_basename ] ) && count( $plugins_in_database[ $this->encoded_basename ] ) > 0 ) {
				$status  = 'active';
				$renew   = '';
				$license = array(
					'key'     => $plugins_in_database[ $this->encoded_basename ]['data_extra']['api_key'],
					'email'   => $plugins_in_database[ $this->encoded_basename ]['data_extra']['license_email'],
					'expires' => $plugins_in_database[ $this->encoded_basename ]['data_extra']['expires'],
				);
			}

			$plugins[ $this->encoded_basename ] = array(
				'plugin'            => 'FunnelKit Funnel Builder Pro',
				'product_version'   => WFFN_PRO_VERSION,
				'product_status'    => $status,
				'license_expiry'    => $renew,
				'product_file_path' => $this->encoded_basename,
				'existing_key'      => $license,
			);

			return $plugins;
		}

		public function woofunnels_slugify_module_name( $name ) {
			return preg_replace( '/[^a-zA-Z0-9_\s]/', '', str_replace( ' ', '_', strtolower( $name ) ) );
		}

		public function init_licensing() {
			if ( class_exists( 'WooFunnels_License_check' ) && $this->is_license_needed ) {
				$this->license_instance = new WooFunnels_License_check( $this->encoded_basename );

				$plugins = WooFunnels_License_check::get_plugins();
				if ( isset( $plugins[ $this->encoded_basename ] ) && count( $plugins[ $this->encoded_basename ] ) > 0 ) {
					$data = array(
						'plugin_slug'        => WFFN_PRO_PLUGIN_BASENAME,
						'plugin_name'        => WFFN_PRO_FULL_NAME,
						'license_key'        => $plugins[ $this->encoded_basename ]['data_extra']['api_key'],
						'product_id'         => $this->full_name,
						'version'            => WFFN_PRO_VERSION,
						'version_dependency' => WFFN_VERSION,
					);
					$this->license_instance->setup_data( $data );
					$this->license_instance->start_updater();
				}
			}

		}

		public function process_licensing_form( $posted_data ) {
			if ( class_exists( 'WooFunnels_License_check' ) ) {
				$this->license_instance = new WooFunnels_License_check( $this->encoded_basename );

				if ( isset( $posted_data['license_keys'][ $this->encoded_basename ] ) ) {
					$key  = $posted_data['license_keys'][ $this->encoded_basename ]['key'];
					$data = array(
						'plugin_slug' => WFFN_PRO_PLUGIN_BASENAME,
						'plugin_name' => WFFN_PRO_PLUGIN_BASENAME,

						'license_key' => $key,
						'product_id'  => $this->full_name,
						'version'     => WFFN_PRO_VERSION,
					);
					$this->license_instance->setup_data( $data );
					$this->license_instance->activate_license();
				}
			}
		}

		/**
		 * Validate is it is for email product deactivation
		 *
		 * @param type $posted_data
		 */
		public function maybe_process_deactivation( $posted_data ) {
			if ( isset( $posted_data['filepath'] ) && $posted_data['filepath'] === $this->encoded_basename ) {
				$plugins = WooFunnels_License_check::get_plugins();
				if ( isset( $plugins[ $this->encoded_basename ] ) && count( $plugins[ $this->encoded_basename ] ) > 0 ) {
					$data = array(
						'plugin_slug' => WFFN_PRO_PLUGIN_BASENAME,
						'plugin_name' => WFFN_PRO_PLUGIN_BASENAME,
						'license_key' => $plugins[ $this->encoded_basename ]['data_extra']['api_key'],
						'product_id'  => $this->full_name,
						'version'     => WFFN_PRO_VERSION,
					);
					$this->license_instance->setup_data( $data );
					$this->license_instance->deactivate_license();
					wp_safe_redirect( 'admin.php?page=' . $posted_data['page'] . '&tab=' . $posted_data['tab'] );
					exit;
				}
			}
		}

		public function license_check() {
			$plugins = WooFunnels_License_check::get_plugins();
			if ( isset( $plugins[ $this->encoded_basename ] ) && count( $plugins[ $this->encoded_basename ] ) > 0 ) {
				$data = array(
					'plugin_slug' => WFFN_PRO_PLUGIN_BASENAME,
					'license_key' => $plugins[ $this->encoded_basename ]['data_extra']['api_key'],
					'product_id'  => $this->full_name,
					'version'     => WFFN_PRO_VERSION,
				);
				$this->license_instance->setup_data( $data );
				$this->license_instance->license_status();
			}
		}

		public function get_license_key() {
			$licenseKey = false;


			/**
			 * Get woofunnels plugins data from the options
			 * consider multisite setups
			 */
			if ( is_multisite() ) {
				/**
				 * Check if sitewide installed, if yes then get the plugin info from primary site
				 */
				$active_plugins = get_site_option( 'active_sitewide_plugins', array() );

				if ( is_array( $active_plugins ) && ( in_array( WFFN_PRO_PLUGIN_BASENAME, apply_filters( 'active_plugins', $active_plugins ), true ) || array_key_exists( WFFN_PRO_PLUGIN_BASENAME, apply_filters( 'active_plugins', $active_plugins ) ) ) ) {
					$woofunnels_data = get_blog_option( get_network()->site_id, 'woofunnels_plugins_info', [] );
				} else {
					$woofunnels_data = get_option( 'woofunnels_plugins_info', [] );
				}
			} else {
				$woofunnels_data = get_option( 'woofunnels_plugins_info' );
			}


			if ( is_array( $woofunnels_data ) && count( $woofunnels_data ) > 0 && defined( 'WFFN_PRO_PLUGIN_BASENAME' ) ) {

				foreach ( $woofunnels_data as $key => $license ) {
					if ( is_array( $license ) && isset( $license['activated'] ) && $license['activated'] && sha1( WFFN_PRO_PLUGIN_BASENAME ) === $key ) {
						$licenseKey = $license['data_extra']['api_key'];
						break;
					}
				}
			}

			return $licenseKey;
		}

		public function is_license_present() {
			$plugins = WooFunnels_License_check::get_plugins();

			if ( ! isset( $plugins[ $this->encoded_basename ] ) ) {
				return false;
			}

			return true;

		}

		/**
		 * Adding WooCommerce sub-menu for global options
		 */
		public function add_menus() {
			if ( ! WooFunnels_dashboard::$is_core_menu ) {
				add_menu_page( __( 'WooFunnels', 'funnel-builder' ), __( 'WooFunnels', 'funnel-builder' ), 'manage_woocommerce', 'woofunnels', array(
					$this,
					'woofunnels_page',
				), '', 59 );
				add_submenu_page( 'woofunnels', __( 'Licenses', 'funnel-builder' ), __( 'License', 'funnel-builder' ), 'manage_woocommerce', 'woofunnels' );
				WooFunnels_dashboard::$is_core_menu = true;
			}
		}
	}

	if ( class_exists( 'WFFN_Pro_WooFunnels_Support' ) ) {
		WFFN_Pro_Core::register( 'support', 'WFFN_Pro_WooFunnels_Support' );
	}
}
