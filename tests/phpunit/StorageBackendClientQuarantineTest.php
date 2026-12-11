<?php

namespace HM\MediaPiiCleaner\Tests;

use Aws\CommandInterface;
use Aws\Result;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Tests\Stubs\FakeS3StreamWrapper;
use HM\MediaPiiCleaner\Tests\Stubs\S3Mock;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/Stubs/S3Mock.php';

/**
 * Quarantine of `s3://` objects into a private `s3://` location served by S3
 * Uploads. Each test runs in its own process because the quarantine directory
 * is a constant.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class StorageBackendClientQuarantineTest extends TestCase {

	use S3Mock;

	private const ATTACHMENT_ID = 777;

	/**
	 * Post meta written during a test.
	 *
	 * @var array<string, string>
	 */
	private array $meta = [];

	/**
	 * The handler queued for every command, which queues itself again.
	 *
	 * @var callable
	 */
	private $responder;

	protected function setUp() : void {
		parent::setUp();

		$this->meta = [];
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', 's3://private-bucket/quarantine' );

		$this->set_up_s3();
		$this->responder = function ( CommandInterface $command ) {
			$this->queue_s3( $this->responder );

			return $this->answer( $command );
		};
		$this->queue_s3( $this->responder );
		FakeS3StreamWrapper::register();

		Functions\when( 'get_post_meta' )->alias( fn( int $attachment_id, string $key = '' ) : string => $this->meta[ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $attachment_id, string $key, string $value ) : void {
				$this->meta[ $key ] = $value;
			}
		);
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'trailingslashit' )->alias( static fn( string $path ) : string => rtrim( $path, '/' ) . '/' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
	}

	protected function tearDown() : void {
		FakeS3StreamWrapper::unregister();

		try {
			$this->assert_s3_commands_valid();
		} finally {
			$this->tear_down_s3();
			parent::tearDown();
		}
	}

	/**
	 * Answer a command from the object bodies, as a bucket would.
	 */
	private function answer( CommandInterface $command ) : Result|\Throwable {
		$name = $command->getName();
		$key  = $command['Bucket'] . '/' . $command['Key'];
		$body = FakeS3StreamWrapper::$objects[ $key ] ?? null;

		switch ( $name ) {
			case 'HeadObject':
				return null === $body ? $this->s3_error( $name, 'NotFound', 404 ) : $this->s3_head( strlen( $body ) );
			case 'GetObject':
				return null === $body ? $this->s3_error( $name, 'NoSuchKey', 404 ) : $this->s3_body( $body );
			case 'GetObjectAcl':
				return $this->s3_acl( 'private' );
			case 'CopyObject':
				[ $source_bucket, $source_key ] = explode( '/', ltrim( $command['CopySource'], '/' ), 2 );
				$source_body                    = FakeS3StreamWrapper::$objects[ $source_bucket . '/' . rawurldecode( $source_key ) ] ?? null;

				if ( null === $source_body ) {
					return $this->s3_error( $name, 'NoSuchKey', 404 );
				}

				FakeS3StreamWrapper::$objects[ $key ] = $source_body;

				return new Result( [] );
			case 'DeleteObject':
				unset( FakeS3StreamWrapper::$objects[ $key ] );

				return new Result( [] );
		}

		throw new \LogicException( "Unexpected {$command->getName()} command." );
	}

	/**
	 * Stand in for core's `wp_unique_filename()` and `wp_mkdir_p()`, which test `file_exists()` in a loop with no bound.
	 *
	 * @return \stdClass Counts the calls to either function in its `calls` property.
	 */
	private function stand_in_for_core() : \stdClass {
		$calls        = new \stdClass();
		$calls->calls = 0;

		Functions\when( 'wp_mkdir_p' )->alias(
			static function () use ( $calls ) : bool {
				++$calls->calls;

				return true;
			}
		);
		Functions\when( 'wp_unique_filename' )->alias(
			static function ( string $directory, string $name ) use ( $calls ) : string {
				++$calls->calls;
				$loops = 0;

				// The stub wrapper answers true for every path without an extension, so core would never leave this loop.
				while ( file_exists( $directory . '/' . $name ) ) {
					if ( ++$loops > 1000 ) {
						throw new \LogicException( 'wp_unique_filename() would loop forever on an s3:// path without an extension.' );
					}

					$name .= '-1';
				}

				return $name;
			}
		);

		return $calls;
	}

	public function test_a_key_without_an_extension_is_quarantined_without_core_choosing_a_name() : void {
		$main = 's3://bucket/uploads/2026/01/photo';
		FakeS3StreamWrapper::$objects['bucket/uploads/2026/01/photo'] = 'unsafe bytes';
		Functions\when( 'get_attached_file' )->justReturn( $main );
		$core = $this->stand_in_for_core();

		$result = Files\quarantine_attachment( self::ATTACHMENT_ID );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( 0, $core->calls, 'Neither wp_mkdir_p() nor wp_unique_filename() is called for an s3:// quarantine directory.' );
		$this->assertSame( 's3://private-bucket/quarantine/' . self::ATTACHMENT_ID, $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertSame( 'unsafe bytes', FakeS3StreamWrapper::$objects[ 'private-bucket/quarantine/' . self::ATTACHMENT_ID . '/photo' ] ?? null );
		$this->assertArrayNotHasKey( 'bucket/uploads/2026/01/photo', FakeS3StreamWrapper::$objects );

		$copies = $this->s3_calls( 'CopyObject' );
		$this->assertCount( 1, $copies );
		$this->assertSame( 'private', $copies[0]['ACL'] );
		$this->assertSame( 'quarantine/' . self::ATTACHMENT_ID . '/photo', $copies[0]['Key'] );
	}

	public function test_sites_with_the_same_attachment_id_and_file_name_keep_separate_copies() : void {
		$GLOBALS['hm_test_multisite'] = true;
		Functions\when( 'get_attached_file' )->alias( static fn() : string => 's3://bucket/uploads/sites/' . get_current_blog_id() . '/photo.jpg' );

		foreach ( [ 2, 3 ] as $blog_id ) {
			$GLOBALS['hm_test_blog_id'] = $blog_id;
			$this->meta                 = [];
			FakeS3StreamWrapper::$objects[ 'bucket/uploads/sites/' . $blog_id . '/photo.jpg' ] = 'unsafe bytes of site ' . $blog_id;

			$result = Files\quarantine_attachment( self::ATTACHMENT_ID );

			$this->assertTrue( $result['ok'], $result['detail'] );
			$this->assertSame( 's3://private-bucket/quarantine/sites/' . $blog_id . '/' . self::ATTACHMENT_ID, $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		}

		foreach ( [ 2, 3 ] as $blog_id ) {
			$this->assertSame( 'unsafe bytes of site ' . $blog_id, FakeS3StreamWrapper::$objects[ 'private-bucket/quarantine/sites/' . $blog_id . '/' . self::ATTACHMENT_ID . '/photo.jpg' ] ?? null );
		}

		$this->assertArrayNotHasKey( 'private-bucket/quarantine/' . self::ATTACHMENT_ID . '/photo.jpg', FakeS3StreamWrapper::$objects );
	}

	public function test_a_record_with_the_old_path_is_kept_on_multisite() : void {
		$GLOBALS['hm_test_multisite'] = true;
		$GLOBALS['hm_test_blog_id']   = 2;
		$old                          = 's3://private-bucket/quarantine/' . self::ATTACHMENT_ID;
		$this->meta                   = [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => $old ];
		FakeS3StreamWrapper::$objects[ 'private-bucket/quarantine/' . self::ATTACHMENT_ID . '/photo.jpg' ] = 'copy made earlier';
		Functions\when( 'get_attached_file' )->justReturn( 's3://bucket/uploads/photo.jpg' );

		$result = Files\quarantine_attachment( self::ATTACHMENT_ID );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( $old, $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertSame( 'copy made earlier', FakeS3StreamWrapper::$objects[ 'private-bucket/quarantine/' . self::ATTACHMENT_ID . '/photo.jpg' ] );
		$this->assertSame( [], $this->s3_calls( 'CopyObject' ) );
	}
}
