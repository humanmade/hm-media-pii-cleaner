<?php
/**
 * Storage for attachment files: existence checks, writes, deletes and private
 * copies, for plain filesystem paths and for object storage.
 *
 * Two backends are chosen per path:
 *
 * - Client-backed: an `s3://` path while S3 Uploads is active and not in local
 *   mode. S3 Uploads' stream wrapper reports every error as "missing" when
 *   asked for a file's stat and swallows failures when deleting, and writing
 *   through it first PUTs an empty object. These paths use S3 Uploads' S3
 *   client directly.
 * - Stat-backed: every other path, such as a local path, `file://`, S3 Uploads'
 *   local mode or any other stream wrapper. `file_exists()` and `unlink()` are
 *   trusted.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Storage;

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
 * Is this path an `s3://` URL that is handled through S3 Uploads' S3 client?
 *
 * S3 Uploads' local mode maps `s3://` to the local filesystem, so it doesn't count.
 *
 * @param string $path File path or stream URL.
 * @return bool
 */
function is_client_backed( string $path ) : bool {
	return str_starts_with( $path, 's3://' )
		&& class_exists( '\S3_Uploads\Plugin' )
		&& ! ( defined( 'S3_UPLOADS_USE_LOCAL' ) && S3_UPLOADS_USE_LOCAL );
}

/**
 * Split an `s3://bucket/key` URL into its bucket and key.
 *
 * @param string $path S3 URL.
 * @return array{0: string, 1: string}|null Bucket and key, or null when the URL has no key.
 */
function parse_s3_path( string $path ) : ?array {
	$parts = explode( '/', substr( $path, 5 ), 2 );

	if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
		return null;
	}

	return [ $parts[0], $parts[1] ];
}

/**
 * Get the S3 client S3 Uploads is configured with.
 *
 * @return object
 */
function s3_client() : object {
	return \S3_Uploads\Plugin::get_instance()->s3();
}

/**
 * Read the AWS error code from an exception thrown by the S3 client.
 *
 * @param \Throwable $error Exception thrown by the client.
 * @return string Error code, or an empty string when the exception carries none.
 */
function s3_error_code( \Throwable $error ) : string {
	return method_exists( $error, 'getAwsErrorCode' ) ? (string) $error->getAwsErrorCode() : '';
}

/**
 * Read the HTTP status code from an exception thrown by the S3 client.
 *
 * @param \Throwable $error Exception thrown by the client.
 * @return int Status code, or 0 when the exception carries none.
 */
function s3_status_code( \Throwable $error ) : int {
	return method_exists( $error, 'getStatusCode' ) ? (int) $error->getStatusCode() : 0;
}

/**
 * Is this the error S3 returns for an object that doesn't exist?
 *
 * @param \Throwable $error Exception thrown by the client.
 * @return bool
 */
function is_s3_missing_error( \Throwable $error ) : bool {
	return in_array( s3_error_code( $error ), [ 'NoSuchKey', 'NotFound' ], true ) || 404 === s3_status_code( $error );
}

/**
 * Is this the error S3 returns when the bucket doesn't support ACLs?
 *
 * @param \Throwable $error Exception thrown by the client.
 * @return bool
 */
function is_s3_acl_unsupported_error( \Throwable $error ) : bool {
	return in_array( s3_error_code( $error ), [ 'AccessControlListNotSupported', 'NotImplemented' ], true ) || 501 === s3_status_code( $error );
}

/**
 * Work out whether a file is there to be read.
 *
 * A client-backed path asks the object store with a `headObject` request: a
 * 404 means missing and any other failure means unknown. Any other path trusts
 * `file_exists()`: a file that exists is present, whether or not it can be
 * read, and one that doesn't is missing. Only a client-backed path is ever unknown.
 *
 * @param string $path File path or stream URL.
 * @return string `present`, `missing` or `unknown`.
 */
function state( string $path ) : string {
	if ( is_client_backed( $path ) ) {
		$location = parse_s3_path( $path );

		if ( null === $location ) {
			return 'missing';
		}

		try {
			s3_client()->headObject(
				[
					'Bucket' => $location[0],
					'Key'    => $location[1],
				]
			);
		} catch ( \Throwable $error ) {
			return is_s3_missing_error( $error ) ? 'missing' : 'unknown';
		}

		return 'present';
	}

	return file_exists( $path ) ? 'present' : 'missing';
}

/**
 * Headers `put_s3_object()` copies from an existing object when it replaces it.
 *
 * @return string[]
 */
function s3_preserved_headers() : array {
	return [
		'ContentType',
		'CacheControl',
		'ContentDisposition',
		'ContentEncoding',
		'ContentLanguage',
		'Expires',
		'Metadata',
		'StorageClass',
		'ServerSideEncryption',
		'SSEKMSKeyId',
		'WebsiteRedirectLocation',
	];
}

/**
 * The `putObject` parameters that set an object's ACL.
 *
 * @return string[]
 */
function s3_acl_param_keys() : array {
	return [ 'ACL', 'GrantFullControl', 'GrantRead', 'GrantReadACP', 'GrantWriteACP' ];
}

/**
 * Build `putObject` grant parameters that give an object the grants it has now.
 *
 * Each grantee is written as `id="<canonical user ID>"`, `uri="<group URI>"` or
 * `emailAddress="<email>"`, and the grantees of one permission are joined with
 * commas. A `WRITE` grant is ignored, as it isn't valid on an object.
 *
 * @param object $client S3 client.
 * @param string $bucket Bucket name.
 * @param string $key    Object key.
 * @return array<string, string> Grant parameters, empty when the object has no grants or the bucket answers that ACLs aren't supported.
 * @throws \Throwable When the ACL can't be read for any other reason.
 */
function read_s3_acl_params( object $client, string $bucket, string $key ) : array {
	try {
		$result = $client->getObjectAcl(
			[
				'Bucket' => $bucket,
				'Key'    => $key,
			]
		);
	} catch ( \Throwable $error ) {
		if ( is_s3_acl_unsupported_error( $error ) ) {
			return [];
		}

		throw $error;
	}

	$parameters = [
		'FULL_CONTROL' => 'GrantFullControl',
		'READ'         => 'GrantRead',
		'READ_ACP'     => 'GrantReadACP',
		'WRITE_ACP'    => 'GrantWriteACP',
	];
	$grantees   = [];

	foreach ( $result['Grants'] ?? [] as $grant ) {
		$parameter = $parameters[ $grant['Permission'] ?? '' ] ?? null;
		$grantee   = $grant['Grantee'] ?? [];

		if ( null === $parameter ) {
			continue;
		}

		[ $label, $identifier ] = match ( $grantee['Type'] ?? '' ) {
			'CanonicalUser'         => [ 'id', $grantee['ID'] ?? '' ],
			'Group'                 => [ 'uri', $grantee['URI'] ?? '' ],
			'AmazonCustomerByEmail' => [ 'emailAddress', $grantee['EmailAddress'] ?? '' ],
			default                 => [ '', '' ],
		};

		if ( '' === $label || ! is_string( $identifier ) || '' === $identifier ) {
			continue;
		}

		$grantees[ $parameter ][] = sprintf( '%s="%s"', $label, $identifier );
	}

	return array_map( static fn( array $entries ) : string => implode( ', ', $entries ), $grantees );
}

/**
 * Drop cached `stat()` results for a path.
 *
 * S3 Uploads' stream wrapper keeps `url_stat` results in a cache stored in the
 * default stream context, so a write or delete made through the S3 client
 * leaves stale entries behind. This clears that cache entry for an `s3://` path
 * as well as PHP's own stat cache.
 *
 * @param string $path File path or stream URL.
 */
function clear_stat_cache( string $path ) : void {
	if ( str_starts_with( $path, 's3://' ) ) {
		$options = stream_context_get_options( stream_context_get_default() );
		$cache   = $options['s3']['cache'] ?? null;

		if ( $cache instanceof \Aws\CacheInterface ) {
			$cache->remove( $path );
		}
	}

	clearstatcache( true, $path );
}

/**
 * Replace or create an object with one PUT request.
 *
 * Unless an ACL is given, the object's current headers and grants are read
 * first and sent again with the new body: content type, cache control, content
 * disposition, content encoding, content language, expiry, user metadata,
 * storage class, server-side encryption, KMS key and website redirect, plus
 * every grant. If the bucket rejects the ACL parameters because it has ACLs
 * disabled, the PUT is sent once more without them.
 *
 * @param string      $path      `s3://bucket/key` URL.
 * @param string      $data      Complete object contents.
 * @param string|null $fixed_acl Canned ACL for an object that doesn't exist yet. When null, the existing object's grants are kept.
 * @return bool Whether the PUT succeeded.
 */
function put_s3_object( string $path, string $data, ?string $fixed_acl = null ) : bool {
	$location = parse_s3_path( $path );

	if ( null === $location ) {
		return false;
	}

	[ $bucket, $key ] = $location;
	$params           = [
		'Bucket' => $bucket,
		'Key'    => $key,
		'Body'   => $data,
	];

	try {
		$client     = s3_client();
		$acl_params = null === $fixed_acl ? [] : [ 'ACL' => $fixed_acl ];

		if ( null === $fixed_acl ) {
			$existing = $client->headObject(
				[
					'Bucket' => $bucket,
					'Key'    => $key,
				]
			);

			foreach ( s3_preserved_headers() as $header ) {
				$value = $existing[ $header ] ?? null;

				if ( null !== $value && '' !== $value && [] !== $value ) {
					$params[ $header ] = $value;
				}
			}

			$acl_params = read_s3_acl_params( $client, $bucket, $key );
		}

		/**
		 * Filters the ACL parameters sent when this plugin writes an S3 Uploads object.
		 *
		 * The default is the existing object's grants, as `GrantFullControl`, `GrantRead`,
		 * `GrantReadACP` and `GrantWriteACP` values, and `array( 'ACL' => 'private' )` for
		 * quarantined copies. A bucket that doesn't support ACLs answers with no grants, so
		 * the default is the owner's grant and the PUT is retried without it when the bucket
		 * rejects it. The returned array replaces these parameters. Keys other than `ACL`
		 * and the `Grant*` keys are ignored, and an empty array sends no ACL. S3 rejects a
		 * request that has both, so the `Grant*` keys are dropped when `ACL` is set.
		 *
		 * @param array  $acl_params ACL-related `putObject` parameters.
		 * @param string $path       `s3://bucket/key` URL being written.
		 */
		$filtered_acl = apply_filters( 'hm_media_pii_cleaner_s3_acl_params', $acl_params, $path );

		if ( is_array( $filtered_acl ) ) {
			$acl_params = $filtered_acl;
		}

		foreach ( array_intersect_key( $acl_params, array_flip( s3_acl_param_keys() ) ) as $name => $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$params[ $name ] = $value;
			}
		}

		$filtered = apply_filters( 's3_uploads_putObject_params', $params ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.NotLowercase -- the hook is S3 Uploads', so its name can't change.

		$put_params = is_array( $filtered ) ? $filtered : $params;

		if ( isset( $put_params['ACL'] ) && '' !== $put_params['ACL'] ) {
			$put_params = array_diff_key( $put_params, array_flip( array_diff( s3_acl_param_keys(), [ 'ACL' ] ) ) );
		}

		try {
			$client->putObject( $put_params );
		} catch ( \Throwable $error ) {
			$without_acl = array_diff_key( $put_params, array_flip( s3_acl_param_keys() ) );

			if ( $without_acl === $put_params || 'AccessControlListNotSupported' !== s3_error_code( $error ) ) {
				return false;
			}

			$client->putObject( $without_acl );
		}

		clear_stat_cache( $path );
	} catch ( \Throwable $error ) {
		return false;
	}

	return true;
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
	$location = parse_s3_path( $path );

	if ( null === $location ) {
		return false;
	}

	$params = [
		'Bucket' => $location[0],
		'Key'    => $location[1],
	];

	try {
		$client = s3_client();
		$head   = $client->headObject( $params );

		if ( $length !== (int) ( $head['ContentLength'] ?? -1 ) ) {
			return false;
		}

		$body    = $client->getObject( $params )['Body'] ?? null;
		$context = hash_init( 'sha256' );

		if ( is_object( $body ) && method_exists( $body, 'read' ) && method_exists( $body, 'eof' ) ) {
			while ( ! $body->eof() ) {
				hash_update( $context, (string) $body->read( 1024 * 1024 ) );
			}
		} else {
			hash_update( $context, (string) $body );
		}
	} catch ( \Throwable $error ) {
		return false;
	}

	return hash_equals( $expected_hash, hash_final( $context ) );
}

/**
 * Read a file's complete contents.
 *
 * A client-backed path is read through the S3 client and checked against the
 * response's `ContentLength`, so a truncated read is an error. Any other path is read with
 * `file_get_contents()`.
 *
 * @param string $path File path or stream URL.
 * @return string|null Contents, or null when the file can't be read in full, or the response has no `ContentLength` to check it against.
 */
function read_contents( string $path ) : ?string {
	if ( ! is_client_backed( $path ) ) {
		$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_string( $data ) ? $data : null;
	}

	$location = parse_s3_path( $path );

	if ( null === $location ) {
		return null;
	}

	try {
		$result = s3_client()->getObject(
			[
				'Bucket' => $location[0],
				'Key'    => $location[1],
			]
		);
		$data   = (string) ( $result['Body'] ?? '' );
	} catch ( \Throwable $error ) {
		return null;
	}

	if ( (int) ( $result['ContentLength'] ?? -1 ) !== strlen( $data ) ) {
		return null;
	}

	return $data;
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
 * On a local path the data goes to a temporary file beside the destination
 * first, so the final rename is atomic. A client-backed path is replaced with
 * a single PUT that keeps the object's grants and headers, and is verified by
 * reading the object back through the S3 client. Any other stream path is
 * written straight to the destination with `file_put_contents()`, so how atomic
 * that is depends on the stream wrapper.
 *
 * A path is recorded as replaced once the write has been made, even when the
 * check that follows it fails.
 *
 * @param string $path Destination file path.
 * @param string $data Complete replacement file contents.
 * @return bool Whether the replacement was committed and verified.
 */
function write( string $path, string $data ) : bool {
	$length        = strlen( $data );
	$expected_hash = hash( 'sha256', $data );

	if ( is_client_backed( $path ) ) {
		if ( ! put_s3_object( $path, $data ) ) {
			return false;
		}

		$replaced   = &replaced_paths_store();
		$replaced[] = $path;

		return s3_object_matches( $path, $length, $expected_hash );
	}

	return write_to_stat_backed_path( $path, $data, true );
}

/**
 * Write complete contents to a stat-backed path and read them back to check them.
 *
 * A local path is written to a temporary file beside it and renamed into place.
 * Any other stream path is written straight to the destination.
 *
 * @param string $path   Destination file path.
 * @param string $data   Complete file contents.
 * @param bool   $record Whether to record the path as replaced once the write has been made, even when the check that follows it fails.
 * @return bool Whether the contents were committed and verified.
 */
function write_to_stat_backed_path( string $path, string $data, bool $record = false ) : bool {
	$length        = strlen( $data );
	$expected_hash = hash( 'sha256', $data );

	if ( is_local_path( $path ) ) {
		$directory = dirname( $path );

		if ( ! is_dir( $directory ) || ! is_writable( $directory ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WP_Filesystem cannot express the atomic write-then-rename this function is built on.
			return false;
		}

		$tmp_path = $directory . '/.hm-media-pii-cleaner-' . wp_generate_uuid4() . '.tmp';
		$written  = file_put_contents( $tmp_path, $data, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		if ( $length !== $written ) {
			if ( is_file( $tmp_path ) ) {
				wp_delete_file( $tmp_path );
			}
			return false;
		}

		if ( ! rename( $tmp_path, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			wp_delete_file( $tmp_path );
			return false;
		}
	} elseif ( file_put_contents( $path, $data ) !== $length ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false;
	}

	if ( $record ) {
		$replaced   = &replaced_paths_store();
		$replaced[] = $path;
	}

	clearstatcache( true, $path );
	$written_size = filesize( $path );
	$written_hash = hash_file( 'sha256', $path );

	return $length === $written_size && is_string( $written_hash ) && hash_equals( $expected_hash, $written_hash );
}

/**
 * Delete a file.
 *
 * @param string $path File path or stream URL.
 * @return bool True only when the file is confirmed gone: a client-backed path
 *              is deleted through the S3 client and then looked up, and any
 *              other path must no longer exist after `wp_delete_file()`.
 */
function delete( string $path ) : bool {
	if ( is_client_backed( $path ) ) {
		$location = parse_s3_path( $path );

		if ( null !== $location ) {
			try {
				s3_client()->deleteObject(
					[
						'Bucket' => $location[0],
						'Key'    => $location[1],
					]
				);
			} catch ( \Throwable $error ) {
				// The lookup below decides whether the object is gone.
				unset( $error );
			}
		}

		clear_stat_cache( $path );

		return 'missing' === state( $path );
	}

	wp_delete_file( $path );
	clearstatcache( true, $path );

	return ! file_exists( $path );
}

/**
 * Copy a file to a destination that is never public, and check the copy.
 *
 * A client-backed source is read through the S3 client, never the stream
 * wrapper, and the body must be as long as the response's `ContentLength`. That
 * read is written to the destination and checked against the bytes read. A
 * client-backed destination gets a single PUT with the ACL `private`, unless the
 * `hm_media_pii_cleaner_s3_acl_params` filter says otherwise.
 *
 * With any other source, a local destination is filled through a sibling
 * temporary path and renamed into place, without loading the file into memory,
 * and any other stream destination is copied to directly.
 *
 * @param string $source      Source file path.
 * @param string $destination Destination file path.
 * @return bool Whether the destination was committed and verified.
 */
function copy_private( string $source, string $destination ) : bool {
	if ( 'present' !== state( $source ) ) {
		return false;
	}

	if ( is_client_backed( $source ) || is_client_backed( $destination ) ) {
		$data = read_contents( $source );

		if ( null === $data ) {
			return false;
		}

		if ( is_client_backed( $destination ) ) {
			return put_s3_object( $destination, $data, 'private' )
				&& s3_object_matches( $destination, strlen( $data ), hash( 'sha256', $data ) );
		}

		return write_to_stat_backed_path( $destination, $data );
	}

	if ( ! is_local_path( $destination ) ) {
		if ( ! copy( $source, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			return false;
		}

		return files_match( $source, $destination );
	}

	$directory = dirname( $destination );
	if ( ! is_dir( $directory ) || ! is_writable( $directory ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WP_Filesystem cannot express the streamed copy-then-rename this function is built on.
		return false;
	}

	$tmp_path = $directory . '/.hm-media-pii-cleaner-' . wp_generate_uuid4() . '.tmp';
	if ( ! copy( $source, $tmp_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
		if ( is_file( $tmp_path ) ) {
			wp_delete_file( $tmp_path );
		}
		return false;
	}

	if ( ! files_match( $source, $tmp_path ) || ! rename( $tmp_path, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( is_file( $tmp_path ) ) {
			wp_delete_file( $tmp_path );
		}
		return false;
	}

	return files_match( $source, $destination );
}

/**
 * Move a file to a destination that is never public.
 *
 * Two local paths are moved with a rename, which needs no read access to the
 * file. Any other move, or a rename that fails, such as one across
 * filesystems, copies the file with `copy_private()` and deletes the source
 * once the copy is verified.
 *
 * @param string $source      Source file path.
 * @param string $destination Destination file path.
 * @return bool Whether the destination was committed and the source is confirmed gone.
 */
function move_private( string $source, string $destination ) : bool {
	if ( is_local_path( $source ) && is_local_path( $destination ) && rename( $source, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		clearstatcache( true, $source );
		clearstatcache( true, $destination );

		return true;
	}

	return copy_private( $source, $destination ) && delete( $source );
}

/**
 * Do two files have the same size and SHA-256 hash?
 *
 * @param string $first  First file path.
 * @param string $second Second file path.
 * @return bool
 */
function files_match( string $first, string $second ) : bool {
	clearstatcache( true, $first );
	clearstatcache( true, $second );
	$first_size  = filesize( $first );
	$second_size = filesize( $second );
	$first_hash  = hash_file( 'sha256', $first );
	$second_hash = hash_file( 'sha256', $second );

	return false !== $first_size
		&& $first_size === $second_size
		&& is_string( $first_hash )
		&& is_string( $second_hash )
		&& hash_equals( $first_hash, $second_hash );
}
