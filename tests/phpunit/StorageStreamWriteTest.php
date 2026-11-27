<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\MemoryStreamWrapper;

require_once __DIR__ . '/Stubs/MemoryStreamWrapper.php';

/**
 * Writes to stream-wrapper paths such as `s3://`, which can't take LOCK_EX.
 */
class StorageStreamWriteTest extends TestCase {

	protected function setUp() : void {
		parent::setUp();
		MemoryStreamWrapper::register();
		Files\take_replaced_paths();
	}

	protected function tearDown() : void {
		Files\take_replaced_paths();
		parent::tearDown();
	}

	public function test_stream_wrapper_rejects_exclusive_locks() : void {
		$path = 'hmpcmem://bucket/lock.bin';

		// Proves the wrapper behaves like S3 Uploads, so the tests below mean something.
		$this->assertFalse( @file_put_contents( $path, 'data', LOCK_EX ) ); // phpcs:ignore
	}

	public function test_is_local_path() : void {
		$this->assertTrue( Storage\is_local_path( '/var/www/uploads/file.pdf' ) );
		$this->assertTrue( Storage\is_local_path( 'file:///var/www/uploads/file.pdf' ) );
		$this->assertFalse( Storage\is_local_path( 'hmpcmem://bucket/file.pdf' ) );
	}

	public function test_write_to_stream_path_replaces_the_object_without_a_temporary_key() : void {
		$path = 'hmpcmem://bucket/uploads/file.pdf';
		MemoryStreamWrapper::$objects[ $path ] = 'original';

		$this->assertTrue( Storage\write( $path, 'sanitized bytes' ) );

		$this->assertSame( [ $path => 'sanitized bytes' ], MemoryStreamWrapper::$objects );
	}

	public function test_successful_writes_are_recorded_and_taken_once() : void {
		$first  = 'hmpcmem://bucket/uploads/a.pdf';
		$second = 'hmpcmem://bucket/uploads/b.pdf';

		Storage\write( $first, 'a' );
		Storage\write( $second, 'b' );
		Storage\write( $first, 'a2' );

		$this->assertSame( [ $first, $second ], Files\take_replaced_paths() );
		$this->assertSame( [], Files\take_replaced_paths() );
	}

	public function test_failed_write_is_not_recorded() : void {
		$directory = sys_get_temp_dir() . '/hmpc-missing-' . wp_generate_uuid4();

		$this->assertFalse( Storage\write( $directory . '/file.bin', 'data' ) );
		$this->assertSame( [], Files\take_replaced_paths() );
	}

	public function test_local_write_is_recorded() : void {
		$directory = sys_get_temp_dir() . '/hmpc-local-' . wp_generate_uuid4();
		mkdir( $directory );
		$path = $directory . '/file.bin';

		try {
			$this->assertTrue( Storage\write( $path, 'local data' ) );
			$this->assertSame( [ $path ], Files\take_replaced_paths() );
		} finally {
			@unlink( $path );
			@rmdir( $directory );
		}
	}

	public function test_copy_to_stream_destination_copies_directly_and_verifies() : void {
		$source = tempnam( sys_get_temp_dir(), 'hmpc-copy-src-' );
		file_put_contents( $source, str_repeat( 'copy-data', 64 ) );
		$destination = 'hmpcmem://bucket/quarantine/file.bin';

		try {
			$this->assertTrue( Storage\copy_private( $source, $destination ) );
			$this->assertSame( [ $destination => file_get_contents( $source ) ], MemoryStreamWrapper::$objects );
		} finally {
			@unlink( $source );
		}
	}
}
