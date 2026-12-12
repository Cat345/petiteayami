<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WFFN_Optin_Simple_Cloudflare_Turnstile' ) ) {
	class WFFN_Optin_Simple_Cloudflare_Turnstile {

		public function __construct() {
			add_action( 'wfopp_inside_form_before_submit', array( $this, 'render_turnstile_widget' ), 10, 3 );
			add_filter( 'wffn_optin_captcha_verification', array( $this, 'verify_turnstile' ), 10, 2 );
			add_action( 'wp_head', array( $this, 'add_css' ) );
		}

		/**
		 * One widget serves every opt-in form on the page. A widget per form runs one challenge each in parallel,
		 * which slows every one of them; the submit script hands the shared token to the form that is sent.
		 */
		private $widget_rendered = false;

		public function render_turnstile_widget( $optin_page_id, $optin_settings, $form_controller ) {
			if ( ! function_exists( 'cfturnstile_field_show' ) || $this->widget_rendered ) {
				return;
			}
			$this->widget_rendered = true;

			cfturnstile_field_show( '', 'wffnOptinTurnstileDone', 'wffn-optin', '-wffn-optin-' . absint( $optin_page_id ), 'sct-wffn-optin' );
		}

		public function verify_turnstile( $response, $posted_data ) {
			if ( ! function_exists( 'cfturnstile_check' ) ) {
				return $response;
			}

			// cfturnstile_check() reads the cf-turnstile-response token from the request itself.
			$result = cfturnstile_check();

			if ( ! is_array( $result ) || empty( $result['success'] ) ) {
				return array(
					'success' => false,
					'message' => function_exists( 'cfturnstile_failed_message' ) ? cfturnstile_failed_message() : __( 'Turnstile verification failed. Please try again.', 'funnel-builder' ),
				);
			}

			return $response;
		}

		public function add_css() {
			if ( ! function_exists( 'WFOPP_Core' ) || ! isset( WFOPP_Core()->optin_pages ) || ! WFOPP_Core()->optin_pages->is_wfop_page() ) {
				return;
			}
			?>
			<style>.wffn-optin-form .cf-turnstile { margin-bottom: 10px; }</style>
			<?php
		}
	}

	WFFN_Plugin_Compatibilities::register( new WFFN_Optin_Simple_Cloudflare_Turnstile(), 'simple_cloudflare_turnstile' );
}
