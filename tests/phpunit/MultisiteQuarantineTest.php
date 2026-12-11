<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Tests\Stubs\DirectoryStreamWrapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/Stubs/DirectoryStreamWrapper.php';

/**
 * Where local quarantine copies go on multisite, where sites reuse attachment IDs.
 * Each test runs in its own process because the location can be a constant.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class MultisiteQuarantineTest extends TestCase {

	private const ATTACHMENT_ID = 5;

	private const SUFFIX = 'a1b2c3d4e5f60718';

	private string $root = '';

	/**
	 * Post meta by blog ID, then key.
	 *
	 * @var array<int, array<string, string>>
	 */
	private array $meta = [];

	protected function setUp() : void {
		parent::setUp();

		$this->root = sys_get_temp_dir() . '/hmpc-ms-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->root, 0700 );

		$GLOBALS['hm_test_multisite'] = true;
		$GLOBALS['hm_test_blog_id']   = 1;

		Functions\when( 'get_post_meta' )->alias( fn( int $attachment_id, string $key = '' ) : string => $this->meta[ get_current_blog_id() ][ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $attachment_id, string $key, string $value ) : void {
				$this->meta[ get_current_blog_id() ][ $key ] = $value;
			}
		);
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'trailingslashit' )->alias( static fn( string $path ) : string => rtrim( $path, '/' ) . '/' );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $directory ) : bool => is_dir( $directory ) || @mkdir( $directory, 0777, true ) );
		Functions\when( 'wp_unique_filename' )->alias(
			static fn( string $directory, string $name ) : string => file_exists( $directory . '/' . $name ) ? bin2hex( random_bytes( 3 ) ) . '-' . $name : $name
		);
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
	}

	protected function tearDown() : void {
		$this->remove_directory( $this->root );
		unset( $GLOBALS['hm_test_multisite'], $GLOBALS['hm_test_blog_id'], $GLOBALS['hm_test_temp_dir'], $GLOBALS['hm_test_site_options'] );
		parent::tearDown();
	}

	private function remove_directory( string $directory ) : void {
		if ( is_link( $directory ) || is_file( $directory ) ) {
			unlink( $directory );

			return;
		}

		if ( ! is_dir( $directory ) ) {
			return;
		}

		foreach ( array_diff( scandir( $directory ), [ '.', '..' ] ) as $name ) {
			$this->remove_directory( $directory . '/' . $name );
		}

		rmdir( $directory );
	}

	/**
	 * Use a configured quarantine base inside the test's directory.
	 */
	private function configure_base() : string {
		$base = $this->root . '/quarantine';
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', $base );

		return $base;
	}

	/**
	 * Create the attachment's public file on the current site and point the attachment at it.
	 */
	private function seed_public_file( string $data ) : string {
		$path = $this->root . '/public/site-' . get_current_blog_id() . '/photo.jpg';
		mkdir( dirname( $path ), 0777, true );
		file_put_contents( $path, $data );

		Functions\when( 'get_attached_file' )->justReturn( $path );

		return $path;
	}

	/**
	 * Quarantine attachment 5 as another site does, with a file of the same name.
	 */
	private function quarantine_on_site( int $blog_id, string $data ) : array {
		$GLOBALS['hm_test_blog_id'] = $blog_id;
		$this->seed_public_file( $data );

		return Files\quarantine_attachment( self::ATTACHMENT_ID );
	}

	public function test_sites_with_the_same_attachment_id_and_file_name_keep_separate_copies() : void {
		$base = $this->configure_base();

		foreach ( [ 1, 2, 3 ] as $blog_id ) {
			$result = $this->quarantine_on_site( $blog_id, 'unsafe bytes of site ' . $blog_id );

			$this->assertTrue( $result['ok'], $result['detail'] );
		}

		foreach ( [ 1, 2, 3 ] as $blog_id ) {
			$directory = $base . '/sites/' . $blog_id . '/' . self::ATTACHMENT_ID;

			$this->assertSame( $directory, $this->meta[ $blog_id ][ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
			$this->assertSame( 'unsafe bytes of site ' . $blog_id, file_get_contents( $directory . '/photo.jpg' ) );
			$this->assertFileDoesNotExist( $this->root . '/public/site-' . $blog_id . '/photo.jpg' );
		}

		$this->assertDirectoryDoesNotExist( $base . '/' . self::ATTACHMENT_ID );
	}

	public function test_a_single_site_keeps_the_attachment_folder_directly_in_the_base() : void {
		$GLOBALS['hm_test_multisite'] = false;
		$base                         = $this->configure_base();

		$result = $this->quarantine_on_site( 1, 'unsafe bytes' );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( $base . '/' . self::ATTACHMENT_ID, $this->meta[1][ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertSame( 'unsafe bytes', file_get_contents( $base . '/' . self::ATTACHMENT_ID . '/photo.jpg' ) );
		$this->assertDirectoryDoesNotExist( $base . '/sites' );
	}

	public function test_an_existing_record_keeps_its_stored_path_and_its_copy() : void {
		$base = $this->configure_base();
		$old  = $base . '/' . self::ATTACHMENT_ID;
		mkdir( $old, 0700, true );
		file_put_contents( $old . '/photo.jpg', 'copy made earlier' );

		$GLOBALS['hm_test_blog_id'] = 2;
		$this->meta[2]              = [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => $old ];
		$public                     = $this->seed_public_file( 'file put back in place' );

		$result = Files\quarantine_attachment( self::ATTACHMENT_ID );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertTrue( Files\is_quarantined( self::ATTACHMENT_ID ) );
		$this->assertSame( $old, $this->meta[2][ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertSame( 'copy made earlier', file_get_contents( $old . '/photo.jpg' ) );
		$this->assertFileExists( $public );
		$this->assertDirectoryDoesNotExist( $base . '/sites' );
	}

	public function test_a_quarantine_that_stopped_part_way_finishes_in_the_site_folder() : void {
		$base = $this->configure_base();

		$GLOBALS['hm_test_blog_id'] = 2;
		$main                       = $this->seed_public_file( 'main bytes' );
		$thumb                      = dirname( $main ) . '/photo-150x150.jpg';
		file_put_contents( $thumb, 'thumb bytes' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [ 'sizes' => [ [ 'file' => 'photo-150x150.jpg' ] ] ] );

		// An earlier run moved the main file into this site's folder and stopped.
		$directory = $base . '/sites/2/' . self::ATTACHMENT_ID;
		mkdir( $directory, 0700, true );
		rename( $main, $directory . '/photo.jpg' );

		$result = Files\quarantine_attachment( self::ATTACHMENT_ID );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( $directory, $this->meta[2][ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertEqualsCanonicalizing( [ 'photo.jpg', 'photo-150x150.jpg' ], array_values( array_diff( scandir( $directory ), [ '.', '..' ] ) ) );
	}

	public function test_a_base_that_is_a_link_in_the_default_location_stops_a_multisite_quarantine() : void {
		$temp    = $this->root . '/scratch-temp';
		$real    = $this->root . '/elsewhere';
		$default = $temp . '/hm-media-pii-cleaner-quarantine-' . self::SUFFIX;
		mkdir( $temp, 0700 );
		mkdir( $real, 0700 );
		symlink( $real, $default );

		$GLOBALS['hm_test_temp_dir']     = $temp;
		$GLOBALS['hm_test_site_options'] = [ HM_MEDIA_PII_CLEANER_QUARANTINE_SUFFIX_OPTION => self::SUFFIX ];

		$GLOBALS['hm_test_blog_id'] = 2;
		$public                     = $this->seed_public_file( 'unsafe bytes' );

		$result = Files\quarantine_attachment( self::ATTACHMENT_ID );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'safety check', $result['detail'] );
		$this->assertFileExists( $public );
		$this->assertSame( [], $this->meta );
		$this->assertFileDoesNotExist( $real . '/sites/2/' . self::ATTACHMENT_ID . '/photo.jpg' );
	}

	/**
	 * Point the default location at a base in the test's temporary directory and create it, private.
	 */
	private function default_base() : string {
		$temp = $this->root . '/scratch-temp';
		$base = $temp . '/hm-media-pii-cleaner-quarantine-' . self::SUFFIX;
		mkdir( $temp, 0700 );
		mkdir( $base, 0700 );

		$GLOBALS['hm_test_temp_dir']     = $temp;
		$GLOBALS['hm_test_site_options'] = [ HM_MEDIA_PII_CLEANER_QUARANTINE_SUFFIX_OPTION => self::SUFFIX ];

		return $base;
	}

	/**
	 * @return array<string, array{bool, string, string}>
	 */
	public static function unsafe_levels() : array {
		$cases = [];

		foreach ( [ 'default' => true, 'configured' => false ] as $location => $default ) {
			foreach ( [ 'sites', 'sites/2' ] as $level ) {
				foreach ( [ 'link', 'file' ] as $kind ) {
					$cases[ "{$kind} at {$level} in the {$location} location" ] = [ $default, $level, $kind ];
				}
			}
		}

		return $cases;
	}

	#[DataProvider( 'unsafe_levels' )]
	public function test_a_link_or_file_at_a_shared_level_stops_the_quarantine_and_deletes_nothing( bool $default, string $level, string $kind ) : void {
		$base = $default ? $this->default_base() : $this->configure_base();

		if ( ! $default ) {
			mkdir( $base, 0700 );
		}

		$elsewhere = $this->root . '/elsewhere';
		mkdir( $elsewhere, 0700 );

		if ( 'sites/2' === $level ) {
			mkdir( $base . '/sites', 0700 );
		}

		'link' === $kind ? symlink( $elsewhere, $base . '/' . $level ) : file_put_contents( $base . '/' . $level, 'not a directory' );

		$GLOBALS['hm_test_blog_id'] = 2;
		$public                     = $this->seed_public_file( 'unsafe bytes' );

		$result = Files\quarantine_attachment( self::ATTACHMENT_ID );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'safety check', $result['detail'] );
		$this->assertFileExists( $public );
		$this->assertSame( [], $this->meta );
		$this->assertSame( [ '.', '..' ], scandir( $elsewhere ) );
	}

	public function test_a_level_another_process_created_first_is_checked_not_treated_as_uncreatable() : void {
		$base = $this->configure_base();

		// Core up to 6.9 returns false when another process makes the directory between its check and its mkdir().
		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( string $directory ) : bool {
				if ( is_dir( $directory ) ) {
					return true;
				}

				mkdir( $directory, 0777, true );

				return str_ends_with( $directory, '/sites/2' ) || str_ends_with( $directory, '/sites' ) ? false : true;
			}
		);

		$result = $this->quarantine_on_site( 2, 'unsafe bytes' );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( 'unsafe bytes', file_get_contents( $base . '/sites/2/' . self::ATTACHMENT_ID . '/photo.jpg' ) );
		$this->assertFileDoesNotExist( $this->root . '/public/site-2/photo.jpg' );
	}

	public function test_a_stream_level_another_process_created_first_is_not_treated_as_uncreatable() : void {
		$remote = $this->root . '/remote';
		mkdir( $remote, 0700 );
		DirectoryStreamWrapper::register( 'hmpcdir', $remote );
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', 'hmpcdir://quarantine' );

		// A stream wrapper's mkdir() fails when the directory is already there, so a lost race reports a failure.
		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( string $directory ) : bool {
				$mapped = DirectoryStreamWrapper::map( $directory );

				if ( is_dir( $mapped ) ) {
					return false;
				}

				mkdir( $mapped, 0777, true );

				return false;
			}
		);

		try {
			$result = $this->quarantine_on_site( 2, 'unsafe bytes' );

			$this->assertTrue( $result['ok'], $result['detail'] );
			$this->assertSame( 'hmpcdir://quarantine/sites/2/' . self::ATTACHMENT_ID, $this->meta[2][ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
			$this->assertSame( 'unsafe bytes', file_get_contents( $remote . '/quarantine/sites/2/' . self::ATTACHMENT_ID . '/photo.jpg' ) );
			$this->assertFileDoesNotExist( $this->root . '/public/site-2/photo.jpg' );
		} finally {
			DirectoryStreamWrapper::unregister( 'hmpcdir' );
		}
	}

	public function test_no_space_at_an_intermediate_level_keeps_the_files_and_writes_no_record() : void {
		$base = $this->configure_base();
		\Patchwork\redefine( 'disk_free_space', static fn() => 10.0 * 1024 * 1024 * 1024 );
		\Patchwork\redefine(
			'error_get_last',
			static fn() => [
				'type'    => E_WARNING,
				'message' => 'mkdir(): No space left on device',
				'file'    => __FILE__,
				'line'    => __LINE__,
			]
		);
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $directory ) : bool => ! str_ends_with( $directory, '/sites/2' ) && ( is_dir( $directory ) || mkdir( $directory, 0777, true ) ) );

		$GLOBALS['hm_test_blog_id'] = 2;
		$public                     = $this->seed_public_file( 'unsafe bytes' );

		$result = Files\quarantine_attachment( self::ATTACHMENT_ID );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'Not enough disk space', $result['detail'] );
		$this->assertFileExists( $public );
		$this->assertSame( [], $this->meta );
		$this->assertDirectoryDoesNotExist( $base . '/sites/2' );
	}
}
