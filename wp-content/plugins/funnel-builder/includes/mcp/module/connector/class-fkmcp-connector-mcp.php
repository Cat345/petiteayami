<?php
/**
 * The MCP endpoint: stateless JSON-RPC over the WordPress Abilities API. Only
 * initialize, ping, tools/list and tools/call exist, because those are the
 * only methods the gateway forwards (spec 9). No sessions, no SSE, no batches.
 */

defined( 'ABSPATH' ) || exit;

final class FKMCP_Connector_Mcp {
	const PROTOCOL    = '2025-06-18';
	const PREFIX      = 'funnelkit/'; // the namespace the module's registry registers the family under
	const NAME_MAX    = 256; // longest name from the wire looked at: bounds the matching, far above any name WordPress registers in practice
	const TOOL_MAX    = 64; // longest tool name a client accepts; a longer one may make it drop the server's whole list
	const PAGE_BYTES  = 120000; // JSON bytes of tool items per tools/list page; the gateway reads 200 KB per reply
	const MESSAGE_MAX = 1000; // characters of structuredContent.error.message; the longest message we author is ~330

	/** The WordPress capability every third-party ability needs, whatever the ability's own check says. */
	const THIRD_PARTY_CAP = 'manage_options';

	/** The error classes structuredContent.error.code may hold - the FunnelKit AI gateway counts failed calls by them. */
	const ERROR_CLASSES = array(
		'missing_argument',
		'invalid_argument',
		'not_found',
		'permission_denied',
		'license_required',
		'plugin_incompatible',
		'conflict',
		'rate_limited',
		'result_too_large',
		'internal_error',
		'ai_disabled',
		'writes_paused',
	);

	/** Refusal codes (the Abilities API's, the module's, the packs') whose class their name does not say. */
	const ERROR_CLASS_OF = array(
		'ability_invalid_permissions' => 'permission_denied',
		'ai_disabled'                 => 'ai_disabled',
		'writes_paused'               => 'writes_paused',
		'fkmcp_forbidden'             => 'permission_denied',
		'fkmcp_rate_limited'          => 'rate_limited',
		'fkmcp_result_too_large'      => 'result_too_large',
		'fkmcp_plugin_missing'        => 'plugin_incompatible',
		'fkmcp_unknown_tool'          => 'not_found',
		'fkmcp_pro_required'          => 'license_required',
		'fkmcp_search_required'       => 'missing_argument',
		'fkmcp_ask_clone_or_new'      => 'missing_argument',
		'fkmcp_needs_template'        => 'missing_argument',
		'fkmcp_needs_steps'           => 'missing_argument',
		'fkmcp_needs_mode'            => 'missing_argument',
		'fkmcp_stale'                 => 'conflict',
		'fkmcp_review_stale'          => 'conflict',
		'fkmcp_stale_template'        => 'conflict',
		'fkmcp_exists'                => 'conflict',
		'fkmcp_busy'                  => 'conflict',
		'fkmcp_checksum_mismatch'     => 'conflict',
		'fkmcp_controller_exit'       => 'internal_error',
		'fkmcp_exception'             => 'internal_error',
		'fkmcp_registry_unavailable'  => 'internal_error',
		'source_fault'                => 'internal_error', // another plugin's fault: its own status must not choose the class (FKMCP_Connector_Router::fault())
	);

	/** Any other refusal code, by what its name ends in. */
	const ERROR_CLASS_BY_SUFFIX = array(
		'_not_found'   => 'not_found',
		'_unavailable' => 'plugin_incompatible',
		'_missing'     => 'plugin_incompatible',
		'_failed'      => 'internal_error',
		'_required'    => 'missing_argument',
		'_stale'       => 'conflict',
	);

	/** Then by the HTTP status the registry attached (FKMCP_Registry::ERROR_STATUS). */
	const ERROR_CLASS_BY_STATUS = array(
		400 => 'invalid_argument',
		401 => 'permission_denied',
		403 => 'permission_denied',
		404 => 'not_found',
		409 => 'conflict',
		413 => 'result_too_large',
		429 => 'rate_limited',
		501 => 'plugin_incompatible',
	);

	/**
	 * The status a refusal reports when its WP_Error carried none, so the
	 * gateway's log always names the kind of failure. Roughly the reverse of
	 * ERROR_CLASS_BY_STATUS; a class missing here reports 500.
	 */
	const STATUS_OF_CLASS = array(
		'missing_argument'    => 400,
		'invalid_argument'    => 400,
		'not_found'           => 404,
		'permission_denied'   => 403,
		'license_required'    => 403,
		'plugin_incompatible' => 501,
		'conflict'            => 409,
		'rate_limited'        => 429,
		'result_too_large'    => 413,
		'internal_error'      => 500,
		'ai_disabled'         => 403,
		'writes_paused'       => 403,
	);

	/** True for a non-empty sequential list; false for an empty array or an object. */
	private static function is_list( array $a ) {
		return ! empty( $a ) && array_keys( $a ) === range( 0, count( $a ) - 1 );
	}

	/** One JSON-RPC message in, one response array out. */
	public static function handle( $body, array $headers, $user_id ) {
		// Approving the first AI client is what turns AI connections on, so until then
		// FunnelKit AI's discovery still has to get the sign-in challenge that names
		// this store's metadata. A signed-in call is refused by gate(), as ai_disabled.
		if ( (int) $user_id < 1 ) {
			return FKMCP_Connector_Bearer::unauthorized();
		}

		$msg = json_decode( (string) $body, true );

		if ( ! is_array( $msg ) ) {
			return self::json( self::error( null, -32700, 'Parse error' ) );
		}

		if ( isset( $msg[0] ) ) {
			return self::json( self::error( null, -32600, 'Invalid Request: batches are not supported' ) );
		}

		$id = array_key_exists( 'id', $msg ) ? $msg['id'] : null;

		if ( null !== $id && ! is_string( $id ) && ! is_int( $id ) && ! is_float( $id ) ) {
			return self::json( self::error( null, -32600, 'Invalid Request: id must be a string or a number' ) );
		}

		if ( ! isset( $msg['jsonrpc'] ) || '2.0' !== $msg['jsonrpc'] || ! isset( $msg['method'] ) || ! is_string( $msg['method'] ) ) {
			return self::json( self::error( $id, -32600, 'Invalid Request' ) );
		}

		if ( null === $id ) {
			return array(
				'status'  => 202,
				'headers' => array(),
				'empty'   => true,
			); // a notification
		}

		$params = ( isset( $msg['params'] ) && is_array( $msg['params'] ) ) ? $msg['params'] : array();

		switch ( $msg['method'] ) {
			case 'initialize':
				return self::json( self::result( $id, self::initialize( $headers ) ) );
			case 'ping':
				return self::json( self::result( $id, new stdClass() ) );
			case 'tools/list':
				$gate = self::gate( $id );
				return self::json( true === $gate ? self::tools_list( $id, $params ) : $gate );
			case 'tools/call':
				$gate = self::gate( $id );
				return self::json( true === $gate ? self::call( $id, $params ) : $gate );
			default:
				return self::json( self::error( $id, -32601, 'Method not found' ) );
		}
	}

	/** The module registry, loaded on demand (it loads lazily); false when it is absent or failed to load. */
	private static function registry() {
		if ( ! class_exists( 'FKMCP_Registry', false ) && class_exists( 'FKMCP_Module', false ) ) {
			try {
				FKMCP_Module::load_runtime();
			} catch ( Throwable $e ) {
				return false;
			}
		}

		return class_exists( 'FKMCP_Registry', false );
	}

	/**
	 * FKA's request-level gate (logged in, read access, transport rate limit): true, or an isError result.
	 * Fails closed when the module is there but its registry would not load; open only without the
	 * module at all (the connector's unit tests).
	 */
	private static function gate( $id ) {
		$verdict = self::access();

		return true === $verdict ? true : self::result( $id, self::error_result( $verdict ) );
	}

	/**
	 * The request-level verdict tools/list, tools/call and the ability endpoints share:
	 * true, or a WP_Error whose code the refusal is classed by (ai_disabled,
	 * fkmcp_registry_unavailable, the transport gate's own, fkmcp_forbidden).
	 *
	 * @return true|WP_Error
	 */
	public static function access() {
		if ( ! FKMCP_Connector_Bearer::enabled() ) {
			return new WP_Error( 'ai_disabled', __( 'AI connections are switched off in FunnelKit settings. Tell the user to switch them on under FunnelKit > FunnelKit AI.', 'funnel-builder' ), array( 'status' => 403 ) );
		}

		if ( ! class_exists( 'FKMCP_Module', false ) ) {
			return true;
		}

		if ( ! self::registry() ) {
			return new WP_Error(
				'fkmcp_registry_unavailable',
				__( 'The FunnelKit tools could not be loaded. Try again shortly.', 'funnel-builder' ),
				array(
					'status'       => 500,
					'fkai_message' => 'The FunnelKit tool registry did not load.',
				)
			);
		}

		$verdict = FKMCP_Registry::transport_gate();

		if ( true === $verdict || is_wp_error( $verdict ) ) {
			return $verdict;
		}

		return new WP_Error(
			'fkmcp_forbidden',
			__( "You don't have permission to use these tools.", 'funnel-builder' ),
			array(
				'status'       => 403,
				'fkai_message' => 'The user may not use the FunnelKit tools.',
			)
		);
	}

	private static function initialize( array $headers ) {
		$asked   = isset( $headers['mcp-protocol-version'] ) ? (string) $headers['mcp-protocol-version'] : '';
		$version = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $asked ) ? $asked : self::PROTOCOL;

		$result = array(
			'protocolVersion' => $version,
			'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
			'serverInfo'      => array(
				'name'    => 'FunnelKit',
				'version' => FKMCP_VERSION,
			),
			'instructions'    => self::registry() ? FKMCP_Registry::server_instructions() : '',
		);

		return $result;
	}

	/**
	 * What the FunnelKit AI gateway splits failure rates by, as `_meta.fkai_store`
	 * on every JSON-RPC result (initialize, ping, tools/list, tools/call and the
	 * gate's refusals), so a call is traceable to the code that answered it on
	 * its own: the host plugin, its version, its Pro companion's version and the
	 * license level its Pro tools answer by, plus `module`, the version of the
	 * module copy that booted, and `plugins`, the version every active FunnelKit
	 * plugin registers (plugin_versions()). The host decides its keys
	 * (FKMCP_Host::store_meta()); nothing when no host is registered, as in the
	 * connector's own tests.
	 */
	private static function with_store_meta( array $result ) {
		$meta = self::store_meta();

		if ( array() !== $meta ) {
			$result['_meta'] = array( 'fkai_store' => $meta );
		}

		return $result;
	}

	/**
	 * The `fkai_store` object (see with_store_meta()); the ability endpoints send it as meta.fkai_store.
	 * The module version goes out whether or not a host is registered: the gateway compares replies by it.
	 */
	public static function store_meta() {
		$meta = array();

		if ( class_exists( 'FKMCP_Hosts', false ) && array() !== FKMCP_Hosts::all() ) {
			$host = FKMCP_Hosts::primary();
			$meta = $host ? $host->store_meta() : array();
			$meta = is_array( $meta ) ? $meta : array();
		}

		$plugins = self::plugin_versions();

		if ( array() !== $plugins ) {
			$meta['plugins'] = $plugins;
		}

		$version = self::version();

		if ( '' !== $version ) {
			$meta['module'] = $version;
		}

		return $meta;
	}

	/**
	 * Every FunnelKit plugin's own version, as each registers it on the
	 * `fkmcp_plugin_versions` filter: its plugin slug => its version, for example
	 * array( 'funnel-builder' => '3.17.0' ). Whichever copy of the module booted,
	 * every active plugin adds its own entry. A key that is not a plain slug or a
	 * version clean_version() refuses is left out.
	 *
	 * @return array<string, string> Sorted by slug.
	 */
	public static function plugin_versions() {
		$out = array();

		foreach ( (array) apply_filters( 'fkmcp_plugin_versions', array() ) as $slug => $version ) {
			$version = is_scalar( $version ) ? self::clean_version( (string) $version ) : '';

			if ( is_string( $slug ) && 1 === preg_match( '/^[a-z0-9_-]{1,64}$/D', $slug ) && '' !== $version ) {
				$out[ $slug ] = $version;
			}
		}

		ksort( $out, SORT_STRING );

		return $out;
	}

	/**
	 * What a reply sent before sign-in may say about the store: the module version only, never
	 * the plugin versions or the license level store_meta() carries.
	 */
	public static function public_meta() {
		$version = self::version();

		return '' !== $version ? array( 'module' => $version ) : array();
	}

	/** The module version as the gateway reads it, '' when FKMCP_VERSION is not defined or not a plain version. */
	public static function version() {
		return defined( 'FKMCP_VERSION' ) ? self::clean_version( (string) FKMCP_VERSION ) : '';
	}

	/** Up to 32 characters of A-Z a-z 0-9 . + _ -, else ''. */
	public static function clean_version( $version ) {
		return 1 === preg_match( '/^[A-Za-z0-9.+_-]{1,32}$/D', (string) $version ) ? (string) $version : '';
	}

	/**
	 * Every ability the current user may run through the connector: the family's (funnelkit/*, sublium/*)
	 * the way each one's own check says, and every other registered ability for a user with
	 * THIRD_PARTY_CAP - when it is a write, only while writes are admitted. A third-party ability's
	 * own permission check is asked at call time with the call's input, not here: WooCommerce's
	 * order-notes-query and order-add-note answer false without an order id, which would hide
	 * two of the five abilities reviewed.
	 *
	 * @param bool $family_only Only the family's, as the consent screen counts them.
	 *
	 * @return WP_Ability[]
	 */
	public static function tools_for_user( $family_only = false ) {
		$out = array();

		foreach ( wp_get_abilities() as $ability ) {
			if ( self::is_family( $ability ) ) {
				if ( true === $ability->check_permissions() ) {
					$out[] = $ability;
				}

				continue;
			}

			if ( ! $family_only && self::third_party_open( $ability ) ) {
				$out[] = $ability;
			}
		}

		return $out;
	}

	/** The namespace of an ability name: woocommerce for woocommerce/product-create. */
	public static function namespace_of( $ability_name ) {
		return (string) strstr( (string) $ability_name, '/', true );
	}

	/**
	 * Whether an ability is the FunnelKit family's: the very ability the module's own registry
	 * registered from a host's pack (FKMCP_Registry::serves()). A namespace is not an author - any
	 * plugin can register under funnelkit/ or sublium/ - so the name decides nothing: an ability the
	 * registry did not register takes the third-party road (the floor, the write switch, the host's
	 * wrapper, fkai_source, no licence), whatever it is called.
	 *
	 * @param WP_Ability|string $ability The ability, or its registered name.
	 *
	 * @return bool
	 */
	public static function is_family( $ability ) {
		if ( is_string( $ability ) ) {
			$ability = wp_has_ability( $ability ) ? wp_get_ability( $ability ) : null;
		}

		if ( ! is_object( $ability ) ) {
			return false;
		}

		if ( self::registry() ) {
			return FKMCP_Registry::serves( $ability );
		}

		// No module at all, only the connector (its own unit tests): nothing registered the family, the namespace stands in.
		return ! class_exists( 'FKMCP_Module', false ) && 0 === strpos( $ability->get_name(), self::PREFIX );
	}

	/** Whether an ability changes anything: whatever does not say it is read-only is a write. */
	public static function is_write( $ability ) {
		$annotations = $ability->get_meta_item( 'annotations', array() );

		// Strictly true, as the abilities list reports read_only: a "false" string or a 1 is not a promise.
		return ! ( is_array( $annotations ) && isset( $annotations['readonly'] ) && true === $annotations['readonly'] );
	}

	/**
	 * The floor for an ability of another plugin: the user holds THIRD_PARTY_CAP, and for a write the
	 * hosts admit writes. The ability's own permission check comes after, with the call's input.
	 */
	public static function third_party_open( $ability ) {
		if ( ! current_user_can( self::THIRD_PARTY_CAP ) ) {
			return false;
		}

		return ! self::is_write( $ability ) || ! class_exists( 'FKMCP_Registry', false ) || FKMCP_Registry::writes_allowed();
	}

	/** One page of tools, stopping under PAGE_BYTES (a real store lists 144 tools ≈ 360 KB); cursor = next offset. */
	private static function tools_list( $id, array $params ) {
		$cursor = array_key_exists( 'cursor', $params ) ? $params['cursor'] : '0';

		if ( ! is_string( $cursor ) || 1 !== preg_match( '/^\d{1,9}$/', $cursor ) ) {
			return self::error( $id, -32602, 'Invalid params: cursor' );
		}

		$all = array_values(
			array_filter(
				self::tools_for_user(),
				static function ( $ability ) {
					return self::is_family( $ability ) || strlen( self::tool_name( $ability ) ) <= self::TOOL_MAX;
				}
			)
		);

		$total = count( $all );
		$items = array();
		$bytes = 0;

		for ( $i = (int) $cursor; $i < $total; $i++ ) {
			$item = self::tool_item( $all[ $i ] );
			$size = strlen( (string) wp_json_encode( $item ) );

			if ( $items && $bytes + $size > self::PAGE_BYTES ) {
				break;
			}

			$items[] = $item;
			$bytes  += $size;
		}

		$result = array( 'tools' => $items );

		if ( $i < $total ) {
			$result['nextCursor'] = (string) $i;
		}

		return self::result( $id, $result );
	}

	/**
	 * The name a tool is listed under. The family keeps funnelkit-<slug>. Any other ability is
	 * <namespace>__<slug>: an MCP tool name cannot hold the "/" of the ability name, and WordPress
	 * ability names hold lowercase letters, digits and dashes only, so a double underscore cannot
	 * occur in one and ability_for() reads the name back without a guess.
	 *
	 * @param WP_Ability|string $ability The ability, or its registered name.
	 *
	 * @return string
	 */
	public static function tool_name( $ability ) {
		$ability_name = is_object( $ability ) ? (string) $ability->get_name() : (string) $ability;
		$namespace    = self::namespace_of( $ability_name );
		$slug         = substr( $ability_name, strlen( $namespace ) + 1 );

		return $namespace . ( self::is_family( $ability ) ? '-' : '__' ) . $slug;
	}

	/**
	 * The ability behind a tool name: its own registered name (woocommerce/product-create, which is
	 * what the gateway sends), the listed spelling (woocommerce__product-create), or for the family
	 * the older spellings with - or _ after the namespace (funnelkit-get-funnels, funnelkit_get_funnels).
	 * A name that is none of them, or an ability that is not registered, is null.
	 */
	public static function ability_for( $tool_name ) {
		if ( ! is_string( $tool_name ) ) {
			return null;
		}

		// What WordPress allows in each half of an ability name (WP_Abilities_Registry::register()).
		$wp_name = '[a-z0-9-]+';

		if ( strlen( $tool_name ) > self::NAME_MAX ) {
			return null;
		}

		if ( 1 === preg_match( '#^(' . $wp_name . ')/(' . $wp_name . ')$#', $tool_name, $m ) || 1 === preg_match( '#^(' . $wp_name . ')__(' . $wp_name . ')$#', $tool_name, $m ) ) {
			$name = $m[1] . '/' . $m[2];

			return wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		}

		// The family's older spellings. They only find the ability; which road it takes is is_family()'s.
		if ( 1 !== preg_match( '#^funnelkit[-_/]([a-z0-9_-]+)$#', $tool_name, $m ) ) {
			return null;
		}

		foreach ( array( self::PREFIX . $m[1], self::PREFIX . str_replace( '_', '-', $m[1] ) ) as $name ) {
			if ( wp_has_ability( $name ) ) {
				return wp_get_ability( $name );
			}
		}

		return null;
	}

	public static function tool_item( $ability ) {
		$item = array(
			'name'        => self::tool_name( $ability ),
			'title'       => (string) $ability->get_label(),
			'description' => trim( (string) $ability->get_description() ),
			'inputSchema' => self::object_schema( $ability->get_input_schema() ),
		);

		$output = self::output_schema( $ability );
		if ( null !== $output ) {
			$item['outputSchema'] = $output;
		}

		$annotations = array( 'title' => (string) $ability->get_label() );
		$hints       = array(
			'readonly'    => 'readOnlyHint',
			'destructive' => 'destructiveHint',
			'idempotent'  => 'idempotentHint',
		);
		$meta        = $ability->get_meta_item( 'annotations', array() );

		foreach ( $hints as $key => $hint ) {
			if ( is_array( $meta ) && isset( $meta[ $key ] ) && is_bool( $meta[ $key ] ) ) {
				$annotations[ $hint ] = $meta[ $key ];
			}
		}

		$item['annotations'] = $annotations;

		$meta = self::ability_meta( $ability );

		if ( array() !== $meta ) {
			$item['_meta'] = $meta;
		}

		return $item;
	}

	/**
	 * What the gateway reads beside an ability: for the family its licence, for any other ability the
	 * plugin that registered it and that plugin's version (fkai_source) and no licence at all - a
	 * third-party ability is free, and a licence it declares itself is not believed.
	 *
	 * @return array
	 */
	public static function ability_meta( $ability ) {
		$meta = array();

		if ( self::is_family( $ability ) ) {
			$license = $ability->get_meta_item( 'fkai_license', null );

			if ( is_array( $license ) ) {
				$meta['fkai_license'] = $license;
			}

			return $meta;
		}

		$source = FKMCP_Connector_Source::of( $ability );

		if ( null !== $source ) {
			$meta['fkai_source'] = $source;
		}

		return $meta;
	}

	/** MCP input schemas must describe an object; anything else is wrapped under "input". */
	public static function object_schema( $schema ) {
		if ( ! is_array( $schema ) || empty( $schema ) ) {
			return self::plain_root( array() );
		}

		if ( ! isset( $schema['type'] ) || 'object' === $schema['type'] ) {
			return self::plain_root( $schema );
		}

		return array(
			'type'       => 'object',
			'properties' => array( 'input' => $schema ),
			'required'   => array( 'input' ),
		);
	}

	/** MCP output schemas: wrap non-objects at {result}. Returns null if the ability has no output schema. */
	public static function output_schema( $ability ) {
		$schema = $ability->get_output_schema();

		if ( ! is_array( $schema ) || empty( $schema ) ) {
			return null;
		}

		if ( ! isset( $schema['type'] ) || 'object' === $schema['type'] ) {
			return self::plain_root( $schema );
		}

		return array(
			'type'       => 'object',
			'properties' => array( 'result' => $schema ),
			'required'   => array( 'result' ),
		);
	}

	/**
	 * A schema root the way Claude and ChatGPT accept it: `type: object` with
	 * `properties` and no composition keyword - one at the root makes a client
	 * drop every tool of the server. Root alternatives (contact_id or email, the
	 * Pro notice, one branch per product type) fold into one object: the root's
	 * own properties win, then each branch's in order. A property the branches
	 * pin to a value each (`enum`) lists every value, and `required` keeps what
	 * every alternative requires (all of them, for allOf), so the listed schema
	 * still says what a call must carry and what a property may be. Nothing is
	 * checked less: the Abilities API still validates input against the
	 * ability's own schema.
	 */
	private static function plain_root( array $schema ) {
		foreach ( array( 'anyOf', 'oneOf', 'allOf' ) as $key ) {
			$branches = ( isset( $schema[ $key ] ) && is_array( $schema[ $key ] ) ) ? array_values( array_filter( $schema[ $key ], 'is_array' ) ) : array();
			$root     = ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) ? $schema['properties'] : array();
			$folded   = $root;
			$required = null;
			$declared = array();

			foreach ( $branches as $branch ) {
				$props = ( ! empty( $branch['properties'] ) && is_array( $branch['properties'] ) ) ? $branch['properties'] : array();

				foreach ( $props as $name => $property ) {
					if ( array_key_exists( $name, $root ) ) {
						continue;
					}

					$declared[ $name ] = isset( $declared[ $name ] ) ? $declared[ $name ] + 1 : 1;

					$folded[ $name ] = array_key_exists( $name, $folded ) ? self::merge_enum( $folded[ $name ], $property ) : $property;
				}

				$list     = ( isset( $branch['required'] ) && is_array( $branch['required'] ) ) ? $branch['required'] : array();
				$required = null === $required ? $list : ( 'allOf' === $key ? array_merge( $required, $list ) : array_intersect( $required, $list ) );
			}

			// An alternative that does not mention a property accepts any value for it, so one alternative's pin does not hold for the object (allOf's alternatives all apply).
			if ( 'allOf' !== $key ) {
				foreach ( $declared as $name => $count ) {
					if ( $count < count( $branches ) && is_array( $folded[ $name ] ) ) {
						unset( $folded[ $name ]['enum'], $folded[ $name ]['const'] );
					}
				}
			}

			if ( array() !== $folded ) {
				$schema['properties'] = $folded;
			}

			if ( ! empty( $required ) ) {
				$own                = ( isset( $schema['required'] ) && is_array( $schema['required'] ) ) ? $schema['required'] : array();
				$schema['required'] = array_values( array_unique( array_merge( $own, $required ) ) );
			}

			unset( $schema[ $key ] );
		}

		unset( $schema['not'], $schema['$ref'] );
		$schema['type'] = 'object';

		if ( ! isset( $schema['properties'] ) || array() === $schema['properties'] ) {
			$schema['properties'] = new stdClass();
		}

		return $schema;
	}

	/**
	 * One property seen in two alternatives: the first one's definition, limited to the values of
	 * both when each limits it (an `enum`, or a single `const`), and open when either leaves it
	 * open - the listed schema must not be narrower than what the ability accepts.
	 *
	 * @param mixed $kept  The property as already folded.
	 * @param mixed $other The same property in the next alternative.
	 *
	 * @return mixed
	 */
	private static function merge_enum( $kept, $other ) {
		if ( ! is_array( $kept ) || ! is_array( $other ) ) {
			return $kept;
		}

		$values = static function ( $property ) {
			if ( isset( $property['enum'] ) && is_array( $property['enum'] ) ) {
				return $property['enum'];
			}

			return array_key_exists( 'const', $property ) ? array( $property['const'] ) : null;
		};

		$mine   = $values( $kept );
		$theirs = $values( $other );

		unset( $kept['const'] );

		if ( null === $mine || null === $theirs ) {
			unset( $kept['enum'] );

			return $kept;
		}

		$kept['enum'] = array_values( array_unique( array_merge( $mine, $theirs ), SORT_REGULAR ) );

		return $kept;
	}

	private static function is_wrapped( $ability ) {
		$schema = $ability->get_input_schema();

		return is_array( $schema ) && isset( $schema['type'] ) && 'object' !== $schema['type'];
	}

	private static function call( $id, array $params ) {
		if ( ! isset( $params['name'] ) || ! is_string( $params['name'] ) ) {
			return self::error( $id, -32602, 'Invalid params: name is required' );
		}

		$args = array_key_exists( 'arguments', $params ) ? $params['arguments'] : array();

		if ( ! is_array( $args ) || self::is_list( $args ) ) {
			return self::error( $id, -32602, 'Invalid params: arguments must be an object' );
		}

		try {
			$ability = self::ability_for( $params['name'] );

			if ( ! $ability ) {
				return self::error( $id, -32601, 'Tool not found' );
			}

			$third_party = ! self::is_family( $ability );

			// Withheld, not missing: "not found" would send the agent looking for another tool.
			// A third-party ability's own check needs the call's input, so it runs inside execute(), after validation.
			if ( $third_party ? ! self::third_party_open( $ability ) : true !== $ability->check_permissions() ) {
				return self::result( $id, self::error_result( self::withheld( $ability ), $ability->get_name() ) );
			}

			$input = self::is_wrapped( $ability ) ? ( array_key_exists( 'input', $args ) ? $args['input'] : null ) : $args;

			// Core refuses any non-null input on an ability without an input schema.
			if ( ! self::is_wrapped( $ability ) && empty( $args ) && empty( $ability->get_input_schema() ) ) {
				$input = null;
			}

			$value = $third_party ? FKMCP_Connector_Router::run( $ability, $input ) : $ability->execute( $input );
		} catch ( Throwable $e ) {
			// The tool failed, not the protocol: isError, so the gateway gets the cause and the agent can say so.
			$tool = substr( preg_replace( '/[^a-z0-9_-]/i', '', $params['name'] ), 0, 80 );

			return self::result(
				$id,
				self::refusal(
					'internal_error',
					'fkmcp_exception',
					sprintf( 'Unhandled %s in %s.', get_class( $e ), $tool ),
					__( 'The tool failed on this store. Try again; if it keeps failing, tell the user to contact FunnelKit support.', 'funnel-builder' ),
					self::error_data( ! empty( $ability ) ? array( 'ability' => $ability->get_name() ) : array(), 'internal_error' )
				)
			);
		}

		if ( is_wp_error( $value ) ) {
			if ( FKMCP_Connector_Router::is_invalid_input( $value ) ) {
				$value = new WP_Error( 'ability_invalid_input', self::invalid_input_reason( $ability, $input, $value ), $value->get_error_data() );

				return self::result( $id, self::input_refusal( $value, $ability ) );
			}

			return self::result( $id, self::error_result( $value, $ability->get_name() ) );
		}

		return self::result( $id, self::shape_result( $value ) );
	}

	/**
	 * Arguments that failed the tool's input schema, as a tool error rather than
	 * JSON-RPC -32602 (MCP 2025-11-25, SEP-1303): the agent reads the reason and
	 * the schema's property names and corrects its next call, and the gateway,
	 * which reads only structuredContent.error, logs the reason. A malformed
	 * request (no name, arguments not an object) stays a protocol error in call().
	 *
	 * @param WP_Error   $error   The Abilities API's ability_invalid_input.
	 * @param WP_Ability $ability The tool that refused.
	 *
	 * @return array
	 */
	public static function input_refusal( WP_Error $error, $ability ) {
		$message = (string) $error->get_error_message();
		$reason  = (string) preg_replace( '/^.*?\bReason:\s*/s', '', $message );
		$schema  = self::object_schema( $ability->get_input_schema() );
		$data    = array( 'ability' => $ability->get_name() );

		if ( ! empty( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
			$data['properties'] = array_keys( $schema['properties'] );
		}

		if ( ! empty( $schema['required'] ) && is_array( $schema['required'] ) ) {
			$data['required'] = array_values( $schema['required'] );
		}

		$class = self::error_class( 'ability_invalid_input', $reason );

		return self::refusal(
			$class,
			'ability_invalid_input',
			'Invalid input. ' . self::error_detail( $reason ),
			rtrim( $message, '. ' ) . ". Correct the arguments to match the tool's input schema and call it again.",
			self::error_data( $data, $class )
		);
	}

	/**
	 * Why an input was refused, naming what this call is missing. When every
	 * root alternative pins one property to fixed values (create-automation's
	 * source, describe-automation-part's kind), core reports the first
	 * alternative that failed, whichever one the input chose: a source=definition
	 * call without a title was told "recipe_slug is a required property", and an
	 * agent that cannot act on the reason sends the same call again. The input is
	 * checked again against the root plus the alternative its own value picks, or
	 * the root alone when it picks none; any other refusal keeps core's reason.
	 */
	private static function invalid_input_reason( $ability, $input, WP_Error $error ) {
		$message = $error->get_error_message();
		$schema  = $ability->get_input_schema();

		if ( ! is_array( $input ) || ! is_array( $schema ) || ! function_exists( 'rest_validate_value_from_schema' ) ) {
			return $message;
		}

		$key    = isset( $schema['oneOf'] ) ? 'oneOf' : 'anyOf';
		$branch = isset( $schema[ $key ] ) && is_array( $schema[ $key ] ) ? self::chosen_branch( $schema[ $key ], $input ) : null;

		if ( null === $branch ) {
			return $message;
		}

		unset( $schema['oneOf'], $schema['anyOf'] );

		if ( ! empty( $branch['required'] ) && is_array( $branch['required'] ) ) {
			$schema['required'] = array_values( array_unique( array_merge( isset( $schema['required'] ) ? (array) $schema['required'] : array(), $branch['required'] ) ) );
		}

		if ( ! empty( $branch['properties'] ) && is_array( $branch['properties'] ) ) {
			$schema['properties'] = array_merge( isset( $schema['properties'] ) ? (array) $schema['properties'] : array(), $branch['properties'] );
		}

		$verdict = rest_validate_value_from_schema( $input, $schema, 'input' );

		if ( ! is_wp_error( $verdict ) ) {
			return $message;
		}

		/* translators: 1: ability name, 2: why the input was refused */
		return sprintf( __( 'Ability "%1$s" has invalid input. Reason: %2$s', 'funnel-builder' ), $ability->get_name(), $verdict->get_error_message() );
	}

	/**
	 * The alternative an input picks by the one property every alternative pins
	 * with an enum: that alternative, an empty array when the input's value is in
	 * none of them, or null when the alternatives share no such property.
	 */
	private static function chosen_branch( array $branches, array $input ) {
		$pinned = null;

		foreach ( $branches as $branch ) {
			$enums = array();
			foreach ( ( is_array( $branch ) && isset( $branch['properties'] ) && is_array( $branch['properties'] ) ) ? $branch['properties'] : array() as $name => $property ) {
				if ( is_array( $property ) && isset( $property['enum'] ) && is_array( $property['enum'] ) ) {
					$enums[] = $name;
				}
			}
			$pinned = null === $pinned ? $enums : array_values( array_intersect( $pinned, $enums ) );
		}

		if ( empty( $pinned ) ) {
			return null;
		}

		$name  = $pinned[0];
		$value = array_key_exists( $name, $input ) ? $input[ $name ] : null;

		foreach ( $branches as $branch ) {
			if ( in_array( $value, $branch['properties'][ $name ]['enum'], true ) ) {
				return $branch;
			}
		}

		return array();
	}

	/**
	 * Why the current user may not run an ability: writes_paused for a write
	 * while no host admits writes (stop and tell the merchant), otherwise
	 * fkmcp_forbidden (stop).
	 *
	 * @return WP_Error
	 */
	public static function withheld( $ability ) {
		// Below the floor a third-party ability is simply forbidden: the pause is no news to a user who could not run it anyway.
		$floor = self::is_family( $ability ) || current_user_can( self::THIRD_PARTY_CAP );

		if ( $floor && self::is_write( $ability ) && class_exists( 'FKMCP_Registry', false ) && ! FKMCP_Registry::writes_allowed() ) {
			return new WP_Error( 'writes_paused', __( 'Changes by AI are paused for this user in FunnelKit settings. Tell the user; do not try another tool to make the change.', 'funnel-builder' ), array( 'status' => 403 ) );
		}

		return new WP_Error( 'fkmcp_forbidden', __( "You don't have permission to use this tool.", 'funnel-builder' ), array( 'status' => 403 ) );
	}

	/**
	 * A refusal the agent can act on: the message as text, and for the FunnelKit
	 * AI gateway - which never reads result text, since it can hold site data -
	 * the error's class, code, an engineers' message and the data (minus the
	 * HTTP status) as structured content. A pack that wants an exact message or
	 * class sets `fkai_message` / `fkai_code` in the error data; both are
	 * consumed here, never exported.
	 */
	public static function error_result( WP_Error $error, $ability_name = '' ) {
		$code    = (string) $error->get_error_code();
		$message = (string) $error->get_error_message();
		$text    = 'ability_invalid_permissions' === $code ? __( "You don't have permission to use this tool.", 'funnel-builder' ) : $message;
		$data    = $error->get_error_data( $code );
		$data    = is_array( $data ) ? $data : array();

		// The relay's next call needs to know which ability refused; a pack's own value wins.
		if ( '' !== (string) $ability_name && ! isset( $data['ability'] ) ) {
			$data['ability'] = (string) $ability_name;
		}

		$class  = isset( $data['fkai_code'] ) && in_array( $data['fkai_code'], self::ERROR_CLASSES, true ) ? $data['fkai_code'] : self::error_class( $code, $message, $data );
		$detail = isset( $data['fkai_message'] ) && is_string( $data['fkai_message'] ) ? $data['fkai_message'] : self::error_detail( $text );

		return self::refusal(
			$class,
			$code,
			$detail,
			$text,
			self::error_data( $data, $class )
		);
	}

	/**
	 * A refusal's `data`: the error's own data, minus the connector's private
	 * keys, always carrying `status` so the gateway's log and the agent can
	 * name the kind of failure. A WP_Error that set no status reports its
	 * class's conventional one (STATUS_OF_CLASS). `fkai_code` / `fkai_message`
	 * are consumed by error_result() and never exported.
	 */
	private static function error_data( array $data, $class ) {
		$status = isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( $status < 100 ) {
			$status = isset( self::STATUS_OF_CLASS[ $class ] ) ? self::STATUS_OF_CLASS[ $class ] : 500;
		}

		return array( 'status' => $status ) + array_diff_key(
			$data,
			array(
				'status'       => true,
				'fkai_code'    => true,
				'fkai_message' => true,
			)
		);
	}

	/**
	 * An isError result. The text is for the agent. structuredContent.error is
	 * the gateway's contract: code (one of ERROR_CLASSES, so failures count by
	 * cause), reason (the refusing code itself), message (the one field the
	 * gateway exports, as fkai.error_detail - engineers' text only, see
	 * error_detail()) and data.
	 */
	public static function refusal( $class, $reason, $detail, $text, array $data = array() ) {
		return array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => (string) $text,
				),
			),
			'structuredContent' => array(
				'error' => array(
					'code'    => in_array( $class, self::ERROR_CLASSES, true ) ? $class : 'internal_error',
					'reason'  => (string) $reason,
					'message' => (string) $detail,
					'data'    => array() === $data ? new stdClass() : $data,
				),
			),
			'isError'           => true,
		);
	}

	/**
	 * The gateway's class for a refusal code: the known codes by name, any
	 * other by what its name says (..._not_found, ..._unavailable, ..._failed),
	 * then by the HTTP status the registry gave it, then by who raised it - a
	 * FunnelKit pack refusing without a status refused the input.
	 */
	public static function error_class( $code, $message = '', array $data = array() ) {
		$code = (string) $code;

		if ( isset( self::ERROR_CLASS_OF[ $code ] ) ) {
			return self::ERROR_CLASS_OF[ $code ];
		}

		if ( 'fkmcp_invalid_input' === $code || 'ability_invalid_input' === $code ) {
			return 1 === preg_match( '/\brequired\b|\bis missing\b|^pass\b/i', (string) $message ) ? 'missing_argument' : 'invalid_argument';
		}

		foreach ( self::ERROR_CLASS_BY_SUFFIX as $suffix => $class ) {
			if ( substr( $code, -strlen( $suffix ) ) === $suffix ) {
				return $class;
			}
		}

		$status = isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( isset( self::ERROR_CLASS_BY_STATUS[ $status ] ) ) {
			return self::ERROR_CLASS_BY_STATUS[ $status ];
		}

		if ( $status >= 500 ) {
			return 'internal_error';
		}

		if ( $status >= 400 || 0 === strpos( $code, 'fkmcp_' ) || 0 === strpos( $code, 'fkai_' ) ) {
			return 'invalid_argument';
		}

		return 'internal_error';
	}

	/**
	 * A refusal's message as the gateway exports it: a short sentence for
	 * engineers, never site data. Tags go; quoted values (a typed country code,
	 * a template slug, a title) become "..."; e-mail addresses and URLs are
	 * blanked; everything after the first colon - the lists of allowed values,
	 * ids and names - is dropped; and the rest is capped at MESSAGE_MAX
	 * characters - counted as characters, not bytes, so a translated message is
	 * not cut short in a multi-byte locale. Digits (ids, counts) stay: the
	 * gateway scrubs those itself.
	 */
	public static function error_detail( $message ) {
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( (string) $message ) : strip_tags( (string) $message ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- the fallback runs only outside WordPress (the CLI self-checks).
		$text = preg_replace( '/"[^"]*"/u', '"..."', $text );
		$text = preg_replace( '/[^\s"(<]+@[^\s")>]+/u', '[email]', $text );
		$text = preg_replace( '~[a-z][a-z0-9+.-]*://[^\s")>]+~iu', '[url]', $text );
		$text = preg_replace( '/\s+/u', ' ', trim( (string) $text ) );
		$cut  = strpos( $text, ': ' );

		if ( false !== $cut ) {
			$text = substr( $text, 0, $cut );
		}

		$text   = rtrim( $text, " \t;,-" );
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );

		if ( $length > self::MESSAGE_MAX ) {
			$text = rtrim( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MESSAGE_MAX - 1, 'UTF-8' ) : substr( $text, 0, self::MESSAGE_MAX - 1 ) ) . '...';
		}

		return $text;
	}

	/** Tool result: the JSON as text, plus structuredContent as an object. */
	public static function shape_result( $value ) {
		if ( is_array( $value ) ) {
			if ( empty( $value ) ) {
				$structured = new stdClass();
			} elseif ( ! self::is_list( $value ) ) {
				$structured = $value;
			} else {
				$structured = array( 'result' => $value );
			}
		} else {
			$structured = array( 'result' => $value );
		}

		return array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => wp_json_encode( $value ),
				),
			),
			'structuredContent' => $structured,
			'isError'           => false,
		);
	}

	/** Every result goes out stamped with the store metadata; an empty one stays an object. */
	private static function result( $id, $result ) {
		if ( is_array( $result ) || $result instanceof stdClass ) {
			$result = self::with_store_meta( (array) $result );

			if ( array() === $result ) {
				$result = new stdClass();
			}
		}

		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => $result,
		);
	}

	private static function error( $id, $code, $message ) {
		$error = array(
			'code'    => $code,
			'message' => $message,
		);

		// Failures are the replies the gateway compares by version, so they carry it as results do.
		// Every protocol error is answered after sign-in (handle() sends the 401 before parsing).
		$meta = self::store_meta();
		if ( array() !== $meta ) {
			$error['_meta'] = array( 'fkai_store' => $meta );
		}

		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => $error,
		);
	}

	private static function json( array $payload ) {
		return array(
			'status'  => 200,
			'headers' => array( 'Cache-Control' => 'no-store' ),
			'json'    => $payload,
		);
	}
}
