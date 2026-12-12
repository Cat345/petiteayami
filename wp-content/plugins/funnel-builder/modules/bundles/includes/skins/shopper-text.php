<?php
/** Shopper text — the words the bundle widgets print, translated once for the storefront and the editor preview. */
namespace WFFN\Bundles\Includes\Skins;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WFFN\Bundles\Includes\Helpers\WooCommerce;
use WFFN\Bundles\Includes\Storage\Bundle_Rules;

/**
 * The storefront skins and the editor's preview read their fixed words from here,
 * so the preview shows exactly what a shopper sees, in the store's language.
 */
class Shopper_Text {

	/**
	 * Every shopper text by key, per locale.
	 *
	 * @var array<string,array<string,string>>
	 */
	private static $all = array();

	/**
	 * Every shopper text by key.
	 *
	 * @return array<string,string>
	 */
	public static function all() {
		$locale = determine_locale();
		if ( isset( self::$all[ $locale ] ) ) {
			return self::$all[ $locale ];
		}
		$text = array(
			'fixedTitle'    => __( 'Multi-product offer', 'funnel-builder' ),
			'fixedEmpty'    => __( 'Pick products in the Offer section to preview the bundle.', 'funnel-builder' ),
			'fixedBadge'    => WooCommerce::translated_or_woo( __( 'Most Popular', 'funnel-builder' ), 'Most Popular', 'Most popular' ),
			'fixedTotal'    => __( 'Bundle price', 'funnel-builder' ),
			'selectOptions' => WooCommerce::translated_or_woo( __( 'Select options', 'funnel-builder' ), 'Select options', 'Select options' ),
			/* translators: %s: attribute name, e.g. Size. */
			'selectAxis'    => WooCommerce::translated_or_woo( __( 'Select %s', 'funnel-builder' ), 'Select %s', 'Select %s' ),
			'chooseOption'  => WooCommerce::translated_or_woo( __( 'Choose an option', 'funnel-builder' ), 'Choose an option', 'Choose an option' ),
			// WooCommerce has no phrase for it, so the built-in words stand in.
			'fbtThis'       => __( 'This item:', 'funnel-builder' ),
			'fbtTotal'      => WooCommerce::translated_or_woo( __( 'Total:', 'funnel-builder' ), 'Total:', 'Total:' ),
			/* translators: %s: the amount saved on the set. */
			'fbtSave'       => WooCommerce::translated_or_woo( __( 'You save %s', 'funnel-builder' ), 'You save %s', 'Save %s' ),
			'fbtHeading'    => __( 'Frequently bought together', 'funnel-builder' ),
			'fbtInCart'     => __( 'Already in your cart', 'funnel-builder' ),
		);
		// Counted texts, one form per count the widget can show (keyed 'fbtAdd.3').
		for ( $n = 1; $n <= Bundle_Rules::FBT_MAX_COMPANIONS + 1; $n++ ) {
			/* translators: %d: number of products the button adds. */
			$text[ 'fbtAdd.' . $n ] = _n( 'Add %d item to cart', 'Add %d items to cart', $n, 'funnel-builder' );
			/* translators: 1: items still to add, 2: the discount, e.g. "10%". */
			$text[ 'fbtMore.' . $n ] = _n( 'Add %1$d more item to save %2$s', 'Add %1$d more items to save %2$s', $n, 'funnel-builder' );
			/* translators: 1: items to add, 2: the discount, e.g. "10%". */
			$text[ 'fbtNeed.' . $n ] = _n( 'Add %1$d item to save %2$s', 'Add %1$d items to save %2$s', $n, 'funnel-builder' );
		}

		/**
		 * The add-on's shopper texts, by key, beside these.
		 *
		 * @param array<string,string> $text Shopper texts so far.
		 */
		$all = apply_filters( 'wffn_bundles_shopper_text', $text );

		self::$all[ $locale ] = is_array( $all ) ? array_merge( $text, array_filter( $all, 'is_string' ) ) : $text;

		return self::$all[ $locale ];
	}

	/**
	 * One shopper text.
	 *
	 * @param string $key Text key.
	 * @return string
	 */
	public static function get( $key ) {
		$all = self::all();

		return (string) ( $all[ $key ] ?? '' );
	}
}
