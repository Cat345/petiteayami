<?php
defined( 'ABSPATH' ) || exit; // Exit if accessed directly

if ( ! class_exists( 'WFFN_PYS_Compatibility' ) ) {
	#[\AllowDynamicProperties]
	class WFFN_PYS_Compatibility {
		public function __construct() {

			add_action( 'wp_head', array( $this, 'maybe_unhook' ), - 1 );
			add_action( 'template_redirect', array( $this, 'maybe_unhook' ), - 1 );
			add_filter( 'wffn_load_sitewide_events_data', array( $this, 'maybe_set_google_layer' ) );
		}

		public function is_enable() {
			return class_exists( 'PixelYourSite\EventsManager' );
		}

		/**
		 * Unhook PYS override datalayer script
		 *
		 * @return void
		 */
		public function maybe_unhook() {
			if ( true !== $this->is_enable() ) {
				return;
			}

			if ( ! class_exists( 'PixelYourSite\GATags' ) ) {
				return;
			}

			global $post;
			if ( is_null( $post ) || empty( $post->post_type ) || ! in_array(
				$post->post_type,
				array(
					'wffn_landing',
					'wffn_ty',
					'wffn_optin',
					'wffn_oty',

				),
				true
			) ) {
				return;
			}

			/**
			 * Check if datalayer override setting enabled
			 */

			if ( empty( PixelYourSite\GATags() ) || PixelYourSite\GATags()->getOption( 'gtag_datalayer_type' ) === 'disable' ) {
				return;
			}

			if ( ! class_exists( 'BWF_Admin_General_Settings' ) ) {
				return;
			}

			$instance = BWF_Admin_General_Settings::get_instance();

			/**
			 * Check if any ga or gads enabled
			 */
			if ( empty( $instance->get_option( 'ga_key' ) ) && empty( $instance->get_option( 'gad_key' ) ) ) {
				return;
			}

			WFFN_Common::remove_actions( 'wp_head', 'PixelYourSite\GATags', 'start_output_buffer' );
			WFFN_Common::remove_actions( 'template_redirect', 'PixelYourSite\GATags', 'start_output_buffer' );
		}

		/**
		 * PYS renames Google's data layer on the storefront, and Google reads one data layer per page.
		 * Pass that name to the site-wide tracker so its Google events reach the same data layer.
		 *
		 * @param array $data Site-wide tracking data.
		 *
		 * @return array
		 */
		public function maybe_set_google_layer( $data ) {
			if ( true !== $this->is_enable() || ! class_exists( 'PixelYourSite\GATags' ) ) {
				return $data;
			}

			try {
				$ga_tags = PixelYourSite\GATags();
				if ( empty( $ga_tags ) || ! method_exists( $ga_tags, 'enabled' ) || ! $ga_tags->enabled() ) {
					return $data;
				}

				$type = $ga_tags->getOption( 'gtag_datalayer_type' );
				if ( 'disable' !== $type ) {
					$data['google_layer'] = 'custom' === $type ? $ga_tags->getOption( 'gtag_datalayer_name' ) : 'dataLayerPYS';
				}
			} catch ( \Throwable $e ) {
				WFFN_Core()->logger->log( 'PYS data layer name lookup failed: ' . $e->getMessage() );
			}

			return $data;
		}
	}

	WFFN_Plugin_Compatibilities::register( new WFFN_PYS_Compatibility(), 'wffn_pys' );
}
