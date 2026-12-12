<?php
/**
 * Adapter for WooPayments Multi-Currency.
 *
 * @package WFFN_Bundles
 */
namespace WFFN\Bundles\Includes\Compat\Currency;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooPayments Multi-Currency adapter.
 *
 * The only file in the plugin allowed to name WooPayments symbols; everything
 * else goes through Compat\Currency\Layer. WooPayments converts on read, in
 * `FrontendPrices` at priority 99 on the product price getters, and writes
 * nothing back onto the product, so the edit-context read is the base price.
 * Its conversion rounds and applies charm pricing, so `convert()` asks
 * WooPayments for the same figure rather than multiplying by the rate.
 *
 * Citation convention: `WCPay/<path>:n` is line n of WooPayments'
 * `includes/multi-currency/` folder.
 */
class Woopayments implements Switcher {

	/** The option listing the enabled currency codes (`WCPay/MultiCurrency.php`, `$id . '_enabled_currencies'`). */
	const OPTION_ENABLED = 'wcpay_multi_currency_enabled_currencies';

	/** Rate stamped on an order placed in another currency (`WCPay/FrontendPrices.php`, `add_order_meta()`). */
	const META_ORDER_RATE = '_wcpay_multi_currency_order_exchange_rate';

	/** Priority of WooPayments' product price filters (`WCPay/FrontendPrices.php`, `init_hooks()`). */
	const PRICE_PRIORITY = 99;

	/** @var bool Is a raw variation-price read already in progress? */
	private static $suspended = false;

	/**
	 * WooPayments' Multi-Currency instance, or null.
	 *
	 * @return object|null
	 */
	private function mc() {
		if ( ! function_exists( 'WC_Payments_Multi_Currency' ) ) {
			return null;
		}
		$mc = \WC_Payments_Multi_Currency();
		return is_object( $mc ) && method_exists( $mc, 'get_selected_currency' ) ? $mc : null;
	}

	/**
	 * Present, switched on, with a second currency, on a request WooPayments converts.
	 *
	 * Only predicates answerable at `plugins_loaded` are used, and none of them
	 * initialise Multi-Currency early: the layer memoises the adapter, and
	 * WooPayments selects its rendering mode on first initialisation.
	 *
	 * @return bool
	 */
	public function is_active() {
		if ( ! function_exists( 'WC_Payments_Multi_Currency' ) || ! class_exists( '\WCPay\MultiCurrency\MultiCurrency' ) ) {
			return false;
		}
		if ( method_exists( '\WCPay\MultiCurrency\MultiCurrency', 'is_enabled' ) && ! \WCPay\MultiCurrency\MultiCurrency::is_enabled() ) {
			return false;
		}
		// WooPayments adds the store currency itself, so the option may list only the others.
		$others = array_diff( array_map( 'strtoupper', (array) get_option( self::OPTION_ENABLED, array() ) ), array( $this->get_base_currency() ) );
		if ( array() === $others ) {
			return false;
		}
		return $this->request_is_converted();
	}

	/**
	 * Does WooPayments register its price and currency filters on this request?
	 *
	 * Mirrors the gate in `FrontendPrices::init_hooks()` and
	 * `FrontendCurrencies::init_hooks()`: no wp-admin (admin-ajax included), no
	 * cron, no REST call made from wp-admin. Storefront `wc-ajax` and the Store
	 * API are converted.
	 *
	 * @return bool
	 */
	private function request_is_converted() {
		if ( is_admin() || wp_doing_cron() ) {
			return false;
		}
		if ( class_exists( '\WCPay\MultiCurrency\Utils' ) && method_exists( '\WCPay\MultiCurrency\Utils', 'is_admin_api_request' ) && function_exists( 'WC' ) && WC() ) {
			return ! \WCPay\MultiCurrency\Utils::is_admin_api_request();
		}
		return true;
	}

	/**
	 * The currency the shopper is browsing in.
	 *
	 * @return string
	 */
	public function get_current_currency() {
		$mc = $this->mc();
		return null === $mc ? '' : strtoupper( (string) $mc->get_selected_currency()->get_code() );
	}

	/**
	 * The store's base currency.
	 *
	 * WooPayments' default currency is the `woocommerce_currency` option itself.
	 *
	 * @return string
	 */
	public function get_base_currency() {
		return strtoupper( (string) get_option( 'woocommerce_currency', '' ) );
	}

	/**
	 * Base → display, with WooPayments' own rounding and charm pricing.
	 *
	 * @param float       $amount Amount in base currency.
	 * @param string|null $to     Target currency; null → the current one.
	 * @return float
	 */
	public function convert( $amount, $to = null ) {
		$amount   = (float) $amount;
		$currency = $this->currency( $to );
		if ( null === $currency || $currency->get_is_default() ) {
			return $amount;
		}
		return (float) $this->mc()->get_price( $amount, 'product', $currency );
	}

	/**
	 * Display → base, at the plain rate.
	 *
	 * @param float       $amount Amount in `$from`.
	 * @param string|null $from   Source currency; null → the current one.
	 * @return float
	 */
	public function get_base_amount( $amount, $from = null ) {
		$amount   = (float) $amount;
		$currency = $this->currency( $from );
		if ( null === $currency || $currency->get_is_default() ) {
			return $amount;
		}
		$rate = (float) $currency->get_rate();
		return $rate > 0 ? $amount / $rate : $amount;
	}

	/**
	 * An order's amount converted back to base at the rate stamped on the order.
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
			return $amount / $this->precise_rate( $currency, $rate );
		}
		return $this->get_base_amount( $amount, $currency );
	}

	/**
	 * The unrounded rate behind a rate WooPayments stamped on an order.
	 *
	 * WooPayments stores the rate rounded to the order currency's decimals, so
	 * 1.4375 is stored as 1.44. Today's rate is used only while it still rounds
	 * to the stored figure, i.e. while it is the rate the order was placed at.
	 *
	 * @param string $code   Order currency code.
	 * @param float  $stored Rate stamped on the order.
	 * @return float
	 */
	private function precise_rate( $code, $stored ) {
		$object = $this->currency( $code );
		if ( null === $object || $object->get_is_default() ) {
			return $stored;
		}
		$live     = (float) $object->get_rate();
		$decimals = $this->get_decimals( $code );
		return $live > 0 && abs( round( $live, $decimals ) - round( $stored, $decimals ) ) < 1e-9 ? $live : $stored;
	}

	/**
	 * Whether this order can be brought back to base from what WooPayments stored.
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
		$fallback = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		$object   = $this->currency( $currency );
		if ( null === $object ) {
			return $fallback;
		}
		// The store's own setting, read past the filter WooPayments puts on it.
		if ( $object->get_is_default() ) {
			return max( 0, (int) get_option( 'woocommerce_price_num_decimals', 2 ) );
		}
		if ( $object->get_is_zero_decimal() ) {
			return 0;
		}
		if ( class_exists( '\WC_Payments' ) && method_exists( '\WC_Payments', 'get_localization_service' ) ) {
			$format = \WC_Payments::get_localization_service()->get_currency_format( $object->get_code() );
			if ( is_array( $format ) && isset( $format['num_decimals'] ) ) {
				return absint( $format['num_decimals'] );
			}
		}
		return $fallback;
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
		$code = '' === (string) $currency ? $this->get_current_currency() : strtoupper( (string) $currency );
		return wc_price(
			(float) $amount,
			array(
				'currency' => $code,
				'decimals' => $this->get_decimals( $code ),
			)
		);
	}

	/**
	 * WooPayments has no per-product currency prices: every price is rate-derived.
	 *
	 * @param \WC_Product $product Product to test.
	 * @param float|null  $raw     Base price to resolve against.
	 * @return bool
	 */
	public function has_custom_price( \WC_Product $product, $raw = null ) {
		return false;
	}

	/**
	 * WooPayments' own display price for a product.
	 *
	 * Asks the converter directly rather than reading `get_price()`, so the
	 * plugin's own priority-10000 filter cannot participate. Honours
	 * WooPayments' per-product opt-out filter, as its own price filter does.
	 *
	 * @param \WC_Product $product Product to price.
	 * @param float|null  $raw     Base price to convert; null reads the product's own.
	 * @return float
	 */
	public function get_display_price( \WC_Product $product, $raw = null ) {
		$raw = null === $raw ? (float) $product->get_price( 'edit' ) : (float) $raw;
		$mc  = $this->mc();
		if ( null === $mc || $raw <= 0 ) {
			return $raw;
		}
		if ( method_exists( $mc, 'get_compatibility' ) ) {
			$compat = $mc->get_compatibility();
			if ( is_object( $compat ) && method_exists( $compat, 'should_convert_product_price' ) && ! $compat->should_convert_product_price( $product ) ) {
				return $raw;
			}
		}
		return (float) $mc->get_price( $raw, 'product' );
	}

	/**
	 * A product's unit price in base currency.
	 *
	 * WooPayments converts through a filter and never writes the converted figure
	 * back onto the product, so the edit-context read is the base price.
	 *
	 * @param \WC_Product $product Product to price.
	 * @return float
	 */
	public function raw_base_price( \WC_Product $product ) {
		return (float) $product->get_price( 'edit' );
	}

	/**
	 * Read variation prices with WooPayments' conversion suspended.
	 *
	 * WooPayments converts the whole array on `woocommerce_variation_prices`,
	 * and adds the rate to the price hash, so the callback comes off and the
	 * hash is discriminated for the raw read.
	 *
	 * @param callable $read Reader returning the raw prices.
	 * @return mixed Whatever `$read` returns.
	 */
	public function with_raw_variation_prices( callable $read ) {
		$mc = $this->mc();
		// Nesting would let the inner `finally` restore conversion, and drop the
		// hash discriminator, while the outer read is still running.
		if ( null === $mc || self::$suspended ) {
			return $read();
		}
		// Without the converter's handle the read would come back converted; report it failed.
		if ( ! method_exists( $mc, 'get_frontend_prices' ) ) {
			return null;
		}
		// Resolved before the flag is set, so a throw here cannot leave it stuck.
		$callback        = array( $mc->get_frontend_prices(), 'get_variation_price_range' );
		$removed         = remove_filter( 'woocommerce_variation_prices', $callback, self::PRICE_PRIORITY );
		self::$suspended = true;
		add_filter( 'woocommerce_get_variation_prices_hash', array( __CLASS__, 'raw_prices_hash' ), 10000 );
		try {
			return $read();
		} finally {
			self::$suspended = false;
			remove_filter( 'woocommerce_get_variation_prices_hash', array( __CLASS__, 'raw_prices_hash' ), 10000 );
			if ( $removed ) {
				add_filter( 'woocommerce_variation_prices', $callback, self::PRICE_PRIORITY );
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
	 * Cast a WooPayments price to float.
	 *
	 * WooPayments returns floats, and stringifies them with PHP's own `.` in its
	 * price filters; a localised string is parsed with the store's separators.
	 *
	 * @param mixed $value Price as WooPayments returned it.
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

	/**
	 * The enabled WooPayments currency for a code, defaulting to the selected one.
	 *
	 * @param string|null $code Currency code or null.
	 * @return object|null WooPayments Currency, or null when it is not enabled.
	 */
	private function currency( $code ) {
		$mc = $this->mc();
		if ( null === $mc ) {
			return null;
		}
		if ( null === $code || '' === (string) $code ) {
			return $mc->get_selected_currency();
		}
		$enabled = (array) $mc->get_enabled_currencies();
		return $enabled[ strtoupper( (string) $code ) ] ?? null;
	}
}
