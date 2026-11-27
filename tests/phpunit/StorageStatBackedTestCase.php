<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Storage;

require_once __DIR__ . '/StorageBackendTestCase.php';

/**
 * Behaviour of the stat-backed backends, which trust `file_exists()`: a file
 * that exists but can't be read is present.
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

	public function test_a_sanitizer_flags_an_unreadable_main_file() : void {
		[ $main ] = $this->seed_attachment();

		if ( ! $this->make_unreadable( $main ) ) {
			$this->markTestSkipped( 'File permissions are not enforced for root.' );
		}

		set_error_handler( static fn() : bool => true ); // The PDF parser warns when it can't open the file.

		try {
			$outcome = Pdf\sanitize_attachment( $this->attachment_id, true );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $outcome['status'] );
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
}
