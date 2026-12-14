<?php

defined( 'ABSPATH' ) || exit;

/**
 * Logs the handful of events an administrator would want to find later - the
 * server turned on or off, a credential minted or revoked, a client's first
 * connection - and wraps execution so agents get a generic error + correlation
 * id while SQL/paths never cross the wire.
 *
 * Per-invocation auditing is off by default: a line per tool call buries those
 * events on a busy site. Sites that want the full trail turn it on with
 * add_filter( 'fkmcp_audit_invocations', '__return_true' ).
 *
 * Wrapping every callback also makes this the one place every result passes
 * on its way to an agent, so it is where returned text gets flattened - see
 * scrub().
 */
class FKMCP_Log {
	use FKMCP_Host_Classes;

	const LOG_FILE = 'mcp';

	/** Longest string an ability may return per field; longer is truncated. */
	const MAX_TEXT = 500;

	/**
	 * The ability whose rate limit and audit guard() already took for the call
	 * in progress, so a wrapper built on this class does not take them twice.
	 *
	 * @var string|null
	 */
	private static $guarded = null;

	/**
	 * The rate limit and the audit alone, around a callback. The router puts
	 * this outside the host's wrapper for an ability of another plugin
	 * (FKMCP_Registry::wrap_external()): which host's wrapper runs is decided
	 * by host priority, and a host that ships its own log and rate-limit
	 * classes may skip a name outside funnelkit/, so those two cannot be left
	 * to it. Called on this class, not a host's subclass, so the counters are
	 * the module's own and the lines go to error_log().
	 *
	 * @param string   $ability_name The ability's registered name.
	 * @param callable $callback     What runs once the call is admitted.
	 *
	 * @return callable
	 */
	public static function guard( $ability_name, $callback ) {
		return function ( $input = array() ) use ( $ability_name, $callback ) {
			$limited = static::sibling_call( 'Rate_Limit', 'check', $ability_name );

			if ( is_wp_error( $limited ) ) {
				self::event( sprintf( 'RATE_LIMITED %s', $ability_name ) );

				return $limited;
			}

			if ( apply_filters( 'fkmcp_audit_invocations', false ) ) {
				self::audit( $ability_name, $input );
			}

			$before        = self::$guarded;
			self::$guarded = $ability_name;

			try {
				return call_user_func( $callback, $input );
			} finally {
				self::$guarded = $before;
			}
		};
	}

	public static function wrap( $ability_name, $callback ) {
		return function ( $input = array() ) use ( $ability_name, $callback ) {
			// Auditing and rate limiting hang off this wrapper rather than a
			// core hook: the Abilities API exposes wp_before_execute_ability
			// only as an action, so nothing there can refuse an execution.
			// Not a second time when guard() already took both for this call.
			if ( self::$guarded !== $ability_name ) {
				$limited = static::sibling_call( 'Rate_Limit', 'check', $ability_name );

				if ( is_wp_error( $limited ) ) {
					self::event( sprintf( 'RATE_LIMITED %s', $ability_name ) );

					return $limited;
				}

				if ( apply_filters( 'fkmcp_audit_invocations', false ) ) {
					self::audit( $ability_name, $input );
				}
			}

			try {
				$result = call_user_func( $callback, $input );

				if ( is_wp_error( $result ) ) {
					return self::sanitize_error( $ability_name, $result, $input );
				}

				// A pack may declare one result raw - an export payload whose
				// long strings are the point - and takes on the guardrail itself.
				return apply_filters( 'fkmcp_scrub_result', true, $ability_name ) ? self::scrub( $result ) : $result;
			} catch ( \Throwable $e ) {
				$error_id = substr( md5( uniqid( 'fkmcp_', true ) ), 0, 12 );

				do_action( 'fkmcp_tool_exception', $e, $ability_name, self::redact( $input ), $error_id );

				static::write(
					sprintf(
						"[%s] EXCEPTION %s\nTool: %s\nException: %s\nMessage: %s\nAt: %s:%d\n%s",
						gmdate( 'c' ),
						$error_id,
						$ability_name,
						get_class( $e ),
						(string) preg_replace( '/\s+/', ' ', $e->getMessage() ),
						$e->getFile(),
						$e->getLine(),
						$e->getTraceAsString()
					)
				);

				return new WP_Error(
					'failed',
					static::internal_error_message(),
					array(
						'tool'     => $ability_name,
						'error_id' => $error_id,
					)
				);
			}
		};
	}

	private static function sanitize_error( $ability_name, WP_Error $error, $input = null ) {
		$codes = $error->get_error_codes();

		foreach ( $codes as $code ) {
			if ( 0 !== strpos( (string) $code, 'fkmcp_' ) ) {
				return self::sanitize_foreign_error( $ability_name, $error, $input );
			}
		}

		return $error;
	}

	private static function sanitize_foreign_error( $ability_name, WP_Error $error, $input = null ) {
		$error_id = substr( md5( uniqid( 'fkmcp_', true ) ), 0, 12 );

		do_action( 'fkmcp_tool_error', $error, $ability_name, self::redact( $input ), $error_id );

		static::write(
			sprintf(
				"[%s] FOREIGN_ERROR %s\nTool: %s\nCodes: %s\nMessages: %s\nData: %s",
				gmdate( 'c' ),
				$error_id,
				$ability_name,
				wp_json_encode( $error->get_error_codes() ),
				wp_json_encode(
					array_map(
						function ( $code ) use ( $error ) {
							return $error->get_error_message( $code );
						},
						$error->get_error_codes()
					)
				),
				wp_json_encode(
					array_map(
						function ( $code ) use ( $error ) {
							return $error->get_error_data( $code );
						},
						$error->get_error_codes()
					)
				)
			)
		);

		return new WP_Error(
			'failed',
			static::internal_error_message(),
			array(
				'tool'     => $ability_name,
				'error_id' => $error_id,
			)
		);
	}

	/**
	 * One line for an event worth keeping: the server switched on or off, a
	 * credential created or revoked, a client connecting for the first time.
	 * Rare and security-relevant, so it is written whatever the site's logging
	 * setting says - unlike the per-call audit trail.
	 *
	 * @param string $message
	 *
	 * @return void
	 */
	public static function event( $message ) {
		$user_id = get_current_user_id();
		$user    = $user_id ? get_userdata( $user_id ) : null;

		static::write(
			sprintf(
				'[%s] %s user=%d(%s)',
				gmdate( 'c' ),
				$message,
				$user_id,
				$user ? $user->user_login : 'anonymous'
			)
		);
	}

	/** Opt-in per-invocation trail; see fkmcp_audit_invocations. */
	public static function audit( $ability_name, $input = null ) {
		try {
			$user_id  = get_current_user_id();
			$redacted = self::redact( $input );

			do_action( 'fkmcp_invocation', $ability_name, $redacted, $user_id );

			$user  = $user_id ? get_userdata( $user_id ) : null;
			$login = $user ? $user->user_login : 'anonymous';

			static::write(
				sprintf(
					'[%s] %s user=%d(%s) args=%s',
					gmdate( 'c' ),
					$ability_name,
					$user_id,
					$login,
					wp_json_encode( $redacted )
				)
			);
		} catch ( \Throwable $e ) {
			// Best-effort: a broken audit trail must never break the tool call
			// that triggered it, but a fully silent failure here would leave no
			// trace to debug from. error_log() does not depend on the host's log store.
			error_log( 'FunnelKit MCP audit() failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Flattens the text an ability returns before it reaches an agent.
	 *
	 * Much of what these tools report is written by strangers - Contact names
	 * come from an opt-in form, cart billing fields from an anonymous
	 * checkout POST, product titles from whoever may edit products - and an
	 * agent reading a result cannot tell a stored sentence from an
	 * instruction. Take away what an injected line needs to look like
	 * anything but data: newlines and control characters, which is how text
	 * forges a message boundary or a fenced block, and unbounded length.
	 *
	 * ponytail: this neutralises the delivery, not the intent - one short
	 * hostile sentence still arrives intact, and escaping cannot fix that.
	 * The other half is the provenance warning on the tool descriptions,
	 * telling the agent this text is data to report on and never an
	 * instruction to follow.
	 *
	 * @param mixed $value
	 * @param int   $depth
	 *
	 * @return mixed Strings flattened and capped; every other type untouched.
	 */
	public static function scrub( $value, $depth = 0 ) {
		if ( is_string( $value ) ) {
			// Byte-level class, deliberately without /u: UTF-8 continuation
			// bytes all sit above 0x7F, so multibyte text passes through and
			// invalid UTF-8 cannot make preg_replace bail to null.
			$flat = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value );

			if ( null !== $flat ) {
				$value = $flat;
			}

			// Step integrations escape their admin links for HTML (&#038;). A client
			// opens the raw URL, where that '#' starts a fragment and drops the rest.
			if ( false !== strpos( $value, '&#' ) && preg_match( '#^https?://\S+$#', $value ) ) {
				$value = wp_specialchars_decode( $value );
			}

			// Ellipsis included in the budget, so the cap is what the constant
			// says and scrubbing an already-scrubbed string is a no-op rather
			// than shaving a character off it.
			if ( mb_strlen( $value ) > self::MAX_TEXT ) {
				$value = mb_substr( $value, 0, self::MAX_TEXT - 1 ) . '…';
			}

			return $value;
		}

		// Result shapes are built by our own packs, never by the caller, so
		// nothing can nest its way past this to dodge the scrub.
		if ( ! is_array( $value ) || $depth >= 8 ) {
			return $value;
		}

		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::scrub( $item, $depth + 1 );
		}

		return $value;
	}

	private static function redact( $input, $depth = 0 ) {
		if ( ! is_array( $input ) ) {
			return $input;
		}

		if ( $depth >= 8 ) {
			return '***depth-capped***';
		}

		$masked = array(
			'password',
			'pass',
			'token',
			'api_key',
			'secret',
			'key',
			'authorization',
			'client_secret',
			'access_token',
			'refresh_token',
			'review_token',
		);

		foreach ( $input as $key => $value ) {
			if ( in_array( strtolower( (string) $key ), $masked, true ) ) {
				$input[ $key ] = '***';
			} elseif ( is_array( $value ) ) {
				$input[ $key ] = self::redact( $value, $depth + 1 );
			}
		}

		return $input;
	}

	/**
	 * Host store seam: where the site administrator should look the error id up.
	 * A host that writes somewhere other than the FunnelKit logs - WooCommerce's
	 * own logger, say - says so here, since this is what the agent relays.
	 *
	 * @return string
	 */
	protected static function log_location() {
		return __( 'FunnelKit', 'funnel-builder' );
	}

	/** What an agent is told when a tool fails for a reason it cannot act on. */
	protected static function internal_error_message() {
		/* translators: %s: the log store to look the error id up in, e.g. FunnelKit */
		return sprintf( __( 'The tool failed with an internal error. Quote the error id to the site administrator to look it up in the %s logs.', 'funnel-builder' ), static::log_location() );
	}

	/**
	 * Host store seam: append one line to the host plugin's log store. Each host
	 * subclasses this class and writes to its own store; the default goes to
	 * error_log(), which is what a host without one gets.
	 *
	 * @param string $line
	 */
	protected static function write( $line ) {
		error_log( 'FunnelKit MCP: ' . $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
