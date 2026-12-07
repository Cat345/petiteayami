<?php
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WFFN_Pro_DB' ) ) {
	/**
	 * One-time data migrations for Funnel Builder Pro.
	 *
	 * Modelled on BWFAN_Pro_DB in FunnelKit Automations: a stored schema version,
	 * a map of version => method, and each method bumping the option as its last
	 * act. The version is this class's own sequence, not the plugin's -- builds
	 * inject WFFN_PRO_VERSION, so keying migrations on it would make them
	 * unrunnable from a dev checkout.
	 *
	 * Adding a migration: append to $db_changes in db_update(), write the matching
	 * db_update_<key> method, and bump the option inside it. Nothing else to
	 * register; the dispatcher walks the map in order.
	 */
	#[AllowDynamicProperties]
	class WFFN_Pro_DB {

		/**
		 * Stored schema version.
		 *
		 * The default is deliberately BELOW the first migration key, so the
		 * dispatcher runs on every install -- existing and brand new alike --
		 * rather than only on sites that happen to predate a given release. This
		 * is the detail that gives Automations' equivalent its coverage, and the
		 * reason it is worth copying rather than improvising.
		 */
		const DB_VERSION_OPTION  = 'wffn_pro_db';
		const DB_VERSION_DEFAULT = '1.0';

		public static $_instance = null;

		/**
		 * @return WFFN_Pro_DB|null
		 */
		public static function get_instance() {
			if ( null === self::$_instance ) {
				self::$_instance = new self;
			}

			return self::$_instance;
		}

		public function __construct() {
			add_action( 'admin_init', array( $this, 'db_update' ), 12 );
		}

		/**
		 * Run every migration the site has not seen, oldest first.
		 */
		public function db_update() {
			$db_changes = array(
				'1.1' => '1_1',
			);

			$saved_db_version = get_option( self::DB_VERSION_OPTION, self::DB_VERSION_DEFAULT );

			foreach ( $db_changes as $version_key => $version_value ) {
				if ( version_compare( $saved_db_version, $version_key, '<' ) ) {
					$function_name = 'db_update_' . $version_value;
					if ( is_callable( array( $this, $function_name ) ) ) {
						$this->$function_name( $version_key );
					}
				}
			}
		}

		/**
		 * Turn usage reporting on, once, and then leave the site in charge of it.
		 *
		 * Pro used to answer a `woofunnels_force_usage_tracking` filter with an
		 * unconditional true, which should_track() consults ahead of the stored
		 * option -- so no value of bwf_is_opted turned reporting off while Pro was
		 * active. The Tools toggle still read and wrote that option, so it rendered
		 * "off" and announced that reporting was disabled with data still flowing.
		 *
		 * Writing the option once instead leaves it the single source of truth: the
		 * toggle works, and keeps telling the truth, with no UI change needed
		 * (WFFN_Rest_Tools renders the switch from get_optIn_state()).
		 *
		 * Allow_optin() returns early only when the state is already 'yes'. From a
		 * stored 'no', or from no value at all, it writes 'yes' -- which is what
		 * makes this a migration and not a gate. It runs once; every opt-out after
		 * it stands.
		 *
		 * The `true` sends the first payload immediately rather than waiting for the
		 * next daily cycle, so a site that opts out tomorrow has still been counted
		 * once. Without it a site that declines is indistinguishable from one whose
		 * reporting silently broke, which is the distinction this whole change is
		 * for.
		 *
		 * @param string $version_key The schema version this migration completes.
		 */
		public function db_update_1_1( $version_key ) {
			if ( class_exists( 'WooFunnels_OptIn_Manager' ) ) {
				WooFunnels_OptIn_Manager::Allow_optin( true );
			}

			update_option( self::DB_VERSION_OPTION, $version_key, true );
		}
	}

	if ( class_exists( 'WFFN_Pro_Core' ) ) {
		WFFN_Pro_Core::register( 'pro_db', 'WFFN_Pro_DB' );
	}
}
