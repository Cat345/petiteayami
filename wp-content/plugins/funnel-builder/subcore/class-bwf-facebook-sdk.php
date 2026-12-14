<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( 'BWF_Facebook_Sdk' ) ) {
	#[AllowDynamicProperties]
	class BWF_Facebook_Sdk {
 // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- 'bwf'/'BWF' is FunnelKit's established shared-framework prefix; renaming breaks the cross-plugin API (used by Pro).
		private static $instance = null;
		protected $container     = array();
		protected $event_data    = array();
		private $api_url         = 'https://graph.facebook.com';
		private $version         = '';
		private $pixel_id        = '';
		private $event_name      = '';
		private $time            = '';
		private $test_event_code = '';
		private $partner_agent   = '';
		private $body            = array();
		private $response_body   = null;
		private $access_token    = '';

		public function __construct( $pixel_id, $access_token, $version = 'v11.0' ) {
			if ( ! empty( $pixel_id ) ) {
				$this->pixel_id = $pixel_id;
			}
			if ( ! empty( $access_token ) ) {
				$this->access_token = $access_token;
			}
			if ( ! empty( $version ) ) {
				$this->version = $version;
			}
			$this->time = time();
		}

		public static function create( $pixel_id, $access_token, $version = 'v11.0' ) {

			if ( is_null( self::$instance ) ) {
				self::$instance = new self( $pixel_id, $access_token, $version );
			}

			return self::$instance;
		}

		public function set_event_data( $event_name, $event_data ) {
			$this->event_name = $event_name;
			$this->event_data = $event_data;
		}

		public function set_event_source_url( $url = '' ) {
			$this->source_url = $url;
		}

		/**
		 * Whether the visitor allows marketing tracking, so a server event is not sent after the cookie banner was denied.
		 * Consent plugins answer through this filter (see the Complianz compatibility). Without one it allows, as before.
		 *
		 * @return bool
		 */
		protected function has_marketing_consent() {
			return (bool) apply_filters( 'bwf_conversion_api_has_consent', true, $this->event_name );
		}

		public function execute() {
			$out_response = array(
				'status' => false,
				'errors' => array(),
			);

			if ( empty( $this->event_name ) && empty( $this->event_data ) ) {
				$out_response['errors'][] = 'Event Name is empty';
			}

			if ( ! $this->has_marketing_consent() ) {
				$out_response['errors'][] = 'No marketing consent';
			}

			if ( count( $out_response['errors'] ) > 0 ) {
				return $out_response;
			}

			$event_id = $this->get_event_id();
			$input    = array(
				'event_name'    => $this->event_name,
				'event_time'    => $this->get_time(),
				'action_source' => 'website',
				'event_id'      => $event_id,
			);

			if ( isset( $this->source_url ) ) {
				$input['event_source_url'] = $this->source_url;
			}
			$user_data = $this->get_user_data();
			if ( ! empty( $user_data ) ) {
				$input['user_data'] = $user_data;
			}

			$input['custom_data'] = $this->event_data;

			$body = array( 'data' => array( $input ) );

			if ( ! empty( $this->test_event_code ) ) {
				$body['test_event_code'] = $this->test_event_code;
			}
			if ( ! empty( $this->partner_agent ) ) {
				$body['partner_agent'] = $this->partner_agent;
			}
			$headers    = array(
				'Authorization' => 'Bearer ' . $this->access_token,
			);
			$this->body = $body;

			$post                = wp_remote_post(
				$this->get_api_url(),
				array(
					'timeout'   => 2,
					'sslverify' => true,
					'body'      => $this->body,
					'headers'   => $headers,
				)
			);
			$this->response_body = wp_remote_retrieve_body( $post );

			return array(
				'request'  => $this->get_request_body(),
				'response' => $this->response_body,
			);
		}

		public function get_event_id() {
			return isset( $this->container['event_id'] ) ? $this->container['event_id'] : '';
		}

		public function get_time() {
			return time();
		}

		public function get_user_data() {
			$country_code = $this->getCountryCode();
			$pii          = array(
				'em'      => $this->getEmail(),
				'ph'      => $this->getPhone(),
				'ge'      => $this->getGender(),
				'db'      => $this->getDateOfBirth(),
				'ln'      => $this->getLastName(),
				'fn'      => $this->getFirstName(),
				'ct'      => $this->getCity(),
				'st'      => $this->getState(),
				'zp'      => $this->getZipCode(),
				'country' => $country_code,
				'dobd'    => $this->getDobd(),
				'dobm'    => $this->getDobm(),
				'doby'    => $this->getDoby(),
			);

			$normalized_payload = array();
			foreach ( $pii as $key => $value ) {
				$normalized_payload[ $key ] = self::hash( self::normalize( $key, $value, $country_code ) );
			}
			$normalized_payload['client_ip_address'] = $this->getIpAddress();
			$normalized_payload['client_user_agent'] = $this->getHttpUserAgent();
			$normalized_payload['fbc']               = $this->getFbc();
			$normalized_payload['fbp']               = $this->getFbp();
			$normalized_payload['external_id']       = $this->getExternalId();
			$normalized_payload                      = array_filter( $normalized_payload );

			return $normalized_payload;
		}

		/**
		 * @param string $data hash input data using SHA256 algorithm.
		 *
		 * @return string
		 */
		public static function hash( $data ) {
			if ( null === $data || '' === $data || self::isHashed( $data ) ) {
				return $data;
			}

			return hash( 'sha256', $data, false );
		}

		/**
		 * Normalize a customer information parameter the way Meta expects it before hashing.
		 * Values that are already hashed are returned untouched.
		 *
		 * @see https://developers.facebook.com/docs/marketing-api/conversions-api/parameters/customer-information-parameters
		 *
		 * @param string $key Meta parameter key (em, ph, fn, ln, ct, st, zp, country, ge, db, dobd, dobm, doby).
		 * @param mixed  $value Raw value.
		 * @param string $country_code Billing country, used to complete phone numbers and zip codes.
		 *
		 * @return string
		 */
		public static function normalize( $key, $value, $country_code = '' ) {
			if ( ! is_scalar( $value ) ) {
				return '';
			}
			$value = trim( (string) $value );
			if ( '' === $value || self::isHashed( $value ) ) {
				return $value;
			}
			$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );

			switch ( $key ) {
				case 'em':
					return $lower;
				case 'ph':
					return self::normalize_phone( $value, $country_code );
				case 'fn':
				case 'ln':
					// Meta: "Lowercase only with no punctuation" (the punctuation set of Meta's pixel and
					// Parameter Builder). A space inside a compound name (Maria Grazia) is kept.
					return trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[!"#$%&\'()*+,\-.\/:;<=>?@\[\\\\\]^_`{|}~]+/u', '', $lower ) ) );
				case 'ct':
				case 'st':
					return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', $lower );
				case 'country':
					return (string) preg_replace( '/[^a-z]+/', '', $lower );
				case 'zp':
					if ( 'US' === strtoupper( (string) $country_code ) ) {
						return substr( (string) preg_replace( '/\D+/', '', $value ), 0, 5 );
					}

					return (string) preg_replace( '/[\s\-]+/', '', $lower );
				case 'ge':
					$initial = substr( $lower, 0, 1 );

					return in_array( $initial, array( 'f', 'm' ), true ) ? $initial : '';
				case 'db':
				case 'dobd':
				case 'dobm':
				case 'doby':
					return (string) preg_replace( '/\D+/', '', $value );
			}

			return $value;
		}

		/**
		 * Digits only, with the country calling code and without a leading +.
		 * A number starting with + or 00 is taken as international; any other number is national and
		 * gets the calling code of the billing country (store base country when unknown).
		 *
		 * @param string $phone Raw phone.
		 * @param string $country_code ISO 3166-1 alpha-2 billing country.
		 *
		 * @return string
		 */
		public static function normalize_phone( $phone, $country_code = '' ) {
			$digits = (string) preg_replace( '/\D+/', '', $phone );
			if ( '' === $digits ) {
				return '';
			}
			if ( 0 === strpos( $phone, '+' ) ) {
				return $digits;
			}
			if ( 0 === strpos( $digits, '00' ) ) {
				return substr( $digits, 2 );
			}
			if ( ! function_exists( 'WC' ) || ! WC()->countries instanceof WC_Countries ) {
				return $digits;
			}

			$country_code = strtoupper( (string) $country_code );
			if ( 2 !== strlen( $country_code ) ) {
				$country_code = WC()->countries->get_base_country();
			}
			$calling_code = WC()->countries->get_country_calling_code( $country_code );
			$calling_code = (string) preg_replace( '/\D+/', '', is_array( $calling_code ) ? reset( $calling_code ) : $calling_code );
			if ( '' === $calling_code ) {
				return $digits;
			}

			// Italy, San Marino and Vatican City keep the leading 0 after the country code; elsewhere it is a trunk prefix.
			if ( ! in_array( $country_code, array( 'IT', 'SM', 'VA' ), true ) ) {
				$digits = ltrim( $digits, '0' );
			}

			// A number under 6 digits is not a phone number to complete (as in Meta's pixel).
			if ( strlen( $digits ) < 6 ) {
				return $digits;
			}

			/*
			 * As Meta's pixel does, digits already starting with the calling code are taken as international
			 * (WFFN_Common::sanitize_advanced_matching_param() strips the +). Where a national number has a
			 * fixed length, a number of exactly that length is national even when it starts with the calling
			 * code: an Italian 393 mobile, an Indian 91 mobile, a French 03 33 landline.
			 */
			$national_length = array(
				'US' => 10,
				'CA' => 10,
				'IN' => 10,
				'IT' => 10,
				'GB' => 10,
				'FR' => 9,
				'ES' => 9,
				'PT' => 9,
			);
			$is_national     = isset( $national_length[ $country_code ] ) && strlen( $digits ) === $national_length[ $country_code ];
			if ( ! $is_national && 0 === strpos( $digits, $calling_code ) ) {
				return $digits;
			}

			return $calling_code . $digits;
		}

		/**
		 * @param string $pii PII data to check if its hashed.
		 *
		 * @return bool
		 */
		public static function isHashed( $pii ) {
			// it could be sha256 or md5
			return preg_match( '/^[A-Fa-f0-9]{64}$/', $pii ) || preg_match( '/^[a-f0-9]{32}$/', $pii );
		}

		/**
		 * Gets an email address, in lowercase.
		 *
		 * @return string
		 */
		public function getEmail() {
			return $this->container['email'];
		}

		/**
		 * Gets a phone number
		 *
		 * @return string
		 */
		public function getPhone() {
			return $this->container['phone'];
		}

		/**
		 * Gets gender.
		 *
		 * @return string
		 */
		public function getGender() {
			return $this->container['gender'];
		}

		/**
		 * Gets Date Of Birth.
		 *
		 * @return string
		 */
		public function getDateOfBirth() {
			return $this->container['date_of_birth'];
		}

		/**
		 * Gets Last Name.
		 *
		 * @return string
		 */
		public function getLastName() {
			return $this->container['last_name'];
		}

		/**
		 * Gets First Name.
		 *
		 * @return string
		 */
		public function getFirstName() {
			return $this->container['first_name'];
		}

		/**
		 * Gets city.
		 *
		 * @return string
		 */
		public function getCity() {
			return $this->container['city'];
		}

		/**
		 * Gets state.
		 *
		 * @return string
		 */
		public function getState() {
			return $this->container['state'];
		}

		/**
		 * Gets zip code
		 *
		 * @return string
		 */
		public function getZipCode() {
			return $this->container['zip_code'];
		}

		/**
		 * Gets country code.
		 *
		 * @return string
		 */
		public function getCountryCode() {
			return $this->container['country_code'];
		}

		/**
		 * Gets the date of birth day.
		 *
		 * @return string
		 */
		public function getDobd() {
			return $this->container['dobd'];
		}

		/**
		 * Gets the date of birth month.
		 *
		 * @return string
		 */
		public function getDobm() {
			return $this->container['dobm'];
		}

		/**
		 * Gets the date of birth year.
		 *
		 * @return string
		 */
		public function getDoby() {
			return $this->container['doby'];
		}

		/**
		 * Extracts the IP Address from the PHP Request Context.
		 *
		 * @return string
		 */
		public function getIpAddress() {
			return $this->container['client_ip_address'];
		}

		/**
		 * Extracts the HTTP User Agent from the PHP Request Context.
		 *
		 * @return string
		 */
		public function getHttpUserAgent() {
			return $this->container['client_user_agent'];
		}

		/**
		 * Extracts the FBC cookie from the PHP Request Context.
		 *
		 * @return string
		 */
		public function getFbc() {
			return $this->container['fbc'];
		}

		/**
		 * Extracts the FBP cookie from the PHP Request Context.
		 *
		 * @return string
		 */
		public function getFbp() {

			return $this->container['fbp'];
		}

		public function getExternalId() {
			return $this->container['external_id'];
		}

		public function get_api_url() {
			return $this->api_url . '/' . $this->version . '/' . $this->pixel_id . '/events';
		}

		public function get_request_body() {
			return $this->body;
		}

		public function set_user_data( $data = array() ) {
			$this->container['email']             = ! empty( $data['email'] ) ? $data['email'] : ( isset( $data['em'] ) ? $data['em'] : null );
			$this->container['phone']             = ! empty( $data['phone'] ) ? $data['phone'] : ( isset( $data['ph'] ) ? $data['ph'] : null );
			$this->container['gender']            = isset( $data['gender'] ) ? $data['gender'] : null;
			$this->container['date_of_birth']     = isset( $data['date_of_birth'] ) ? $data['date_of_birth'] : null;
			$this->container['last_name']         = ! empty( $data['last_name'] ) ? $data['last_name'] : ( isset( $data['ln'] ) ? $data['ln'] : null );
			$this->container['first_name']        = ! empty( $data['first_name'] ) ? $data['first_name'] : ( isset( $data['fn'] ) ? $data['fn'] : null );
			$this->container['city']              = ! empty( $data['city'] ) ? $data['city'] : ( isset( $data['ct'] ) ? $data['ct'] : null );
			$this->container['state']             = ! empty( $data['state'] ) ? $data['state'] : ( isset( $data['st'] ) ? $data['st'] : null );
			$this->container['dobd']              = isset( $data['dobd'] ) ? $data['dobd'] : null;
			$this->container['dobm']              = isset( $data['dobm'] ) ? $data['dobm'] : null;
			$this->container['doby']              = isset( $data['doby'] ) ? $data['doby'] : null;
			$this->container['country_code']      = ! empty( $data['country_code'] ) ? $data['country_code'] : ( isset( $data['country'] ) ? $data['country'] : null );
			$this->container['zip_code']          = ! empty( $data['zip_code'] ) ? $data['zip_code'] : ( isset( $data['zp'] ) ? $data['zp'] : null );
			$this->container['client_user_agent'] = isset( $data['client_user_agent'] ) ? $data['client_user_agent'] : null;
			$this->container['client_ip_address'] = isset( $data['client_ip_address'] ) ? $data['client_ip_address'] : null;
			$this->container['fbp']               = isset( $data['fbp'] ) ? $data['fbp'] : null;
			$this->container['fbc']               = isset( $data['fbc'] ) ? $data['fbc'] : null;
			$this->container['fbp']               = isset( $data['_fbp'] ) ? $data['_fbp'] : $this->container['fbp'];
			$this->container['fbc']               = isset( $data['_fbc'] ) ? $data['_fbc'] : $this->container['fbc'];
			$this->container['external_id']       = isset( $data['external_id'] ) ? $data['external_id'] : null;
		}

		public function get_response_body() {
			return $this->response_body;
		}

		public function set_event_id( $event_id ) {
			return $this->container['event_id'] = $event_id;
		}

		public function set_test_event_code( $event_code ) {
			$this->test_event_code = $event_code;
		}

		public function set_partner_agent( $partner_agent ) {
			$this->partner_agent = $partner_agent;
		}

		/**
		 * Extracts the URI from the PHP Request Context.
		 *
		 * @return string
		 */
		public function getRequestUri() {
			return $this->container['reuqesturi'];
		}
	}
}
