<?php
/**
 * Stand-ins for the parts of `\S3_Uploads\Plugin` and the AWS S3 client that
 * this plugin calls.
 */

namespace S3_Uploads {

	class Plugin {

		private static ?self $instance = null;

		public static function get_instance() : self {
			return self::$instance ??= new self();
		}

		public function s3() : \HM\MediaPiiCleaner\Tests\Stubs\FakeS3Client {
			return \HM\MediaPiiCleaner\Tests\Stubs\FakeS3Client::instance();
		}
	}
}

namespace Aws {

	interface CacheInterface {

		public function get( $key );

		public function set( $key, $value, $ttl = 0 );

		public function remove( $key );
	}
}

namespace HM\MediaPiiCleaner\Tests\Stubs {

	/**
	 * An S3 exception carrying the two accessors the AWS SDK's exception has.
	 */
	class FakeS3Exception extends \RuntimeException {

		private string $aws_code;

		private int $status;

		public function __construct( string $aws_code, int $status ) {
			parent::__construct( $aws_code );
			$this->aws_code = $aws_code;
			$this->status   = $status;
		}

		public function getAwsErrorCode() : string {
			return $this->aws_code;
		}

		public function getStatusCode() : int {
			return $this->status;
		}
	}

	/**
	 * An in-memory stat cache that records the keys removed from it.
	 */
	class FakeStatCache implements \Aws\CacheInterface {

		/**
		 * Keys passed to remove().
		 *
		 * @var string[]
		 */
		public array $removed = [];

		public function get( $key ) {
			return null;
		}

		public function set( $key, $value, $ttl = 0 ) {
		}

		public function remove( $key ) {
			$this->removed[] = $key;
		}
	}

	/**
	 * A read-only `s3://` stream wrapper over the fake client's objects. Like S3
	 * Uploads' wrapper it reports an object it can't stat as missing, and it fails
	 * to open an object while the client is set to fail `getObject`.
	 */
	class FakeS3StreamWrapper {

		/**
		 * @var resource|null
		 */
		public $context;

		private string $body     = '';
		private int    $position = 0;

		private static function object( string $url ) : ?array {
			$client = FakeS3Client::instance();

			if ( isset( $client->failures['headObject'] ) ) {
				return null;
			}

			return $client->objects[ substr( $url, 5 ) ] ?? null;
		}

		public static function register() : void {
			stream_wrapper_register( 's3', self::class );
		}

		public static function unregister() : void {
			stream_wrapper_unregister( 's3' );
		}

		public function stream_open( string $path, string $mode, int $options, ?string &$opened_path ) : bool {
			$object = self::object( $path );

			if ( null === $object || str_contains( $mode, 'w' ) || isset( FakeS3Client::instance()->failures['getObject'] ) ) {
				return false;
			}

			$this->body     = $object['Body'];
			$this->position = 0;

			return true;
		}

		public function stream_read( int $count ) : string|false {
			$chunk           = substr( $this->body, $this->position, $count );
			$this->position += strlen( $chunk );

			return $chunk;
		}

		public function stream_eof() : bool {
			return $this->position >= strlen( $this->body );
		}

		public function stream_stat() : array|false {
			return [
				'mode' => 0100644,
				'size' => strlen( $this->body ),
			];
		}

		public function url_stat( string $path, int $flags ) : array|false {
			$object = self::object( $path );

			return null === $object ? false : [
				'mode' => 0100644,
				'size' => strlen( $object['Body'] ),
			];
		}

		public function stream_set_option( int $option, int $arg1, ?int $arg2 ) : bool {
			return false;
		}
	}

	/**
	 * An in-memory S3 client that records the calls made to it.
	 */
	class FakeS3Client {

		private static ?self $instance = null;

		/**
		 * Objects keyed by `bucket/key`: body, headers and grants.
		 *
		 * @var array<string, array>
		 */
		public array $objects = [];

		/**
		 * Calls made as [ method, params ].
		 *
		 * @var array<int, array{0: string, 1: array}>
		 */
		public array $calls = [];

		/**
		 * Exceptions to throw, keyed by method name.
		 *
		 * @var array<string, \Throwable>
		 */
		public array $failures = [];

		/**
		 * Whether the bucket has ACLs disabled, so a PUT with an ACL fails.
		 */
		public bool $acls_disabled = false;

		/**
		 * Whether deleteObject() reports success without removing the object.
		 */
		public bool $keeps_deleted_objects = false;

		/**
		 * Whether getObject() returns a body shorter than its ContentLength.
		 */
		public bool $truncates_reads = false;

		public static function instance() : self {
			return self::$instance ??= new self();
		}

		public static function reset() : void {
			$client           = self::instance();
			$client->objects  = [];
			$client->calls    = [];
			$client->failures = [];

			$client->acls_disabled         = false;
			$client->keeps_deleted_objects = false;
			$client->truncates_reads       = false;
		}

		/**
		 * Add an object. `$acl` is `public-read`, `authenticated-read` or `private`,
		 * unless `$grants` gives the object's grants directly.
		 */
		public function seed( string $bucket, string $key, string $body, string $acl = 'public-read', array $headers = [], ?array $grants = null ) : void {
			$this->objects[ "$bucket/$key" ] = [
				'Body'    => $body,
				'Headers' => $headers,
				'Grants'  => $grants ?? $this->grants_for( $acl ),
			];
		}

		/**
		 * Params of every call made to one method.
		 *
		 * @return array<int, array>
		 */
		public function calls_to( string $method ) : array {
			$calls = array_filter( $this->calls, static fn( array $call ) : bool => $method === $call[0] );

			return array_values( array_map( static fn( array $call ) : array => $call[1], $calls ) );
		}

		public function headObject( array $params ) : array {
			$object = $this->object( 'headObject', $params );

			return $object['Headers'] + [ 'ContentLength' => strlen( $object['Body'] ) ];
		}

		public function getObjectAcl( array $params ) : array {
			$object = $this->object( 'getObjectAcl', $params );

			return [ 'Grants' => $object['Grants'] ];
		}

		public function getObject( array $params ) : array {
			$object = $this->object( 'getObject', $params );

			return [
				'Body'          => $this->truncates_reads ? substr( $object['Body'], 0, -1 ) : $object['Body'],
				'ContentLength' => strlen( $object['Body'] ),
			];
		}

		public function deleteObject( array $params ) : array {
			$this->calls[] = [ 'deleteObject', $params ];

			if ( isset( $this->failures['deleteObject'] ) ) {
				throw $this->failures['deleteObject'];
			}

			if ( ! $this->keeps_deleted_objects ) {
				unset( $this->objects[ $params['Bucket'] . '/' . $params['Key'] ] );
			}

			return [];
		}

		public function putObject( array $params ) : array {
			$this->calls[] = [ 'putObject', $params ];

			if ( isset( $this->failures['putObject'] ) ) {
				throw $this->failures['putObject'];
			}

			$grant_keys = [ 'GrantFullControl', 'GrantRead', 'GrantReadACP', 'GrantWriteACP' ];

			$has_grants = [] !== array_intersect_key( $params, array_flip( $grant_keys ) );

			if ( $this->acls_disabled && ( isset( $params['ACL'] ) || $has_grants ) ) {
				throw new FakeS3Exception( 'AccessControlListNotSupported', 400 );
			}

			// S3 rejects a request that sets a canned ACL and explicit grants together.
			if ( isset( $params['ACL'] ) && $has_grants ) {
				throw new FakeS3Exception( 'InvalidRequest', 400 );
			}

			$headers = array_diff_key( $params, array_flip( [ 'Bucket', 'Key', 'Body', 'ACL', ...$grant_keys ] ) );
			$grants  = isset( $params['ACL'] ) ? $this->grants_for( $params['ACL'] ) : $this->parse_grants( $params );
			$this->seed( $params['Bucket'], $params['Key'], (string) $params['Body'], 'private', $headers, $grants );

			return [];
		}

		private function object( string $method, array $params ) : array {
			$this->calls[] = [ $method, $params ];

			if ( isset( $this->failures[ $method ] ) ) {
				throw $this->failures[ $method ];
			}

			return $this->objects[ $params['Bucket'] . '/' . $params['Key'] ] ?? throw new FakeS3Exception( 'NoSuchKey', 404 );
		}

		/**
		 * Turn `Grant*` PutObject parameters into the `Grants` a getObjectAcl response lists.
		 */
		private function parse_grants( array $params ) : array {
			$permissions = [
				'GrantFullControl' => 'FULL_CONTROL',
				'GrantRead'        => 'READ',
				'GrantReadACP'     => 'READ_ACP',
				'GrantWriteACP'    => 'WRITE_ACP',
			];
			$grants      = [];

			foreach ( $permissions as $name => $permission ) {
				foreach ( isset( $params[ $name ] ) ? explode( ',', $params[ $name ] ) : [] as $grantee ) {
					preg_match( '/^\s*(id|uri|emailAddress)="([^"]*)"$/', $grantee, $match );

					$grants[] = [
						'Grantee'    => match ( $match[1] ?? '' ) {
							'id'    => [ 'Type' => 'CanonicalUser', 'ID' => $match[2] ],
							'uri'   => [ 'Type' => 'Group', 'URI' => $match[2] ],
							default => [ 'Type' => 'AmazonCustomerByEmail', 'EmailAddress' => $match[2] ?? '' ],
						},
						'Permission' => $permission,
					];
				}
			}

			return $grants;
		}

		private function grants_for( string $acl ) : array {
			$group = static fn( string $uri ) : array => [
				'Grantee'    => [
					'Type' => 'Group',
					'URI'  => 'http://acs.amazonaws.com/groups/global/' . $uri,
				],
				'Permission' => 'READ',
			];
			$owner = [
				'Grantee'    => [
					'Type' => 'CanonicalUser',
					'ID'   => 'owner',
				],
				'Permission' => 'FULL_CONTROL',
			];

			return match ( $acl ) {
				'public-read'        => [ $owner, $group( 'AllUsers' ) ],
				'authenticated-read' => [ $owner, $group( 'AuthenticatedUsers' ) ],
				default              => [ $owner ],
			};
		}
	}
}
