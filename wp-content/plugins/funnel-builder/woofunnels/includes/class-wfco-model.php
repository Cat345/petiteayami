<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( 'WFCO_Model' ) ) {
	#[AllowDynamicProperties]
	abstract class WFCO_Model { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- WFTP_/WFCO_ is an established FunnelKit family prefix; PCP's frequency-based prefix detection is distribution-dependent and misses small families.
		static $primary_key = 'id';
		static $count = 20;

		static function get( $value ) {
			global $wpdb;

			return $wpdb->get_row( self::_fetch_sql( $value ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL,PluginCheck.Security.DirectDB.UnescapedDBParameter -- pre-assembled query-builder execution; audited in bin/SECURITY-SQLI-QUERY-BUILDER-AUDIT.md, invisible to taint tracking.
		}

		private static function _fetch_sql( $value ) {
			global $wpdb;
			$sql = sprintf( 'SELECT * FROM %s WHERE %s = %%s', self::_table(), static::$primary_key );

			return $wpdb->prepare( $sql, $value ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL
		}

		private static function _table() {
			global $wpdb;
			$tablename = strtolower( get_called_class() );

			$tablename = str_replace( 'wfco_model_', 'wfco_', $tablename );

			return $wpdb->prefix . $tablename;
		}

		static function insert( $data ) {
			global $wpdb;
			$wpdb->insert( self::_table(), $data ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		}

		static function update( $data, $where ) {
			global $wpdb;
			$wpdb->update( self::_table(), $data, $where ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		static function delete( $value ) {
			global $wpdb;
			$sql = sprintf( 'DELETE FROM %s WHERE %s = %%s', esc_sql( self::_table() ), esc_sql( static::$primary_key ) );

			return $wpdb->query( $wpdb->prepare( $sql, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL,PluginCheck.Security.DirectDB.UnescapedDBParameter -- pre-assembled query-builder execution; audited in bin/SECURITY-SQLI-QUERY-BUILDER-AUDIT.md, invisible to taint tracking.
		}

		static function insert_id() {
			global $wpdb;

			return $wpdb->insert_id;
		}

		static function now() {
			return self::time_to_date( time() );
		}

		static function time_to_date( $time ) {
			return gmdate( 'Y-m-d H:i:s', $time );
		}

		static function date_to_time( $date ) {
			return strtotime( $date . ' GMT' );
		}

		static function num_rows() {
			global $wpdb;

			return $wpdb->num_rows;
		}

		static function count_rows( $dependency = null ) {
			global $wpdb;

			$sql = 'SELECT COUNT(*) FROM ' . self::_table();
			if ( ! is_null( $dependency ) ) {
				// Identifiers cannot be bound by prepare(); accept only plain table/column names.
				foreach ( array( 'dependency_table', 'dependent_col', 'dependency_col', 'col_name', 'connector_table', 'connector_col' ) as $identifier ) {
					if ( isset( $dependency[ $identifier ] ) && 1 !== preg_match( '/^[A-Za-z0-9_]+$/', (string) $dependency[ $identifier ] ) ) {
						return 0;
					}
				}
				$col_value = isset( $dependency['col_value'] ) ? $dependency['col_value'] : '';

				$sql .= ' INNER JOIN ' . $dependency['dependency_table'];
				$sql .= ' on ' . self::_table() . '.' . $dependency['dependent_col'];
				$sql .= ' =' . $dependency['dependency_table'] . '.' . $dependency['dependency_col'];
				$sql .= $wpdb->prepare( ' WHERE ' . $dependency['dependency_table'] . '.' . $dependency['col_name'] . ' = %s', $col_value ); //phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				if ( isset( $dependency['connector_id'] ) ) {
					$connector_id = absint( $dependency['connector_id'] );
					$sql         .= $wpdb->prepare( ' AND ' . $dependency['connector_table'] . '.' . $dependency['connector_col'] . ' = %d', $connector_id ); //phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				}
			}

			return $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL,PluginCheck.Security.DirectDB.UnescapedDBParameter -- pre-assembled query-builder execution; audited in bin/SECURITY-SQLI-QUERY-BUILDER-AUDIT.md, invisible to taint tracking.
		}

		static function get_specific_rows( $where_key, $where_value ) {
			global $wpdb;
			$table_name = self::_table();

			// Whitelist allowed column names to prevent column injection
			$allowed_columns = array( 'ID', 'id', 'slug', 'connector_id' );
			if ( ! in_array( $where_key, $allowed_columns, true ) ) {
				return array();
			}

			$results = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . esc_sql( $table_name ) . ' WHERE `' . esc_sql( $where_key ) . '` = %s', $where_value ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- $table_name from self::_table() (trusted); $where_key whitelisted above; $where_value bound via %s. direct operation on the plugin's own custom table; WordPress provides no CRUD or object-cache API for it.

			return $results;
		}

		static function get_results( $query, $params = [] ) {
			global $wpdb;
			$query = str_replace( '{table_name}', self::_table(), $query );
			if ( ! empty( $params ) ) {
				$query = $wpdb->prepare( $query, ...$params ); //phpcs:ignore WordPress.DB.PreparedSQL
			}
			$results = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL,PluginCheck.Security.DirectDB.UnescapedDBParameter -- pre-assembled query-builder execution; audited in bin/SECURITY-SQLI-QUERY-BUILDER-AUDIT.md, invisible to taint tracking.

			return $results;
		}

		static function delete_multiple( $query ) {
			global $wpdb;
			$query = str_replace( '{table_name}', self::_table(), $query );
			$wpdb->query( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL,PluginCheck.Security.DirectDB.UnescapedDBParameter -- pre-assembled query-builder execution; audited in bin/SECURITY-SQLI-QUERY-BUILDER-AUDIT.md, invisible to taint tracking.
		}

		static function update_multiple( $query ) {
			global $wpdb;
			$query = str_replace( '{table_name}', self::_table(), $query );
			$wpdb->query( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL,PluginCheck.Security.DirectDB.UnescapedDBParameter -- pre-assembled query-builder execution; audited in bin/SECURITY-SQLI-QUERY-BUILDER-AUDIT.md, invisible to taint tracking.
		}
	}
}