<?php
/**
 * Keep the hidden container product out of the merchant's Products list.
 *
 * The container is a private $0 product every grouped cart line rests on. Listed
 * among the store's products it looks like a stray placeholder, and a merchant
 * tidying up trashed it, after which every grouped add failed. It is left out
 * of the list and its status counts; it stays reachable by its own edit link.
 *
 * @package WFFN_Bundles
 */

namespace WFFN\Bundles\Includes\Admin;

use WFFN\Bundles\Includes\Storage\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Hides the container from the Products screen.
 */
class Container_Guard {

	/**
	 * Hook in. Admin only.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'pre_get_posts', array( __CLASS__, 'hide_from_list' ) );
		add_filter( 'wp_count_posts', array( __CLASS__, 'hide_from_counts' ), 10, 2 );
	}

	/**
	 * Leave the container out of the Products list, its search and its filters.
	 *
	 * @param \WP_Query $query The query about to run.
	 * @return void
	 */
	public static function hide_from_list( $query ) {
		global $pagenow;
		if ( 'edit.php' !== $pagenow || ! $query instanceof \WP_Query || ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) ) {
			return;
		}
		$id = (int) get_option( Install::OPTION_CONTAINER_ID, 0 );
		if ( $id <= 0 ) {
			return;
		}
		// WooCommerce's product search hands the list a post__in, and WP_Query ignores post__not_in beside one.
		$in = array_map( 'intval', (array) $query->get( 'post__in' ) );
		if ( $in ) {
			$in = array_values( array_diff( $in, array( $id ) ) );
			// An emptied post__in would mean "no limit"; 0 matches nothing.
			$query->set( 'post__in', $in ? $in : array( 0 ) );
			return;
		}
		$query->set( 'post__not_in', array_merge( array_map( 'intval', (array) $query->get( 'post__not_in' ) ), array( $id ) ) );
	}

	/**
	 * Take the container out of the Products screen's status counts, so "Private (1)"
	 * does not lead to an empty list.
	 *
	 * @param object $counts Post counts per status.
	 * @param string $type   Post type counted.
	 * @return object
	 */
	public static function hide_from_counts( $counts, $type ) {
		global $pagenow;
		if ( 'product' !== $type || 'edit.php' !== $pagenow || ! is_object( $counts ) ) {
			return $counts;
		}
		$id     = (int) get_option( Install::OPTION_CONTAINER_ID, 0 );
		$status = $id > 0 ? get_post_status( $id ) : false;
		if ( $status && isset( $counts->{$status} ) && $counts->{$status} > 0 ) {
			$counts         = clone $counts;
			$counts->{$status} = (int) $counts->{$status} - 1;
		}
		return $counts;
	}
}
