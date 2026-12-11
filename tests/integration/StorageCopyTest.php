<?php

namespace HM\MediaPiiCleaner\Tests\Integration;

use Brain\Monkey\Filters;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Storage\Handler;
use HM\MediaPiiCleaner\Tests\Stubs\DirectoryStreamWrapper;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/IntegrationTestCase.php';
require_once dirname( __DIR__ ) . '/phpunit/Stubs/DirectoryStreamWrapper.php';

/**
 * `Storage\copy_private()` from a real bucket into the same bucket, into a
 * local directory and into a made-up `hmpcx://` storage, and from those into the
 * bucket.
 */
class StorageCopyTest extends IntegrationTestCase {

	private string $directory = '';

	protected function setUp() : void {
		parent::setUp();
		$this->directory = sys_get_temp_dir() . '/hmpc-integration-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->directory, 0777, true );
	}

	protected function tearDown() : void {
		DirectoryStreamWrapper::unregister( 'hmpcx' );

		foreach ( $this->local_files() as $file ) {
			unlink( $this->directory . '/' . $file );
		}

		if ( is_dir( $this->directory ) ) {
			rmdir( $this->directory );
		}

		parent::tearDown();
	}

	/**
	 * Names of the files in the local directory, hidden ones included.
	 *
	 * @return string[]
	 */
	private function local_files() : array {
		return is_dir( $this->directory ) ? array_values( array_diff( scandir( $this->directory ), [ '.', '..' ] ) ) : [];
	}

	public static function keys() : array {
		return [
			'plain'              => [ 'uploads/2026/01/report.pdf', 'quarantine/7/report.pdf' ],
			'slashes and spaces' => [ 'uploads/2026/01/annual report/final copy (1).pdf', 'quarantine/7/annual report/final copy (1).pdf' ],
		];
	}

	#[DataProvider( 'keys' )]
	public function test_a_copy_within_the_store_is_one_server_side_request_and_private( string $source, string $destination ) : void {
		$body = random_bytes( 3000 );
		$this->seed(
			$source,
			$body,
			[
				'ACL'         => 'public-read',
				'ContentType' => 'application/pdf',
				'Metadata'    => [ 'origin' => 'upload' ],
			]
		);
		$this->assertContains( $this->group_read_grant( 'AllUsers' ), $this->grants( $source ) );

		$this->assertTrue( Storage\copy_private( $this->url( $source ), $this->url( $destination ) ) );

		$names = $this->command_names();
		$this->assertSame( 1, count( array_keys( $names, 'CopyObject', true ) ), 'The object is copied with one CopyObject.' );
		$this->assertSame( 0, count( array_keys( $names, 'PutObject', true ) ), 'Objects are copied on the server; PHP only reads them to verify the copy.' );
		$this->assertSame( 2, count( array_keys( $names, 'GetObject', true ) ), 'The source and the copy are each read once to verify the copy.' );
		$this->assertSame( 'private', $this->calls( 'CopyObject' )[0][0]['ACL'] );
		$this->assert_no_acl_and_grants_together();

		$copy = $this->s3->headObject(
			[
				'Bucket' => $this->bucket,
				'Key'    => $destination,
			]
		);
		$this->assertSame( strlen( $body ), (int) $copy['ContentLength'] );
		$this->assertSame( 'application/pdf', $copy['ContentType'] );
		$this->assertSame( [ 'origin' => 'upload' ], $copy['Metadata'] );
		$this->assertSame( hash( 'sha256', $body ), hash( 'sha256', $this->body( $destination ) ) );

		$grants = $this->grants( $destination );
		$this->assertSame( [], array_filter( $grants, static fn( string $grant ) : bool => str_starts_with( $grant, 'Group|' ) ), 'The copy has no group grants.' );
		$this->assertCount( 1, $grants, 'Only the owner can read the copy.' );
		$this->assertStringEndsWith( '|FULL_CONTROL', $grants[0] );

		$this->assertContains( $this->group_read_grant( 'AllUsers' ), $this->grants( $source ), 'The source stays as it was.' );
	}

	public function test_a_copy_of_a_missing_object_fails_and_creates_nothing() : void {
		$this->assertFalse( Storage\copy_private( $this->url( 'uploads/absent.pdf' ), $this->url( 'quarantine/absent.pdf' ) ) );
		$this->assertNull( $this->body( 'quarantine/absent.pdf' ) );
	}

	public function test_a_copy_to_a_local_directory_is_streamed_and_leaves_no_temporary_file() : void {
		$body = random_bytes( 2_500_000 );
		$key  = 'uploads/2026/01/annual report/big file.pdf';
		$this->seed( $key, $body, [ 'ACL' => 'public-read' ] );

		$this->assertTrue( Storage\copy_private( $this->url( $key ), $this->directory . '/copy.pdf' ) );

		$this->assertSame( [ 'HeadObject', 'GetObject' ], $this->command_names(), 'The object is sized, read once and never written.' );
		$this->assertSame( strlen( $body ), filesize( $this->directory . '/copy.pdf' ) );
		$this->assertSame( hash( 'sha256', $body ), hash_file( 'sha256', $this->directory . '/copy.pdf' ) );
		$this->assertSame( [ 'copy.pdf' ], $this->local_files(), 'No temporary file is left behind.' );
	}

	public function test_a_failed_copy_to_a_local_directory_leaves_nothing_behind() : void {
		$this->assertFalse( Storage\copy_private( $this->url( 'uploads/absent.pdf' ), $this->directory . '/absent.pdf' ) );
		$this->assertSame( [], $this->local_files() );
	}

	/**
	 * Make `hmpcx://` a storage of its own, backed by the local directory, with its own handler.
	 *
	 * @param int $size_offset Bytes the handler adds to every size it reports.
	 */
	private function use_custom_storage( int $size_offset = 0 ) : void {
		DirectoryStreamWrapper::register( 'hmpcx', $this->directory );

		$custom = new class( $size_offset ) extends Handler {
			public function __construct( private int $size_offset ) {}

			public function supports( string $path ) : bool {
				return str_starts_with( $path, 'hmpcx://' );
			}

			public function size( string $path ) : ?int {
				$size = parent::size( $path );

				return null === $size ? null : $size + $this->size_offset;
			}
		};

		Filters\expectApplied( 'hm_media_pii_cleaner_storage_handlers' )->andReturnUsing(
			static fn( array $defaults ) : array => array_merge( [ $custom ], $defaults )
		);
	}

	/**
	 * Fail unless the commands sent are one PUT and a read-back of the object, and the PUT carried the whole body and was private.
	 */
	private function assert_one_private_put( string $key, string $body ) : void {
		$this->assertSame( [ 'PutObject', 'HeadObject', 'GetObject' ], $this->command_names(), 'One PUT, then a size check and a read.' );
		$this->assertSame( 'private', $this->calls( 'PutObject' )[0][0]['ACL'] );
		$this->assertSame( (string) strlen( $body ), $this->calls( 'PutObject' )[0][1]->getHeaderLine( 'Content-Length' ), 'The PUT is never an empty object.' );
		$this->assert_no_acl_and_grants_together();

		$this->assertSame( hash( 'sha256', $body ), hash( 'sha256', (string) $this->body( $key ) ) );

		$grants = $this->grants( $key );
		$this->assertSame( [], array_filter( $grants, static fn( string $grant ) : bool => str_starts_with( $grant, 'Group|' ) ), 'The object has no group grants.' );
		$this->assertCount( 1, $grants, 'Only the owner can read the object.' );
	}

	public function test_a_copy_from_a_custom_handlers_storage_into_the_bucket_is_one_private_put() : void {
		$this->use_custom_storage();
		$body = random_bytes( 2_500_000 );
		file_put_contents( $this->directory . '/doc.pdf', $body );

		$this->assertTrue( Storage\copy_private( 'hmpcx://doc.pdf', $this->url( 'quarantine/7/doc.pdf' ) ) );

		$this->assert_one_private_put( 'quarantine/7/doc.pdf', $body );
	}

	public function test_a_copy_from_a_local_file_into_the_bucket_is_one_private_put() : void {
		$body = random_bytes( 3000 );
		file_put_contents( $this->directory . '/local.pdf', $body );

		$this->assertTrue( Storage\copy_private( $this->directory . '/local.pdf', $this->url( 'quarantine/7/annual report/local copy.pdf' ) ) );

		$this->assert_one_private_put( 'quarantine/7/annual report/local copy.pdf', $body );
	}

	public function test_a_copy_from_the_bucket_into_a_custom_handlers_storage_is_read_through_the_client() : void {
		$this->use_custom_storage();
		$body = random_bytes( 2_500_000 );
		$key  = 'uploads/2026/01/annual report/big file.pdf';
		$this->seed( $key, $body, [ 'ACL' => 'public-read' ] );

		$this->assertTrue( Storage\copy_private( $this->url( $key ), 'hmpcx://copy.pdf' ) );

		$this->assertSame( [ 'HeadObject', 'GetObject' ], $this->command_names(), 'The object is sized and read once, and never written.' );
		$this->assertSame( hash( 'sha256', $body ), hash_file( 'sha256', $this->directory . '/copy.pdf' ) );
		$this->assertSame( [ 'copy.pdf' ], $this->local_files() );
	}

	public static function wrong_sizes() : array {
		return [
			'a stream shorter than the size' => [ 1 ],
			'a stream longer than the size'  => [ -1 ],
		];
	}

	#[DataProvider( 'wrong_sizes' )]
	public function test_a_copy_of_a_stream_that_is_not_the_reported_size_sends_nothing_to_the_bucket( int $offset ) : void {
		$this->use_custom_storage( $offset );
		file_put_contents( $this->directory . '/doc.pdf', random_bytes( 3000 ) );

		$this->assertFalse( Storage\copy_private( 'hmpcx://doc.pdf', $this->url( 'quarantine/7/doc.pdf' ) ) );

		$this->assertNotContains( 'PutObject', $this->command_names() );
		$this->assertNull( $this->body( 'quarantine/7/doc.pdf' ) );
		$this->assertSame( 404, $this->head_status( 'quarantine/7/doc.pdf' ) );
	}

	#[DataProvider( 'wrong_sizes' )]
	public function test_a_move_of_a_stream_that_is_not_the_reported_size_keeps_the_source( int $offset ) : void {
		$this->use_custom_storage( $offset );
		$body = random_bytes( 3000 );
		file_put_contents( $this->directory . '/doc.pdf', $body );

		$this->assertFalse( Storage\move_private( 'hmpcx://doc.pdf', $this->url( 'quarantine/7/doc.pdf' ) ) );

		$this->assertSame( $body, file_get_contents( $this->directory . '/doc.pdf' ), 'The source stays in place.' );
		$this->assertNull( $this->body( 'quarantine/7/doc.pdf' ) );
	}

	public function test_a_move_from_a_custom_handlers_storage_into_the_bucket_removes_the_source_after_the_copy() : void {
		$this->use_custom_storage();
		$body = random_bytes( 4096 );
		file_put_contents( $this->directory . '/doc.pdf', $body );

		$this->assertTrue( Storage\move_private( 'hmpcx://doc.pdf', $this->url( 'quarantine/7/doc.pdf' ) ) );

		$this->assertSame( [], $this->local_files() );
		$this->assertSame( hash( 'sha256', $body ), hash( 'sha256', (string) $this->body( 'quarantine/7/doc.pdf' ) ) );
	}
}
