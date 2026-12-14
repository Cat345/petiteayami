<?php

namespace BWFAN\Importers\Klaviyo\Calls;

defined( 'ABSPATH' ) || exit;

/**
 * One page of the profiles in a list or segment, with their email subscription state.
 */
#[\AllowDynamicProperties]
class Get_Profiles extends Call {
	protected $required_fields = array( 'api_key', 'source_type', 'source_id' );

	/**
	 * @return string API path, or '' to refuse the request.
	 */
	public function request_path() {
		if ( ! in_array( $this->data['source_type'], array( 'list', 'segment' ), true ) || ! self::is_valid_id( $this->data['source_id'] ) ) {
			return '';
		}

		return $this->data['source_type'] . 's/' . $this->data['source_id'] . '/profiles';
	}

	/**
	 * @return array Query parameters.
	 */
	public function request_params() {
		return $this->with_cursor( array(
			'page[size]'                 => min( \BWFAN\Importers\Klaviyo_Importer::LIMIT, max( 1, absint( $this->data['limit'] ?? \BWFAN\Importers\Klaviyo_Importer::LIMIT ) ) ),
			'additional-fields[profile]' => 'subscriptions',
		) );
	}
}
