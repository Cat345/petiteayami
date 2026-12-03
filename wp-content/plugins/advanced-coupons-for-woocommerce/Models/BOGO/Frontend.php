<?php
namespace ACFWP\Models\BOGO;

use ACFWF\Abstracts\Abstract_BOGO_Deal;
use ACFWF\Models\Objects\BOGO\Calculation;
use ACFWP\Abstracts\Abstract_Main_Plugin_Class;
use ACFWP\Abstracts\Base_Model;
use ACFWP\Helpers\Helper_Functions;
use ACFWP\Helpers\Plugin_Constants;
use ACFWP\Interfaces\Model_Interface;
use ACFWP\Models\Objects\Advanced_Coupon;
use ACFWP\Models\Third_Party_Integrations\WC\WC_Product_Bundles;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Model that houses the frontend logic of BOGO Deals.
 * Public Model.
 *
 * @since 2.6
 */
class Frontend extends Base_Model implements Model_Interface {
    /*
    |--------------------------------------------------------------------------
    | Class Properties
    |--------------------------------------------------------------------------
     */

    /**
     * Property that houses the model name to be used when calling publicly.
     *
     * @since 2.6
     * @access private
     * @var string
     */
    private $_model_name = 'BOGO_Frontend';

    /**
     * Property that houses the cache of products IDs under a category.
     * category_id => array( ...product_ids)
     *
     * @since 2.6
     * @access private
     * @var array
     */
    private $_category_products = array();

    /**
     * Property that houses the cache of products IDs under a brand.
     * brand_id => array( ...product_ids)
     *
     * @since 4.0.9
     * @access private
     * @var array
     */
    private $_brand_products = array();

    /**
     * Property that houses the cache of product variations of a list of variable products.
     * imploded_product_id => array( ...variation_product_ids)
     *
     * @since 2.6
     * @access private
     * @var array
     */
    private $_product_variations = array();

    /**
     * Property that houses the bundle child cart item keys this model redirected a container's
     * deal entries onto, for the entries db that drives cart line pricing ('all_matched').
     * cart_item_key => true
     *
     * Read by reprice_bundle_value_bearing_children_for_deals() to leave those lines alone: once
     * an entry reaches a child line, the free plugin prices it through its own seam, and pricing
     * it a second time here is at best redundant. See resolve_bundle_deal_entries().
     *
     * @since 4.1.1
     * @access private
     * @var array
     */
    private $_redirected_bundle_deal_keys = array();

    /*
    |--------------------------------------------------------------------------
    | Class Methods
    |--------------------------------------------------------------------------
     */

    /**
     * Class constructor.
     *
     * @since 2.6
     * @access public
     *
     * @param Abstract_Main_Plugin_Class $main_plugin      Main plugin object.
     * @param Plugin_Constants           $constants        Plugin constants object.
     * @param Helper_Functions           $helper_functions Helper functions object.
     */
    public function __construct( Abstract_Main_Plugin_Class $main_plugin, Plugin_Constants $constants, Helper_Functions $helper_functions ) {
        parent::__construct( $main_plugin, $constants, $helper_functions );
        $main_plugin->add_to_all_plugin_models( $this, $this->_model_name );
        $main_plugin->add_to_public_models( $this, $this->_model_name );
    }

    /*
    |--------------------------------------------------------------------------
    | Advanced BOGO Deals data processing
    |--------------------------------------------------------------------------
     */

    /**
     * Prepare Advanced BOGO trigger data.
     *
     * @since 2.6
     * @since 3.4 Change implementation of product categories to assume it only has one row with multiple categories and quantity data is shared.
     * @access public
     *
     * @param array              $triggers       Trigger data.
     * @param array              $raw_triggers   Raw trigger data.
     * @param string             $trigger_type   Trigger type.
     * @param Abstract_BOGO_Deal $bogo_deal BOGO Deal object.
     * @return array Prepared trigger data.
     */
    public function prepare_advanced_bogo_trigger_data( $triggers, $raw_triggers, $trigger_type, $bogo_deal ) {
        // If deal type is same products, the trigger data is already prepared in the Same_Products class.
        if ( 'same-products' === $bogo_deal->deal_type ) {
            return $triggers;
        }

        switch ( $trigger_type ) {

            case 'combination-products':
                $product_ids = array_column( $raw_triggers['products'], 'product_id' );
                $product_ids = array_unique( array_merge( $product_ids, $this->_get_variation_ids_for_variable_products( $product_ids ) ) );

                $triggers[] = \ACFWF()->Helper_Functions->format_bogo_trigger_deal_entry(
                    array(
                        'ids'      => $product_ids,
                        'quantity' => $raw_triggers['quantity'],
                    )
                );

                break;

            case 'product-categories':
                $category_ids = array_column( $raw_triggers['categories'], 'category_id' );
                $product_ids  = array_reduce(
                    $category_ids,
                    function ( $c, $id ) {
                    return array_merge( $c, $this->_get_products_under_category( $id ) );
                    },
                    array()
                );

                $triggers[] = \ACFWF()->Helper_Functions->format_bogo_trigger_deal_entry(
                    array(
                        'ids'      => array_unique( $product_ids ),
                        'quantity' => $raw_triggers['quantity'],
                    )
                );

                break;

            case 'product-brands':
                $brand_ids   = array_column( $raw_triggers['brands'], 'brand_id' );
                $product_ids = array_reduce(
                    $brand_ids,
                    function ( $c, $id ) {
                    return array_merge( $c, $this->_get_products_under_brand( $id ) );
                    },
                    array()
                );

                $triggers[] = \ACFWF()->Helper_Functions->format_bogo_trigger_deal_entry(
                    array(
                        'ids'      => array_unique( $product_ids ),
                        'quantity' => $raw_triggers['quantity'],
                    )
                );

                break;

            case 'any-products':
                $cart_item_ids = $this->get_cart_item_ids( true );
                $triggers[]    = \ACFWF()->Helper_Functions->format_bogo_trigger_deal_entry(
                    array(
                        'ids'      => $cart_item_ids,
                        'quantity' => $raw_triggers['quantity'],
                    )
                );

                break;
        }

        return $triggers;
    }

    /**
     * Prepare Advanced BOGO deal data.
     *
     * @since 2.6
     * @since 3.4 Change implementation of product categories to assume it only has one row with multiple categories and the quantity and discounts data are shared.
     * @access public
     *
     * @param array  $deals     Deal data.
     * @param array  $raw_deals  Raw deal data.
     * @param string $deal_type Deal type.
     * @return array Prepared Deal data.
     */
    public function prepare_advanced_bogo_deal_data( $deals, $raw_deals, $deal_type ) {
        switch ( $deal_type ) {

            case 'combination-products':
                $product_ids = array_column( $raw_deals['products'], 'product_id' );
                $product_ids = array_unique( array_merge( $product_ids, $this->_get_variation_ids_for_variable_products( $product_ids ) ) );
                $deals[]     = \ACFWF()->Helper_Functions->format_bogo_trigger_deal_entry(
                    array(
                        'ids'      => $product_ids,
                        'quantity' => $raw_deals['quantity'],
                        'discount' => $raw_deals['discount_value'],
                        'type'     => $raw_deals['discount_type'],
                    ),
                    true
                );
                break;

            case 'product-categories':
                $category_ids = array_column( $raw_deals['categories'], 'category_id' );
                $product_ids  = array_reduce(
                    $category_ids,
                    function ( $c, $id ) {
                    return array_merge( $c, $this->_get_products_under_category( $id ) );
                    },
                    array()
                );

                $deals[] = \ACFWF()->Helper_Functions->format_bogo_trigger_deal_entry(
                    array(
                        'ids'      => array_unique( $product_ids ),
                        'quantity' => $raw_deals['quantity'],
                        'discount' => $raw_deals['discount_value'],
                        'type'     => $raw_deals['discount_type'],
                    ),
                    true
                );

                break;

            case 'product-brands':
                $brand_ids   = array_column( $raw_deals['brands'], 'brand_id' );
                $product_ids = array_reduce(
                    $brand_ids,
                    function ( $c, $id ) {
                    return array_merge( $c, $this->_get_products_under_brand( $id ) );
                    },
                    array()
                );

                $deals[] = \ACFWF()->Helper_Functions->format_bogo_trigger_deal_entry(
                    array(
                        'ids'      => array_unique( $product_ids ),
                        'quantity' => $raw_deals['quantity'],
                        'discount' => $raw_deals['discount_value'],
                        'type'     => $raw_deals['discount_type'],
                    ),
                    true
                );

                break;

            case 'any-products':
                $product_ids = array_values(
                    array_map(
                        function ( $i ) {
                            return isset( $i['variation_id'] ) && $i['variation_id'] ? $i['variation_id'] : $i['product_id'];
                        },
                        \WC()->cart->get_cart_contents()
                    )
                );

                $deals[] = \ACFWF()->Helper_Functions->format_bogo_trigger_deal_entry(
                    array(
                        'ids'      => $product_ids,
                        'quantity' => $raw_deals['quantity'],
                        'discount' => $raw_deals['discount_value'],
                        'type'     => $raw_deals['discount_type'],
                    ),
                    true
                );
                break;
        }

        return $deals;
    }

    /**
     * Check if the provided cart item matches the items set in the trigger/deal entry.
     *
     * @since 1.6
     * @access public
     *
     * @param int|boolean        $matched    Filter return value.
     * @param array              $cart_item Cart item data.
     * @param array              $entry     Trigger/deal entry.
     * @param boolean            $is_deal   Flag if entry is for deal or not.
     * @param string             $type      Trigger/deal type.
     * @param Abstract_BOGO_Deal $bogo_deal BOGO Deal object.
     * @return int|boolean The cart item compare value if matched, false otherwise.
     */
    public function advanced_bogo_is_cart_item_match_entries( $matched, $cart_item, $entry, $is_deal, $type, $bogo_deal ) {
        if ( 'same-products' === $type || 'same-products' === $bogo_deal->deal_type ) {
            return $matched;
        }

        switch ( $type ) {
            case 'specific-products':
                // Same rule as the combination-products arm below, for the type that is matched
                // in the free plugin rather than here. A plain product named in the entry means
                // the copies the customer chose for themselves, so a line that is in the cart
                // only because it arrived inside a bundle is invisible to it.
                //
                // The guard comes first, before anything looks at the item's ids, so a bundled
                // variation of a variable product is treated exactly like a bundled simple one.
                // Everything else keeps whatever the free plugin already worked out -- the
                // matched id, or false -- because the matching itself belongs over there and is
                // not repeated here.
                if ( WC_Product_Bundles::is_bundle_child( $cart_item ) ) {
                    return false;
                }

                return $matched;

            case 'combination-products':
                // A product sold inside a bundle is not what this entry asked for. Naming a plain
                // product here means the copies the customer chose on their own, so a line that is
                // only in the cart because it came inside a bundle is invisible to it -- whether
                // the entry is what the customer buys or what they get, because the rule belongs
                // to the thing being targeted, not to the direction. Naming the bundle itself is
                // unaffected: the bundle's own cart line carries the bundle's id, and one bundle
                // counts as one bundle.
                //
                // The line is skipped only while its bundle is still in the cart, so an orphaned
                // child keeps behaving like the ordinary cart line it has become. With Product
                // Bundles inactive the check is always false and matching is exactly as before.
                if ( WC_Product_Bundles::is_bundle_child( $cart_item ) ) {
                    return false;
                }

                $product_id   = apply_filters( 'acfw_filter_cart_item_product_id', $cart_item['product_id'] ); // filter for WPML support.
                $variation_id = apply_filters( 'acfw_filter_cart_item_product_id', $cart_item['variation_id'] ); // filter for WPML support.

                // Convert to integers to ensure type consistency.
                $product_id_int   = (int) $product_id;
                $variation_id_int = (int) $variation_id;
                $entry_ids_int    = array_map( 'intval', $entry['ids'] );

                $intersect = array_intersect( array( $product_id_int, $variation_id_int ), $entry_ids_int );
                return ! empty( $intersect ) ? current( $intersect ) : false;

            case 'product-categories':
            case 'product-brands':
                $product_id = apply_filters( 'acfw_filter_cart_item_product_id', $cart_item['product_id'] ); // filter for WPML support.

                // Convert to integers to ensure type consistency.
                $product_id_int = (int) $product_id;
                $entry_ids_int  = array_map( 'intval', $entry['ids'] );

                return in_array( $product_id_int, $entry_ids_int, true ) ? $product_id_int : false;

            case 'any-products':
                $item_id = isset( $cart_item['variation_id'] ) && $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];
                return apply_filters( 'acfw_filter_cart_item_product_id', $item_id ); // explicitly just return the cart item ID (true) as this will always be matched.
        }

        return $matched;
    }

    /*
    |--------------------------------------------------------------------------
    | Implementation related methods.
    |--------------------------------------------------------------------------
     */

    /**
     * Keep a bundle's contents out of the unqualified-deal clean up.
     *
     * When a deal stops qualifying, the free plugin offers to take the items it had granted back
     * out of the cart. A product that is in the cart inside a bundle cannot be taken out on its
     * own: Product Bundles only lets a bundle's contents change together with their container, so
     * it refuses a mandatory item outright and lets an optional one go while leaving the bundle
     * short of what the customer bought. Either way the line is not this clean up's to remove, so
     * it is left where it is.
     *
     * This matters most right after the matching rule changed. A deal that used to grant to a
     * bundled copy has that copy's cart key recorded in carts that are still open, and the first
     * recalculation after the upgrade reads it as quantity the deal has lost.
     *
     * @since 4.1.1
     * @access public
     *
     * @param bool            $can_remove Filter value.
     * @param string          $key        Cart item key.
     * @param array           $cart_item  Cart item data.
     * @param Advanced_Coupon $coupon     The coupon whose deal no longer qualifies.
     * @return bool False when the cart item is a bundle's content.
     */
    public function filter_bogo_can_remove_unqualified_deal_item( $can_remove, $key, $cart_item, $coupon ) {
        if ( WC_Product_Bundles::is_bundle_child( $cart_item ) ) {
            return false;
        }

        return $can_remove;
    }

    /**
     * Filter BOGO Deals is item valid utility function.
     *
     * @since 2.6
     * @access public
     *
     * @param bool  $is_valid Filter value.
     * @param array $item     Cart item.
     * @return bool Filtered value.
     */
    public function filter_bogo_is_item_valid( $is_valid, $item ) {
        // explicity return false if item is added via "Add Products" with discount.
        if ( isset( $item['acfw_add_product'] ) ) {
            return false;
        }

        return $is_valid;
    }

    /**
     * Narrow how much of a cart line may be counted towards a BOGO trigger.
     *
     * A deal must not be able to earn itself another one. The quantity a deal handed over is in
     * the cart only because the deal put it there, so counting it as something the customer
     * bought lets the reward satisfy the trigger that granted it: with the deal set to repeat the
     * cart grants another reward on every pass and only stops when PHP runs out of time, and
     * without repeat the reward simply keeps itself alive after the customer removes the item
     * that actually earned it (issue #1636).
     *
     * This is quantity shaped rather than a yes or no because a line can be part reward and part
     * bought -- auto add merges into a line the customer already had. Only the granted units are
     * taken off, so the customer's own copies still count. Deal matching is untouched: a reward
     * the customer is holding is still the thing the discount applies to.
     *
     * Three kinds of line carry a reward quantity:
     *
     *  - an auto added deal product, marked by auto_add_deal_products_to_cart();
     *  - a bundle container handed over the same way;
     *  - that bundle's content lines, marked by _mark_bundled_deal_children(). Their reward share
     *    is worked out from the container, since one container unit brings a fixed number of each
     *    content line with it.
     *
     * Only the coupon still applied to the cart is honoured -- a mark left behind by a coupon that
     * has since been removed means the customer is keeping the line, so it counts in full.
     *
     * Known limitation, and the reason this is a floor rather than an exact answer: a cart may
     * hold more than one BOGO coupon, and a deal entry records a quantity against a line without
     * saying WHICH units of it. When a second coupon's deal sits on units the customer bought
     * rather than on the reward, this can leave one unit too many countable. Narrowing it would
     * mean tracking deals per unit, which the entry format does not support.
     *
     * @since 4.1.1
     * @access public
     *
     * @param int                $trigger_qty Quantity available to the trigger.
     * @param array              $cart_item   Cart item data.
     * @param Abstract_BOGO_Deal $bogo_deal   BOGO Deal object being verified.
     * @return int Quantity of the cart item that may be counted towards a trigger.
     */
    public function filter_bogo_cart_item_trigger_quantity( $trigger_qty, $cart_item, $bogo_deal ) {
        $reward_qty = $this->_get_cart_item_reward_quantity( $cart_item );

        if ( 0 >= $reward_qty ) {
            return $trigger_qty;
        }

        $line_qty = isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 0;

        // The trigger may count at most what the line holds beyond the rewarded units. Measuring
        // against the LINE rather than subtracting from $trigger_qty keeps this stable when a
        // deal entry has already taken its own bite out of the spare quantity: both reductions
        // describe the same units, so subtracting twice would under-count the customer's copies.
        return min( (int) $trigger_qty, max( 0, $line_qty - $reward_qty ) );
    }

    /**
     * Get how many units of a cart line are there only because a BOGO deal handed them over.
     *
     * Returns 0 for a line the customer bought and for a mark whose coupon is no longer applied,
     * so a cart with no auto-added deal products is unaffected. Product Bundles does not gate any
     * of this: the first branch answers for a plain deal product just as it does for a container.
     *
     * @since 4.1.1
     * @access private
     *
     * @param array $cart_item Cart item data.
     * @return int Rewarded quantity on this line, never more than the line holds.
     */
    private function _get_cart_item_reward_quantity( $cart_item ) {
        $line_qty = isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 0;

        // Checked before the applied-coupon list is built: this runs once per cart line per
        // trigger per verification pass, and almost every line carries no mark at all.
        if ( 0 >= $line_qty || ( ! isset( $cart_item['acfw_bogo_reward'] ) && ! isset( $cart_item['acfw_bogo_deals'] ) ) ) {
            return 0;
        }

        $applied_coupons = array_map( 'wc_format_coupon_code', \WC()->cart->get_applied_coupons() );

        // A deal product this plugin added, bundle container included.
        if ( isset( $cart_item['acfw_bogo_reward']['coupon'], $cart_item['acfw_bogo_reward']['quantity'] )
            && in_array( wc_format_coupon_code( $cart_item['acfw_bogo_reward']['coupon'] ), $applied_coupons, true ) ) {
            return min( $line_qty, max( 0, (int) $cart_item['acfw_bogo_reward']['quantity'] ) );
        }

        // A content line of a bundle that was handed over. The mark records how many CONTAINER
        // units were the reward, so the share of this line is scaled by how many of each content
        // line one container brings.
        if ( ! isset( $cart_item['acfw_bogo_deals']['coupon'], $cart_item['acfw_bogo_deals']['quantity'], $cart_item['acfw_bogo_deals']['bundle'] )
            || ! in_array( wc_format_coupon_code( $cart_item['acfw_bogo_deals']['coupon'] ), $applied_coupons, true ) ) {
            return 0;
        }

        $mark      = $cart_item['acfw_bogo_deals'];
        $container = \WC()->cart->get_cart_item( $mark['bundle'] );

        if ( empty( $container ) || empty( $container['quantity'] ) ) {
            return 0;
        }

        // Read the rewarded container count off the CONTAINER, not off this line's own mark. A
        // repeating deal hands over one bundle per pass and re-marks the contents each time, so
        // the content mark only ever describes the latest pass, while the container's running
        // total covers them all. Getting this from the container is what stops a second reward
        // bundle leaving the first one's contents countable -- which would start the loop again,
        // one trigger unit later. The content mark is still what says WHICH container this line
        // belongs to, and it is the fallback for a cart stamped before the container was tracked.
        $rewarded_containers = isset( $container['acfw_bogo_reward']['coupon'], $container['acfw_bogo_reward']['quantity'] )
            && wc_format_coupon_code( $container['acfw_bogo_reward']['coupon'] ) === wc_format_coupon_code( $mark['coupon'] )
            ? (int) $container['acfw_bogo_reward']['quantity']
            : (int) $mark['quantity'];

        // One container unit brings a fixed number of each content line with it, so the content
        // line's rewarded share scales with it.
        $per_container = $line_qty / (int) $container['quantity'];

        return min( $line_qty, max( 0, (int) round( $rewarded_containers * $per_container ) ) );
    }

    /**
     * Check if BOGO Deals discounts should be applied to the coupon amount instead of
     * modifying the deal item prices.
     *
     * Guarded with method_exists so the premium plugin degrades gracefully to price
     * modification mode when running alongside an older free plugin version without the
     * discount application mode resolver (mirrors Add_Products::_is_coupon_amount_mode()).
     *
     * @since 4.1.1
     * @access private
     *
     * @return bool True when the "coupon amount" discount application mode is selected.
     */
    private function _is_coupon_amount_mode() {
        return method_exists( \ACFWF()->Helper_Functions, 'get_discount_application_mode' )
            && 'coupon' === \ACFWF()->Helper_Functions->get_discount_application_mode( 'bogo_deals' );
    }

    /**
     * Get the total value-bearing basis of a bundle, per one unit of its container, from a
     * container cart item.
     *
     * Each line is measured at its STABLE price (WC_Product_Bundles::get_stable_line_price()),
     * never at the live cart price. The callers below run inside
     * `woocommerce_before_calculate_totals`, after the free plugin has already repriced the
     * container and while this method's own caller is repricing one child at a time -- reading
     * the live price would hand every line a different, shrinking basis, so price mode would
     * stop agreeing with coupon mode for any deal whose amount is not a flat percentage.
     *
     * @since 4.1.1
     * @since 4.1.1 Measured at the stable price rather than the live cart price.
     * @access private
     *
     * @param array $value_bearing_lines Value-bearing cart items keyed by cart item key.
     * @param int   $container_qty       The container's own cart quantity.
     * @param array $container           The bundle container cart item.
     * @return float Total basis, per one container unit.
     */
    private function _get_bundle_value_bearing_basis( $value_bearing_lines, $container_qty, $container ) {
        $total_basis = 0.0;

        foreach ( $value_bearing_lines as $line ) {
            $line_qty     = max( 1, (int) $line['quantity'] );
            $total_basis += WC_Product_Bundles::get_stable_line_price( $line, $container ) * ( $line_qty / $container_qty );
        }

        return $total_basis;
    }

    /**
     * Get the share of a bundle's deal discount that belongs to its value-bearing CHILD lines,
     * per one unit of its container.
     *
     * The deal is matched against the whole bundle, so its discount is computed against the
     * whole bundle's basis. But the container is not this plugin's to discount: on a
     * bundle-priced or hybrid bundle the free plugin already gives the container its own
     * discount at priority 10/11, computed against the container's own price. Handing the
     * children the full whole-bundle discount on top of that applies the deal twice, which is
     * what happened to every fixed and non-zero-override deal on a hybrid bundle.
     *
     * So the children get the remainder: the whole-bundle discount minus whatever the container
     * already absorbs. The container's own amount is computed with the same deal entries and the
     * same helper the free plugin uses, so the two always agree.
     *
     * One asymmetry is deliberate. An override deal worth more than the container's price yields
     * a NEGATIVE amount here (`calculate_discount_by_type()` returns cost - value), and in price
     * mode that is real: the free plugin raises a $0 priced-individually container to the
     * override value, so the children have to absorb that rise as well for the bundle to land on
     * the override. In coupon mode nothing can raise a line -- a coupon only ever subtracts --
     * so the container's amount is floored at zero there. Without that floor the two modes would
     * disagree on exactly the cells this feature exists to keep in step.
     *
     * @since 4.1.1
     * @access private
     *
     * @param array $deals          Matched deal entries (Calculation::get_entries_by_cart_item()).
     * @param float $total_basis    Whole-bundle value-bearing basis, per one container unit.
     * @param array $container      The bundle container cart item.
     * @param bool  $allow_negative True in price mode, where the free plugin can raise the
     *                              container's price; false in coupon mode, where it cannot.
     * @return float The children's share of the discount, per one container unit.
     */
    private function _get_bundle_child_deal_discount( $deals, $total_basis, $container, $allow_negative ) {
        $total_discount     = $this->_get_bundle_deal_discount_total( $deals, $total_basis );
        $container_basis    = WC_Product_Bundles::get_stable_line_price( $container, $container );
        $container_discount = $this->_get_bundle_deal_discount_total( $deals, $container_basis );

        if ( ! $allow_negative ) {
            $container_discount = max( 0.0, $container_discount );
        }

        return $total_discount - $container_discount;
    }

    /**
     * Get the combined basis of a bundle's value-bearing CHILD lines, per one unit of its
     * container -- the whole-bundle basis with the container's own share taken out, so the
     * children's shares of _get_bundle_child_deal_discount() add up to it exactly.
     *
     * @since 4.1.1
     * @access private
     *
     * @param array $value_bearing_lines Value-bearing cart items keyed by cart item key.
     * @param int   $container_qty       The container's own cart quantity.
     * @param array $container           The bundle container cart item.
     * @return float Total child basis, per one container unit.
     */
    private function _get_bundle_child_basis( $value_bearing_lines, $container_qty, $container ) {
        $container_key = isset( $container['key'] ) ? $container['key'] : '';
        $child_lines   = array_diff_key( $value_bearing_lines, array( $container_key => true ) );

        return $this->_get_bundle_value_bearing_basis( $child_lines, $container_qty, $container );
    }

    /**
     * Get the total discount a bundle's matched BOGO deal entries contribute, per one unit of
     * its container, against a given total basis.
     *
     * @since 4.1.1
     * @access private
     *
     * @param array $deals       Matched deal entries (Calculation::get_entries_by_cart_item()).
     * @param float $total_basis Total value-bearing basis, per one container unit.
     * @return float Total discount, per one container unit.
     */
    private function _get_bundle_deal_discount_total( $deals, $total_basis ) {
        $total_discount = 0.0;

        foreach ( $deals as $deal ) {
            $deal_discount   = (float) \ACFWF()->Helper_Functions->calculate_discount_by_type( $deal['discount_type'], $deal['discount'], $total_basis );
            $total_discount += $deal_discount * (int) $deal['quantity'];
        }

        return $total_discount;
    }

    /**
     * Get each value-bearing CHILD line's share of a bundle's matched deal discount, per one unit
     * of that child line.
     *
     * This is the one place the bundle share is computed. Three callers need the same number and
     * used to derive it separately: the coupon-amount filter below, the price-modification
     * repricing pass, and the deal entries this model redirects onto the child lines for the
     * cart's discount breakdown. If any two of those disagreed, the cart would state a discount
     * the customer is not being charged -- so they share this helper rather than each repeating
     * the arithmetic (issue #1655).
     *
     * Every child's share is measured against the bundle's STABLE prices, so the shares add up to
     * the pool exactly and the result does not change when a line is repriced later in the
     * request. The container is never included: on a bundle-priced or hybrid bundle the free
     * plugin already gives it its own discount, which is why the children only ever receive the
     * remainder -- see _get_bundle_child_deal_discount().
     *
     * @since 4.1.1
     * @access private
     *
     * @param array $container      The bundle container cart item.
     * @param array $deals          Matched deal entries for that container.
     * @param bool  $allow_negative True in price mode, where the free plugin can raise the
     *                              container's price; false in coupon mode, where it cannot.
     * @return array Per-unit discount keyed by child cart item key. Empty when the bundle has no
     *               value-bearing child lines, or when the deal leaves them nothing.
     */
    private function _get_bundle_child_deal_shares( $container, $deals, $allow_negative ) {
        if ( ! is_array( $container ) || ! isset( $container['key'], $container['quantity'] ) || empty( $deals ) ) {
            return array();
        }

        $value_bearing_lines = WC_Product_Bundles::get_value_bearing_lines( $container );

        if ( empty( $value_bearing_lines ) ) {
            return array();
        }

        $container_qty = max( 1, (int) $container['quantity'] );
        $total_basis   = $this->_get_bundle_value_bearing_basis( $value_bearing_lines, $container_qty, $container );
        $child_basis   = $this->_get_bundle_child_basis( $value_bearing_lines, $container_qty, $container );

        if ( 0.0 >= $total_basis || 0.0 >= $child_basis ) {
            return array();
        }

        $child_discount_pool = $this->_get_bundle_child_deal_discount( $deals, $total_basis, $container, $allow_negative );

        if ( 0.0 >= $child_discount_pool ) {
            return array();
        }

        $shares = array();

        foreach ( $value_bearing_lines as $line_key => $line ) {

            // the container is the incumbent code's job -- this plugin only ever touches the
            // value-bearing CHILD lines.
            if ( $line_key === $container['key'] ) {
                continue;
            }

            $child_unit_price    = WC_Product_Bundles::get_stable_line_price( $line, $container );
            $shares[ $line_key ] = max( 0.0, ( $child_unit_price / $child_basis ) * ( $child_discount_pool / $container_qty ) );
        }

        return $shares;
    }

    /**
     * Deliver a bundle's matched BOGO deal discount to its value-bearing child lines, in
     * "coupon" discount application mode.
     *
     * Registered at priority 11 on `woocommerce_coupon_get_discount_amount` -- the free
     * plugin's own callback is priority 10 and returns $discount untouched for these lines
     * (its price basis is the container's own get_price(), which is 0 for a priced
     * -individually container so the computed discount is always 0); nothing else occupies
     * priority 11-89, and Percent_Discount_Cap at 90 is type-gated and never sees an
     * acfw_bogo coupon.
     *
     * Only reached for a value-bearing bundled CHILD (see WC_Product_Bundles::is_priced_individually())
     * whose container has matched deal entries for this coupon -- the container itself
     * (bundle-priced or hybrid) already receives its own discount through the free plugin's
     * filter at priority 10, keyed by its own cart item. This is the design invariant: ACFWP
     * only ever touches value-bearing CHILD lines, the container stays the incumbent code's job.
     *
     * Because the container is already discounted elsewhere, the children are given only the
     * REMAINDER of the deal -- see _get_bundle_child_deal_discount(). Handing them the whole
     * bundle's discount double-applied the deal on a hybrid bundle for every amount except a
     * percentage and an override of 0, where the two happen to coincide.
     *
     * WooCommerce calls this filter with $single = true always for the acfw_bogo discount type
     * and multiplies the result by the item's own quantity, so this always returns a PER UNIT
     * discount for $cart_item's own quantity.
     *
     * @since 4.1.1
     * @access public
     *
     * @param float      $discount           Discount amount.
     * @param float      $discounting_amount Amount the coupon is being applied to.
     * @param array|null $cart_item          Cart item data.
     * @param bool       $single             True if discounting a single qty.
     * @param \WC_Coupon $coupon             Coupon object.
     * @return float Filtered discount amount.
     */
    public function distribute_bundle_deal_discount_to_value_bearing_children( $discount, $discounting_amount, $cart_item, $single, $coupon ) {
        if (
            ! $this->_is_coupon_amount_mode()
            || ! $coupon instanceof \WC_Coupon
            || 'acfw_bogo' !== $coupon->get_discount_type()
            || ! is_array( $cart_item )
            || ! isset( $cart_item['key'], $cart_item['data'], $cart_item['quantity'] )
            || ! $cart_item['data'] instanceof \WC_Product
        ) {
            return $discount;
        }

        if ( ! WC_Product_Bundles::is_priced_individually( $cart_item ) ) {
            return $discount;
        }

        $container = WC_Product_Bundles::get_bundle_parent( $cart_item );

        if ( ! is_array( $container ) || ! isset( $container['key'] ) ) {
            return $discount;
        }

        $coupon_code = $coupon->get_code();
        $deals       = array_filter(
            Calculation::get_instance()->get_entries_by_cart_item( $container['key'], 'deal' ),
            function ( $entry ) use ( $coupon_code ) {
                return $entry['coupon'] === $coupon_code;
            }
        );

        if ( empty( $deals ) ) {
            return $discount;
        }

        // coupon mode passes $allow_negative = false: a coupon only ever subtracts, so the
        // container's own amount is floored at zero. The breakdown row this model reports through
        // `acfw_bogo_resolve_deal_entries` is computed from this same call, so the two figures
        // start from one share rather than from two separate calculations. What the free plugin
        // then reports can still differ on a store where its own price basis and the live
        // get_price() disagree -- "always use regular price" with a child on sale, or an active
        // wholesale role -- which is its pre-existing reporting formula and applies to non-bundle
        // deals in exactly the same way.
        $shares = $this->_get_bundle_child_deal_shares( $container, $deals, false );

        // isset(), not empty(): a value-bearing child whose share works out to exactly 0.00 still
        // has its discount overridden to zero, which is what this filter did before the share
        // maths moved into the helper. Only a line the helper has nothing to say about -- not a
        // value-bearing child, or a bundle whose deal leaves the children nothing -- passes the
        // incoming $discount through untouched.
        if ( ! isset( $shares[ $cart_item['key'] ] ) ) {
            return $discount;
        }

        $per_unit_discount = $shares[ $cart_item['key'] ];

        return $single ? $per_unit_discount : $per_unit_discount * max( 1, (int) $cart_item['quantity'] );
    }

    /**
     * Set the price of a bundle's value-bearing child lines from the deal entries matched
     * against their container, in "price" discount application mode.
     *
     * Registered on `woocommerce_before_calculate_totals` at a priority AFTER the free
     * plugin's own BOGO implementation (`implement_bogo_deals()`, `acfw_bogo_implementation_priority`,
     * default 11) so the matched deal entries are already resolved. The free plugin's own
     * `acfw_bogo_get_item_new_price` seam never fires for a priced-individually container --
     * its basis is the container's own get_price(), which is 0, so the computed discount is 0,
     * so the "if ( (bool) $total_discount )" guard in _set_matching_cart_item_deals_prices()
     * never opens -- this sets the value-bearing CHILD lines directly instead. Same design
     * invariant as the coupon-amount path above: the container stays the incumbent code's job,
     * and the children are given only the remainder of the deal.
     *
     * Everything is measured at the bundle's stable prices, so the pass is idempotent: running
     * it twice in a request recomputes the same prices rather than discounting a discounted one.
     *
     * @since 4.1.1
     * @access public
     */
    public function reprice_bundle_value_bearing_children_for_deals() {
        if ( $this->_is_coupon_amount_mode() || ! \WC()->cart instanceof \WC_Cart ) {
            return;
        }

        $calculation = Calculation::get_instance();
        $bundles     = array();

        // Collect the value-bearing children per container FIRST. The basis and every child's
        // share have to be computed once per bundle, before a single set_price() call -- the
        // previous shape recomputed them inside the repricing loop, so each child was measured
        // against a basis the children before it had already shrunk.
        foreach ( \WC()->cart->get_cart_contents() as $cart_item_key => $cart_item ) {

            if ( ! WC_Product_Bundles::is_priced_individually( $cart_item ) ) {
                continue;
            }

            $container = WC_Product_Bundles::get_bundle_parent( $cart_item );

            if ( ! is_array( $container ) || ! isset( $container['key'] ) ) {
                continue;
            }

            $bundles[ $container['key'] ]['container']                  = $container;
            $bundles[ $container['key'] ]['children'][ $cart_item_key ] = $cart_item;
        }

        foreach ( $bundles as $container_key => $bundle ) {

            $container = $bundle['container'];
            $deals     = $calculation->get_entries_by_cart_item( $container_key, 'deal' );

            if ( empty( $deals ) ) {
                continue;
            }

            // price mode passes $allow_negative = true: the free plugin really can raise the
            // container's price on an override deal, and the children absorb that rise too.
            $shares = $this->_get_bundle_child_deal_shares( $container, $deals, true );

            if ( empty( $shares ) ) {
                continue;
            }

            foreach ( $bundle['children'] as $child_key => $child ) {

                if ( ! isset( $shares[ $child_key ] ) ) {
                    continue;
                }

                // A child this model redirected the container's deal entries onto is already
                // priced by the free plugin, which sets the line price AND stamps its locked-price
                // meta -- and that meta wins every later read, because the free plugin restores it
                // on `woocommerce_product_get_price` at priority 100 while Product Bundles
                // re-applies the bundled item's own discount at 98. Repricing it here as well
                // would write a figure nothing reads back (issue #1655). Children that were NOT
                // redirected -- every child when the installed free plugin predates the
                // `acfw_bogo_resolve_deal_entries` seam, so nothing redirects at all -- still get
                // their price from this pass, exactly as before.
                if ( isset( $this->_redirected_bundle_deal_keys[ $child_key ] ) ) {
                    continue;
                }

                // always priced down from the STABLE price, never from the line's current one,
                // so a repeat `woocommerce_before_calculate_totals` pass recomputes the same
                // price instead of discounting an already-discounted one -- and a deal that
                // changes later in the request still lands on the right figure.
                $child_unit_price = WC_Product_Bundles::get_stable_line_price( $child, $container );
                $new_price        = max( 0.0, $child_unit_price - $shares[ $child_key ] );

                $new_price = apply_filters( 'acfwp_bogo_get_bundle_child_new_price', $new_price, $child );

                // what set_price() writes is not what the line reads back: Product Bundles
                // re-applies the child's own item discount to it on every get_price(). Price the
                // write so the READ lands on $new_price (no-op for a child with no item discount).
                $child['data']->set_price( WC_Product_Bundles::get_reprice_value( $child, $container, $new_price ) );
            }
        }
    }

    /**
     * Express a child line's share of a bundle deal as the PERCENTAGE of that line's own price
     * which the free plugin has to take off to arrive at the share.
     *
     * A redirected entry states its discount as a type plus a value, and the free plugin turns
     * that back into money with `calculate_discount_by_type()`. Of the types available, only
     * `percent` round-trips the share faithfully:
     *
     * - `fixed` is run through the `acfw_filter_amount` multi-currency conversion, because that
     *   helper assumes a fixed amount is an author-configured figure in the store's base
     *   currency. This share is not: it is derived from the bundle's own prices. On a
     *   multi-currency store the breakdown row would be converted a second time while the coupon
     *   amount this model hands WooCommerce is not, and the cart would state a discount the
     *   customer is not being charged.
     * - `fixed` is then clamped by `min( $discount, $cost )` against the free plugin's own price
     *   basis for the line, which is read live and need not equal the stable basis the share was
     *   split from -- silently under-stating the row rather than failing.
     * - `percent` is applied to whatever basis the free plugin itself resolved for the line, so
     *   the row equals the charge by construction, and it scales with that basis when the store
     *   displays prices excluding tax on a tax-inclusive catalogue.
     *
     * The basis is read exactly as the free plugin reads it, so the percentage is calibrated
     * against the same number it will later be applied to.
     *
     * What the percentage has to express is therefore the DROP from that basis down to the price
     * the line is meant to end up at -- NOT the share itself. The two are the same number only
     * while the basis happens to equal the stable price the share was split from, and they part
     * company whenever the free plugin's own price resolution disagrees with the catalogue: with
     * "always use regular price" on and a child on sale or carrying a bundled-item discount, and
     * for a wholesale role. Taking `share / basis` there leaves the free plugin charging
     * `basis - share` where #1626 charges `stable - share`, so price-modification mode overcharges
     * by the gap between the two prices while the breakdown row still claims the full share; and
     * the coupon-mode row, which the free plugin re-derives as
     * `get_price() - ( basis - amount )`, collapses to zero and is dropped altogether.
     *
     * @since 4.1.1
     * @access private
     *
     * @param array $child     Bundled child cart item the share belongs to.
     * @param array $container The bundle container cart item the child belongs to.
     * @param float $share     The child's per-unit discount.
     * @return float The percentage of the line's own price that lands it on `stable - share`, or
     *               0.0 when the line has no price to take a percentage of, or when its basis is
     *               already at or below that target and there is nothing to take off here.
     */
    private function _get_bundle_child_deal_percent( $child, $container, $share ) {
        if ( ! isset( $child['data'] ) || ! $child['data'] instanceof \WC_Product ) {
            return 0.0;
        }

        $basis = (float) \ACFWF()->Helper_Functions->get_price( $child['data'], array( 'cart_item' => $child ) );

        if ( 0.0 >= $basis ) {
            return 0.0;
        }

        // the price #1626 charges for this line, and so the price this entry has to land on.
        $target = max( 0.0, WC_Product_Bundles::get_stable_line_price( $child, $container ) - $share );

        // A target the basis is already at or below cannot be reached by taking something off,
        // and clamping to 0.0 here is what tells the caller to leave the entry alone -- the
        // repricing pass then prices the line, exactly as it does on a free plugin with no seam.
        // A target of zero or less takes the whole line and no more.
        return min( 100.0, max( 0.0, ( ( $basis - $target ) / $basis ) * 100 ) );
    }

    /**
     * Keep `acfwp_bogo_get_bundle_child_new_price` firing for a bundle child whose price the free
     * plugin now sets.
     *
     * Once a child's deal entry is redirected, the repricing pass stands down for that line, and
     * the filter it used to apply would simply stop running -- silently dropping a published
     * extension point for anyone already hooked to it. The free plugin offers its own seam at the
     * same moment (`acfw_bogo_get_item_new_price`, applied just before it writes the price), so
     * the premium filter is re-applied from there, with the same meaning it always had: the price
     * the bundled child line is about to be set to.
     *
     * Only redirected children are affected; every other line passes through untouched.
     *
     * @since 4.1.1
     * @access public
     *
     * @param float $new_price The price the free plugin is about to set on the line.
     * @param array $cart_item The cart item being priced.
     * @return float Filtered price.
     */
    public function apply_bundle_child_new_price_filter( $new_price, $cart_item ) {
        if ( ! is_array( $cart_item ) || ! isset( $cart_item['key'] ) || ! isset( $this->_redirected_bundle_deal_keys[ $cart_item['key'] ] ) ) {
            return $new_price;
        }

        return apply_filters( 'acfwp_bogo_get_bundle_child_new_price', $new_price, $cart_item );
    }

    /**
     * Redirect a bundle container's matched deal entries onto the cart lines that actually carry
     * the bundle's value, so a priced-individually bundle gets its discount breakdown row and its
     * order BOGO meta.
     *
     * A deal matched against a priced-individually container is matched against a line with no
     * price of its own. The free plugin resolves it to a zero discount, records nothing in its
     * price display, and so renders no breakdown row under the coupon and saves an empty
     * `acfw_order_bogo_discounts` on the order -- even though #1626 already makes the money
     * correct. `acfw_bogo_resolve_deal_entries` is the free plugin's seam for exactly that case
     * (issue #1655): redirect the entries once, and the line price, the breakdown row and the
     * order meta all follow from that single mapping.
     *
     * The container's own entry is kept. On a bundle-priced or hybrid bundle the free plugin
     * discounts the container from that entry, and the children receive only the REMAINDER -- so
     * removing it would drop the container's share, and keeping it does not double-count.
     * A pure priced-individually container resolves to a zero discount from it, as it does today,
     * and is skipped by the free plugin before it records anything.
     *
     * Each composed entry states its own line's share over the child's whole cart quantity, so
     * the free plugin's blended price works out to exactly (stable line price - share) -- the
     * price #1626 charges for that line -- and the breakdown row's total covers the whole line.
     * The share is expressed as a percentage of that line's own price rather than as a fixed
     * amount -- see _get_bundle_child_deal_percent() for why `fixed` would not survive the round
     * trip, and for why the percentage states the drop down to that price rather than the share
     * itself. The share comes from the same helper the coupon-amount filter uses, so in "coupon"
     * application mode the amount reported here and the amount handed to WooCommerce are the same
     * figure, never two separately rounded ones.
     *
     * @since 4.1.1
     * @access public
     *
     * @param array  $deals Deal entries, each carrying the cart item key it was matched against.
     * @param string $db    Entries db the entries were read from.
     * @return array Deal entries with each bundle container's entries redirected onto its
     *               value-bearing child lines.
     */
    public function resolve_bundle_deal_entries( $deals, $db ) {
        // Reset BEFORE any early return. The record has to describe THIS pass: a pass that bails
        // redirected nothing, and leaving the previous pass's keys in place would stand the
        // repricing pass down for lines nothing is pricing any more.
        if ( 'all_matched' === $db ) {
            $this->_redirected_bundle_deal_keys = array();
        }

        if ( ! is_array( $deals ) || empty( $deals ) || ! \WC()->cart instanceof \WC_Cart ) {
            return $deals;
        }

        $cart_contents = \WC()->cart->get_cart_contents();
        $grouped       = array();
        $claimed_qty   = array();

        // Group a container's entries by coupon FIRST. A share is computed from the whole set of
        // entries one coupon matched against one container -- never entry by entry, which would
        // measure each against a basis the others have a claim on.
        foreach ( $deals as $entry ) {

            if ( ! is_array( $entry ) || ! isset( $entry['key'], $entry['coupon'] ) || ! isset( $cart_contents[ $entry['key'] ] ) ) {
                continue;
            }

            $container = $cart_contents[ $entry['key'] ];

            // only a bundle CONTAINER redirects: its own line holds the bundled items. Anything
            // else -- an ordinary product, or a bundled child a deal matched directly -- is left
            // exactly as it came in.
            if ( empty( $container['bundled_items'] ) || ! isset( $container['data'] ) || ! $container['data'] instanceof \WC_Product_Bundle ) {
                continue;
            }

            $grouped[ $entry['key'] ][ $entry['coupon'] ][] = $entry;
        }

        // Quantity already spoken for on each cart line by the entries the calculation itself
        // produced. Those are budgeted against the line when they are matched; a composed entry
        // is not, so it has to respect the same budget -- see the allocation below.
        foreach ( $deals as $entry ) {
            if ( is_array( $entry ) && isset( $entry['key'], $entry['quantity'] ) ) {
                $claimed_qty[ $entry['key'] ] = ( isset( $claimed_qty[ $entry['key'] ] ) ? $claimed_qty[ $entry['key'] ] : 0 ) + (int) $entry['quantity'];
            }
        }

        if ( empty( $grouped ) ) {
            return $deals;
        }

        // coupon mode floors the container's own amount at zero, price mode does not -- the same
        // asymmetry the two existing passes use, so this reports what each of them charges.
        $allow_negative = ! $this->_is_coupon_amount_mode();
        $resolved       = $deals;
        $redirected     = array();

        foreach ( $grouped as $container_key => $entries_by_coupon ) {

            $container = $cart_contents[ $container_key ];

            foreach ( $entries_by_coupon as $entries ) {

                $shares = $this->_get_bundle_child_deal_shares( $container, $entries, $allow_negative );

                foreach ( $shares as $child_key => $share ) {

                    // a child worth nothing receives nothing: composing an entry for it would add
                    // a 0.00 breakdown row the customer gains no information from.
                    if ( 0.0 >= $share || ! isset( $cart_contents[ $child_key ] ) ) {
                        continue;
                    }

                    // Claim only the quantity the line still has free. The free plugin sums the
                    // quantity of EVERY entry on a cart line, whatever coupon it came from, and
                    // works out the line's blended price from `line qty - total deal qty`. Let
                    // that go negative -- two coupons rewarding the same bundle, or a deal naming
                    // both a bundle and one of its own children -- and the formula subtracts a
                    // full undiscounted unit that was never there, landing the line on a NEGATIVE
                    // price. The calculation's own entries never do this because matching budgets
                    // them against the line; a composed entry has to budget itself.
                    $line_qty  = max( 1, (int) $cart_contents[ $child_key ]['quantity'] );
                    $available = $line_qty - ( isset( $claimed_qty[ $child_key ] ) ? $claimed_qty[ $child_key ] : 0 );

                    if ( 1 > $available ) {
                        continue;
                    }

                    $percent = $this->_get_bundle_child_deal_percent( $cart_contents[ $child_key ], $container, $share );

                    // The share is stated per unit of the WHOLE child line, but an entry can only
                    // claim the units the line still has free, and the free plugin multiplies an
                    // entry's per-unit discount by that entry's own quantity. A partial claim
                    // would therefore deliver only `share x available` where the coupon-amount
                    // filter charges `share x line qty`, and the repricing pass stands down for
                    // this line, so nothing gives the rest back. Scaling the percentage by the
                    // same fraction restores all three: the line's total discount, its blended
                    // price and its breakdown row again cover the whole line.
                    if ( $available < $line_qty ) {
                        $percent = min( 100.0, $percent * ( $line_qty / $available ) );
                    }

                    if ( 0.0 >= $percent ) {
                        continue;
                    }

                    // composed FROM the container's entry, not from scratch, so the fields this
                    // model does not set -- entry_id, type, name -- stay whatever the calculation
                    // put there, and the free plugin's validity filter keeps the entry.
                    $child_entry                  = $entries[0];
                    $child_entry['key']           = $child_key;
                    $child_entry['quantity']      = $available;
                    $child_entry['discount']      = $percent;
                    $child_entry['discount_type'] = 'percent';

                    $claimed_qty[ $child_key ] = ( isset( $claimed_qty[ $child_key ] ) ? $claimed_qty[ $child_key ] : 0 ) + $available;

                    $resolved[]               = $child_entry;
                    $redirected[ $child_key ] = true;
                }
            }
        }

        // Only the db that drives cart line pricing decides whether the repricing pass stands
        // down. The 'matched' db is read for presentation after the prices are already set, so
        // letting it overwrite this record would narrow it to one coupon's entries.
        if ( 'all_matched' === $db ) {
            $this->_redirected_bundle_deal_keys = $redirected;
        }

        return $resolved;
    }

    /**
     * Auto add deal products to cart when deal type is set to 'specific-products'.
     *
     * @since 2.6
     * @access public
     *
     * @param Abstract_BOGO_Deal $bogo_deal BOGO Deal object.
     */
    public function auto_add_deal_products_to_cart( Abstract_BOGO_Deal $bogo_deal ) {
        // skip if deals already verified or if triggers are not verified.
        if ( 0 >= $bogo_deal->get_allowed_deal_quantity() || 0 < $bogo_deal->get_needed_trigger_quantity() ) {
            return;
        }

        $coupon = $bogo_deal->get_coupon();
        $coupon = $coupon instanceof Advanced_Coupon ? $coupon : new Advanced_Coupon( $coupon ); // use ACFWP version of Advanced_Coupon.

        // Don't proceed when setting is not enabled or when deal type is not specific products.
        if ( ! $coupon->get_advanced_prop( 'bogo_auto_add_products' ) || 'specific-products' !== $bogo_deal->deal_type ) {
            return;
        }

        $calculation   = Calculation::get_instance(); // get the calculation object instance from ACFWF.
        $cart_contents = \ACFWF()->Helper_Functions->sort_cart_items_by_price( \WC()->cart->get_cart(), 'asc' );

        // remove main implementation hook to prevent infinite loop.
        remove_action( 'woocommerce_before_calculate_totals', array( \ACFWF()->BOGO_Frontend, 'implement_bogo_deals' ), apply_filters( 'acfw_bogo_implementation_priority', 11 ) );

        foreach ( $bogo_deal->deals as $deal ) {

            // get cart item that matches the specific product deal.
            $cart_item = current(
                array_filter(
                    $cart_contents,
                    function ( $i ) use ( $deal, $calculation ) {
                        // This routine matches cart items itself instead of going through
                        // is_cart_item_match_entries(), so it needs the same bundled-child rule
                        // spelled out again. Without it the deal would stop counting a bundled
                        // copy while this still found one, so the quantity still to hand over
                        // would come out as nothing and the customer would receive no reward at
                        // all -- worse than the bundled copy simply being discounted.
                        if ( WC_Product_Bundles::is_bundle_child( $i ) ) {
                            return false;
                        }

                        $intersect = array_intersect( array( $i['product_id'], $i['variation_id'] ), $deal['ids'] );
                        return $calculation->is_item_valid( $i ) && ! empty( $intersect );
                    }
                )
            );

            // calculate missing quantity of deal item that needs to be added to the cart.
            $allowed_qty = $bogo_deal->get_allowed_deal_quantity( $deal['entry_id'] );
            $qty_to_add  = $allowed_qty > 0 ? max( 0, $allowed_qty - $calculation->calculate_cart_item_spare_quantity( $cart_item ) ) : 0;

            // Add product quantity to cart if there are no spare quantity for the deal item.
            if ( $qty_to_add > 0 ) {

                // get product and variation id values.
                if ( ! empty( $cart_item ) ) {
                    $product_id   = $cart_item['product_id'];
                    $variation_id = $cart_item['variation_id'];
                } elseif ( 'product_variation' === get_post_type( current( $deal['ids'] ) ) ) {
                    $variation_id = current( $deal['ids'] );
                    $product_id   = wp_get_post_parent_id( $variation_id );
                } else {
                    $product_id   = current( $deal['ids'] );
                    $variation_id = 0;
                }

                // add deal product to cart.
                //
                // A bundle goes in through Product Bundles' own entry point so the configuration
                // is built and validated the way the shop front would build it, rather than from
                // whatever happens to be posted on the request that triggered the recalculation.
                // A bundle whose contents cannot be supplied is then refused outright instead of
                // being handed over in a state the customer could not have bought. Everything
                // else keeps the plain add it has always used.
                if ( WC_Product_Bundles::is_bundle_product( $product_id ) ) {

                    $cart_key = WC_Product_Bundles::add_bundle_to_cart( $product_id, $qty_to_add );

                    // Nothing was added, so there is no line to record the deal against. Move on
                    // to the next deal rather than book quantity against a cart item that does
                    // not exist.
                    if ( ! $cart_key ) {
                        continue;
                    }
                } else {
                    $variation_data = apply_filters( 'acfw_bogo_auto_add_product_variation_data', array(), $variation_id );
                    $cart_key       = \WC()->cart->add_to_cart( $product_id, $qty_to_add, $variation_id, $variation_data );

                    // Same reasoning as the bundle branch above: an item that could not be added
                    // -- out of stock, no longer purchasable, refused by a validation filter --
                    // leaves no line to record the deal against, so move on rather than book
                    // quantity against a cart item that does not exist. This branch now runs in
                    // carts it never used to, because a copy that is only in the cart inside a
                    // bundle no longer satisfies the deal.
                    if ( ! $cart_key ) {
                        continue;
                    }
                }

                $cart_item = \WC()->cart->get_cart_item( $cart_key );

                // Mark the bundle's contents as part of this reward so the rest of the cart reads
                // the bundle as one prize instead of a parent plus a set of unrelated lines. The
                // mark is deliberately kept on the cart lines rather than registered as deal
                // quantities: registering them would let the unqualified-deal clean up resize the
                // contents one by one, which Product Bundles does not allow, and would pull the
                // contents into discount handling that belongs to a later issue.
                $this->_mark_bundled_deal_children( $cart_key, $coupon->get_code(), $deal['entry_id'], $qty_to_add );

                // Record what this deal just handed over on the line itself, so the trigger side
                // can tell the reward apart from anything the customer bought. The add merges
                // into an existing line when the configuration matches, so the quantity is added
                // to whatever a previous pass already recorded rather than replacing it.
                $this->_mark_deal_reward_quantity( $cart_key, $coupon->get_code(), $deal['entry_id'], $qty_to_add );

                // set allowed deal quantity to 0 cause we already added the missing quantity.
                $bogo_deal->set_allowed_deal_quantity( $deal['entry_id'], 0 );

                // add the added quantity to the calculation temporary entries.
                $calculation->update_entry(
                    array(
                        'key'           => $cart_item['key'],
                        'coupon'        => $coupon->get_code(),
                        'entry_id'      => $deal['entry_id'],
                        'type'          => 'deal',
                        'quantity'      => $qty_to_add,
                        'discount'      => $deal['discount'],
                        'discount_type' => $deal['type'],
                    ),
                    'temp'
                );
            }
        }

        // re-add implementation hook.
        add_action( 'woocommerce_before_calculate_totals', array( \ACFWF()->BOGO_Frontend, 'implement_bogo_deals' ), apply_filters( 'acfw_bogo_implementation_priority', 11 ) );
    }

    /**
     * Take the removed units back off a line's recorded reward quantity.
     *
     * When a deal stops qualifying and the coupon is set to remove what it granted, the free
     * plugin shrinks the line rather than deleting the record of what was granted. Left alone the
     * recorded quantity would still describe the line as it was before the removal, and because
     * it is read as "how much of this line is not the customer's", the units the customer PAID
     * for would stop counting towards any trigger -- on a product that is both a trigger and a
     * deal, the coupon could then never qualify again, and the next sweep would take the rest of
     * the line as well. The record lives in the cart session, so it would stay wrong for as long
     * as the cart does.
     *
     * The cart item passed in is the line as it stood BEFORE the removal, so the difference
     * against what is left is exactly what went.
     *
     * @since 4.1.1
     * @access public
     *
     * @param string          $key       Cart item key the deal item was removed from.
     * @param array           $cart_item Cart item data as it was before the removal.
     * @param Advanced_Coupon $coupon    The coupon whose deal no longer qualifies.
     */
    public function reduce_deal_reward_quantity_on_removal( $key, $cart_item, $coupon ) {
        if ( ! isset( \WC()->cart->cart_contents[ $key ]['acfw_bogo_reward']['quantity'] ) ) {
            return;
        }

        $previous_qty = isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 0;
        $current_qty  = (int) \WC()->cart->cart_contents[ $key ]['quantity'];
        $removed_qty  = max( 0, $previous_qty - $current_qty );

        if ( 0 >= $removed_qty ) {
            return;
        }

        $remaining = max( 0, (int) \WC()->cart->cart_contents[ $key ]['acfw_bogo_reward']['quantity'] - $removed_qty );

        if ( 0 >= $remaining ) {
            unset( \WC()->cart->cart_contents[ $key ]['acfw_bogo_reward'] );
            return;
        }

        \WC()->cart->cart_contents[ $key ]['acfw_bogo_reward']['quantity'] = $remaining;
    }

    /**
     * Record how many units of a cart line a deal handed over.
     *
     * Written onto the line the way Add Products marks its own, rather than registered as a deal
     * quantity, because it answers a different question: not "what is this deal discounting" --
     * the deal entries already say that -- but "how much of this line is in the cart only because
     * the deal put it there". The trigger side reads it so a reward cannot earn itself another
     * one (issue #1636).
     *
     * Quantities accumulate. Auto add merges into a line whose configuration already matches, so
     * a repeating deal can hand over more units of a line it has already added to, and a line the
     * customer had bought before the deal arrived keeps its own units uncounted here.
     *
     * @since 4.1.1
     * @access private
     *
     * @param string $cart_key    Cart item key the deal product was added to.
     * @param string $coupon_code Coupon code that granted the deal.
     * @param string $entry_id    Deal entry ID the product was handed over for.
     * @param int    $quantity    Number of units handed over on this pass.
     */
    private function _mark_deal_reward_quantity( $cart_key, $coupon_code, $entry_id, $quantity ) {
        if ( ! isset( \WC()->cart->cart_contents[ $cart_key ] ) ) {
            return;
        }

        $existing = isset( \WC()->cart->cart_contents[ $cart_key ]['acfw_bogo_reward'] )
            ? \WC()->cart->cart_contents[ $cart_key ]['acfw_bogo_reward']
            : array();

        $carried = isset( $existing['coupon'], $existing['quantity'] ) && $existing['coupon'] === $coupon_code
            ? (int) $existing['quantity']
            : 0;

        \WC()->cart->cart_contents[ $cart_key ]['acfw_bogo_reward'] = array(
            'coupon'   => $coupon_code,
            'entry_id' => $entry_id,
            'quantity' => $carried + (int) $quantity,
        );
    }

    /**
     * Mark the contents of an auto added bundle as part of the deal that handed it over.
     *
     * A bundle given away as a deal arrives as a container line plus one line per bundled product.
     * Without this the contents look like ordinary products the customer put in the cart
     * themselves, so anything reading the cart sees an orphaned parent and a handful of unrelated
     * lines instead of one reward.
     *
     * The mark is written onto the cart lines, the same way products added through Add Products
     * are marked, rather than being registered as deal quantities against those lines. That is a
     * deliberate choice: registering them would hand the unqualified deal clean up a set of child
     * cart keys to shrink one by one, and Product Bundles only lets a bundle's contents change
     * with their container, so the cart could be left holding a half dismantled bundle. It would
     * also draw the contents into per line discount handling, which is a separate issue's job.
     *
     * Quietly does nothing when the item is not a bundle container, which covers every ordinary
     * deal product and the case where Product Bundles is not active at all.
     *
     * The rewarded quantity is recorded alongside the coupon because the container line is not
     * necessarily all reward. Product Bundles stamps a bundle added with the default configuration
     * the same way the customer's own add does, so when the deal quantity exceeds the spare
     * quantity the add merges into a bundle the customer already bought, and the children of that
     * line get marked as well. A consumer reading "quantity" can tell those two apart instead of
     * treating a paid bundle as a free prize.
     *
     * @since 4.1.1
     * @access private
     *
     * @param string $cart_key    Cart item key of the bundle's container line.
     * @param string $coupon_code Coupon code that granted the deal.
     * @param string $entry_id    Deal entry ID the bundle was handed over for.
     * @param int    $quantity    Number of container units handed over as the reward. The line can
     *                            hold more than this when the deal merged into a bundle the
     *                            customer had already added.
     */
    private function _mark_bundled_deal_children( $cart_key, $coupon_code, $entry_id, $quantity ) {
        $container = \WC()->cart->get_cart_item( $cart_key );

        if ( empty( $container ) ) {
            return;
        }

        foreach ( array_keys( WC_Product_Bundles::get_bundled_children( $container ) ) as $child_key ) {

            if ( ! isset( \WC()->cart->cart_contents[ $child_key ] ) ) {
                continue;
            }

            \WC()->cart->cart_contents[ $child_key ]['acfw_bogo_deals'] = array(
                'coupon'   => $coupon_code,
                'entry_id' => $entry_id,
                'bundle'   => $cart_key,
                'quantity' => $quantity,
            );
        }
    }

    /**
     * Clear reward marks left behind by a deal that no longer applies.
     *
     * The mark written by _mark_bundled_deal_children() means nothing to WooCommerce or to Product
     * Bundles, so neither of them takes it off again. WooCommerce saves the cart on
     * "woocommerce_after_calculate_totals", which means a mark left on a line is written straight
     * back into the cart session and survives every later request: remove the coupon and the
     * children still claim to be its reward. A consumer would then read a bundle the customer paid
     * for as a free prize.
     *
     * A mark is only still earned while the coupon that granted it is applied and the container
     * line it points at is still in the cart. Anything else is cleared. This runs before the deal
     * implementation, so a reward that is genuinely still due is simply marked again in the same
     * calculation.
     *
     * The name is narrower than the job. This is also the cleanup path for the acfw_bogo_reward
     * quantity that _mark_deal_reward_quantity() records on ANY auto-added deal line -- a plain
     * reward product as much as a bundle container -- which goes stale the same way and for the
     * same reason, once the coupon that granted it is no longer applied. That mark needs no
     * container check: the line IS the reward. The method keeps its name because it is public and
     * hooked, so renaming it would break anyone who unhooks it.
     *
     * @since 4.1.1
     * @access public
     */
    public function clear_stale_bundled_deal_marks() {
        $applied_coupons = array_map( 'wc_format_coupon_code', \WC()->cart->get_applied_coupons() );

        foreach ( \WC()->cart->cart_contents as $cart_key => $cart_item ) {

            // A reward quantity recorded on a deal product's own line is earned only while the
            // coupon that granted it is applied. There is no container to check: the line IS the
            // reward. Once the coupon goes the customer is keeping the line, so the mark goes too
            // and every unit counts as bought again.
            if ( isset( $cart_item['acfw_bogo_reward'] ) ) {
                $reward = $cart_item['acfw_bogo_reward'];

                if ( ! isset( $reward['coupon'] ) || ! in_array( wc_format_coupon_code( $reward['coupon'] ), $applied_coupons, true ) ) {
                    unset( \WC()->cart->cart_contents[ $cart_key ]['acfw_bogo_reward'] );
                }
            }

            if ( ! isset( $cart_item['acfw_bogo_deals'] ) ) {
                continue;
            }

            $mark = $cart_item['acfw_bogo_deals'];

            $is_still_earned = isset( $mark['coupon'], $mark['bundle'] )
                && in_array( wc_format_coupon_code( $mark['coupon'] ), $applied_coupons, true )
                && isset( \WC()->cart->cart_contents[ $mark['bundle'] ] );

            if ( ! $is_still_earned ) {
                unset( \WC()->cart->cart_contents[ $cart_key ]['acfw_bogo_deals'] );
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | DB Queries
    |--------------------------------------------------------------------------
     */

    /**
     * Get products IDs under a specific category.
     * NOTE: We use this function so we data is explicitly fetched without filtering from 3rd party plugins.
     *
     * @since 2.6
     * @access private
     *
     * @param int $category_id Category ID.
     */
    private function _get_products_under_category( $category_id ) {
        global $wpdb;

        // if products IDs for category have already been queried before, then return cached value.
        // Use array_key_exists() so a category with zero products is cached too (empty result is valid).
        if ( array_key_exists( $category_id, $this->_category_products ) ) {
            return $this->_category_products[ $category_id ];
        }

        $category_id   = absint( $category_id );
        $term_children = get_term_children( $category_id, 'product_cat' );

        if ( is_wp_error( $term_children ) || empty( $term_children ) ) {
            $categories = array( $category_id );
        } else {
            $categories = array_merge( array( $category_id ), $term_children );
        }

        $cats_string = implode( ',', $categories );
        $query       = "SELECT p.ID FROM {$wpdb->posts} AS p
            INNER JOIN {$wpdb->term_relationships} AS tr ON (p.ID = tr.object_id)
            INNER JOIN {$wpdb->term_taxonomy} AS tx ON (tr.term_taxonomy_id = tx.term_taxonomy_id)
            INNER JOIN {$wpdb->terms} AS t ON (tx.term_id = t.term_id)
            WHERE t.term_id IN ({$cats_string})
                AND tx.taxonomy = 'product_cat'
        ";

        $product_ids = array_map( 'absint', $wpdb->get_col( $query ) ); // phpcs:ignore

        $product_ids = apply_filters( 'acfwp_bogo_get_products_under_category', $product_ids, $category_id );

        // save the (filtered) product ids under category to cache so cached and uncached calls stay consistent.
        $this->_category_products[ $category_id ] = $product_ids;

        return $product_ids;
    }

    /**
     * Get products IDs under a specific brand.
     * NOTE: We use this function so data is explicitly fetched without filtering from 3rd party plugins.
     *
     * @since 4.0.9
     * @access private
     *
     * @param int $brand_id Brand term ID.
     * @return array List of product IDs under the brand.
     */
    private function _get_products_under_brand( $brand_id ) {
        // if products IDs for brand have already been queried before, then return cached value.
        // Use array_key_exists() so a brand with zero products is cached too (empty result is valid).
        if ( array_key_exists( $brand_id, $this->_brand_products ) ) {
            return $this->_brand_products[ $brand_id ];
        }

        $taxonomy = \ACFWF()->Helper_Functions->get_product_brand_taxonomy();

        if ( ! $taxonomy ) {
            return array();
        }

        $brand_id      = absint( $brand_id );
        $term_children = get_term_children( $brand_id, $taxonomy );

        if ( is_wp_error( $term_children ) || empty( $term_children ) ) {
            $brands = array( $brand_id );
        } else {
            $brands = array_merge( array( $brand_id ), $term_children );
        }

        // Fetch object IDs directly from the term relationships, mirroring the category query
        // so the result is not filtered by 3rd party visibility/query hooks.
        $object_ids  = get_objects_in_term( $brands, $taxonomy );
        $product_ids = is_wp_error( $object_ids ) ? array() : array_map( 'absint', $object_ids );

        $product_ids = apply_filters( 'acfwp_bogo_get_products_under_brand', $product_ids, $brand_id, $taxonomy );

        // save the (filtered) product ids under brand to cache so cached and uncached calls stay consistent.
        $this->_brand_products[ $brand_id ] = $product_ids;

        return $product_ids;
    }

    /**
     * Public accessor for product IDs under a category.
     * Lets the Same Products BOGO type reuse the same category resolution (incl. child
     * categories and cache) instead of duplicating the query.
     *
     * @since 4.0.9
     * @access public
     *
     * @param int $category_id Category ID.
     * @return array Product IDs under the category.
     */
    public function get_products_under_category( $category_id ) {
        return $this->_get_products_under_category( $category_id );
    }

    /**
     * Get variation ids for given variable product ids.
     *
     * @since 2.6
     * @access private
     *
     * @param array $product_ids Variable product IDs.
     * @return array Relative product variation IDs.
     */
    private function _get_variation_ids_for_variable_products( $product_ids ) {
        global $wpdb;

        $imploded_ids = implode( ',', $product_ids );

        // if variation IDs for parent products have already been queried before, then return cached value.
        if ( isset( $this->_product_variations[ $imploded_ids ] ) ) {
            return $this->_product_variations[ $imploded_ids ];
        }

        $query = "SELECT ID FROM {$wpdb->posts}
            WHERE post_parent IN (
                SELECT tr.object_id FROM {$wpdb->term_relationships} AS tr
                INNER JOIN {$wpdb->terms} AS t ON (t.slug = 'variable')
                INNER JOIN {$wpdb->term_taxonomy} AS tx ON (t.term_id = tx.term_id AND tx.taxonomy = 'product_type')
                WHERE tr.term_taxonomy_id = t.term_id
                    AND tr.object_id IN ({$imploded_ids})
        )";

        // save product ids under imploded ids to cache.
        $this->_product_variations[ $imploded_ids ] = array_map( 'absint', $wpdb->get_col( $query ) ); // phpcs:ignore

        return $this->_product_variations[ $imploded_ids ];
    }

    /**
     * Sort cart items order.
     *
     * @since 4.0.3
     * @access public
     *
     * @param array              $sort_order Sort order.
     * @param string             $context Context.
     * @param Abstract_BOGO_Deal $bogo_deal BOGO deal.
     * @return array Sorted cart items.
     */
    public function sort_cart_items_order( $sort_order, $context, $bogo_deal ) {
        if ( 'deal' === $context ) {
            // we do this because $bogo_deal->get_coupon() is an instance of ACFWF\Models\Objects\Advanced_Coupon.
            // which does not have advanced properties bogo_discount_order.
            $coupon_code         = $bogo_deal->get_coupon()->get_code();
            $coupon              = new Advanced_Coupon( $coupon_code );
            $bogo_discount_order = $coupon->get_advanced_prop( 'bogo_discount_order' );
            $sort_order          = 'expensive' === $bogo_discount_order ? 'desc' : 'asc';
        }

        return $sort_order;
    }

    /*
    |--------------------------------------------------------------------------
    | Utilities
    |--------------------------------------------------------------------------
     */

    /**
     * Compare category triggers/deals by number of products under it.
     * NOTE: this is to prioritize categories that has lower product count.
     *
     * @since 2.6
     * @access private
     *
     * @param int $a Category trigger/deal 1.
     * @param int $b Category trigger/deal 2.
     * @return int Sort comparision value.
     */
    public function compare_categories_by_product_count( $a, $b ) {
        if ( $a['category_id'] === $b['category_id'] ) {
            return 0;
        }

        $a_products = $this->_get_products_under_category( $a['category_id'] );
        $b_products = $this->_get_products_under_category( $b['category_id'] );

        return count( $a_products ) < count( $b_products ) ? -1 : 1;
    }

    /**
     * Get product or varation IDs from cart session.
     *
     * @since 2.6
     * @access public
     *
     * @param bool $is_variation Toggle if to get variation id instead if available.
     * @return array List of cart item IDs.
     */
    public function get_cart_item_ids( $is_variation = true ) {
        if ( $is_variation ) {
            return array_values(
                array_map(
                    function ( $i ) {
                        return isset( $i['variation_id'] ) && $i['variation_id'] ? $i['variation_id'] : $i['product_id'];
                    },
                    \WC()->cart->get_cart_contents()
                )
            );
        }

        return array_column( \WC()->cart->get_cart_contents(), 'product_id' );
    }

    /*
    |--------------------------------------------------------------------------
    | Fulfill implemented interface contracts
    |--------------------------------------------------------------------------
     */

    /**
     * Execute Frontend class.
     *
     * @since 2.6
     * @access public
     * @inherit ACFWP\Interfaces\Model_Interface
     */
    public function run() {
        if ( ! \ACFWF()->Helper_Functions->is_module( Plugin_Constants::BOGO_DEALS_MODULE ) ) {
            return;
        }

        add_filter( 'acfw_bogo_advanced_prepare_trigger_data', array( $this, 'prepare_advanced_bogo_trigger_data' ), 10, 4 );
        add_filter( 'acfw_bogo_advanced_prepare_deal_data', array( $this, 'prepare_advanced_bogo_deal_data' ), 10, 3 );
        add_filter( 'acfw_bogo_is_cart_item_match_entries', array( $this, 'advanced_bogo_is_cart_item_match_entries' ), 10, 6 );
        add_filter( 'acfw_bogo_can_remove_unqualified_deal_item', array( $this, 'filter_bogo_can_remove_unqualified_deal_item' ), 10, 4 );

        // Runs ahead of the deal implementation (priority 11) so a reward that is still due is
        // re-marked in the same calculation it was cleared in.
        add_action( 'woocommerce_before_calculate_totals', array( $this, 'clear_stale_bundled_deal_marks' ), 10 );

        add_action( 'acfw_bogo_after_verify_trigger_deals', array( $this, 'auto_add_deal_products_to_cart' ) );
        add_filter( 'acfw_bogo_sort_cart_items_order', array( $this, 'sort_cart_items_order' ), 10, 3 );

        add_filter( 'acfw_bogo_is_item_valid', array( $this, 'filter_bogo_is_item_valid' ), 10, 2 );
        add_filter( 'acfw_bogo_cart_item_trigger_quantity', array( $this, 'filter_bogo_cart_item_trigger_quantity' ), 10, 3 );
        add_action( 'acfw_bogo_removed_unqualified_deal_item', array( $this, 'reduce_deal_reward_quantity_on_removal' ), 10, 3 );

        // Product Bundles (#1626): deliver a matched deal's discount to a bundle's
        // value-bearing child lines in both discount application modes. Priority 11 is one
        // above the free plugin's own `woocommerce_coupon_get_discount_amount` callback (10).
        add_filter( 'woocommerce_coupon_get_discount_amount', array( $this, 'distribute_bundle_deal_discount_to_value_bearing_children' ), 11, 5 );
        add_action( 'woocommerce_before_calculate_totals', array( $this, 'reprice_bundle_value_bearing_children_for_deals' ), apply_filters( 'acfw_bogo_implementation_priority', 11 ) + 1 );

        // Product Bundles (#1655): point a priced-individually bundle's deal entries at the child
        // lines that carry its value, so the coupon's breakdown row and the order BOGO meta are
        // no longer empty. Two args only -- the filter's third is the calculation object, which
        // this callback has no need of. Does nothing on a free plugin that predates the seam.
        add_filter( 'acfw_bogo_resolve_deal_entries', array( $this, 'resolve_bundle_deal_entries' ), 10, 2 );

        // The repricing pass stands down for a redirected child, so re-apply this plugin's own
        // child-price filter from the free plugin's equivalent seam rather than letting it fall
        // silent. See apply_bundle_child_new_price_filter().
        add_filter( 'acfw_bogo_get_item_new_price', array( $this, 'apply_bundle_child_new_price_filter' ), 10, 2 );
    }
}
