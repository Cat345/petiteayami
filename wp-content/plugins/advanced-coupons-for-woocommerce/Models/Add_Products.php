<?php
namespace ACFWP\Models;

use ACFWP\Abstracts\Abstract_Main_Plugin_Class;
use ACFWP\Abstracts\Base_Model;
use ACFWP\Helpers\Helper_Functions;
use ACFWP\Helpers\Plugin_Constants;
use ACFWP\Interfaces\Initiable_Interface;
use ACFWP\Interfaces\Model_Interface;
use ACFWP\Models\Objects\Advanced_Coupon;
use ACFWP\Models\Third_Party_Integrations\WC\WC_Product_Bundles;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Model that houses the logic of extending the coupon system of woocommerce.
 * It houses the logic of handling coupon url.
 * Public Model.
 *
 * @since 2.0
 */
class Add_Products extends Base_Model implements Model_Interface, Initiable_Interface {
    /*
    |--------------------------------------------------------------------------
    | Class Properties
    |--------------------------------------------------------------------------
     */

    /**
     * Constants.
     */
    const E_PRODUCT_SEARCH_ACTION = 'acfwp_add_products_search';

    /**
     * Property that holds check if cart is refreshed or not.
     *
     * @since 2.0
     * @access private
     * @var bool
     */
    private $_is_cart_refresh = false;


    /**
     * Private property that stores the request object for the apply coupon REST API endpoint.
     *
     * @since 3.5.9
     * @access private
     *
     * @var \WC_REST_Request
     */
    private $_apply_coupon_rest_request;

    /*
    |--------------------------------------------------------------------------
    | Class Methods
    |--------------------------------------------------------------------------
     */

    /**
     * Class constructor.
     *
     * @since 2.0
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
    | Implementation.
    |--------------------------------------------------------------------------
     */

    /**
     * Add single product data to cart.
     *
     * @since 2.4
     * @since 3.5.1 Add filter for the add products cart item data.
     * @access private
     *
     * @param array           $product_data Product data.
     * @param Advanced_Coupon $coupon       Coupon  object.
     */
    private function _add_single_product_to_cart( $product_data, $coupon ) {
        $product_id     = $product_data['product_id'];
        $variation_id   = 0;
        $quantity       = $product_data['quantity'];
        $discount_type  = isset( $product_data['discount_type'] ) ? $product_data['discount_type'] : 'override';
        $discount_value = isset( $product_data['discount_value'] ) ? (float) $product_data['discount_value'] : 0;
        $product        = wc_get_product( $product_id );
        $item_data      = array();

        // prevent readding no discount products when cart refreshes.
        if ( 'nodiscount' === $discount_type && $this->_is_cart_refresh ) {
            return;
        }

        if ( 'product_variation' === get_post_type( $product_id ) ) {
            $variation_id = $product_id;
            $product_id   = wp_get_post_parent_id( $variation_id );
        }

        if ( $product && $product->is_in_stock() && $product->has_enough_stock( 1 ) && $product->is_purchasable() ) {

            $variation    = apply_filters( 'acfw_add_product_variation_data', array(), $variation_id );
            $item_data    = array();
            $prod_in_cart = $this->_find_product_in_cart( $product_id, $variation_id, $discount_type, $coupon->get_code() );

            if ( 'nodiscount' !== $discount_type ) {
                $item_data = apply_filters(
                    'acfwp_add_product_cart_item_data',
                    array(
                        'acfw_add_product'                => $coupon->get_code(),
                        'acfw_add_product_quantity'       => $quantity,
                        'acfw_add_product_price'          => $this->_get_bundle_correct_price_basis( $product ),
                        'acfw_add_product_discount_type'  => $discount_type,
                        'acfw_add_product_discount_value' => $discount_value,
                    )
                );
            }

            if ( ! $prod_in_cart ) {
                $cart_item_key = \WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation, $item_data );
            }
        }
    }

    /**
     * Get the bundle-correct price basis of a product being added by "Add Products".
     *
     * A WooCommerce Product Bundle's own get_price() only ever reflects its container's base
     * price -- 0 for a bundle whose value lives entirely in priced-individually children -- so
     * using it as the captured "acfw_add_product_price" basis is what made every priced
     * -individually/hybrid Add Products cell silently discount nothing (#1626). get_bundle_price()
     * returns the bundle's full value (container base price plus its priced-individually
     * children's own prices) regardless of pricing mode, which is the correct basis for every
     * downstream reader of "acfw_add_product_price" (the discount calculators, the cart summary,
     * and the order coupon meta).
     *
     * @since 4.1.1
     * @access private
     *
     * @param \WC_Product $product Product being added to the cart.
     * @return float Price basis.
     */
    private function _get_bundle_correct_price_basis( $product ) {
        if ( $product instanceof \WC_Product_Bundle ) {
            return (float) $product->get_bundle_price( 'min', false );
        }

        return \ACFWF()->Helper_Functions->get_price( $product );
    }

    /**
     * Trigger add products before cart condition when coupon is being applied on form.
     *
     * @since 2.4
     * @access public
     */
    public function trigger_add_products_before_cart_condition() {
        // skip if global post variable is empty and neither security nor apply coupon index is not set.
        if ( empty( $_POST ) || ! isset( $_POST['security'] ) || isset( $_POST['apply_coupon'] ) ) {
            return;
        }

        $is_apply_coupon = sanitize_text_field( wp_unslash( $_POST['apply_coupon'] ?? '' ) );
        $coupon_code     = wc_format_coupon_code( wp_unslash( $_POST['coupon_code'] ?? '' ) );
        if (
            ( check_ajax_referer( 'apply-coupon', 'security', false ) ) // AJAX apply coupon.
            || ( $is_apply_coupon && $coupon_code ) // non-AJAX apply coupon.
        ) {
            $coupon = new Advanced_Coupon( $coupon_code );

            // script should only run when coupon is being applied.
            if ( ! $coupon->get_advanced_prop( 'add_before_conditions' ) || $coupon->is_virtual_coupon_main_code() ) {
                return;
            }

            // temporarily disable BOGO deals implementation to prevent conflict.
            remove_action( 'woocommerce_before_calculate_totals', array( \ACFWF()->BOGO_Frontend, 'implement_bogo_deals' ), apply_filters( 'acfw_bogo_implementation_priority', 11 ) );

            // make sure that AJAX fetches the correct cart data before adding products to cart.
            \WC()->cart->calculate_totals();

            $this->add_products_before_cart_condition( $coupon );
        }
    }

    /**
     * Set the apply coupon request data from the store API to the class' private property so it can be used to check
     * if a coupon is being applied via the store API (cart/checkout blocks).
     *
     * @since 3.5.9
     * @access public
     *
     * @param mixed            $result  The result of the request.
     * @param \WP_REST_Server  $server  Server instance.
     * @param \WP_REST_Request $request Request instance.
     * @return mixed The result of the request.
     */
    public function set_apply_coupon_store_api_rest_request_data( $result, $server, $request ) {
        if ( '/wc/store/v1/cart/apply-coupon' === $request->get_route() && 'POST' === $request->get_method() ) {
            $this->_apply_coupon_rest_request = $request;
        }

        return $result;
    }

    /**
     * Trigger add products before cart condition when the coupon is applied via the store api (cart/checkout blocks).
     *
     * @since 3.5.9
     * @access public
     *
     * @param \WC_Coupon $coupon WC_Coupon object.
     */
    public function trigger_add_products_before_cart_condtion_via_store_api( $coupon ) {
        // make sure this function only runs once.
        remove_action( 'woocommerce_coupon_loaded', array( $this, 'trigger_add_products_before_cart_condtion_via_store_api' ) );

        // skip if the request data is not set.
        if ( ! $this->_apply_coupon_rest_request instanceof \WP_REST_Request ) {
            return;
        }

        $this->add_products_before_cart_condition( $coupon );
    }

    /**
     * Implement add products before cart condition to add products with no discount.
     *
     * @since 2.4
     * @since 3.2.1 Move remove_action codes after return early condition checks.
     * @access public
     *
     * @param Advanced_Coupon $coupon WC_Coupon object.
     */
    public function add_products_before_cart_condition( $coupon ) {
        $coupon = $coupon instanceof Advanced_Coupon ? $coupon : new Advanced_Coupon( $coupon );

        // script should only run when coupon is being applied.
        if ( ! $coupon->get_advanced_prop( 'add_before_conditions' ) || $coupon->is_virtual_coupon_main_code() ) {
            return;
        }

        $add_products = $coupon->get_add_products_data();

        // For backward compatibility, if enable_add_products is not set but has data, consider it enabled.
        $enable_state = $coupon->get_advanced_prop( 'enable_add_products' );
        if ( 'no' === $enable_state || ( '' === $enable_state && empty( $add_products ) ) ) {
            return;
        }

        // skip if add products data is not present.
        if ( ! is_array( $add_products ) || empty( $add_products ) ) {
            return;
        }

        // filter data to only list products with no discount.
        $add_products = array_filter(
            $add_products,
            function ( $p ) {
                return isset( $p['discount_type'] ) && 'nodiscount' === $p['discount_type'];
            }
        );

        // temporarily disable BOGO deals implementation to prevent conflict.
        remove_action( 'woocommerce_before_calculate_totals', array( \ACFWF()->BOGO_Frontend, 'implement_bogo_deals' ), apply_filters( 'acfw_bogo_implementation_priority', 11 ) );

        // prevent calculating cart totals while doing add to cart.
        remove_action( 'woocommerce_add_to_cart', array( \WC()->cart, 'calculate_totals' ), 20, 0 );

        foreach ( $add_products as $product_data ) {
            $this->_add_single_product_to_cart( $product_data, $coupon );
        }

        // readd calculate totals hook.
        add_action( 'woocommerce_add_to_cart', array( \WC()->cart, 'calculate_totals' ), 20, 0 );

        \WC()->cart->calculate_totals();

        // re-enable BOGO deals implementation after processing.
        add_action( 'woocommerce_before_calculate_totals', array( \ACFWF()->BOGO_Frontend, 'implement_bogo_deals' ), apply_filters( 'acfw_bogo_implementation_priority', 11 ) );
    }

    /**
     * Apply the "Add Products" coupon to the cart.
     *
     * @since 2.0
     * @since 3.2.1 Move remove_action codes after return early condition checks.
     * @access public
     *
     * @param mixed $coupon Coupon code, WC_Coupon object or Advanced_Coupon object.
     */
    public function apply_coupon_add_products_to_cart( $coupon ) {
        $coupon       = $coupon instanceof Advanced_Coupon ? $coupon : new Advanced_Coupon( $coupon );
        $add_products = apply_filters( 'acfwp_coupon_add_products', $coupon->get_add_products_data() );

        // Check if the Add Products module is enabled for this coupon.
        // For backward compatibility, if enable_add_products is not set but has data, consider it enabled.
        $enable_state = $coupon->get_advanced_prop( 'enable_add_products' );
        if ( 'no' === $enable_state || ( '' === $enable_state && empty( $add_products ) ) ) {
            return;
        }

        if ( ! is_array( $add_products ) || empty( $add_products ) ) {
            return;
        }

        // prevent calculating cart totals while doing add to cart.
        if ( did_action( 'woocommerce_applied_coupon' ) ) {
            remove_action( 'woocommerce_add_to_cart', array( \WC()->cart, 'calculate_totals' ), 20, 0 );
        }

        foreach ( $add_products as $product_data ) {
            $this->_add_single_product_to_cart( $product_data, $coupon );
        }

        // readd calculate totals hook.
        if ( did_action( 'woocommerce_applied_coupon' ) ) {
            add_action( 'woocommerce_add_to_cart', array( \WC()->cart, 'calculate_totals' ), 20, 0 );
        }
    }

    /**
     * Find add product in cart.
     *
     * @since 2.3
     * @access private
     *
     * @param int    $product_id    Product ID.
     * @param int    $variation_id  Variation ID.
     * @param string $discount_type Discount type.
     * @param string $coupon_code   Coupon code.
     * @return bool True if product in cart, false otherwise.
     */
    private function _find_product_in_cart( $product_id, $variation_id, $discount_type, $coupon_code ) {
        $cart_contents = \WC()->cart->get_cart_contents();

        foreach ( $cart_contents as $item ) {

            // A bundled child line belongs to a bundle the customer already has, so it is not a
            // standalone copy of the product this coupon offers. Letting it match would make the
            // coupon think its product is already in the cart and silently skip the add.
            if ( WC_Product_Bundles::is_bundle_child( $item, $cart_contents ) ) {
                continue;
            }

            if ( $item['product_id'] !== $product_id || $item['variation_id'] !== $variation_id ) {
                continue;
            }

            if (
                ( 'nodiscount' === $discount_type && ! isset( $item['acfw_add_product'] ) )
                || ( 'nodiscount' !== $discount_type && isset( $item['acfw_add_product'] ) && $item['acfw_add_product'] === $coupon_code )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove the "Add Products" from the cart when coupon is removed.
     *
     * @since 2.0
     * @access public
     *
     * @param mixed $coupon Coupon code, WC_Coupon object or Advanced_Coupon object.
     */
    public function remove_coupon_add_product_from_cart( $coupon ) {
        // don't proceed if coupon removal is happening when WC()->cart->calculate_totals() is triggered.
        // NOTE: This fixes the issue with WC Subscription removing coupon for its cart validation script.
        if ( did_action( 'woocommerce_before_calculate_totals' ) ) {
            return;
        }

        $coupon       = $coupon instanceof Advanced_Coupon ? $coupon : new Advanced_Coupon( $coupon );
        $add_products = apply_filters( 'acfwp_coupon_add_products', $coupon->get_add_products_data() );
        $product_ids  = is_array( $add_products ) ? array_column( $add_products, 'product_id' ) : array();

        if ( ! is_array( $product_ids ) || empty( $product_ids ) ) {
            return;
        }

        foreach ( \WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
            if ( isset( $cart_item['acfw_add_product'] ) && $coupon->get_code() === $cart_item['acfw_add_product'] && in_array( $cart_item['data']->get_id(), $product_ids, true ) ) {
                \WC()->cart->remove_cart_item( $cart_item_key );
            }
        }
    }

    /**
     * Update "Add Products" cart item price.
     *
     * @since 2.0
     * @since 3.5.1 Add before and after hooks.
     * @access public
     */
    public function update_add_products_cart_item_price() {
        do_action( 'acfwp_before_update_add_products_cart_item_price' );

        // In "coupon" discount application mode the added product keeps its natural price —
        // the discount is delivered through the coupon amount instead (see
        // register_coupon_amount_contributions).
        if ( $this->_is_coupon_amount_mode() ) {
            do_action( 'acfwp_after_update_add_products_cart_item_price' );
            return;
        }

        foreach ( \WC()->cart->applied_coupons as $coupon_code ) {

            $coupon       = new Advanced_Coupon( $coupon_code );
            $add_products = apply_filters( 'acfwp_coupon_add_products', $coupon->get_add_products_data() );
            $product_ids  = is_array( $add_products ) ? array_column( $add_products, 'product_id' ) : array();

            if ( ! is_array( $product_ids ) || empty( $product_ids ) ) {
                continue;
            }

            $product_ids = array_map( 'absint', $product_ids );

            foreach ( \WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
                if ( isset( $cart_item['acfw_add_product'] ) && $cart_item['acfw_add_product'] === $coupon_code && in_array( $cart_item['data']->get_id(), $product_ids, true ) ) {
                    $this->_set_add_product_cart_item_price( $cart_item );
                }
            }
        }

        do_action( 'acfwp_after_update_add_products_cart_item_price' );
    }

    /**
     * Set "Add Products" cart item price.
     *
     * @since 2.0
     * @since 3.5.1 Apply precision functions to properly calculate the new cart item price and apply currency conversion filter only when setting the price.
     * @access private
     *
     * @param array $cart_item Cart item data.
     */
    private function _set_add_product_cart_item_price( $cart_item ) {
        $discount_type       = isset( $cart_item['acfw_add_product_discount_type'] ) ? $cart_item['acfw_add_product_discount_type'] : 'override';
        $discount_value      = isset( $cart_item['acfw_add_product_discount_value'] ) ? (float) $cart_item['acfw_add_product_discount_value'] : 0;
        $value_bearing_lines = WC_Product_Bundles::get_value_bearing_lines( $cart_item );

        // A bundle with any value-bearing child (priced-individually or hybrid) needs those
        // lines to receive their own share of the discount (#1626). A plain product, or a
        // bundle-priced bundle whose only value-bearing line IS the container itself, falls
        // through to the single-line behaviour below unchanged -- note this is deliberately not
        // a bare count() check: a bundle can have exactly ONE value-bearing line and still need
        // distribution, when that one line is a child rather than the container (e.g. only one
        // of several children is priced individually).
        if ( ! $this->_is_container_only_value_bearing( $value_bearing_lines, $cart_item ) ) {
            $this->_distribute_bundle_price_across_value_bearing_lines( $value_bearing_lines, $discount_type, $discount_value, $cart_item );
            return;
        }

        $price      = isset( $cart_item['acfw_add_product_price'] ) ? $cart_item['acfw_add_product_price'] : \ACFWF()->Helper_Functions->get_price( $cart_item['data'] );
        $item_price = $this->_calculate_discounted_price( $discount_type, $discount_value, $price );
        $item_price = apply_filters( 'acfwp_set_add_product_cart_item_price', $item_price, $cart_item );

        $cart_item['data']->set_price( max( 0, $item_price ) );
    }

    /**
     * Check whether a bundle's only value-bearing line is its container.
     *
     * Deliberately not a bare count() check: a bundle can have exactly ONE value-bearing line
     * and still need distribution, when that one line is a priced-individually child rather
     * than the container (e.g. a bundle whose other children are all bundle-priced and only one
     * child is priced individually) -- count() === 1 is true there too, but the container itself
     * carries none of the bundle's value. A non-bundle line (empty value-bearing set) counts as
     * container-only: there is nothing to distribute.
     *
     * @since 4.1.1
     * @access private
     *
     * @param array $value_bearing_lines Value-bearing cart items keyed by cart item key.
     * @param array $cart_item           The bundle's container cart item.
     * @return bool True when there is no value-bearing child line to distribute to.
     */
    private function _is_container_only_value_bearing( $value_bearing_lines, $cart_item ) {
        if ( empty( $value_bearing_lines ) ) {
            return true;
        }

        $container_key = isset( $cart_item['key'] ) ? $cart_item['key'] : '';

        return 1 === count( $value_bearing_lines ) && '' !== $container_key && isset( $value_bearing_lines[ $container_key ] );
    }

    /**
     * Calculate a discounted price from a basis amount.
     *
     * Extracted unchanged from _set_add_product_cart_item_price() so the same math can be
     * reused for a bundle's total value-bearing basis, not only a single product's own price.
     *
     * @since 2.0
     * @since 4.1.1 Extracted from _set_add_product_cart_item_price() to be shared with the
     *              bundle distribution branch.
     * @access private
     *
     * @param string $discount_type  Discount type (percent, fixed, override).
     * @param float  $discount_value Discount value.
     * @param float  $basis          Amount being discounted.
     * @return float Discounted price.
     */
    private function _calculate_discounted_price( $discount_type, $discount_value, $basis ) {
        switch ( $discount_type ) {

            // Discount value is treated as a percent here so no need to add precision function for it.
            case 'percent':
                return wc_remove_number_precision( wc_add_number_precision( $basis ) - ( wc_add_number_precision( $basis ) * ( $discount_value / 100 ) ) );

            case 'fixed':
                return wc_remove_number_precision( wc_add_number_precision( $basis ) - wc_add_number_precision( $discount_value ) );

            // The discount value is treated as the actual new price of the item so no need to apply precision function.
            case 'override':
            default:
                return $discount_value;
        }
    }

    /**
     * Distribute a bundle's new total price across its value-bearing lines.
     *
     * The bundle's total value-bearing basis (the container's own price, when it carries one,
     * plus each priced-individually child's price) is discounted as a whole, then the result is
     * split back across the value-bearing lines proportionally to each line's own share of that
     * basis -- an "override 0" empties every value-bearing line, an "override 200" on a 350
     * bundle leaves 200 split proportionally across them (#1626).
     *
     * @since 4.1.1
     * @access private
     *
     * @param array  $value_bearing_lines Value-bearing cart items keyed by cart item key.
     * @param string $discount_type       Discount type (percent, fixed, override).
     * @param float  $discount_value      Discount value.
     * @param array  $container_item      The bundle's container cart item (for the discount
     *                                    price filter's cart item argument).
     */
    private function _distribute_bundle_price_across_value_bearing_lines( $value_bearing_lines, $discount_type, $discount_value, $container_item ) {
        $container_qty = max( 1, (int) $container_item['quantity'] );
        $basis         = array();
        $total_basis   = 0.0;

        foreach ( $value_bearing_lines as $key => $line ) {
            $line_qty      = max( 1, (int) $line['quantity'] );
            $basis[ $key ] = $this->_get_value_bearing_line_price( $line, $container_item ) * ( $line_qty / $container_qty );
            $total_basis  += $basis[ $key ];
        }

        if ( 0.0 >= $total_basis ) {
            return;
        }

        $new_total = $this->_calculate_discounted_price( $discount_type, $discount_value, $total_basis );
        $new_total = max( 0.0, apply_filters( 'acfwp_set_add_product_cart_item_price', $new_total, $container_item ) );

        foreach ( $value_bearing_lines as $key => $line ) {
            $line_qty       = max( 1, (int) $line['quantity'] );
            $share          = $basis[ $key ] / $total_basis;
            $new_unit_price = ( $new_total * $share ) * ( $container_qty / $line_qty );

            // what set_price() writes is not what the line reads back: Product Bundles re-applies
            // a bundled child's own item discount to it on every get_price(). Price the write so
            // the READ lands on $new_unit_price (no-op for the container and for a child with no
            // item discount).
            $line['data']->set_price( WC_Product_Bundles::get_reprice_value( $line, $container_item, max( 0, $new_unit_price ) ) );
        }
    }

    /**
     * Get a value-bearing line's un-discounted price, from a source that this class's own
     * repricing never mutates.
     *
     * `woocommerce_before_calculate_totals` can fire more than once per request, and the single
     * -line behaviour this class has always had stays correct across repeat fires because it
     * derives the new price from the STATIC captured "acfw_add_product_price" basis rather than
     * from the cart item's own (potentially already-discounted) live price. The bundle
     * distribution above has to preserve that same idempotency, but there is no equivalent
     * static per-child basis -- so each value-bearing line's price is instead read from a
     * request-fresh product object a repeat fire never touches: the child's own variation or
     * simple product priced through `WC_Bundled_Item::get_raw_price()` (so the bundled item's own
     * discount is included and no live price filter runs), or a fresh `wc_get_product()` for the
     * container's own line. Without this, a second calculate_totals() pass would discount an
     * already-discounted price a second time.
     *
     * @since 4.1.1
     * @access private
     *
     * @param array $line      Value-bearing cart item (container or priced-individually child).
     * @param array $container The bundle's container cart item.
     * @return float Un-discounted price.
     */
    private function _get_value_bearing_line_price( $line, $container ) {
        return WC_Product_Bundles::get_stable_line_price( $line, $container );
    }

    /**
     * Check if Add Products discounts should be applied to the coupon amount instead of
     * modifying the added product prices.
     *
     * Guarded with method_exists so the premium plugin degrades gracefully to price
     * modification mode when running alongside an older free plugin version without
     * the discount application mode resolver.
     *
     * @since 4.1
     * @access private
     *
     * @return bool True when the "coupon amount" discount application mode is selected.
     */
    private function _is_coupon_amount_mode() {
        return method_exists( \ACFWF()->Helper_Functions, 'get_discount_application_mode' )
            && 'coupon' === \ACFWF()->Helper_Functions->get_discount_application_mode( 'add_products' );
    }

    /**
     * Calculate the per-unit Add Products discount for a cart item.
     *
     * Uses the same math as the cart summary display and the order meta persistence
     * (discount calculated against the captured add product price), so every surface
     * reports the same amount.
     *
     * @since 4.1
     * @access private
     *
     * @param array $cart_item Cart item data.
     * @return float Per-unit discount amount (never negative).
     */
    private function _calculate_add_product_discount( $cart_item ) {
        $price_basis    = isset( $cart_item['acfw_add_product_price'] ) ? (float) $cart_item['acfw_add_product_price'] : (float) \ACFWF()->Helper_Functions->get_price( $cart_item['data'] );
        $discount_type  = isset( $cart_item['acfw_add_product_discount_type'] ) ? $cart_item['acfw_add_product_discount_type'] : 'override';
        $discount_value = isset( $cart_item['acfw_add_product_discount_value'] ) ? (float) $cart_item['acfw_add_product_discount_value'] : 0;

        $deal_discount = (float) \ACFWF()->Helper_Functions->calculate_discount_by_type( $discount_type, $discount_value, $price_basis );

        // Unit price that price modification mode would have charged for the added product.
        $new_unit_price = max( 0.0, $price_basis - $deal_discount );

        // In "coupon" mode the added product line keeps its natural price, which can differ
        // from the captured price basis (e.g. regular basis vs. sale price). The coupon
        // discount per unit is the difference between the natural unit price and the unit
        // price that price modification mode would have charged, so the customer pays the
        // same pre-tax amount in both modes. In "coupon" mode item tax is computed on the
        // unmodified product price (the engine adjustment is tax-exclusive — a documented,
        // accepted difference, same class of behavior as Store Credits' after-tax mode).
        // Price-increasing overrides are clamped at zero.
        $current_unit_price = (float) $cart_item['data']->get_price();

        return max( 0.0, $current_unit_price - $new_unit_price );
    }

    /**
     * Calculate the total Add Products discount of a bundle across all of its value-bearing
     * lines, for one unit of the added bundle times its own cart quantity.
     *
     * Mirrors _distribute_bundle_price_across_value_bearing_lines()'s basis/new-total math so
     * "coupon" discount application mode reports the same total that "price" mode would have
     * charged (contract A18 mode parity), without needing the per-line price mutations price
     * mode performs.
     *
     * @since 4.1.1
     * @access private
     *
     * @param array $cart_item           The bundle's container cart item.
     * @param array $value_bearing_lines Value-bearing cart items keyed by cart item key.
     * @return float Total discount amount for the whole line (already scaled by quantity).
     */
    private function _calculate_bundle_add_product_discount_total( $cart_item, $value_bearing_lines ) {
        $discount_type  = isset( $cart_item['acfw_add_product_discount_type'] ) ? $cart_item['acfw_add_product_discount_type'] : 'override';
        $discount_value = isset( $cart_item['acfw_add_product_discount_value'] ) ? (float) $cart_item['acfw_add_product_discount_value'] : 0;
        $container_qty  = max( 1, (int) $cart_item['quantity'] );
        $total_basis    = 0.0;

        foreach ( $value_bearing_lines as $line ) {
            $line_qty     = max( 1, (int) $line['quantity'] );
            $total_basis += $this->_get_value_bearing_line_price( $line, $cart_item ) * ( $line_qty / $container_qty );
        }

        if ( 0.0 >= $total_basis ) {
            return 0.0;
        }

        $new_total = max( 0.0, $this->_calculate_discounted_price( $discount_type, $discount_value, $total_basis ) );

        return max( 0.0, $total_basis - $new_total ) * $container_qty;
    }

    /**
     * Register Add Products discounts as coupon amount contributions.
     *
     * Runs on the `acfw_coupon_amount_total_contributions` filter (free plugin discount
     * application engine) in "coupon" discount application mode. The added products keep
     * their natural prices, and the discount is attributed to the coupon's discount total
     * and subtracted from the cart grand total instead.
     *
     * The engine path is used (rather than `woocommerce_coupon_get_discount_amount`)
     * because the owning coupon can be of any discount type, and WooCommerce's core
     * percent/fixed handlers never consult that filter.
     *
     * @since 4.1
     * @access public
     *
     * @param array    $contributions Coupon code keyed list of contribution amounts.
     * @param \WC_Cart $cart          Cart object.
     * @return array Filtered contributions.
     */
    public function register_coupon_amount_contributions( $contributions, $cart ) {
        if ( ! $this->_is_coupon_amount_mode() ) {
            return $contributions;
        }

        foreach ( $cart->get_cart() as $cart_item ) {

            // skip if product item doesn't have add products discount data.
            if ( ! isset( $cart_item['acfw_add_product'] ) ) {
                continue;
            }

            $coupon_code         = $cart_item['acfw_add_product'];
            $value_bearing_lines = WC_Product_Bundles::get_value_bearing_lines( $cart_item );

            if ( ! $this->_is_container_only_value_bearing( $value_bearing_lines, $cart_item ) ) {
                // A bundle with a value-bearing child line (priced-individually/hybrid, or a
                // single priced-individually child among otherwise bundle-priced ones): the
                // discount must cover the whole bundle's value, not just the container's.
                $total = $this->_calculate_bundle_add_product_discount_total( $cart_item, $value_bearing_lines );
            } else {
                $total = $this->_calculate_add_product_discount( $cart_item ) * (int) $cart_item['quantity'];
            }

            if ( 0.0 >= $total ) {
                continue;
            }

            $contributions[ $coupon_code ] = isset( $contributions[ $coupon_code ] ) ? $contributions[ $coupon_code ] + $total : $total;
        }

        return $contributions;
    }

    /**
     * Prevent quantity update for "Add Products" in the cart.
     *
     * @since 2.0
     * @access public
     *
     * @param bool   $valid Filter condition return value.
     * @param string $cart_item_key Cart item key.
     * @param array  $cart_item     Cart item data.
     * @param int    $quantity      Cart item quantity.
     * @return bool Filtered return value.
     */
    public function prevent_quantity_update_for_add_products( $valid, $cart_item_key, $cart_item, $quantity ) {
        // A bundled child of a bundle an applied coupon added. The quantity lock on these lines is
        // applied at the point each cart renders them, which stops the control being offered but
        // not a request that skips the control -- so the same rule is enforced here, where the cart
        // actually accepts the change. Its quantity belongs to the bundle, so any change is refused
        // rather than compared against a tracked quantity the child never carries.
        if ( $this->_get_add_product_bundle_parent( $cart_item ) ) {
            $expected_quantity = (int) $cart_item['quantity'];
        } elseif ( isset( $cart_item['acfw_add_product'] ) && in_array( $cart_item['acfw_add_product'], \WC()->cart->applied_coupons, true ) ) {
            $expected_quantity = (int) ( isset( $cart_item['acfw_add_product_quantity'] ) ? $cart_item['acfw_add_product_quantity'] : 1 );
        } else {
            // Not a line this coupon locks.
            return $valid;
        }

        $valid = (int) $quantity === $expected_quantity;

        if ( ! $valid ) {
            wc_add_notice(
                sprintf(
                /* Translators: %s: Product name. */
                    __( "The quantity of the %s can't be modified.", 'advanced-coupons-for-woocommerce' ),
                    '<strong>' . $cart_item['data']->get_name() . '</strong>'
                ),
                'error'
            );
        }

        return $valid;
    }

    /**
     * Lock quantity field for "Add Products" in the cart.
     *
     * @since 2.0
     * @access public
     *
     * @param int    $product_quantity Cart item quantity.
     * @param string $cart_item_key    Cart item key.
     * @param array  $cart_item        Cart item data.
     * @return int Filtered cart item quantity.
     */
    public function lock_quantity_field_for_add_product( $product_quantity, $cart_item_key, $cart_item = array() ) {
        // get cart item data if it's not properly passed.
        if ( ! $cart_item || empty( $cart_item ) ) {
            $cart_item = \WC()->cart->get_cart_item( $cart_item_key );
        }

        // skip if cart item is not an BOGO deal product.
        if ( ! isset( $cart_item['acfw_add_product'] ) || ! in_array( $cart_item['acfw_add_product'], \WC()->cart->applied_coupons, true ) ) {
            return $product_quantity;
        }

        return isset( $cart_item['acfw_add_product_quantity'] ) ? $cart_item['acfw_add_product_quantity'] : $cart_item['quantity'];
    }

    /**
     * Lock the quantity field of a bundled child line whose bundle was added by an
     * "Add Products" coupon.
     *
     * Only the bundle container carries the tracking meta, so the method above cannot reach the
     * child lines a bundle contributes. This covers them through the bundle relationship instead.
     *
     * Product Bundles already renders a fixed quantity for a bundled item whose minimum and maximum
     * are the same, so in practice this only changes anything for a child the bundle lets the
     * customer vary. The child's OWN quantity is returned, never the bundle's: a bundle added with
     * a quantity of two contributes two times each bundled item's quantity to its child line.
     *
     * Registered after Product Bundles' own callback on this filter, which runs at priority 10 and
     * would otherwise restore the quantity input it renders for such a child.
     *
     * @since 4.1.1
     * @access public
     *
     * @param int|string $product_quantity Cart item quantity markup or value.
     * @param string     $cart_item_key    Cart item key.
     * @param array      $cart_item        Cart item data.
     * @return int|string Filtered cart item quantity.
     */
    public function lock_quantity_field_for_add_product_bundle_child( $product_quantity, $cart_item_key, $cart_item = array() ) {
        // get cart item data if it's not properly passed.
        if ( ! $cart_item || empty( $cart_item ) ) {
            $cart_item = \WC()->cart->get_cart_item( $cart_item_key );
        }

        if ( ! $this->_get_add_product_bundle_parent( $cart_item ) ) {
            return $product_quantity;
        }

        return $cart_item['quantity'];
    }

    /**
     * Stop a bundle an applied "Add Products" coupon added being re-configured from the cart.
     *
     * Product Bundles offers an "edit item" link on a bundle whose product has cart editing turned
     * on. Saving a change there replaces the container's cart line with a new one, and the
     * replacement does not carry the coupon's tracking meta -- so the bundle stops being locked,
     * stops being removed when the coupon is, and the coupon adds a second one alongside it. The
     * link is suppressed rather than the save being repaired, because a bundle the coupon chose is
     * not the customer's to re-configure in the first place.
     *
     * @since 4.1.1
     * @access public
     *
     * @param bool        $is        Whether the bundle may be edited in the cart.
     * @param \WC_Product $bundle    Bundle product object.
     * @param array|false $cart_item Cart item data, or false outside a cart context.
     * @return bool Filtered editable flag.
     */
    public function lock_bundle_editing_for_add_product( $is, $bundle, $cart_item ) {
        // Unlike the cart item filters, this one also fires where there is no cart at all -- the
        // admin product screens and the product REST routes both ask a bundle whether it is
        // editable -- so the cart is checked before it is read.
        if ( ! is_array( $cart_item ) || ! isset( $cart_item['acfw_add_product'] ) || ! \WC()->cart ) {
            return $is;
        }

        return in_array( $cart_item['acfw_add_product'], \WC()->cart->applied_coupons, true ) ? false : $is;
    }

    /**
     * Get the bundle container of a cart item, but only when that container is a line an applied
     * "Add Products" coupon added.
     *
     * The shared gate for every bundle aware consumer below. The tracking meta is deliberately
     * stamped on the container alone -- stamping every child would make the coupon amount
     * contributions loop count one bundle as many times as it has children -- so a child line is
     * recognised by following Product Bundles' parent relationship rather than by its own data.
     *
     * Resolution goes through the integration model, which guards every Product Bundles call, so
     * this returns false and every consumer falls through to its unmodified value when Product
     * Bundles is inactive or its relationship data is missing or malformed.
     *
     * @since 4.1.1
     * @access private
     *
     * @param array|null $cart_item Cart item to resolve the bundle container of.
     * @return array|false The container cart item when it was added by an applied "Add Products"
     *                     coupon, false otherwise.
     */
    private function _get_add_product_bundle_parent( $cart_item ) {
        if ( ! \WC()->cart ) {
            return false;
        }

        $parent = WC_Product_Bundles::get_bundle_parent( $cart_item, false );

        if ( ! is_array( $parent ) || ! isset( $parent['acfw_add_product'] ) ) {
            return false;
        }

        return in_array( $parent['acfw_add_product'], \WC()->cart->applied_coupons, true ) ? $parent : false;
    }

    /**
     * Lock the quantity value of the cart item for "Add Products" in the cart/checkout block.
     *
     * @since 3.5.9
     * @access public
     *
     * @param int         $value     Cart item quantity.
     * @param \WC_Product $product Product object.
     * @param array       $cart_item Cart item data.
     */
    public function lock_quantity_field_for_add_product_cart_checkout_block( $value, $product, $cart_item ) {
        if (
            isset( $cart_item['acfw_add_product'], $cart_item['acfw_add_product_quantity'] )
            && in_array( $cart_item['acfw_add_product'], \WC()->cart->applied_coupons, true )
        ) {
            return (int) $cart_item['acfw_add_product_quantity'];
        }

        // A bundled child of a bundle an applied coupon added. The store api only refuses a
        // quantity above the maximum it reports, so clearing the editable flag is not enough on its
        // own -- the bounds have to close around the quantity the bundle gave the line, or a
        // request that skips the disabled control is still accepted.
        if ( $this->_get_add_product_bundle_parent( $cart_item ) ) {
            return (int) $cart_item['quantity'];
        }

        return $value;
    }

    /**
     * Mark every line of a bundle added by an "Add Products" coupon as having a fixed quantity in
     * the cart/checkout block.
     *
     * Covers the container and the child lines it contributes, for two different reasons.
     *
     * The children are not reachable by the minimum/maximum filters above at all: only the
     * container carries the tracking meta, and Product Bundles rewrites a bundled child's quantity
     * limits after the store api response has been built (its "rest_request_after_callbacks"
     * handler), so a lock applied through those filters is overwritten whatever priority it runs
     * at. The container is reachable, and the filters above do clamp its minimum and maximum to the
     * coupon's quantity -- but the block cart still renders a quantity stepper for a clamped line,
     * where the classic cart prints a plain number. Clearing the editable flag is what makes the
     * block cart match, and it is the one quantity signal Product Bundles never touches.
     *
     * Scoped to bundles on purpose, to keep this change's blast radius to the bundle case. A plain
     * product added by the same coupon is left as it is today: its clamped minimum and maximum stop
     * the value actually changing, though the block cart still renders its input as writable rather
     * than read only. Widening the lock to those lines is a behaviour change for every store using
     * Add Products and belongs to its own issue.
     *
     * @since 4.1.1
     * @access public
     *
     * @param bool        $editable  Whether the quantity can be changed in the cart/checkout block.
     * @param \WC_Product $product   Product object.
     * @param array|null  $cart_item Cart item data, or null when the product is not in the cart.
     * @return bool Filtered editable flag.
     */
    public function lock_quantity_field_for_add_product_bundle_cart_checkout_block( $editable, $product, $cart_item ) {
        // A child line of a bundle this coupon added.
        if ( $this->_get_add_product_bundle_parent( $cart_item ) ) {
            return false;
        }

        // The container line itself: tracked by this coupon and holding bundled children.
        if (
            isset( $cart_item['acfw_add_product'] )
            && in_array( $cart_item['acfw_add_product'], \WC()->cart->applied_coupons, true )
            && ! empty( WC_Product_Bundles::get_bundled_children( $cart_item, \WC()->cart->get_cart_contents() ) )
        ) {
            return false;
        }

        return $editable;
    }

    /**
     * Hide remove item button from cart for "Add Products".
     *
     * @since 2.0
     * @access public
     *
     * @param string $remove_item_markup Remove item button markup.
     * @param string $cart_item_key    Cart item key.
     * @return string Filtered Remove item button markup.
     */
    public function hide_remove_item_button_from_cart_for_add_product( $remove_item_markup, $cart_item_key ) {
        $cart_items = \WC()->cart->get_cart();
        $cart_item  = isset( $cart_items[ $cart_item_key ] ) ? $cart_items[ $cart_item_key ] : array();

        return ! isset( $cart_item['acfw_add_product'] ) || ! in_array( $cart_item['acfw_add_product'], \WC()->cart->applied_coupons, true ) ? $remove_item_markup : '';
    }

    /**
     * Hide the remove item button of a bundled child line whose bundle was added by an
     * "Add Products" coupon.
     *
     * Only the bundle container carries the tracking meta, so the method above cannot reach the
     * child lines a bundle contributes. This covers them through the bundle relationship instead.
     *
     * Product Bundles already hides the remove link of a mandatory bundled item, so in practice
     * this only changes anything for a child the bundle allows the customer to drop. Leaving that
     * child's remove link rendered would invite a customer to dismantle a bundle the coupon added
     * while the bundle itself is locked.
     *
     * This lock is presentation only -- unlike the quantity lock, it is not re-enforced where the
     * cart accepts the change, so a request that skips the control (a classic `?remove_item=` link
     * or a Store API `remove-item` call) still removes the child. A plain "Add Products" line has
     * the same gap, so closing it belongs in one change that covers both, via
     * `woocommerce_remove_cart_item` and a Store API `remove-item` validation for tracked lines and
     * their children. The exposure is a customer dropping an item the coupon gave them for free.
     *
     * Registered after Product Bundles' own callback on this filter, which runs at priority 10 and
     * would otherwise restore the link it renders for such a child.
     *
     * @since 4.1.1
     * @access public
     *
     * @param string $remove_item_markup Remove item button markup.
     * @param string $cart_item_key      Cart item key.
     * @return string Filtered remove item button markup.
     */
    public function hide_remove_item_button_from_cart_for_add_product_bundle_child( $remove_item_markup, $cart_item_key ) {
        return $this->_get_add_product_bundle_parent( \WC()->cart->get_cart_item( $cart_item_key ) ) ? '' : $remove_item_markup;
    }

    /**
     * Display discounted price on cart price column.
     *
     * @since 1.0
     * @since 3.5.1 Add currency conversion filter for the normal price value.
     * @access public
     *
     * @param string $price_html Item price.
     * @param array  $item       Cart item data.
     * @return string Filtered item price.
     */
    public function display_discounted_price( $price_html, $item ) {
        if ( isset( $item['acfw_add_product'] ) ) {

            $new_price    = $this->_get_product_price_for_cart( $item['data'] );
            $normal_price = apply_filters( 'acfw_filter_amount', $item['acfw_add_product_price'] );

            // show price difference if new price is less than normal.
            if ( $new_price < $normal_price ) {
                $price_html = sprintf( '<del>%s</del> <span class="acfw-item-price">%s</span>', wc_price( $normal_price ), $price_html );
            }
        }

        return $price_html;
    }

    /**
     * Get the "Add Products" discount summary for the cart/checkout page.
     *
     * @since 3.5.9
     * @access public
     *
     * @param \WC_Coupon $coupon Coupon object.
     */
    public function get_add_products_discount_summary_for_coupon( $coupon ) {

        $is_coupon_amount_mode = $this->_is_coupon_amount_mode();

        $callback = function ( $c, $i ) use ( $coupon, $is_coupon_amount_mode ) {
            // Skip if the cart item doesn't have add products discount data.
            if ( ! isset( $i['acfw_add_product'] ) || $coupon->get_code() !== $i['acfw_add_product'] ) {
                return $c;
            }

            $template = '<li><span class="label">%s x %s:</span> <span class="discount">%s</span></li>';

            $value_bearing_lines = WC_Product_Bundles::get_value_bearing_lines( $i );

            if ( ! $this->_is_container_only_value_bearing( $value_bearing_lines, $i ) ) {
                // A bundle with a value-bearing child line (priced-individually/hybrid, or a
                // single priced-individually child among otherwise bundle-priced ones): report
                // the bundle's whole discount regardless of application mode, so both modes show
                // the same figure (contract A18 mode parity).
                $discount = $this->_calculate_bundle_add_product_discount_total( $i, $value_bearing_lines ) / max( 1, (int) $i['quantity'] );
            } elseif ( $is_coupon_amount_mode ) {
                // In "coupon" discount application mode report the amount actually attributed to
                // the coupon so the summary rows add up to the coupon line total.
                $discount = $this->_calculate_add_product_discount( $i );
            } else {
                $discount = ACFWF()->Helper_Functions->calculate_discount_by_type(
                    $i['acfw_add_product_discount_type'],
                    $i['acfw_add_product_discount_value'],
                    $i['acfw_add_product_price']
                );
            }

            // if discount is zero or negative (will set price higher than normal), then skip item in summary.
            if ( 1 > $discount ) {
                return $c;
            }

            $discount_total = wc_remove_number_precision( wc_add_number_precision( $discount ) * $i['quantity'] * -1 );
            $discount_total = apply_filters( 'acfwp_add_product_item_discount_summary_price', $discount_total );

            return $c . sprintf( $template, $i['data']->get_name(), $i['acfw_add_product_quantity'], wc_price( $discount_total ) );
        };

        // loop through each item in the cart and get the discount summary.
        $summary_html = array_reduce( \WC()->cart->get_cart_contents(), $callback, '' );

        return $summary_html;
    }

    /**
     * Display BOGO discounts summary on the coupons cart total row.
     *
     * @since 1.0
     * @access public
     *
     * @param string     $coupon_html          Coupon row html.
     * @param \WC_Coupon $coupon               Coupon object.
     * @param string     $discount_amount_html Discount amount html.
     * @return string Filtered Coupon row html.
     */
    public function display_add_products_discount_summary( $coupon_html, $coupon, $discount_amount_html ) {
        do_action( 'acfwp_before_display_add_products_discount_summary' );

        $summary_html = $this->get_add_products_discount_summary_for_coupon( $coupon );

        if ( $summary_html ) {

            $amount = (float) \WC()->cart->get_coupon_discount_amount( $coupon->get_code(), \WC()->cart->display_cart_ex_tax );
            if ( 0.0 === $amount ) {
                $coupon_html = str_replace( $discount_amount_html, '', $coupon_html );
            }

            $coupon_html .= sprintf( '<ul class="acfw-add-products-summary %s-add-products-summary" style="margin: 10px;">%s</ul>', $coupon->get_code(), $summary_html );
        }

        do_action( 'acfwp_after_display_add_products_discount_summary' );

        return $coupon_html;
    }

    /**
     * Append the add products discount summary to the cart and checkout block.
     *
     * @since 3.5.9
     * @access public
     *
     * @param string $summary Cart/checkout summary.
     * @param string $coupon  Coupon code.
     * @return string Filtered cart/checkout summary.
     */
    public function append_add_products_discount_summary_to_cart_checkout_block( $summary, $coupon ) {
        $summary .= $this->get_add_products_discount_summary_for_coupon( $coupon );
        return $summary;
    }

    /**
     * Check each "Add Products" coupon validity everytime cart totals is calculated.
     *
     * @since 2.0
     * @since 2.4.2 Changed function to only remove items that are not eligible for discounts anymore.
     * @access public
     */
    public function check_add_products_on_calculate_totals() {
        // prevent infinite loop.
        remove_action( 'woocommerce_before_calculate_totals', array( $this, 'check_add_products_on_calculate_totals' ), 19 );

        $applied_coupons = \WC()->cart->get_applied_coupons();

        // remove all free products.
        foreach ( \WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
            if ( isset( $cart_item['acfw_add_product'] ) && ! in_array( $cart_item['acfw_add_product'], $applied_coupons, true ) ) {
                \WC()->cart->remove_cart_item( $cart_item_key );
            }
        }

        // re add hook.
        add_action( 'woocommerce_before_calculate_totals', array( $this, 'check_add_products_on_calculate_totals' ), 19 );
    }

    /**
     * Sanitize product data.
     *
     * @since 2.0
     * @access private
     *
     * @param array $data Product data.
     * @return array Sanitized product data.
     */
    private function _sanitize_products_data( $data ) {
        $sanitized = array();

        if ( 'empty' !== $data && is_array( $data ) && ! empty( $data ) ) {

            foreach ( $data as $key => $row ) {

                if ( ! isset( $row['product_id'] ) || ! isset( $row['quantity'] ) ) {
                    continue;
                }

                $sanitized[ $key ] = array(
                    'product_id'     => intval( $row['product_id'] ),
                    'quantity'       => intval( $row['quantity'] ),
                    'product_label'  => sanitize_text_field( $row['product_label'] ),
                    'discount_type'  => sanitize_text_field( $row['discount_type'] ),
                    'discount_value' => (float) wc_format_decimal( $row['discount_value'] ),
                );
            }
        }

        return apply_filters( 'acfwp_sanitize_add_products_data', $sanitized );
    }

    /**
     * Get product price for cart display.
     *
     * @since 2.6
     * @access private
     *
     * @param WC_Product $product Product object.
     * @return float Product price for cart display.
     */
    private function _get_product_price_for_cart( $product ) {
        if ( \WC()->cart->display_prices_including_tax() ) {
            $product_price = wc_get_price_including_tax( $product );
        } else {
            $product_price = wc_get_price_excluding_tax( $product );
        }

        return $product_price;
    }

    /*
    |--------------------------------------------------------------------------
    | Admin related
    |--------------------------------------------------------------------------
     */

    /**
     * Save bogo discounts to order.
     *
     * @since 3.3.2
     * @access public
     *
     * @param int      $order_id    Order id.
     * @param array    $posted_data Order posted data.
     * @param WC_Order $order       Order object.
     */
    public function save_add_to_cart_discounts_to_coupon_order_meta( $order_id, $posted_data, $order ) {
        // In "coupon" discount application mode the Add Products discount is already part of
        // the native order coupon line discount. Skip the extra meta so downstream consumers
        // (edit order coupon value display, extra discount totals) don't count it twice.
        if ( $this->_is_coupon_amount_mode() ) {
            return;
        }

        $coupon_discounts = array();

        foreach ( \WC()->cart->get_cart() as $cart_item ) {

            // skip if product item doesn't have add products discount data.
            if ( ! isset( $cart_item['acfw_add_product'] ) ) {
                continue;
            }

            $coupon_code = $cart_item['acfw_add_product'];

            // create coupon discounts total counter if not yet set.
            if ( ! isset( $coupon_discounts[ $coupon_code ] ) ) {
                $coupon_discounts[ $coupon_code ] = 0;
            }

            // append discount value to the total discounts calculated per coupon.
            $coupon_discounts[ $coupon_code ] += \ACFWF()->Helper_Functions->calculate_discount_by_type(
                $cart_item['acfw_add_product_discount_type'],
                $cart_item['acfw_add_product_discount_value'],
                $cart_item['acfw_add_product_price']
            );
        }

        $coupon_items = $order->get_items( 'coupon' );

        foreach ( $coupon_items as $coupon_item ) {

            $coupon_code          = $coupon_item->get_code();
            $add_product_discount = isset( $coupon_discounts[ $coupon_code ] ) ? $coupon_discounts[ $coupon_code ] : null;

            // skip if coupon has no add products discount.
            if ( is_null( $add_product_discount ) ) {
                continue;
            }

            // save Add Products discount to the coupon line item meta.
            $coupon_item->update_meta_data( $this->_constants->ORDER_COUPON_ADD_PRODUCTS_DISCOUNT, $add_product_discount );
            $coupon_item->save_meta_data();
        }
    }

    /**
     * Append Add Products discount to the coupon value popup on the edit order page.
     *
     * @since 3.3.2
     * @access public
     *
     * @param string        $value      Discount value.
     * @param WC_Order_Item $order_item Order item object.
     * @return string
     */
    public function append_add_products_discount_to_edit_order_coupon_value( $value, $order_item ) {
        if ( is_admin() && isset( $_GET['post'] ) && $order_item instanceof \WC_Order_Item_Coupon ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $discount              = (float) $value;
            $add_products_discount = (float) $order_item->get_meta( $this->_constants->ORDER_COUPON_ADD_PRODUCTS_DISCOUNT );

            return (string) $discount + $add_products_discount;
        }

        return $value;
    }

    /*
    |--------------------------------------------------------------------------
    | AJAX functions
    |--------------------------------------------------------------------------
     */

    /**
     * AJAX Save "Add Products" data.
     *
     * @since 2.0
     * @access public
     */
    public function ajax_save_add_products_data() {
        $nonce = sanitize_key( $_POST['nonce'] ?? '' );
        if ( ! defined( 'DOING_AJAX' ) || ! DOING_AJAX ) {
            $response = array(
                'status'    => 'fail',
                'error_msg' => __( 'Invalid AJAX call', 'advanced-coupons-for-woocommerce' ),
            );
        } elseif ( ! current_user_can( apply_filters( 'acfw_ajax_save_bogo_deals', 'manage_woocommerce' ) )
            || ! $nonce
            || ! wp_verify_nonce( $nonce, 'acfw_save_add_products_data' )
        ) {
            $response = array(
                'status'    => 'fail',
                'error_msg' => __( 'You are not allowed to do this', 'advanced-coupons-for-woocommerce' ),
            );
        } elseif ( ! isset( $_POST['coupon_id'] ) || ! isset( $_POST['products'] ) || empty( $_POST['products'] ) ) {
            $response = array(
                'status'    => 'fail',
                'error_msg' => __( 'Missing required post data', 'advanced-coupons-for-woocommerce' ),
            );
        } else {

            // prepare bogo deals data.
            $coupon_id             = intval( $_POST['coupon_id'] );
            $products_data         = $this->_sanitize_products_data( $_POST['products'] ); // phpcs:ignore
            $add_before_conditions = isset( $_POST['add_before_conditions'] ) ? (bool) $_POST['add_before_conditions'] : false;

            update_post_meta( $coupon_id, $this->_constants->META_PREFIX . 'add_before_conditions', $add_before_conditions );

            // save bogo deals.
            $save_check = update_post_meta( $coupon_id, $this->_constants->META_PREFIX . 'add_products_data', $products_data );

            if ( $save_check ) {
                $response = array(
                    'status'  => 'success',
                    'message' => __( '"Add Products" data has been saved successfully!', 'advanced-coupons-for-woocommerce' ),
                );
            } else {
                $response = array( 'status' => 'fail' );
            }
        }

        @header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) ); // phpcs:ignore
        echo wp_json_encode( $response );
        wp_die();
    }

    /**
     * AJAX clear "Add Products" data.
     *
     * @since 2.0
     * @access public
     */
    public function ajax_clear_add_products_data() {
        $nonce = sanitize_key( $_POST['_wpnonce'] ?? '' );
        if ( ! defined( 'DOING_AJAX' ) || ! DOING_AJAX ) {
            $response = array(
                'status'    => 'fail',
                'error_msg' => __( 'Invalid AJAX call', 'advanced-coupons-for-woocommerce' ),
            );
        } elseif ( ! $nonce || ! wp_verify_nonce( $nonce, 'acfw_clear_add_products_data' ) || ! current_user_can( apply_filters( 'acfw_ajax_clear_add_products_data', 'manage_woocommerce' ) ) ) {
            $response = array(
                'status'    => 'fail',
                'error_msg' => __( 'You are not allowed to do this', 'advanced-coupons-for-woocommerce' ),
            );
        } elseif ( ! isset( $_POST['coupon_id'] ) ) {
            $response = array(
                'status'    => 'fail',
                'error_msg' => __( 'Missing required post data', 'advanced-coupons-for-woocommerce' ),
            );
        } else {

            $coupon_id  = intval( $_POST['coupon_id'] );
            $save_check = update_post_meta( $coupon_id, $this->_constants->META_PREFIX . 'add_products_data', array() );

            $add_before_conditions = isset( $_POST['add_before_conditions'] ) ? (bool) $_POST['add_before_conditions'] : false;
            update_post_meta( $coupon_id, $this->_constants->META_PREFIX . 'add_before_conditions', $add_before_conditions );

            // make sure old 'add free products' property is also cleared.
            update_post_meta( $coupon_id, $this->_constants->META_PREFIX . 'add_free_products', array() );

            if ( $save_check ) {
                $response = array(
                    'status'  => 'success',
                    'message' => __( '"Add Products" data has been cleared successfully!', 'advanced-coupons-for-woocommerce' ),
                );
            } else {
                $response = array(
                    'status'    => 'fail',
                    'error_msg' => __( 'Failed on clearing or there were no changes to save.', 'advanced-coupons-for-woocommerce' ),
                );
            }
        }

        @header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) ); // phpcs:ignore
        echo wp_json_encode( $response );
        wp_die();
    }

    /*
    |--------------------------------------------------------------------------
    | Fulfill implemented interface contracts
    |--------------------------------------------------------------------------
     */

    /**
     * Execute codes that needs to run plugin activation.
     *
     * @since 2.0
     * @access public
     * @implements ACFWP\Interfaces\Initializable_Interface
     */
    public function initialize() {
        if ( ! \ACFWF()->Helper_Functions->is_module( Plugin_Constants::ADD_PRODUCTS_MODULE ) ) {
            return;
        }

        add_action( 'wp_ajax_acfw_save_add_products_data', array( $this, 'ajax_save_add_products_data' ) );
        add_action( 'wp_ajax_acfw_clear_add_products_data', array( $this, 'ajax_clear_add_products_data' ) );
        add_action( 'wp_ajax_' . self::E_PRODUCT_SEARCH_ACTION, array( \ACFWF()->Edit_Coupon, 'ajax_search_products' ) );
    }

    /**
     * Execute Add_Products class.
     *
     * @since 2.0
     * @access public
     * @inherit ACFWP\Interfaces\Model_Interface
     */
    public function run() {
        if ( ! \ACFWF()->Helper_Functions->is_module( Plugin_Constants::ADD_PRODUCTS_MODULE ) ) {
            return;
        }

        // Add products before cart condition.
        add_action( 'wp_loaded', array( $this, 'trigger_add_products_before_cart_condition' ), 10 );
        add_action( 'acfw_before_apply_coupon', array( $this, 'add_products_before_cart_condition' ) ); // URL Coupons support.
        add_action( 'rest_pre_dispatch', array( $this, 'set_apply_coupon_store_api_rest_request_data' ), 10, 3 ); // Cart and checkout blocks support.
        add_action( 'woocommerce_coupon_loaded', array( $this, 'trigger_add_products_before_cart_condtion_via_store_api' ) ); // Cart and checkout blocks support.

        add_action( 'woocommerce_applied_coupon', array( $this, 'apply_coupon_add_products_to_cart' ) );
        add_action( 'woocommerce_removed_coupon', array( $this, 'remove_coupon_add_product_from_cart' ) );
        add_action( 'woocommerce_before_calculate_totals', array( $this, 'check_add_products_on_calculate_totals' ), 19 );
        add_action( 'woocommerce_before_calculate_totals', array( $this, 'update_add_products_cart_item_price' ), 20 );
        add_filter( 'woocommerce_update_cart_validation', array( $this, 'prevent_quantity_update_for_add_products' ), 10, 4 );
        add_filter( 'woocommerce_cart_item_quantity', array( $this, 'lock_quantity_field_for_add_product' ), 10, 3 );
        add_filter( 'woocommerce_store_api_product_quantity_minimum', array( $this, 'lock_quantity_field_for_add_product_cart_checkout_block' ), 10, 3 );
        add_filter( 'woocommerce_store_api_product_quantity_maximum', array( $this, 'lock_quantity_field_for_add_product_cart_checkout_block' ), 10, 3 );
        add_filter( 'woocommerce_cart_item_remove_link', array( $this, 'hide_remove_item_button_from_cart_for_add_product' ), 10, 2 );

        // The bundle aware counterparts run at priority 20 on the two classic cart filters because
        // Product Bundles registers its own callbacks there at priority 10, after this plugin, and
        // would otherwise overwrite the lock with the quantity input and remove link it renders for
        // a bundled child.
        add_filter( 'woocommerce_cart_item_quantity', array( $this, 'lock_quantity_field_for_add_product_bundle_child' ), 20, 3 );
        add_filter( 'woocommerce_cart_item_remove_link', array( $this, 'hide_remove_item_button_from_cart_for_add_product_bundle_child' ), 20, 2 );
        add_filter( 'woocommerce_store_api_product_quantity_editable', array( $this, 'lock_quantity_field_for_add_product_bundle_cart_checkout_block' ), 10, 3 );
        add_filter( 'woocommerce_bundle_is_editable_in_cart', array( $this, 'lock_bundle_editing_for_add_product' ), 10, 3 );
        add_filter( 'woocommerce_cart_item_price', array( $this, 'display_discounted_price' ), 10, 2 );
        add_filter( 'woocommerce_cart_totals_coupon_html', array( $this, 'display_add_products_discount_summary' ), 10, 3 );
        add_filter( 'acfwf_cart_checkout_block_coupon_summary', array( $this, 'append_add_products_discount_summary_to_cart_checkout_block' ), 10, 2 );
        add_action( 'woocommerce_checkout_order_processed', array( $this, 'save_add_to_cart_discounts_to_coupon_order_meta' ), 10, 3 );
        add_filter( 'woocommerce_order_item_get_discount', array( $this, 'append_add_products_discount_to_edit_order_coupon_value' ), 10, 2 );
        // "Coupon amount" discount application mode: deliver Add Products discounts through
        // the coupon amount (free plugin discount application engine).
        add_filter( 'acfw_coupon_amount_total_contributions', array( $this, 'register_coupon_amount_contributions' ), 10, 2 );
    }
}
