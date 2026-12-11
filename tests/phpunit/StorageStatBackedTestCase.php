<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Storage;

require_once __DIR__ . '/StorageBackendTestCase.php';

/**
 * Behaviour of the stat-backed backends, which trust `file_exists()`: a file
 * that exists but can't be read is present, and a directory can be an
 * attachment path.
 */
abstract class StorageStatBackedTestCase extends StorageBackendTestCase {

	/**
	 * Make a file that exists impossible to read.
	 *
	 * @return bool False when read permission isn't enforced, as for root.
	 */
	abstract protected function make_unreadable( string $path ) : bool;

	public function test_an_unreadable_file_is_present() : void {
		$path = $this->path( 'uploads/2026/01/state.pdf' );
		$this->seed( $path, 'bytes' );

		if ( ! $this->make_unreadable( $path ) ) {
			$this->markTestSkipped( 'File permissions are not enforced for root.' );
		}

		$this->assertSame( 'present', Storage\state( $path ) );
	}

	public function test_a_sanitizer_does_not_pass_an_unreadable_main_file() : void {
		[ $main ] = $this->seed_attachment();

		if ( ! $this->make_unreadable( $main ) ) {
			$this->markTestSkipped( 'File permissions are not enforced for root.' );
		}

		set_error_handler( static fn() : bool => true ); // Opening the file for the local copy warns when it can't be read.

		try {
			$outcome = Pdf\sanitize_attachment( $this->attachment_id, true );
		} finally {
			restore_error_handler();
		}

		// A local file is read where it is and flagged as unreadable. Any other file can't be copied, so it fails, which hides it like a flag and is retried.
		if ( Storage\is_local_path( $main ) ) {
			$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $outcome['status'] );
		} else {
			$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FAILED, $outcome['status'] );
			$this->assertSame( 'The PDF could not be downloaded for checking.', $outcome['reason'] );
		}
		$this->assertFalse( $outcome['ok'] );
	}

	public function test_quarantine_of_an_unreadable_file_renames_a_local_file_and_keeps_any_other() : void {
		[ $main, $thumb ] = $this->seed_attachment();

		if ( ! $this->make_unreadable( $main ) ) {
			$this->markTestSkipped( 'File permissions are not enforced for root.' );
		}

		set_error_handler( static fn() : bool => true ); // copy() warns when it can't open the file.

		try {
			$result = Files\quarantine_attachment( $this->attachment_id );
		} finally {
			restore_error_handler();
		}

		if ( Storage\is_local_path( $main ) ) {
			$this->assertTrue( $result['ok'], $result['detail'] );
			$this->assertSame( $this->quarantine_directory(), $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
			$this->assertNull( $this->body( $thumb ) );
			$this->assertEqualsCanonicalizing( [ 'doc.pdf', 'doc-150x150.jpg' ], $this->quarantined_files() );
			chmod( $this->quarantine_directory() . '/doc.pdf', 0600 ); // The rename keeps the file's permissions.
			$this->assertSame( 'unsafe bytes', file_get_contents( $this->quarantine_directory() . '/doc.pdf' ) );
			return;
		}

		// A copy needs read access, and a file on a stream wrapper can't be renamed into place.
		$this->assertFalse( $result['ok'] );
		$this->assertSame( [], $this->meta );
		$this->unlock_files();
		$this->assertSame( 'unsafe bytes', $this->body( $main ) );
	}

	public function test_a_delete_fallback_that_stopped_part_way_is_finished_by_the_next_run() : void {
		[ $main, $thumb ] = $this->seed_attachment();

		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		// An earlier run flagged the attachment and deleted the main file before it stopped.
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_FLAGGED;
		$this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] = 'Could not remove unsafe public file(s): ' . $thumb;
		$this->assertTrue( Storage\delete( $main ) );

		$outcome = $this->quietly( fn() => Pdf\sanitize_attachment( $this->attachment_id ) );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $outcome['status'] );
		$this->assertNull( $this->body( $thumb ) );
		$this->assertSame( 'deleted', $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertStringEndsWith( 'quarantine storage was unavailable.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
	}

	/**
	 * Seed an attachment whose main path is a directory holding two unrelated files, with one generated size beside it.
	 *
	 * @return string[] The directory path and the size path.
	 */
	private function seed_directory_attachment() : array {
		$directory = $this->path( 'uploads/2026/01' );
		$thumb     = $this->path( 'uploads/2026/doc-150x150.jpg' );
		$this->seed( $directory . '/unrelated.jpg', 'unrelated attachment' );
		$this->seed( $directory . '/other.pdf', 'another attachment' );
		$this->seed( $thumb, 'unsafe thumb' );

		Functions\when( 'get_attached_file' )->justReturn( $directory );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [ 'sizes' => [ [ 'file' => 'doc-150x150.jpg' ] ] ] );
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/png' );

		return [ $directory, $thumb ];
	}

	public function test_a_directory_is_flagged_but_never_quarantined() : void {
		[ $directory ] = $this->seed_directory_attachment();
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

		$this->quietly( fn() => Images\sanitize_png_attachment( $this->attachment_id, [] ) );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertStringContainsString( '1 path(s) that are not files were left in place.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		$this->assertSame( 'present', Storage\state( $directory ) );
		$this->assertSame( 'unrelated attachment', $this->body( $directory . '/unrelated.jpg' ) );
		$this->assertSame( 'another attachment', $this->body( $directory . '/other.pdf' ) );
		$this->assertSame( [], $this->quarantined_files() );
	}

	public function test_quarantine_moves_a_size_file_and_leaves_a_directory_in_place() : void {
		[ $directory, $thumb ] = $this->seed_directory_attachment();

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertStringContainsString( '1 path(s) that are not files were left in place.', $result['detail'] );
		$this->assertSame( $this->quarantine_directory(), $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertNull( $this->body( $thumb ) );
		$this->assertSame( [ 'doc-150x150.jpg' ], $this->quarantined_files() );
		$this->assertSame( 'unrelated attachment', $this->body( $directory . '/unrelated.jpg' ) );
		$this->assertSame( 'another attachment', $this->body( $directory . '/other.pdf' ) );
	}

	public function test_the_delete_fallback_removes_a_size_file_and_leaves_a_directory_in_place() : void {
		[ $directory, $thumb ] = $this->seed_directory_attachment();
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertStringContainsString( '1 path(s) that are not files were left in place.', $result['detail'] );
		$this->assertSame( 'deleted', $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertNull( $this->body( $thumb ) );
		$this->assertSame( 'unrelated attachment', $this->body( $directory . '/unrelated.jpg' ) );
		$this->assertSame( 'another attachment', $this->body( $directory . '/other.pdf' ) );
	}

	public function test_a_directory_is_not_removed_by_the_delete_fallback_when_called_directly() : void {
		[ $directory ] = $this->seed_directory_attachment();

		$result = Files\delete_unquarantinable_files( [ $directory ] );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( 'unrelated attachment', $this->body( $directory . '/unrelated.jpg' ) );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
	}
}
