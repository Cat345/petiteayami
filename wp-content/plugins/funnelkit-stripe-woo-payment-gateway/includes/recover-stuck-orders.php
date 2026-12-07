<?php

namespace FKWCS\Gateway\Stripe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-time recovery of credit card orders left unpaid by the duplicate P24 completion sweep (#1552).
 *
 * With one-click upsells active, a successful 3DS payment whose shopper never came back is completed
 * by the upsells cron sweep, which finds the order through the `_fkwcs_webhook_paid` marker the webhook
 * saved. P24 ran a private copy of that sweep which deleted the marker from credit card orders and then
 * gave up on them, so these orders stayed pending (and later failed or cancelled) although Stripe had
 * taken the payment, and with the marker gone nothing was left to find them.
 *
 * This is the reverse of the upsells sweep: instead of orders that carry the marker, it looks for unpaid
 * credit card orders from the affected period that have a payment intent and no marker, asks Stripe for
 * the intent, and completes the order only when Stripe says the payment succeeded.
 *
 * It walks the orders once, from the newest to the oldest. The only thing it stores is one option holding
 * the ID of the last order it looked at; every run continues below that ID, so an order is never looked at
 * twice whatever happened to it, and the walk always ends.
 *
 * Temporary: remove this class, its hook in plugin.php and the option in a later release.
 */
class Recover_Stuck_Orders {

	/**
	 * Affected period (GMT), both days included.
	 */
	const AFFECTED_FROM = '2026-11-02 00:00:00';
	const AFFECTED_TO   = '2026-12-03 23:59:59';

	/**
	 * Option holding how far the recovery of issue #1552 has come: the ID of the last order checked,
	 * or 'completed' when every order of the affected period has been checked.
	 */
	const RECOVERY_PROGRESS_OPTION = 'fkwcs_recover_stuck_orders_1552';
	const RECOVERY_COMPLETED       = 'completed';

	const CARD_GATEWAY_ID         = 'fkwcs_stripe';
	const ORDERS_PER_RUN          = 50;
	const SECONDS_ALLOWED_PER_RUN = 20;

	/**
	 * Check the next orders of the affected period and complete the ones Stripe has been paid for.
	 *
	 * @hooked into cron action `fk_fb_every_4_minute`, after the one-click upsells sweeps
	 *
	 * @return void
	 */
	public static function recover() {
		try {
			$recovery_progress = get_option( self::RECOVERY_PROGRESS_OPTION, 0 );
			if ( self::RECOVERY_COMPLETED === $recovery_progress ) {
				return;
			}

			$payment_gateways = WC()->payment_gateways()->payment_gateways();
			$card_gateway     = isset( $payment_gateways[ self::CARD_GATEWAY_ID ] ) ? $payment_gateways[ self::CARD_GATEWAY_ID ] : null;
			if ( ! $card_gateway instanceof Abstract_Payment_Gateway || ! $card_gateway->is_configured() || ! $card_gateway->get_client() instanceof Client ) {
				return;
			}

			$stuck_order_ids = self::get_stuck_order_ids( absint( $recovery_progress ) );
			if ( empty( $stuck_order_ids ) ) {
				update_option( self::RECOVERY_PROGRESS_OPTION, self::RECOVERY_COMPLETED, true );
				Helper::log( 'Stuck orders recovery: no order left to check, recovery finished' );

				return;
			}

			$run_started_at = time();
			foreach ( $stuck_order_ids as $stuck_order_id ) {
				if ( time() >= $run_started_at + self::SECONDS_ALLOWED_PER_RUN ) {
					break;
				}

				/**
				 * Save the order as checked before touching it, so an order that breaks the run is not picked again
				 */
				update_option( self::RECOVERY_PROGRESS_OPTION, $stuck_order_id, true );

				self::recover_order( $stuck_order_id, $card_gateway );
			}
		} catch ( \Throwable $recovery_error ) {
			self::log_error( 'Stuck orders recovery: error occurred - ' . $recovery_error->getMessage() );
		}
	}

	/**
	 * Unpaid credit card orders of the affected period that have a payment intent, no webhook marker
	 * and were not looked at yet, newest first.
	 *
	 * @param int $last_checked_order_id ID of the last order checked, 0 when the recovery has not started.
	 *
	 * @return int[]
	 */
	protected static function get_stuck_order_ids( $last_checked_order_id ) {
		global $wpdb;

		if ( Helper::is_hpos_enabled() ) {
			$stuck_order_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT ord.id FROM {$wpdb->prefix}wc_orders ord
						WHERE ord.type = %s
						AND ord.status IN ( 'wc-pending', 'wc-failed', 'wc-cancelled' )
						AND ord.payment_method = %s
						AND ord.date_created_gmt BETWEEN %s AND %s
						AND ( 0 = %d OR ord.id < %d )
						AND EXISTS ( SELECT 1 FROM {$wpdb->prefix}wc_orders_meta im WHERE im.order_id = ord.id AND im.meta_key = '_fkwcs_intent_id' )
						AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}wc_orders_meta wm WHERE wm.order_id = ord.id AND wm.meta_key = '_fkwcs_webhook_paid' )
						ORDER BY ord.id DESC LIMIT %d",
					'shop_order',
					self::CARD_GATEWAY_ID,
					self::AFFECTED_FROM,
					self::AFFECTED_TO,
					$last_checked_order_id,
					$last_checked_order_id,
					self::ORDERS_PER_RUN
				)
			);
		} else {
			$stuck_order_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
						INNER JOIN {$wpdb->postmeta} pm ON ( p.ID = pm.post_id AND pm.meta_key = '_payment_method' AND pm.meta_value = %s )
						WHERE p.post_type = %s
						AND p.post_status IN ( 'wc-pending', 'wc-failed', 'wc-cancelled' )
						AND p.post_date_gmt BETWEEN %s AND %s
						AND ( 0 = %d OR p.ID < %d )
						AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} im WHERE im.post_id = p.ID AND im.meta_key = '_fkwcs_intent_id' )
						AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} wm WHERE wm.post_id = p.ID AND wm.meta_key = '_fkwcs_webhook_paid' )
						ORDER BY p.ID DESC LIMIT %d",
					self::CARD_GATEWAY_ID,
					'shop_order',
					self::AFFECTED_FROM,
					self::AFFECTED_TO,
					$last_checked_order_id,
					$last_checked_order_id,
					self::ORDERS_PER_RUN
				)
			);
		}

		return array_map( 'absint', is_array( $stuck_order_ids ) ? $stuck_order_ids : array() );
	}

	/**
	 * Ask Stripe about one order and complete it when its payment succeeded.
	 *
	 * @param int                      $stuck_order_id Order ID.
	 * @param Abstract_Payment_Gateway $card_gateway   Credit card gateway.
	 *
	 * @return void
	 */
	protected static function recover_order( $stuck_order_id, $card_gateway ) {
		try {
			Helper::clear_order_cache( $stuck_order_id );
			$stuck_order = wc_get_order( $stuck_order_id );
			if ( ! $stuck_order instanceof \WC_Order || $stuck_order->get_payment_method() !== self::CARD_GATEWAY_ID || ! $stuck_order->has_status( array( 'pending', 'failed', 'cancelled' ) ) || ! is_null( $stuck_order->get_date_paid() ) ) {
				return;
			}

			/**
			 * An order without intent never reached Stripe, and an order with the marker belongs to the upsells sweep
			 */
			if ( empty( $stuck_order->get_meta( '_fkwcs_intent_id' ) ) || ! empty( $stuck_order->get_meta( '_fkwcs_webhook_paid' ) ) ) {
				return;
			}

			$payment_intent = $card_gateway->get_intent_from_order( $stuck_order );
			if ( ! is_object( $payment_intent ) || ! isset( $payment_intent->object, $payment_intent->status ) || 'payment_intent' !== $payment_intent->object || 'succeeded' !== $payment_intent->status ) {
				return;
			}

			/**
			 * The store may have refunded the payment in Stripe after seeing the order unpaid, do not complete it then.
			 */
			$stripe_charge = $card_gateway->get_latest_charge_from_intent( $payment_intent );
			if ( ! is_object( $stripe_charge ) || ! empty( $stripe_charge->refunded ) || ! empty( $stripe_charge->amount_refunded ) || ! empty( $stripe_charge->disputed ) ) {
				Helper::log( 'Stuck orders recovery: order ' . $stuck_order_id . ' has a refunded, disputed or missing charge, left as it is' );

				return;
			}

			Helper::log( 'Stuck orders recovery: payment succeeded in Stripe, processing order ' . $stuck_order_id );
			$stuck_order->add_order_note( __( 'Stripe confirmed this payment as successful, but the order was not updated at that time. The order is now processed.', 'funnelkit-stripe-woo-payment-gateway' ) );

			$card_gateway->handle_intent_success( $payment_intent, $stuck_order );
		} catch ( \Throwable $recovery_error ) {
			self::log_error( 'Stuck orders recovery: error occurred for order ' . $stuck_order_id . ' - ' . $recovery_error->getMessage() );
		}
	}

	/**
	 * Log without ever letting the logger break the cron run.
	 *
	 * @param string $message Message.
	 *
	 * @return void
	 */
	protected static function log_error( $message ) {
		try {
			Helper::log( $message );
		} catch ( \Throwable $recovery_error ) {
			return;
		}
	}
}
