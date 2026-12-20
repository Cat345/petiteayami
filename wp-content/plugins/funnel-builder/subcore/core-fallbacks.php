<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core helpers Funnel Builder calls that an older WooFunnels core may not define.
 *
 * Required on woofunnels_loaded, after the core that won arbitration has loaded its own
 * helpers: a core that defines them keeps its copy, and these only fill the gap.
 */
if ( ! function_exists( 'bwf_safe_unserialize' ) ) {
	/**
	 * Safely unserialize data, disallowing object instantiation to prevent
	 * PHP Object Injection via POP chains. stdClass is allowed (no magic methods),
	 * so cached $wpdb->get_results() rows stay readable.
	 */
	function bwf_safe_unserialize( $data ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- 'bwf'/'BWF' is FunnelKit's established shared-framework prefix; renaming breaks the cross-plugin API (used by Pro).
		if ( ! is_serialized( $data ) ) {
			return $data;
		}
		return unserialize( $data, array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
	}
}
