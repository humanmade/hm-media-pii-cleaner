<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\DirectoryStreamWrapper;

require_once __DIR__ . '/StorageStatBackedTestCase.php';
require_once __DIR__ . '/Stubs/DirectoryStreamWrapper.php';

/**
 * Any other stream wrapper, mapped to a temporary directory: stat-backed, and
 * written straight to the destination as the wrapper has no locking or rename.
 */
class StorageBackendGenericWrapperTest extends StorageStatBackedTestCase {

	private const SCHEME = 'hmpcdir';

	protected function prepare_backend() : void {
		DirectoryStreamWrapper::register( self::SCHEME, $this->scratch . '/bucket' );
	}

	protected function release_backend() : void {
		DirectoryStreamWrapper::unregister( self::SCHEME );
	}

	protected function path( string $name ) : string {
		return self::SCHEME . '://' . $name;
	}

	protected function seed( string $path, string $data ) : void {
		$this->write_real_file( DirectoryStreamWrapper::map( $path ), $data );
	}

	protected function body( string $path ) : ?string {
		return $this->read_real_file( DirectoryStreamWrapper::map( $path ) );
	}

	protected function make_unreadable( string $path ) : bool {
		return $this->lock_file( DirectoryStreamWrapper::map( $path ) );
	}

	public function test_a_stream_wrapper_path_is_stat_backed() : void {
		$this->assertFalse( Storage\is_local_path( $this->path( 'doc.pdf' ) ) );
		$this->assertFalse( Storage\is_client_backed( $this->path( 'doc.pdf' ) ) );
	}

	public function test_write_goes_straight_to_the_destination() : void {
		$path = $this->path( 'uploads/doc.pdf' );
		$this->seed( $path, 'original' );

		$this->assertTrue( Storage\write( $path, 'sanitized bytes' ) );

		$this->assertSame( [ 'doc.pdf' ], array_values( array_diff( scandir( dirname( DirectoryStreamWrapper::map( $path ) ) ), [ '.', '..' ] ) ) );
	}
}
