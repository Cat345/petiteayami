<?php
/**
 * The browser half of OAuth: /oauth/authorize validates the gateway's request
 * and shows the consent page; /oauth/consent turns Allow into a single-use
 * authorization code. Only pinned clients get past the first check, and every
 * redirect back carries iss (RFC 9207).
 *
 * Nothing about a pending request is stored: the consent form carries it,
 * signed with the site's auth salt and bound to the user it was shown to. A
 * transient there was lost whenever the object cache dropped, refused or
 * misrouted the write, and the merchant saw "expired" seconds after the page
 * loaded. The code is single-use, so it is a row in the options table, where
 * the database (not a cache) decides which redeemer wins.
 */

defined( 'ABSPATH' ) || exit;

final class FKMCP_Connector_Authorize {
	const PENDING_TTL  = 600;
	const CODE_TTL     = 600;
	const STATE_MAX    = 512;
	const REQUEST_MAX  = 4096;
	const CLOCK_SKEW   = 60;
	const CHALLENGE_RE = '/^[A-Za-z0-9_-]{43}$/';

	public static function authorize( array $params, $user_id, $request_url, $now ) {
		$client = FKMCP_Connector_Clients::get( self::param( $params, 'client_id' ) );

		if ( ! $client ) {
			self::log( 'CONNECTOR_AUTHORIZE_REFUSED reason=unknown_client' );

			return self::page( 400, __( 'Unknown OAuth client.', 'funnel-builder' ) );
		}

		$redirect = self::param( $params, 'redirect_uri' );

		// The redirect URI is validated before it is used for anything (RFC 6749 §10.15).
		if ( ! hash_equals( $client['redirect_uri'], $redirect ) ) {
			self::log( 'CONNECTOR_AUTHORIZE_REFUSED reason=redirect_uri_mismatch' );

			return self::page( 400, __( 'redirect_uri does not match the registered value.', 'funnel-builder' ) );
		}

		$state = self::param( $params, 'state' );

		if ( strlen( $state ) > self::STATE_MAX ) {
			self::log( 'CONNECTOR_AUTHORIZE_REFUSED reason=state_too_long' );

			return self::deny( $redirect, 'invalid_request', '' );
		}

		if ( 'code' !== self::param( $params, 'response_type' ) ) {
			self::log( 'CONNECTOR_AUTHORIZE_REFUSED reason=unsupported_response_type' );

			return self::deny( $redirect, 'unsupported_response_type', $state );
		}

		$challenge = self::param( $params, 'code_challenge' );

		if ( 1 !== preg_match( self::CHALLENGE_RE, $challenge ) || 'S256' !== self::param( $params, 'code_challenge_method' ) ) {
			self::log( 'CONNECTOR_AUTHORIZE_REFUSED reason=bad_pkce_challenge' );

			return self::deny( $redirect, 'invalid_request', $state );
		}

		if ( ! FKMCP_Connector_Urls::resource_matches( self::param( $params, 'resource' ) ) ) {
			self::log( 'CONNECTOR_AUTHORIZE_REFUSED reason=resource_mismatch' );

			return self::deny( $redirect, 'invalid_target', $state );
		}

		if ( (int) $user_id < 1 ) {
			return self::redirect( wp_login_url( $request_url ) );
		}

		// Gateway-authored and display only: also stored on the grant, never used for a decision. fkai_client is accepted and not shown.
		$account = self::param( $params, 'fkai_account' );
		$account = ( strlen( $account ) <= 254 && is_email( $account ) ) ? $account : '';

		$blocked = self::blocked( (int) $user_id );

		// Nothing to approve: no signed request, no form.
		if ( '' !== $blocked ) {
			return self::consent_page( '', (int) $user_id, $request_url, $account, $blocked );
		}

		$request = self::seal(
			array(
				'user_id'        => (int) $user_id,
				'client_id'      => $client['client_id'],
				'redirect_uri'   => $redirect,
				'state'          => $state,
				'code_challenge' => $challenge,
				'account_email'  => $account,
				'created'        => (int) $now,
			)
		);

		return self::consent_page( $request, (int) $user_id, $request_url, $account );
	}

	/** Why this user cannot approve, or '' when they can. consent() enforces the same on the POST. */
	private static function blocked( $user_id ) {
		if ( ! user_can( $user_id, 'manage_options' ) ) {
			self::log( 'CONNECTOR_AUTHORIZE_REFUSED reason=not_admin' );

			return __( 'Log in as a store administrator to approve this connection', 'funnel-builder' );
		}

		if ( count( FKMCP_Connector_Mcp::tools_for_user( true ) ) < 1 ) {
			self::log( 'CONNECTOR_AUTHORIZE_REFUSED reason=no_tools' );

			return __( "This account can't use FunnelKit AI: it has no FunnelKit tools. Sign in with an account that manages FunnelKit.", 'funnel-builder' );
		}

		return '';
	}

	public static function consent( array $params, $user_id, $now ) {
		if ( (int) $user_id < 1 ) {
			self::log( 'CONNECTOR_CONSENT_FAILED reason=logged_out' );

			return self::page( 400, __( 'You must be logged in to approve a connection.', 'funnel-builder' ) );
		}

		$request = self::param( $params, 'request' );

		// Also a consent page rendered before this version: it posts a handle, not a signed request.
		if ( '' === $request || strlen( $request ) > self::REQUEST_MAX ) {
			self::log( 'CONNECTOR_CONSENT_FAILED reason=request_missing' );

			return self::page( 400, __( 'This sign-in request could not be read. Go back to Claude or ChatGPT and connect again.', 'funnel-builder' ) );
		}

		if ( ! wp_verify_nonce( self::param( $params, '_fkai_nonce' ), self::nonce_action( $request ) ) ) {
			self::log( 'CONNECTOR_CONSENT_FAILED reason=bad_nonce' );

			return self::page( 400, __( 'This form has expired. Go back to Claude or ChatGPT and connect again.', 'funnel-builder' ) );
		}

		$pending = self::unseal( $request );

		if ( null === $pending ) {
			self::log( 'CONNECTOR_CONSENT_FAILED reason=bad_signature' );

			return self::page( 400, __( 'This sign-in request could not be verified. Go back to Claude or ChatGPT and connect again.', 'funnel-builder' ) );
		}

		if ( (int) $pending['user_id'] !== (int) $user_id ) {
			self::log( sprintf( 'CONNECTOR_CONSENT_FAILED reason=user_changed shown_to=%d', (int) $pending['user_id'] ) );

			return self::page( 400, __( 'This sign-in request was opened by a different user. Go back to Claude or ChatGPT and connect again.', 'funnel-builder' ) );
		}

		$age = (int) $now - (int) $pending['created'];

		// The only way to get here is the clock: the page sat open past its lifetime.
		if ( $age > self::PENDING_TTL || $age < -self::CLOCK_SKEW ) {
			self::log( sprintf( 'CONNECTOR_CONSENT_FAILED reason=expired age=%d limit=%d', $age, self::PENDING_TTL ) );

			return self::page( 400, __( 'This sign-in request has expired. Go back to Claude or ChatGPT and connect again.', 'funnel-builder' ) );
		}

		$client = FKMCP_Connector_Clients::get( (string) $pending['client_id'] );

		// The signature proves this site wrote the request; the client list may have changed since.
		if ( ! $client || ! hash_equals( $client['redirect_uri'], (string) $pending['redirect_uri'] ) ) {
			self::log( 'CONNECTOR_CONSENT_FAILED reason=client_no_longer_trusted' );

			return self::page( 400, __( 'Unknown OAuth client.', 'funnel-builder' ) );
		}

		$state = (string) $pending['state'];

		if ( 'allow' !== self::param( $params, 'decision' ) ) {
			self::log( 'CONNECTOR_CONSENT_DENIED reason=user_declined' );

			return self::deny( $pending['redirect_uri'], 'access_denied', $state );
		}

		if ( ! user_can( (int) $user_id, 'manage_options' ) ) {
			self::log( 'CONNECTOR_CONSENT_DENIED reason=not_admin' );

			return self::deny( $pending['redirect_uri'], 'access_denied', $state );
		}

		if ( count( FKMCP_Connector_Mcp::tools_for_user( true ) ) < 1 ) {
			self::log( 'CONNECTOR_CONSENT_DENIED reason=no_tools' );

			return self::deny( $pending['redirect_uri'], 'access_denied', $state );
		}

		// Approving an AI client is the opt-in: AI connections switch on with the first one.
		if ( ! FKMCP_Connector_Bearer::enabled() && is_wp_error( FKMCP_Connector_Admin::set_enabled( true ) ) ) {
			self::log( 'CONNECTOR_CONSENT_DENIED reason=ai_disabled' );

			return self::deny( $pending['redirect_uri'], 'access_denied', $state, 'ai_disabled' );
		}

		$code   = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- random code, not obfuscation.
		$stored = add_option(
			self::code_key( $code ),
			array(
				'user_id'        => (int) $user_id,
				'client_id'      => $pending['client_id'],
				'redirect_uri'   => $pending['redirect_uri'],
				'code_challenge' => $pending['code_challenge'],
				'account_email'  => (string) $pending['account_email'],
				'created'        => (int) $now,
				'expires'        => (int) $now + self::CODE_TTL,
			),
			'',
			false
		);

		// A code the token endpoint cannot find would fail later, at the gateway, with no trace here.
		if ( ! $stored ) {
			self::log( 'CONNECTOR_CONSENT_FAILED reason=code_not_stored' );

			return self::deny( $pending['redirect_uri'], 'server_error', $state, 'code_not_stored' );
		}

		return self::redirect( self::callback_url( $pending['redirect_uri'], array( 'code' => $code, 'state' => $state ) ) );
	}

	/**
	 * Consumes an authorization code; its record, or null when unknown, expired or used.
	 * delete_option() reports a deleted row, so two redeemers racing get one winner.
	 */
	public static function take_code( $code, $now = null ) {
		if ( ! is_string( $code ) || '' === $code || strlen( $code ) > 128 ) {
			self::log( 'CONNECTOR_CODE_REFUSED reason=malformed' );

			return null;
		}

		$key  = self::code_key( $code );
		$data = get_option( $key, null );

		if ( ! is_array( $data ) ) {
			self::log( 'CONNECTOR_CODE_REFUSED reason=unknown_or_used' );

			return null;
		}

		if ( ! delete_option( $key ) ) {
			self::log( 'CONNECTOR_CODE_REFUSED reason=already_used' );

			return null;
		}

		$now = null === $now ? time() : (int) $now;

		if ( ! isset( $data['expires'] ) || (int) $data['expires'] <= $now ) {
			self::log( sprintf( 'CONNECTOR_CODE_REFUSED reason=expired late_by=%d', isset( $data['expires'] ) ? $now - (int) $data['expires'] : 0 ) );

			return null;
		}

		return $data;
	}

	/** The signed consent request: base64url( JSON ) . '.' . HMAC-SHA256. */
	private static function seal( array $pending ) {
		$body = rtrim( strtr( base64_encode( (string) wp_json_encode( $pending ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- transport encoding of a signed form field, not obfuscation.

		return $body . '.' . self::mac( $body );
	}

	/** The request this site signed, or null when the field was altered or is not one. */
	private static function unseal( $request ) {
		$parts = explode( '.', (string) $request );

		if ( 2 !== count( $parts ) || ! hash_equals( self::mac( $parts[0] ), $parts[1] ) ) {
			return null;
		}

		$pending = json_decode( (string) base64_decode( strtr( $parts[0], '-_', '+/' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reads back the field seal() wrote, after its signature checked.

		foreach ( array( 'user_id', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'account_email', 'created' ) as $field ) {
			if ( ! is_array( $pending ) || ! isset( $pending[ $field ] ) || ! is_scalar( $pending[ $field ] ) ) {
				return null;
			}
		}

		return $pending;
	}

	private static function mac( $body ) {
		return hash_hmac( 'sha256', 'fkai_pending|' . $body, wp_salt( 'auth' ) );
	}

	private static function nonce_action( $request ) {
		return 'fkai_consent_' . hash( 'sha256', (string) $request );
	}

	/** Audit line to the module's host log; never carries a code, a state or anything else the request sent. */
	private static function log( $line ) {
		if ( class_exists( 'FKMCP_Hosts', false ) && is_object( FKMCP_Hosts::primary() ) ) {
			FKMCP_Hosts::primary()->log( $line );
		}
	}

	public static function code_key( $code ) {
		return 'fkai_code_' . hash( 'sha256', (string) $code );
	}

	/** Redirect-back URL: the given params (empty ones dropped) plus iss, RFC 3986 encoded. */
	public static function callback_url( $redirect_uri, array $params ) {
		$params = array_filter(
			$params,
			function ( $v ) {
				return '' !== (string) $v;
			}
		);
		$params['iss'] = FKMCP_Connector_Urls::issuer();

		return $redirect_uri . ( false === strpos( $redirect_uri, '?' ) ? '?' : '&' ) . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	private static function param( array $params, $key ) {
		return ( isset( $params[ $key ] ) && is_string( $params[ $key ] ) ) ? $params[ $key ] : '';
	}

	private static function deny( $redirect_uri, $error, $state, $description = '' ) {
		$params = array( 'error' => $error );

		if ( '' !== $description ) {
			$params['error_description'] = $description;
		}

		$params['state'] = $state;

		return self::redirect( self::callback_url( $redirect_uri, $params ) );
	}

	private static function redirect( $url ) {
		return array(
			'status'   => 302,
			'headers'  => array( 'Cache-Control' => 'no-store' ),
			'redirect' => $url,
		);
	}

	private static function page( $status, $message ) {
		return array(
			'status'  => $status,
			'headers' => self::html_headers(),
			'html'    => self::render( 'error', array( 'message' => $message ) ),
		);
	}

	private static function consent_page( $request, $user_id, $request_url, $account_email = '', $blocked = '' ) {
		$user  = get_userdata( $user_id );
		$roles = $user ? array_values( (array) $user->roles ) : array();
		$names = wp_roles()->role_names;
		$role  = '';
		if ( $roles ) {
			$role = isset( $names[ $roles[0] ] ) ? translate_user_role( $names[ $roles[0] ] ) : (string) $roles[0];
		}

		$home = wp_parse_url( home_url() );
		$data = array(
			'store_host'    => ( isset( $home['host'] ) ? $home['host'] : '' ) . ( isset( $home['path'] ) ? untrailingslashit( $home['path'] ) : '' ),
			'user_name'     => self::user_name( $user ),
			'user_email'    => $user ? (string) $user->user_email : '',
			'user_role'     => $role,
			'account_email' => (string) $account_email,
			'blocked'       => (string) $blocked,
			'request'       => (string) $request,
			'nonce'         => '' === $request ? '' : wp_create_nonce( self::nonce_action( $request ) ),
			'consent_url'   => FKMCP_Connector_Urls::endpoint( 'consent' ),
			'logout_url'    => wp_logout_url( $request_url ),
		);

		return array(
			'status'  => 200,
			'headers' => self::html_headers(),
			'html'    => self::render( 'consent', $data ),
		);
	}

	/** Who is being granted: the display name, else first and last name, else the login. */
	private static function user_name( $user ) {
		if ( ! $user ) {
			return '';
		}

		$name = trim( (string) $user->display_name );

		if ( '' === $name ) {
			$name = trim( ( isset( $user->first_name ) ? $user->first_name : '' ) . ' ' . ( isset( $user->last_name ) ? $user->last_name : '' ) );
		}

		return '' !== $name ? $name : (string) $user->user_login;
	}

	/**
	 * No form-action directive: Chromium applies it to every redirect that follows the consent POST,
	 * and that chain ends at the AI app's own callback (claude.ai, chatgpt.com, a loopback port),
	 * which the store cannot know. The form's action is server-generated and the page has no script.
	 */
	private static function html_headers() {
		return array(
			'Content-Type'            => 'text/html; charset=utf-8',
			'Cache-Control'           => 'no-store',
			'X-Frame-Options'         => 'DENY',
			'Referrer-Policy'         => 'no-referrer',
			'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'",
		);
	}

	private static function render( $view, array $data ) {
		ob_start();
		include __DIR__ . '/views/' . $view . '.php';

		return (string) ob_get_clean();
	}
}
