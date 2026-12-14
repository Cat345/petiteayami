<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Complianz GDPR/CCPA Cookie Consent Compatibility
 * Adds FunnelKit UTM tracking script to Complianz known script tags so cookies are blocked until consent.
 *
 * Note: We do NOT register via cmplz_integrations - Complianz already has a built-in "funnelkit"
 * integration (constant_or_function: WFFN_VERSION, firstparty_marketing: false) that handles
 * pixel tracking and UTM cookies. Overriding it would break their integration.
 *
 * @since 3.13.2
 */
if ( ! class_exists( 'WFFN_Complianz_Compatibility' ) ) {

	#[\AllowDynamicProperties]
	class WFFN_Complianz_Compatibility {

		public function __construct() {
			add_filter( 'cmplz_known_script_tags', array( $this, 'add_script_tags' ) );
			add_filter( 'bwf_conversion_api_has_consent', array( $this, 'conversion_api_consent' ) );
		}

		/**
		 * @return bool
		 */
		public function is_enable() {
			return class_exists( 'COMPLIANZ' );
		}

		/**
		 * Send Conversions API events only with Complianz marketing consent. cmplz_has_consent() handles opt-in,
		 * opt-out and regions without consent management.
		 * While Complianz is active, an event is blocked when its consent cannot be read.
		 * When Complianz respects Do Not Track / Global Privacy Control for this request, only an explicit marketing
		 * allow counts, in every region (as Complianz's own Meta integration does).
		 *
		 * @param bool $consent
		 *
		 * @return bool
		 */
		public function conversion_api_consent( $consent ) {
			if ( ! $this->is_enable() ) {
				return $consent;
			}

			try {
				$service_choice = $this->facebook_service_choice();
				if ( null !== $service_choice ) {
					return $service_choice;
				}

				if ( function_exists( 'cmplz_dnt_enabled' ) && cmplz_dnt_enabled() ) {
					$cookie_name = COMPLIANZ::$banner_loader->get_cookie_prefix() . 'marketing';

					return isset( $_COOKIE[ $cookie_name ] ) && 'allow' === $_COOKIE[ $cookie_name ];
				}

				return function_exists( 'cmplz_has_consent' ) && cmplz_has_consent( 'marketing' );
			} catch ( \Throwable $e ) {
				WFFN_Core()->logger->log( 'Complianz consent check failed: ' . $e->getMessage() );
			}

			return false;
		}

		/**
		 * The visitor's explicit choice for the Facebook service (Complianz consent per service). It decides before the
		 * marketing category, in every region, as in Complianz's own Meta integration.
		 *
		 * @return bool|null True or false for an explicit choice, null when there is none.
		 */
		private function facebook_service_choice() {
			$cookie_name = COMPLIANZ::$banner_loader->get_cookie_prefix() . 'consented_services';
			if ( ! isset( $_COOKIE[ $cookie_name ] ) || ! is_string( $_COOKIE[ $cookie_name ] ) ) {
				return null;
			}

			// JSON written by complianz.js; only the facebook flag is read, as a bool.
			$services = json_decode( sanitize_text_field( wp_unslash( $_COOKIE[ $cookie_name ] ) ) );
			if ( ! is_object( $services ) || ! property_exists( $services, 'facebook' ) ) {
				return null;
			}

			return (bool) $services->facebook;
		}

		/**
		 * Add UTM tracker script to Complianz known script tags for blocking until consent.
		 *
		 * @param array $tags
		 *
		 * @return array
		 */
		public function add_script_tags( $tags ) {
			if ( ! is_array( $tags ) ) {
				$tags = array();
			}
			$tags[] = array(
				'name'     => 'funnelkit-utm',
				'category' => 'marketing',
				'urls'     => array(
					'utm-tracker',
				),
			);

			return $tags;
		}
	}

	WFFN_Plugin_Compatibilities::register( new WFFN_Complianz_Compatibility(), 'complianz' );
}
