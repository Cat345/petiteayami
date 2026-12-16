<?php

namespace DgoraWcas\Integrations\Plugins\WooCommerce;

use DgoraWcas\Engines\TNTSearchMySQL\Indexer\Builder;
use DgoraWcas\Helpers;
use DgoraWcas\Multilingual;
// Exit if accessed directly
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Replaces the product matching of the WooCommerce UCP catalog search route with our engine results
 */
class UcpCatalogSearch {
    private const ROUTE = '/wc/ucp/v1/catalog/search';

    /**
     * Maximum length of the phrase accepted by the route (bytes)
     *
     * @see \Automattic\WooCommerce\StoreApi\Routes\V1\Ucp\CatalogSearch::MAX_QUERY_LENGTH
     */
    private const MAX_PHRASE_LENGTH = 256;

    /**
     * Search results for the request being currently dispatched
     *
     * @var array{phrase: string, ids: int[]}|null
     */
    private $pending = null;

    public function init() : void {
        // The feature flag is read on "rest_api_init", the same moment WooCommerce registers the UCP routes,
        // so the WooCommerce translations are not loaded too early.
        add_action( 'rest_api_init', [$this, 'maybeAddHooks'] );
    }

    /**
     * Add the hooks only if the UCP feature of WooCommerce is active
     *
     * The server can be booted more than once (for example in tests). Adding the same callback again
     * doesn't duplicate it, so there is no need to remember that the hooks are already there.
     *
     * @return void
     */
    public function maybeAddHooks() : void {
        if ( !$this->isUcpEnabled() ) {
            return;
        }
        add_filter(
            'rest_request_before_callbacks',
            [$this, 'resolveResults'],
            10,
            3
        );
        add_action( 'pre_get_posts', [$this, 'overrideQuery'] );
        add_filter( 'rest_request_after_callbacks', [$this, 'reset'] );
    }

    /**
     * Whether the UCP feature of WooCommerce (available since 11.3.0) is active
     *
     * @return bool
     */
    private function isUcpEnabled() : bool {
        return class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Utilities\\UcpUtils' ) && \Automattic\WooCommerce\StoreApi\Utilities\UcpUtils::is_enabled();
    }

    /**
     * Run the phrase of the UCP catalog search request through our engine
     *
     * It has to be done before the route builds its WP_Query. Searching inside "pre_get_posts" is not
     * allowed, and the native engine runs its own WP_Query internally.
     *
     * @param \WP_REST_Response|\WP_HTTP_Response|\WP_Error|mixed $response Result to send to the client.
     * @param array $handler Route handler used for the request.
     * @param \WP_REST_Request $request Request used to generate the response.
     *
     * @return \WP_REST_Response|\WP_HTTP_Response|\WP_Error|mixed
     */
    public function resolveResults( $response, $handler, $request ) {
        $this->pending = null;
        if ( $request->get_route() !== self::ROUTE ) {
            return $response;
        }
        if ( Helpers::isNoFiboSearchModeActive() ) {
            return $response;
        }
        $phrase = $request->get_param( 'query' );
        if ( !is_string( $phrase ) ) {
            return $response;
        }
        $phrase = trim( $phrase );
        if ( $phrase === '' || strlen( $phrase ) > self::MAX_PHRASE_LENGTH ) {
            return $response;
        }
        $langs = [''];
        $ids = [];
        foreach ( $langs as $lang ) {
            $results = DGWT_WCAS()->searchPosts( $phrase, [
                'post_type' => 'product',
                'fields'    => 'ids',
                'per_page'  => -1,
                'lang'      => $lang,
            ] );
            // On error WooCommerce falls back to its default search.
            if ( is_wp_error( $results ) || !isset( $results['results'] ) || !is_array( $results['results'] ) ) {
                return $response;
            }
            $ids = array_merge( $ids, array_map( 'absint', $results['results'] ) );
        }
        $ids = array_values( array_unique( array_filter( $ids ) ) );
        $this->pending = [
            'phrase' => $phrase,
            'ids'    => ( !empty( $ids ) ? $ids : [0] ),
        ];
        return $response;
    }

    /**
     * Replace the LIKE search of WooCommerce with the list of products from our engine
     *
     * The route runs a second query to count the results when a page is empty, so the data
     * is not consumed here, but in reset().
     *
     * @param \WP_Query $query
     *
     * @return void
     */
    public function overrideQuery( $query ) : void {
        if ( $this->pending === null ) {
            return;
        }
        if ( !in_array( 'product', (array) $query->get( 'post_type' ), true ) ) {
            return;
        }
        // The route passes the phrase in the "search" query var (not "s").
        if ( $query->get( 'search' ) !== $this->pending['phrase'] ) {
            return;
        }
        // An empty value turns off the LIKE clause in ProductQuery::add_query_clauses().
        $query->set( 'search', '' );
        $query->set( 'post__in', $this->pending['ids'] );
        $query->set( 'orderby', 'post__in' );
    }

    /**
     * Forget the results once the route callback is done
     *
     * "rest_request_after_callbacks" is used instead of "rest_post_dispatch", because the latter runs
     * only when the server serves the request, and not for internal calls like rest_do_request().
     *
     * @param \WP_REST_Response|\WP_HTTP_Response|\WP_Error|mixed $response Result to send to the client.
     *
     * @return \WP_REST_Response|\WP_HTTP_Response|\WP_Error|mixed
     */
    public function reset( $response ) {
        $this->pending = null;
        return $response;
    }

}
