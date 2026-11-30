<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Dispatcher;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Limits;
use HM\MediaPiiCleaner\Tests\Stubs\MemoryStreamWrapper;

require_once __DIR__ . '/Stubs/MemoryStreamWrapper.php';

/**
 * Tests for resource budgeting and capped file access.
 */
class ResourceLimitsTest extends TestCase {

	public function test_parses_php_ini_byte_values() : void {
		$this->assertSame( -1, Limits\parse_ini_bytes( '-1' ) );
		$this->assertSame( 512 * 1024, Limits\parse_ini_bytes( '512K' ) );
		$this->assertSame( 128 * 1024 * 1024, Limits\parse_ini_bytes( '128M' ) );
		$this->assertSame( 2 * 1024 * 1024 * 1024, Limits\parse_ini_bytes( '2G' ) );
	}

	public function test_effective_limit_reserves_memory_for_parser_copies() : void {
		$memory_limit = 128 * 1024 * 1024;
		$memory_usage = 16 * 1024 * 1024;

		$this->assertSame(
			24 * 1024 * 1024,
			Limits\processing_limit_for_mime( 'image/jpeg', $memory_limit, $memory_usage )
		);
		$this->assertSame(
			32 * 1024 * 1024,
			Limits\processing_limit_for_mime( HM_MEDIA_PII_CLEANER_PDF_MIME, $memory_limit, $memory_usage )
		);
	}

	public function test_a_payload_is_checked_against_the_budget_it_is_given() : void {
		Limits\assert_data_processable( str_repeat( 'x', 1024 ), HM_MEDIA_PII_CLEANER_PDF_MIME, 1024 );

		$this->expectException( Limits\Too_Large_Exception::class );

		Limits\assert_data_processable( str_repeat( 'x', 1025 ), HM_MEDIA_PII_CLEANER_PDF_MIME, 1024 );
	}

	public function test_a_pdf_with_many_objects_needs_memory_for_each_object() : void {
		$mib        = 1024 * 1024;
		$per_object = HM_MEDIA_PII_CLEANER_PDF_BYTES_PER_OBJECT;
		$size       = 4 * $mib;
		$available  = 128 * $mib - 4 * $mib - HM_MEDIA_PII_CLEANER_MEMORY_RESERVE_BYTES;
		$fits       = intdiv( $available - $size * 3, $per_object );

		Limits\assert_pdf_objects_processable( $fits, $size, 128 * $mib, 4 * $mib );
		$this->assertTrue( true, 'The most objects that fit are accepted.' );

		$this->expectException( Limits\Too_Large_Exception::class );
		$this->expectExceptionMessage( sprintf( 'PDF has %d objects', $fits + 1 ) );

		Limits\assert_pdf_objects_processable( $fits + 1, $size, 128 * $mib, 4 * $mib );
	}

	public function test_the_object_budget_follows_the_memory_limit() : void {
		$mib = 1024 * 1024;

		try {
			Limits\assert_pdf_objects_processable( 300000, (int) ( 4.3 * $mib ), 128 * $mib, 4 * $mib );
			$this->fail( '300,000 objects should not fit in 128M.' );
		} catch ( Limits\Too_Large_Exception $e ) {
			$this->assertSame( Limits\Too_Large_Exception::CAUSE_MEMORY, $e->get_cause() );
		}

		Limits\assert_pdf_objects_processable( 300000, (int) ( 4.3 * $mib ), 256 * $mib, 4 * $mib );
		Limits\assert_pdf_objects_processable( 9000000, 100 * $mib, -1, 4 * $mib );
		$this->assertTrue( true, '300,000 objects fit in 256M, and an unlimited memory limit never refuses.' );
	}

	public function test_upload_prefilter_rejects_covered_file_over_hard_limit() : void {
		$file = Dispatcher\reject_unsafe_upload(
			[
				'name'     => 'oversized.jpg',
				'tmp_name' => '/missing-upload-temp-file',
				'type'     => 'image/jpeg',
				'size'     => HM_MEDIA_PII_CLEANER_MAX_IMAGE_BYTES + 1,
			]
		);

		$this->assertArrayHasKey( 'error', $file );
		$this->assertStringContainsString( 'cannot be safely sanitized', $file['error'] );
	}

	public function test_upload_prefilter_leaves_uncovered_file_unchanged() : void {
		$file = [
			'name'     => 'notes.txt',
			'tmp_name' => '/missing-upload-temp-file',
			'type'     => 'text/plain',
			'size'     => HM_MEDIA_PII_CLEANER_MAX_IMAGE_BYTES + 1,
		];

		$this->assertSame( $file, Dispatcher\reject_unsafe_upload( $file ) );
	}

	public function test_capped_reader_and_atomic_writer_round_trip() : void {
		$directory = sys_get_temp_dir() . '/hmpc-resource-' . wp_generate_uuid4();
		mkdir( $directory );
		$path = $directory . '/image.jpg';

		try {
			$this->assertTrue( Storage\write( $path, 'bounded data' ) );
			$this->assertSame( 'bounded data', Limits\read_file( $path, 'image/jpeg' ) );
			$this->assertSame( [], glob( $directory . '/.hm-media-pii-cleaner-*.tmp' ) );
		} finally {
			@unlink( $path );
			@rmdir( $directory );
		}
	}

	public function test_a_read_that_returns_fewer_bytes_than_the_stat_reported_is_refused() : void {
		MemoryStreamWrapper::register();
		$path                                          = 'hmpcmem://uploads/truncated.jpg';
		MemoryStreamWrapper::$objects[ $path ]        = 'half of it';
		MemoryStreamWrapper::$reported_sizes[ $path ] = 20;

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Short read: expected 20 bytes, got 10.' );

		try {
			Limits\read_file( $path, 'image/jpeg' );
		} finally {
			MemoryStreamWrapper::$objects        = [];
			MemoryStreamWrapper::$reported_sizes = [];
		}
	}

	public function test_a_read_that_returns_as_many_bytes_as_the_stat_reported_is_returned() : void {
		MemoryStreamWrapper::register();
		$path                                  = 'hmpcmem://uploads/whole.jpg';
		MemoryStreamWrapper::$objects[ $path ] = 'the whole file';

		try {
			$this->assertSame( 'the whole file', Limits\read_file( $path, 'image/jpeg' ) );
		} finally {
			MemoryStreamWrapper::$objects = [];
		}
	}

	public function test_atomic_copy_does_not_require_a_full_file_buffer() : void {
		$directory = sys_get_temp_dir() . '/hmpc-copy-' . wp_generate_uuid4();
		mkdir( $directory );
		$source      = $directory . '/source.bin';
		$destination = $directory . '/destination.bin';
		file_put_contents( $source, str_repeat( 'bounded-copy-data', 128 ) );

		try {
			$this->assertTrue( Storage\copy_private( $source, $destination ) );
			$this->assertSame( hash_file( 'sha256', $source ), hash_file( 'sha256', $destination ) );
			$this->assertFileExists( $source );
		} finally {
			@unlink( $destination );
			@unlink( $source );
			@rmdir( $directory );
		}
	}

	public function test_last_resort_delete_checks_the_filesystem_not_a_void_wordpress_return() : void {
		$path = sys_get_temp_dir() . '/hmpc-delete-' . wp_generate_uuid4() . '.bin';
		file_put_contents( $path, 'unsafe data' );

		$result = Files\delete_unquarantinable_files( [ $path ] );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertFileDoesNotExist( $path );
	}
}
