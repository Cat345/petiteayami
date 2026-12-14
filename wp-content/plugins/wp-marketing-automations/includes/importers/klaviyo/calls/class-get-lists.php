<?php

namespace BWFAN\Importers\Klaviyo\Calls;

defined( 'ABSPATH' ) || exit;

/**
 * One page of lists. Also used to validate the API key.
 */
#[\AllowDynamicProperties]
class Get_Lists extends Call {
	/**
	 * @return string API path, or '' to refuse the request.
	 */
	public function request_path() {
		return 'lists';
	}

	/**
	 * @return array Query parameters.
	 */
	public function request_params() {
		return $this->with_cursor( array( 'fields[list]' => 'name' ) );
	}
}
