<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WFACP_Compatibility_With_storefront' ) ) {
	#[AllowDynamicProperties]
	class WFACP_Compatibility_With_storefront {

		public function __construct() {

			add_action( 'wfacp_after_checkout_page_found', [ $this, 'action' ] );
			add_action( 'wfacp_checkout_page_found', [ $this, 'remove_actions' ] );
			add_action( 'wfacp_internal_css', [ $this, 'internal_css' ] );
		}

		public function remove_actions() {

			if ( WFACP_Common::is_customizer() ) {
				WFACP_Common::remove_actions( 'customize_preview_init', 'Storefront_NUX_Starter_Content', 'update_homepage_content' );

			}


		}

		public function action() {
			add_action( 'wp_enqueue_scripts', [ $this, 'theme_style' ], 99 );
			add_action( 'wp_print_styles', array( $this, 'remove_theme_icon_style' ), 100 );
		}

		/**
		 * Drop Storefront's icon stylesheet when a customizer template is in use.
		 *
		 * 'storefront-icons' is an ~80KB Font Awesome 5 bundle (Brands + Free). A customizer
		 * template renders the whole form with Aero's own icon webfonts and never draws a glyph
		 * from it, so on those pages it is dead weight that only risks colliding with our own
		 * icon rules.
		 *
		 * Page-builder templates (Elementor, Divi, Gutenberg, Oxygen, Bricks) are left alone: there
		 * the layout is the user's own and may well place theme icons on the page.
		 *
		 * Hooked on wp_print_styles so it runs after every wp_enqueue_scripts callback, including
		 * the theme-asset strip at priority 9999.
		 */
		public function remove_theme_icon_style() {
			if ( ! function_exists( 'wfacp_template' ) ) {
				return;
			}

			$instance = wfacp_template();

			if ( ! $instance instanceof WFACP_Template_Common ) {
				return;
			}

			if ( ! in_array( $instance->get_template_type(), array( 'pre_built', 'embed_form' ), true ) ) {
				return;
			}

			wp_dequeue_style( 'storefront-icons' );
			wp_deregister_style( 'storefront-icons' );
		}

		public function theme_style() {
			wp_dequeue_style( 'storefront-woocommerce-style' );
		}

		public function internal_css() {

			echo '<style>';
			echo 'body form#wfacp_checkout_form > .blockUI{position: absolute !important;}';
			echo 'table:not( .has-background ) th{    background-color: transparent;}';
			echo 'body .wfacp_main_form .wfacp_shipping_table.wfacp_shipping_recurring tr.shipping > td p:last-child {padding: 11px;border: 1px solid #ddd;-webkit-border-radius: 4px;-moz-border-radius: 4px;-ms-border-radius: 4px;border-radius: 4px;}';
			echo '</style>';

		}

	}

	WFACP_Plugin_Compatibilities::register( new WFACP_Compatibility_With_storefront(), 'storefront' );
}