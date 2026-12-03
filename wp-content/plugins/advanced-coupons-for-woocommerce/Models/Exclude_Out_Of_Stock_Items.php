<?php
namespace ACFWP\Models;

use ACFWP\Abstracts\Abstract_Main_Plugin_Class;
use ACFWP\Abstracts\Base_Model;
use ACFWP\Helpers\Helper_Functions;
use ACFWP\Helpers\Plugin_Constants;
use ACFWP\Interfaces\Model_Interface;
use ACFWP\Models\Objects\Advanced_Coupon;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Model that houses the logic of excluding out of stock and backordered items from a coupon's
 * discount.
 *
 * @since 4.2
 */
class Exclude_Out_Of_Stock_Items extends Base_Model implements Model_Interface {

    /**
     * Cache of the resolved "exclude out of stock items" flag, keyed by coupon ID.
     *
     * Building an Advanced_Coupon reads the coupon's post meta, and the discount filters below run
     * per item, per coupon, per totals recalculation. Caching the resolved flag keeps that to one
     * read per coupon per request.
     *
     * @since 4.2
     * @access private
     * @var array
     */
    private $_enabled_cache = array();

    /*
    |--------------------------------------------------------------------------
    | Class Methods
    |--------------------------------------------------------------------------
     */

    /**
     * Class constructor.
     *
     * @since 4.2
     * @access public
     *
     * @param Abstract_Main_Plugin_Class $main_plugin      Main plugin object.
     * @param Plugin_Constants           $constants        Plugin constants object.
     * @param Helper_Functions           $helper_functions Helper functions object.
     */
    public function __construct( Abstract_Main_Plugin_Class $main_plugin, Plugin_Constants $constants, Helper_Functions $helper_functions ) {
        parent::__construct( $main_plugin, $constants, $helper_functions );
        $main_plugin->add_to_all_plugin_models( $this );
        $main_plugin->add_to_public_models( $this );
    }

    /*
    |--------------------------------------------------------------------------
    | Implementation
    |--------------------------------------------------------------------------
     */

    /**
     * Determine whether a product should be excluded from a coupon's discount because it is out
     * of stock or on backorder.
     *
     * A variation stores its own stock status independently of "Manage stock?" (that setting only
     * controls quantity tracking), so WC_Product::get_stock_status() is authoritative for it too
     * and never needs a parent fallback.
     *
     * @since 4.2
     * @access public
     *
     * @param \WC_Product                $product Product object.
     * @param \WC_Coupon|Advanced_Coupon $coupon  Coupon object.
     * @return bool True when the product should be excluded, false otherwise.
     */
    public function is_product_excluded( $product, $coupon ) {
        if ( ! $product instanceof \WC_Product || ! $this->is_enabled_for_coupon( $coupon ) ) {
            return false;
        }

        return $this->_is_stock_status_excluded( $product );
    }

    /**
     * Determine whether a product's stock status is one this feature excludes.
     *
     * @since 4.2
     * @access private
     *
     * @param \WC_Product $product Product object.
     * @return bool True when the product is out of stock or on backorder, false otherwise.
     */
    private function _is_stock_status_excluded( $product ) {
        return $product instanceof \WC_Product && in_array( $product->get_stock_status(), array( 'outofstock', 'onbackorder' ), true );
    }

    /**
     * Determine whether a coupon has the out of stock exclusion turned on.
     *
     * BOGO coupons are excluded by design: they grant products rather than discount existing
     * lines, and are out of scope for this feature. Without this guard they would be affected,
     * because WC_Discounts::apply_coupon_custom() only offers the filtered item list to the
     * woocommerce_coupon_get_discount_amount hook that BOGO relies on.
     *
     * @since 4.2
     * @access public
     *
     * @param \WC_Coupon|Advanced_Coupon $coupon Coupon object.
     * @return bool True when the exclusion applies to this coupon, false otherwise.
     */
    public function is_enabled_for_coupon( $coupon ) {
        if ( ! $coupon instanceof \WC_Coupon ) {
            return false;
        }

        if ( $coupon->is_type( 'acfw_bogo' ) ) {
            return false;
        }

        $coupon_id = $coupon->get_id();

        // A virtual coupon has no stored ID, so resolve it every time rather than cache under 0.
        if ( $coupon_id && isset( $this->_enabled_cache[ $coupon_id ] ) ) {
            return $this->_enabled_cache[ $coupon_id ];
        }

        $advanced_coupon = $coupon instanceof Advanced_Coupon ? $coupon : new Advanced_Coupon( $coupon );
        $enabled         = 'yes' === $advanced_coupon->get_advanced_prop( 'exclude_out_of_stock_items' );

        if ( $coupon_id ) {
            $this->_enabled_cache[ $coupon_id ] = $enabled;
        }

        return $enabled;
    }

    /**
     * Prevent an excluded product from being discounted by a percentage or fixed-product coupon,
     * and by Product Discount Rules, on WooCommerce versions that lack the
     * woocommerce_coupon_get_items_to_apply filter (below 8.8.0).
     *
     * On WooCommerce 8.8.0+ this filter is left alone: WC_Discounts::validate_coupon_excluded_items()
     * requires at least one item to remain valid here or it rejects the whole coupon, which would
     * break the "never reject the coupon" rule for an all-excluded cart. filter_items_to_apply()
     * already excludes the item from every coupon type's discount computation on those versions.
     *
     * An order item is never excluded, so an admin "Recalculate" on a placed order cannot drop a line
     * that went out of stock because the customer bought the last unit.
     *
     * @since 4.2
     * @access public
     *
     * @param bool                      $valid   Filter return value.
     * @param \WC_Product               $product Product object.
     * @param \WC_Coupon                $coupon  WC_Coupon object.
     * @param array|\WC_Order_Item|null $values  Cart item data, or an order item on an order recalculation.
     * @return bool Filtered valid value.
     */
    public function restrict_out_of_stock_item_discount( $valid, $product, $coupon, $values = null ) {
        if ( version_compare( WC()->version, '8.8.0', '>=' ) || $values instanceof \WC_Order_Item ) {
            return $valid;
        }

        if ( $this->is_product_excluded( $product, $coupon ) ) {
            return false;
        }

        return $valid;
    }

    /**
     * Remove excluded items from the list of items a coupon will be applied to. This is the only
     * entry point that reaches cart-total coupon types (e.g. fixed cart), because
     * WC_Discounts::get_items_to_apply_coupon() only skips an item when both is_valid_for_product()
     * and is_valid_for_cart() return false.
     *
     * The exclusion is scoped to cart calculations. WC_Abstract_Order::recalculate_coupons() runs
     * this same filter against a placed order's items, and a product the customer bought the last
     * unit of is out of stock by then, so excluding it would change the order total from what the
     * customer paid.
     *
     * @since 4.2
     * @access public
     *
     * @param array              $items_to_apply Items the coupon will be applied to.
     * @param \WC_Coupon         $coupon         WC_Coupon object.
     * @param \WC_Discounts|null $discounts      Discounts object the items belong to.
     * @return array Filtered items to apply.
     */
    public function filter_items_to_apply( $items_to_apply, $coupon, $discounts = null ) {

        // Only exclude within cart calculations, never when recalculating a placed order.
        if ( $discounts instanceof \WC_Discounts && ! $discounts->get_object() instanceof \WC_Cart ) {
            return $items_to_apply;
        }

        // Return fast when the exclusion does not apply to this coupon.
        if ( ! $this->is_enabled_for_coupon( $coupon ) ) {
            return $items_to_apply;
        }

        foreach ( $items_to_apply as $key => $item ) {
            if ( isset( $item->product ) && $this->_is_stock_status_excluded( $item->product ) ) {
                unset( $items_to_apply[ $key ] );
            }
        }

        return $items_to_apply;
    }

    /*
    |--------------------------------------------------------------------------
    | Fulfill implemented interface contracts
    |--------------------------------------------------------------------------
     */

    /**
     * Execute Exclude_Out_Of_Stock_Items class.
     *
     * @since 4.2
     * @access public
     * @inherit ACFWP\Interfaces\Model_Interface
     */
    public function run() {
        add_filter( 'woocommerce_coupon_is_valid_for_product', array( $this, 'restrict_out_of_stock_item_discount' ), 10, 4 );
        add_filter( 'woocommerce_coupon_get_items_to_apply', array( $this, 'filter_items_to_apply' ), 10, 3 );
    }
}
