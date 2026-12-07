<?php
/**
 * Order tax calculation hook handlers
 *
 * @package Stripe\StripeTaxForWooCommerce\WooCommerce\Hook_Handlers
 */

namespace Stripe\StripeTaxForWooCommerce\WooCommerce\Hook_Handlers;

defined( 'ABSPATH' ) || exit;

use Stripe\StripeTaxForWooCommerce\Stripe\StripeCalculationTracker;
use Stripe\StripeTaxForWooCommerce\WordPress\Hook_Handlers;
use Stripe\StripeTaxForWooCommerce\Stripe\Tax_Calculation\Order_Controller;
use Stripe\StripeTaxForWooCommerce\WooCommerce\StripeOrderItemTax;
use Stripe\StripeTaxForWooCommerce\SDK\lib\Exception\InvalidRequestException;
use Stripe\StripeTaxForWooCommerce\Stripe\Tax_Calculation\Cart_Input;
use Stripe\StripeTaxForWooCommerce\Stripe\Tax_Calculation\Order_Input;
use Stripe\StripeTaxForWooCommerce\WooCommerce\StripeTaxTaxRateMemRepo;
use Stripe\StripeTaxForWooCommerce\StripeTax_Options;

use Throwable;

use WC_Order_Factory;
use WC_Order_Item_Fee;


/**
 * Class for handling hooks used in order tax calculations
 */
abstract class Order_Tax_Calculation extends Hook_Handlers {
	const STRIPE_TAX_RATE_META_KEY = '_stripe_tax_rate';

	const ACTIONS = array(
		'checkout_create_order_line_item',
		'checkout_create_order_fee_item',
		'checkout_create_order_shipping_item',
		'checkout_create_order_tax_item',
		'before_order_item_object_save',
		'order_before_calculate_taxes',
		'order_after_calculate_totals',
		'order_item_after_calculate_taxes',
		'order_item_shipping_after_calculate_taxes',
	);
	const FILTERS = array(
		'get_order_item_classname',
	);

	const ACTIVATION_OPTIONS = array();

	/**
	 * Register action and filter hook handlers.
	 */
	public static function register_hook_handlers(): void {
		parent::register_hook_handlers();

		add_filter(
			'wcs_new_order_created',
			array( static::class, 'wcs_new_order_created' ),
			100,
			3
		);
	}

	/**
	 * Unregister action and filter hook handlers.
	 */
	public static function unregister_hook_handlers(): void {
		parent::unregister_hook_handlers();

		remove_filter(
			'wcs_new_order_created',
			array( static::class, 'wcs_new_order_created' ),
			100
		);
	}


	/**
	 * Creates reference meta for order items created from cart.
	 *
	 * @param object $order_item Order item.
	 * @param string $cart_item_key Cart item key.
	 * @param array  $cart_item Cart item values.
	 * @param object $order Order.
	 */
	public static function checkout_create_order_line_item( $order_item, $cart_item_key, $cart_item, $order ) {
		$reference = Cart_Input::build_item_reference_by_type( $cart_item, $order_item->get_type() );

		$order_item->add_meta_data( Cart_Input::CART_ITEM_REFERENCE_META_NAME, $reference, true );

		$prices_include_tax = wc_prices_include_tax();

		$tax_behavior = $prices_include_tax ? Order_Input::TAX_BEHAVIOR_INCLUSIVE : Order_Input::TAX_BEHAVIOR_EXCLUSIVE;

		$order_item->update_meta_data( '__stripe_tax_behavior', $tax_behavior );

		if ( Order_Input::TAX_BEHAVIOR_INCLUSIVE !== $tax_behavior ) {
			return;
		}

		Order_Controller::store_totals_tax_inclusive( $order_item );
	}

	/**
	 * Creates reference meta for order fee items created from cart.
	 *
	 * @param object $fee_order_item Order fee item.
	 * @param string $fee_item_id Fee item id.
	 * @param object $fee_cart_item Cart fee item values.
	 * @param object $order Order.
	 */
	public static function checkout_create_order_fee_item( $fee_order_item, $fee_item_id, $fee_cart_item, $order ) {
		$reference = Cart_Input::build_item_reference_by_type( $fee_cart_item, $fee_order_item->get_type() );

		$fee_order_item->add_meta_data( Cart_Input::CART_ITEM_REFERENCE_META_NAME, $reference, true );

		$prices_include_tax = wc_prices_include_tax();

		$tax_behavior = $prices_include_tax && StripeTax_Options::item_allow_price_tax_inclusive( 'fee' ) ? Order_Input::TAX_BEHAVIOR_INCLUSIVE : Order_Input::TAX_BEHAVIOR_EXCLUSIVE;

		$fee_order_item->update_meta_data( '__stripe_tax_behavior', $tax_behavior );

		if ( Order_Input::TAX_BEHAVIOR_INCLUSIVE !== $tax_behavior ) {
			return;
		}

		Order_Controller::store_totals_tax_inclusive( $fee_order_item );
	}

	/**
	 * Stores tax behavior metadata for shipping order items created from cart data.
	 *
	 * @param object $shipping_order_item Order shipping item.
	 * @param string $package_key Shipping package key.
	 * @param array  $package Shipping package values.
	 * @param object $order Order.
	 */
	public static function checkout_create_order_shipping_item( $shipping_order_item, $package_key, $package, $order ) {
		$prices_include_tax = wc_prices_include_tax();

		$tax_behavior = $prices_include_tax && StripeTax_Options::item_allow_price_tax_inclusive( 'shipping' ) ? Order_Input::TAX_BEHAVIOR_INCLUSIVE : Order_Input::TAX_BEHAVIOR_EXCLUSIVE;

		$shipping_order_item->update_meta_data( '__stripe_tax_behavior', $tax_behavior );

		if ( Order_Input::TAX_BEHAVIOR_INCLUSIVE !== $tax_behavior ) {
			return;
		}

		Order_Controller::store_totals_tax_inclusive( $shipping_order_item );
	}

	/**
	 * Ensures checkout tax items are initialized from Stripe virtual rates.
	 *
	 * @param object $tax_order_item Order tax item.
	 * @param int    $rate_id Tax rate id.
	 */
	public static function checkout_create_order_tax_item( $tax_order_item, $rate_id ) {
		if ( ! static::is_enabled() ) {
			return;
		}

		$stripe_rate = StripeTaxTaxRateMemRepo::read( $rate_id );

		if ( ! $stripe_rate ) {
			return;
		}

		if ( method_exists( $tax_order_item, 'set_rate_id' ) ) {
			$tax_order_item->set_rate_id( $rate_id );
		}

		if ( method_exists( $tax_order_item, 'set_rate_code' ) && method_exists( $stripe_rate, 'get_code' ) ) {
			$tax_order_item->set_rate_code( $stripe_rate->get_code() );
		}

		if ( method_exists( $tax_order_item, 'set_label' ) ) {
			$tax_order_item->set_label( $stripe_rate['name'] );
		}

		if ( method_exists( $tax_order_item, 'set_rate_percent' ) ) {
			$tax_order_item->set_rate_percent( $stripe_rate['rate'] );
		}

		$tax_order_item->update_meta_data( self::STRIPE_TAX_RATE_META_KEY, 'yes' );

		if ( method_exists( $tax_order_item, 'set_compound' ) ) {
			$tax_order_item->set_compound( ! empty( $stripe_rate['compound'] ) );
		}
	}

	/**
	 * "woocommerce_order_before_calculate_taxes" hook handler
	 *
	 * @param array  $args WC args.
	 * @param object $order The order.
	 *
	 * @throws Throwable Throws caught exception.
	 */
	public static function order_before_calculate_taxes( $args, $order ) {
		if ( ! static::is_enabled() ) {
			return;
		}

		try {
			if ( is_admin() ) {
				return;
			}

			Order_Controller::calculate_taxes( $order, null, null );
		} catch ( InvalidRequestException $err ) {
			static::on_error( $err );
			self::set_current_request_failed( true );
		} catch ( Throwable $err ) {
			static::on_generic_error( $err );
			self::set_current_request_failed( true );
		}
	}

	/**
	 * "wcs_new_order_created" filter handler.
	 * Recalculates taxes for subscription renewals before payment is attempted.
	 *
	 * @param object $order Renewal/resubscribe order.
	 * @param object $subscription Source subscription.
	 * @param string $type New order type.
	 *
	 * @return object
	 *
	 * @throws Throwable Throws caught exception.
	 */
	public static function wcs_new_order_created( $order, $subscription, $type ) {
		if ( ! static::is_enabled() ) {
			return $order;
		}

		if ( 'renewal_order' !== $type ) {
			return $order;
		}

		if ( ! $subscription || ! method_exists( $subscription, 'payment_method_supports' ) ) {
			return $order;
		}

		if ( ! $subscription->payment_method_supports( 'subscription_amount_changes' ) ) {
			return $order;
		}

		try {
			$subscription->calculate_taxes();
			$subscription->calculate_totals( false );
			$subscription->save();

			$order->calculate_taxes();
			$order->calculate_totals( false );
			$order->save();
		} catch ( InvalidRequestException $err ) {
			static::on_error( $err );
			self::set_current_request_failed( true );
		} catch ( Throwable $err ) {
			static::on_generic_error( $err );
			self::set_current_request_failed( true );
		}

		return $order;
	}

	/**
	 * 'woocommerce_order_after_calculate_totals' hook handler.
	 *
	 * @param bool   $and_taxes Hook arg.
	 * @param object $order The order.
	 */
	public static function order_after_calculate_totals( $and_taxes, $order ) {
		Order_Controller::sync_order_totals( $order );
	}

	/**
	 * Preserve the Stripe rate when WooCommerce saves an order tax item.
	 *
	 * @param object $order_item Order item being saved.
	 */
	public static function before_order_item_object_save( $order_item ) {
		if ( ! $order_item instanceof \WC_Order_Item_Tax ) {
			return;
		}

		$rate_id     = $order_item->get_rate_id( 'edit' );
		$rate_code   = $order_item->get_rate_code( 'edit' );
		$stripe_rate = is_numeric( $rate_id ) ? StripeTaxTaxRateMemRepo::read( (int) $rate_id ) : null;
		$stripe_rate = $stripe_rate ?? StripeTaxTaxRateMemRepo::read_by_code( $rate_code );

		if ( $stripe_rate ) {
			$order_item->set_rate_percent( (float) $stripe_rate['rate'] );
			$order_item->update_meta_data( self::STRIPE_TAX_RATE_META_KEY, 'yes' );
			return;
		}

		if (
			! $order_item->get_id() ||
			(int) $rate_id < StripeTaxTaxRateMemRepo::MIN_ID ||
			'yes' !== $order_item->get_meta( self::STRIPE_TAX_RATE_META_KEY, true, 'edit' )
		) {
			return;
		}

		// get_data() contains the stored values before WooCommerce applies the pending changes.
		$stored_rate = $order_item->get_data();
		$stored_code = $stored_rate['rate_code'];

		// Stripe virtual rate codes end in a four-decimal percentage. WooCommerce codes end in an integer priority.
		if (
			(int) $stored_rate['rate_id'] !== (int) $rate_id ||
			( '' !== $rate_code && $stored_code !== $rate_code ) ||
			0.0 !== (float) $order_item->get_rate_percent( 'edit' ) ||
			! preg_match( '/-([0-9]+\.[0-9]{4})$/D', $stored_code, $matches )
		) {
			return;
		}

		$order_item->set_rate_code( $stored_code );
		$order_item->set_rate_percent( (float) $matches[1] );
	}

	/**
	 * "woocommerce_order_item_after_calculate_taxes" hook handler
	 *
	 * @param object $item Order item.
	 * @param array  $args WC args.
	 *
	 * @throws Throwable Throws caught exception.
	 */
	public static function order_item_after_calculate_taxes( $item, $args ) {
		if ( ! static::is_enabled() ) {
			return;
		}

		try {
			Order_Controller::update_item_taxes( $item );
		} catch ( InvalidRequestException $err ) {
			static::on_error( $err );
		} catch ( Throwable $err ) {
			static::on_generic_error( $err );
		}
	}

	/**
	 * "woocommerce_order_item_shipping_after_calculate_taxes" hook handler
	 *
	 * @param object $item Order item.
	 * @param array  $tax_location Default tax location.
	 *
	 * @throws Throwable Throws caught exception.
	 */
	public static function order_item_shipping_after_calculate_taxes( $item, $tax_location ) {
		if ( ! static::is_enabled() ) {
			return;
		}

		try {
			Order_Controller::update_item_taxes( $item );
		} catch ( InvalidRequestException $err ) {
			static::on_error( $err );
		} catch ( Throwable $err ) {
			static::on_generic_error( $err );
		}
	}

	/**
	 * "woocommerce_get_order_item_classname" hook handler
	 *
	 * @param string $class_name Default class name.
	 * @param string $item_type Order item type.
	 *
	 * @throws Throwable Throws caught exception.
	 */
	public static function get_order_item_classname( $class_name, $item_type ) {
		if ( ! static::is_enabled() ) {
			return $class_name;
		}

		if ( 'tax' === $item_type ) {
			$class_name = StripeOrderItemTax::class;
		}

		return $class_name;
	}
}
