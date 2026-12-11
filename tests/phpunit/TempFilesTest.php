<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Ooxml;
use HM\MediaPiiCleaner\Storage;

/**
 * The plugin's temporary files carry one name prefix, are deleted when they
 * have been used, and the ones left behind are swept away.
 */
class TempFilesTest extends TestCase {

	private string $temp_dir = '';

	protected function setUp() : void {
		parent::setUp();
		$this->temp_dir = sys_get_temp_dir() . '/hmpc-temp-files-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->temp_dir, 0700, true );
		$this->temp_dir                      = realpath( $this->temp_dir );
		$GLOBALS['hm_test_temp_dir']         = $this->temp_dir;
		$GLOBALS['hm_test_tempnam_names']    = [];
	}

	protected function tearDown() : void {
		unset( $GLOBALS['hm_test_temp_dir'], $GLOBALS['hm_test_tempnam_names'], $GLOBALS['hm_test_tempnam_paths'], $GLOBALS['hm_test_upload_basedir'] );
		$this->remove( $this->temp_dir );
		parent::tearDown();
	}

	private function remove( string $path ) : void {
		if ( is_link( $path ) || is_file( $path ) ) {
			@unlink( $path );
			return;
		}

		foreach ( glob( $path . '/{,.}*', GLOB_BRACE ) ?: [] as $child ) {
			if ( ! in_array( basename( $child ), [ '.', '..' ], true ) ) {
				$this->remove( $child );
			}
		}

		@rmdir( $path );
	}

	/**
	 * Make a file in the temporary directory, last changed some time ago.
	 */
	private function make_file( string $name, int $age = 7200 ) : string {
		$path = $this->temp_dir . '/' . $name;
		file_put_contents( $path, 'bytes' );
		touch( $path, time() - $age );

		return $path;
	}

	private function names() : array {
		return array_values( array_diff( scandir( $this->temp_dir ), [ '.', '..' ] ) );
	}

	public function test_the_sweep_deletes_old_files_with_the_prefix() : void {
		$this->make_file( HM_MEDIA_PII_CLEANER_TEMP_PREFIX . 'one' );
		$this->make_file( HM_MEDIA_PII_CLEANER_TEMP_PREFIX . 'two.tmp', 3601 );

		$this->assertSame( 2, Storage\sweep_temp_files() );
		$this->assertSame( [], $this->names() );
	}

	public function test_the_sweep_keeps_young_files_and_other_names() : void {
		$this->make_file( HM_MEDIA_PII_CLEANER_TEMP_PREFIX . 'young', 600 );
		$this->make_file( 'wp-test-old' );
		$this->make_file( 'hmpc-exif-old' );
		$this->make_file( 'x' . HM_MEDIA_PII_CLEANER_TEMP_PREFIX . 'old' );

		$this->assertSame( 0, Storage\sweep_temp_files() );
		$this->assertCount( 4, $this->names() );
	}

	public function test_the_sweep_leaves_the_quarantine_directory_alone() : void {
		$base = $this->temp_dir . '/' . HM_MEDIA_PII_CLEANER_QUARANTINE_DIRNAME . '-abc123';
		mkdir( $base );
		file_put_contents( $base . '/quarantined.pdf', 'bytes' );
		touch( $base . '/quarantined.pdf', time() - 86400 );
		touch( $base, time() - 86400 );

		$this->assertSame( 0, Storage\sweep_temp_files() );
		$this->assertFileExists( $base . '/quarantined.pdf' );
	}

	public function test_the_sweep_keeps_directories_with_the_prefix() : void {
		$directory = $this->temp_dir . '/' . HM_MEDIA_PII_CLEANER_TEMP_PREFIX . 'dir';
		mkdir( $directory );
		file_put_contents( $directory . '/inside', 'bytes' );
		touch( $directory, time() - 86400 );

		$this->assertSame( 0, Storage\sweep_temp_files() );
		$this->assertFileExists( $directory . '/inside' );
	}

	public function test_the_sweep_keeps_links_and_what_they_point_at() : void {
		$target = $this->make_file( 'target-file' );
		$link   = $this->temp_dir . '/' . HM_MEDIA_PII_CLEANER_TEMP_PREFIX . 'link';
		symlink( $target, $link );

		$this->assertSame( 0, Storage\sweep_temp_files() );
		$this->assertTrue( is_link( $link ) );
		$this->assertFileExists( $target );
	}

	public function test_the_sweep_keeps_files_that_belong_to_another_user() : void {
		$file = $this->make_file( HM_MEDIA_PII_CLEANER_TEMP_PREFIX . 'theirs' );
		\Patchwork\redefine( 'posix_geteuid', static fn() => fileowner( __FILE__ ) + 1 );

		$this->assertSame( 0, Storage\sweep_temp_files() );
		$this->assertFileExists( $file );
	}

	public function test_the_sweep_also_searches_the_system_temp_dir() : void {
		$stale = sys_get_temp_dir() . '/' . HM_MEDIA_PII_CLEANER_TEMP_PREFIX . 'hmpc-sweep-' . bin2hex( random_bytes( 4 ) );
		file_put_contents( $stale, 'bytes' );
		touch( $stale, time() - 7200 );

		try {
			Storage\sweep_temp_files();

			$this->assertFileDoesNotExist( $stale );
		} finally {
			@unlink( $stale );
		}
	}

	public function test_the_sweep_copes_with_a_missing_directory() : void {
		$GLOBALS['hm_test_temp_dir'] = $this->temp_dir . '/absent';

		$this->assertSame( 0, Storage\sweep_temp_files() );
	}

	public function test_exif_temp_files_have_the_prefix_and_are_deleted_when_the_read_fails() : void {
		if ( ! function_exists( 'exif_read_data' ) ) {
			$this->markTestSkipped( 'The exif extension is not available.' );
		}

		$seen = [];
		\Patchwork\redefine(
			'exif_read_data',
			static function ( $file ) use ( &$seen ) {
				$seen[] = [ basename( $file ), is_file( $file ), realpath( dirname( $file ) ) ];

				throw new \RuntimeException( 'read failed' );
			}
		);

		foreach ( [
			static fn() => Images\extract_allowed_exif_values( "\xFF\xD8Exif\x00\x00junk" ),
			static fn() => Images\extract_allowed_exif_payload_values( "II*\x00\x08\x00\x00\x00\x00\x00\x00\x00\x00\x00" ),
		] as $call ) {
			$before = glob( $this->temp_dir . '/' . HM_MEDIA_PII_CLEANER_TEMP_PREFIX . '*' ) ?: [];

			try {
				$call();
				$this->fail( 'The read error was swallowed.' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'read failed', $e->getMessage() );
			}

			$this->assertSame( $before, glob( $this->temp_dir . '/' . HM_MEDIA_PII_CLEANER_TEMP_PREFIX . '*' ) ?: [] );
		}

		$this->assertCount( 2, $seen );
		foreach ( $seen as [ $name, $existed, $directory ] ) {
			$this->assertStringStartsWith( HM_MEDIA_PII_CLEANER_TEMP_PREFIX, $name );
			$this->assertTrue( $existed );
			$this->assertSame( $this->temp_dir, $directory );
		}
	}

	public function test_the_ooxml_temp_file_has_the_prefix_and_is_deleted_when_the_package_is_refused() : void {
		try {
			Ooxml\strip_ooxml_metadata( "PK\x03\x04 not a package" );
			$this->fail( 'The package was accepted.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( [], $this->names() );
		}

		$this->assertCount( 1, $GLOBALS['hm_test_tempnam_names'] );
		$this->assertStringStartsWith( HM_MEDIA_PII_CLEANER_TEMP_PREFIX, $GLOBALS['hm_test_tempnam_names'][0] );
	}

	public function test_the_ooxml_temp_file_goes_in_the_system_temp_dir_when_the_temp_dir_is_served() : void {
		$GLOBALS['hm_test_upload_basedir'] = $this->temp_dir;

		try {
			Ooxml\strip_ooxml_metadata( "PK\x03\x04 not a package" );
			$this->fail( 'The package was accepted.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( [], $this->names() );
		}

		$this->assertCount( 1, $GLOBALS['hm_test_tempnam_paths'] );
		$this->assertStringStartsWith( rtrim( sys_get_temp_dir(), '/' ) . '/' . HM_MEDIA_PII_CLEANER_TEMP_PREFIX, $GLOBALS['hm_test_tempnam_paths'][0] );
		$this->assertFileDoesNotExist( $GLOBALS['hm_test_tempnam_paths'][0] );
	}

	public function test_the_temp_dir_ends_in_a_slash() : void {
		$this->assertSame( $this->temp_dir . '/', Storage\temp_dir() );

		$GLOBALS['hm_test_upload_basedir'] = $this->temp_dir;

		$this->assertSame( rtrim( sys_get_temp_dir(), '/' ) . '/', Storage\temp_dir() );
	}

	public function test_the_ooxml_temp_file_is_private_while_it_is_used() : void {
		$zip  = new \ZipArchive();
		$path = $this->temp_dir . '/in.zip';
		$zip->open( $path, \ZipArchive::CREATE );
		$zip->addFromString( 'word/document.xml', '<doc/>' );
		$zip->close();
		$bytes = (string) file_get_contents( $path );
		unlink( $path );
		$mode = null;
		\Patchwork\redefine(
			'HM\\MediaPiiCleaner\\Ooxml\\validate_archive',
			static function () use ( &$mode ) : void {
				clearstatcache();
				$mode = fileperms( end( $GLOBALS['hm_test_tempnam_paths'] ) ) & 0777;
			}
		);

		Ooxml\strip_ooxml_metadata( $bytes );

		$this->assertSame( 0600, $mode );
	}

	public function test_the_ooxml_temp_file_is_deleted_after_a_successful_strip() : void {
		$zip  = new \ZipArchive();
		$path = $this->temp_dir . '/in.zip';
		$zip->open( $path, \ZipArchive::CREATE );
		$zip->addFromString( 'word/document.xml', '<doc/>' );
		$zip->close();
		$bytes = (string) file_get_contents( $path );
		unlink( $path );

		$result = Ooxml\strip_ooxml_metadata( $bytes );

		$this->assertSame( 0, $result['stripped_parts'] );
		$this->assertSame( [], $this->names() );
	}
}
