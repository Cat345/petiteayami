<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Seraphinite Accelerator compatibility.
 *
 * Seraphinite delays non-critical scripts until the visitor interacts, including the inline data of
 * FunnelKit's tracking scripts and jQuery. A consent tool (Complianz) releases the blocked tracking
 * scripts as soon as consent exists, so they run before their delayed data and stop
 * ("wffnUtm is not defined", "jQuery is not defined"). Seraphinite never delays a script that has the
 * data-seraph-accel-crit attribute, so add it to what those tracking scripts need first.
 */
if ( ! class_exists( 'WFFN_Seraphinite_Compatibility' ) ) {
	class WFFN_Seraphinite_Compatibility {

		public function __construct() {
			add_filter( 'wp_inline_script_attributes', array( $this, 'keep_tracking_dependencies_undelayed' ) );
			add_filter( 'wp_script_attributes', array( $this, 'keep_tracking_dependencies_undelayed' ) );
		}

		/**
		 * @param array $attributes Script tag attributes.
		 *
		 * @return array
		 */
		public function keep_tracking_dependencies_undelayed( $attributes ) {
			if ( ! is_array( $attributes ) || empty( $attributes['id'] ) ) {
				return $attributes;
			}

			// Localized data of the UTM tracker and of the pixel tracking script.
			$ids = array( 'wfco-utm-tracking-js-extra', 'wffn-tracking-js-extra' );

			// The pixel tracking script needs jQuery, which Complianz does not wait for when it releases the script.
			if ( class_exists( 'COMPLIANZ' ) && wp_script_is( 'wffn-tracking', 'enqueued' ) ) {
				$ids[] = 'jquery-core-js';
				$ids[] = 'jquery-migrate-js';
			}

			if ( in_array( $attributes['id'], $ids, true ) ) {
				$attributes['data-seraph-accel-crit'] = '1';
			}

			return $attributes;
		}
	}

	WFFN_Plugin_Compatibilities::register( new WFFN_Seraphinite_Compatibility(), 'seraphinite' );
}
