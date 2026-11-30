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

	/**
	 * A readable stream over some bytes.
	 *
	 * @return resource
	 */
	private function stream_of( string $bytes ) {
		$stream = fopen( 'php://memory', 'w+b' );
		fwrite( $stream, $bytes );
		rewind( $stream );

		return $stream;
	}

	public function test_a_stream_is_written_to_a_local_file_that_only_the_owner_can_read() : void {
		$directory = sys_get_temp_dir() . '/hmpc-stream-' . wp_generate_uuid4();
		mkdir( $directory );
		$bytes = random_bytes( 2 * 1024 * 1024 + 7 );

		try {
			$this->assertTrue( Storage\default_handler()->write_private_from( $directory . '/copy.bin', $this->stream_of( $bytes ), strlen( $bytes ) ) );

			$this->assertSame( $bytes, file_get_contents( $directory . '/copy.bin' ) );
			$this->assertSame( 0600, fileperms( $directory . '/copy.bin' ) & 0777 );
			$this->assertSame( [ 'copy.bin' ], array_values( array_diff( scandir( $directory ), [ '.', '..' ] ) ), 'No temporary file is left behind.' );
			$this->assertSame( [], Files\take_replaced_paths(), 'A copy is not a replacement.' );
		} finally {
			array_map( 'unlink', glob( $directory . '/{,.}*[!.]', GLOB_BRACE ) ?: [] );
			rmdir( $directory );
		}
	}

	public function test_a_stream_of_another_size_than_expected_leaves_nothing_at_a_local_destination() : void {
		$directory = sys_get_temp_dir() . '/hmpc-stream-' . wp_generate_uuid4();
		mkdir( $directory );

		try {
			$this->assertFalse( Storage\default_handler()->write_private_from( $directory . '/short.bin', $this->stream_of( 'abcde' ), 6 ), 'A short stream fails.' );
			$this->assertFalse( Storage\default_handler()->write_private_from( $directory . '/long.bin', $this->stream_of( 'abcdefg' ), 6 ), 'A long stream fails.' );

			$this->assertSame( [], array_values( array_diff( scandir( $directory ), [ '.', '..' ] ) ) );
		} finally {
			array_map( 'unlink', glob( $directory . '/{,.}*[!.]', GLOB_BRACE ) ?: [] );
			rmdir( $directory );
		}
	}

	public function test_a_stream_is_written_straight_to_a_stream_destination_and_a_bad_size_leaves_nothing() : void {
		$destination = 'hmpcmem://bucket/quarantine/stream.bin';

		$this->assertTrue( Storage\default_handler()->write_private_from( $destination, $this->stream_of( 'abcdef' ), 6 ) );
		$this->assertSame( [ $destination => 'abcdef' ], MemoryStreamWrapper::$objects );

		$this->assertFalse( Storage\default_handler()->write_private_from( $destination . '2', $this->stream_of( 'abcde' ), 6 ) );
		$this->assertSame( [ $destination => 'abcdef' ], MemoryStreamWrapper::$objects, 'The failed write is removed.' );
	}

	public function test_a_stream_is_not_written_into_a_missing_local_directory() : void {
		$directory = sys_get_temp_dir() . '/hmpc-missing-' . wp_generate_uuid4();

		$this->assertFalse( Storage\default_handler()->write_private_from( $directory . '/file.bin', $this->stream_of( 'abc' ), 3 ) );
		$this->assertDirectoryDoesNotExist( $directory );
	}

	public function test_open_read_gives_a_stream_for_a_file_that_exists_and_null_for_one_that_does_not() : void {
		$path = tempnam( sys_get_temp_dir(), 'hmpc-open-read-' );
		file_put_contents( $path, 'bytes' );

		try {
			$stream = Storage\default_handler()->open_read( $path );

			$this->assertIsResource( $stream );
			$this->assertSame( 'bytes', stream_get_contents( $stream ) );
			fclose( $stream );
			$this->assertNull( Storage\default_handler()->open_read( $path . '-absent' ) );
			$this->assertNull( Storage\default_handler()->size( $path . '-absent' ) );
		} finally {
			@unlink( $path );
		}
	}
}
