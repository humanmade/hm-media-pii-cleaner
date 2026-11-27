<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Images;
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

	protected function setUp() : void {
		parent::setUp();

		$this->meta          = [];
		$this->attachment_id = ++self::$next_attachment_id;
		$this->scratch       = sys_get_temp_dir() . '/hmpc-backend-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->scratch, 0777, true );

		if ( ! defined( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR' ) ) {
			define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', sys_get_temp_dir() . '/hmpc-quarantine-' . getmypid() );
		}

		Functions\when( 'get_post_meta' )->alias(
			fn( int $attachment_id, string $key = '' ) : string => $this->meta[ $key ] ?? ''
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( int $attachment_id, string $key ) : bool {
				unset( $this->meta[ $key ] );

				return true;
			}
		);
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
		$this->unlock_files();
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

	public function test_a_missing_main_file_is_recorded_as_unavailable() : void {
		Functions\when( 'get_attached_file' )->justReturn( $this->path( 'uploads/2026/01/absent.pdf' ) );

		$outcome = Pdf\sanitize_attachment( $this->attachment_id );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $outcome['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
	}

	/**
	 * Make the move of any file whose name contains one of the given fragments fail.
	 *
	 * @param string[] $fragments Parts of a file name.
	 */
	private function fail_moves_of( array $fragments ) : void {
		Functions\when( 'wp_unique_filename' )->alias(
			static function ( string $directory, string $name ) use ( $fragments ) : string {
				foreach ( $fragments as $fragment ) {
					if ( str_contains( $name, $fragment ) ) {
						return 'no-such-directory/' . $name;
					}
				}

				return $name;
			}
		);
	}

	/**
	 * Run a sanitizer with PHP warnings from the failed reads and moves ignored.
	 */
	private function quietly( callable $callback ) : mixed {
		set_error_handler( static fn() : bool => true );

		try {
			return $callback();
		} finally {
			restore_error_handler();
		}
	}

	public function test_a_quarantine_that_stopped_part_way_is_finished_by_the_next_pdf_run() : void {
		[ $main, $thumb ] = $this->seed_attachment();
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		$this->fail_moves_of( [ '150x150' ] );

		$first = $this->quietly( fn() => Pdf\sanitize_attachment( $this->attachment_id ) );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $first['status'] );
		$this->assertNull( $this->body( $main ), 'The first run moves the main file.' );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ), 'The size file is still public.' );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
		$this->assertStringContainsString( 'quarantine will be retried', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );

		$this->fail_moves_of( [] );
		$second = $this->quietly( fn() => Pdf\sanitize_attachment( $this->attachment_id ) );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $second['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertNull( $this->body( $thumb ), 'The second run moves the size file.' );
		$this->assertSame( $this->quarantine_directory(), $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertEqualsCanonicalizing( [ 'doc.pdf', 'doc-150x150.jpg' ], $this->quarantined_files() );
		$this->assertStringEndsWith( 'Public attachment files were quarantined.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		$this->assertStringContainsString( 'quarantine will be retried', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ], 'The first run\'s detail is kept.' );
	}

	public function test_a_quarantine_that_stopped_part_way_is_finished_by_the_next_image_run() : void {
		$main     = $this->path( 'uploads/2026/01/photo-scaled.png' );
		$original = $this->path( 'uploads/2026/01/photo.png' );
		$thumb    = $this->path( 'uploads/2026/01/photo-scaled-150x150.png' );
		$this->seed( $main, 'unsafe bytes' );
		$this->seed( $original, 'unsafe original' );
		$this->seed( $thumb, 'unsafe thumb' );
		$metadata = [
			'original_image' => 'photo.png',
			'sizes'          => [ [ 'file' => 'photo-scaled-150x150.png' ] ],
		];
		Functions\when( 'get_attached_file' )->justReturn( $main );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( $metadata );
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/png' );
		$this->fail_moves_of( [ 'photo.png', '150x150' ] );

		$this->quietly( fn() => Images\sanitize_png_attachment( $this->attachment_id, $metadata ) );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertNull( $this->body( $main ) );
		$this->assertSame( 'unsafe original', $this->body( $original ) );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );

		$this->fail_moves_of( [] );
		$this->quietly( fn() => Images\sanitize_png_attachment( $this->attachment_id, $metadata ) );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertNull( $this->body( $original ) );
		$this->assertNull( $this->body( $thumb ) );
		$this->assertSame( $this->quarantine_directory(), $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertEqualsCanonicalizing( [ 'photo-scaled.png', 'photo.png', 'photo-scaled-150x150.png' ], $this->quarantined_files() );
	}

	public function test_a_delete_fallback_that_stopped_part_way_is_finished_by_the_next_run() : void {
		[ $main, $thumb ] = $this->seed_attachment();

		if ( Storage\is_client_backed( $main ) ) {
			$this->markTestSkipped( 'A client-backed object is never deleted without a copy.' );
		}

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

	public function test_a_run_that_cannot_finish_the_quarantine_does_not_repeat_its_detail() : void {
		[ , $thumb ] = $this->seed_attachment();
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		$this->fail_moves_of( [ '150x150' ] );
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_FLAGGED;
		$this->assertTrue( Storage\delete( $this->path( 'uploads/2026/01/doc.pdf' ) ) );

		$this->quietly( fn() => Pdf\sanitize_attachment( $this->attachment_id ) );
		$detail = $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ];
		$this->quietly( fn() => Pdf\sanitize_attachment( $this->attachment_id ) );

		$this->assertSame( $detail, $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
	}

	public function test_a_dry_run_does_not_finish_a_quarantine() : void {
		[ , $thumb ] = $this->seed_attachment();
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_FLAGGED;
		$this->assertTrue( Storage\delete( $this->path( 'uploads/2026/01/doc.pdf' ) ) );

		$outcome = Pdf\sanitize_attachment( $this->attachment_id, true );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $outcome['status'] );
		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
	}

	public function test_a_flagged_video_is_never_quarantined_by_a_later_run() : void {
		[ , $thumb ] = $this->seed_attachment();
		Functions\when( 'get_post_mime_type' )->justReturn( 'video/mp4' );
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_FLAGGED;
		$this->assertTrue( Storage\delete( $this->path( 'uploads/2026/01/doc.pdf' ) ) );

		\HM\MediaPiiCleaner\Video\sanitize_video_attachment( $this->attachment_id, [] );

		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
	}

	public function test_a_later_run_leaves_files_in_place_when_quarantine_is_turned_off() : void {
		[ , $thumb ] = $this->seed_attachment();
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, mixed $value ) : mixed => 'hm_media_pii_cleaner_quarantine' === $hook ? false : $value
		);
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_FLAGGED;
		$this->assertTrue( Storage\delete( $this->path( 'uploads/2026/01/doc.pdf' ) ) );

		Pdf\sanitize_attachment( $this->attachment_id );

		$this->assertSame( 'unsafe thumb', $this->body( $thumb ) );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
	}

	public function test_the_flag_is_saved_before_the_quarantine_runs() : void {
		$this->seed_attachment();
		Functions\when( 'wp_mkdir_p' )->alias(
			static function () : bool {
				throw new \RuntimeException( 'The worker was killed.' );
			}
		);

		try {
			\HM\MediaPiiCleaner\Status\set_status( $this->attachment_id, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, 'Unsafe metadata.' );
			$this->fail( 'The quarantine should have been interrupted.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'The worker was killed.', $error->getMessage() );
		}

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertSame( 'Unsafe metadata.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
	}

	/**
	 * Seed an attachment whose main path is a directory holding two unrelated files, with one generated size beside it.
	 *
	 * @return string[] The directory path and the size path.
	 */
	private function seed_directory_attachment() : array {
		if ( Storage\is_client_backed( $this->path( 'uploads' ) ) ) {
			$this->markTestSkipped( 'An object store has no directories.' );
		}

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
