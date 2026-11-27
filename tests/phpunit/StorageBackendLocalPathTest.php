<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Storage;

require_once __DIR__ . '/StorageBackendTestCase.php';

/**
 * Plain local paths: stat-backed, written through a temporary file and a rename.
 */
class StorageBackendLocalPathTest extends StorageBackendTestCase {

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

	protected function make_unknown( string $path ) : bool {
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
}
