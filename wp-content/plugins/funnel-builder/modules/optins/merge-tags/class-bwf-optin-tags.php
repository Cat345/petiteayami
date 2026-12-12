<?php
defined( 'ABSPATH' ) || exit; // Exit if accessed directly

if ( ! class_exists( 'BWF_Optin_Tags' ) ) {
	#[\AllowDynamicProperties]
	class BWF_Optin_Tags {

		/**
		 * @var BWF_Optin_Tags $optin
		 */
		private $optin = null;
		public $id;
		public $email;
		public $optin_first_name;
		public $optin_last_name;
		public $optin_phone;
		public $optin_custom;
		public $shortcodes = array(
			'id',
			'first_name',
			'last_name',
			'email',
			'phone',
			'custom',

		);

		public function __construct() {
			add_action( 'init', array( $this, 'maybe_set_optin' ) );

			foreach ( $this->shortcodes as $code ) {
				/** Submitted optin values, printed by WordPress -- escape at the boundary. */
				add_shortcode(
					'wfop_' . $code,
					function ( $atts = array() ) use ( $code ) {
						return esc_html( (string) call_user_func( array( $this, 'get_' . $code ), $atts ) );
					}
				);
			}
			add_action( 'wp_head', array( $this, 'localize_optin_submitted_data' ) );
		}

		private static $ins = null;

		/**
		 * @return BWF_Optin_Tags|null
		 */
		public static function get_instance() {
			if ( null === self::$ins ) {
				self::$ins = new self();
			}

			return self::$ins;
		}

		public function set_optin( $bwf_optin ) {
			$this->optin = $bwf_optin;
		}

		/**
		 * @return BWF_Optin_Tags
		 */
		public function get_optin() {
			return $this->optin;
		}

		public function get_id( $attr ) {
			if ( isset( $this->get_optin()->id ) && ! empty( $this->get_optin()->id ) ) {
				return $this->get_optin()->id;
			}

			return $this->get_default( $attr, 'id' );
		}

		public function get_first_name( $attr ) {
			if ( isset( $this->get_optin()->optin_first_name ) && ! empty( $this->get_optin()->optin_first_name ) ) {
				return $this->get_optin()->optin_first_name;
			}

			return $this->get_default( $attr, 'first_name' );
		}

		public function get_last_name( $attr ) {
			if ( isset( $this->get_optin()->optin_last_name ) && ! empty( $this->get_optin()->optin_last_name ) ) {
				return $this->get_optin()->optin_last_name;
			}

			return $this->get_default( $attr, 'last_name' );
		}

		public function get_email( $attr ) {
			if ( isset( $this->get_optin()->email ) && ! empty( $this->get_optin()->email ) ) {
				return $this->get_optin()->email;
			}

			return $this->get_default( $attr, 'email' );
		}

		public function get_phone( $attr ) {
			if ( isset( $this->get_optin()->optin_phone ) && ! empty( $this->get_optin()->optin_phone ) ) {
				return $this->get_optin()->optin_phone;
			}

			return $this->get_default( $attr, 'phone' );
		}

		public function get_custom( $attr ) {
			$key = isset( $attr['key'] ) ? $attr['key'] : '';
			if ( $key !== '' && ( isset( $this->get_optin()->$key ) && ! empty( $this->get_optin()->$key ) ) ) {
				return $this->get_optin()->$key;
			}

			return $this->get_default( $attr, 'custom' );
		}

		public function get_default( $attr, $key ) {
			if ( isset( $attr['default'] ) ) {
				return esc_html( $attr['default'] );
			}

			return '';
		}

		public function maybe_set_optin( $opid = '' ) {

			if ( $opid === '' ) {
				$opid = sanitize_text_field( filter_input( INPUT_GET, 'opid', FILTER_CALLBACK, array( 'options' => 'sanitize_text_field' ) ) );
			}

			/**
			 * The opid is the credential for this record -- the funnel session is not.
			 *
			 * `wffn-si` is a carrier, not a credential: it is accepted from the query string
			 * on purpose, so the funnel session survives full-page caching and the loss of the
			 * `wffn_si` cookie. That means any visitor can present a key of their own choosing,
			 * so resolving the opid from the session printed the contact record of whoever last
			 * used that key -- CVE-2026-133358 (#9926).
			 *
			 * The opid itself is `md5( bwf_generate_random_bytes( 32 ) )` and only ever reaches
			 * a browser on the redirect this plugin hands the visitor after their own submit, so
			 * it is what proves entitlement here -- the same model WooCommerce uses for the order
			 * key. Accept it from the request, or from the explicit argument the submit handler
			 * passes on the request that created the record. Never from the session.
			 */
			if ( empty( $opid ) ) {
				return;
			}
			$bwf_optin = WFFN_DB_Optin::get_instance();
			$optin     = $bwf_optin->get_contact_by_opid( $opid );

			if ( empty( $optin ) || ( $optin->id === 0 && $optin->email !== '' ) ) {
				return;
			}

			$data = json_decode( $optin->data );
			if ( ! is_object( $data ) ) {
				$data = new stdClass();
			}
			$data->id    = $optin->id;
			$data->email = $optin->email;

			$this->set_optin( $data );
		}

		/**
		 * localize optin form posted data for support js for compatible send data in js variable
		 *
		 * @return void
		 */
		public function localize_optin_submitted_data() {
			if ( empty( $this->get_optin() ) ) {
				return;
			}
			/**
			 * not set default value
			 */
			$is_default = array();

			$wffnOptinData = apply_filters(
				'wffn_localize_optin_submitted_data',
				array(
					'id'         => $this->get_id( $is_default ),
					'first_name' => $this->get_first_name( $is_default ),
					'last_name'  => $this->get_last_name( $is_default ),
					'email'      => $this->get_email( $is_default ),
					'phone'      => $this->get_phone( $is_default ),
				),
				$this->optin
			);

			if ( is_array( $wffnOptinData ) && count( $wffnOptinData ) > 0 ) { ?>
				<script type="text/javascript">
					let wffnOptinData =<?php echo wp_json_encode( $wffnOptinData ); ?>;
				</script>
				<?php
			}
		}
	}

	BWF_Optin_Tags::get_instance();
}
