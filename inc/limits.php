<?php
/**
 * Resource budgets for processing untrusted media.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Limits;

use HM\MediaPiiCleaner\Storage;

/**
 * List every MIME type this plugin has a sanitizer for.
 *
 * @return string[]
 */
function covered_mime_types() : array {
	return [
		...HM_MEDIA_PII_CLEANER_IMAGE_MIMES,
		HM_MEDIA_PII_CLEANER_PDF_MIME,
		...HM_MEDIA_PII_CLEANER_VIDEO_MIMES,
		...HM_MEDIA_PII_CLEANER_OOXML_MIMES,
	];
}

/**
 * Is a MIME type one this plugin has a sanitizer for?
 *
 * @param string $mime MIME type.
 */
function is_covered_mime( string $mime ) : bool {
	return in_array( $mime, covered_mime_types(), true );
}

/**
 * List the MIME types that are processed, after the `hm_media_pii_cleaner_mime_types`
 * filter. Types the plugin has no sanitizer for are ignored.
 *
 * @return string[]
 */
function enabled_mime_types() : array {
	$covered = covered_mime_types();

	/**
	 * Filter the MIME types this plugin processes.
	 *
	 * Uploads and CLI runs skip every type that is left out. Attachments of a
	 * skipped type are not touched and get no status.
	 *
	 * @param string[] $types MIME types, by default every covered type.
	 */
	$types = apply_filters( 'hm_media_pii_cleaner_mime_types', $covered );

	if ( ! is_array( $types ) ) {
		_doing_it_wrong(
			'hm_media_pii_cleaner_mime_types',
			esc_html__( 'The filter must return an array. No MIME types will be processed.', 'hm-media-pii-cleaner' ),
			'1.0.0'
		);
		return [];
	}

	return array_values( array_intersect( $covered, array_filter( $types, 'is_string' ) ) );
}

/**
 * Is a MIME type processed, given the `hm_media_pii_cleaner_mime_types` filter?
 *
 * @param string $mime MIME type.
 */
function is_enabled_mime( string $mime ) : bool {
	return in_array( $mime, enabled_mime_types(), true );
}

/**
 * Return the configured hard ceiling for a covered MIME type.
 *
 * @param string $mime MIME type.
 */
function configured_limit_for_mime( string $mime ) : int {
	if ( in_array( $mime, HM_MEDIA_PII_CLEANER_IMAGE_MIMES, true ) ) {
		return max( 0, (int) HM_MEDIA_PII_CLEANER_MAX_IMAGE_BYTES );
	}
	if ( HM_MEDIA_PII_CLEANER_PDF_MIME === $mime ) {
		return max( 0, (int) HM_MEDIA_PII_CLEANER_MAX_PDF_BYTES );
	}
	if ( in_array( $mime, HM_MEDIA_PII_CLEANER_VIDEO_MIMES, true ) ) {
		return max( 0, (int) HM_MEDIA_PII_CLEANER_MAX_VIDEO_BYTES );
	}
	if ( in_array( $mime, HM_MEDIA_PII_CLEANER_OOXML_MIMES, true ) ) {
		return max( 0, (int) HM_MEDIA_PII_CLEANER_MAX_OOXML_BYTES );
	}

	return 0;
}

/**
 * Estimate how many simultaneous full-file buffers a format can require.
 *
 * @param string $mime MIME type.
 */
function memory_multiplier_for_mime( string $mime ) : int {
	if ( HM_MEDIA_PII_CLEANER_PDF_MIME === $mime ) {
		return 3;
	}
	if ( in_array( $mime, HM_MEDIA_PII_CLEANER_VIDEO_MIMES, true ) ) {
		return 5;
	}

	return 4;
}

/**
 * Raise PHP's memory limit for processing media, as far as WordPress allows.
 *
 * WordPress applies `WP_MAX_MEMORY_LIMIT` and the `hm_media_pii_cleaner_memory_limit`
 * filter. The limits below read the memory limit when they are called, so they
 * follow the raised value.
 */
function raise_memory_limit() : void {
	if ( function_exists( 'wp_raise_memory_limit' ) ) {
		wp_raise_memory_limit( 'hm_media_pii_cleaner' );
	}
}

/**
 * Convert a PHP ini byte value (for example 128M or -1) to bytes.
 *
 * @param string $value Raw ini value.
 */
function parse_ini_bytes( string $value ) : int {
	$value = trim( $value );
	if ( '' === $value ) {
		return 0;
	}
	if ( '-1' === $value ) {
		return -1;
	}

	$unit   = strtolower( substr( $value, -1 ) );
	$number = (float) $value;
	$factor = match ( $unit ) {
		'g'     => 1024 ** 3,
		'm'     => 1024 ** 2,
		'k'     => 1024,
		default => 1,
	};

	return max( 0, (int) floor( $number * $factor ) );
}

/**
 * Return the lower of the configured ceiling and the current memory-safe size.
 * Optional memory arguments make the calculation deterministic in tests.
 *
 * @param string   $mime               MIME type.
 * @param int|null $memory_limit_bytes PHP memory limit in bytes; null reads ini.
 * @param int|null $memory_usage_bytes Current allocated memory; null reads PHP.
 */
function processing_limit_for_mime( string $mime, ?int $memory_limit_bytes = null, ?int $memory_usage_bytes = null ) : int {
	$configured = configured_limit_for_mime( $mime );
	if ( 0 === $configured ) {
		return 0;
	}

	$memory_limit_bytes ??= parse_ini_bytes( (string) ini_get( 'memory_limit' ) );
	if ( $memory_limit_bytes < 0 ) {
		return $configured;
	}

	$memory_usage_bytes ??= memory_get_usage( true );
	$available            = $memory_limit_bytes - $memory_usage_bytes - max( 0, (int) HM_MEDIA_PII_CLEANER_MEMORY_RESERVE_BYTES );
	if ( $available <= 0 ) {
		return 0;
	}

	$memory_safe = intdiv( $available, memory_multiplier_for_mime( $mime ) );

	return min( $configured, max( 0, $memory_safe ) );
}

/**
 * Explain why a byte length exceeds its processing budget.
 *
 * @param int      $size               File/data size in bytes.
 * @param string   $mime               MIME type.
 * @param int|null $memory_limit_bytes Optional deterministic memory limit.
 * @param int|null $memory_usage_bytes Optional deterministic memory usage.
 * @param bool     $configured_only    Compare with the configured maximum only, not the memory-safe size.
 * @return string Empty when allowed; an error otherwise.
 */
function size_error( int $size, string $mime, ?int $memory_limit_bytes = null, ?int $memory_usage_bytes = null, bool $configured_only = false ) : string {
	if ( $configured_only ) {
		$limit = configured_limit_for_mime( $mime );

		if ( $size >= 0 && $size <= $limit ) {
			return '';
		}

		return sprintf(
			'File is %s; the maximum size for %s is %s.',
			format_bytes( max( 0, $size ) ),
			$mime,
			format_bytes( $limit )
		);
	}

	$limit = processing_limit_for_mime( $mime, $memory_limit_bytes, $memory_usage_bytes );

	return limit_error( $size, $mime, $limit );
}

/**
 * Explain why a byte length exceeds a given processing limit.
 *
 * @param int    $size  File/data size in bytes.
 * @param string $mime  MIME type.
 * @param int    $limit Largest size allowed, in bytes.
 * @return string Empty when allowed; an error otherwise.
 */
function limit_error( int $size, string $mime, int $limit ) : string {
	if ( $size >= 0 && $size <= $limit ) {
		return '';
	}

	return sprintf(
		'File is %s; the safe processing limit for %s in this PHP worker is %s.',
		format_bytes( max( 0, $size ) ),
		$mime,
		format_bytes( $limit )
	);
}

/**
 * Say which ceiling a file that is too large has reached.
 *
 * @param int    $size File/data size in bytes.
 * @param string $mime MIME type.
 * @return string Too_Large_Exception::CAUSE_MAXIMUM when the file is over the configured maximum, otherwise CAUSE_MEMORY.
 */
function too_large_cause( int $size, string $mime ) : string {
	return $size > configured_limit_for_mime( $mime ) ? Too_Large_Exception::CAUSE_MAXIMUM : Too_Large_Exception::CAUSE_MEMORY;
}

/**
 * Assert that a file can be processed within a resource budget.
 *
 * @param string   $path  File path.
 * @param string   $mime  MIME type.
 * @param int|null $limit Largest size allowed, in bytes. When null, the budget the memory in use now leaves.
 * @return int The file size in bytes.
 * @throws \RuntimeException When the file size is unavailable.
 * @throws Too_Large_Exception When the file is over its budget.
 */
function assert_file_processable( string $path, string $mime, ?int $limit = null ) : int {
	$size = Storage\size( $path );
	if ( null === $size ) {
		throw new \RuntimeException( 'Unable to determine the attachment file size.' );
	}

	$error = null === $limit ? size_error( $size, $mime ) : limit_error( $size, $mime, $limit );
	if ( '' !== $error ) {
		throw new Too_Large_Exception( $error, too_large_cause( $size, $mime ) );
	}

	return $size;
}

/**
 * Assert that a PDF with this many objects fits the memory that is left.
 *
 * A PDF needs memory for each object it lists, whatever its size in bytes, as
 * well as for the copies of the file itself.
 *
 * @param int      $objects            Number of objects in the file's cross-reference data.
 * @param int      $size               File size in bytes.
 * @param int|null $memory_limit_bytes PHP memory limit in bytes; null reads ini.
 * @param int|null $memory_usage_bytes Memory allocated before the file was read; null reads PHP.
 * @throws Too_Large_Exception When the objects and the file need more than the memory left.
 */
function assert_pdf_objects_processable( int $objects, int $size, ?int $memory_limit_bytes = null, ?int $memory_usage_bytes = null ) : void {
	$memory_limit_bytes ??= parse_ini_bytes( (string) ini_get( 'memory_limit' ) );
	if ( $memory_limit_bytes < 0 ) {
		return;
	}

	$memory_usage_bytes ??= memory_get_usage( true );
	$available            = max( 0, $memory_limit_bytes - $memory_usage_bytes - max( 0, (int) HM_MEDIA_PII_CLEANER_MEMORY_RESERVE_BYTES ) );
	$needed               = $objects * max( 0, (int) HM_MEDIA_PII_CLEANER_PDF_BYTES_PER_OBJECT ) + $size * memory_multiplier_for_mime( HM_MEDIA_PII_CLEANER_PDF_MIME );

	if ( $needed > $available ) {
		throw new Too_Large_Exception(
			sprintf(
				'PDF has %d objects; with the file of %s they need about %s, and %s is available in this PHP worker.',
				$objects,
				format_bytes( $size ),
				format_bytes( $needed ),
				format_bytes( $available )
			)
		);
	}
}

/**
 * Assert that a PDF with a large JPEG image fits the memory that is left.
 *
 * Cleaning an image copies its bytes up to four times, one image at a time: the writer reads
 * them, strips them into a new string, rebuilds that string, and the output then holds them
 * again. The file needs its size plus four times the largest image, or the usual copies of the
 * file if that is more.
 *
 * @param int      $largest_image      Length of the longest DCTDecode image stream in bytes.
 * @param int      $size               File size in bytes.
 * @param int|null $memory_limit_bytes PHP memory limit in bytes; null reads ini.
 * @param int|null $memory_usage_bytes Memory allocated before the file was read; null reads PHP.
 * @throws Too_Large_Exception When the file and its largest image need more than the memory left.
 */
function assert_pdf_images_processable( int $largest_image, int $size, ?int $memory_limit_bytes = null, ?int $memory_usage_bytes = null ) : void {
	$memory_limit_bytes ??= parse_ini_bytes( (string) ini_get( 'memory_limit' ) );
	if ( $memory_limit_bytes < 0 ) {
		return;
	}

	$memory_usage_bytes ??= memory_get_usage( true );
	$available            = max( 0, $memory_limit_bytes - $memory_usage_bytes - max( 0, (int) HM_MEDIA_PII_CLEANER_MEMORY_RESERVE_BYTES ) );
	$needed               = max( $size * memory_multiplier_for_mime( HM_MEDIA_PII_CLEANER_PDF_MIME ), $size + 4 * $largest_image );

	if ( $needed > $available ) {
		throw new Too_Large_Exception(
			sprintf(
				'PDF has a JPEG image of %s; with the file of %s they need about %s, and %s is available in this PHP worker.',
				format_bytes( $largest_image ),
				format_bytes( $size ),
				format_bytes( $needed ),
				format_bytes( $available )
			)
		);
	}
}

/**
 * Assert that an in-memory payload fits a resource budget.
 *
 * @param string   $data  Bytes to process.
 * @param string   $mime  MIME type.
 * @param int|null $limit Largest size allowed, in bytes. When null, the budget the memory in use now leaves.
 * @throws Too_Large_Exception When the payload is over budget.
 */
function assert_data_processable( string $data, string $mime, ?int $limit = null ) : void {
	$error = null === $limit ? size_error( strlen( $data ), $mime ) : limit_error( strlen( $data ), $mime, $limit );
	if ( '' !== $error ) {
		throw new Too_Large_Exception( $error, too_large_cause( strlen( $data ), $mime ) );
	}
}

/**
 * Read a file without ever consuming more than its current processing budget.
 *
 * The size check gives a useful early error, while the capped stream read also
 * protects against a file that changes between the check and the read. The bytes
 * read must be as many as the size reported, so a streamed read that ends early
 * is never returned as the whole file.
 *
 * @param string $path File path.
 * @param string $mime MIME type.
 * @return string File bytes.
 * @throws \RuntimeException When the file cannot be safely read.
 * @throws Too_Large_Exception When the file is over its budget.
 */
function read_file( string $path, string $mime ) : string {
	$size   = assert_file_processable( $path, $mime );
	$limit  = processing_limit_for_mime( $mime );
	$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable file is reported by the exception below.

	if ( false === $handle ) {
		throw new \RuntimeException( 'Unable to open the attachment file for reading.' );
	}

	try {
		$data = stream_get_contents( $handle, $limit + 1 );
		if ( false === $data ) {
			throw new \RuntimeException( 'Unable to read the attachment file.' );
		}

		if ( strlen( $data ) > $limit ) {
			throw new Too_Large_Exception( size_error( strlen( $data ), $mime ), too_large_cause( strlen( $data ), $mime ) );
		}

		// feof() is not set until a read passes the final byte, so probe once.
		if ( '' !== fread( $handle, 1 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			throw new \RuntimeException( 'Attachment grew beyond its safe processing limit while it was being read.' );
		}

		if ( strlen( $data ) !== $size ) {
			throw new \RuntimeException( sprintf( 'Short read: expected %d bytes, got %d.', $size, strlen( $data ) ) );
		}
	} finally {
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	return $data;
}

/**
 * Human-readable binary byte count without requiring WordPress formatting helpers.
 *
 * @param int $bytes Byte count.
 */
function format_bytes( int $bytes ) : string {
	if ( $bytes >= 1024 ** 3 ) {
		return round( $bytes / ( 1024 ** 3 ), 1 ) . ' GiB';
	}
	if ( $bytes >= 1024 ** 2 ) {
		return round( $bytes / ( 1024 ** 2 ), 1 ) . ' MiB';
	}
	if ( $bytes >= 1024 ) {
		return round( $bytes / 1024, 1 ) . ' KiB';
	}

	return $bytes . ' bytes';
}
