<?php
namespace ACFWP\Models;

use ACFWP\Abstracts\Abstract_Main_Plugin_Class;

use ACFWP\Abstracts\Base_Model;
use ACFWP\Interfaces\Model_Interface;
use ACFWP\Interfaces\Initiable_Interface;
use ACFWP\Interfaces\Activatable_Interface;
use ACFWP\Interfaces\Deactivatable_Interface;

use ACFWP\Models\Objects\Advanced_Coupon;


use ACFWP\Helpers\Plugin_Constants;
use ACFWP\Helpers\Helper_Functions;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
exit;
}

/**
 * Model that houses the logic of the Usage Limits module.
 * Public Model.
 *
 * @since 2.0
 */
class Usage_Limits extends Base_Model implements Model_Interface, Initiable_Interface, Activatable_Interface, Deactivatable_Interface {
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
     * Get coupons that needs to reset usage limits.
     *
     * @since 2.0
     * @access private
     *
     * @return array List of coupons ids.
     */
    private function _get_coupons_with_usage_limit_reset() {

        global $wpdb;

        $timezone   = new \DateTimeZone( $this->_helper_functions->get_site_current_timezone() );
        $today      = new \Datetime( 'now', $timezone );
        $nowstamp   = $today->getTimestamp();
        $expire_key = $this->_constants->META_PREFIX . 'usage_limit_reset_time';

        return $wpdb->get_col(
            $wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} AS p
                    INNER JOIN {$wpdb->postmeta} AS expire ON ( p.ID = expire.post_id AND expire.meta_key = %s )
                    WHERE p.post_type = 'shop_coupon'
                        AND expire.meta_value != ''
                        AND expire.meta_value <= %d
                ",
                $expire_key,
                $nowstamp
            )
        );
    }

    /**
     * Reset usage limit for coupons.
     *
     * @since 2.0
     * @access public
     *
     * @return int Number of coupons which usage limit was reset.
     */
    public function cron_reset_coupons_usage_limit() {

        if ( ! \ACFWF()->Helper_Functions->is_module( Plugin_Constants::USAGE_LIMITS_MODULE ) ) {
            return;
        }

        $coupon_ids = $this->_get_coupons_with_usage_limit_reset();

        if ( ! is_array( $coupon_ids ) || empty( $coupon_ids ) ) {
            return;
        }

        foreach ( $coupon_ids as $coupon_id ) {

            $coupon_id = absint( $coupon_id );
            $this->_reset_coupon_usage_count( $coupon_id );
            $this->set_coupon_usage_limit_reset_time( $coupon_id );
        }

        return count( $coupon_ids );
    }

    /**
     * Reset coupon usage count.
     *
     * @since 2.0
     * @access private
     *
     * @param int $coupon_id Coupon ID.
     */
    private function _reset_coupon_usage_count( $coupon_id ) {

        update_post_meta( $coupon_id, 'usage_count', 0 );
        delete_post_meta( $coupon_id, '_used_by' );
    }

    /**
     * Schedule daily CRON JOB.
     *
     * @since 2.0
     * @access private
     */
    private function _schedule_cron() {

        if ( wp_next_scheduled( $this->_constants->USAGE_LIMITS_CRON ) ) {
            return;
        }

        $timezone = new \DateTimeZone( $this->_helper_functions->get_site_current_timezone() );
        $dateobj  = new \DateTime( '12:00am tomorrow', $timezone );

        wp_schedule_event( $dateobj->getTimestamp(), 'daily', $this->_constants->USAGE_LIMITS_CRON );
    }

    /**
     * Set coupon usage limit expiry.
     *
     * @since 2.0
     * @access public
     *
     * @param int             $coupon_id Coupon ID.
     * @param Advanced_Coupon $coupon Coupon object.
     */
    public function set_coupon_usage_limit_reset_time( $coupon_id, $coupon = null ) {

        $coupon   = $coupon instanceof Advanced_Coupon ? $coupon : new Advanced_Coupon( $coupon_id );
        $period   = $coupon->get_advanced_prop( 'reset_usage_limit_period' );
        $timezone = new \DateTimeZone( $this->_helper_functions->get_site_current_timezone() );

        switch ( $period ) {

            case 'yearly':
                $dateobj = new \DateTime( 'January 1 ' . ( current_time( 'Y' ) + 1 ), $timezone );
                $expire  = $dateobj->getTimestamp();
                break;

            case 'monthly':
                $dateobj = new \DateTime( 'first day of next month 12:00am', $timezone );
                $expire  = $dateobj->getTimestamp();
                break;

            case 'weekly':
                $week_days  = array( 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thusrday', 'Friday', 'Saturday' );
                $week_start = get_option( 'start_of_week', 1 );
                $dateobj    = new \DateTime( 'Next ' . $week_days[ $week_start ], $timezone );
                $expire     = $dateobj->getTimestamp();
                break;

            case 'daily':
                $dateobj = new \DateTime( 'tomorrow', $timezone );
                $expire  = $dateobj->getTimestamp();
                break;

            case 'none':
            default:
                $expire = false;
                break;
        }

        update_post_meta( $coupon_id, $this->_constants->META_PREFIX . 'usage_limit_reset_time', $expire );
    }

    /**
     * Reschedule reset cron when timezone setting value is updated.
     *
     * @since 2.0
     * @access public
     *
     * @param string $value Timezone value.
     * @return string Filtered timezone value.
     */
    public function reschedule_cron_on_timezone_setting_change( $value ) {

        wp_clear_scheduled_hook( $this->_constants->USAGE_LIMITS_CRON );
        $this->_schedule_cron();

        return $value;
    }

    /**
     * Render reset usage limit setting field.
     *
     * @since 2.0
     * @access public
     *
     * @param array $value Array of options data. May vary depending on option type.
     */
    public function render_reset_usage_limit_setting_field( $value ) {
        ?>

        <tr valign="top">
            <th scope="row">
                <label><?php echo esc_html( $value['title'] ); ?></label>
            </th>
            <td>
                <div class="btn-wrap">
                    <button type="button" class="button-primary reset_usage_limit_setting" data-nonce="<?php echo esc_attr( wp_create_nonce( 'acfw_reset_coupon_usage_limit' ) ); ?>">
                        <?php esc_html_e( 'Manually reset usage limit', 'advanced-coupons-for-woocommerce' ); ?>
                    </button>
                    <span class="acfw-spinner" style="display:none;">
                        <img src="<?php echo esc_url( $this->_constants->IMAGES_ROOT_URL . 'spinner.gif' ); ?>">
                    </span>
                </div>
                <p class="acfw-notice" style="display:none; color: #46B450;"></p>
                <p class="description"><?php echo wp_kses_post( $value['desc'] ); ?></p>
            </td>
        </tr>

        <script type="text/javascript">
        jQuery(document).ready(function($){

            $('button.reset_usage_limit_setting').on( 'click', function() {

                var $button  = $(this),
                    $spinner = $button.siblings('.acfw-spinner'),
                    $row     = $button.closest('tr'),
                    $notice  = $row.find( '.acfw-notice' );

                $button.prop( 'disabled' , true );
                $spinner.show();

                $.post( ajaxurl , {
                    action : 'acfw_reset_coupon_usage_limit',
                    nonce  : $button.data('nonce')
                }, function( response ) {

                    if ( response.status == 'success' ) {

                        $notice.text( response.message );
                        $notice.show();

                        setTimeout(function() {
                            $notice.fadeOut('fast');
                        }, 5000);

                    } else 
                        alert( response.err_msg );

                }, 'json' ).always(function() {
                    $button.prop( 'disabled' , false );
                    $spinner.hide();
                });
            });
        });
        </script>

        <?php
    }

    /**
     * Resolve an admin-typed identifier into the set of `_used_by` values it may be stored as.
     *
     * A positive integer is treated as a WP user ID, a string containing `@` is validated as an
     * email address, and anything else is treated as a user login. When the identifier resolves
     * to a real `WP_User`, both the numeric user ID and the lowercased account email are
     * returned, because WooCommerce records the user ID for a logged-in shopper and the billing
     * email for a guest — one customer can hold `_used_by` rows under either.
     *
     * @since 4.2
     * @access private
     *
     * @param mixed $identifier User ID, username, or email address as typed by the admin.
     * @return array|\WP_Error Array of `_used_by` values to match, or WP_Error when the identifier does not resolve.
     */
    private function _resolve_usage_identifiers( $identifier ) {

        if ( ! is_scalar( $identifier ) ) {
            return new \WP_Error( 'acfw_invalid_usage_identifier', __( 'Please enter a valid user ID, username, or email address.', 'advanced-coupons-for-woocommerce' ) );
        }

        $identifier = trim( (string) $identifier );

        if ( '' === $identifier ) {
            return new \WP_Error( 'acfw_invalid_usage_identifier', __( 'Please enter a valid user ID, username, or email address.', 'advanced-coupons-for-woocommerce' ) );
        }

        if ( ctype_digit( $identifier ) ) {

            $user_id = absint( $identifier );

            if ( $user_id <= 0 ) {
                return new \WP_Error( 'acfw_invalid_usage_identifier', __( 'Please enter a valid user ID, username, or email address.', 'advanced-coupons-for-woocommerce' ) );
            }

            $user = get_user_by( 'id', $user_id );

            if ( $user instanceof \WP_User ) {
                return array( (string) $user->ID, strtolower( $user->user_email ) );
            }

            // A numeric identifier could also be a username on a store that allows numeric logins.
            $user = get_user_by( 'login', $identifier );

            if ( ! $user instanceof \WP_User ) {
                return new \WP_Error( 'acfw_usage_identifier_not_found', __( 'No user was found with that ID.', 'advanced-coupons-for-woocommerce' ) );
            }

            return array( (string) $user->ID, strtolower( $user->user_email ) );
        }

        if ( false !== strpos( $identifier, '@' ) ) {

            $email = sanitize_email( $identifier );

            if ( ! $email || ! is_email( $email ) ) {
                return new \WP_Error( 'acfw_invalid_usage_identifier', __( 'Please enter a valid email address.', 'advanced-coupons-for-woocommerce' ) );
            }

            $email = strtolower( $email );
            $user  = get_user_by( 'email', $email );

            if ( $user instanceof \WP_User ) {
                return array( (string) $user->ID, strtolower( $user->user_email ) );
            }

            return array( $email );
        }

        $user = get_user_by( 'login', $identifier );

        if ( ! $user instanceof \WP_User ) {
            return new \WP_Error( 'acfw_usage_identifier_not_found', __( 'No user was found with that username.', 'advanced-coupons-for-woocommerce' ) );
        }

        return array( (string) $user->ID, strtolower( $user->user_email ) );
    }

    /**
     * Reset one customer's usage of a coupon without affecting any other customer's usage.
     *
     * Deletes only this coupon's `_used_by` rows whose value matches the resolved identifiers,
     * decrements `usage_count` by that many in a single atomic SQL statement floored at zero (so
     * a concurrent `increase_usage_count()` is never lost), releases this coupon's unexpired
     * tentative usage holds for the same identifiers, and invalidates WooCommerce's coupon
     * caches exactly as its own `refresh_coupon_data()` does. The three writes run in one
     * transaction: if any of them fails, all of them roll back and a WP_Error is returned.
     *
     * @since 4.2
     * @access public
     *
     * @param int    $coupon_id  Coupon ID.
     * @param string $identifier User ID, username, or email address as typed by the admin.
     * @return array|\WP_Error Array with the removed `_used_by` row count, or WP_Error on failure.
     */
    public function reset_coupon_usage_for_user( $coupon_id, $identifier ) {

        $coupon_id = absint( $coupon_id );

        if ( ! $coupon_id || 'shop_coupon' !== get_post_type( $coupon_id ) || 'trash' === get_post_status( $coupon_id ) ) {
            return new \WP_Error( 'acfw_invalid_coupon', __( 'Invalid coupon.', 'advanced-coupons-for-woocommerce' ) );
        }

        $identifiers = $this->_resolve_usage_identifiers( $identifier );

        if ( is_wp_error( $identifiers ) ) {
            return $identifiers;
        }

        global $wpdb;

        $placeholders = implode( ', ', array_fill( 0, count( $identifiers ), '%s' ) );
        $error        = new \WP_Error( 'acfw_usage_reset_failed', __( 'Could not reset the usage for that user. Please try again.', 'advanced-coupons-for-woocommerce' ) );

        // Run the three writes as one unit, so a failed write never leaves usage_count out of step with the _used_by rows.
        wc_transaction_query( 'start', true );

        $removed_count = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_used_by' AND meta_value IN ( $placeholders )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a fixed '%s, %s, ...' string, not user input.
                array_merge( array( $coupon_id ), $identifiers )
            )
        );

        if ( false === $removed_count ) {
            wc_transaction_query( 'rollback', true );
            return $error;
        }

        $removed_count = (int) $removed_count;

        if ( $removed_count > 0 ) {

            $updated = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$wpdb->postmeta} SET meta_value = GREATEST( 0, meta_value - %d ) WHERE post_id = %d AND meta_key = 'usage_count'",
                    $removed_count,
                    $coupon_id
                )
            );

            if ( false === $updated ) {
                wc_transaction_query( 'rollback', true );
                return $error;
            }
        }

        // Release this coupon's unexpired tentative usage holds for the same identifiers, mirroring
        // WC_Coupon_Data_Store_CPT::get_tentative_usage_query_for_user()'s own comparison.
        $released_holds = $wpdb->query(
            $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the sniff can't see $placeholders expands to N of the array's trailing %s placeholders.
                "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s AND meta_key > %s AND meta_value IN ( $placeholders )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a fixed '%s, %s, ...' string, not user input.
                array_merge(
                    array( $coupon_id, '_maybe_used_by_%', '_maybe_used_by_' . time() ),
                    $identifiers
                )
            )
        );

        if ( false === $released_holds ) {
            wc_transaction_query( 'rollback', true );
            return $error;
        }

        wc_transaction_query( 'commit', true );

        $released_holds = (int) $released_holds;

        try {
            $coupon = new \WC_Coupon( $coupon_id );
            wp_cache_delete( $coupon->get_meta_cache_key(), 'coupons' );
        } catch ( \Exception $e ) {
            \WC_Cache_Helper::invalidate_cache_group( 'coupons' );
        }

        wp_cache_delete( $coupon_id, 'post_meta' );

        return array(
            'removed'     => $removed_count,
            'released'    => $released_holds,
            'usage_count' => (int) get_post_meta( $coupon_id, 'usage_count', true ),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | AJAX Functions.
    |--------------------------------------------------------------------------
    */

    /**
     * AJAX search for simple and variable products.
     *
     * @since 2.0
     * @access public
     */
    public function ajax_reset_coupon_usage_limit() {
        $nonce = sanitize_key( $_POST['nonce'] ?? '' );
        if ( ! defined( 'DOING_AJAX' ) || ! DOING_AJAX ) {
            $response = array(
                'status'    => 'fail',
                'error_msg' => __( 'Invalid AJAX call', 'advanced-coupons-for-woocommerce' ),
            );
        } elseif ( ! $nonce || ! wp_verify_nonce( $nonce, 'acfw_reset_coupon_usage_limit' ) || ! current_user_can( 'manage_woocommerce' ) ) {
            $response = array(
                'status'    => 'fail',
                'error_msg' => __( 'You are not allowed to do this', 'advanced-coupons-for-woocommerce' ),
            );
        } else {

            $count    = (int) $this->cron_reset_coupons_usage_limit();
            $response = array(
                'status'  => 'success',
                'message' => sprintf(
                    /* Translators: %s: Count of reset coupons with usage limit data. */
                    __( 'Usage limits for %s coupon(s) have been reset successfully.', 'advanced-coupons-for-woocommerce' ),
                    $count
                ),
            );
        }

        @header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) ); // phpcs:ignore
        echo wp_json_encode( $response );
        wp_die();
    }

    /**
     * AJAX handler that resets one customer's usage of a coupon.
     *
     * Rejects the request (deleting nothing) when the AJAX call, nonce, or capability checks
     * fail, or when the Usage Limits module is disabled — the handler enforces the module gate
     * itself rather than relying on the field being hidden.
     *
     * @since 4.2
     * @access public
     */
    public function ajax_reset_coupon_usage_for_user() {
        $nonce      = sanitize_key( $_POST['nonce'] ?? '' );
        $coupon_id  = isset( $_POST['coupon_id'] ) ? absint( $_POST['coupon_id'] ) : 0;
        $identifier = isset( $_POST['identifier'] ) ? sanitize_text_field( wp_unslash( $_POST['identifier'] ) ) : '';

        if ( ! defined( 'DOING_AJAX' ) || ! DOING_AJAX ) {
            $response = array(
                'status'    => 'fail',
                'error_msg' => __( 'Invalid AJAX call', 'advanced-coupons-for-woocommerce' ),
            );
        } elseif ( ! $nonce || ! wp_verify_nonce( $nonce, 'acfw_reset_coupon_usage_for_user' ) || ! current_user_can( 'manage_woocommerce' ) ) {
            $response = array(
                'status'    => 'fail',
                'error_msg' => __( 'You are not allowed to do this', 'advanced-coupons-for-woocommerce' ),
            );
        } elseif ( ! \ACFWF()->Helper_Functions->is_module( Plugin_Constants::USAGE_LIMITS_MODULE ) ) {
            $response = array(
                'status'    => 'fail',
                'error_msg' => __( 'The usage limits module is disabled.', 'advanced-coupons-for-woocommerce' ),
            );
        } else {

            $result = $this->reset_coupon_usage_for_user( $coupon_id, $identifier );

            if ( is_wp_error( $result ) ) {
                $response = array(
                    'status'    => 'fail',
                    'error_msg' => $result->get_error_message(),
                );
            } elseif ( 0 === $result['removed'] && 0 === $result['released'] ) {
                $response = array(
                    'status'      => 'success',
                    'notice_type' => 'noop',
                    'message'     => __( 'No usage records were found for that user — nothing was reset.', 'advanced-coupons-for-woocommerce' ),
                );
            } elseif ( 0 === $result['removed'] ) {
                $response = array(
                    'status'      => 'success',
                    'notice_type' => 'noop',
                    'message'     => __( 'No usage records were found for that user, but a pending hold on their in-progress order was released.', 'advanced-coupons-for-woocommerce' ),
                );
            } else {
                $response = array(
                    'status'  => 'success',
                    'message' => sprintf(
                        /* Translators: %s: Count of removed usage records. */
                        _n( 'Removed %s usage record for that user.', 'Removed %s usage records for that user.', $result['removed'], 'advanced-coupons-for-woocommerce' ),
                        number_format_i18n( $result['removed'] )
                    ),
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
     * @implements ACFWP\Interfaces\Activatable_Interface
     */
    public function activate() {

        $this->_schedule_cron();
    }

    /**
     * Execute code base that needs to be run on plugin deactivation.
     *
     * @since 2.0
     * @implements ACFW\Interfaces\Deactivatable_Interface
     */
    public function deactivate() {

        wp_clear_scheduled_hook( $this->_constants->USAGE_LIMITS_CRON );
    }

    /**
     * Execute codes that needs to run plugin activation.
     *
     * @since 2.0
     * @access public
     * @implements ACFWP\Interfaces\Initializable_Interface
     */
    public function initialize() {
        add_action( 'wp_ajax_acfw_reset_coupon_usage_limit', array( $this, 'ajax_reset_coupon_usage_limit' ) );
        add_action( 'wp_ajax_acfw_reset_coupon_usage_for_user', array( $this, 'ajax_reset_coupon_usage_for_user' ) );
    }

    /**
     * Execute Usage_Limits class.
     *
     * @since 2.0
     * @access public
     * @inherit ACFWP\Interfaces\Model_Interface
     */
    public function run() {
        if ( ! \ACFWF()->Helper_Functions->is_module( Plugin_Constants::USAGE_LIMITS_MODULE ) ) {
            return;
        }

        add_action( 'woocommerce_admin_field_acfw_reset_coupon_usage_limit', array( $this, 'render_reset_usage_limit_setting_field' ) );
        add_action( $this->_constants->USAGE_LIMITS_CRON, array( $this, 'cron_reset_coupons_usage_limit' ) );
        add_action( 'acfw_after_save_coupon', array( $this, 'set_coupon_usage_limit_reset_time' ), 99, 2 );
        add_filter( 'pre_update_option_timezone_string', array( $this, 'reschedule_cron_on_timezone_setting_change' ) );
    }
}
