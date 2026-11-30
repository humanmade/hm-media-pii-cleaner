<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\MemoryStreamWrapper;
use HM\MediaPiiCleaner\Tests\Stubs\S3Mock;
use Aws\Result;

require_once __DIR__ . '/Stubs/S3Mock.php';
require_once __DIR__ . '/Stubs/MemoryStreamWrapper.php';

/**
 * Deleting `s3://` files goes through the S3 client and is confirmed with a
 * `headObject` request, as the stream wrapper's stat returns false for errors
 * too and its unlink() swallows failures.
 */
class RemoteDeletionTest extends TestCase {

	use S3Mock;

	private const FIRST  = 's3://bucket/uploads/2026/01/doc.pdf';
	private const SECOND = 's3://bucket/uploads/2026/01/doc-150x150.jpg';

	/**
	 * Post meta written during a test.
	 *
	 * @var array<string, string>
	 */
	private array $meta = [];

	protected function setUp() : void {
		parent::setUp();
		$this->set_up_s3();
		$this->meta = [];
		// A registered `s3://` wrapper that would stat and unlink without reaching the bucket.
		stream_wrapper_register( 's3', MemoryStreamWrapper::class );
		MemoryStreamWrapper::$objects = [
			self::FIRST  => 'unsafe bytes',
			self::SECOND => 'unsafe thumb',
		];
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $attachment_id, string $key, string $value ) : void {
				$this->meta[ $key ] = $value;
			}
		);
	}

	protected function tearDown() : void {
		stream_wrapper_unregister( 's3' );
		MemoryStreamWrapper::$objects = [];
		try {
			$this->assert_s3_queue_used();
		} finally {
			$this->tear_down_s3();
			parent::tearDown();
		}
	}

	/**
	 * Queue the answers for a delete that is confirmed: the delete, then a 404.
	 *
	 * @return array<int, Result|\Throwable>
	 */
	private function confirmed_delete() : array {
		return [ new Result( [] ), $this->s3_error( 'HeadObject', 'NotFound', 404 ) ];
	}

	public function test_delete_goes_through_the_client_not_the_stream_wrapper() : void {
		$this->queue_s3( ...$this->confirmed_delete() );

		$this->assertTrue( Storage\delete( self::FIRST ) );

		$this->assertSame( [ [ 'Bucket' => 'bucket', 'Key' => 'uploads/2026/01/doc.pdf' ] ], $this->s3_calls( 'DeleteObject' ) );
		$this->assertSame( [ 'DeleteObject', 'HeadObject' ], $this->s3_command_names() );
		$this->assertArrayHasKey( self::FIRST, MemoryStreamWrapper::$objects, 'The wrapper is never asked to unlink.' );
	}

	public function test_a_delete_that_reports_success_but_leaves_the_object_is_not_confirmed() : void {
		$this->queue_s3( new Result( [] ), $this->s3_head( 12 ) );

		$this->assertFalse( Storage\delete( self::FIRST ) );
	}

	public function test_a_delete_is_not_confirmed_while_the_lookup_errors() : void {
		$this->queue_s3( new Result( [] ), $this->s3_error( 'HeadObject', 'InternalError', 500 ) );

		$this->assertFalse( Storage\delete( self::FIRST ) );
	}

	public function test_a_confirmed_deletion_is_recorded() : void {
		$this->queue_s3(
			$this->s3_head( 12 ),
			...$this->confirmed_delete(),
			...[ $this->s3_head( 12 ), ...$this->confirmed_delete() ]
		);

		$result = Files\delete_unquarantinable_files( [ self::FIRST, self::SECOND ], 40 );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'deleted', $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertCount( 2, $this->s3_calls( 'DeleteObject' ) );
	}

	public function test_a_delete_that_silently_fails_is_not_recorded() : void {
		$this->queue_s3( $this->s3_head( 12 ), new Result( [] ), $this->s3_head( 12 ) );

		$result = Files\delete_unquarantinable_files( [ self::FIRST ], 41 );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( self::FIRST, $result['detail'] );
		$this->assertSame( [], $this->meta );
	}

	public function test_an_unknown_file_is_not_deleted_and_nothing_is_recorded() : void {
		$this->queue_s3(
			$this->s3_error( 'HeadObject', 'InternalError', 500 ),
			$this->s3_error( 'HeadObject', 'InternalError', 500 )
		);

		$result = Files\delete_unquarantinable_files( [ self::FIRST, self::SECOND ], 43 );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( [], $this->meta );
		$this->assertSame( [ 'HeadObject', 'HeadObject' ], $this->s3_command_names(), 'Nothing is deleted.' );
	}

	public function test_a_path_already_missing_is_skipped_without_a_delete() : void {
		$this->queue_s3(
			$this->s3_head( 12 ),
			...$this->confirmed_delete(),
			...[ $this->s3_error( 'HeadObject', 'NotFound', 404 ) ]
		);

		$result = Files\delete_unquarantinable_files( [ self::FIRST, self::SECOND ], 44 );

		$this->assertTrue( $result['ok'] );
		$this->assertCount( 1, $this->s3_calls( 'DeleteObject' ) );
		$this->assertSame( 'deleted', $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
	}

	public function test_pdf_previews_are_removed_only_when_confirmed_missing() : void {
		Functions\when( 'get_attached_file' )->justReturn( self::FIRST );
		$metadata = [ 'sizes' => [ 'full' => [ 'file' => 'doc-150x150.jpg', 'mime-type' => 'image/jpeg' ] ] ];

		// The object is still there after the delete.
		$this->queue_s3( $this->s3_head( 12 ), new Result( [] ), $this->s3_head( 12 ) );
		$this->assertFalse( Images\remove_pdf_preview_images( 47, $metadata ) );
		Storage\flush_cache();

		// The lookups error, so the file is never confirmed gone.
		$this->queue_s3(
			$this->s3_error( 'HeadObject', 'InternalError', 500 ),
			new Result( [] ),
			$this->s3_error( 'HeadObject', 'InternalError', 500 )
		);
		$this->assertFalse( Images\remove_pdf_preview_images( 47, $metadata ) );
		Storage\flush_cache();

		$this->queue_s3( $this->s3_head( 12 ), ...$this->confirmed_delete() );
		$this->assertTrue( Images\remove_pdf_preview_images( 47, $metadata ) );
		Storage\flush_cache();

		$this->queue_s3( $this->s3_error( 'HeadObject', 'NotFound', 404 ) );
		$this->assertTrue( Images\remove_pdf_preview_images( 47, $metadata ), 'A preview that is already missing counts as removed.' );
	}

	public function test_residual_jpeg_check_skips_missing_files_and_flags_unconfirmed_ones() : void {
		Functions\when( 'get_attached_file' )->justReturn( self::FIRST );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		$this->queue_s3(
			$this->s3_error( 'HeadObject', 'NotFound', 404 ),
			$this->s3_error( 'HeadObject', 'AccessDenied', 403 )
		);

		$this->assertNull( Images\find_residual_jpeg_metadata( 48 ) );
		Storage\flush_cache();

		$this->assertStringContainsString( self::FIRST, (string) Images\find_residual_jpeg_metadata( 48 ) );
	}
}
