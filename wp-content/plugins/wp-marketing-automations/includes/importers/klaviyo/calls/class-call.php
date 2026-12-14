<?php

namespace BWFAN\Importers\Klaviyo\Calls;

defined( 'ABSPATH' ) || exit;

use WFCO_Call;
use BWF_CO;

/**
 * Base class for Klaviyo API calls.
 *
 * Every URL is built from the fixed API base and validated ids. A `links.next` URL from a
 * response is never requested: the importer extracts its cursor and sends that as a parameter.
 */
#[\AllowDynamicProperties]
class Call extends WFCO_Call {
	const API_BASE = 'https://a.klaviyo.com/api/';

	/** Klaviyo dated API revision, pinned so response shapes do not change underneath the importer */
	const REVISION = '2026-10-15';

	protected $required_fields = array( 'api_key' );

	/**
	 * API path relative to the base, e.g. 'lists'. Empty means the request is refused.
	 *
	 * @return string
	 */
	public function request_path() {
		return '';
	}

	/**
	 * Query parameters for the GET request.
	 *
	 * @return array
	 */
	public function request_params() {
		return array();
	}

	/**
	 * Adds the cursor parameter when one was passed.
	 *
	 * @param array $params
	 *
	 * @return array
	 */
	protected function with_cursor( $params ) {
		if ( ! empty( $this->data['cursor'] ) && self::is_valid_cursor( $this->data['cursor'] ) ) {
			$params['page[cursor]'] = $this->data['cursor'];
		}

		return $params;
	}

	/**
	 * Klaviyo ids (lists, segments) are alphanumeric. Rejecting anything else keeps an id from
	 * changing the request path.
	 *
	 * @param mixed $id
	 *
	 * @return bool
	 */
	public static function is_valid_id( $id ) {
		return is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9]{1,64}$/', $id );
	}

	/**
	 * Klaviyo cursors are opaque base64-style tokens.
	 *
	 * @param mixed $cursor
	 *
	 * @return bool
	 */
	public static function is_valid_cursor( $cursor ) {
		return is_string( $cursor ) && 1 === preg_match( '/^[A-Za-z0-9_\-=.:+\/]{1,512}$/', $cursor );
	}

	/**
	 * Cursor of the next page, from a response's `links.next` URL. Empty when there is no next page.
	 *
	 * rawurldecode() rather than parse_str(): parse_str() turns a '+' in a base64 cursor into a space.
	 *
	 * @param array $body Decoded response body.
	 *
	 * @return string|false False when a next page exists but its cursor cannot be read, so the
	 *                      caller fails instead of ending the import early.
	 */
	public static function get_next_cursor( $body ) {
		$next = isset( $body['links']['next'] ) && is_string( $body['links']['next'] ) ? $body['links']['next'] : '';
		if ( '' === $next ) {
			return '';
		}

		$query = (string) wp_parse_url( $next, PHP_URL_QUERY );
		if ( ! preg_match( '/(?:^|&)page(?:%5B|\[)cursor(?:%5D|\])=([^&]+)/i', $query, $match ) ) {
			return false;
		}

		$cursor = rawurldecode( $match[1] );

		return self::is_valid_cursor( $cursor ) ? $cursor : false;
	}

	/**
	 * @return array{response:int, body:mixed}
	 */
	public function process() {
		if ( false === $this->check_fields( $this->data, $this->required_fields ) ) {
			return $this->show_fields_error();
		}

		$path = $this->request_path();
		if ( '' === $path ) {
			return array(
				'response' => 400,
				'body'     => array( __( 'Invalid Klaviyo request.', 'wp-marketing-automations' ) ),
			);
		}

		return $this->make_wp_requests( self::API_BASE . $path, $this->request_params(), array(
			'Authorization' => 'Klaviyo-API-Key ' . $this->data['api_key'],
			'accept'        => 'application/vnd.api+json',
			'revision'      => self::REVISION,
		), BWF_CO::$GET );
	}
}
