<?php
declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine;
if (!defined('ABSPATH')) exit;
use WP_Theme_JSON_Resolver;
class Theme_Json_Cache {
public static function clean(): void {
WP_Theme_JSON_Resolver::clean_cached_data();
if ( class_exists( 'WP_Theme_JSON_Resolver_Gutenberg' ) ) {
\WP_Theme_JSON_Resolver_Gutenberg::clean_cached_data();
}
}
public static function clean_on_next_blog_switch(): void {
if ( false === has_action( 'switch_blog', array( self::class, 'clean_on_blog_switch' ) ) ) {
add_action( 'switch_blog', array( self::class, 'clean_on_blog_switch' ), 10, 2 );
}
}
public static function clean_on_blog_switch( $new_blog_id, $prev_blog_id ): void {
if ( (int) $new_blog_id === (int) $prev_blog_id ) {
return;
}
remove_action( 'switch_blog', array( self::class, 'clean_on_blog_switch' ), 10 );
self::clean();
}
}
