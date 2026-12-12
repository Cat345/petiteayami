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
				return function_exists( 'cmplz_has_consent' ) && cmplz_has_consent( 'marketing' );
			} catch ( \Throwable $e ) {
				WFFN_Core()->logger->log( 'Complianz consent check failed: ' . $e->getMessage() );
			}

			return false;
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
