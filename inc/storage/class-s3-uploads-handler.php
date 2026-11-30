<?php
/**
 * Storage handler for `s3://` paths served by S3 Uploads 3 or later.
 *
 * S3 Uploads' stream wrapper reports every error as "missing" when asked for a
 * file's stat, swallows failures when deleting, reports an object whose key has
 * no file extension as a directory, and first PUTs an empty object when writing
 * through it. This handler uses S3 Uploads' S3 client directly instead.
 *
 * S3 Uploads' local mode maps `s3://` to the local filesystem, so the base
 * handler keeps those paths. Without S3 Uploads 3, an `s3://` path belongs to a
 * wrapper this plugin can't trust, such as S3 Uploads 2 or the AWS SDK's own:
 * its state is unknown and every write, delete and copy fails.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Storage;

/**
 * Handles `s3://` paths through the S3 client S3 Uploads is configured with.
 */
class S3_Uploads_Handler extends Handler {

	/**
	 * Does this handler claim the path?
	 *
	 * That is every `s3://` URL, unless S3 Uploads' local mode is on.
	 *
	 * @param string $path File path or stream URL.
	 * @return bool
	 */
	public function supports( string $path ) : bool {
		return str_starts_with( $path, 's3://' )
			&& ! ( defined( 'S3_UPLOADS_USE_LOCAL' ) && S3_UPLOADS_USE_LOCAL );
	}

	/**
	 * Why this handler can't act on an `s3://` path it supports.
	 *
	 * @param string $path File path or stream URL.
	 * @return string The reason, or an empty string when S3 Uploads 3 is active.
	 */
	public function unsupported_reason( string $path ) : string {
		return $this->has_client() ? '' : 'an s3:// location this site can\'t write to (needs humanmade/s3-uploads 3.0 or later)';
	}

	/**
	 * Is S3 Uploads 3 or later active?
	 *
	 * @return bool
	 */
	private function has_client() : bool {
		return class_exists( '\S3_Uploads\Plugin' );
	}

	/**
	 * Work out whether an object is there to be read.
	 *
	 * A `headObject` request decides: a 404 means missing and any other failure
	 * means unknown.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 * @return string `present`, `missing` or `unknown`.
	 */
	public function state( string $path ) : string {
		if ( ! $this->has_client() ) {
			return 'unknown';
		}

		$location = self::parse_path( $path );

		if ( null === $location ) {
			return 'missing';
		}

		try {
			self::client()->headObject(
				[
					'Bucket' => $location[0],
					'Key'    => $location[1],
				]
			);
		} catch ( \Throwable $error ) {
			return self::is_missing_error( $error ) ? 'missing' : 'unknown';
		}

		return 'present';
	}

	/**
	 * Get an object's size in bytes with a `headObject` request.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 * @return int|null Size in bytes, or null when it can't be determined.
	 */
	public function size( string $path ) : ?int {
		$location = $this->has_client() ? self::parse_path( $path ) : null;

		if ( null === $location ) {
			return null;
		}

		try {
			$head = self::client()->headObject(
				[
					'Bucket' => $location[0],
					'Key'    => $location[1],
				]
			);
		} catch ( \Throwable $error ) {
			return null;
		}

		$length = $head['ContentLength'] ?? null;

		return is_numeric( $length ) && $length >= 0 ? (int) $length : null;
	}

	/**
	 * Is an object that exists a file? A bucket has no directories, so it is, and
	 * no request is needed.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 * @return bool
	 */
	public function is_attachment_file( string $path ) : bool {
		return true;
	}

	/**
	 * Write an object with one PUT request, keeping its grants and headers.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 * @param string $data Complete object contents.
	 * @return bool Whether the PUT succeeded.
	 */
	protected function put( string $path, string $data ) : bool {
		return $this->has_client() && $this->put_object( $path, $data );
	}

	/**
	 * Check that an object has the given size and SHA-256 hash, reading it back
	 * through the S3 client.
	 *
	 * @param string $path          `s3://bucket/key` URL.
	 * @param int    $length        Expected size in bytes.
	 * @param string $expected_hash Expected SHA-256 hash.
	 * @return bool
	 */
	public function matches( string $path, int $length, string $expected_hash ) : bool {
		$location = $this->has_client() ? self::parse_path( $path ) : null;

		if ( null === $location ) {
			return false;
		}

		$params = [
			'Bucket' => $location[0],
			'Key'    => $location[1],
		];

		try {
			$client = self::client();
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
	 * Delete an object through the S3 client.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 * @return bool True only when a `headObject` request afterwards says the object is gone.
	 */
	public function delete( string $path ) : bool {
		if ( ! $this->has_client() ) {
			return false;
		}

		$location = self::parse_path( $path );

		if ( null !== $location ) {
			try {
				self::client()->deleteObject(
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

		$this->clear_stat_cache( $path );

		return 'missing' === $this->state( $path );
	}

	/**
	 * Copy an object to a destination that is never public, and check the copy.
	 *
	 * A source that this handler handles is never read through the stream wrapper.
	 * Into an `s3://` destination it is copied with a server-side copy with the ACL
	 * `private`, and into any other destination it is streamed in chunks. A file
	 * from anywhere else gets a single PUT of its bytes with the ACL `private`,
	 * unless the `hm_media_pii_cleaner_s3_acl_params` filter says otherwise.
	 *
	 * @param string $source      Source file path.
	 * @param string $destination Destination file path.
	 * @return bool Whether the destination was committed and verified.
	 */
	public function copy_private( string $source, string $destination ) : bool {
		if ( ! $this->has_client() ) {
			return false;
		}

		if ( handler_for( $source ) === $this ) {
			return $this->supports( $destination ) ? $this->copy_object( $source, $destination ) : $this->download_object( $source, $destination );
		}

		if ( ! $this->supports( $destination ) ) {
			return parent::copy_private( $source, $destination );
		}

		if ( 'present' !== handler_for( $source )->state( $source ) ) {
			return false;
		}

		$data = file_get_contents( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_string( $data )
			&& $this->put_object( $destination, $data, 'private' )
			&& $this->matches( $destination, strlen( $data ), hash( 'sha256', $data ) );
	}

	/**
	 * Move a file to a destination that is never public.
	 *
	 * @param string $source      Source file path.
	 * @param string $destination Destination file path.
	 * @return bool Whether the destination was committed and the source is confirmed gone.
	 */
	public function move_private( string $source, string $destination ) : bool {
		return $this->has_client() && parent::move_private( $source, $destination );
	}

	/**
	 * A bucket has no directories to create, so the quarantine prefix needs no preparation.
	 *
	 * @param string $dir `s3://bucket/prefix` URL.
	 * @return bool
	 */
	public function prepare_directory( string $dir ) : bool {
		return $this->has_client();
	}

	/**
	 * Build a destination path in a key prefix. Files keep their basenames.
	 *
	 * @param string $dir  `s3://bucket/prefix` URL.
	 * @param string $path Path of the file that is going to be put there.
	 * @return string Destination path.
	 */
	public function unique_destination( string $dir, string $path ) : string {
		return trailingslashit( $dir ) . wp_basename( $path );
	}

	/**
	 * Deleting an object without a copy can't be undone, so it is never allowed.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 * @return bool
	 */
	public function can_delete_without_copy( string $path ) : bool {
		return false;
	}

	/**
	 * Drop cached `stat()` results for a path.
	 *
	 * S3 Uploads' stream wrapper keeps `url_stat` results in a cache stored in the
	 * default stream context, so a write or delete made through the S3 client
	 * leaves stale entries behind. This clears that cache entry as well as PHP's
	 * own stat cache.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 */
	public function clear_stat_cache( string $path ) : void {
		$options = stream_context_get_options( stream_context_get_default() );
		$cache   = $options['s3']['cache'] ?? null;

		if ( $cache instanceof \Aws\CacheInterface ) {
			$cache->remove( $path );
		}

		parent::clear_stat_cache( $path );
	}

	/**
	 * Split an `s3://bucket/key` URL into its bucket and key.
	 *
	 * @param string $path S3 URL.
	 * @return array{0: string, 1: string}|null Bucket and key, or null when the URL has no key.
	 */
	private static function parse_path( string $path ) : ?array {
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
	private static function client() : object {
		return \S3_Uploads\Plugin::get_instance()->s3();
	}

	/**
	 * Read the AWS error code from an exception thrown by the S3 client.
	 *
	 * @param \Throwable $error Exception thrown by the client.
	 * @return string Error code, or an empty string when the exception carries none.
	 */
	private static function error_code( \Throwable $error ) : string {
		return method_exists( $error, 'getAwsErrorCode' ) ? (string) $error->getAwsErrorCode() : '';
	}

	/**
	 * Read the HTTP status code from an exception thrown by the S3 client.
	 *
	 * @param \Throwable $error Exception thrown by the client.
	 * @return int Status code, or 0 when the exception carries none.
	 */
	private static function status_code( \Throwable $error ) : int {
		return method_exists( $error, 'getStatusCode' ) ? (int) $error->getStatusCode() : 0;
	}

	/**
	 * Is this the error S3 returns for an object that doesn't exist?
	 *
	 * @param \Throwable $error Exception thrown by the client.
	 * @return bool
	 */
	private static function is_missing_error( \Throwable $error ) : bool {
		return in_array( self::error_code( $error ), [ 'NoSuchKey', 'NotFound' ], true ) || 404 === self::status_code( $error );
	}

	/**
	 * Is this the error S3 returns when the bucket doesn't support ACLs?
	 *
	 * @param \Throwable $error Exception thrown by the client.
	 * @return bool
	 */
	private static function is_acl_unsupported_error( \Throwable $error ) : bool {
		return in_array( self::error_code( $error ), [ 'AccessControlListNotSupported', 'NotImplemented' ], true ) || 501 === self::status_code( $error );
	}

	/**
	 * Headers `put_object()` copies from an existing object when it replaces it.
	 *
	 * @return string[]
	 */
	private static function preserved_headers() : array {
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
	private static function acl_param_keys() : array {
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
	private static function read_acl_params( object $client, string $bucket, string $key ) : array {
		try {
			$result = $client->getObjectAcl(
				[
					'Bucket' => $bucket,
					'Key'    => $key,
				]
			);
		} catch ( \Throwable $error ) {
			if ( self::is_acl_unsupported_error( $error ) ) {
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
	 * Run the ACL parameters of an S3 write through the `hm_media_pii_cleaner_s3_acl_params`
	 * filter and keep the ones S3 accepts.
	 *
	 * @param array<string, string> $acl_params ACL-related parameters to start from.
	 * @param string                $path       `s3://bucket/key` URL being written.
	 * @return array<string, string> The `ACL` and `Grant*` parameters that are non-empty strings.
	 */
	private static function filter_acl_params( array $acl_params, string $path ) : array {
		/**
		 * Filters the ACL parameters sent when this plugin writes an S3 Uploads object, as a PUT or a server-side copy.
		 *
		 * The default is the existing object's grants, as `GrantFullControl`, `GrantRead`,
		 * `GrantReadACP` and `GrantWriteACP` values, and `array( 'ACL' => 'private' )` for
		 * quarantined copies. A bucket that doesn't support ACLs answers with no grants, so
		 * the default is the owner's grant and the PUT is retried without it when the bucket
		 * rejects it. The returned array replaces these parameters. Keys other than `ACL`
		 * and the `Grant*` keys are ignored, and an empty array sends no ACL. S3 rejects a
		 * request that has both, so the `Grant*` keys are dropped when `ACL` is set.
		 *
		 * @param array  $acl_params ACL-related `putObject` and `copyObject` parameters.
		 * @param string $path       `s3://bucket/key` URL being written.
		 */
		$filtered_acl = apply_filters( 'hm_media_pii_cleaner_s3_acl_params', $acl_params, $path );

		if ( is_array( $filtered_acl ) ) {
			$acl_params = $filtered_acl;
		}

		return array_filter(
			array_intersect_key( $acl_params, array_flip( self::acl_param_keys() ) ),
			static fn( $value ) : bool => is_string( $value ) && '' !== $value
		);
	}

	/**
	 * Replace or create an object with one PUT request.
	 *
	 * A fixed ACL is for a quarantined copy, so the ACL parameters of the request
	 * are the ones from the `hm_media_pii_cleaner_s3_acl_params` filter, whatever
	 * the `s3_uploads_putObject_params` filter adds or changes.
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
	private function put_object( string $path, string $data, ?string $fixed_acl = null ) : bool {
		$location = self::parse_path( $path );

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
			$client     = self::client();
			$acl_params = null === $fixed_acl ? [] : [ 'ACL' => $fixed_acl ];

			if ( null === $fixed_acl ) {
				$existing = $client->headObject(
					[
						'Bucket' => $bucket,
						'Key'    => $key,
					]
				);

				foreach ( self::preserved_headers() as $header ) {
					$value = $existing[ $header ] ?? null;

					if ( null !== $value && '' !== $value && [] !== $value ) {
						$params[ $header ] = $value;
					}
				}

				$acl_params = self::read_acl_params( $client, $bucket, $key );
			}

			$acl_params = self::filter_acl_params( $acl_params, $path );
			$params     = array_merge( $params, $acl_params );

			$filtered = apply_filters( 's3_uploads_putObject_params', $params ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.NotLowercase -- the hook is S3 Uploads', so its name can't change.

			$put_params = is_array( $filtered ) ? $filtered : $params;

			if ( null !== $fixed_acl ) {
				$put_params = array_merge( array_diff_key( $put_params, array_flip( self::acl_param_keys() ) ), $acl_params );
			}

			if ( isset( $put_params['ACL'] ) && '' !== $put_params['ACL'] ) {
				$put_params = array_diff_key( $put_params, array_flip( array_diff( self::acl_param_keys(), [ 'ACL' ] ) ) );
			}

			try {
				$client->putObject( $put_params );
			} catch ( \Throwable $error ) {
				$without_acl = array_diff_key( $put_params, array_flip( self::acl_param_keys() ) );

				if ( $without_acl === $put_params || 'AccessControlListNotSupported' !== self::error_code( $error ) ) {
					return false;
				}

				$client->putObject( $without_acl );
			}

			$this->clear_stat_cache( $path );
		} catch ( \Throwable $error ) {
			return false;
		}

		return true;
	}

	/**
	 * Copy an object to another bucket with one server-side `copyObject` request.
	 *
	 * The object keeps its headers and metadata, and gets the ACL `private`, unless
	 * the `hm_media_pii_cleaner_s3_acl_params` filter says otherwise. If the bucket
	 * rejects the ACL parameter because it has ACLs disabled, the copy is sent once
	 * more without it. The copy counts only when the destination's `ContentLength`
	 * is the source's, taken before the copy.
	 *
	 * @param string $source      Source `s3://bucket/key` URL.
	 * @param string $destination Destination `s3://bucket/key` URL.
	 * @return bool Whether the destination was copied and verified.
	 */
	private function copy_object( string $source, string $destination ) : bool {
		$from = self::parse_path( $source );
		$to   = self::parse_path( $destination );

		if ( null === $from || null === $to ) {
			return false;
		}

		try {
			$client = self::client();
			$head   = $client->headObject(
				[
					'Bucket' => $from[0],
					'Key'    => $from[1],
				]
			);
			$length = (int) ( $head['ContentLength'] ?? -1 );

			if ( $length < 0 ) {
				return false;
			}

			$params = array_merge(
				[
					'Bucket'            => $to[0],
					'Key'               => $to[1],
					'CopySource'        => '/' . $from[0] . '/' . \Aws\S3\S3Client::encodeKey( $from[1] ),
					'MetadataDirective' => 'COPY',
				],
				self::filter_acl_params( [ 'ACL' => 'private' ], $destination )
			);

			if ( isset( $params['ACL'] ) ) {
				$params = array_diff_key( $params, array_flip( array_diff( self::acl_param_keys(), [ 'ACL' ] ) ) );
			}

			try {
				$client->copyObject( $params );
			} catch ( \Throwable $error ) {
				$without_acl = array_diff_key( $params, array_flip( self::acl_param_keys() ) );

				if ( $without_acl === $params || 'AccessControlListNotSupported' !== self::error_code( $error ) ) {
					return false;
				}

				$client->copyObject( $without_acl );
			}

			$this->clear_stat_cache( $destination );

			$copied = $client->headObject(
				[
					'Bucket' => $to[0],
					'Key'    => $to[1],
				]
			);
		} catch ( \Throwable $error ) {
			return false;
		}

		return $length === (int) ( $copied['ContentLength'] ?? -1 );
	}

	/**
	 * Download an object into a destination handled by another handler without holding it in memory.
	 *
	 * The body is streamed in chunks. A local destination is filled through a
	 * sibling temporary file and renamed into place, and any other stream
	 * destination is written to directly. The download counts only when the bytes
	 * written are the response's `ContentLength` and the destination reads back with
	 * the same size and SHA-256 hash as the bytes streamed.
	 *
	 * @param string $source      Source `s3://bucket/key` URL.
	 * @param string $destination Destination file path.
	 * @return bool Whether the destination was committed and verified.
	 */
	private function download_object( string $source, string $destination ) : bool {
		$location = self::parse_path( $source );

		if ( null === $location ) {
			return false;
		}

		$is_local  = is_local_path( $destination );
		$directory = dirname( $destination );

		if ( $is_local && ( ! is_dir( $directory ) || ! is_writable( $directory ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WP_Filesystem cannot express the streamed download-then-rename this function is built on.
			return false;
		}

		$target  = $is_local ? $directory . '/.hm-media-pii-cleaner-' . wp_generate_uuid4() . '.tmp' : $destination;
		$handle  = false;
		$written = 0;
		$hash    = hash_init( 'sha256' );
		$length  = null;

		try {
			$result = self::client()->getObject(
				[
					'Bucket' => $location[0],
					'Key'    => $location[1],
				]
			);
			$body   = $result['Body'] ?? null;
			$length = $result['ContentLength'] ?? null;

			if ( ! $body instanceof \Psr\Http\Message\StreamInterface || null === $length ) {
				return false;
			}

			$handle = fopen( $target, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			while ( false !== $handle && ! $body->eof() ) {
				$chunk = $body->read( 1024 * 1024 );

				if ( '' === $chunk || strlen( $chunk ) !== fwrite( $handle, $chunk ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					break;
				}

				hash_update( $hash, $chunk );
				$written += strlen( $chunk );
			}
		} catch ( \Throwable $error ) {
			$length = null;
		}

		if ( false !== $handle ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		if ( false === $handle || null === $length || (int) $length !== $written ) {
			if ( false !== $handle && is_file( $target ) ) {
				wp_delete_file( $target );
			}

			return false;
		}

		if ( $is_local && ! rename( $target, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			wp_delete_file( $target );

			return false;
		}

		clearstatcache( true, $destination );
		$stored_hash = hash_file( 'sha256', $destination );

		return filesize( $destination ) === $written && is_string( $stored_hash ) && hash_equals( hash_final( $hash ), $stored_hash );
	}
}
