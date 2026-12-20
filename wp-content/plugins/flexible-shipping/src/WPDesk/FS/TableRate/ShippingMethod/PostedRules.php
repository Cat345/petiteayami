<?php

namespace WPDesk\FS\TableRate\ShippingMethod;

use InvalidArgumentException;
use WPDesk\FS\TableRate\Rule\Condition\Price;
use WPDesk\FS\TableRate\Rule\Condition\Weight;

/**
 * Serializes the modal fallback and unpacks the rules editor's single form field.
 */
final class PostedRules {

	private const RANGE_CONDITIONS = [ Price::CONDITION_ID, Weight::CONDITION_ID ];

	/**
	 * Fill in empty controls for older stored rules only, never for incoming data.
	 * The WooCommerce modal does not mount the editor that normally renders them.
	 */
	public static function encode_fallback( array $rules ): string {
		foreach ( $rules as $index => $rule ) {
			foreach ( $rule['conditions'] as $key => $condition ) {
				if ( in_array( $condition['condition_id'] ?? null, self::RANGE_CONDITIONS, true ) ) {
					$rules[ $index ]['conditions'][ $key ] += [
						'min' => '',
						'max' => '',
					];
				}
			}
			foreach ( $rule['additional_costs'] ?? [] as $key => $cost ) {
				if ( ! is_array( $cost ) ) {
					continue;
				}
				$rules[ $index ]['additional_costs'][ $key ] += [
					'additional_cost' => '',
					'per_value'       => '',
				];
			}

			// A deleted row can leave gaps that json_encode would turn into an object.
			foreach ( [ 'conditions', 'additional_costs' ] as $group ) {
				if ( is_array( $rules[ $index ][ $group ] ?? null ) ) {
					$rules[ $index ][ $group ] = array_values( $rules[ $index ][ $group ] );
				}
			}
		}

		return (string) json_encode(
			[
				'count' => count( $rules ),
				'rules' => array_values( $rules ),
			]
		);
	}

	/**
	 * @param mixed $value Posted field from WooCommerce.
	 *
	 * @throws InvalidArgumentException When the submitted table is incomplete.
	 */
	public static function decode( $value ): array {
		// WooCommerce unslashes modal saves, but regular WordPress form posts are slashed.
		if ( is_string( $value ) && 0 === strpos( ltrim( $value ), '{\"' ) ) {
			$value = wp_unslash( $value );
		}

		$table = is_string( $value ) ? json_decode( $value ) : null;
		if ( ! isset( $table->count, $table->rules ) || ! is_array( $table->rules ) || count( $table->rules ) !== $table->count ) {
			throw self::invalid_table();
		}

		$rules = [];
		foreach ( $table->rules as $rule ) {
			if ( ! self::is_input_value( $rule->cost_per_order ?? null ) || empty( $rule->conditions ) || ! is_array( $rule->conditions ) ) {
				throw self::invalid_table();
			}

			foreach ( $rule->conditions as $index => $condition ) {
				if ( ! is_string( $condition->condition_id ?? null ) || '' === trim( $condition->condition_id ) ) {
					throw self::invalid_table();
				}
				if ( in_array( sanitize_key( $condition->condition_id ), self::RANGE_CONDITIONS, true )
					&& ( ! self::is_input_value( $condition->min ?? null ) || ! self::is_input_value( $condition->max ?? null ) )
				) {
					throw self::invalid_table();
				}
				$rule->conditions[ $index ] = (array) $condition;
			}

			if ( property_exists( $rule, 'additional_costs' ) ) {
				$rule->additional_costs = self::decode_additional_costs( $rule->additional_costs );
			}

			$rules[] = (array) $rule;
		}

		return $rules;
	}

	/**
	 * @param mixed $costs Additional costs in a posted rule.
	 */
	private static function decode_additional_costs( $costs ): array {
		if ( ! is_array( $costs ) ) {
			throw self::invalid_table();
		}
		foreach ( $costs as $index => $cost ) {
			if ( ! is_string( $cost->based_on ?? null ) || '' === trim( $cost->based_on )
				|| ! self::is_input_value( $cost->additional_cost ?? null )
				|| ! self::is_input_value( $cost->per_value ?? null )
			) {
				throw self::invalid_table();
			}
			$costs[ $index ] = (array) $cost;
		}

		return $costs;
	}

	/**
	 * Form controls submit strings, but older stored rules may contain numbers.
	 *
	 * @param mixed $value Field value.
	 */
	private static function is_input_value( $value ): bool {
		return is_string( $value ) || is_int( $value ) || is_float( $value );
	}

	private static function invalid_table(): InvalidArgumentException {
		return new InvalidArgumentException( __( 'Shipping rules could not be saved because the rules table is missing or incomplete. Reload the page and try again.', 'flexible-shipping' ) );
	}
}
