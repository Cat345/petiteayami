<?php
/**
 * Adapter for Price Based on Country for WooCommerce.
 *
 * @package WFFN_Bundles
 */
namespace WFFN\Bundles\Includes\Compat\Currency;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Price Based on Country adapter.
 *
 * The only file in the plugin allowed to name Price Based on Country symbols;
 * everything else goes through Compat\Currency\Layer. PBoC prices the shopper's
 * pricing zone on read, in `WCPBC_Frontend_Pricing` at priority 5 on the product
 * price getters, and writes nothing back onto the product, so the edit-context
 * read is the base price. A zone either converts at its exchange rate or carries
 * a manual price per product (`_<zone>_price`), which is a custom price here.
 *
 * Citation convention: `WCPBC/<file>` is a file of PBoC's `includes/` folder.
 */
class Pboc implements Switcher {

	/** Rate stamped on an order, as base per one unit of the order currency (`WCPBC/class-wcpbc-frontend.php`, `update_order_meta()`). */
	const META_ORDER_RATE = '_wcpbc_base_exchange_rate';

	/** Priority of PBoC's product price filters (`WCPBC/class-wcpbc-frontend-pricing.php`, `init_price_filters()`). */
	const PRICE_PRIORITY = 5;

	/** The variation-price hooks PBoC converts (`WCPBC/class-wcpbc-frontend-pricing.php`, `init_price_filters()`). */
	const VARIATION_HOOKS = array(
		'woocommerce_variation_prices_price',
		'woocommerce_variation_prices_regular_price',
		'woocommerce_variation_prices_sale_price',
	);

	/** @var bool Is a raw variation-price read already in progress? */
	private static $suspended = false;

	/**
	 * The pricing zone of this request, or null.
	 *
	 * Read on every call: PBoC resolves the zone after the layer memoises the
	 * adapter, and a checkout request can move the shopper to another zone.
	 *
	 * @return object|null WCPBC_Pricing_Zone.
	 */
	private function zone() {
		if ( ! function_exists( 'wcpbc_the_zone' ) ) {
			return null;
		}
		$zone = wcpbc_the_zone();
		return is_object( $zone ) && method_exists( $zone, 'get_currency' ) && method_exists( $zone, 'get_exchange_rate' ) ? $zone : null;
	}

	/**
	 * Present with at least one pricing zone.
	 *
	 * Not gated on the zone itself, which PBoC resolves later in the request; with
	 * no zone every method below is identity.
	 *
	 * @return bool
	 */
	public function is_active() {
		if ( ! function_exists( 'wcpbc_the_zone' ) || ! class_exists( '\WCPBC_Pricing_Zones' ) || ! method_exists( '\WCPBC_Pricing_Zones', 'has_zones' ) ) {
			return false;
		}
		return (bool) \WCPBC_Pricing_Zones::has_zones();
	}

	/**
	 * The currency of the shopper's zone, or the store's outside every zone.
	 *
	 * @return string
	 */
	public function get_current_currency() {
		$zone = $this->zone();
		return null === $zone ? $this->get_base_currency() : strtoupper( (string) $zone->get_currency() );
	}

	/**
	 * The store's base currency, read past PBoC's `woocommerce_currency` filter.
	 *
	 * @return string
	 */
	public function get_base_currency() {
		return strtoupper( (string) get_option( 'woocommerce_currency', '' ) );
	}

	/**
	 * Is `$code` the zone's currency, a currency other than the base?
	 *
	 * @param object      $zone Pricing zone.
	 * @param string|null $code Currency code; null → the zone's own.
	 * @return bool
	 */
	private function converts_to( $zone, $code ) {
		$currency = strtoupper( (string) $zone->get_currency() );
		if ( $currency === $this->get_base_currency() ) {
			return false;
		}
		return null === $code || '' === (string) $code || strtoupper( (string) $code ) === $currency;
	}

	/**
	 * Base → display at the zone's rate, unrounded to the currency.
	 *
	 * PBoC keeps three decimals past the currency's on an unrounded conversion
	 * (`get_rounding_precision()`), and rounds to the currency only when it
	 * prices a product; the bundle arithmetic rounds once, at display.
	 *
	 * @param float       $amount Amount in base currency.
	 * @param string|null $to     Target currency; null → the current one.
	 * @return float
	 */
	public function convert( $amount, $to = null ) {
		$amount = (float) $amount;
		$zone   = $this->zone();
		if ( null === $zone || ! $this->converts_to( $zone, $to ) || 0.0 === $amount ) {
			return $amount;
		}
		if ( method_exists( $zone, 'get_exchange_rate_price' ) ) {
			return (float) $zone->get_exchange_rate_price( $amount, false );
		}
		return $amount * (float) $zone->get_exchange_rate();
	}

	/**
	 * Display → base, at the zone's rate.
	 *
	 * @param float       $amount Amount in `$from`.
	 * @param string|null $from   Source currency; null → the current one.
	 * @return float
	 */
	public function get_base_amount( $amount, $from = null ) {
		$amount = (float) $amount;
		$zone   = $this->zone();
		if ( null === $zone || ! $this->converts_to( $zone, $from ) ) {
			return $amount;
		}
		$rate = (float) $zone->get_exchange_rate();
		return $rate > 0 ? $amount / $rate : $amount;
	}

	/**
	 * An order's amount converted back to base at the rate stamped on the order.
	 *
	 * PBoC stamps the inverse rate (base per order-currency unit), so this
	 * multiplies.
	 *
	 * @param \WC_Order $order  Order the amount was recorded against.
	 * @param float     $amount Amount in the order's own currency.
	 * @return float
	 */
	public function get_order_base_amount( \WC_Order $order, $amount ) {
		$amount   = (float) $amount;
		$currency = strtoupper( (string) $order->get_currency() );
		if ( '' === $currency || $currency === $this->get_base_currency() ) {
			return $amount;
		}
		$rate = (float) $order->get_meta( self::META_ORDER_RATE );
		if ( $rate > 0 ) {
			return $amount * $rate;
		}
		return $this->get_base_amount( $amount, $currency );
	}

	/**
	 * Whether this order can be brought back to base from what PBoC stored.
	 *
	 * @param \WC_Order $order Order in a currency other than the store's.
	 * @return bool
	 */
	public static function converts_stored_order( \WC_Order $order ) {
		return (float) $order->get_meta( self::META_ORDER_RATE ) > 0;
	}

	/**
	 * Decimal places for a currency.
	 *
	 * @param string|null $currency Currency code; null → the current one.
	 * @return int
	 */
	public function get_decimals( $currency = null ) {
		$code = null === $currency || '' === (string) $currency ? $this->get_current_currency() : strtoupper( (string) $currency );
		if ( $code === $this->get_base_currency() ) {
			return max( 0, (int) get_option( 'woocommerce_price_num_decimals', 2 ) );
		}
		$zone = $this->zone();
		// PBoC Pro lets a zone set its own decimals.
		if ( null !== $zone && strtoupper( (string) $zone->get_currency() ) === $code && is_callable( array( $zone, 'get_price_num_decimals' ) ) && '' !== (string) $zone->get_price_num_decimals() ) {
			return max( 0, (int) $zone->get_price_num_decimals() );
		}
		return function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
	}

	/**
	 * Decimal places the bundle arithmetic keeps in base while the shopper pays in a zone.
	 *
	 * PBoC's own working precision (`get_rounding_precision()`, the zone's decimals
	 * plus three), so a base figure that stands for a manual price is not rounded
	 * before it is converted.
	 *
	 * @return int
	 */
	public function calc_decimals() {
		$zone = $this->zone();
		$base = $this->get_decimals( $this->get_base_currency() );
		if ( null === $zone || ! $this->converts_to( $zone, null ) || ! method_exists( $zone, 'get_rounding_precision' ) ) {
			return $base;
		}
		return max( $base, (int) $zone->get_rounding_precision() );
	}

	/**
	 * Format an amount already expressed in `$currency`.
	 *
	 * @param float       $amount   Amount in `$currency`.
	 * @param string|null $currency Currency code; null → the current one.
	 * @return string
	 */
	public function format( $amount, $currency = null ) {
		if ( ! function_exists( 'wc_price' ) ) {
			return number_format( (float) $amount, $this->get_decimals( $currency ) );
		}
		$code = null === $currency || '' === (string) $currency ? $this->get_current_currency() : strtoupper( (string) $currency );
		return wc_price(
			(float) $amount,
			array(
				'currency' => $code,
				'decimals' => $this->get_decimals( $code ),
			)
		);
	}

	/**
	 * The zone's manual price for a product, or null when the zone converts it at its rate.
	 *
	 * `_price` is the zone's active price, so a zone sale is already in it.
	 *
	 * @param \WC_Product $product Product to price.
	 * @return float|null
	 */
	private function manual_price( \WC_Product $product ) {
		$zone = $this->zone();
		if ( null === $zone || ! $this->converts_to( $zone, null ) || ! method_exists( $zone, 'is_exchange_rate_price' ) || ! method_exists( $zone, 'get_postmeta' ) ) {
			return null;
		}
		if ( $zone->is_exchange_rate_price( $product ) ) {
			return null;
		}
		$price = $zone->get_postmeta( $product->get_id(), '_price' );
		return is_numeric( $price ) ? (float) $price : null;
	}

	/**
	 * Is the price PBoC shows for this product anything but the base at the zone's rate?
	 *
	 * A manual price, or a rate price PBoC Pro's rounding moved (CA$60.16 shown as
	 * CA$59.99). Either way the cart discounts the shown price, not a conversion.
	 *
	 * @param \WC_Product $product Product to test.
	 * @param float|null  $raw     Base price to resolve against; null reads the product's own.
	 * @return bool
	 */
	public function has_custom_price( \WC_Product $product, $raw = null ) {
		return null !== $this->manual_price( $product ) || $this->rounds_rate_price( $product, $raw );
	}

	/**
	 * Does the zone's rounding move this product's rate price off the plain conversion?
	 *
	 * @param \WC_Product $product Product to test.
	 * @param float|null  $raw     Base price; null reads the product's own.
	 * @return bool
	 */
	private function rounds_rate_price( \WC_Product $product, $raw = null ) {
		$zone = $this->zone();
		if ( null === $zone || ! $this->converts_to( $zone, null ) || ! method_exists( $zone, 'get_exchange_rate_price' ) || ! method_exists( $zone, 'get_rounding_precision' ) ) {
			return false;
		}
		$raw = null === $raw ? $this->raw_base_price( $product ) : (float) $raw;
		if ( $raw <= 0 ) {
			return false;
		}
		$decimals = max( 0, (int) $zone->get_rounding_precision() - 3 );
		$shown    = (float) $zone->get_exchange_rate_price( $raw, true, 'product', $product );
		$plain    = round( (float) $zone->get_exchange_rate_price( $raw, false ), $decimals );
		return abs( $shown - $plain ) > 0.5 / pow( 10, $decimals );
	}

	/**
	 * The zone the shopper is priced in, so a cart can tell when it changed.
	 *
	 * @return string Zone id; empty with no zone.
	 */
	public function pricing_context() {
		$zone = $this->zone();
		return null !== $zone && method_exists( $zone, 'get_id' ) ? (string) $zone->get_id() : '';
	}

	/**
	 * The price PBoC shows for a product in the shopper's zone.
	 *
	 * The manual price, or the base converted and rounded the way PBoC prices a
	 * product, read without the product getters so no other price filter joins in.
	 *
	 * @param \WC_Product $product Product to price.
	 * @param float|null  $raw     Base price to convert; null reads the product's own.
	 * @return float
	 */
	public function get_display_price( \WC_Product $product, $raw = null ) {
		$manual = $this->manual_price( $product );
		if ( null !== $manual ) {
			return $manual;
		}
		$raw  = null === $raw ? $this->raw_base_price( $product ) : (float) $raw;
		$zone = $this->zone();
		if ( null === $zone || ! $this->converts_to( $zone, null ) || $raw <= 0 ) {
			return $raw;
		}
		if ( method_exists( $zone, 'get_exchange_rate_price' ) ) {
			return (float) $zone->get_exchange_rate_price( $raw, true, 'product', $product );
		}
		return $raw * (float) $zone->get_exchange_rate();
	}

	/**
	 * A product's unit price in base currency.
	 *
	 * PBoC converts through filters and never writes the converted figure back
	 * onto the product, so the edit-context read is the base price.
	 *
	 * @param \WC_Product $product Product to price.
	 * @return float
	 */
	public function raw_base_price( \WC_Product $product ) {
		return (float) $product->get_price( 'edit' );
	}

	/**
	 * PBoC leaves a price written onto the product alone (`get_metakey_from_filter()`
	 * skips a property in `get_changes()`), so a converted figure is not converted twice.
	 *
	 * @return bool
	 */
	public function reconverts_written_price() {
		return false;
	}

	/**
	 * Read variation prices with PBoC's zone pricing suspended.
	 *
	 * @param callable $read Reader returning the raw prices.
	 * @return mixed Whatever `$read` returns.
	 */
	public function with_raw_variation_prices( callable $read ) {
		// Nesting would let the inner `finally` restore the filters, and drop the
		// hash discriminator, while the outer read is still running.
		if ( self::$suspended || null === $this->zone() ) {
			return $read();
		}
		// Named as PBoC registers it (`array( __CLASS__, … )`): remove_filter() matches the string exactly.
		$callback        = array( 'WCPBC_Frontend_Pricing', 'get_product_price_property' );
		$removed         = array();
		self::$suspended = true;
		foreach ( self::VARIATION_HOOKS as $hook ) {
			if ( remove_filter( $hook, $callback, self::PRICE_PRIORITY ) ) {
				$removed[] = $hook;
			}
		}
		add_filter( 'woocommerce_get_variation_prices_hash', array( __CLASS__, 'raw_prices_hash' ), 10000 );
		try {
			return $read();
		} finally {
			self::$suspended = false;
			remove_filter( 'woocommerce_get_variation_prices_hash', array( __CLASS__, 'raw_prices_hash' ), 10000 );
			foreach ( $removed as $hook ) {
				add_filter( $hook, $callback, self::PRICE_PRIORITY, 2 );
			}
		}
	}

	/**
	 * Discriminate the variation-price cache key for a raw read.
	 *
	 * @param array|string $price_hash Cache key components.
	 * @return array|string
	 */
	public static function raw_prices_hash( $price_hash ) {
		if ( is_array( $price_hash ) ) {
			$price_hash['wffn_bundles_raw'] = 1;
			return $price_hash;
		}
		return $price_hash . 'wffn_bundles_raw';
	}

	/**
	 * Cast a PBoC price to float.
	 *
	 * PBoC returns floats or numeric strings; a localised string is parsed with
	 * the store's separators.
	 *
	 * @param mixed $value Price as PBoC returned it.
	 * @return float
	 */
	public function to_float( $value ) {
		if ( is_float( $value ) || is_int( $value ) || is_numeric( $value ) ) {
			return (float) $value;
		}
		$text = (string) $value;
		if ( function_exists( 'wc_get_price_thousand_separator' ) ) {
			$thousands = wc_get_price_thousand_separator();
			if ( '' !== $thousands ) {
				$text = str_replace( $thousands, '', $text );
			}
			$decimal = wc_get_price_decimal_separator();
			if ( '' !== $decimal ) {
				$text = str_replace( $decimal, '.', $text );
			}
		}
		return (float) preg_replace( '/[^0-9.\-]/', '', $text );
	}
}
