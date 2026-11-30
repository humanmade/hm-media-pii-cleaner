<?php

namespace HM\MediaPiiCleaner\Tests\Integration;

use Aws\Exception\AwsException;
use Aws\History;
use Aws\LruArrayCache;
use Aws\Middleware;
use Aws\S3\S3Client;
use Brain\Monkey\Filters;
use HM\MediaPiiCleaner\Tests\TestCase;
use S3_Uploads\Plugin;

// Composer leaves S3 Uploads out of its class map, so the unit tests' stand-in for it can be declared.
require_once dirname( __DIR__, 2 ) . '/vendor/humanmade/s3-uploads/inc/class-plugin.php';
require_once dirname( __DIR__, 2 ) . '/vendor/humanmade/s3-uploads/inc/class-stream-wrapper.php';

/**
 * Base for tests that run the Storage layer against an S3-compatible server,
 * with the AWS SDK and S3 Uploads' own plugin and stream wrapper.
 *
 * The server is Moto, and its address comes from `HM_PII_S3_ENDPOINT`. Without
 * a reachable server the tests are skipped, unless `HM_PII_REQUIRE_S3` is set,
 * which makes that a failure. Each test gets its own bucket.
 *
 * S3 Uploads' plugin class is the real one. It needs no WordPress beyond the
 * hook functions Brain Monkey provides, and its client is configured through
 * the same `s3_uploads_s3_client_params` filter a site would use.
 */
abstract class IntegrationTestCase extends TestCase {

	protected const GROUP_URI = 'http://acs.amazonaws.com/groups/global/';

	protected S3Client $s3;

	protected History $history;

	protected string $bucket = '';

	protected static function endpoint() : string {
		$endpoint = getenv( 'HM_PII_S3_ENDPOINT' );

		return is_string( $endpoint ) && '' !== $endpoint ? $endpoint : 'http://127.0.0.1:5000';
	}

	/**
	 * Skip, or fail when `HM_PII_REQUIRE_S3` is set, unless the server answers an S3 request.
	 */
	private function require_endpoint() : void {
		static $failure = false;

		if ( false === $failure ) {
			try {
				$this->s3->listBuckets( [ '@http' => [ 'connect_timeout' => 2, 'timeout' => 5 ] ] );
				$failure = '';
			} catch ( \Throwable $error ) {
				$failure = substr( (string) preg_replace( '/\s+/', ' ', $error->getMessage() ), 0, 200 );
			}
		}

		if ( '' === $failure ) {
			return;
		}

		$reason = sprintf( 'No S3-compatible server answers at %s (%s). Start Moto and set HM_PII_S3_ENDPOINT, for example: docker run --rm -p 5000:5000 motoserver/moto', self::endpoint(), $failure );
		$strict = getenv( 'HM_PII_REQUIRE_S3' );

		if ( is_string( $strict ) && '' !== $strict && '0' !== $strict ) {
			$this->fail( $reason );
		}

		$this->markTestSkipped( $reason );
	}

	protected function setUp() : void {
		parent::setUp();
		\HM\MediaPiiCleaner\Storage\flush_cache();

		foreach (
			[
				'S3_UPLOADS_BUCKET' => 'unused-default-bucket',
				'S3_UPLOADS_KEY'    => 'dummy',
				'S3_UPLOADS_SECRET' => 'dummy',
				'S3_UPLOADS_REGION' => 'us-east-1',
			] as $name => $value
		) {
			if ( ! defined( $name ) ) {
				define( $name, $value );
			}
		}

		Filters\expectApplied( 's3_uploads_s3_client_params' )->andReturnUsing(
			static fn( array $params ) : array => array_merge(
				$params,
				[
					'endpoint'                    => self::endpoint(),
					'use_path_style_endpoint'     => true,
					'retries'                     => 0,
					'use_aws_shared_config_files' => false,
				]
			)
		);

		$plugin        = Plugin::get_instance();
		$this->s3      = $plugin->s3();
		$this->history = new History( 1000 );

		$this->require_endpoint();

		$this->s3->getHandlerList()->remove( 'hm-pii-history' );
		$this->s3->getHandlerList()->appendSign( Middleware::history( $this->history ), 'hm-pii-history' );

		$plugin->register_stream_wrapper();
		stream_context_set_option( stream_context_get_default(), 's3', 'cache', new LruArrayCache() );

		$this->bucket = 'hm-pii-' . bin2hex( random_bytes( 8 ) );
		$this->s3->createBucket( [ 'Bucket' => $this->bucket ] );
		$this->history->clear();
	}

	protected function tearDown() : void {
		if ( '' !== $this->bucket ) {
			$token = null;

			do {
				$list    = $this->s3->listObjectsV2( array_filter( [ 'Bucket' => $this->bucket, 'ContinuationToken' => $token ] ) );
				$objects = array_map( static fn( array $object ) : array => [ 'Key' => $object['Key'] ], $list['Contents'] ?? [] );

				if ( [] !== $objects ) {
					$this->s3->deleteObjects(
						[
							'Bucket' => $this->bucket,
							'Delete' => [ 'Objects' => $objects ],
						]
					);
				}

				$token = $list['NextContinuationToken'] ?? null;
			} while ( null !== $token );

			$this->s3->deleteBucket( [ 'Bucket' => $this->bucket ] );
		}

		parent::tearDown();
	}

	/**
	 * The `s3://` URL of a key in this test's bucket.
	 */
	protected function url( string $key ) : string {
		return 's3://' . $this->bucket . '/' . $key;
	}

	/**
	 * Create or overwrite an object directly, with extra `putObject` parameters.
	 */
	protected function seed( string $key, string $body, array $params = [] ) : void {
		$this->s3->putObject(
			array_merge(
				[
					'Bucket' => $this->bucket,
					'Key'    => $key,
					'Body'   => $body,
				],
				$params
			)
		);
		$this->history->clear();
	}

	/**
	 * The object's body, or null when it doesn't exist.
	 */
	protected function body( string $key ) : ?string {
		try {
			return (string) $this->s3->getObject(
				[
					'Bucket' => $this->bucket,
					'Key'    => $key,
				]
			)['Body'];
		} catch ( AwsException $error ) {
			if ( 404 === $error->getStatusCode() ) {
				return null;
			}

			throw $error;
		}
	}

	/**
	 * The HTTP status a `headObject` request for the key gets.
	 */
	protected function head_status( string $key ) : int {
		try {
			$this->s3->headObject(
				[
					'Bucket' => $this->bucket,
					'Key'    => $key,
				]
			);
		} catch ( AwsException $error ) {
			return (int) $error->getStatusCode();
		}

		return 200;
	}

	/**
	 * The object's grants as sorted `Type|ID or URI|Permission` strings.
	 *
	 * @return string[]
	 */
	protected function grants( string $key ) : array {
		$acl    = $this->s3->getObjectAcl(
			[
				'Bucket' => $this->bucket,
				'Key'    => $key,
			]
		);
		$grants = array_map(
			static fn( array $grant ) : string => implode(
				'|',
				[
					$grant['Grantee']['Type'],
					$grant['Grantee']['ID'] ?? $grant['Grantee']['URI'] ?? '',
					$grant['Permission'],
				]
			),
			$acl['Grants'] ?? []
		);
		sort( $grants );

		return $grants;
	}

	/**
	 * Grants that make an object readable by one of S3's groups.
	 */
	protected function group_read_grant( string $group ) : string {
		return 'Group|' . self::GROUP_URI . $group . '|READ';
	}

	/**
	 * Commands sent since the history was last cleared, as [ name, params, request ].
	 *
	 * @return array<int, array{0: string, 1: array, 2: \Psr\Http\Message\RequestInterface}>
	 */
	protected function commands() : array {
		$commands = [];

		foreach ( $this->history as $entry ) {
			$commands[] = [
				$entry['command']->getName(),
				array_filter( $entry['command']->toArray(), static fn( $key ) : bool => ! str_starts_with( (string) $key, '@' ), ARRAY_FILTER_USE_KEY ),
				$entry['request'],
			];
		}

		return $commands;
	}

	/**
	 * @return string[]
	 */
	protected function command_names() : array {
		return array_column( $this->commands(), 0 );
	}

	/**
	 * Parameters and request of every command with one name, in order.
	 *
	 * @return array<int, array{0: array, 1: \Psr\Http\Message\RequestInterface}>
	 */
	protected function calls( string $name ) : array {
		$calls = array_filter( $this->commands(), static fn( array $command ) : bool => $name === $command[0] );

		return array_values( array_map( static fn( array $command ) : array => [ $command[1], $command[2] ], $calls ) );
	}

	/**
	 * Fail if a request set a canned ACL together with explicit grants.
	 */
	protected function assert_no_acl_and_grants_together() : void {
		foreach ( $this->commands() as [ $name, , $request ] ) {
			$has_acl    = $request->hasHeader( 'x-amz-acl' );
			$has_grants = [] !== array_filter( array_keys( $request->getHeaders() ), static fn( string $header ) : bool => str_starts_with( strtolower( $header ), 'x-amz-grant-' ) );

			$this->assertFalse( $has_acl && $has_grants, $name . ' sets both a canned ACL and grants.' );
		}
	}
}
