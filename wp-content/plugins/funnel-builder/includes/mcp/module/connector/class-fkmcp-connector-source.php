<?php
/**
 * Which plugin registered an ability. A namespace is not an author: any plugin can register under
 * woocommerce/, and WooCommerce itself offers a filter that lets another plugin do it. The
 * Abilities API records no registrant, so it is read from the file the ability's execute callback
 * is defined in: the plugin directory (or the must-use file) it lies under, and that plugin's
 * version from its header.
 */

defined( 'ABSPATH' ) || exit;

final class FKMCP_Connector_Source {

	/** @var array<string, array|null> plugin slug => its version entry, once per request */
	private static $versions = array();

	/**
	 * The plugin behind an ability.
	 *
	 * @param WP_Ability $ability The ability.
	 *
	 * @return array{plugin: string, version: string}|null Null when the callback's file is unknown or outside the plugins and WordPress.
	 */
	public static function of( $ability ) {
		$file = self::file_of( $ability );

		return '' === $file ? null : self::from_file( $file );
	}

	/**
	 * The file the execute callback is defined in.
	 *
	 * @param WP_Ability $ability The ability.
	 *
	 * @return string '' when it cannot be told.
	 */
	private static function file_of( $ability ) {
		try {
			$property = new ReflectionProperty( $ability, 'execute_callback' );

			// Protected: PHP before 8.1 refuses to read it without this.
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}

			$callback = $property->getValue( $ability );

			// An ability_class subclass runs its own execute(), with no callback: its class is the author.
			if ( null === $callback && WP_Ability::class !== get_class( $ability ) ) {
				$reflection = new ReflectionClass( $ability );

				return (string) $reflection->getFileName();
			}

			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}

			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$reflection = new ReflectionMethod( $callback[0], $callback[1] );
			} elseif ( is_object( $callback ) && ! ( $callback instanceof Closure ) ) {
				$reflection = new ReflectionMethod( $callback, '__invoke' );
			} else {
				$reflection = new ReflectionFunction( $callback );
			}

			return (string) $reflection->getFileName();
		} catch ( Throwable $e ) {
			return '';
		}
	}

	/**
	 * The plugin a file belongs to.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return array{plugin: string, version: string}|null
	 */
	private static function from_file( $file ) {
		$file = wp_normalize_path( $file );

		if ( 0 === strpos( $file, wp_normalize_path( ABSPATH . WPINC ) . '/' ) || 0 === strpos( $file, wp_normalize_path( ABSPATH . 'wp-admin' ) . '/' ) ) {
			global $wp_version;

			return self::entry( 'wordpress', $wp_version );
		}

		// plugin_basename() also maps a symlinked plugin folder back, which PHP reports by its real path.
		$basename = wp_normalize_path( plugin_basename( $file ) );

		foreach ( array( 'plugin' => WP_PLUGIN_DIR, 'mu' => WPMU_PLUGIN_DIR ) as $kind => $root ) {
			$root = trailingslashit( wp_normalize_path( $root ) );

			if ( 0 === strpos( $file, $root ) ) {
				$relative = substr( $file, strlen( $root ) );
			} elseif ( 'plugin' === $kind && '' !== $basename && false !== ( $real = realpath( $file ) ) && realpath( $root . $basename ) === $real ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, WordPress.CodeAnalysis.AssignmentInCondition.Found -- realpath() runs only when the file is outside the plugins directory.
				$relative = $basename;
			} else {
				continue;
			}

			$slug = false === strpos( $relative, '/' ) ? preg_replace( '/\.php$/', '', $relative ) : strstr( $relative, '/', true );

			if ( ! isset( self::$versions[ $kind . ':' . $slug ] ) ) {
				self::$versions[ $kind . ':' . $slug ] = self::entry( (string) $slug, self::plugin_version( $kind, (string) $slug, $relative ) );
			}

			return self::$versions[ $kind . ':' . $slug ];
		}

		return null;
	}

	/**
	 * The version in a plugin's header: the main file of its directory, or the file itself for a
	 * single-file plugin.
	 *
	 * @param string $kind     plugin or mu.
	 * @param string $slug     Directory (or file) name.
	 * @param string $relative The callback's file under the plugins directory.
	 *
	 * @return string
	 */
	private static function plugin_version( $kind, $slug, $relative ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( 'mu' === $kind ) {
			$all = get_mu_plugins();

			return isset( $all[ $relative ]['Version'] ) ? (string) $all[ $relative ]['Version'] : '';
		}

		if ( false === strpos( $relative, '/' ) ) {
			$data = get_plugin_data( WP_PLUGIN_DIR . '/' . $relative, false, false );

			return isset( $data['Version'] ) ? (string) $data['Version'] : '';
		}

		foreach ( get_plugins( '/' . $slug ) as $data ) {
			if ( ! empty( $data['Version'] ) ) {
				return (string) $data['Version'];
			}
		}

		return '';
	}

	/**
	 * One entry, or null for a slug or version the gateway could not read as a plain value.
	 *
	 * @param string $slug    Plugin directory slug.
	 * @param string $version Plugin version, '' when it has none.
	 *
	 * @return array{plugin: string, version: string}|null
	 */
	private static function entry( $slug, $version ) {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_.-]{1,64}$/D', $slug ) ) {
			return null;
		}

		return array(
			'plugin'  => $slug,
			'version' => FKMCP_Connector_Mcp::clean_version( (string) $version ),
		);
	}
}
