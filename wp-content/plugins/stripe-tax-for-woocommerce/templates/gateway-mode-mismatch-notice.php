<?php
/**
 * Template file for Stripe gateway/Stripe Tax mode mismatch admin notice.
 *
 * @var string $stripe_tax_mode_label
 * @var string $stripe_gateway_mode_label
 * @var string $stripe_tax_settings_url
 *
 * @package Stripe\StripeTaxForWooCommerce\templates
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="notice notice-warning">
	<p>
		<strong><?php echo esc_html__( 'Stripe Payment Gateway and Stripe Tax are in different modes.', 'stripe-tax-for-woocommerce' ); ?></strong>
		<?php
		printf(
			/* translators: 1: Stripe Tax mode, 2: Stripe Payment Gateway mode. */
			esc_html__( 'Both should run in the same mode: Live or Test (Sandbox). Stripe Tax is currently in %1$s mode and Stripe Payment Gateway is in %2$s mode.', 'stripe-tax-for-woocommerce' ),
			esc_html( $stripe_tax_mode_label ),
			esc_html( $stripe_gateway_mode_label )
		);
		?>
		<?php echo esc_html__( 'Change Stripe Tax mode in', 'stripe-tax-for-woocommerce' ); ?>
		<a href="<?php echo esc_url( $stripe_tax_settings_url ); ?>"><?php echo esc_html__( 'Stripe Tax settings', 'stripe-tax-for-woocommerce' ); ?></a>.
	</p>
</div>
