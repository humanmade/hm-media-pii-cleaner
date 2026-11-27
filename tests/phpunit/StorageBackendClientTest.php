<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\FakeS3Client;
use HM\MediaPiiCleaner\Tests\Stubs\FakeS3Exception;
use HM\MediaPiiCleaner\Tests\Stubs\FakeS3StreamWrapper;

require_once __DIR__ . '/StorageBackendTestCase.php';
require_once __DIR__ . '/Stubs/S3UploadsPlugin.php';

/**
 * `s3://` paths handled through S3 Uploads' S3 client, quarantined to a local
 * directory, which is the default setup.
 */
class StorageBackendClientTest extends StorageBackendTestCase {

	private FakeS3Client $s3;

	protected function prepare_backend() : void {
		FakeS3Client::reset();
		$this->s3 = FakeS3Client::instance();
		FakeS3StreamWrapper::register();
	}

	protected function release_backend() : void {
		FakeS3StreamWrapper::unregister();
		FakeS3Client::reset();
	}

	protected function path( string $name ) : string {
		return 's3://bucket/' . $name;
	}

	protected function seed( string $path, string $data ) : void {
		[ $bucket, $key ] = Storage\parse_s3_path( $path );
		$this->s3->seed( $bucket, $key, $data );
	}

	protected function body( string $path ) : ?string {
		[ $bucket, $key ] = Storage\parse_s3_path( $path );

		return $this->s3->objects[ "$bucket/$key" ]['Body'] ?? null;
	}

	protected function make_unknown( string $path ) : bool {
		$this->s3->failures['headObject'] = new FakeS3Exception( 'InternalError', 500 );

		return true;
	}

	protected function restore_unknown() : void {
		unset( $this->s3->failures['headObject'] );
	}

	public function test_an_s3_path_is_client_backed() : void {
		$this->assertTrue( Storage\is_client_backed( $this->path( 'uploads/doc.pdf' ) ) );
	}

	public function test_quarantine_stops_at_a_delete_that_is_not_confirmed() : void {
		[ $main, $thumb ] = $this->seed_attachment();
		$this->s3->keeps_deleted_objects = true;

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( $main, $result['detail'] );
		$this->assertSame( [], $this->meta );
		$this->assertCount( 1, $this->s3->calls_to( 'deleteObject' ), 'No further file is deleted after the first one fails.' );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
	}

	public function test_quarantine_stops_when_a_copy_cannot_be_read() : void {
		[ $main, $thumb ] = $this->seed_attachment();
		// The wrapper can't open the source while getObject fails.
		$this->s3->failures['getObject'] = new FakeS3Exception( 'InternalError', 500 );

		// copy() warns when the wrapper can't open the source.
		set_error_handler( static fn() : bool => true );

		try {
			$result = Files\quarantine_attachment( $this->attachment_id );
		} finally {
			restore_error_handler();
		}

		$this->assertFalse( $result['ok'] );
		$this->assertSame( [], $this->meta );
		$this->assertSame( [], $this->s3->calls_to( 'deleteObject' ), 'Nothing is deleted without a verified copy.' );
		$this->assertSame( 'unsafe bytes', $this->body( $main ) );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
	}

	public function test_a_delete_that_throws_is_still_checked_with_a_lookup() : void {
		$path = $this->path( 'uploads/doc.pdf' );
		$this->seed( $path, 'bytes' );
		$this->s3->failures['deleteObject'] = new FakeS3Exception( 'AccessDenied', 403 );

		$this->assertFalse( Storage\delete( $path ) );
		$this->assertSame( 'bytes', $this->body( $path ) );
	}
}
