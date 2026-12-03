<?php
namespace ACFWP\Models\Third_Party_Integrations\WC;

use ACFWP\Abstracts\Abstract_Main_Plugin_Class;
use ACFWP\Abstracts\Base_Model;
use ACFWP\Helpers\Helper_Functions;
use ACFWP\Helpers\Plugin_Constants;
use ACFWP\Interfaces\Model_Interface;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Model that integrates WooCommerce Product Bundles with the coupon system.
 *
 * This is the shared scaffold for the Product Bundles integration (epic #1621). It ships
 * infrastructure only and is deliberately inert: there is no cart condition matching, no BOGO
 * logic, no Add Products wiring and no discount math here. Those land in the consuming
 * sub-issues:
 *
 * - #1623 Cart Conditions: hybrid/asymmetric bundle matching.
 * - #1624 BOGO Deals: bundle trigger/"get" matching and reward bundle tracking.
 * - #1625 Add Products: bundle add/remove, quantity lock and child add guard.
 * - #1626 Discount application across both pricing modes and both application modes.
 *
 * The one user visible behaviour here is product picker enablement, which is an agreed and
 * documented deviation from the scaffold doctrine: a bundle cannot be selected in the Cart
 * Conditions, BOGO or Add Products panels until the picker allows the type, so every sub-issue
 * would otherwise be soft blocked on it.
 *
 * Public Model.
 *
 * @since 4.1.1
 */
class WC_Product_Bundles extends Base_Model implements Model_Interface {
    /*
    |--------------------------------------------------------------------------
    | Class Properties
    |--------------------------------------------------------------------------
     */

    /**
     * Plugin basename of WooCommerce Product Bundles.
     *
     * @since 4.1.1
     * @access public
     * @var string
     */
    const PLUGIN_BASENAME = 'woocommerce-product-bundles/woocommerce-product-bundles.php';

    /**
     * Stable unit prices already resolved this request, keyed by cart item key.
     *
     * Every value-bearing line of a bundle is re-read inside every other line's discount
     * callback, so an uncached resolve costs O(N^2) product loads per totals pass. Safe to
     * memoise because every source get_stable_line_price() reads is request-static catalog data.
     *
     * @since 4.1.1
     * @access private
     * @var array
     */
    private static $stable_line_prices = array();

    /**
     * Catalog products already loaded this request, keyed by product or variation id.
     *
     * A bundle container is resolved once per value-bearing line of its own bundle, and
     * constructing a WC_Product_Bundle loads all of its bundled items.
     *
     * @since 4.1.1
     * @access private
     * @var array
     */
    private static $line_products = array();

    /*
    |--------------------------------------------------------------------------
    | Class Methods
    |--------------------------------------------------------------------------
     */

    /**
     * Class constructor.
     *
     * @since 4.1.1
     * @access public
     *
     * @param Abstract_Main_Plugin_Class $main_plugin      Main plugin object.
     * @param Plugin_Constants           $constants        Plugin constants object.
     * @param Helper_Functions           $helper_functions Helper functions object.
     */
    public function __construct( Abstract_Main_Plugin_Class $main_plugin, Plugin_Constants $constants, Helper_Functions $helper_functions ) {
        parent::__construct( $main_plugin, $constants, $helper_functions );
        $main_plugin->add_to_all_plugin_models( $this );
    }

    /*
    |--------------------------------------------------------------------------
    | Bundle relationship resolver
    |--------------------------------------------------------------------------
    |
    | Shared lookups for the parent/child relationship a bundle creates in the cart. Consumed by
    | #1623, #1624, #1625 and #1626.
    |
    | These are thin wrappers over the helper functions Product Bundles itself ships in
    | "wc-pb-functions.php" (stable since Product Bundles 5.0.0). Those already do exactly what
    | the integration needs: they read "bundled_by" and "bundled_items" straight off the cart item
    | array that is already in memory, so no bundled product is re-queried per cart item, and they
    | fail safe when the relationship data is absent or malformed. That matters because these run
    | inside cart condition and coupon evaluation, which fire on every cart and checkout change.
    |
    | Wrapping rather than calling "wc_pb_*" directly buys two things: every call is guarded with
    | "function_exists()", and the sub-issues code against one in-plugin surface, so a future
    | Product Bundles API change is absorbed here once instead of in four separate models.
    |
    | They are static on purpose. The four consumers are four separate singleton models and the
    | calls sit in per cart item loops, so a static call avoids both the magic __get() hop through
    | the main plugin object and any dependence on model registration order. Being static also
    | means they keep working, and keep returning their safe empty value, when Product Bundles is
    | inactive and run() has registered nothing at all.
    |
     */

    /**
     * Get the bundled child cart items of a bundle container cart item.
     *
     * Consumed by #1623, #1624, #1625 and #1626.
     *
     * @since 4.1.1
     * @access public
     *
     * @param array $cart_item     Cart item to resolve the children of.
     * @param array $cart_contents Cart contents to resolve against. Defaults to the live cart when
     *                             falsy, which is how Product Bundles' own helpers behave -- note
     *                             that passing an empty array therefore also falls back to the
     *                             live cart.
     * @return array Child cart items keyed by cart item key. Empty array when the item is not a
     *               bundle container, when the relationship data is malformed, or when Product
     *               Bundles is not loaded.
     */
    public static function get_bundled_children( $cart_item, $cart_contents = false ) {
        if ( ! is_array( $cart_item ) || ! function_exists( 'wc_pb_get_bundled_cart_items' ) ) {
            return array();
        }

        $children = wc_pb_get_bundled_cart_items( $cart_item, $cart_contents );

        return is_array( $children ) ? $children : array();
    }

    /**
     * Get the bundle container cart item of a bundled child cart item.
     *
     * Consumed by #1623, #1624, #1625 and #1626.
     *
     * @since 4.1.1
     * @access public
     *
     * @param array $cart_item     Cart item to resolve the parent of.
     * @param array $cart_contents Cart contents to resolve against. Defaults to the live cart when
     *                             falsy.
     * @return array|false The parent cart item, or false when the item is not bundled, when the
     *                     parent is no longer in the cart, or when Product Bundles is not loaded.
     */
    public static function get_bundle_parent( $cart_item, $cart_contents = false ) {
        if ( ! is_array( $cart_item ) || ! function_exists( 'wc_pb_get_bundled_cart_item_container' ) ) {
            return false;
        }

        return wc_pb_get_bundled_cart_item_container( $cart_item, $cart_contents );
    }

    /**
     * Check whether a cart item is a bundled child of a bundle that is still in the cart.
     *
     * Consumed by #1623, #1624, #1625 and #1626.
     *
     * This deliberately delegates to the validated "wc_pb_is_bundled_cart_item()" rather than the
     * looser "wc_pb_maybe_is_bundled_cart_item()", which only inspects the cart item's own data. A
     * stale "bundled_by" pointing at a parent that has left the cart must not count as a bundled
     * child: #1623's asymmetric rule excludes items whose "bundled_by" is set, and the loose check
     * would make it silently swallow an orphaned line.
     *
     * @since 4.1.1
     * @access public
     *
     * @param array $cart_item     Cart item to check.
     * @param array $cart_contents Cart contents to resolve against. Defaults to the live cart when
     *                             falsy.
     * @return bool True when the item is bundled and its parent is present, false otherwise --
     *              including when Product Bundles is not loaded.
     */
    public static function is_bundle_child( $cart_item, $cart_contents = false ) {
        if ( ! is_array( $cart_item ) || ! function_exists( 'wc_pb_is_bundled_cart_item' ) ) {
            return false;
        }

        return (bool) wc_pb_is_bundled_cart_item( $cart_item, $cart_contents );
    }

    /**
     * Check whether a product is a bundle.
     *
     * Consumed by #1624 and #1625, which both have to decide whether a product they are about to
     * put in the cart needs the bundle add path below or an ordinary add to cart.
     *
     * @since 4.1.1
     * @access public
     *
     * @param int $product_id Product ID to check.
     * @return bool True when the product is a bundle, false otherwise -- including when Product
     *              Bundles is not loaded.
     */
    public static function is_bundle_product( $product_id ) {
        if ( ! function_exists( 'wc_pb_is_product_bundle' ) ) {
            return false;
        }

        $product = wc_get_product( $product_id );

        return $product instanceof \WC_Product && wc_pb_is_product_bundle( $product );
    }

    /**
     * Add a bundle to the cart together with its bundled contents.
     *
     * Consumed by #1624 (BOGO reward bundles) and #1625 (Add Products).
     *
     * A bundle cannot be put in the cart with a plain "WC()->cart->add_to_cart()". Product Bundles
     * builds the child lines from a configuration stored on the container line, so a bare add
     * produces a container carrying no contents at all -- a bundle line that is not really a
     * bundle. This routes through Product Bundles' own entry point with the bundle's default
     * configuration, which is what the customer would get by opening the product page and adding
     * it without changing anything.
     *
     * Three caveats worth knowing before calling this:
     *
     * - Product Bundles only creates the child lines once the cart session has loaded, so this is
     *   safe inside cart calculation but not before the cart exists. Called earlier than that it
     *   adds the container on its own, which is not a usable bundle.
     * - The "$cart_item_data" passed here lands on the container line only. Product Bundles gives
     *   the children their own data, so anything a caller needs on the children has to be applied
     *   to them afterwards.
     * - A configuration Product Bundles will not build is reported two different ways depending on
     *   the request: a WP_Error normally, but a thrown exception on a REST or Store API request.
     *   Both are caught here and reported as a plain false, because callers run inside cart
     *   calculation where an escaping exception would abandon the rest of the discount run.
     *
     * @since 4.1.1
     * @access public
     *
     * @param int   $bundle_id      Bundle product ID.
     * @param int   $quantity       Number of bundles to add.
     * @param array $cart_item_data Optional data to store on the bundle's container cart item.
     * @return string|false The container cart item key, or false when the product is not a bundle,
     *                      when Product Bundles is not loaded, or when the add was rejected.
     */
    public static function add_bundle_to_cart( $bundle_id, $quantity, $cart_item_data = array() ) {
        if ( ! function_exists( 'WC_PB' ) || ! self::is_bundle_product( $bundle_id ) ) {
            return false;
        }

        $pb_cart = WC_PB()->cart;

        if ( ! is_callable( array( $pb_cart, 'parse_bundle_configuration' ) ) || ! is_callable( array( $pb_cart, 'add_bundle_to_cart' ) ) ) {
            return false;
        }

        try {
            $bundle        = wc_get_product( $bundle_id );
            $configuration = $pb_cart->parse_bundle_configuration( $bundle );
            $cart_key      = $pb_cart->add_bundle_to_cart( $bundle_id, $quantity, $configuration, $cart_item_data );
        } catch ( \Exception $e ) {
            return false;
        }

        if ( is_wp_error( $cart_key ) || ! $cart_key ) {
            return false;
        }

        return $cart_key;
    }

    /**
     * Check whether a bundled child cart item is priced individually.
     *
     * Consumed by #1626. `priced_individually` is a per-bundled-item flag (not a per-bundle
     * one), so a bundle can hold a mix of priced-individually and bundle-priced children (the
     * "hybrid" shape) -- this is why the flag is resolved per child rather than once per bundle.
     *
     * Resolved from the container cart item's already-loaded WC_Product_Bundle via
     * get_bundled_item(), not wc_pb_get_bundled_item(), so no bundled product is re-queried per
     * cart item (same no-extra-query contract as the resolvers above).
     *
     * @since 4.1.1
     * @access public
     *
     * @param array $cart_item     Cart item to check. Only true for a bundled CHILD line.
     * @param array $cart_contents Cart contents to resolve against. Defaults to the live cart
     *                             when falsy.
     * @return bool True when the cart item is a bundled child priced individually, false
     *              otherwise -- including when the item is not a bundled child, when its
     *              container's relationship data is malformed, or when Product Bundles is not
     *              loaded.
     */
    public static function is_priced_individually( $cart_item, $cart_contents = false ) {
        if ( ! self::is_bundle_child( $cart_item, $cart_contents ) ) {
            return false;
        }

        $container = self::get_bundle_parent( $cart_item, $cart_contents );

        if ( ! is_array( $container ) || ! isset( $container['data'] ) || ! $container['data'] instanceof \WC_Product_Bundle ) {
            return false;
        }

        $bundled_item_id = isset( $cart_item['bundled_item_id'] ) ? absint( $cart_item['bundled_item_id'] ) : 0;
        $bundled_item    = $bundled_item_id ? $container['data']->get_bundled_item( $bundled_item_id ) : false;

        return $bundled_item instanceof \WC_Bundled_Item && $bundled_item->is_priced_individually();
    }

    /**
     * Get the value-bearing lines of a bundle: the cart item(s) that actually carry the
     * bundle's value, keyed by cart item key.
     *
     * Consumed by #1626. Accepts either the container or one of its children and resolves the
     * container either way. A line is value-bearing when it is a container with a non-zero
     * BASE price, or a bundled child priced individually (see is_priced_individually()). The
     * container test reads get_stable_line_price() rather than the cart item's live price, so
     * the answer is a static property of the bundle and does not change once something in the
     * request has repriced a line (a BOGO override deal raising a $0 container, say). This always
     * returns a SET rather than a single mode, because a bundle can hold both kinds of line at
     * once (the "hybrid" shape: a container with its own base price AND priced-individually
     * children) -- a boolean or enum could not express that without silently under-discounting
     * one side of it.
     *
     * @since 4.1.1
     * @access public
     *
     * @param array $cart_item     Container or bundled child cart item.
     * @param array $cart_contents Cart contents to resolve against. Defaults to the live cart
     *                             when falsy.
     * @return array Value-bearing cart items keyed by cart item key. Empty array when the item
     *               is not part of a bundle, when the relationship data is malformed, or when
     *               Product Bundles is not loaded.
     */
    public static function get_value_bearing_lines( $cart_item, $cart_contents = false ) {
        if ( ! is_array( $cart_item ) ) {
            return array();
        }

        $container = self::is_bundle_child( $cart_item, $cart_contents )
            ? self::get_bundle_parent( $cart_item, $cart_contents )
            : $cart_item;

        if ( ! is_array( $container ) || empty( $container['bundled_items'] ) || ! isset( $container['data'] ) || ! $container['data'] instanceof \WC_Product_Bundle ) {
            return array();
        }

        $lines = array();

        // the container itself is value-bearing when it carries its own non-zero BASE price --
        // bundle-priced and hybrid containers both qualify, a pure priced-individually
        // container (base price 0) does not. Read from the stable base price, never the live
        // cart price, so a repricing earlier in the request cannot flip the answer.
        if ( isset( $container['key'] ) && self::get_stable_line_price( $container, $container ) > 0 ) {
            $lines[ $container['key'] ] = $container;
        }

        foreach ( self::get_bundled_children( $container, $cart_contents ) as $child_key => $child ) {
            if ( self::is_priced_individually( $child, $cart_contents ) ) {
                $lines[ $child_key ] = $child;
            }
        }

        return $lines;
    }

    /**
     * Get the price of a bundle line from a source that repricing does not touch.
     *
     * Consumed by #1626. Every caller that splits a discount across a bundle's value-bearing
     * lines has to read the same basis for each line, but a cart item's own "data" product is a
     * clone whose price is mutated in place -- by Product Bundles while it builds the bundle, by
     * the free plugin's BOGO implementation, and by this plugin's own price-modification mode.
     * A basis read from those prices therefore shrinks as the loop that uses it proceeds, so each
     * line is measured against a different total and the shares stop adding up.
     *
     * The stable source is the catalog product behind the line, priced the way Product Bundles
     * itself prices it. For a bundled child that means the cart line's OWN product -- the chosen
     * VARIATION, not the variable parent, whose get_price() is the cheapest variation and would
     * read $100 for a $300 selection -- run through WC_Bundled_Item::get_raw_price(), which reads
     * the "edit" price (so no live price filter can touch it) and applies the bundled item's own
     * discount (so a child configured at 10% off is measured at $180, not $200). A container
     * resolves through its own product id, where WC_Product_Bundle::get_price() is the bundle's
     * BASE price, not the aggregated min price shown in the catalog. The live price is only the
     * last-resort fallback, for a line whose product cannot be resolved at all.
     *
     * Resolved prices are memoised per cart line for the rest of the request: every value-bearing
     * line is re-read inside every other line's discount callback, so without the cache a bundle
     * of N children costs O(N^2) product loads per totals pass. The cache is safe because every
     * source it reads is request-static catalog data -- which is the same property that makes the
     * repricing idempotent.
     *
     * @since 4.1.1
     * @access public
     *
     * @param array $line      Cart item to read the price of.
     * @param array $container The bundle container cart item the line belongs to. Pass the line
     *                         itself when it is the container.
     * @return float The line's stable unit price, or 0.0 when it cannot be read at all.
     */
    public static function get_stable_line_price( $line, $container ) {
        if ( ! is_array( $line ) ) {
            return 0.0;
        }

        $cache_key = isset( $line['key'] ) ? (string) $line['key'] : '';

        if ( '' !== $cache_key && isset( self::$stable_line_prices[ $cache_key ] ) ) {
            return self::$stable_line_prices[ $cache_key ];
        }

        $price = null;

        if ( ! empty( $line['bundled_item_id'] ) && isset( $container['data'] ) && $container['data'] instanceof \WC_Product_Bundle ) {
            $bundled_item = $container['data']->get_bundled_item( absint( $line['bundled_item_id'] ) );
            $product      = self::get_line_product( $line );

            if ( $bundled_item instanceof \WC_Bundled_Item && $product instanceof \WC_Product ) {
                $raw_price = $bundled_item->get_raw_price( $product );

                if ( is_numeric( $raw_price ) ) {
                    $price = (float) $raw_price;
                }
            }
        } elseif ( ! empty( $line['product_id'] ) ) {
            $product = self::get_line_product( $line );

            if ( $product instanceof \WC_Product ) {
                $price = (float) $product->get_price();
            }
        }

        if ( is_null( $price ) ) {
            $price = isset( $line['data'] ) && $line['data'] instanceof \WC_Product ? (float) $line['data']->get_price() : 0.0;
        }

        if ( '' !== $cache_key ) {
            self::$stable_line_prices[ $cache_key ] = $price;
        }

        return $price;
    }

    /**
     * Resolve the catalog product a cart line actually refers to.
     *
     * The line's own "data" is a clone whose price other code mutates in place, so the catalog
     * product is loaded fresh by id instead. A variation line resolves to the VARIATION, never
     * the variable parent -- the parent's get_price() is the cheapest variation, which is the
     * wrong number for any selection other than the cheapest one.
     *
     * Loads are memoised per id for the rest of the request; a bundle container in particular is
     * resolved by every value-bearing line of the bundle, and constructing a WC_Product_Bundle
     * loads all of its bundled items.
     *
     * @since 4.1.1
     * @access private
     *
     * @param array $line Cart item to resolve the product of.
     * @return \WC_Product|null The line's catalog product, or null when it cannot be resolved.
     */
    private static function get_line_product( $line ) {
        $product_id = ! empty( $line['variation_id'] ) ? absint( $line['variation_id'] ) : absint( isset( $line['product_id'] ) ? $line['product_id'] : 0 );

        if ( ! $product_id ) {
            return null;
        }

        if ( ! isset( self::$line_products[ $product_id ] ) ) {
            $product = wc_get_product( $product_id );

            self::$line_products[ $product_id ] = $product instanceof \WC_Product ? $product : null;
        }

        return self::$line_products[ $product_id ];
    }

    /**
     * Convert a price we want a bundle line to END UP at into the price to hand set_price().
     *
     * Product Bundles applies a bundled item's own discount through price FILTERS by default
     * (`woocommerce_bundled_cart_item_discount_method`), not by writing the discounted figure
     * onto the cart item once. Under that method every get_price() read on a bundled child runs
     * the item discount over whatever raw price is currently stored -- so a child configured at
     * 10% off that we set to $150 is read back as $135, and the discount lands twice. Dividing
     * the target out by the same factor first makes the read-back price the one we intended.
     *
     * Only price-modification mode needs this: the coupon-amount path returns a discount amount
     * and never writes a price. Returns the target unchanged for a container, for a child with no
     * item discount, and under the "props" discount method, where set_price() is read back
     * verbatim.
     *
     * @since 4.1.1
     * @access public
     *
     * @param array $line      Cart item whose price is about to be set.
     * @param array $container The bundle container cart item the line belongs to.
     * @param float $target    The price the line should read back as.
     * @return float The price to pass to set_price() so the line reads back as $target.
     */
    public static function get_reprice_value( $line, $container, $target ) {
        if ( ! is_array( $line ) || empty( $line['bundled_item_id'] ) || ! isset( $container['data'] ) || ! $container['data'] instanceof \WC_Product_Bundle ) {
            return (float) $target;
        }

        if ( ! class_exists( '\WC_PB_Product_Prices' ) || 'filters' !== \WC_PB_Product_Prices::get_bundled_cart_item_discount_method() ) {
            return (float) $target;
        }

        $bundled_item = $container['data']->get_bundled_item( absint( $line['bundled_item_id'] ) );

        if ( ! $bundled_item instanceof \WC_Bundled_Item ) {
            return (float) $target;
        }

        $discount = (float) $bundled_item->get_discount( 'cart' );

        if ( 0.0 >= $discount || 100.0 <= $discount ) {
            return (float) $target;
        }

        return (float) $target * 100 / ( 100 - $discount );
    }

    /*
    |--------------------------------------------------------------------------
    | WC_Product_Bundles implementation
    |--------------------------------------------------------------------------
     */

    /**
     * Allow bundle products to be returned by the coupon product search.
     *
     * Consumed by #1623, #1624 and #1625, which all need a bundle to be selectable in their panel.
     * The filter takes no panel context, so this enables the bundle type for every surface behind
     * the shared product search handler.
     *
     * @since 4.1.1
     * @access public
     *
     * @param array $types Allowed product types.
     * @return array Filtered allowed product types.
     */
    public function add_bundle_to_product_search_allowed_types( $types ) {
        if ( ! is_array( $types ) ) {
            return $types;
        }

        // A store owner can already opt the type in through the additional product types setting,
        // so it may be present before this filter runs.
        if ( ! in_array( 'bundle', $types, true ) ) {
            $types[] = 'bundle';
        }

        return $types;
    }

    /**
     * Label bundle products in the coupon product search results.
     *
     * Consumed by #1623, #1624 and #1625, so a store owner can tell a bundle apart from a plain
     * product when picking one.
     *
     * The response is a map of product ID to display name. An ID present in $products can be
     * absent from $response -- the allowed types gate drops disallowed types, and the free
     * plugin's WPML support unsets translated products on this same filter -- so only entries that
     * are actually still in the response are relabelled, and nothing else is touched.
     *
     * @since 4.1.1
     * @access public
     *
     * @param array $response Product ID and name pairs.
     * @param array $products Array of WC_Product objects.
     * @return array Filtered response data.
     */
    public function append_bundle_label_in_search_response( $response, $products ) {
        if ( ! is_array( $response ) || ! is_array( $products ) ) {
            return $response;
        }

        foreach ( $products as $product ) {

            if ( ! $product instanceof \WC_Product || 'bundle' !== $product->get_type() ) {
                continue;
            }

            $product_id = $product->get_id();

            if ( ! isset( $response[ $product_id ] ) ) {
                continue;
            }

            $response[ $product_id ] = sprintf(
                /* translators: %s: Bundle product display name. */
                __( '%s (Bundle)', 'advanced-coupons-for-woocommerce' ),
                $response[ $product_id ]
            );
        }

        return $response;
    }

    /*
    |--------------------------------------------------------------------------
    | Fulfill implemented interface contracts
    |--------------------------------------------------------------------------
     */

    /**
     * Execute WC_Product_Bundles class.
     *
     * @since 4.1.1
     * @access public
     * @inherit ACFWP\Interfaces\Model_Interface
     */
    public function run() {

        if ( ! $this->_helper_functions->is_plugin_active( self::PLUGIN_BASENAME ) ) {
            return;
        }

        add_filter( 'acfw_product_search_allowed_types', array( $this, 'add_bundle_to_product_search_allowed_types' ) );
        add_filter( 'acfw_json_search_products_response', array( $this, 'append_bundle_label_in_search_response' ), 10, 2 );
    }
}
