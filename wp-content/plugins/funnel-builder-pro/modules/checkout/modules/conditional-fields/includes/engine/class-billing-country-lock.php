<?php
/**
 * Billing_Country_Lock
 *
 * WooCommerce 11.3.1 refuses an order with an empty billing country, even when the field is hidden,
 * and a hidden field is emptied. On those versions conditional rules never hide Billing Country, nor
 * Shipping Country on a form where Billing Country is copied from it.
 *
 * @package FunnelKit\Checkout\Modules\Conditional_Fields\Engine
 */

namespace FunnelKit\Checkout\Modules\Conditional_Fields\Engine;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Billing_Country_Lock class.
 */
class Billing_Country_Lock {

	const BILLING_FIELD  = 'billing_country';
	const SHIPPING_FIELD = 'shipping_country';

	/**
	 * Address block IDs found in a layout or a saved rule, with the country field each block carries.
	 * The shipping block is saved with either spelling, depending on the layout version.
	 */
	const ADDRESS_BLOCKS = array(
		'address'          => self::BILLING_FIELD,
		'shipping-address' => self::SHIPPING_FIELD,
		'shipping_address' => self::SHIPPING_FIELD,
	);

	/**
	 * Whether this WooCommerce version requires the billing country on every order.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '11.3.1', '>=' );
	}

	/**
	 * Tell the conditions screen (window.wffn) which fields a rule cannot hide.
	 * The screen adds Shipping Country itself, from the form layout being edited.
	 *
	 * @param array $data Admin app data.
	 *
	 * @return array
	 */
	public static function localize_admin( $data ) {
		if ( is_array( $data ) ) {
			$data['checkout_locked_fields'] = self::is_active() ? array( self::BILLING_FIELD ) : array();
		}

		return $data;
	}

	/**
	 * Fields a rule cannot hide on a checkout.
	 *
	 * @param array $layout Checkout layout.
	 *
	 * @return array Field IDs.
	 */
	public static function locked_fields( $layout ) {
		if ( ! self::is_active() ) {
			return array();
		}

		return self::is_copied_from_shipping( $layout ) ? array( self::BILLING_FIELD, self::SHIPPING_FIELD ) : array( self::BILLING_FIELD );
	}

	/**
	 * Drop locked fields and their address blocks from values keyed by field ID (rules or visibility flags).
	 *
	 * @param array $items  Values keyed by field ID.
	 * @param array $layout Checkout layout.
	 *
	 * @return array
	 */
	public static function filter_fields( $items, $layout ) {
		if ( ! is_array( $items ) ) {
			return $items;
		}

		return array_diff_key( $items, array_flip( self::locked_ids( $layout ) ) );
	}

	/**
	 * Whether a rule on this field or address block is ignored.
	 *
	 * @param string $field_id Field ID.
	 * @param array  $layout   Checkout layout.
	 *
	 * @return bool
	 */
	public static function is_locked_field( $field_id, $layout ) {
		return in_array( $field_id, self::locked_ids( $layout ), true );
	}

	/**
	 * Whether a section holds a locked field, so that it cannot be hidden as a whole.
	 * An address block counts even with Country switched off: it still carries a hidden country input.
	 *
	 * @param array $section Section of the checkout layout.
	 * @param array $layout  Checkout layout.
	 *
	 * @return bool
	 */
	public static function is_locked_section( $section, $layout ) {
		$locked = self::locked_ids( $layout );

		if ( empty( $locked ) || empty( $section['fields'] ) || ! is_array( $section['fields'] ) ) {
			return false;
		}

		foreach ( $section['fields'] as $field ) {
			if ( in_array( is_array( $field ) && isset( $field['id'] ) ? $field['id'] : $field, $locked, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Locked field IDs together with the address blocks that carry them.
	 *
	 * @param array $layout Checkout layout.
	 *
	 * @return array
	 */
	private static function locked_ids( $layout ) {
		$locked = self::locked_fields( $layout );

		return array_merge( $locked, array_keys( array_intersect( self::ADDRESS_BLOCKS, $locked ) ) );
	}

	/**
	 * Billing Country takes the Shipping Country value when the form has no billing address, or when the
	 * billing address sits below the shipping address behind "Use a different billing address".
	 *
	 * @param array $layout Checkout layout.
	 *
	 * @return bool
	 */
	private static function is_copied_from_shipping( $layout ) {
		if ( ! isset( $layout['have_shipping_address'] ) || ! wc_string_to_bool( $layout['have_shipping_address'] ) ) {
			return false;
		}

		if ( ! isset( $layout['have_billing_address'] ) || ! wc_string_to_bool( $layout['have_billing_address'] ) ) {
			return true;
		}

		if ( absint( $layout['have_billing_address_index'] ?? 0 ) < absint( $layout['have_shipping_address_index'] ?? 0 ) ) {
			return false;
		}

		foreach ( (array) ( $layout['address_order']['address'] ?? array() ) as $part ) {
			if ( isset( $part['key'] ) && 'same_as_shipping' === $part['key'] ) {
				return isset( $part['status'] ) && wc_string_to_bool( $part['status'] );
			}
		}

		return false;
	}
}
