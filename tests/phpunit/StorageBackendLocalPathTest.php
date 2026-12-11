<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Status;
use HM\MediaPiiCleaner\Storage;

require_once __DIR__ . '/StorageStatBackedTestCase.php';

/**
 * Plain local paths: stat-backed, written through a temporary file and a rename.
 */
class StorageBackendLocalPathTest extends StorageStatBackedTestCase {

	protected function prepare_backend() : void {}

	protected function release_backend() : void {}

	protected function path( string $name ) : string {
		return $this->scratch . '/public/' . $name;
	}

	protected function seed( string $path, string $data ) : void {
		$this->write_real_file( $path, $data );
	}

	protected function body( string $path ) : ?string {
		return $this->read_real_file( $path );
	}

	protected function make_unreadable( string $path ) : bool {
		return $this->lock_file( $path );
	}

	public function test_a_local_path_is_stat_backed() : void {
		$this->assertTrue( Storage\is_local_path( $this->path( 'doc.pdf' ) ) );
		$this->assertFalse( Storage\is_client_backed( $this->path( 'doc.pdf' ) ) );
	}

	public function test_write_leaves_no_temporary_file_behind() : void {
		$path = $this->path( 'uploads/doc.pdf' );
		$this->seed( $path, 'original' );

		$this->assertTrue( Storage\write( $path, 'sanitized bytes' ) );

		$this->assertSame( [], glob( dirname( $path ) . '/.hm-media-pii-cleaner-*.tmp' ) );
	}

	public function test_write_to_a_missing_directory_fails_and_is_not_recorded() : void {
		$this->assertFalse( Storage\write( $this->path( 'absent-directory/doc.pdf' ), 'data' ) );
		$this->assertSame( [], \HM\MediaPiiCleaner\Files\take_replaced_paths() );
	}

	public function test_an_unreadable_file_that_cannot_be_renamed_or_copied_is_kept_and_retried() : void {
		[ $main, $thumb ] = $this->seed_attachment();

		if ( ! $this->make_unreadable( $main ) ) {
			$this->markTestSkipped( 'File permissions are not enforced for root.' );
		}

		// A directory that can't be written to blocks the rename and the delete.
		$directory = dirname( $main );
		chmod( $directory, 0500 );

		set_error_handler( static fn() : bool => true ); // rename() warns when it fails.

		try {
			$result = \HM\MediaPiiCleaner\Files\quarantine_attachment( $this->attachment_id );
		} finally {
			restore_error_handler();
			chmod( $directory, 0700 );
		}

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( $main, $result['detail'] );
		$this->assertSame( [], $this->meta );
		$this->assertSame( [], $this->quarantined_files() );
		$this->assertTrue( is_file( $main ) );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
	}

	public function test_a_held_back_empty_file_is_never_deleted_when_the_quarantine_directory_is_unavailable() : void {
		[ $main, $thumb ] = $this->seed_attachment();
		$this->seed( $thumb, '' );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn(
			[
				'sizes' => [
					[
						'file'     => 'doc-150x150.jpg',
						'filesize' => 5000,
					],
				],
			]
		);

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'The file doc-150x150.jpg is empty, but its recorded size is 5000 bytes.', $result['detail'] );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta, 'No deleted record is written.' );
		$this->assertNull( $this->body( $main ), 'The other file is deleted without a copy.' );
		$this->assertSame( '', $this->body( $thumb ), 'The empty file is left in place.' );
	}

	public function test_a_second_run_adds_the_restore_sentence_once_and_writes_no_record() : void {
		[ $main, $thumb ] = $this->seed_attachment();
		$this->seed( $thumb, '' );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn(
			[
				'sizes' => [
					[
						'file'     => 'doc-150x150.jpg',
						'filesize' => 5000,
					],
				],
			]
		);
		$status = HM_MEDIA_PII_CLEANER_STATUS_FLAGGED;

		Status\resume_quarantine( $this->attachment_id, $status );
		Status\resume_quarantine( $this->attachment_id, $status );

		$detail = $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] ?? '';
		$this->assertSame( 1, substr_count( $detail, 'The file doc-150x150.jpg is empty, but its recorded size is 5000 bytes. Restore it from a backup.' ) );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
		$this->assertNull( $this->body( $main ) );
		$this->assertSame( '', $this->body( $thumb ) );
	}
}
