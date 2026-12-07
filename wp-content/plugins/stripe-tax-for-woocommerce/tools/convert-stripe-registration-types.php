#!/usr/bin/env php
<?php
/**
 * Convert Stripe's US registration types CSV export to normalized JSON.
 *
 * Usage:
 * php tools/convert-stripe-registration-types.php <input.csv> <output.json>
 */

declare(strict_types=1);

// This standalone CLI utility runs without WordPress or WP_Filesystem loaded.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fread
// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode

const REQUIRED_COLUMNS = array(
	'State',
	'Local jurisdiction',
	'Tax type',
	'Jurisdiction level',
	'Jurisdiction code',
);

/**
 * Write a message to STDERR.
 *
 * @param string $message Message to write.
 *
 * @return void
 */
function write_error(string $message): void {
	fwrite(STDERR, $message . PHP_EOL);
}

/**
 * Read and validate the CSV header.
 *
 * @param resource $handle CSV file handle.
 *
 * @return string[]
 *
 * @throws RuntimeException If the CSV is empty or has unexpected columns.
 */
function read_header($handle): array {
	$byte_order_mark = fread($handle, 3);
	if ("\xEF\xBB\xBF" !== $byte_order_mark) {
		rewind($handle);
	}

	$header = fgetcsv($handle, 0, ',', '"', '\\');
	if (false === $header) {
		throw new RuntimeException('The CSV file is empty.');
	}

	$missing = array_diff(REQUIRED_COLUMNS, $header);
	if (array() !== $missing) {
		throw new RuntimeException(
			'Missing required CSV columns: ' . implode(', ', $missing)
		);
	}

	return $header;
}

/**
 * Sort all keys in the normalized catalog for deterministic output.
 *
 * @param array<string, mixed> $states Normalized states.
 *
 * @return array<string, mixed>
 */
function sort_states(array $states): array {
	uksort($states, 'strnatcasecmp');

	foreach ($states as &$types) {
		uksort($types, 'strnatcasecmp');

		foreach ($types as &$type) {
			uksort($type['jurisdictions'], 'strnatcasecmp');
		}
		unset($type);
	}
	unset($types);

	return $states;
}

/**
 * Convert the Stripe CSV export into the catalog consumed by the plugin.
 *
 * @param string $input_path Input CSV path.
 *
 * @return array<string, mixed>
 *
 * @throws RuntimeException If the input cannot be read or contains invalid data.
 */
function convert_csv(string $input_path): array {
	$handle = fopen($input_path, 'rb');
	if (false === $handle) {
		throw new RuntimeException('Unable to open input CSV: ' . $input_path);
	}

	try {
		$header = read_header($handle);
		$states = array();
		$line   = 1;

		while (true) {
			$values = fgetcsv($handle, 0, ',', '"', '\\');
			if (false === $values) {
				break;
			}

			++$line;

			if (array(null) === $values || array() === $values) {
				continue;
			}

			if (count($header) !== count($values)) {
				throw new RuntimeException(
					sprintf(
						'Line %d has %d columns; expected %d.',
						$line,
						count($values),
						count($header)
					)
				);
			}

			$row = array_combine($header, array_map('trim', $values));
			if (false === $row) {
				throw new RuntimeException(sprintf('Unable to parse line %d.', $line));
			}

			$state              = $row['State'];
			$tax_type_label     = $row['Tax type'];
			$jurisdiction_name  = $row['Local jurisdiction'];
			$jurisdiction_level = strtolower($row['Jurisdiction level']);
			$jurisdiction_code  = $row['Jurisdiction code'];

			if ('' === $state || '' === $tax_type_label) {
				throw new RuntimeException(
					sprintf('Line %d must contain both State and Tax type.', $line)
				);
			}

			if (! isset($states[$state][$tax_type_label])) {
				$states[$state][$tax_type_label] = array(
					'jurisdictions' => array(),
				);
			}

			if ('' === $jurisdiction_name && '' === $jurisdiction_code) {
				if ('' !== $jurisdiction_level && 'state' !== $jurisdiction_level) {
					throw new RuntimeException(
						sprintf(
							'Line %d has jurisdiction level "%s" without a local jurisdiction.',
							$line,
							$jurisdiction_level
						)
					);
				}

				continue;
			}

			if (
				'' === $jurisdiction_name
				|| '' === $jurisdiction_level
				|| '' === $jurisdiction_code
			) {
				throw new RuntimeException(
					sprintf(
						'Line %d must contain Local jurisdiction, Jurisdiction level, and Jurisdiction code together.',
						$line
					)
				);
			}

			if (isset($states[$state][$tax_type_label]['jurisdictions'][$jurisdiction_code])) {
				throw new RuntimeException(
					sprintf(
						'Duplicate jurisdiction code "%s" for state "%s" and type "%s" on line %d.',
						$jurisdiction_code,
						$state,
						$tax_type_label,
						$line
					)
				);
			}

			$states[$state][$tax_type_label]['jurisdictions'][$jurisdiction_code] = array(
				'name'  => $jurisdiction_name,
				'level' => $jurisdiction_level,
			);
		}
	} finally {
		fclose($handle);
	}

	if (array() === $states) {
		throw new RuntimeException('The CSV does not contain any registration types.');
	}

	return array(
		'schema_version' => 1,
		'country'        => 'US',
		'states'         => sort_states($states),
	);
}

/**
 * Encode and write the normalized catalog.
 *
 * @param array<string, mixed> $catalog     Normalized catalog.
 * @param string               $output_path Output JSON path.
 *
 * @return void
 *
 * @throws RuntimeException If the output cannot be encoded or written.
 */
function write_catalog(array $catalog, string $output_path): void {
	$json = json_encode(
		$catalog,
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
	);
	if (false === $json) {
		throw new RuntimeException('Unable to encode JSON: ' . json_last_error_msg());
	}

	$output_directory = dirname($output_path);
	if (! is_dir($output_directory)) {
		throw new RuntimeException('Output directory does not exist: ' . $output_directory);
	}

	if (false === file_put_contents($output_path, $json . PHP_EOL)) {
		throw new RuntimeException('Unable to write output JSON: ' . $output_path);
	}
}

if (3 !== $argc) {
	write_error(
		'Usage: php tools/convert-stripe-registration-types.php <input.csv> <output.json>'
	);
	exit(1);
}

try {
	$catalog = convert_csv($argv[1]);
	write_catalog($catalog, $argv[2]);

	$registration_type_count = 0;
	$jurisdiction_count      = 0;
	foreach ($catalog['states'] as $types) {
		$registration_type_count += count($types);
		foreach ($types as $type_data) {
			$jurisdiction_count += count($type_data['jurisdictions']);
		}
	}

	fwrite(
		STDOUT,
		sprintf(
			"Created %s with %d states, %d state/type combinations, and %d jurisdictions.\n",
			$argv[2],
			count($catalog['states']),
			$registration_type_count,
			$jurisdiction_count
		)
	);
} catch (Throwable $error) {
	write_error('Error: ' . $error->getMessage());
	exit(1);
}
