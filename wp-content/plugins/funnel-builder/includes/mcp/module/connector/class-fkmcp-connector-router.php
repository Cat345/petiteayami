<?php
/**
 * Runs an ability another plugin registered. The connector never calls such an ability directly:
 * it takes the road a pack's own ability takes - the host's wrapper (rate limit and audit before
 * anything of the ability runs, result scrubbing and error sanitising after), then the input
 * typed as its schema says, then the ability's own validation and permission check, and the
 * output shaped outside the wrapper - and the source's refusals
 * come back in the module's own error contract, because the host's wrapper turns any other
 * code into an internal error with no cause.
 */

defined( 'ABSPATH' ) || exit;

final class FKMCP_Connector_Router {

	/** The refusal codes, by the HTTP status the source gave; any other 4xx is a refusal of the input. */
	const CODE_OF_STATUS = array(
		401 => 'fkmcp_forbidden',
		403 => 'fkmcp_forbidden',
		404 => 'fkmcp_not_found',
		409 => 'fkmcp_exists',
		413 => 'fkmcp_result_too_large',
		429 => 'fkmcp_rate_limited',
	);

	/** Longest source error code relayed to the gateway. */
	const CODE_MAX = 64;

	/**
	 * Runs the ability for a user who already passed the floor (FKMCP_Connector_Mcp::third_party_open()).
	 * Core's execute() validates the input, asks the ability's own permission check with it, runs it
	 * and validates what it returns, in that order.
	 *
	 * @param WP_Ability $ability The ability.
	 * @param mixed      $input   The call's arguments.
	 *
	 * @return mixed|WP_Error
	 */
	public static function run( $ability, $input ) {
		$execute = static function ( $typed = null ) use ( $ability ) {
			// Core fires this after its own validation and permission check passed: an error after it is the ability's, not core's.
			$ran  = false;
			$mark = static function ( $name ) use ( $ability, &$ran ) {
				if ( $name === $ability->get_name() ) {
					$ran = true;
				}
			};

			add_action( 'wp_before_execute_ability', $mark );

			try {
				$result = $ability->execute( $typed );
			} finally {
				remove_action( 'wp_before_execute_ability', $mark );
			}

			return is_wp_error( $result ) ? self::refusal( $result, $ran ) : $result;
		};

		return call_user_func( FKMCP_Registry::wrap_external( $ability, $execute ), $input );
	}

	/**
	 * A fault of the source (a 5xx, no status), re-issued in full so that nothing the other plugin
	 * chose passes for the module's own: the code is always source_fault (its own code kept, cleaned,
	 * as source_code), so no source can pick a code the connector classes by name (writes_paused,
	 * ability_invalid_input, fkmcp_*) and a host's wrapper logs it as foreign; the data is built from
	 * fixed keys only, like a 4xx relay's; the gateway gets the code and status only; the text is
	 * scrubbed like a result.
	 *
	 * @param string $code    The source's code.
	 * @param string $message The source's message.
	 * @param array  $data    The source's data.
	 *
	 * @return WP_Error
	 */
	private static function fault( $code, $message, array $data ) {
		$source_code = self::clean_code( $code );
		$status      = isset( $data['status'] ) && (int) $data['status'] >= 500 && (int) $data['status'] < 600 ? (int) $data['status'] : 500;

		return new WP_Error(
			'source_fault',
			self::scrub( $message ),
			array(
				'status'       => $status,
				'source_code'  => $source_code,
				'fkai_message' => sprintf( 'The ability failed with %s (HTTP %d).', $source_code, $status ),
			)
		);
	}

	/** A source's error code as it may leave the store: letters, digits and . _ - only, CODE_MAX characters. */
	private static function clean_code( $code ) {
		return substr( (string) preg_replace( '/[^A-Za-z0-9._-]/', '', (string) $code ), 0, self::CODE_MAX );
	}

	/**
	 * The other plugin's text, flattened and capped as a result is: it interpolates its own data, and
	 * the agent cannot tell it from an instruction. The module's runtime is loaded for it when no
	 * host has.
	 */
	private static function scrub( $message ) {
		if ( ! class_exists( 'FKMCP_Log' ) && function_exists( 'fkmcp_load_runtime' ) ) {
			fkmcp_load_runtime();
		}

		return (string) ( class_exists( 'FKMCP_Log' ) ? FKMCP_Log::scrub( (string) $message ) : $message );
	}

	/**
	 * Whether a refusal says the input did not fit the ability's schema: core's own code, or the
	 * module's code carrying it as the source's.
	 *
	 * @param WP_Error $error What run() or execute() returned.
	 *
	 * @return bool
	 */
	public static function is_invalid_input( WP_Error $error ) {
		$code = (string) $error->get_error_code();

		if ( 'ability_invalid_input' === $code ) {
			return true;
		}

		$data = $error->get_error_data( $code );

		return 'fkmcp_invalid_input' === $code && is_array( $data ) && isset( $data['source_code'] ) && 'ability_invalid_input' === $data['source_code'];
	}

	/**
	 * A refusal of the call by the ability, in the module's own error contract. 4xx is the call's
	 * fault and is relayed with the source's message and its own code as `source_code`. Core's
	 * invalid input is a 400 and its refused permission a 403. Anything else (a 5xx, no status)
	 * is a fault of the source, re-issued by fault().
	 *
	 * @param WP_Error $error What the ability returned.
	 * @param bool     $ran   Whether core had passed the input and the permission check, so the error is the ability's own.
	 *
	 * @return WP_Error
	 */
	private static function refusal( WP_Error $error, $ran = false ) {
		$code = (string) $error->get_error_code();
		$data = $error->get_error_data( $code );

		// Core's two codes, sent by the ability itself, would be read as core's verdict on the input: they are the source's.
		if ( $ran && in_array( $code, array( 'ability_invalid_input', 'ability_invalid_permissions' ), true ) ) {
			$code = 'source_' . $code;
		}

		$data = is_array( $data ) ? $data : array();

		$status = isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( 'ability_invalid_input' === $code ) {
			$status = 400;
		} elseif ( 'ability_invalid_permissions' === $code ) {
			$status = 403;
		}

		if ( $status < 400 || $status >= 500 ) {
			return self::fault( $code, $error->get_error_message(), $data );
		}

		// Core's refusal names the ability and says nothing an agent can act on; the connector's own wording is the one the family gets.
		// The other plugin's text interpolates its own data: flattened and capped as a result is, because the agent cannot tell it from an instruction.
		$message = 'ability_invalid_permissions' === $code ? __( "You don't have permission to use this tool.", 'funnel-builder' ) : self::scrub( $error->get_error_message() );

		// A code another plugin builds from data (order_123_locked) is data: letters, digits and . _ - only, capped, in every place it goes.
		$source_code = self::clean_code( $code );

		$relayed = array(
			'status'       => $status,
			'source_code'  => $source_code,
			// What the gateway exports and traces: the code only, never the other plugin's text, which can carry site data.
			'fkai_message' => sprintf( 'The ability refused the call with %s (HTTP %d).', $source_code, $status ),
		);

		// A source's own retry hint, as the module's limiter sends one.
		if ( 429 === $status && isset( $data['retry_after'] ) && is_int( $data['retry_after'] ) && $data['retry_after'] > 0 ) {
			$relayed['retry_after'] = $data['retry_after'];
		}

		return new WP_Error( isset( self::CODE_OF_STATUS[ $status ] ) ? self::CODE_OF_STATUS[ $status ] : 'fkmcp_invalid_input', $message, $relayed );
	}
}
