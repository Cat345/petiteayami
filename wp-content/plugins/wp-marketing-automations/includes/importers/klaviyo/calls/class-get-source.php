<?php

namespace BWFAN\Importers\Klaviyo\Calls;

defined( 'ABSPATH' ) || exit;

/**
 * A single list or segment, with its name and profile count.
 */
#[\AllowDynamicProperties]
class Get_Source extends Call {
	protected $required_fields = array( 'api_key', 'source_type', 'source_id' );

	/**
	 * @return string API path, or '' to refuse the request.
	 */
	public function request_path() {
		if ( ! in_array( $this->data['source_type'], array( 'list', 'segment' ), true ) || ! self::is_valid_id( $this->data['source_id'] ) ) {
			return '';
		}

		return $this->data['source_type'] . 's/' . $this->data['source_id'];
	}

	/**
	 * @return array Query parameters.
	 */
	public function request_params() {
		return array( 'additional-fields[' . $this->data['source_type'] . ']' => 'profile_count' );
	}
}
