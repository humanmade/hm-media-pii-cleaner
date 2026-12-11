<?php
/**
 * Storage for attachment files: existence checks, writes, deletes and private
 * copies, for plain filesystem paths and for object storage.
 *
 * A storage handler does the work for each path. `handler_for()` picks it from
 * the `hm_media_pii_cleaner_storage_handlers` filter, whose default is the
 * handler for S3 Uploads 3 or later (`S3_Uploads_Handler`). Any path no handler
 * claims goes to the base `Handler`, which trusts PHP's file and stream
 * functions, so it handles local paths, `file://`, S3 Uploads' local mode and
 * any other stream wrapper.
 *
 * The functions here pass each call on to the handler for its path.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Storage;

use HM\MediaPiiCleaner\Files;

/**
 * Is this path on the local filesystem rather than a remote stream wrapper
 * such as `s3://`?
 *
 * @param string $path File path or stream URL.
 * @return bool
 */
function is_local_path( string $path ) : bool {
	return ! wp_is_stream( $path ) || str_starts_with( $path, 'file://' );
}

/**
 * Get the shared handler for S3 Uploads' `s3://` paths.
 *
 * @return S3_Uploads_Handler
 */
function s3_uploads_handler() : S3_Uploads_Handler {
	static $handler = null;

	return $handler ??= new S3_Uploads_Handler();
}

/**
 * Get the shared handler for paths no other handler claims.
 *
 * @return Handler
 */
function default_handler() : Handler {
	static $handler = null;

	return $handler ??= new Handler();
}

/**
 * Report a bad `hm_media_pii_cleaner_storage_handlers` result, once per request for each kind.
 *
 * @param string $kind    Type of the bad value, such as `string` or a class name, or `non-array`.
 * @param string $message What is wrong.
 */
function report_invalid_handler( string $kind, string $message ) : void {
	static $reported = [];

	if ( isset( $reported[ $kind ] ) ) {
		return;
	}

	$reported[ $kind ] = true;

	_doing_it_wrong( 'hm_media_pii_cleaner_storage_handlers', esc_html( $message ), '1.0.0' );
}

/**
 * Get the handler for a path.
 *
 * The first handler of the `hm_media_pii_cleaner_storage_handlers` filter whose
 * `supports()` is true for the path wins, and the base `Handler` handles a path
 * none of them claims.
 *
 * @param string $path File path or stream URL.
 * @return Handler
 */
function handler_for( string $path ) : Handler {
	$defaults = [ s3_uploads_handler() ];

	/**
	 * Filters the storage handlers, in the order they are asked whether they support a path.
	 *
	 * Each entry is an instance of `HM\MediaPiiCleaner\Storage\Handler`, and the first
	 * one whose `supports()` returns true for a path handles it. Add a handler for
	 * another stream wrapper, such as one whose `file_exists()` can't be trusted, ahead
	 * of the defaults to take its paths over. Entries that aren't handlers are ignored.
	 *
	 * @param Handler[] $handlers Storage handlers. The default is the S3 Uploads handler.
	 */
	$handlers = apply_filters( 'hm_media_pii_cleaner_storage_handlers', $defaults );

	if ( ! is_array( $handlers ) ) {
		report_invalid_handler( 'non-array', 'The filter must return an array of storage handlers. The default handlers are used.' );
		$handlers = $defaults;
	}

	foreach ( $handlers as $handler ) {
		if ( ! $handler instanceof Handler ) {
			report_invalid_handler( get_debug_type( $handler ), 'Storage handlers must extend HM\MediaPiiCleaner\Storage\Handler.' );
			continue;
		}

		if ( $handler->supports( $path ) ) {
			return $handler;
		}
	}

	return default_handler();
}

/**
 * Is this path an `s3://` URL that is handled through S3 Uploads' S3 client?
 *
 * S3 Uploads' local mode maps `s3://` to the local filesystem, so it doesn't count.
 *
 * @param string $path File path or stream URL.
 * @return bool
 */
function is_client_backed( string $path ) : bool {
	$handler = handler_for( $path );

	return $handler instanceof S3_Uploads_Handler && '' === $handler->unsupported_reason( $path );
}

/**
 * Is this an `s3://` path that no handler can handle safely?
 *
 * That is an `s3://` URL that S3 Uploads' handler claims while S3 Uploads 3 or
 * later isn't active, so its wrapper is S3 Uploads 2 or an AWS SDK wrapper whose
 * stat and delete answers can't be trusted.
 *
 * @param string $path File path or stream URL.
 * @return bool
 */
function is_unsupported_s3_path( string $path ) : bool {
	$handler = handler_for( $path );

	return $handler instanceof S3_Uploads_Handler && '' !== $handler->unsupported_reason( $path );
}

/**
 * Work out whether a file is there to be read.
 *
 * @param string $path File path or stream URL.
 * @return string `present`, `missing` or `unknown`. Only a path whose handler can't trust its storage is ever unknown.
 */
function state( string $path ) : string {
	return handler_for( $path )->state( $path );
}

/**
 * Get a file's size in bytes.
 *
 * @param string $path File path or stream URL.
 * @return int|null Size in bytes, or null when it can't be determined.
 */
function size( string $path ) : ?int {
	return handler_for( $path )->size( $path );
}

/**
 * Get the directory the plugin keeps its temporary files in.
 *
 * That is `get_temp_dir()`, unless it is inside a served directory, and then PHP's system temporary directory.
 *
 * @return string Directory path, with a trailing slash.
 */
function temp_dir() : string {
	$directory = get_temp_dir();

	return trailingslashit( Files\is_in_served_directory( $directory ) ? sys_get_temp_dir() : $directory );
}

/**
 * Get a local file to read a file from.
 *
 * A local path is returned as it is. Any other file is copied to a new file in
 * `temp_dir()`, named with `HM_MEDIA_PII_CLEANER_TEMP_PREFIX`, with mode 0600,
 * once that directory has room for it plus `HM_MEDIA_PII_CLEANER_TEMP_HEADROOM_BYTES`.
 * PHP spills the output of a file over 8 MiB to its system temporary
 * directory while it is checked, so that directory needs the same room for the
 * file's size. A copy that fails or has the wrong size is deleted. The caller
 * deletes a copy it is given, which is marked `temporary`, and a copy that is
 * still there when PHP shuts down is deleted then.
 *
 * @param string $path File path or stream URL.
 * @return array{path: string, temporary: bool, reason: string, needed: int, free: int} The local path, or an empty path with a `reason` of
 *                                                                                      `temp_space`, with the bytes `needed` and `free` in the directory that is short, or `download`.
 */
function local_copy( string $path ) : array {
	$result = [
		'path'      => '',
		'temporary' => false,
		'reason'    => '',
		'needed'    => 0,
		'free'      => 0,
	];

	if ( is_local_path( $path ) ) {
		return [ 'path' => $path ] + $result;
	}

	$size = size( $path );

	if ( null === $size ) {
		return [ 'reason' => 'download' ] + $result;
	}

	$directory = temp_dir();
	$needed    = $size + HM_MEDIA_PII_CLEANER_TEMP_HEADROOM_BYTES;
	$checks    = [ $directory => $needed ];

	if ( $size > HM_MEDIA_PII_CLEANER_PDF_MEMORY_COPY_BYTES ) {
		$checks[ sys_get_temp_dir() ] = $needed;
	}

	foreach ( [ $directory, sys_get_temp_dir() ] as $checked ) {
		$free = isset( $checks[ $checked ] ) ? @disk_free_space( $checked ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unknown amount of free space is not a reason to refuse.

		if ( false !== $free && $free < $checks[ $checked ] ) {
			return [
				'reason' => 'temp_space',
				'needed' => $checks[ $checked ],
				'free'   => (int) $free,
			] + $result;
		}
	}

	$file = @tempnam( $directory, HM_MEDIA_PII_CLEANER_TEMP_PREFIX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file made in another directory is refused below.

	if ( false === $file ) {
		return [ 'reason' => 'download' ] + $result;
	}

	delete_at_shutdown( $file );

	try {
		if ( realpath( dirname( $file ) ) === realpath( $directory ) && download_to_file( $path, $file ) ) {
			clearstatcache( true, $file );

			if ( filesize( $file ) === $size ) {
				$result['path']      = $file;
				$result['temporary'] = true;

				return $result;
			}
		}
	} finally {
		if ( '' === $result['path'] ) {
			delete_temp_file( $file );
		}
	}

	return [ 'reason' => 'download' ] + $result;
}

/**
 * Access the per-request list of temporary files that are deleted when PHP shuts down if they are still there.
 *
 * @return true[] Reference to the list, keyed by file path.
 */
function &temp_files_to_delete() : array {
	static $files = [];

	return $files;
}

/**
 * Delete a file when PHP shuts down, if it is still there.
 *
 * @param string $file File path.
 */
function delete_at_shutdown( string $file ) : void {
	static $registered = false;

	if ( ! $registered ) {
		$registered = true;
		register_shutdown_function(
			static function () : void {
				foreach ( array_keys( temp_files_to_delete() ) as $remaining ) {
					if ( is_file( $remaining ) ) {
						wp_delete_file( $remaining );
					}
				}
			}
		);
	}

	$files          = &temp_files_to_delete();
	$files[ $file ] = true;
}

/**
 * Delete a temporary file and stop watching for it at shutdown.
 *
 * @param string $file File path.
 */
function delete_temp_file( string $file ) : void {
	wp_delete_file( $file );

	$files = &temp_files_to_delete();
	unset( $files[ $file ] );
}

/**
 * Delete a copy that `local_copy()` made. A local path that was returned as it is stays.
 *
 * @param array $copy Result of `local_copy()`.
 */
function release_local_copy( array $copy ) : void {
	if ( $copy['temporary'] ?? false ) {
		delete_temp_file( $copy['path'] );
	}
}

/**
 * Write a file's contents to a local file.
 *
 * An S3 Uploads object is downloaded through its S3 client straight to the
 * file. Any other file is streamed from its handler's `open_read()`.
 *
 * @param string $path File path or stream URL.
 * @param string $file Local file to write.
 * @return bool Whether the contents were written.
 */
function download_to_file( string $path, string $file ) : bool {
	$handler = handler_for( $path );

	if ( $handler instanceof S3_Uploads_Handler ) {
		return $handler->download_to( $path, $file );
	}

	$source = $handler->open_read( $path );

	if ( null === $source ) {
		return false;
	}

	$destination = @fopen( $file, 'wb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a file that can't be opened is reported as false.

	if ( false === $destination ) {
		fclose( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return false;
	}

	try {
		return false !== stream_copy_to_stream( $source, $destination );
	} finally {
		fclose( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $destination ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}
}

/**
 * Delete the plugin's own temporary files that were left behind.
 *
 * `get_temp_dir()` and PHP's system temporary directory are both searched.
 * Only regular files are deleted: not links or directories, and nothing whose
 * name doesn't start with `HM_MEDIA_PII_CLEANER_TEMP_PREFIX`. A file must belong to
 * the user this process runs as, and be older than `HM_MEDIA_PII_CLEANER_TEMP_MAX_AGE`.
 * Nothing is deleted when PHP can't tell which user that is.
 *
 * @return int Number of files deleted.
 */
function sweep_temp_files() : int {
	if ( ! function_exists( 'posix_geteuid' ) ) {
		return 0;
	}

	$user    = posix_geteuid();
	$oldest  = time() - HM_MEDIA_PII_CLEANER_TEMP_MAX_AGE;
	$deleted = 0;
	$seen    = [];

	foreach ( [ get_temp_dir(), sys_get_temp_dir() ] as $temp_dir ) {
		$directory = rtrim( $temp_dir, '/' );
		$real      = is_dir( $directory ) ? realpath( $directory ) : false;

		if ( false === $real || isset( $seen[ $real ] ) ) {
			continue;
		}

		$seen[ $real ] = true;
		$entries       = scandir( $directory );

		foreach ( false === $entries ? [] : $entries as $name ) {
			if ( ! str_starts_with( $name, HM_MEDIA_PII_CLEANER_TEMP_PREFIX ) ) {
				continue;
			}

			$file = $directory . '/' . $name;
			clearstatcache( true, $file );

			if ( is_link( $file ) || ! is_file( $file ) || fileowner( $file ) !== $user || filemtime( $file ) > $oldest ) {
				continue;
			}

			wp_delete_file( $file );
			clearstatcache( true, $file );

			if ( ! file_exists( $file ) ) {
				++$deleted;
			}
		}
	}

	return $deleted;
}

/**
 * Drop cached `stat()` results for a path.
 *
 * @param string $path File path or stream URL.
 */
function clear_stat_cache( string $path ) : void {
	handler_for( $path )->clear_stat_cache( $path );
}

/**
 * Forget what the storage handlers kept about files, such as an object's size.
 *
 * Call this when processing of an attachment starts, so a file another process
 * has changed since the last run is looked at again.
 */
function flush_cache() : void {
	s3_uploads_handler()->flush_cache();
}

/**
 * Check that an `s3://` object has the given size and SHA-256 hash, reading
 * it back through the S3 client.
 *
 * @param string $path          `s3://bucket/key` URL.
 * @param int    $length        Expected size in bytes.
 * @param string $expected_hash Expected SHA-256 hash.
 * @return bool
 */
function s3_object_matches( string $path, int $length, string $expected_hash ) : bool {
	return s3_uploads_handler()->matches( $path, $length, $expected_hash );
}

/**
 * Access the per-request list of paths that write() has replaced.
 *
 * @return string[] Reference to the list, so callers can append to or reset it.
 */
function &replaced_paths_store() : array {
	static $paths = [];

	return $paths;
}

/**
 * Record that a path has been replaced.
 *
 * @param string $path File path or stream URL.
 */
function record_replaced_path( string $path ) : void {
	$replaced   = &replaced_paths_store();
	$replaced[] = $path;
}

/**
 * Return the paths replaced since the last call, and clear the list.
 *
 * @return string[]
 */
function take_replaced_paths() : array {
	$paths = &replaced_paths_store();
	$taken = array_values( array_unique( $paths ) );
	$paths = [];

	return $taken;
}

/**
 * Replace a file only when the full replacement has been written and can be
 * read back unchanged.
 *
 * A path is recorded as replaced once the write has been made, even when the
 * check that follows it fails. A path whose handler can't trust its storage is
 * never written.
 *
 * @param string $path Destination file path.
 * @param string $data Complete replacement file contents.
 * @return bool Whether the replacement was committed and verified.
 */
function write( string $path, string $data ) : bool {
	return handler_for( $path )->write( $path, $data );
}

/**
 * Delete a file.
 *
 * @param string $path File path or stream URL.
 * @return bool True only when the file is confirmed gone. A path whose handler
 *              can't trust its storage is never deleted, so this is false.
 */
function delete( string $path ) : bool {
	return handler_for( $path )->delete( $path );
}

/**
 * Copy a file to a destination that is never public, and check the copy.
 *
 * Two paths whose handlers are of the same class are copied by the source's handler. Otherwise the
 * source's handler opens the file for reading and the destination's handler
 * writes it from that stream, so each side uses its own storage's access.
 * Nothing is copied from or to a path whose handler can't trust its storage.
 *
 * @param string $source      Source file path.
 * @param string $destination Destination file path.
 * @return bool Whether the destination was committed and verified.
 */
function copy_private( string $source, string $destination ) : bool {
	$from = handler_for( $source );
	$to   = handler_for( $destination );

	if ( '' !== $from->unsupported_reason( $source ) || '' !== $to->unsupported_reason( $destination ) ) {
		return false;
	}

	if ( get_class( $from ) === get_class( $to ) ) {
		return $from->copy_private( $source, $destination );
	}

	$size = $from->size( $source );

	if ( null === $size ) {
		return false;
	}

	$stream = $from->open_read( $source );

	if ( null === $stream ) {
		return false;
	}

	try {
		return $to->write_private_from( $destination, $stream, $size );
	} finally {
		if ( is_resource( $stream ) ) {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}
}

/**
 * Move a file to a destination that is never public.
 *
 * Two paths whose handlers are of the same class are moved by the source's handler. Any other move
 * copies the file, then deletes the source through its own handler once the
 * copy is verified. Nothing is moved from or to a path whose handler can't
 * trust its storage.
 *
 * @param string $source      Source file path.
 * @param string $destination Destination file path.
 * @return bool Whether the destination was committed and the source is confirmed gone.
 */
function move_private( string $source, string $destination ) : bool {
	$from = handler_for( $source );
	$to   = handler_for( $destination );

	if ( '' !== $from->unsupported_reason( $source ) || '' !== $to->unsupported_reason( $destination ) ) {
		return false;
	}

	if ( get_class( $from ) === get_class( $to ) ) {
		return $from->move_private( $source, $destination );
	}

	return copy_private( $source, $destination ) && $from->delete( $source );
}

/**
 * Get a file's SHA-256 hash, reading it in chunks.
 *
 * @param string $path File path or stream URL.
 * @return string|null The hash, or null when the file can't be read in full.
 */
function sha256( string $path ) : ?string {
	return handler_for( $path )->sha256( $path );
}

/**
 * Copy a file to its public location and check that the destination has the source's content.
 *
 * Two `s3://` objects are copied on the server with one `copyObject` request. A local file goes to an
 * object with one PUT request that carries its size and MD5 hash, and an object is downloaded to a
 * temporary file beside a local destination. A local copy is made through a temporary file as well,
 * and the destination only ever gets a complete file. Nothing is read into memory or through the
 * stream wrapper.
 *
 * The copy counts only when the destination's size and SHA-256 hash, read from storage and not from
 * a kept answer, are the source's. Otherwise a destination that was missing or empty before is
 * deleted, and one that had content is left as it is. The caller decides whether a destination that
 * has content may be overwritten.
 *
 * @param string      $source      Source file path.
 * @param string      $destination Destination file path.
 * @param array|null  $acl_params  ACL parameters for an `s3://` destination, such as `array( 'ACL' => 'public-read' )`.
 * @param string|null $source_hash SHA-256 hash of the source, when the caller has it.
 * @return bool Whether the destination was written and verified.
 */
function restore_copy( string $source, string $destination, ?array $acl_params = null, ?string $source_hash = null ) : bool {
	$from = handler_for( $source );
	$to   = handler_for( $destination );

	if ( '' !== $from->unsupported_reason( $source ) || '' !== $to->unsupported_reason( $destination ) ) {
		return false;
	}

	$source_size  = $from->size( $source );
	$source_hash ??= $from->sha256( $source );
	$state_before = $to->state( $destination );
	$size_before  = 'present' === $state_before ? $to->size( $destination ) : null;

	if ( null === $source_size || null === $source_hash || 'unknown' === $state_before ) {
		return false;
	}

	if ( $from instanceof S3_Uploads_Handler && get_class( $from ) === get_class( $to ) ) {
		$copied = $from->restore_object( $source, $destination, $acl_params );
	} elseif ( $from instanceof S3_Uploads_Handler ) {
		$copied = $from->restore_download( $source, $destination );
	} else {
		$copied = $to->restore_file( $source, $destination, $acl_params );
	}

	$to->clear_stat_cache( $destination );

	if ( $copied && $source_size === $to->size( $destination ) && $source_hash === $to->sha256( $destination ) ) {
		return true;
	}

	$state_after = $to->state( $destination );

	if ( 'present' === $state_after && ( 'missing' === $state_before || ( 0 === $size_before && 0 !== $to->size( $destination ) ) ) ) {
		$to->delete( $destination );
	}

	return false;
}
