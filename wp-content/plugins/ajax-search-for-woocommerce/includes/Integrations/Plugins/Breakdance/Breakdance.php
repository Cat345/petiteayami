<?php

namespace DgoraWcas\Integrations\Plugins\Breakdance;

// Exit if accessed directly
use DgoraWcas\Integrations\Plugins\AbstractPluginIntegration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integration with Breakdance - Website Builder
 *
 * Plugin URL: https://breakdance.com/
 * Author: Breakdance
 */
class Breakdance extends AbstractPluginIntegration {
	protected const LABEL         = 'Breakdance - Website Builder';
	protected const VERSION_CONST = '__BREAKDANCE_VERSION';

	public function init(): void {
		add_filter( 'breakdance_woocommerce_get_products_query', [ $this, 'overwriteSearchResults' ], 1000 );
		add_filter( 'dgwt/wcas/helpers/is_search_query', [ $this, 'markQueryToProcess' ], 10, 2 );

		/**
		 * Breakdance builds its "Products List" loop with a standalone WP_Query, and may create
		 * several WP_Query objects per request, so we remove the restriction that only one is hooked.
		 */
		add_filter( 'dgwt/wcas/native/hook_query_once', '__return_false' );
	}

	/**
	 * Force the Breakdance "Products List" query to return FiboSearch results on the search page.
	 *
	 * The module runs its own WP_Query (not the main query) and has no "Use main query" option,
	 * so without this it overwrites the search results with its own products.
	 *
	 * @param array $args WP_Query arguments built by Breakdance's getProducts().
	 *
	 * @return array
	 */
	public function overwriteSearchResults( $args ) {
		//phpcs:disable WordPress.Security.NonceVerification.Recommended
		$phrase = '';
		if ( ! empty( $_GET['dgwt_wcas_s'] ) ) {
			$phrase = $_GET['dgwt_wcas_s'];
		}
		if ( ! empty( $_GET['s'] ) ) {
			$phrase = $_GET['s'];
		}

		if (
			isset( $_GET['dgwt_wcas'] ) && $_GET['dgwt_wcas'] === '1' &&
			isset( $_GET['post_type'] ) && $_GET['post_type'] === 'product' &&
			! empty( $phrase )
		) {
			if ( empty( $args['orderby'] ) ) {
				$args['orderby'] = 'relevance';
				$args['order']   = 'DESC';
			}
			$args['s']                     = $phrase;
			$args['breakdance_fibosearch'] = true;
		}
		//phpcs:enable

		return $args;
	}

	public function markQueryToProcess( $enabled, $query ) {
		if ( $query->get( 'breakdance_fibosearch' ) ) {
			$enabled = true;
		}

		return $enabled;
	}
}
