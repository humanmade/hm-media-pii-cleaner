<?php

namespace HM\MediaPiiCleaner\Tests;

use Aws\CommandInterface;
use Aws\Result;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Limits;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\FakeS3StreamWrapper;
use HM\MediaPiiCleaner\Tests\Stubs\S3Mock;

require_once __DIR__ . '/StorageBackendTestCase.php';
require_once __DIR__ . '/Stubs/S3Mock.php';

/**
 * `s3://` paths handled through S3 Uploads' S3 client, quarantined to a local
 * directory, which is the default setup.
 *
 * The matrix seeds and reads back whole buckets, so the mock handler answers
 * every command from a list of object bodies instead of from a queue. The
 * `s3://` stream wrapper shows the same bodies.
 */
class StorageBackendClientTest extends StorageBackendTestCase {

	use S3Mock;

	/**
	 * Errors to answer with, keyed by command name.
	 *
	 * @var array<string, \Throwable>
	 */
	private array $failures = [];

	/**
	 * Whether a delete answers success and leaves the object in place.
	 */
	private bool $keeps_deleted_objects = false;

	/**
	 * The handler queued for every command, which queues itself again.
	 *
	 * @var callable
	 */
	private $responder;

	protected function prepare_backend() : void {
		$this->failures              = [];
		$this->keeps_deleted_objects = false;
		$this->set_up_s3();
		$this->responder = function ( CommandInterface $command ) {
			$this->queue_s3( $this->responder );

			return $this->answer( $command );
		};
		$this->queue_s3( $this->responder );
		FakeS3StreamWrapper::register();
	}

	protected function release_backend() : void {
		FakeS3StreamWrapper::unregister();

		try {
			$this->assert_s3_commands_valid();
		} finally {
			$this->tear_down_s3();
		}
	}

	/**
	 * Answer a command from the object bodies, as a bucket would.
	 */
	private function answer( CommandInterface $command ) : Result|\Throwable {
		$name = $command->getName();
		$key  = $command['Bucket'] . '/' . $command['Key'];

		if ( isset( $this->failures[ $name ] ) ) {
			return $this->failures[ $name ];
		}

		$body = FakeS3StreamWrapper::$objects[ $key ] ?? null;

		switch ( $name ) {
			case 'HeadObject':
				return null === $body ? $this->s3_error( $name, 'NotFound', 404 ) : $this->s3_head( strlen( $body ) );
			case 'GetObject':
				if ( null !== $body && is_string( $command['@http']['sink'] ?? null ) ) {
					file_put_contents( $command['@http']['sink'], $body );
				}

				return null === $body ? $this->s3_error( $name, 'NoSuchKey', 404 ) : $this->s3_body( $body );
			case 'GetObjectAcl':
				return $this->s3_acl( 'private' );
			case 'PutObject':
				FakeS3StreamWrapper::$objects[ $key ] = (string) $command['Body'];

				return new Result( [] );
			case 'CopyObject':
				[ $source_bucket, $source_key ] = explode( '/', ltrim( $command['CopySource'], '/' ), 2 );
				$source_body                    = FakeS3StreamWrapper::$objects[ $source_bucket . '/' . rawurldecode( $source_key ) ] ?? null;

				if ( null === $source_body ) {
					return $this->s3_error( $name, 'NoSuchKey', 404 );
				}

				FakeS3StreamWrapper::$objects[ $key ] = $source_body;

				return new Result( [] );
			case 'DeleteObject':
				if ( ! $this->keeps_deleted_objects ) {
					unset( FakeS3StreamWrapper::$objects[ $key ] );
				}

				return new Result( [] );
		}

		throw new \LogicException( "Unexpected $name command." );
	}

	protected function path( string $name ) : string {
		return 's3://bucket/' . $name;
	}

	protected function seed( string $path, string $data ) : void {
		FakeS3StreamWrapper::$objects[ substr( $path, 5 ) ] = $data;
	}

	protected function body( string $path ) : ?string {
		return FakeS3StreamWrapper::$objects[ substr( $path, 5 ) ] ?? null;
	}

	/**
	 * Make every `headObject` request fail with a server error.
	 */
	private function make_unknown() : void {
		$this->failures['HeadObject'] = $this->s3_error( 'HeadObject', 'InternalError', 500 );
	}

	public function test_an_s3_path_is_client_backed() : void {
		$this->assertTrue( Storage\is_client_backed( $this->path( 'uploads/doc.pdf' ) ) );
	}

	/**
	 * The sample PNG with a text chunk after its header.
	 */
	private function png_with_text_chunk() : string {
		$png   = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/playground/sample-graphic.png' );
		$chunk = "Author\x00Jane Doe";

		return substr( $png, 0, 33 ) . pack( 'N', strlen( $chunk ) ) . 'tEXt' . $chunk . "\x00\x00\x00\x00" . substr( $png, 33 );
	}

	public function test_a_key_without_an_extension_is_read_at_its_real_size() : void {
		$path = $this->path( 'uploads/2026/01/photo' );
		$png  = $this->png_with_text_chunk();
		$this->seed( $path, $png );

		$this->assertSame( 0, filesize( $path ), 'The stream wrapper stats a key without an extension as an empty directory.' );
		$this->assertSame( strlen( $png ), Storage\size( $path ) );
		$this->s3_history->clear();
		Storage\flush_cache();

		$this->assertSame( $png, Limits\read_file( $path, 'image/png' ) );
		$this->assertSame( [ 'HeadObject' ], $this->s3_command_names(), 'The size comes from one HeadObject.' );
	}

	public function test_a_sanitizer_processes_a_key_without_an_extension() : void {
		$path = $this->path( 'uploads/2026/01/photo' );
		$png  = $this->png_with_text_chunk();
		$this->seed( $path, $png );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/png' );

		Images\sanitize_png_attachment( $this->attachment_id, [] );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ], $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] ?? '' );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
		$this->assertStringNotContainsString( 'Jane Doe', (string) $this->body( $path ) );
		$this->assertNotSame( $png, $this->body( $path ) );
	}

	public function test_the_size_is_unknown_when_the_object_cannot_be_measured() : void {
		$path = $this->path( 'uploads/2026/01/photo' );
		$this->seed( $path, 'bytes' );
		$this->make_unknown();

		$this->assertNull( Storage\size( $path ) );
		$this->assertNull( Storage\size( 's3://bucket' ) );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Unable to determine the attachment file size.' );
		Limits\assert_file_processable( $path, 'image/png' );
	}

	public function test_state_is_unknown_when_the_file_cannot_be_confirmed() : void {
		$path = $this->path( 'uploads/2026/01/state.pdf' );
		$this->seed( $path, 'bytes' );

		$this->make_unknown();

		$this->assertSame( 'unknown', Storage\state( $path ) );
	}

	public function test_a_pdf_is_flagged_with_a_generic_reason_when_the_file_cannot_be_confirmed() : void {
		$this->seed_attachment();
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		$this->make_unknown();

		$outcome = Pdf\sanitize_attachment( $this->attachment_id );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $outcome['status'] );
		$this->assertSame( 'Attachment file could not be read.', $outcome['reason'] );
	}

	public function test_quarantine_with_an_unknown_file_copies_and_deletes_nothing() : void {
		[ $main, $thumb ] = $this->seed_attachment();

		$this->make_unknown();

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertFalse( $result['ok'] );
		$this->assertMatchesRegularExpression( '/^Could not confirm the state of \d+ file\(s\); quarantine will be retried\.$/', $result['detail'] );
		$this->assertSame( [], $this->meta );
		$this->assertSame( [], $this->quarantined_files() );
		$this->unlock_files();
		$this->assertSame( 'unsafe bytes', $this->body( $main ) );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
	}

	public function test_quarantine_stops_at_a_delete_that_is_not_confirmed() : void {
		[ $main, $thumb ] = $this->seed_attachment();
		$this->keeps_deleted_objects = true;

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( $main, $result['detail'] );
		$this->assertSame( [], $this->meta );
		$this->assertCount( 1, $this->s3_calls( 'DeleteObject' ), 'No further file is deleted after the first one fails.' );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
	}

	public function test_quarantine_stops_when_a_copy_cannot_be_read() : void {
		[ $main, $thumb ] = $this->seed_attachment();
		$this->failures['GetObject'] = $this->s3_error( 'GetObject', 'InternalError', 500 );

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( [], $this->meta );
		$this->assertSame( [], $this->s3_calls( 'DeleteObject' ), 'Nothing is deleted without a verified copy.' );
		$this->assertSame( [], $this->quarantined_files() );
		$this->assertSame( 'unsafe bytes', $this->body( $main ) );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
	}

	public function test_a_delete_that_throws_is_still_checked_with_a_lookup() : void {
		$path = $this->path( 'uploads/doc.pdf' );
		$this->seed( $path, 'bytes' );
		$this->failures['DeleteObject'] = $this->s3_error( 'DeleteObject', 'AccessDenied', 403 );

		$this->assertFalse( Storage\delete( $path ) );
		$this->assertSame( 'bytes', $this->body( $path ) );
		$this->assertSame( [ 'DeleteObject', 'HeadObject' ], $this->s3_command_names() );
	}

	public function test_an_object_is_never_deleted_without_a_copy_when_the_quarantine_directory_cannot_be_created() : void {
		[ $main, $thumb ] = $this->seed_attachment();
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', $result['detail'] );
		$this->assertStringContainsString( 'private s3:// location', $result['detail'] );
		$this->assertStringNotContainsString( HM_MEDIA_PII_CLEANER_QUARANTINE_DIR, $result['detail'], 'The detail is visible to editors, so it does not name the quarantine directory.' );
		$this->assertSame( [], $this->s3_calls( 'DeleteObject' ) );
		$this->assertSame( [], $this->meta, 'No quarantine record is written.' );
		$this->assertSame( 'unsafe bytes', $this->body( $main ) );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
	}

	public function test_a_sanitizer_keeps_the_attachment_flagged_when_objects_cannot_be_quarantined() : void {
		[ $main, $thumb ] = $this->seed_attachment();
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		set_error_handler( static fn() : bool => true ); // The PDF parser warns about the unsafe bytes.

		try {
			$outcome = \HM\MediaPiiCleaner\Pdf\sanitize_attachment( $this->attachment_id );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $outcome['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
		$this->assertSame( [], $this->s3_calls( 'DeleteObject' ) );
		$this->assertSame( 'unsafe bytes', $this->body( $main ) );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
	}
}
