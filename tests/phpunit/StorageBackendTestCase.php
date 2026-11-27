<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Storage;

/**
 * Behaviour every storage backend must share: state, write, delete, private
 * copies, quarantine and unavailable files. A subclass supplies one backend.
 */
abstract class StorageBackendTestCase extends TestCase {

	private static int $next_attachment_id = 900;

	/**
	 * Post meta written during a test.
	 *
	 * @var array<string, string>
	 */
	protected array $meta = [];

	/**
	 * Temporary directory a backend can keep its files in.
	 */
	protected string $scratch = '';

	protected int $attachment_id = 0;

	/**
	 * Set the backend up. Runs after the shared WordPress function mocks.
	 */
	abstract protected function prepare_backend() : void;

	/**
	 * Tear the backend down.
	 */
	abstract protected function release_backend() : void;

	/**
	 * The public path of an uploads file.
	 */
	abstract protected function path( string $name ) : string;

	/**
	 * Create or overwrite a file straight in the backing store.
	 */
	abstract protected function seed( string $path, string $data ) : void;

	/**
	 * Contents of a file read straight from the backing store, or null when it isn't there.
	 */
	abstract protected function body( string $path ) : ?string;

	/**
	 * Make `Storage\state()` unable to confirm a file. Only a client-backed
	 * path can be unknown.
	 *
	 * @return bool False when the backend can't produce an unknown state.
	 */
	protected function make_unknown( string $path ) : bool {
		return false;
	}

	/**
	 * Make a file that exists impossible to read.
	 *
	 * @return bool False when the backend has no read permission, or it isn't enforced, as for root.
	 */
	protected function make_unreadable( string $path ) : bool {
		return false;
	}

	/**
	 * Undo make_unknown().
	 */
	protected function restore_unknown() : void {
		$this->unlock_files();
	}

	protected function setUp() : void {
		parent::setUp();

		$this->meta          = [];
		$this->attachment_id = ++self::$next_attachment_id;
		$this->scratch       = sys_get_temp_dir() . '/hmpc-backend-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->scratch, 0777, true );

		if ( ! defined( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR' ) ) {
			define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', sys_get_temp_dir() . '/hmpc-quarantine-' . getmypid() );
		}

		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'delete_post_meta' )->justReturn( true );
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'trailingslashit' )->alias( static fn( string $path ) : string => rtrim( $path, '/' ) . '/' );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $directory ) : bool => is_dir( $directory ) || mkdir( $directory, 0777, true ) );
		Functions\when( 'wp_unique_filename' )->alias(
			static fn( string $directory, string $name ) : string => file_exists( $directory . '/' . $name ) ? bin2hex( random_bytes( 3 ) ) . '-' . $name : $name
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( int $attachment_id, string $key, string $value ) : void {
				$this->meta[ $key ] = $value;
			}
		);

		Files\take_replaced_paths();
		$this->prepare_backend();
	}

	protected function tearDown() : void {
		$this->restore_unknown();
		$this->release_backend();
		Files\take_replaced_paths();
		$this->remove_directory( $this->scratch );
		$this->remove_directory( $this->quarantine_directory() );
		parent::tearDown();
	}

	private function remove_directory( string $directory ) : void {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		foreach ( scandir( $directory ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$child = $directory . '/' . $entry;
			is_dir( $child ) ? $this->remove_directory( $child ) : @unlink( $child );
		}

		@rmdir( $directory );
	}

	/**
	 * Files made unreadable by lock_file().
	 *
	 * @var string[]
	 */
	private array $locked_files = [];

	/**
	 * Create or overwrite a file on the real filesystem, with its directories.
	 */
	protected function write_real_file( string $real_path, string $data ) : void {
		if ( ! is_dir( dirname( $real_path ) ) ) {
			mkdir( dirname( $real_path ), 0777, true );
		}

		file_put_contents( $real_path, $data );
	}

	/**
	 * Read a file from the real filesystem, or null when it isn't there or can't be read.
	 */
	protected function read_real_file( string $real_path ) : ?string {
		$data = is_file( $real_path ) ? @file_get_contents( $real_path ) : false;

		return is_string( $data ) ? $data : null;
	}

	/**
	 * Remove read permission from a file, so a stat-backed state is unknown.
	 *
	 * @return bool False when permissions aren't enforced, as for root.
	 */
	protected function lock_file( string $real_path ) : bool {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			return false;
		}

		chmod( $real_path, 0000 );
		$this->locked_files[] = $real_path;

		return true;
	}

	protected function unlock_files() : void {
		foreach ( $this->locked_files as $real_path ) {
			@chmod( $real_path, 0600 );
		}

		$this->locked_files = [];
	}

	protected function quarantine_directory() : string {
		return HM_MEDIA_PII_CLEANER_QUARANTINE_DIR . '/' . $this->attachment_id;
	}

	/**
	 * Names of the files in the attachment's quarantine directory.
	 *
	 * @return string[]
	 */
	protected function quarantined_files() : array {
		$directory = $this->quarantine_directory();

		return is_dir( $directory ) ? array_values( array_diff( scandir( $directory ), [ '.', '..' ] ) ) : [];
	}

	/**
	 * Point the attachment at a main file and one generated size, and seed both.
	 *
	 * @return string[] The main path and the size path.
	 */
	protected function seed_attachment() : array {
		$main  = $this->path( 'uploads/2026/01/doc.pdf' );
		$thumb = $this->path( 'uploads/2026/01/doc-150x150.jpg' );
		$this->seed( $main, 'unsafe bytes' );
		$this->seed( $thumb, 'unsafe thumb' );

		Functions\when( 'get_attached_file' )->justReturn( $main );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [ 'sizes' => [ [ 'file' => 'doc-150x150.jpg' ] ] ] );

		return [ $main, $thumb ];
	}

	public function test_state_tells_a_present_file_from_a_missing_one() : void {
		$path = $this->path( 'uploads/2026/01/state.pdf' );
		$this->seed( $path, 'bytes' );

		$this->assertSame( 'present', Storage\state( $path ) );
		$this->assertSame( 'missing', Storage\state( $this->path( 'uploads/2026/01/absent.pdf' ) ) );
	}

	public function test_state_is_unknown_when_the_file_cannot_be_confirmed() : void {
		$path = $this->path( 'uploads/2026/01/state.pdf' );
		$this->seed( $path, 'bytes' );

		if ( ! $this->make_unknown( $path ) ) {
			$this->markTestSkipped( 'This backend cannot produce an unknown state.' );
		}

		$this->assertSame( 'unknown', Storage\state( $path ) );
	}

	public function test_an_unreadable_file_is_present() : void {
		$path = $this->path( 'uploads/2026/01/state.pdf' );
		$this->seed( $path, 'bytes' );

		if ( ! $this->make_unreadable( $path ) ) {
			$this->markTestSkipped( 'This backend has no unreadable files.' );
		}

		$this->assertSame( 'present', Storage\state( $path ) );
	}

	public function test_a_sanitizer_flags_an_unreadable_main_file() : void {
		[ $main ] = $this->seed_attachment();

		if ( ! $this->make_unreadable( $main ) ) {
			$this->markTestSkipped( 'This backend has no unreadable files.' );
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
			$this->markTestSkipped( 'This backend has no unreadable files.' );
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

	public function test_write_replaces_the_file_and_records_the_path() : void {
		$path = $this->path( 'uploads/2026/01/write.pdf' );
		$this->seed( $path, 'original' );

		$this->assertTrue( Storage\write( $path, 'sanitized bytes' ) );

		$this->assertSame( 'sanitized bytes', $this->body( $path ) );
		$this->assertSame( [ $path ], Files\take_replaced_paths() );
	}

	public function test_delete_is_true_only_once_the_file_is_gone() : void {
		$path = $this->path( 'uploads/2026/01/delete.pdf' );
		$this->seed( $path, 'bytes' );

		$this->assertTrue( Storage\delete( $path ) );
		$this->assertNull( $this->body( $path ) );
		$this->assertSame( 'missing', Storage\state( $path ) );
		$this->assertTrue( Storage\delete( $path ), 'A file that is already gone counts as deleted.' );
	}

	public function test_copy_private_copies_the_file_and_keeps_the_source() : void {
		$source      = $this->path( 'uploads/2026/01/copy.pdf' );
		$destination = $this->path( 'private/copy.pdf' );
		$this->seed( $source, 'unsafe bytes' );
		$this->seed( $this->path( 'private/.keep' ), '' );

		$this->assertTrue( Storage\copy_private( $source, $destination ) );

		$this->assertSame( 'unsafe bytes', $this->body( $destination ) );
		$this->assertSame( 'unsafe bytes', $this->body( $source ) );
		$this->assertSame( [], Files\take_replaced_paths(), 'A copy is not a replacement.' );
	}

	public function test_copy_private_fails_for_a_missing_source() : void {
		$this->seed( $this->path( 'private/.keep' ), '' );

		$this->assertFalse( Storage\copy_private( $this->path( 'uploads/2026/01/absent.pdf' ), $this->path( 'private/absent.pdf' ) ) );
		$this->assertNull( $this->body( $this->path( 'private/absent.pdf' ) ) );
	}

	public function test_quarantine_moves_every_file_and_records_the_directory() : void {
		[ $main, $thumb ] = $this->seed_attachment();

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( $this->quarantine_directory(), $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertNull( $this->body( $main ) );
		$this->assertNull( $this->body( $thumb ) );
		$this->assertEqualsCanonicalizing( [ 'doc.pdf', 'doc-150x150.jpg' ], $this->quarantined_files() );
		$this->assertSame( 'unsafe bytes', file_get_contents( $this->quarantine_directory() . '/doc.pdf' ) );
	}

	public function test_quarantine_resumes_after_a_partial_run() : void {
		[ $main, $thumb ] = $this->seed_attachment();

		// An earlier run moved the size file and then stopped.
		mkdir( $this->quarantine_directory(), 0777, true );
		file_put_contents( $this->quarantine_directory() . '/doc-150x150.jpg', 'unsafe thumb' );
		$this->assertTrue( Storage\delete( $thumb ) );

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( $this->quarantine_directory(), $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertNull( $this->body( $main ) );
		$this->assertEqualsCanonicalizing( [ 'doc.pdf', 'doc-150x150.jpg' ], $this->quarantined_files() );
	}

	public function test_quarantine_with_every_file_missing_records_none() : void {
		[ $main, $thumb ] = $this->seed_attachment();
		$this->assertTrue( Storage\delete( $main ) );
		$this->assertTrue( Storage\delete( $thumb ) );

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'none', $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertSame( [], $this->quarantined_files() );
	}

	public function test_quarantine_with_an_unknown_file_copies_and_deletes_nothing() : void {
		[ $main, $thumb ] = $this->seed_attachment();

		if ( ! $this->make_unknown( $main ) ) {
			$this->markTestSkipped( 'This backend cannot produce an unknown state.' );
		}

		$result = Files\quarantine_attachment( $this->attachment_id );

		$this->assertFalse( $result['ok'] );
		$this->assertMatchesRegularExpression( '/^Could not confirm the state of \d+ file\(s\); quarantine will be retried\.$/', $result['detail'] );
		$this->assertSame( [], $this->meta );
		$this->assertSame( [], $this->quarantined_files() );
		$this->restore_unknown();
		$this->assertSame( 'unsafe bytes', $this->body( $main ) );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
	}

	public function test_a_missing_main_file_is_recorded_as_unavailable() : void {
		Functions\when( 'get_attached_file' )->justReturn( $this->path( 'uploads/2026/01/absent.pdf' ) );

		$outcome = Pdf\sanitize_attachment( $this->attachment_id );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $outcome['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
	}
}
