<?php
/**
 * Tax rate hooks handlers
 *
 * @package Stripe\StripeTaxForWooCommerce\WooCommerce
 */

namespace Stripe\StripeTaxForWooCommerce\WooCommerce;

defined( 'ABSPATH' ) || exit;

use Stripe\StripeTaxForWooCommerce\WordPress\Hook_Handlers;

/**
 * StripeTaxTaxRateHooks class.
 */
class StripeTaxTaxRateHooks extends Hook_Handlers {
	const FILTERS = array(
		'find_rates',
		'rate_code',
		'rate_label',
		'rate_compound',
		'rate_percent',
	);

	/**
	 * Passthrough; read-only.
	 *
	 * @param array $rates Rates.
	 * @param array $args  Args passed.
	 */
	public static function find_rates( $rates, $args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! self::is_enabled() ) {
			return $rates;
		}
		return array();
	}

	/**
	 * Override displayed code if present; else passthrough.
	 *
	 * @param string $rate_code Rate code.
	 * @param int    $rate_id Rate id.
	 */
	public static function rate_code( $rate_code, $rate_id ) {
		$stripe_code = StripeTaxTaxRateMemRepo::read_rate_code( $rate_id );

		return $stripe_code ? $stripe_code : $rate_code;
	}

	/**
	 * Override label if present; else passthrough.
	 *
	 * @param string $rate_label Rate label.
	 * @param int    $rate_id Rate id.
	 */
	public static function rate_label( $rate_label, $rate_id ) {
		$stripe_label = StripeTaxTaxRateMemRepo::read_rate_label( $rate_id );

		return $stripe_label ? $stripe_label : $rate_label;
	}

	/**
	 * Override compound if present; else passthrough.
	 *
	 * @param mixed $rate_compound Rate compound value.
	 * @param int   $rate_id Rate id.
	 */
	public static function rate_compound( $rate_compound, $rate_id ) {
		$stripe_compound = StripeTaxTaxRateMemRepo::read_rate_compound( $rate_id );

		return is_null( $stripe_compound ) ? $rate_compound : $stripe_compound;
	}

	/**
	 * Override rate percent if present; else passthrough.
	 *
	 * @param string $rate_percent Rate percent string (e.g. "21%").
	 * @param mixed  $key_or_rate Rate id or rate object.
	 */
	public static function rate_percent( $rate_percent, $key_or_rate ) {
		$rate_id        = is_object( $key_or_rate ) && isset( $key_or_rate->tax_rate_id ) ? $key_or_rate->tax_rate_id : $key_or_rate;
		$stripe_percent = StripeTaxTaxRateMemRepo::read_rate_percent( $rate_id );

		return is_null( $stripe_percent ) ? $rate_percent : $stripe_percent . '%';
	}
}
