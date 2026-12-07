<?php //phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * @package
 * @version 1.0.0
 */
/**
 * Plugin Name: FunnelKit Funnel Builder Powerpack
 * Plugin URI: https://funnelkit.com
 * Description: Its a development addon to any pro functionalities inside funnel builder, it works as submodule for funnel-builder-pro
 * Version: 0.9.2
 * Author: funnelkit
 * Author URI: https://funnelkit.com
 * License: GPLv3 or later
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: funnel-builder-powerpack
 *
 * Requires at least: 4.9.0
 * Tested up to: 5.2
 * WC requires at least: 3.3.1
 * WC tested up to: 3.8
 * Requires PHP: 5.6
 * WooFunnels: true
 */

defined( 'ABSPATH' ) || exit; // Exit if accessed directly
if ( ! class_exists( 'WFFN_Pro_Core' ) ) {

	/**
	 * Class WFFN_Pro_Core
	 */
	#[AllowDynamicProperties]
	class WFFN_Pro_Core {

		/**
		 * @var null
		 */
		public static $_instance = null;

		/**
		 * @var WFFN_Pro_Admin
		 */
		public $admin;

		/**
		 * @var WFFN_Pro_Steps
		 */
		public $steps;

		/**
		 * @var WFFN_Pro_Substeps
		 */
		public $substeps;

		/**
		 * @var WFFN_Pro_WooFunnels_Support
		 */
		public $support;

		/** @var WFFN_Exporter */
		public $exporter = null;

		/**
		 * @var array
		 */
		private static $_registered_entity = array(
			'active'   => array(),
			'inactive' => array(),
		);
		/**
		 * @var bool Dependency check property
		 */
		public $is_dependency_exists = true;

		/**
		 * WFFN_PRO_Core constructor.
		 */
		public function __construct() {
			/**
			 * Load important variables and constants
			 */
			$this->define_plugin_properties();

			/**
			 * Load dependency classes like woo-functions.php
			 */
			$this->load_dependencies_support();
		}

		/**
		 * Defining constants
		 */
		public function define_plugin_properties() {

			add_action( 'plugins_loaded', array( $this, 'do_dependency_check' ), - 999 );
		}

		public function load_dependencies_support() {
			/** Setting up flex funnels lite Dependency Classes */
			require_once __DIR__ . '/wffn-includes/wffn-pro-functions.php';
		}

		public function do_dependency_check() {
			$upload_folder_path = str_replace( ABSPATH, '', $this->get_content_dir() );
			define( 'WFFN_PRO_VERSION', defined( 'WFFN_PRO_BUILD_VERSION' ) ? WFFN_PRO_BUILD_VERSION : '0.9.2' );
			define( 'WFFN_MIN_VERSION', '0.9.beta' );
			/**
			 * Lowest Funnel Builder build that pairs with this release. Below
			 * WFFN_MIN_VERSION Pro refuses to load at all; between the two it keeps
			 * running, but features whose code lives in the free plugin may be
			 * missing, so an admin notice asks for a Funnel Builder update.
			 * Bump on every release that depends on newly moved or added free-plugin code.
			 */
			define( 'WFFN_PRO_MIN_LITE_VERSION', '3.16.1' );
			/**
			 * The Funnel Builder release that serves the FunnelKit MCP settings
			 * screen this app renders, and whose MCP runtime the Pro ability
			 * pack builds on. Named in the update message the screen shows when
			 * the free plugin under it has no MCP endpoints, and checked before
			 * the Pro pack registers. Bump when the free plugin's MCP screen
			 * lands in a later release.
			 */
			define( 'WFFN_PRO_MCP_MIN_LITE_VERSION', '3.16.1' );
			define( 'WFFN_PRO_SLUG', 'wffn_pro' );
			define( 'WFFN_PRO_FULL_NAME', 'FunnelKit Funnel Builder Pro' );
			define( 'WFFN_PRO_PLUGIN_FILE', __FILE__ );
			define( 'WFFN_PRO_PLUGIN_DIR', __DIR__ );
			define( 'WFFN_PRO_PLUGIN_URL', untrailingslashit( plugin_dir_url( WFFN_PRO_PLUGIN_FILE ) ) );
			define( 'WFFN_PRO_EXPORT_DIR', $this->get_content_dir() . '/funnelkit-uploads/funnel-export' );
			define( 'WFFN_PRO_EXPORT_URL', site_url( $upload_folder_path . '/funnelkit-uploads/funnel-export/' ) );
			define( 'WFFN_PRO_PLUGIN_BASENAME', defined( 'WFFN_PRO_FILE' ) ? plugin_basename( WFFN_PRO_FILE ) : plugin_basename( __FILE__ ) );

			if ( ! wffn_is_lite_active() ) {
				add_action( 'admin_notices', array( $this, 'wffn_lite_not_installed_notice' ) );
				$this->is_dependency_exists = false;
			}

			if ( $this->is_dependency_exists && version_compare( WFFN_VERSION, WFFN_MIN_VERSION, '<' ) ) {
				add_action( 'admin_notices', array( $this, 'wffn_lite_min_version_notice' ) );
				$this->is_dependency_exists = false;
			}
			/**
			 * Initiates and loads WooFunnels start file
			 */
			if ( true === $this->is_dependency_exists ) {
				/**
				 * Loads hooks
				 */
				$this->load_hooks();
			}
		}

		public function get_content_dir() {
			return wp_upload_dir()['basedir'];
		}

		/**
		 * Load classes on plugins_loaded hook
		 */
		public function load_hooks() {
			/**
			 * License system (classes + legacy glue) — relocated from the free
			 * plugin per WP.org review; PowerPack is its only load point.
			 */
			require_once __DIR__ . '/license/loader.php';
			require_once __DIR__ . '/includes/class-wffn-pro-mcp.php';

			/**
			 * Initialize Localization
			 */
			require __DIR__ . '/includes/class-wffn-pro-modules.php';
			add_action( 'init', array( $this, 'localization' ) );
			add_action( 'plugins_loaded', array( $this, 'load_classes' ), 2 );
			add_action( 'plugins_loaded', array( $this, 'register_classes' ), 3 );

			add_action( 'activated_plugin', array( $this, 'redirect_on_activation' ) );
			add_filter( 'wffn_conversion_tracking_persistant', '__return_true' );
		}


		/**
		 * Both domains this plugin's strings are written against: the header's
		 * own 'funnel-builder-powerpack', which most of the code uses, and
		 * 'funnel-builder-pro', which the rest does. Either alone leaves a
		 * large part of the plugin untranslatable.
		 */
		public function localization() {
			// phpcs:disable FunnelBuilder.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Commercial plugin, not distributed on WordPress.org, so the 4.6 JIT translation loading this sniff assumes does not apply; matches the same suppression already used in the checkout and one-click-upsells modules.
			load_plugin_textdomain( 'funnel-builder-pro', false, plugin_basename( __DIR__ ) . '/languages' );
			load_plugin_textdomain( 'funnel-builder-powerpack', false, plugin_basename( __DIR__ ) . '/languages' );
			// phpcs:enable FunnelBuilder.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
		}

		/**
		 * Load classes
		 */
		public function load_classes() {

			/**
			 * Loads all the admin
			 */
			$this->load_autoloader();

			$this->load_admin();

			$this->load_includes();

			$this->load_commons();

			$this->load_steps();
		}

		/**
		 * Loads the admin
		 */
		public function load_admin() {
			include_once __DIR__ . '/admin/class-wffn-pro-admin.php';
			/**Load Stripe Notice Class */
			if ( is_admin() ) {
				require __DIR__ . '/admin/class-wffn-stripe-admin-controller.php';
				require __DIR__ . '/admin/class-wffn-square-admin-controller.php';
			}
		}

		/**
		 * Load includes folder
		 */
		public function load_includes() {
			require __DIR__ . '/includes/class-wffn-pro-public.php';
			require __DIR__ . '/includes/class-wffn-pro-woofunnels-support.php';
			require __DIR__ . '/includes/class-wffn-pro-db.php';
			require __DIR__ . '/includes/class-wffn-conversion-data.php';
			require __DIR__ . '/includes/class-wffn-visitor-tracking.php';
			require __DIR__ . '/includes/class-wffn-journey.php';
			require __DIR__ . '/includes/optin-pro/woofunnels-optins-pro.php';
			require __DIR__ . '/includes/wc_thankyou-pro/woofunnels-wc_thankyou-pro.php';

			// FunnelKit Stripe compat: carries the always-on order-note render backstop plus the
			// version-gated order-pay PII scrub (see the class). Loads for any FunnelKit Stripe install;
			// the Lite copy wins when present.
			if ( defined( 'FKWCS_VERSION' ) && ! class_exists( 'WFFN_Compatibility_FK_Stripe' ) ) {
				require_once __DIR__ . '/includes/compatibilities/class-wffn-pro-fk-stripe-compatibility.php';
			}
			/**
			 * The three REST controllers -- analytics, reset and import/export --
			 * are no longer required here. They are autoloadable by class name and
			 * WFFN_Pro_Public registers their hooks, so they load only on the
			 * requests that reach them. See register_rest_controllers().
			 */
			require __DIR__ . '/includes/exporter/class-wffn-abstract-exporter.php';
			require __DIR__ . '/includes/exporter/class-wffn-exporter.php';

			// Pro tracking classes will be lazy-loaded on demand via autoloader
			// They register themselves via filter hook when class file is loaded
			// Only load scheduler if tracking is actually needed (lazy load)
			// Scheduler will be instantiated on first tracking call if Pro is active

			if ( class_exists( 'WFOB_Core' ) && wffn_is_wc_active() && ! class_exists( 'WFOB_Contacts_Analytics' ) ) {
				require_once __DIR__ . '/contact-analytics/class-wfob-contacts-analytics.php';
			}
			if ( class_exists( 'WFOCU_Core' ) && wffn_is_wc_active() && ! class_exists( 'WFOCU_Contacts_Analytics' ) ) {
				require_once __DIR__ . '/contact-analytics/class-wfocu-contacts-analytics.php';
			}
		}

		/**
		 * Include steps and sub steps
		 */
		public function load_steps() {
			require __DIR__ . '/includes/class-wffn-pro-step-base.php';
			require __DIR__ . '/includes/class-wffn-pro-step.php';
			require __DIR__ . '/includes/class-wffn-pro-steps.php';
			require __DIR__ . '/includes/class-wffn-pro-substep.php';
			require __DIR__ . '/includes/class-wffn-pro-substeps.php';
		}

		public function load_autoloader() {
			spl_autoload_register( array( $this, 'autoload' ) );
		}

		public function autoload( $class_name ) {
			if ( false !== strpos( $class_name, 'WFFN_' ) ) {
				if ( file_exists( __DIR__ . '/includes/' . 'class-' . $this->slugify_classname( $class_name ) . '.php' ) ) {
					require_once __DIR__ . '/includes/' . 'class-' . $this->slugify_classname( $class_name ) . '.php';  // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingCustomConstant
				}
			}
		}

		public function slugify_classname( $class_name ) {
			$classname = $this->custom_sanitize_title( $class_name );
			$classname = str_replace( '_', '-', $classname );

			return $classname;
		}

		/**
		 * Custom sanitize title method to avoid conflicts with WordPress hooks on sanitize_title
		 *
		 * @param string $title The title to sanitize
		 * @return string The sanitized title
		 */
		private function custom_sanitize_title( $title ) {
			$title = remove_accents( $title );
			$title = sanitize_title_with_dashes( $title );

			return $title;
		}

		/**
		 * Includes common functions.
		 */
		public function load_commons() {
		}

		/**
		 * @return WFFN_PRO_Core|null
		 */
		public static function get_instance() {
			if ( null === self::$_instance ) {
				self::$_instance = new self();
			}

			return self::$_instance;
		}

		/**
		 * Register classes
		 */
		public function register_classes() {

			$load_classes = self::get_registered_class();
			if ( is_array( $load_classes ) && count( $load_classes ) > 0 ) {
				foreach ( $load_classes as $access_key => $class ) {

					$this->$access_key = $class::get_instance();
				}

				do_action( 'wffn_pro_loaded' );

			}
		}

		/**
		 * @return mixed
		 */
		public static function get_registered_class() {
			return self::$_registered_entity['active'];
		}

		public static function register( $short_name, $class, $overrides = null ) {

			self::$_registered_entity['active'][ $short_name ] = $class;
		}

		public function wffn_lite_not_installed_notice() {
			?>
			<div class="error">
				<p>
					<?php
					echo __( '<strong> Attention: </strong>"FunnelKit Funnel Builder" is not installed or activated. "FunnelKit Funnel Builder Pro" would only work if Funnel Builder is activated. Please install the Funnel Builder Plugin first.', 'funnel-builder-pro' ); //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					?>
				</p>
			</div>
			<?php
		}

		public function wffn_lite_min_version_notice() {

			?>
			<div class="error">
				<p>
					<?php
					printf( __( '<strong> Attention: </strong>"FunnelKit Funnel Builder Pro" is not working because activated "FunnelKit Funnel Builder" version should be greater or equal to %s', 'funnel-builder-pro' ), WFFN_MIN_VERSION ); //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					?>
				</p>
			</div>
			<?php
		}

		/**
		 * Added redirection on plugin activation
		 *
		 * @param $plugin
		 */
		public function redirect_on_activation( $plugin ) {
			if ( $plugin === plugin_basename( __FILE__ ) ) {

				wp_redirect(
					add_query_arg(
						array(
							'page'      => 'bwf_funnels',
							'activated' => 'yes',
						),
						admin_url( 'admin.php' )
					)
				);
				exit;
			}
		}
	}
}
if ( ! function_exists( 'WFFN_Pro_Core' ) ) {
	/**
	 * @return WFFN_PRO_Core|null
	 */
	function WFFN_Pro_Core() {  //@codingStandardsIgnoreLine
		return WFFN_Pro_Core::get_instance();
	}
}

$GLOBALS['WFFN_Pro_Core'] = WFFN_Pro_Core();
