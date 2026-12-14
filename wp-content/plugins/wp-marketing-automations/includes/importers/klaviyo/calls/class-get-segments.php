<?php

namespace BWFAN\Importers\Klaviyo\Calls;

defined( 'ABSPATH' ) || exit;

/**
 * One page of active segments. Needs the segments:read scope.
 */
#[\AllowDynamicProperties]
class Get_Segments extends Call {
	/**
	 * @return string API path, or '' to refuse the request.
	 */
	public function request_path() {
		return 'segments';
	}

	/**
	 * @return array Query parameters.
	 */
	public function request_params() {
		return $this->with_cursor( array(
			'fields[segment]' => 'name,is_active',
			'filter'          => 'equals(is_active,true)',
		) );
	}
}
