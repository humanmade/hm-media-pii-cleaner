<?php
/**
 * A real `Aws\S3\S3Client` that answers from the AWS SDK's `MockHandler`, and
 * a record of the commands it was sent.
 */

namespace HM\MediaPiiCleaner\Tests\Stubs;

use Aws\Command;
use Aws\History;
use Aws\Middleware;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

require_once __DIR__ . '/S3UploadsPlugin.php';

/**
 * A response body that records how many bytes each read asked for.
 */
class RecordingStream implements StreamInterface {

	use StreamDecoratorTrait;

	/**
	 * Length passed to each read().
	 *
	 * @var int[]
	 */
	public array $reads = [];

	private StreamInterface $stream;

	public function __construct( string $body ) {
		$this->stream = Utils::streamFor( $body );
	}

	public function read( int $length ) : string {
		$this->reads[] = $length;

		return $this->stream->read( $length );
	}
}

trait S3Mock {

	protected MockHandler $s3_mock;

	protected History $s3_history;

	/**
	 * Build the client S3 Uploads hands out, with an empty response queue.
	 */
	protected function set_up_s3() : void {
		\HM\MediaPiiCleaner\Storage\flush_cache();
		$this->s3_mock    = new MockHandler();
		$this->s3_history = new History();
		$client           = new S3Client(
			[
				'region'                      => 'us-east-1',
				'version'                     => 'latest',
				'credentials'                 => [
					'key'    => 'dummy',
					'secret' => 'dummy',
				],
				'handler'                     => $this->s3_mock,
				'retries'                     => 0,
				'use_aws_shared_config_files' => false,
			]
		);

		$client->getHandlerList()->appendSign( Middleware::history( $this->s3_history ) );
		\S3_Uploads\Plugin::$client = $client;
	}

	protected function tear_down_s3() : void {
		\S3_Uploads\Plugin::$client = null;
	}

	/**
	 * Fail unless the code under test used every response the test queued, and
	 * sent only commands that S3 would accept.
	 */
	protected function assert_s3_queue_used() : void {
		$this->assertSame( 0, $this->s3_mock->count(), 'Every queued S3 response is used.' );
		$this->assert_s3_commands_valid();
	}

	/**
	 * Fail when a command was sent with nothing queued, or a PUT sets both a canned ACL and grants.
	 *
	 * The code under test catches every client error, so a command sent with an
	 * empty queue would otherwise look like a failed request.
	 */
	protected function assert_s3_commands_valid() : void {
		foreach ( $this->s3_history as $entry ) {
			// The SDK throws for an empty queue before the command completes, so the entry has no result.
			$this->assertFalse(
				null === $entry['result'] && null === $entry['exception'],
				'A ' . $entry['command']->getName() . ' command was sent with no S3 response queued.'
			);
		}

		foreach ( $this->s3_calls( 'PutObject' ) as $put ) {
			// S3 rejects a request that sets a canned ACL and explicit grants together.
			$this->assertFalse(
				isset( $put['ACL'] ) && [] !== array_intersect_key( $put, array_flip( [ 'GrantFullControl', 'GrantRead', 'GrantReadACP', 'GrantWriteACP' ] ) ),
				'A PutObject command has both an ACL and grants.'
			);
		}
	}

	/**
	 * Queue responses, each an `Aws\Result`, an exception or a callable.
	 */
	protected function queue_s3( mixed ...$responses ) : void {
		$this->s3_mock->append( ...$responses );
	}

	/**
	 * The commands sent so far, in order, as [ name, params ]. Params leave out the SDK's own `@` keys.
	 *
	 * @return array<int, array{0: string, 1: array}>
	 */
	protected function s3_commands() : array {
		$commands = [];

		foreach ( $this->s3_history as $entry ) {
			$params     = array_filter( $entry['command']->toArray(), static fn( $key ) : bool => ! str_starts_with( (string) $key, '@' ), ARRAY_FILTER_USE_KEY );
			$commands[] = [ $entry['command']->getName(), $params ];
		}

		return $commands;
	}

	/**
	 * The names of the commands sent so far, in order.
	 *
	 * @return string[]
	 */
	protected function s3_command_names() : array {
		return array_column( $this->s3_commands(), 0 );
	}

	/**
	 * Params of every command of one name, in order.
	 *
	 * @return array<int, array>
	 */
	protected function s3_calls( string $name ) : array {
		$calls = array_filter( $this->s3_commands(), static fn( array $command ) : bool => $name === $command[0] );

		return array_values( array_column( $calls, 1 ) );
	}

	/**
	 * An error answer, as the SDK throws it for a failed request.
	 *
	 * @param string $command AWS command name, such as `HeadObject`.
	 * @param string $code    AWS error code, or an empty string for none.
	 * @param int    $status  HTTP status, or 0 for no response.
	 */
	protected function s3_error( string $command, string $code, int $status ) : S3Exception {
		$context = [ 'code' => $code ];

		if ( $status > 0 ) {
			$context['response'] = new Response( $status );
		}

		return new S3Exception( $code ?: 'Error', new Command( $command ), $context );
	}

	/**
	 * A `putObject` answer that reads the request body as it is sent and records it.
	 *
	 * The mock handler never reads a body, so this is the only way to see the bytes of a streamed PUT.
	 *
	 * @param string[]         $bodies Reference to the body of each PUT answered, in order.
	 * @param \Exception|null $error   Answer with this error after reading the body.
	 */
	protected function s3_put_recording( array &$bodies, ?\Exception $error = null ) : callable {
		return static function ( $command, $request ) use ( &$bodies, $error ) {
			$bodies[] = (string) $request->getBody();

			return $error ?? new Result( [] );
		};
	}

	/**
	 * A `headObject` answer for an object of the given size.
	 */
	protected function s3_head( int $length, array $headers = [] ) : Result {
		return new Result( $headers + [ 'ContentLength' => $length ] );
	}

	/**
	 * A `getObject` answer. The body can differ in length from `ContentLength`.
	 */
	protected function s3_body( string $body, ?int $length = null ) : Result {
		return new Result(
			[
				'Body'          => Utils::streamFor( $body ),
				'ContentLength' => $length ?? strlen( $body ),
			]
		);
	}

	/**
	 * A `getObject` answer for a request that has a `sink`: the body is written to the sink in 1 MiB pieces, as the HTTP handler does, and the result has no body.
	 *
	 * @param string   $body   Bytes written to the sink.
	 * @param int|null $length `ContentLength` of the answer, when it should differ from the body.
	 */
	protected function s3_streamed( string $body, ?int $length = null ) : callable {
		return static function ( $command ) use ( $body, $length ) {
			$sink = $command['@http']['sink'];

			foreach ( str_split( $body, 1024 * 1024 ) as $piece ) {
				$sink->write( $piece );
			}

			return new Result( [ 'ContentLength' => $length ?? strlen( $body ) ] );
		};
	}

	/**
	 * A `getObject` answer for a command that the HTTP layer tries more than once: for each attempt `on_headers` fires, then its pieces are written to the sink.
	 *
	 * @param string[][] $attempts Bytes written to the sink in each attempt, in order.
	 * @param int        $length   `ContentLength` of the answer.
	 */
	protected function s3_attempts( array $attempts, int $length ) : callable {
		return static function ( $command ) use ( $attempts, $length ) {
			$http = $command['@http'];

			foreach ( $attempts as $pieces ) {
				$http['on_headers']( new Response( 200 ), new \GuzzleHttp\Psr7\Request( 'GET', 'http://example.test/' ) );

				foreach ( $pieces as $piece ) {
					$http['sink']->write( $piece );
				}
			}

			return new Result( [ 'ContentLength' => $length ] );
		};
	}

	/**
	 * The two answers that read an object back: `headObject`, then `getObject`.
	 *
	 * @return Result[]
	 */
	protected function s3_read_back( string $body ) : array {
		return [ $this->s3_head( strlen( $body ) ), $this->s3_body( $body ) ];
	}

	/**
	 * A `getObjectAcl` answer for a canned ACL, or for the grants given.
	 *
	 * @param string     $acl    `public-read`, `authenticated-read` or `private`.
	 * @param array|null $grants Grants to answer with instead.
	 */
	protected function s3_acl( string $acl = 'public-read', ?array $grants = null ) : Result {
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

		return new Result(
			[
				'Grants' => $grants ?? match ( $acl ) {
					'public-read'        => [ $owner, $group( 'AllUsers' ) ],
					'authenticated-read' => [ $owner, $group( 'AuthenticatedUsers' ) ],
					default              => [ $owner ],
				},
			]
		);
	}

	/**
	 * Queue the answers `Storage\write()` needs for an existing object: its
	 * headers, its ACL, the PUT, and the read-back that checks it.
	 */
	protected function queue_replacement( string $new_body, array $headers = [], string $acl = 'public-read', ?array $grants = null ) : void {
		$this->queue_s3(
			$this->s3_head( 8, $headers ),
			$this->s3_acl( $acl, $grants ),
			new Result( [] ),
			...$this->s3_read_back( $new_body )
		);
	}
}
