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
	 * Answers of `headObject` requests made during this request, by path: `present` with the result, or `missing` with null.
	 *
	 * @var array<string, array{0: string, 1: object|null}>
	 */
	private array $heads = [];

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
		return $this->has_client() ? '' : HM_MEDIA_PII_CLEANER_UNSUPPORTED_S3_DETAIL;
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
	 * means unknown. The answer is kept until the object is written, deleted or
	 * copied over, or until `flush_cache()`, so a state and a size cost one request.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 * @return string `present`, `missing` or `unknown`.
	 */
	public function state( string $path ) : string {
		if ( ! $this->has_client() ) {
			return 'unknown';
		}

		return $this->head( $path )[0];
	}

	/**
	 * Get an object's size in bytes from its `headObject` result.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 * @return int|null Size in bytes, or null when it can't be determined.
	 */
	public function size( string $path ) : ?int {
		if ( ! $this->has_client() ) {
			return null;
		}

		[ $state, $head ] = $this->head( $path );
		$length            = 'present' === $state ? ( $head['ContentLength'] ?? null ) : null;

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
	 * through the S3 client, with the body streamed from the connection when PHP's
	 * stream handler is available. The size comes from a new `headObject` request,
	 * not from the answers kept.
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

		try {
			[ $state, $head ] = $this->head( $path, true );

			if ( 'present' !== $state || $length !== (int) ( $head['ContentLength'] ?? -1 ) ) {
				return false;
			}

			$hash = self::hash_object( $location[0], $location[1] );
		} catch ( \Throwable $error ) {
			return false;
		}

		return hash_equals( $expected_hash, $hash );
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
	 * Both paths are `s3://` objects, so the copy is one server-side `copyObject`
	 * request with the ACL `private`, unless the `hm_media_pii_cleaner_s3_acl_params`
	 * filter says otherwise.
	 *
	 * @param string $source      Source `s3://bucket/key` URL.
	 * @param string $destination Destination `s3://bucket/key` URL.
	 * @return bool Whether the destination was committed and verified.
	 */
	public function copy_private( string $source, string $destination ) : bool {
		return $this->has_client() && $this->copy_object( $source, $destination );
	}

	/**
	 * Open an object for reading through the S3 client.
	 *
	 * The body is never read through the stream wrapper, and is read from the
	 * connection as it arrives when PHP's stream handler is available.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 * @return resource|null A readable stream, or null when the object can't be fetched.
	 */
	public function open_read( string $path ) {
		$location = $this->has_client() ? self::parse_path( $path ) : null;

		if ( null === $location ) {
			return null;
		}

		try {
			$body = self::client()->getObject(
				[
					'Bucket' => $location[0],
					'Key'    => $location[1],
					'@http'  => [ 'stream' => true ],
				]
			)['Body'] ?? null;

			return $body instanceof \Psr\Http\Message\StreamInterface ? \GuzzleHttp\Psr7\StreamWrapper::getResource( $body ) : null;
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/**
	 * Download an object to a local file through the S3 client.
	 *
	 * The SDK writes the body straight to the file, so nothing is held in memory or in a temporary stream.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 * @param string $file Local file to write, which is replaced.
	 * @return bool Whether the request succeeded.
	 */
	public function download_to( string $path, string $file ) : bool {
		$location = $this->has_client() ? self::parse_path( $path ) : null;

		if ( null === $location ) {
			return false;
		}

		try {
			$body = self::client()->getObject(
				[
					'Bucket' => $location[0],
					'Key'    => $location[1],
					'SaveAs' => $file,
				]
			)['Body'] ?? null;

			if ( $body instanceof \Psr\Http\Message\StreamInterface ) {
				$body->close();
			}

			return true;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Write a stream to an object with one PUT request that is never public.
	 *
	 * Exactly `$expected_size` bytes are read from the stream while their SHA-256
	 * and MD5 hashes are taken, and they are kept in a temporary stream. The write
	 * fails when the stream has fewer or more bytes. The PUT carries the MD5, so S3
	 * rejects a body that isn't those bytes. The ACL is `private`, unless the
	 * `hm_media_pii_cleaner_s3_acl_params` filter says otherwise. The write counts
	 * only when the stored object, read back through the S3 client, has the size
	 * and hash of the bytes read, and any other object is deleted.
	 *
	 * @param string   $destination   Destination `s3://bucket/key` URL.
	 * @param resource $stream        Readable stream positioned at the start of the contents.
	 * @param int      $expected_size Size in bytes of the contents.
	 * @return bool Whether the object was written and verified.
	 */
	public function write_private_from( string $destination, $stream, int $expected_size ) : bool {
		if ( ! $this->has_client() || ! is_resource( $stream ) || $expected_size < 0 ) {
			return false;
		}

		$spool = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $spool ) {
			return false;
		}

		try {
			$hash      = hash_init( 'sha256' );
			$md5       = hash_init( 'md5' );
			$remaining = $expected_size;

			while ( $remaining > 0 ) {
				$chunk = fread( $stream, min( 1024 * 1024, $remaining ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

				if ( false === $chunk || '' === $chunk || strlen( $chunk ) !== fwrite( $spool, $chunk ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					return false;
				}

				hash_update( $hash, $chunk );
				hash_update( $md5, $chunk );
				$remaining -= strlen( $chunk );
			}

			$extra = fread( $stream, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

			if ( false === $extra || '' !== $extra || ! rewind( $spool ) ) {
				return false;
			}

			if ( ! $this->put_object( $destination, \GuzzleHttp\Psr7\Utils::streamFor( $spool ), 'private', $expected_size, base64_encode( hash_final( $md5, true ) ) ) ) {
				return false;
			}

			if ( $this->matches( $destination, $expected_size, hash_final( $hash ) ) ) {
				return true;
			}

			$this->delete( $destination );

			return false;
		} finally {
			if ( is_resource( $spool ) ) {
				fclose( $spool ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
	}

	/**
	 * Get an object's SHA-256 hash, hashing the body as it arrives.
	 *
	 * The body goes to a write-only stream that feeds the hash and keeps nothing, so it is never held in
	 * memory or written to a temporary file, whatever HTTP handler the client uses. The hash starts again
	 * whenever response headers arrive, so a request that the SDK sends again is hashed from its start. The stream isn't
	 * seekable, so the SDK checks a response checksum only if the body is read, which it isn't.
	 *
	 * @param string $path `s3://bucket/key` URL.
	 * @return string|null The hash, or null when the object can't be read in full.
	 */
	public function sha256( string $path ) : ?string {
		$location = $this->has_client() ? self::parse_path( $path ) : null;

		if ( null === $location ) {
			return null;
		}

		$context = hash_init( 'sha256' );
		$read    = 0;
		$sink    = \GuzzleHttp\Psr7\FnStream::decorate(
			\GuzzleHttp\Psr7\Utils::streamFor( '' ),
			[
				'isReadable' => static fn() : bool => false,
				'isSeekable' => static fn() : bool => false,
				'write'      => static function ( string $chunk ) use ( &$context, &$read ) : int {
					hash_update( $context, $chunk );
					$read += strlen( $chunk );

					return strlen( $chunk );
				},
			]
		);

		try {
			$result = self::client()->getObject(
				[
					'Bucket' => $location[0],
					'Key'    => $location[1],
					'@http'  => [
						'sink'           => $sink,
						'decode_content' => false,
						'on_headers'     => static function () use ( &$context, &$read ) : void {
							$context = hash_init( 'sha256' );
							$read    = 0;
						},
					],
				]
			);
			$length = $result['ContentLength'] ?? null;

			return is_numeric( $length ) && $read === (int) $length ? hash_final( $context ) : null;
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/**
	 * Write a local file to an object with one PUT request, streaming the body from the file.
	 *
	 * The request carries the file's size and MD5 hash, so S3 refuses a body that
	 * doesn't match. It also carries the content type, and the expiry and cache control
	 * that `S3_UPLOADS_HTTP_EXPIRES` and `S3_UPLOADS_HTTP_CACHE_CONTROL` give S3 Uploads' uploads. The ACL parameters go through the `hm_media_pii_cleaner_s3_acl_params`
	 * filter, and the PUT is sent once more without them when the bucket has ACLs
	 * disabled. The write is not checked here.
	 *
	 * @param string     $source      Source file path or stream URL.
	 * @param string     $destination Destination `s3://bucket/key` URL.
	 * @param array|null $acl_params  ACL parameters, such as `array( 'ACL' => 'public-read' )`.
	 * @return bool Whether the PUT succeeded.
	 */
	public function restore_file( string $source, string $destination, ?array $acl_params = null ) : bool {
		$location = $this->has_client() ? self::parse_path( $destination ) : null;
		$length   = handler_for( $source )->size( $source );
		$digest   = null === $length ? false : md5_file( $source, true );
		$handle   = null === $length || false === $digest ? false : @fopen( $source, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a file that can't be opened is reported as false.

		if ( null === $location || false === $handle ) {
			return false;
		}

		try {
			$required = [
				'Bucket'        => $location[0],
				'Key'           => $location[1],
				'Body'          => \GuzzleHttp\Psr7\Utils::streamFor( $handle ),
				'ContentLength' => $length,
				'ContentMD5'    => base64_encode( $digest ),
			];
			$type     = wp_check_filetype( $destination )['type'] ?? false;
			$params   = $required + ( $type ? [ 'ContentType' => $type ] : [] );

			if ( defined( 'S3_UPLOADS_HTTP_EXPIRES' ) ) {
				$params['Expires'] = S3_UPLOADS_HTTP_EXPIRES;
			}

			if ( defined( 'S3_UPLOADS_HTTP_CACHE_CONTROL' ) ) {
				$params['CacheControl'] = is_numeric( S3_UPLOADS_HTTP_CACHE_CONTROL ) ? 'max-age=' . S3_UPLOADS_HTTP_CACHE_CONTROL : S3_UPLOADS_HTTP_CACHE_CONTROL;
			}

			$acl = self::filter_acl_params( $acl_params ?? [], $destination );

			$filtered   = apply_filters( 's3_uploads_putObject_params', array_merge( $params, $acl ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.NotLowercase -- the hook is S3 Uploads', so its name can't change.
			$put_params = $required + array_merge( array_diff_key( is_array( $filtered ) ? $filtered : $params, array_flip( [ 'ContentLength', 'ContentMD5', ...self::acl_param_keys() ] ) ), $acl );

			if ( isset( $put_params['ACL'] ) && '' !== $put_params['ACL'] ) {
				$put_params = array_diff_key( $put_params, array_flip( array_diff( self::acl_param_keys(), [ 'ACL' ] ) ) );
			}

			unset( $this->heads[ $destination ] );

			try {
				self::client()->putObject( $put_params );
			} catch ( \Throwable $error ) {
				$without_acl = array_diff_key( $put_params, array_flip( self::acl_param_keys() ) );

				if ( $without_acl === $put_params || 'AccessControlListNotSupported' !== self::error_code( $error ) ) {
					return false;
				}

				$without_acl['Body']->rewind();
				self::client()->putObject( $without_acl );
			}

			$this->clear_stat_cache( $destination );

			return true;
		} catch ( \Throwable $error ) {
			return false;
		} finally {
			if ( is_resource( $handle ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
	}

	/**
	 * Copy an object to another key with one server-side `copyObject` request.
	 *
	 * The headers and metadata are copied with it. The ACL parameters go through the
	 * `hm_media_pii_cleaner_s3_acl_params` filter, and the copy is sent once more
	 * without them when the bucket has ACLs disabled. The copy is not checked here.
	 *
	 * @param string     $source      Source `s3://bucket/key` URL.
	 * @param string     $destination Destination `s3://bucket/key` URL.
	 * @param array|null $acl_params  ACL parameters, such as `array( 'ACL' => 'public-read' )`.
	 * @return bool Whether the copy request succeeded.
	 */
	public function restore_object( string $source, string $destination, ?array $acl_params = null ) : bool {
		$from = $this->has_client() ? self::parse_path( $source ) : null;
		$to   = self::parse_path( $destination );

		if ( null === $from || null === $to ) {
			return false;
		}

		$params = array_merge(
			[
				'Bucket'            => $to[0],
				'Key'               => $to[1],
				'CopySource'        => '/' . $from[0] . '/' . \Aws\S3\S3Client::encodeKey( $from[1] ),
				'MetadataDirective' => 'COPY',
			],
			self::filter_acl_params( $acl_params ?? [], $destination )
		);

		if ( isset( $params['ACL'] ) ) {
			$params = array_diff_key( $params, array_flip( array_diff( self::acl_param_keys(), [ 'ACL' ] ) ) );
		}

		unset( $this->heads[ $destination ] );

		try {
			try {
				self::client()->copyObject( $params );
			} catch ( \Throwable $error ) {
				$without_acl = array_diff_key( $params, array_flip( self::acl_param_keys() ) );

				if ( $without_acl === $params || 'AccessControlListNotSupported' !== self::error_code( $error ) ) {
					return false;
				}

				self::client()->copyObject( $without_acl );
			}
		} catch ( \Throwable $error ) {
			return false;
		}

		$this->clear_stat_cache( $destination );

		return true;
	}

	/**
	 * Download an object to a local file through a sibling temporary file.
	 *
	 * The body is saved straight to the temporary file, which gets the mode core
	 * gives an upload and is renamed into place. The download is not checked here.
	 *
	 * @param string $source      Source `s3://bucket/key` URL.
	 * @param string $destination Destination file path.
	 * @return bool Whether the destination was written.
	 */
	public function restore_download( string $source, string $destination ) : bool {
		$location  = $this->has_client() ? self::parse_path( $source ) : null;
		$temporary = null === $location ? null : $this->temporary_beside( $destination );

		if ( null === $location || null === $temporary ) {
			return false;
		}

		try {
			self::client()->getObject(
				[
					'Bucket' => $location[0],
					'Key'    => $location[1],
					'SaveAs' => $temporary,
				]
			);
		} catch ( \Throwable $error ) {
			$this->discard( $temporary );

			return false;
		}

		return $this->commit_temporary( $temporary, $destination );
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
	 * @param string $dir         `s3://bucket/prefix` URL.
	 * @param bool   $strict Not used.
	 * @return string `ok`, or `uncreatable` when S3 Uploads 3 isn't active.
	 */
	public function prepare_directory( string $dir, bool $strict = true ) : string {
		return $this->has_client() ? 'ok' : 'uncreatable';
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
	 * Drop cached `stat()` results and kept `headObject` answers for a path.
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

		unset( $this->heads[ $path ] );

		parent::clear_stat_cache( $path );
	}

	/**
	 * Forget every `headObject` answer kept.
	 *
	 * Something other than this handler, such as an image optimizer, can change an
	 * object between two runs of the sanitizers, so each run starts with none.
	 */
	public function flush_cache() : void {
		$this->heads = [];
	}

	/**
	 * Ask S3 whether an object is there, and keep the answer until the object changes.
	 *
	 * A 404 is `missing` and any other failure is `unknown`. Only `present` and `missing`
	 * are kept.
	 *
	 * @param string $path  `s3://bucket/key` URL.
	 * @param bool   $fresh Whether to send a new request even when an answer is kept. The new answer is kept.
	 * @return array{0: string, 1: object|null} `present` with the `headObject` result, `missing` or `unknown`, with null.
	 */
	private function head( string $path, bool $fresh = false ) : array {
		$location = self::parse_path( $path );

		if ( null === $location ) {
			return [ 'missing', null ];
		}

		if ( ! $fresh && isset( $this->heads[ $path ] ) ) {
			return $this->heads[ $path ];
		}

		try {
			$answer = [
				'present',
				self::client()->headObject(
					[
						'Bucket' => $location[0],
						'Key'    => $location[1],
					]
				),
			];
		} catch ( \Throwable $error ) {
			if ( ! self::is_missing_error( $error ) ) {
				return [ 'unknown', null ];
			}

			$answer = [ 'missing', null ];
		}

		$this->heads[ $path ] = $answer;

		return $answer;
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
		 * It also applies to the ACL of a restored file, which is `array( 'ACL' => <restore ACL> )`,
		 * and a callback that returns a fixed value replaces `private` there too.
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
	 * Get the SHA-256 hash of an object, reading its body from the connection as it arrives.
	 *
	 * @param string $bucket Bucket name.
	 * @param string $key    Object key.
	 * @return string Hexadecimal hash.
	 * @throws \Throwable When the object can't be read.
	 */
	private static function hash_object( string $bucket, string $key ) : string {
		$body    = self::client()->getObject(
			[
				'Bucket' => $bucket,
				'Key'    => $key,
				'@http'  => [ 'stream' => true ],
			]
		)['Body'] ?? null;
		$context = hash_init( 'sha256' );

		try {
			if ( is_object( $body ) && method_exists( $body, 'read' ) && method_exists( $body, 'eof' ) ) {
				while ( ! $body->eof() ) {
					hash_update( $context, (string) $body->read( 1024 * 1024 ) );
				}
			} else {
				hash_update( $context, (string) $body );
			}
		} finally {
			if ( is_object( $body ) && method_exists( $body, 'close' ) ) {
				$body->close();
			}
		}

		return hash_final( $context );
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
	 * A string body is sent with its length as `ContentLength` and its MD5 as
	 * `ContentMD5`, so S3 rejects a body that arrives incomplete. A body that is a
	 * stream is sent with the `$length` and `$md5` given, and is rewound before the
	 * retry; the PUT fails when it can't be.
	 *
	 * @param string                                       $path      `s3://bucket/key` URL.
	 * @param string|\Psr\Http\Message\StreamInterface     $body      Complete object contents.
	 * @param string|null                                  $fixed_acl Canned ACL for an object that doesn't exist yet. When null, the existing object's grants are kept.
	 * @param int|null                                     $length    Size of a stream body in bytes, sent as its `ContentLength`. When null, the SDK works it out.
	 * @param string|null                                  $md5       Base64 MD5 of a stream body, sent as its `ContentMD5`.
	 * @return bool Whether the PUT succeeded.
	 */
	private function put_object( string $path, string|\Psr\Http\Message\StreamInterface $body, ?string $fixed_acl = null, ?int $length = null, ?string $md5 = null ) : bool {
		$location = self::parse_path( $path );

		if ( null === $location ) {
			return false;
		}

		[ $bucket, $key ] = $location;
		$params           = [
			'Bucket' => $bucket,
			'Key'    => $key,
			'Body'   => $body,
		];

		if ( is_string( $body ) ) {
			$length = strlen( $body );
			$md5    = base64_encode( md5( $body, true ) );
		}

		if ( null !== $length ) {
			$params['ContentLength'] = $length;
		}

		if ( null !== $md5 ) {
			$params['ContentMD5'] = $md5;
		}

		try {
			$client     = self::client();
			$acl_params = null === $fixed_acl ? [] : [ 'ACL' => $fixed_acl ];

			if ( null === $fixed_acl ) {
				[ $state, $existing ] = $this->head( $path );

				if ( 'present' !== $state ) {
					return false;
				}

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

			// Whatever the PUT does, the answers kept for the object are out of date.
			unset( $this->heads[ $path ] );

			try {
				$client->putObject( $put_params );
			} catch ( \Throwable $error ) {
				$without_acl = array_diff_key( $put_params, array_flip( self::acl_param_keys() ) );

				if ( $without_acl === $put_params || 'AccessControlListNotSupported' !== self::error_code( $error ) ) {
					return false;
				}

				if ( ( $without_acl['Body'] ?? null ) instanceof \Psr\Http\Message\StreamInterface ) {
					$without_acl['Body']->rewind();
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
	 * is the source's, taken before the copy, and the SHA-256 hash of its bytes is
	 * the source's, both read through the client. Any other destination is deleted.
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
			$client           = self::client();
			[ $state, $head ] = $this->head( $source );
			$length           = 'present' === $state ? (int) ( $head['ContentLength'] ?? -1 ) : -1;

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

			// Whatever the copy does, the answers kept for the destination are out of date.
			unset( $this->heads[ $destination ] );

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

			[ $copied_state, $copied ] = $this->head( $destination, true );
		} catch ( \Throwable $error ) {
			return false;
		}

		try {
			$verified = 'present' === $copied_state
				&& $length === (int) ( $copied['ContentLength'] ?? -1 )
				&& hash_equals( self::hash_object( $from[0], $from[1] ), self::hash_object( $to[0], $to[1] ) );
		} catch ( \Throwable $error ) {
			$verified = false;
		}

		if ( ! $verified ) {
			$this->delete( $destination );
		}

		return $verified;
	}
}
