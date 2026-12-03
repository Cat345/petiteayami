<?php
namespace ACFWP\Models;

use ACFWP\Abstracts\Abstract_Main_Plugin_Class;
use ACFWP\Abstracts\Base_Model;
use ACFWP\Helpers\Helper_Functions;
use ACFWP\Helpers\Plugin_Constants;
use ACFWP\Interfaces\Initiable_Interface;
use ACFWP\Interfaces\Model_Interface;
use ACFWF\Models\Objects\Store_Credit_Entry;
use Automattic\WooCommerce\Utilities\NumberUtil;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Model that houses the logic for applying store credits on the WooCommerce order pay page.
 * This allows customers to pay manually created (pending) orders using store credits.
 *
 * @since 4.0.7
 */
class Order_Pay extends Base_Model implements Model_Interface, Initiable_Interface {
    /*
    |--------------------------------------------------------------------------
    | Class Properties
    |--------------------------------------------------------------------------
     */

    /**
     * Property that houses the model name to be used when calling publicly.
     *
     * @since 4.0.7
     * @access private
     * @var string
     */
    private $_model_name = 'Store_Credits_Order_Pay';

    /*
    |--------------------------------------------------------------------------
    | Class Methods
    |--------------------------------------------------------------------------
     */

    /**
     * Class constructor.
     *
     * @since 4.0.7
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
    | Feature implementation.
    |--------------------------------------------------------------------------
     */

    /**
     * Check if store credits are allowed on the order pay page for the given order.
     *
     * @since 4.0.7
     * @access public
     *
     * @param \WC_Order $order Order object.
     * @return bool True if allowed, false otherwise.
     */
    public function is_allowed_on_order_pay_page( ?\WC_Order $order ) {
        if ( ! is_user_logged_in() || ! is_checkout_pay_page() ) {
            return false;
        }

        if ( 'yes' !== get_option( \ACFWF()->Plugin_Constants::DISPLAY_STORE_CREDITS_REDEEM_FORM, 'yes' ) ) {
            return false;
        }

        if ( ! $order instanceof \WC_Order ) {
            return false;
        }

        // Order must belong to the current user.
        if ( (int) $order->get_customer_id() !== get_current_user_id() ) {
            return false;
        }

        // Order must still need payment.
        if ( ! $order->needs_payment() ) {
            return false;
        }

        // Respect the "hide when zero balance" setting.
        if ( 'yes' === get_option( \ACFWF()->Plugin_Constants::STORE_CREDITS_HIDE_CHECKOUT_ZERO_BALANCE, 'no' ) &&
            \ACFWF()->Store_Credits_Calculate->get_customer_balance( get_current_user_id() ) <= 0 ) {
            return false;
        }

        return apply_filters( 'acfw_is_allow_store_credits_order_pay', true, $order );
    }

    /**
     * Display the store credits UI on the WooCommerce order pay page.
     * Hooked to `woocommerce_pay_order_before_payment`.
     *
     * @since 4.0.7
     * @access public
     */
    public function display_store_credits_on_order_pay_page() {
        $order_id = absint( get_query_var( 'order-pay', 0 ) );
        $order    = wc_get_order( $order_id );
        $order    = $order ? $order : null;

        if ( ! $this->is_allowed_on_order_pay_page( $order ) ) {
            return;
        }

        $sc_data = $order->get_meta( \ACFWF()->Plugin_Constants::STORE_CREDITS_ORDER_PAID, true );

        // If store credits are already applied, show the "applied" state with a remove option.
        if ( is_array( $sc_data ) && ! empty( $sc_data ) ) {
            $this->_helper_functions->load_template(
                'order-pay-applied.php',
                array(
                    'sc_data' => $sc_data,
                    'order'   => $order,
                )
            );
            return;
        }

        // Render the store credits label and form directly without accordion wrapper.
        $labels       = \ACFWF()->Checkout->get_store_credits_redeem_form_labels();
        $user_balance = apply_filters( 'acfw_filter_amount', \ACFWF()->Store_Credits_Calculate->get_customer_balance( get_current_user_id() ) );

        echo '<h3 class="acfw-store-credits-order-pay-title">' . esc_html__( 'Pay with store credits?', 'advanced-coupons-for-woocommerce' ) . '</h3>';

        \ACFWF()->Helper_Functions->load_template(
            'acfw-store-credits/accordion.php',
            array(
                'user_balance' => $user_balance,
                'labels'       => $labels,
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | AJAX handlers.
    |--------------------------------------------------------------------------
     */

    /**
     * AJAX handler: apply or remove store credits on the order pay page.
     *
     * POST params:
     *   - wpnonce  : nonce for `acfwp_store_credits_order_pay`
     *   - order_id : the order to apply credits to
     *   - amount   : credits amount to apply (0 = remove)
     *
     * @since 4.0.7
     * @since 4.1.1 Round the charged amount to the price decimals after every clamp, so the ledger
     *              never holds a figure the currency cannot pay out (#1672).
     * @access public
     */
    public function ajax_apply_store_credits_to_order() {
        $nonce    = isset( $_POST['wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['wpnonce'] ) ) : '';
        $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
        $amount   = isset( $_POST['amount'] ) ? floatval( wp_unslash( $_POST['amount'] ) ) : 0;

        if ( ! defined( 'DOING_AJAX' ) || ! DOING_AJAX ) {
            wp_die();
        }

        if ( ! is_user_logged_in() ) {
            wp_send_json(
                array(
                    'status'    => 'fail',
                    'error_msg' => __( 'You must be logged in to apply store credits.', 'advanced-coupons-for-woocommerce' ),
                )
            );
        }

        if ( ! wp_verify_nonce( $nonce, 'acfwp_store_credits_order_pay' ) ) {
            wp_send_json(
                array(
                    'status'    => 'fail',
                    'error_msg' => __( 'You are not allowed to do this.', 'advanced-coupons-for-woocommerce' ),
                )
            );
        }

        $order = wc_get_order( $order_id );

        if ( ! $order instanceof \WC_Order ) {
            wp_send_json(
                array(
                    'status'    => 'fail',
                    'error_msg' => __( 'Invalid order.', 'advanced-coupons-for-woocommerce' ),
                )
            );
        }

        if ( (int) $order->get_customer_id() !== get_current_user_id() ) {
            wp_send_json(
                array(
                    'status'    => 'fail',
                    'error_msg' => __( 'Invalid order.', 'advanced-coupons-for-woocommerce' ),
                )
            );
        }

        if ( ! $order->needs_payment() ) {
            wp_send_json(
                array(
                    'status'    => 'fail',
                    'error_msg' => __( 'This order does not need payment.', 'advanced-coupons-for-woocommerce' ),
                )
            );
        }

        // Remove any previously applied store credits from this order first.
        $this->_remove_store_credits_from_order( $order );

        if ( $amount <= 0 ) {
            wc_add_notice( __( 'Store credit has been removed.', 'advanced-coupons-for-woocommerce' ) );
            wp_send_json(
                array(
                    'status'  => 'success',
                    'message' => __( 'Store credit has been removed.', 'advanced-coupons-for-woocommerce' ),
                )
            );
        }

        // Round the amount to the correct number of decimals.
        $amount  = NumberUtil::round( $amount, wc_get_price_decimals() );
        $balance = apply_filters( 'acfw_filter_amount', \ACFWF()->Store_Credits_Calculate->get_customer_balance( get_current_user_id() ) );

        if ( $amount > $balance ) {
            wp_send_json(
                array(
                    'status'    => 'fail',
                    'error_msg' => __( 'The provided amount is invalid or the store credits balance is insufficient.', 'advanced-coupons-for-woocommerce' ),
                )
            );
        }

        // Recalculate to get the clean order total (no SC deduction).
        $order->calculate_totals();
        $order_total = floatval( $order->get_total() );
        $amount      = min( $amount, $order_total );

        // Apply maximum percentage of store credits redemption allowed per order.
        // Uses the same option as the checkout flow (MAX_STORE_CREDITS_AMOUNT_REDEEM, default 100%).
        $max_redeemable = is_callable( array( \ACFWP()->Store_Credits, 'calculate_max_points_redeemable' ) )
            ? \ACFWP()->Store_Credits->calculate_max_points_redeemable( $order_total )
            : $order_total;
        if ( $amount > $max_redeemable ) {
            $amount = $max_redeemable;
        }

        // Apply minimum order total constraint.
        $min_order_total_allowed = floatval( get_option( \ACFWF()->Plugin_Constants::STORE_CREDIT_MIN_ORDER_TOTAL_ALLOWED, 0 ) );
        if ( ( $order_total - $amount ) < $min_order_total_allowed ) {
            $amount = $order_total - $min_order_total_allowed;
        }

        // The clamps above can hand back more decimals than the currency is paid in: the maximum
        // percentage is a plain multiplication of the order total, so a 33% cap on a $150.01 order
        // yields $49.5033. Charging that writes a ledger entry no sum of the order's credit can
        // match, because every reader of that ledger rounds to the price decimals - which leaves
        // the removal below reading a shortfall on an order that was never refunded. Bring it back
        // to the currency's own scale now that every clamp has run.
        //
        // Taken DOWN rather than to the nearest unit, so the rounding can only ever relax a clamp
        // and never breach it: rounding $35.0175 (a 35% cap on a $100.05 order) up to $35.02 would
        // redeem 35.002% of the order, a shade over the configured maximum. Scaling through
        // WooCommerce's own precision helpers rather than multiplying here keeps the floor off the
        // wrong side of a binary fraction ($1.15 * 100 is 114.999... in floating point).
        $amount = wc_remove_number_precision( floor( wc_add_number_precision( $amount ) ) );

        if ( $amount <= 0 ) {
            wp_send_json(
                array(
                    'status'    => 'fail',
                    'error_msg' => __( 'The store credits amount is invalid.', 'advanced-coupons-for-woocommerce' ),
                )
            );
        }

        $raw_amount = apply_filters( 'acfw_filter_amount', $amount, true );

        // Save the store credits data as order meta.
        $meta_data = array(
            'amount'     => $amount,
            'raw_amount' => $raw_amount,
            'cart_total' => $order_total,
            'currency'   => $order->get_currency(),
        );

        $order->update_meta_data( \ACFWF()->Plugin_Constants::STORE_CREDITS_ORDER_PAID, $meta_data );
        $order->save_meta_data();

        // Recalculate order totals; this triggers `deduct_store_credits_discount_from_order_total`
        // (hooked in the free plugin) which deducts the SC amount from the order discount and total.
        $order->calculate_totals( true );

        // Create a store credit decrease entry to record the deduction.
        if ( is_callable( array( \ACFWF()->Store_Credits_Checkout, 'create_discount_store_credit_entry' ) ) ) {
            \ACFWF()->Store_Credits_Checkout->create_discount_store_credit_entry( $raw_amount, $order );
        }

        // Refresh the cached balance.
        \ACFWF()->Store_Credits_Calculate->get_customer_balance( get_current_user_id(), true );

        // When store credits cover the full order amount the total becomes $0.
        // WooCommerce's needs_payment() returns false for zero-total orders, so reloading
        // the order pay page would show an error. Instead, mark the order as paid and
        // redirect to the thank-you page.
        $order = wc_get_order( $order_id );
        if ( (float) $order->get_total() <= 0.0 ) {
            $order->payment_complete();
            wp_send_json(
                array(
                    'status'       => 'success',
                    'message'      => __( 'Store credit was applied successfully.', 'advanced-coupons-for-woocommerce' ),
                    'redirect_url' => $order->get_checkout_order_received_url(),
                )
            );
        }

        wc_add_notice( __( 'Store credit was applied successfully.', 'advanced-coupons-for-woocommerce' ) );

        wp_send_json(
            array(
                'status'  => 'success',
                'message' => __( 'Store credit was applied successfully.', 'advanced-coupons-for-woocommerce' ),
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Utility methods.
    |--------------------------------------------------------------------------
     */

    /**
     * Remove any previously applied store credits from an order.
     * Restores the user's balance and recalculates order totals.
     *
     * @since 4.0.7
     * @since 4.1.1 Cap the returned credit at the order's net store credits discount, counting
     *              both carriers an order can hold, and take off the store credit coupon carrier
     *              as well as the payment meta (#1672).
     * @access private
     *
     * @param \WC_Order $order Order object.
     */
    private function _remove_store_credits_from_order( \WC_Order $order ) {
        $sc_data     = $order->get_meta( \ACFWF()->Plugin_Constants::STORE_CREDITS_ORDER_PAID, true );
        $coupon_code = \ACFWF()->Store_Credits_Checkout->get_store_credit_coupon_code();
        $coupon_item = \ACFWF()->Helper_Functions->get_order_applied_coupon_item_by_code( $coupon_code, $order );
        $has_meta    = is_array( $sc_data ) && ! empty( $sc_data );

        // The discount reaches an order by either of two carriers: the "after tax" apply type
        // writes the payment meta, the "before tax" one applies a store credit coupon. An order
        // that checked out before tax and then came back here to be paid carries only the coupon,
        // so keying off the meta alone left that discount in place and let the apply below put a
        // second one on top of it.
        if ( ! $has_meta && ! $coupon_item instanceof \WC_Order_Item_Coupon ) {
            return;
        }

        // The order's own raw_amount covers this apply alone and takes no account of credit the
        // order has already handed back, so returning it outright pays a refunded discount out a
        // second time. The free plugin's helper caps it at the order's net store credits discount,
        // which is the same figure its own admin order path returns. Read it before anything is
        // taken off the order: the entry written further down is part of the net it reads.
        //
        // Both carriers are counted, because the removal below takes both off. An order that
        // checked out before tax and then had credit applied again on this page while an earlier
        // release was installed holds the coupon and the payment meta at once, and capping on one
        // carrier's record alone would give back one discount while two leave the order. When
        // neither carrier records a raw amount - an order written by an older version - nothing is
        // handed to the helper, so it falls back to the ledger as it does for its other callers.
        $raw_amount = $has_meta ? floatval( $sc_data['raw_amount'] ?? 0 ) : 0.0;
        $has_raw    = $has_meta && isset( $sc_data['raw_amount'] );

        if ( $coupon_item instanceof \WC_Order_Item_Coupon ) {
            $coupon_data = $coupon_item->get_meta( \ACFWF()->Plugin_Constants::STORE_CREDITS_ORDER_COUPON_META, true );

            if ( is_array( $coupon_data ) && isset( $coupon_data['raw_amount'] ) ) {
                $raw_amount += floatval( $coupon_data['raw_amount'] );
                $has_raw     = true;
            }
        }

        // Brought to the ledger's own scale before it is compared with anything. The net the cap
        // reads is rounded to the price decimals, while a record can carry whatever the apply or a
        // currency conversion left on it - an order written before the apply rounded, or one whose
        // amount came back from a converter with more decimals than the currency has. Left as
        // stored, such a record sits a sliver above every figure derived from the ledger, and the
        // cap note below reads that sliver as credit the order had already been refunded. The free
        // plugin rounds the stored figure for this same reason before its own comparisons.
        $raw_amount = (float) NumberUtil::round( $raw_amount, wc_get_price_decimals() );

        $amount = (float) \ACFWF()->Store_Credits_Checkout->get_store_credits_returned_on_removal(
            $order,
            $has_raw ? array( 'raw_amount' => $raw_amount ) : false
        );

        // Take off both carriers so the recalculation below skips the deduction whichever one the
        // order was holding.
        $order->delete_meta_data( \ACFWF()->Plugin_Constants::STORE_CREDITS_ORDER_PAID );
        $order->delete_meta_data( \ACFWF()->Plugin_Constants::STORE_CREDITS_VERSION );
        $order->save_meta_data();

        if ( $coupon_item instanceof \WC_Order_Item_Coupon ) {
            $order->remove_coupon( $coupon_code );
        }

        // Recalculate totals without the store credit deduction.
        $order->calculate_totals( true );
        $order->save();

        // An order whose discount was fully refunded has nothing left to give back, and that
        // writes no entry at all rather than a zero-value one. Precision-scaling the comparison
        // mirrors the free plugin's own guard, so a sub-unit residue cannot mint a row on a
        // zero-decimal currency either.
        $scaled_amount = wc_add_number_precision( $amount );

        if ( 0 < $scaled_amount ) {
            $store_credit_entry = new Store_Credit_Entry();
            $store_credit_entry->set_prop( 'amount', $amount );
            $store_credit_entry->set_prop( 'user_id', $order->get_customer_id() );
            $store_credit_entry->set_prop( 'object_id', $order->get_id() );
            $store_credit_entry->set_prop( 'type', 'increase' );
            $store_credit_entry->set_prop( 'action', 'cancelled_order' );
            $store_credit_entry->save();

            \ACFWF()->Store_Credits_Calculate->get_customer_balance( $order->get_customer_id(), true );
        }

        // The cap is worth a trace whenever it bit: the customer gets back less than the order
        // meta records, and without a note there is nothing for support to read the difference
        // from - neither here nor on an order whose ledger is missing its discount entry.
        //
        // Both sides are on the currency's scale by the time they get here - the recorded figure
        // was rounded to it above - and the comparison itself runs in whole units, so no float
        // remainder can open a difference the order's own figures do not have.
        if ( $scaled_amount < wc_add_number_precision( $raw_amount ) ) {
            // Both figures are site currency, which is what the ledger holds, so the note is left
            // to format in the site currency rather than the order's. The fully refunded case gets
            // its own wording: "returned $0.00" reads like a failure rather than the right answer.
            $note = 0 < $scaled_amount
                ? sprintf(
                    /* Translators: 1: credit returned, 2: amount recorded on the order. */
                    __( 'Store credits: returned %1$s of the %2$s recorded on this order. The remainder had already been refunded.', 'advanced-coupons-for-woocommerce' ),
                    \ACFWF()->Helper_Functions->api_wc_price( $amount ),
                    \ACFWF()->Helper_Functions->api_wc_price( $raw_amount )
                )
                : sprintf(
                    /* Translators: %s: amount recorded on the order. */
                    __( 'Store credits: returned nothing. The %s recorded on this order had already been refunded in full.', 'advanced-coupons-for-woocommerce' ),
                    \ACFWF()->Helper_Functions->api_wc_price( $raw_amount )
                );

            $order->add_order_note( $note );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fulfill implemented interface contracts.
    |--------------------------------------------------------------------------
     */

    /**
     * Execute initialisation code that needs to run on plugin activation.
     *
     * @since 4.0.7
     * @access public
     * @implements ACFWP\Interfaces\Initiable_Interface
     */
    public function initialize() {
        if ( ! \ACFWF()->Helper_Functions->is_module( \ACFWF()->Plugin_Constants::STORE_CREDITS_MODULE ) ) {
            return;
        }

        add_action( 'wp_ajax_acfwp_apply_store_credits_order_pay', array( $this, 'ajax_apply_store_credits_to_order' ) );
    }

    /**
     * Execute Order_Pay class.
     *
     * @since 4.0.7
     * @access public
     * @inherit ACFWP\Interfaces\Model_Interface
     */
    public function run() {
        if ( ! \ACFWF()->Helper_Functions->is_module( \ACFWF()->Plugin_Constants::STORE_CREDITS_MODULE ) ) {
            return;
        }

        add_action( 'woocommerce_pay_order_before_payment', array( $this, 'display_store_credits_on_order_pay_page' ) );
    }
}
