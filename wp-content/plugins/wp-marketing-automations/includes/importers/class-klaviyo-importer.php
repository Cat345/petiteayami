<?php

namespace BWFAN\Importers;

defined( 'ABSPATH' ) || exit;

use BWFAN\Importers\Klaviyo\Calls\Call;
use BWFAN\Importers\Klaviyo\Calls\Get_Lists;
use BWFAN\Importers\Klaviyo\Calls\Get_Profiles;
use BWFAN\Importers\Klaviyo\Calls\Get_Segments;
use BWFAN\Importers\Klaviyo\Calls\Get_Source;
use BWFAN_Model_Terms;
use BWFCRM_Term_Type;
use WFCO_Common;
use WP_Error;

/**
 * Imports the profiles of one Klaviyo list or segment.
 *
 * Paging follows Klaviyo's cursor: the cursor of the next page is kept in import meta and only
 * committed once the whole page is processed (modify_import_records()), in the same write as
 * the processed count, so an interrupted batch replays that page rather than skipping it.
 */
#[\AllowDynamicProperties]
class Klaviyo_Importer extends Importer implements Autoresponder_Importer_Interface {
	/** Klaviyo's largest profile page */
	public const LIMIT = 100;

	/** Lists and segments come at most 10 per page; this caps the dropdown at 500 of each */
	const MAX_SOURCE_PAGES = 50;

	/**
	 * Seconds the source dropdown may spend paging lists, and again segments, before it returns
	 * what it has. Each type has its own budget, so many lists cannot crowd out the segments, and
	 * both together stay under a typical 30s request limit.
	 */
	const SOURCE_FETCH_BUDGET = 7;

	/** Empty pages with a next link that one batch skips before it stops and tries again later */
	const MAX_EMPTY_PAGES = 5;

	/** Throttled (429) page reads in a row that do not use up the import's retries */
	const MAX_THROTTLED = 20;

	/** Seconds to wait after a 429 when Klaviyo sends no usable Retry-After header */
	const DEFAULT_RETRY_AFTER = 10;

	protected $import_type = 'klaviyo';

	/** @var int[] FunnelKit list ids every imported profile is added to */
	protected $source_list_ids = array();

	/** @var array|null get_source_info() result for this request: the wizard and create_import() both need it */
	protected $source_info = null;

	/** @var bool True when the last fetch_all_sources() call returned only part of the lists or segments */
	protected $sources_truncated = false;

	/** @var array First page of profiles for this request, by source: the mapping step and the count both read it */
	protected $first_page = array();

	/**
	 * @param array $params Importer params, passed on to the base class.
	 */
	public function __construct( $params = array() ) {
		$this->slug        = 'klaviyo';
		$this->name        = __( 'Klaviyo', 'wp-marketing-automations' );
		$this->description = __( 'Connect to Klaviyo', 'wp-marketing-automations' );
		$this->submit_text = __( 'Connect', 'wp-marketing-automations' );
		$this->logo_url    = esc_url( plugin_dir_url( BWFAN_PLUGIN_FILE ) . '/admin/assets/img/importer/klaviyo.png' );
		$this->has_fields  = true;
		$this->priority    = 14;
		$this->process_calls();

		$this->group = 1;

		parent::__construct( wp_parse_args( $params ) );
	}

	/**
	 * Fields of the wizard's first step.
	 *
	 * @return array
	 */
	public function get_field_schema() {
		return array(
			array(
				'id'          => 'api_key',
				'label'       => __( 'Private API Key', 'wp-marketing-automations' ),
				'type'        => 'text',
				'class'       => 'bwfan_klaviyo_api_key',
				'placeholder' => __( 'Type Here', 'wp-marketing-automations' ),
				'errorMsg'    => __( 'Enter your Klaviyo private API key', 'wp-marketing-automations' ),
				'hint'        => __( 'Create a private API key at Klaviyo > Settings > API keys, with read access to Profiles, Lists and Segments.', 'wp-marketing-automations' ),
				'required'    => true,
			),
		);
	}

	/**
	 * Pre-fills the key saved for this importer, else the one saved by the Klaviyo connector.
	 * Called on every importer listing, so it makes no API call.
	 *
	 * @return array
	 */
	public function get_default_values() {
		$credentials = $this->get_api_credentials();
		$api_key     = $credentials['api_key'] ?? '';

		if ( empty( $api_key ) && class_exists( 'WFCO_Common' ) ) {
			$connector = WFCO_Common::$connectors_saved_data['bwfco_klaviyo'] ?? array();
			$api_key   = is_array( $connector ) && ! empty( $connector['api_key'] ) && is_string( $connector['api_key'] ) ? $connector['api_key'] : '';
		}

		return array(
			'api_key' => $api_key,
		);
	}

	/**
	 * Loads the Klaviyo API call classes.
	 *
	 * @return void
	 */
	public function process_calls() {
		$calls_dir = __DIR__ . '/klaviyo/calls';

		if ( is_dir( $calls_dir ) ) {
			\BWFAN_Importer::load_class_files( $calls_dir );
		}
	}

	/**
	 * Priority: 1. instance, 2. import meta, 3. bwf_options.
	 *
	 * @return array
	 */
	public function get_api_credentials() {
		if ( ! empty( $this->api_credentials['api_key'] ) ) {
			return $this->api_credentials;
		}

		$credentials = array();
		if ( $this->get_import_id() > 0 ) {
			$import_meta = $this->get_import_meta();
			$credentials = $import_meta['fields'] ?? array();
		} else {
			$credentials = bwf_options_get( 'funnelkit_' . $this->slug . '_api_credentials' );
		}

		if ( ! is_array( $credentials ) || empty( $credentials['api_key'] ) ) {
			return array();
		}

		$this->api_credentials = self::sanitize_credentials( $credentials );

		return $this->api_credentials;
	}

	/**
	 * @param array $credentials
	 *
	 * @return array{api_key:string, source:string}
	 */
	protected static function sanitize_credentials( $credentials ) {
		return array(
			'api_key' => isset( $credentials['api_key'] ) && is_string( $credentials['api_key'] ) ? trim( sanitize_text_field( $credentials['api_key'] ), " \f\n\r\t\v\0" ) : '',
			'source'  => isset( $credentials['source'] ) && is_string( $credentials['source'] ) ? sanitize_text_field( $credentials['source'] ) : '',
		);
	}

	/**
	 * Splits a source value ('list:ID' or 'segment:ID').
	 *
	 * @param string $source
	 *
	 * @return array{source_type:string, source_id:string}|null Null when the value is not a valid source.
	 */
	public static function parse_source( $source ) {
		if ( ! is_string( $source ) || ! preg_match( '/^(list|segment):([A-Za-z0-9]{1,64})$/', $source, $match ) ) {
			return null;
		}

		return array(
			'source_type' => $match[1],
			'source_id'   => $match[2],
		);
	}

	/**
	 * API key plus the parsed source, ready for a call class.
	 *
	 * @return array|WP_Error
	 */
	protected function get_call_data() {
		$credentials = $this->get_api_credentials();
		$source      = self::parse_source( $credentials['source'] ?? '' );
		if ( empty( $credentials['api_key'] ) || null === $source ) {
			return new WP_Error( 'klaviyo_no_credentials', __( 'Klaviyo API key or source not found. Please connect Klaviyo again.', 'wp-marketing-automations' ) );
		}

		return array_merge( array( 'api_key' => $credentials['api_key'] ), $source );
	}

	/**
	 * Error message from a failed Klaviyo response.
	 *
	 * @param array $result
	 *
	 * @return string
	 */
	protected static function get_error_message( $result ) {
		$body   = isset( $result['body'] ) && is_array( $result['body'] ) ? $result['body'] : array();
		$detail = $body['errors'][0]['detail'] ?? ( $body[0] ?? '' );
		$code   = absint( $result['response'] ?? 0 );

		if ( 401 === $code || 403 === $code ) {
			return __( 'Klaviyo rejected the API key. Check that it is a private key with read access to Profiles, Lists and Segments.', 'wp-marketing-automations' );
		}
		if ( 429 === $code ) {
			return __( 'Klaviyo is limiting requests from this account. Wait a minute, then try again.', 'wp-marketing-automations' );
		}

		/* translators: 1: HTTP status code, 2: Klaviyo error message */
		return sprintf( __( 'Klaviyo error %1$d: %2$s', 'wp-marketing-automations' ), $code, is_string( $detail ) ? $detail : '' );
	}

	/**
	 * Seconds Klaviyo asks the client to wait after a 429, from the Retry-After header.
	 *
	 * @param array $result Call result, with the response headers.
	 *
	 * @return int Between 1 and 120.
	 */
	protected static function get_retry_after( $result ) {
		$headers = $result['headers'] ?? array();
		$value   = ( is_array( $headers ) || $headers instanceof \ArrayAccess ) && isset( $headers['retry-after'] ) ? $headers['retry-after'] : '';
		$seconds = is_scalar( $value ) ? absint( $value ) : 0;

		return 0 === $seconds ? self::DEFAULT_RETRY_AFTER : min( 120, $seconds );
	}

	/**
	 * A list or segment name as plain text. Names come from the Klaviyo account and the wizard
	 * renders the list title as HTML, so markup in a name must not reach it.
	 *
	 * @param mixed  $name
	 * @param string $fallback Used when the name is empty, normally the Klaviyo id.
	 *
	 * @return string
	 */
	protected static function clean_name( $name, $fallback ) {
		$name = is_scalar( $name ) ? trim( wp_strip_all_tags( (string) $name ), " \f\n\r\t\v\0" ) : '';

		return '' === $name ? $fallback : $name;
	}

	/**
	 * All pages of lists or segments, as id => name.
	 *
	 * @param string $call_class
	 * @param string $api_key
	 * @param float  $deadline   microtime( true ) after which no further page is requested.
	 *
	 * @return array|WP_Error
	 */
	protected function fetch_all_sources( $call_class, $api_key, $deadline ) {
		$sources  = array();
		$cursor   = '';
		$complete = false;

		$this->sources_truncated = false;

		for ( $page = 0; $page < self::MAX_SOURCE_PAGES && ( 0 === $page || microtime( true ) < $deadline ); $page ++ ) {
			$call = new $call_class();
			$call->set_data( array(
				'api_key' => $api_key,
				'cursor'  => $cursor,
			) );
			$result = $call->process();

			if ( 200 !== $result['response'] ) {
				if ( 0 === $page ) {
					return new WP_Error( 'klaviyo_api_error', self::get_error_message( $result ), array( 'status' => absint( $result['response'] ) ) );
				}
				break;
			}

			foreach ( (array) ( $result['body']['data'] ?? array() ) as $item ) {
				if ( empty( $item['id'] ) || ! Call::is_valid_id( $item['id'] ) || ( isset( $item['attributes']['is_active'] ) && false === $item['attributes']['is_active'] ) ) {
					continue;
				}
				$sources[ $item['id'] ] = self::clean_name( $item['attributes']['name'] ?? '', $item['id'] );
			}

			$cursor = Call::get_next_cursor( $result['body'] );
			if ( empty( $cursor ) ) {
				$complete = ( '' === $cursor );
				break;
			}
		}

		$this->sources_truncated = ! $complete;

		return $sources;
	}

	/**
	 * Name and profile count of the chosen list or segment.
	 *
	 * @return array{name:string, count:int}|WP_Error
	 */
	protected function get_source_info() {
		$data = $this->get_call_data();
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$key = $data['source_type'] . ':' . $data['source_id'];
		if ( isset( $this->source_info[ $key ] ) ) {
			return $this->source_info[ $key ];
		}

		$call = new Get_Source();
		$call->set_data( $data );
		$result = $call->process();

		if ( 200 !== $result['response'] ) {
			return new WP_Error( 'klaviyo_api_error', self::get_error_message( $result ) );
		}

		$this->source_info = array(
			$key => array(
				'name'  => self::clean_name( $result['body']['data']['attributes']['name'] ?? '', $data['source_id'] ),
				'count' => absint( $result['body']['data']['attributes']['profile_count'] ?? 0 ),
			),
		);

		return $this->source_info[ $key ];
	}

	/**
	 * Adds the estimated total to a new import.
	 *
	 * @param array $import_data
	 * @param array $fields
	 *
	 * @return array
	 */
	public function prepare_create_import_data( $import_data = array(), $fields = array() ) {
		$import_data['count'] = $this->get_contacts_count();

		return $import_data;
	}

	/**
	 * Fetches the page at the committed cursor. The next cursor is held as pending until the
	 * page is processed.
	 *
	 * An empty page with a next link holds nothing to process, so the cursor moves past it at
	 * once. An empty page with no next link ends the import here: the base class then ends it
	 * without calling modify_import_records(), so the end flag and the total are set now.
	 *
	 * @return array|WP_Error
	 */
	public function populate_contact_data() {
		unset( $this->import_meta['klaviyo_pending_cursor'], $this->import_meta['klaviyo_pending_done'] );

		if ( ! empty( $this->import_meta['klaviyo_done'] ) ) {
			return array();
		}

		for ( $empty_pages = 0; ; $empty_pages ++ ) {
			$page = $this->get_contacts( array(
				'cursor' => $this->get_import_meta( 'klaviyo_cursor' ),
				'limit'  => self::LIMIT,
			) );

			if ( is_wp_error( $page ) ) {
				$this->defer_if_throttled( $page );

				return $page;
			}

			$next = Call::get_next_cursor( $page );
			if ( false === $next ) {
				return new WP_Error( 'klaviyo_bad_cursor', __( 'Klaviyo returned a next page that could not be read.', 'wp-marketing-automations' ) );
			}

			$profiles = isset( $page['data'] ) && is_array( $page['data'] ) ? $page['data'] : array();
			if ( ! empty( $profiles ) ) {
				break;
			}

			if ( '' === $next ) {
				$this->import_meta['klaviyo_done'] = true;
				$this->count                       = $this->processed;

				return array();
			}

			$this->import_meta['klaviyo_cursor'] = $next;
			if ( $empty_pages + 1 >= self::MAX_EMPTY_PAGES ) {
				/** The cursor has moved on, so the next batch resumes after these pages */
				return new WP_Error( 'klaviyo_empty_pages', __( 'Klaviyo returned several empty pages in a row. The import will try again.', 'wp-marketing-automations' ) );
			}
		}

		if ( '' === $next ) {
			$this->import_meta['klaviyo_pending_done'] = true;
		} else {
			$this->import_meta['klaviyo_pending_cursor'] = $next;
		}

		return $this->prepare_contact( $profiles );
	}

	/**
	 * After a 429 the next batch waits for Klaviyo's Retry-After, and the throttled read does not
	 * use up one of the import's three retries: the base class adds one to the counter, so it is
	 * lowered by one here first. Only MAX_THROTTLED reads in a row are treated this way, so an
	 * account that stays throttled still fails in the end.
	 *
	 * @param WP_Error $error
	 *
	 * @return void
	 */
	protected function defer_if_throttled( $error ) {
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || 429 !== ( $data['status'] ?? 0 ) ) {
			return;
		}

		$throttled = absint( $this->import_meta['klaviyo_throttled'] ?? 0 ) + 1;

		$this->import_meta['klaviyo_throttled']   = $throttled;
		$this->import_meta['klaviyo_retry_after'] = time() + max( 1, absint( $data['retry_after'] ?? 0 ) );

		if ( $throttled <= self::MAX_THROTTLED ) {
			$this->retry --;
		}
	}

	/**
	 * A batch waits while Klaviyo's Retry-After from the last 429 has not passed.
	 *
	 * @return bool
	 */
	public function is_recently_imported() {
		if ( absint( $this->import_meta['klaviyo_retry_after'] ?? 0 ) > time() ) {
			return true;
		}

		return parent::is_recently_imported();
	}

	/**
	 * A successful import that read profiles does not report "No contact found to import." when
	 * its last page came back empty.
	 *
	 * @param int    $status
	 * @param string $status_message
	 *
	 * @return void
	 */
	public function end_import( $status = 3, $status_message = '' ) {
		if ( \BWFAN_Importer::$IMPORT_SUCCESS === $status && $this->processed > 0 && ! empty( $this->import_meta['klaviyo_done'] ) ) {
			$status_message = '';
		}

		parent::end_import( $status, $status_message );
	}

	/**
	 * Commits the pending cursor once its page is processed, and keeps the total in step with
	 * what was read.
	 *
	 * @return void
	 */
	public function modify_import_records() {
		if ( ! empty( $this->import_meta['klaviyo_pending_cursor'] ) ) {
			$this->import_meta['klaviyo_cursor'] = $this->import_meta['klaviyo_pending_cursor'];
		}
		if ( ! empty( $this->import_meta['klaviyo_pending_done'] ) ) {
			$this->import_meta['klaviyo_done'] = true;
		}

		unset( $this->import_meta['klaviyo_pending_cursor'], $this->import_meta['klaviyo_pending_done'], $this->import_meta['klaviyo_throttled'], $this->import_meta['klaviyo_retry_after'] );

		/**
		 * Klaviyo's profile_count can drift from the list while the import runs. The total is kept in
		 * step with what was read, so the status endpoint (processed / count from the DB) agrees.
		 */
		if ( ! empty( $this->import_meta['klaviyo_done'] ) ) {
			$this->count = $this->processed;
		} elseif ( $this->processed >= $this->count ) {
			/** More pages remain than the count said */
			$this->count = $this->processed + self::LIMIT;
		}
	}

	/**
	 * Complete only once Klaviyo has no next page; the count only drives the progress bar.
	 *
	 * @return int
	 */
	public function get_percent_completed() {
		if ( ! empty( $this->import_meta['klaviyo_done'] ) ) {
			return 100;
		}

		return min( 99, parent::get_percent_completed() );
	}

	/**
	 * The count is read once, when the import is created. Batches do not request it again: the
	 * profile_count endpoint is limited to 1/s and 15/min per account, and a throttled response
	 * must not end the import.
	 *
	 * @return void
	 */
	protected function update_total_count() {
		if ( $this->count > 0 ) {
			return;
		}

		parent::update_total_count();
	}

	/**
	 * The mappable fields of a prepared row, without status and lists.
	 *
	 * @param array $data
	 *
	 * @return array|WP_Error
	 */
	protected function get_source_specific_data( $data ) {
		if ( empty( $data ) || ! is_array( $data ) ) {
			return new WP_Error( 'bwfcrm_empty_data', __( 'No data provided.', 'wp-marketing-automations' ) );
		}

		unset( $data['status'], $data['lists'] );

		return $data;
	}

	/**
	 * Flattens Klaviyo profiles into source-field => value rows, plus status and lists.
	 *
	 * @param array $profiles
	 *
	 * @return array
	 */
	public function prepare_contact( $profiles = array() ) {
		if ( empty( $profiles ) || ! is_array( $profiles ) ) {
			return array();
		}

		$prepared = array();
		foreach ( $profiles as $profile ) {
			$attributes = isset( $profile['attributes'] ) && is_array( $profile['attributes'] ) ? $profile['attributes'] : array();
			$location   = isset( $attributes['location'] ) && is_array( $attributes['location'] ) ? $attributes['location'] : array();

			$row = array(
				'email'        => $attributes['email'] ?? '',
				'first_name'   => $attributes['first_name'] ?? '',
				'last_name'    => $attributes['last_name'] ?? '',
				'phone_number' => $attributes['phone_number'] ?? '',
				'organization' => $attributes['organization'] ?? '',
				'title'        => $attributes['title'] ?? '',
				'locale'       => $attributes['locale'] ?? '',
				'external_id'  => $attributes['external_id'] ?? '',
				'address1'     => $location['address1'] ?? '',
				'address2'     => $location['address2'] ?? '',
				'city'         => $location['city'] ?? '',
				'region'       => $location['region'] ?? '',
				'zip'          => $location['zip'] ?? '',
				'country'      => $location['country'] ?? '',
			);
			$row = array_map( array( __CLASS__, 'to_scalar' ), $row );

			$row['region'] = self::get_state_code( $row['region'], $row['country'] );

			if ( isset( $attributes['properties'] ) && is_array( $attributes['properties'] ) ) {
				foreach ( $attributes['properties'] as $key => $value ) {
					if ( is_string( $key ) && '' !== $key ) {
						$row[ 'properties.' . $key ] = self::to_scalar( $value );
					}
				}
			}

			$status = $this->get_contact_status( $attributes );
			if ( ! empty( $status ) ) {
				$row['status'] = $status;
			}

			if ( ! empty( $this->source_list_ids ) ) {
				$row['lists'] = $this->source_list_ids;
			}

			$prepared[] = $row;
		}

		return $prepared;
	}

	/**
	 * Klaviyo values can be numbers, booleans or arrays; contact fields take strings.
	 *
	 * @param mixed $value
	 *
	 * @return string
	 */
	public static function to_scalar( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_filter( $value, 'is_scalar' ) );
		}

		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = (string) $value;

		/**
		 * Profile text comes from Klaviyo signup forms and merge tags print contact fields unescaped into email HTML.
		 * Only a '<' that can open a tag is stripped, so text such as '<3' or '5<6' is kept whole.
		 */
		return preg_match( '/<[a-z\/!?]/i', $value ) ? wp_strip_all_tags( $value ) : $value;
	}

	/**
	 * Klaviyo stores the region as typed, for example 'California', 'tx' or 'CA'. Contacts from
	 * WooCommerce store the state code, so a region that matches a state of the profile's country,
	 * by code or by name, is saved as that code. Any other region is kept as it is.
	 *
	 * @param string $region  Region from the Klaviyo profile.
	 * @param string $country Country from the Klaviyo profile, a name or an ISO code.
	 *
	 * @return string
	 */
	public static function get_state_code( $region, $country ) {
		$region = trim( (string) $region, " \f\n\r\t\v\0" );
		if ( '' === $region || '' === trim( (string) $country, " \f\n\r\t\v\0" ) ) {
			return $region;
		}

		$states = self::get_country_states( (string) $country );
		if ( empty( $states ) ) {
			return $region;
		}

		$code = strtoupper( $region );
		if ( isset( $states['codes'][ $code ] ) ) {
			return $code;
		}

		$name = self::normalize_state_name( $region );

		return $states['names'][ $name ] ?? $region;
	}

	/**
	 * States of a country, by code and by normalized name, from the state list bundled with the
	 * WooFunnels framework. Built once per country in a request.
	 *
	 * @param string $country Country name or ISO code.
	 *
	 * @return array{codes:array, names:array}|array Empty when the country is unknown or has no states.
	 */
	protected static function get_country_states( $country ) {
		static $all = null, $by_country = array();

		if ( array_key_exists( $country, $by_country ) ) {
			return $by_country[ $country ];
		}

		if ( null === $all ) {
			$file = class_exists( 'WooFunnel_Loader' ) ? \WooFunnel_Loader::$ultimate_path . 'helpers/states.php' : '';
			$all  = '' !== $file && is_readable( $file ) ? apply_filters( 'bwf_get_states', include $file ) : array();
			$all  = is_array( $all ) ? $all : array();
		}

		$code   = method_exists( 'BWFAN_Common', 'get_country_iso_code' ) ? \BWFAN_Common::get_country_iso_code( $country ) : '';
		$states = array();
		if ( '' !== $code && ! empty( $all[ $code ] ) && is_array( $all[ $code ] ) ) {
			$states = array( 'codes' => array(), 'names' => array() );
			foreach ( $all[ $code ] as $state_code => $state_name ) {
				$states['codes'][ strtoupper( (string) $state_code ) ] = true;

				$states['names'][ self::normalize_state_name( $state_name ) ] = strtoupper( (string) $state_code );
			}
		}

		$by_country[ $country ] = $states;

		return $states;
	}

	/**
	 * Lowercase, without accents or entities, so 'Québec', 'quebec' and 'QUEBEC' match.
	 *
	 * @param string $name
	 *
	 * @return string
	 */
	protected static function normalize_state_name( $name ) {
		return strtolower( remove_accents( html_entity_decode( trim( (string) $name, " \f\n\r\t\v\0" ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * Contact status code: 1 subscribed, 2 bounced, 3 unsubscribed, 0 left to the import's default
	 * status. A suppressed profile can still read SUBSCRIBED, so suppression wins.
	 *
	 * @param array $attributes Profile attributes.
	 *
	 * @return int
	 */
	protected function get_contact_status( $attributes ) {
		$marketing    = $attributes['subscriptions']['email']['marketing'] ?? array();
		$suppressions = isset( $marketing['suppression'] ) && is_array( $marketing['suppression'] ) ? $marketing['suppression'] : array();

		$reasons = array();
		foreach ( $suppressions as $suppression ) {
			if ( isset( $suppression['reason'] ) && is_string( $suppression['reason'] ) ) {
				$reasons[] = strtoupper( $suppression['reason'] );
			}
		}

		if ( ! empty( array_intersect( $reasons, array( 'UNSUBSCRIBE', 'USER_SUPPRESSED', 'SPAM_COMPLAINT' ) ) ) ) {
			return 3;
		}
		if ( ! empty( array_intersect( $reasons, array( 'HARD_BOUNCE', 'INVALID_EMAIL' ) ) ) ) {
			return 2;
		}

		$consent = isset( $marketing['consent'] ) && is_string( $marketing['consent'] ) ? strtoupper( $marketing['consent'] ) : '';
		switch ( $consent ) {
			case 'SUBSCRIBED':
				return 1;
			case 'UNSUBSCRIBED':
				return 3;
			default:
				return 0;
		}
	}

	/**
	 * Resolves the FunnelKit lists picked for the source, creating missing ones by name.
	 *
	 * @return void
	 */
	public function prepare_tag_list() {
		$lists  = $this->get_import_meta( 'klaviyo_lists' );
		$titles = array();
		foreach ( is_array( $lists ) ? $lists : array() as $list ) {
			if ( ! empty( $list['title'] ) && is_string( $list['title'] ) ) {
				$titles[] = $list['title'];
			}
		}

		$this->source_list_ids = empty( $titles ) ? array() : array_values( array_map( 'absint', BWFAN_Model_Terms::get_term_ids_by_names( array_unique( $titles ), BWFCRM_Term_Type::$LIST ) ) );
	}

	/**
	 * Standard Klaviyo profile fields, as source-field => label.
	 *
	 * @return array
	 */
	public function get_general_fields() {
		return array(
			'email'        => __( 'Email', 'wp-marketing-automations' ),
			'first_name'   => __( 'First Name', 'wp-marketing-automations' ),
			'last_name'    => __( 'Last Name', 'wp-marketing-automations' ),
			'phone_number' => __( 'Phone Number', 'wp-marketing-automations' ),
			'organization' => __( 'Organization', 'wp-marketing-automations' ),
			'title'        => _x( 'Title', 'Klaviyo profile job title', 'wp-marketing-automations' ),
			'locale'       => __( 'Locale', 'wp-marketing-automations' ),
			'external_id'  => __( 'External ID', 'wp-marketing-automations' ),
			'address1'     => __( 'Address 1', 'wp-marketing-automations' ),
			'address2'     => __( 'Address 2', 'wp-marketing-automations' ),
			'city'         => __( 'City', 'wp-marketing-automations' ),
			'region'       => __( 'State / Region', 'wp-marketing-automations' ),
			'zip'          => __( 'Postal Code', 'wp-marketing-automations' ),
			'country'      => __( 'Country', 'wp-marketing-automations' ),
		);
	}

	/**
	 * Custom properties found on the first page of the source. Klaviyo has no property schema,
	 * so a property used only by later profiles is not offered for mapping.
	 *
	 * @return array
	 */
	public function get_custom_fields() {
		$page = $this->get_contacts( array( 'limit' => self::LIMIT ) );
		if ( is_wp_error( $page ) ) {
			return array();
		}

		$fields = array();
		foreach ( (array) ( $page['data'] ?? array() ) as $profile ) {
			foreach ( array_keys( (array) ( $profile['attributes']['properties'] ?? array() ) ) as $key ) {
				if ( is_string( $key ) && '' !== $key ) {
					$fields[ 'properties.' . $key ] = $key;
				}
			}
		}

		return $fields;
	}

	/**
	 * @param array $args cursor, limit.
	 *
	 * @return array|WP_Error Decoded response body.
	 */
	public function get_contacts( $args = array() ) {
		$data = $this->get_call_data();
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$cursor    = $args['cursor'] ?? '';
		$limit     = $args['limit'] ?? self::LIMIT;
		$cache_key = $data['source_type'] . ':' . $data['source_id'];
		$cacheable = empty( $cursor ) && self::LIMIT === $limit;
		if ( $cacheable && isset( $this->first_page[ $cache_key ] ) ) {
			return $this->first_page[ $cache_key ];
		}

		$call = new Get_Profiles();
		$call->set_data( array_merge( $data, array(
			'cursor' => $cursor,
			'limit'  => $limit,
		) ) );
		$result = $call->process();

		if ( 200 === $result['response'] && is_array( $result['body'] ) ) {
			if ( $cacheable ) {
				$this->first_page = array( $cache_key => $result['body'] );
			}

			return $result['body'];
		}

		$code = absint( $result['response'] );

		return new WP_Error( 'klaviyo_api_error', self::get_error_message( $result ), array(
			'status'      => $code,
			'retry_after' => 429 === $code ? self::get_retry_after( $result ) : 0,
		) );
	}

	/**
	 * Estimated number of profiles in the source. Uses Klaviyo's profile_count, else the first page.
	 *
	 * @return int
	 */
	public function get_contacts_count() {
		$info = $this->get_source_info();
		if ( ! is_wp_error( $info ) && $info['count'] > 0 ) {
			return $info['count'];
		}

		/**
		 * profile_count is nullable, can lag behind a fresh upload and is rate limited, so a 0 or a
		 * failed lookup does not prove the source is empty. Only an empty first page does. The count is an estimate either way: completion
		 * follows Klaviyo's next-page link (see get_percent_completed()).
		 */
		$page = $this->get_contacts( array( 'limit' => self::LIMIT ) );
		if ( is_wp_error( $page ) ) {
			/** Unknown: let the import read the pages, where a failing request is retried and reported */
			return self::LIMIT;
		}

		$found = count( (array) ( $page['data'] ?? array() ) );
		if ( 0 === $found ) {
			return 0;
		}

		return '' === Call::get_next_cursor( $page ) ? $found : $found + self::LIMIT;
	}

	/**
	 * Klaviyo lists, as id => name.
	 *
	 * @return array
	 */
	public function get_lists() {
		$credentials = $this->get_api_credentials();
		if ( empty( $credentials['api_key'] ) ) {
			return array();
		}

		$lists = $this->fetch_all_sources( Get_Lists::class, $credentials['api_key'], microtime( true ) + self::SOURCE_FETCH_BUDGET );

		return is_wp_error( $lists ) ? array() : $lists;
	}

	/**
	 * Klaviyo profiles have no tags.
	 *
	 * @return array
	 */
	public function get_tags() {
		return array();
	}

	/**
	 * Source fields and FunnelKit contact fields for the mapping step.
	 *
	 * @return array
	 */
	public function get_mapping_options() {
		return array(
			'from' => array(
				'fields' => array(
					'general' => $this->get_general_fields(),
					'custom'  => $this->get_custom_fields(),
				),
			),
			'to'   => array(
				/** Klaviyo sends each address part on its own, so offer the separate address fields, not the combined Address */
				'fields' => $this->get_crm_fields( true ),
			),
		);
	}

	/**
	 * @return array Column headers of the import log.
	 */
	protected function get_log_headers() {
		return array( 'ID', 'Email', 'Status' );
	}

	/**
	 * One import log row.
	 *
	 * @param array          $data   Prepared row.
	 * @param array|WP_Error $result Result of process_item().
	 *
	 * @return array
	 */
	protected function prepare_log_data( $data, $result ) {
		return array(
			'ID'     => is_wp_error( $result ) || empty( $result['id'] ) ? 0 : $result['id'],
			'Email'  => is_array( $data ) && isset( $data['email'] ) ? $data['email'] : '',
			'Status' => is_wp_error( $result ) ? __( 'Failed', 'wp-marketing-automations' ) : ( ! empty( $result['skipped'] ) ? __( 'Skipped', 'wp-marketing-automations' ) : __( 'Success', 'wp-marketing-automations' ) ),
		);
	}

	/**
	 * Step one returns the list/segment picker; step two validates the source and returns
	 * the field mapping and list schema.
	 *
	 * @param array $fields
	 *
	 * @return array
	 */
	public function get_second_step_fields( $fields ) {
		$credentials = self::sanitize_credentials( is_array( $fields ) ? $fields : array() );

		if ( empty( $credentials['api_key'] ) ) {
			return array(
				'status'  => 3,
				'message' => __( 'API key is required', 'wp-marketing-automations' ),
			);
		}

		if ( empty( $credentials['source'] ) ) {
			return $this->get_source_schema( $credentials['api_key'] );
		}

		$parsed = self::parse_source( $credentials['source'] );
		if ( null === $parsed ) {
			return array(
				'status'  => 3,
				'message' => __( 'Select a Klaviyo list or segment', 'wp-marketing-automations' ),
			);
		}

		$this->api_credentials = $credentials;
		$source                = $this->get_source_info();
		if ( is_wp_error( $source ) ) {
			return array(
				'status'  => 3,
				'message' => $source->get_error_message(),
			);
		}

		$this->set_api_credentials( $credentials );

		$fields_list = array();
		$mapping     = $this->get_mapping_options();
		foreach ( array_merge( $mapping['from']['fields']['general'], $mapping['from']['fields']['custom'] ) as $field_key => $field_label ) {
			$fields_list[] = array(
				'slug'  => $field_key,
				'title' => $field_label,
			);
		}

		$mapped_fields_options = array_merge( array(
			array(
				'key'   => '',
				'label' => __( 'Do Not Import This Field', 'wp-marketing-automations' ),
			),
		), \BWFAN_Importer::get_formatted_fields( $mapping['to']['fields'] ) );

		return array(
			array(
				'id'           => 'mapped_fields',
				'type'         => 'fields',
				'defaultValue' => $this->get_default_mapping(),
				'label'        => __( 'Klaviyo Profile Field', 'wp-marketing-automations' ),
				'options'      => $mapped_fields_options,
				'fieldsList'   => $fields_list,
			),
			array(
				'id'      => 'klaviyo_lists',
				'type'    => 'lists',
				'label'   => 'segment' === $parsed['source_type'] ? __( 'Klaviyo Segment', 'wp-marketing-automations' ) : __( 'Klaviyo List', 'wp-marketing-automations' ),
				'tagList' => array(
					array(
						'slug'  => $parsed['source_id'],
						'title' => $source['name'],
						'auto'  => false,
					),
				),
			),
		);
	}

	/**
	 * Klaviyo profile field => CRM field. Address parts and Company are stored as contact fields,
	 * whose IDs differ per site, so they are looked up by slug.
	 *
	 * @return array
	 */
	protected function get_default_mapping() {
		$mapping = array(
			'email'        => 'email',
			'first_name'   => 'f_name',
			'last_name'    => 'l_name',
			'phone_number' => 'contact_no',
			'region'       => 'state',
			'country'      => 'country',
		);

		$by_slug = class_exists( 'BWFCRM_Fields' ) ? \BWFCRM_Fields::get_contact_fields_from_db( 'slug' ) : array();
		$fields  = array(
			'address1'     => 'address-1',
			'address2'     => 'address-2',
			'city'         => 'city',
			'zip'          => 'postcode',
			'organization' => 'company',
		);
		foreach ( $fields as $klaviyo_field => $slug ) {
			if ( ! empty( $by_slug[ $slug ]['ID'] ) ) {
				$mapping[ $klaviyo_field ] = $by_slug[ $slug ]['ID'];
			}
		}

		return $mapping;
	}

	/**
	 * Validates the key and returns the list/segment dropdown. A key without segments:read
	 * still gets its lists.
	 *
	 * @param string $api_key
	 *
	 * @return array
	 */
	public function get_source_schema( $api_key ) {
		$lists     = $this->fetch_all_sources( Get_Lists::class, $api_key, microtime( true ) + self::SOURCE_FETCH_BUDGET );
		$truncated = $this->sources_truncated;
		if ( is_wp_error( $lists ) ) {
			return array(
				'status'  => 3,
				'message' => $lists->get_error_message(),
			);
		}

		$this->set_api_credentials( array( 'api_key' => $api_key ) );

		$segments  = $this->fetch_all_sources( Get_Segments::class, $api_key, microtime( true ) + self::SOURCE_FETCH_BUDGET );
		$truncated = $truncated || ( ! is_wp_error( $segments ) && $this->sources_truncated );
		$segments  = is_wp_error( $segments ) ? array() : $segments;

		if ( empty( $lists ) && empty( $segments ) ) {
			return array(
				'status'  => 3,
				'message' => __( 'No lists or segments found in this Klaviyo account.', 'wp-marketing-automations' ),
			);
		}

		$options = array(
			array(
				'label' => __( 'Select List or Segment', 'wp-marketing-automations' ),
				'value' => '',
			),
		);
		foreach ( $lists as $id => $name ) {
			$options[] = array(
				/* translators: %s: Klaviyo list name */
				'label' => sprintf( __( 'List: %s', 'wp-marketing-automations' ), $name ),
				'value' => 'list:' . $id,
			);
		}
		foreach ( $segments as $id => $name ) {
			$options[] = array(
				/* translators: %s: Klaviyo segment name */
				'label' => sprintf( __( 'Segment: %s', 'wp-marketing-automations' ), $name ),
				'value' => 'segment:' . $id,
			);
		}

		return array(
			'updated_schema' => true,
			'fields'         => array(
				array(
					'id'          => 'api_key',
					'label'       => __( 'Private API Key', 'wp-marketing-automations' ),
					'type'        => 'text',
					'class'       => 'bwfan_klaviyo_api_key',
					'placeholder' => str_repeat( '*', 8 ) . substr( $api_key, -4 ),
					'required'    => true,
					'disabled'    => true,
				),
				array_merge( array(
					'id'       => 'source',
					'type'     => 'wp_select',
					'label'    => __( 'Select Klaviyo List or Segment', 'wp-marketing-automations' ),
					'class'    => 'bwfan_klaviyo_source',
					'required' => true,
					'options'  => $options,
				), $truncated ? array(
					'hint' => esc_html__( 'Klaviyo has more lists or segments than could be loaded, so only the first ones are shown.', 'wp-marketing-automations' ),
				) : array() ),
			),
			'submit_text'    => __( 'Import', 'wp-marketing-automations' ),
		);
	}

	/**
	 * @param array $data
	 *
	 * @return array|WP_Error
	 */
	public function handle_update( $data ) {
		$mapped_fields = isset( $data['mapped_fields'] ) && is_array( $data['mapped_fields'] ) ? $data['mapped_fields'] : array();

		if ( count( $mapped_fields ) > 0 && ! in_array( 'email', $mapped_fields, true ) ) {
			return new WP_Error( 'bwfcrm_missing_email_mapping', __( 'Email mapping is required', 'wp-marketing-automations' ) );
		}

		$lists = array();
		if ( ! empty( $data['klaviyo_lists'] ) && is_array( $data['klaviyo_lists'] ) ) {
			foreach ( $data['klaviyo_lists'] as $source_id => $list ) {
				if ( ! Call::is_valid_id( (string) $source_id ) || ! is_array( $list ) || empty( $list['title'] ) || ! is_string( $list['title'] ) ) {
					continue;
				}
				$lists[ $source_id ] = array(
					'auto'  => ! empty( $list['auto'] ),
					'id'    => absint( $list['id'] ?? 0 ),
					'title' => sanitize_text_field( $list['title'] ),
				);
			}
		}

		return array(
			'mapped_fields' => $mapped_fields,
			'klaviyo_lists' => $lists,
		);
	}

	/**
	 * Contact settings offered in the wizard's last step.
	 *
	 * @return array
	 */
	public function contact_profile_fields() {
		return array(
			'dont_update_blank',
			'update_existing_fields',
			'disable_events',
		);
	}
}

BWFAN_Core()->importer->register( 'klaviyo', 'BWFAN\Importers\Klaviyo_Importer' );
