<?php

namespace HM\MediaPiiCleaner\Tests;

use Aws\Result;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\RenderGuard;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\DirectoryStreamWrapper;
use HM\MediaPiiCleaner\Tests\Stubs\FakeS3StreamWrapper;
use HM\MediaPiiCleaner\Tests\Stubs\S3Mock;

require_once __DIR__ . '/PdfRewriteTestCase.php';
require_once __DIR__ . '/Stubs/DirectoryStreamWrapper.php';
require_once __DIR__ . '/Stubs/S3Mock.php';

/**
 * A PDF on remote storage is read from a copy in the temporary directory, which is deleted afterwards.
 */
class PdfLocalCopyTest extends PdfRewriteTestCase {

	use S3Mock;

	private const PATH = 's3://bucket/uploads/2026/01/file.pdf';

	/**
	 * Post meta written during a test.
	 *
	 * @var array<string, string>
	 */
	private array $meta = [];

	/**
	 * Directory standing in for the temporary directory.
	 */
	private string $temp_dir = '';

	/**
	 * Answer of the quarantine filter.
	 */
	private bool $quarantine = false;

	/**
	 * Names and modes of the files that the downloads were saved to.
	 *
	 * @var array<int, array{name: string, mode: int, dir: string}>
	 */
	private array $saved = [];

	protected function setUp() : void {
		parent::setUp();
		$this->set_up_s3();
		FakeS3StreamWrapper::register();
		$files = &Storage\temp_files_to_delete();
		$files = [];

		$this->meta     = [];
		$this->saved    = [];
		$this->temp_dir = sys_get_temp_dir() . '/hmpc-local-copy-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->temp_dir, 0700, true );
		$this->temp_dir = realpath( $this->temp_dir );
		$GLOBALS['hm_test_temp_dir'] = $this->temp_dir;

		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'get_attached_file' )->justReturn( self::PATH );
		Functions\when( 'get_post_meta' )->alias( fn( int $id, string $key = '' ) : string => $this->meta[ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, string $value ) : void {
				$this->meta[ $key ] = $value;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( int $id, string $key ) : bool {
				unset( $this->meta[ $key ] );

				return true;
			}
		);
		Functions\when( 'wp_basename' )->alias( 'basename' );
		$this->quarantine = false;
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturnUsing( fn() => $this->quarantine );
	}

	protected function tearDown() : void {
		FakeS3StreamWrapper::unregister();
		unset( $GLOBALS['hm_test_temp_dir'] );
		foreach ( glob( $this->temp_dir . '/*' ) ?: [] as $file ) {
			@unlink( $file );
		}
		@rmdir( $this->temp_dir );

		try {
			$this->assert_s3_queue_used();
		} finally {
			$this->tear_down_s3();
			parent::tearDown();
		}
	}

	/**
	 * Files left in the temporary directory.
	 *
	 * @return string[]
	 */
	private function leftovers() : array {
		return array_values( array_diff( scandir( $this->temp_dir ), [ '.', '..' ] ) );
	}

	/**
	 * A `getObject` answer that writes the bytes to the `SaveAs` file, as the SDK does, and records the file.
	 */
	private function download( string $bytes ) : callable {
		return function ( $command ) use ( $bytes ) : Result {
			$file = $command['@http']['sink'];
			clearstatcache();
			$this->saved[] = [
				'name' => basename( $file ),
				'mode' => fileperms( $file ) & 0777,
				'dir'  => dirname( $file ),
			];
			file_put_contents( $file, $bytes );

			return new Result( [] );
		};
	}

	private function leaky_pdf() : string {
		$objects    = $this->page_objects();
		$objects[6] = '<< /Title (Kept title) /Author (INFO-AUTHOR-MARKER) >>';

		return $this->classic_pdf( $objects, [ 'trailer' => '/Info 6 0 R' ] );
	}

	private function assert_copy_was_made_in_the_temp_dir() : void {
		$this->assertCount( 1, $this->saved );
		$this->assertStringStartsWith( HM_MEDIA_PII_CLEANER_TEMP_PREFIX, $this->saved[0]['name'] );
		$this->assertSame( $this->temp_dir, rtrim( $this->saved[0]['dir'], '/' ) );
		$this->assertSame( 0600, $this->saved[0]['mode'] );
	}

	public function test_a_local_path_is_returned_without_a_copy() : void {
		$path = $this->temp_file( 'bytes' );

		$local = Storage\local_copy( $path );

		$this->assertSame( $path, $local['path'] );
		$this->assertFalse( $local['temporary'] );
		$this->assertSame( '', $local['reason'] );
		$this->assertSame( [], $this->leftovers() );
	}

	public function test_a_file_url_is_returned_as_it_is() : void {
		$local = Storage\local_copy( 'file:///nonexistent/file.pdf' );

		$this->assertSame( 'file:///nonexistent/file.pdf', $local['path'] );
		$this->assertFalse( $local['temporary'] );
	}

	public function test_an_s3_object_is_downloaded_to_a_prefixed_private_file() : void {
		$this->queue_s3( $this->s3_head( 5 ), $this->download( 'bytes' ) );

		$local = Storage\local_copy( self::PATH );

		$this->assertTrue( $local['temporary'] );
		$this->assertSame( '', $local['reason'] );
		$this->assertSame( 'bytes', file_get_contents( $local['path'] ) );
		$this->assertSame( [ basename( $local['path'] ) ], $this->leftovers() );
		$this->assert_copy_was_made_in_the_temp_dir();
		$this->assertSame( 'GetObject', $this->s3_command_names()[1] );
	}

	public function test_a_download_of_the_wrong_size_is_deleted() : void {
		$this->queue_s3( $this->s3_head( 10 ), $this->download( 'short' ) );

		$local = Storage\local_copy( self::PATH );

		$this->assertSame( '', $local['path'] );
		$this->assertSame( 'download', $local['reason'] );
		$this->assertSame( [], $this->leftovers() );
	}

	public function test_a_failed_download_is_deleted() : void {
		$this->queue_s3( $this->s3_head( 5 ), $this->s3_error( 'GetObject', 'InternalError', 500 ) );

		$local = Storage\local_copy( self::PATH );

		$this->assertSame( 'download', $local['reason'] );
		$this->assertSame( [], $this->leftovers() );
	}

	public function test_a_file_without_a_known_size_is_not_downloaded() : void {
		$this->queue_s3( $this->s3_error( 'HeadObject', 'InternalError', 500 ) );

		$this->assertSame( 'download', Storage\local_copy( self::PATH )['reason'] );
		$this->assertSame( [], $this->leftovers() );
	}

	public function test_too_little_free_space_reports_what_is_needed_and_free() : void {
		\Patchwork\redefine( 'disk_free_space', fn() => 10 * 1024 * 1024.0 );
		$this->queue_s3( $this->s3_head( 5 ) );

		$local = Storage\local_copy( self::PATH );

		$this->assertSame( '', $local['path'] );
		$this->assertSame( 'temp_space', $local['reason'] );
		$this->assertSame( 5 + 16 * 1024 * 1024, $local['needed'] );
		$this->assertSame( 10 * 1024 * 1024, $local['free'] );
		$this->assertSame( [ 'HeadObject' ], $this->s3_command_names() );
		$this->assertSame( [], $this->leftovers() );
	}

	public function test_exactly_the_size_plus_the_headroom_is_enough() : void {
		\Patchwork\redefine( 'disk_free_space', fn() => (float) ( 5 + 16 * 1024 * 1024 ) );
		$this->queue_s3( $this->s3_head( 5 ), $this->download( 'bytes' ) );

		$local = Storage\local_copy( self::PATH );

		$this->assertTrue( $local['temporary'] );
		Storage\release_local_copy( $local );
	}

	public function test_unknown_free_space_does_not_stop_the_copy() : void {
		\Patchwork\redefine( 'disk_free_space', fn() => false );
		$this->queue_s3( $this->s3_head( 5 ), $this->download( 'bytes' ) );

		$local = Storage\local_copy( self::PATH );

		$this->assertTrue( $local['temporary'] );
		Storage\release_local_copy( $local );
	}

	public function test_a_stream_wrapper_file_is_copied_through_its_stream() : void {
		DirectoryStreamWrapper::register( 'hmpcdir', $this->temp_dir . '-remote' );
		mkdir( $this->temp_dir . '-remote/uploads', 0777, true );
		file_put_contents( $this->temp_dir . '-remote/uploads/doc.pdf', 'remote bytes' );

		try {
			$local = Storage\local_copy( 'hmpcdir://uploads/doc.pdf' );

			$this->assertTrue( $local['temporary'] );
			$this->assertSame( 'remote bytes', file_get_contents( $local['path'] ) );
			$this->assertStringStartsWith( HM_MEDIA_PII_CLEANER_TEMP_PREFIX, basename( $local['path'] ) );
			$this->assertSame( 0600, fileperms( $local['path'] ) & 0777 );
			Storage\release_local_copy( $local );
		} finally {
			DirectoryStreamWrapper::unregister( 'hmpcdir' );
			@unlink( $this->temp_dir . '-remote/uploads/doc.pdf' );
			@rmdir( $this->temp_dir . '-remote/uploads' );
			@rmdir( $this->temp_dir . '-remote' );
		}
	}

	/**
	 * Answers for a PDF on remote storage up to and including the download.
	 *
	 * @return array<int, mixed>
	 */
	private function read_answers( string $source ) : array {
		return [ $this->s3_head( strlen( $source ) ), $this->download( $source ) ];
	}

	public function test_a_pdf_on_remote_storage_is_cleaned_from_a_copy_that_is_then_deleted() : void {
		$source = $this->leaky_pdf();
		$bodies = [];
		$this->queue_s3(
			...$this->read_answers( $source ),
			...[
				$this->s3_acl( 'private' ),
				$this->s3_put_recording( $bodies ),
				function () use ( &$bodies ) : Result {
					return $this->s3_head( strlen( $bodies[0] ) );
				},
				function () use ( &$bodies ) : Result {
					return $this->s3_body( $bodies[0] );
				},
			]
		);

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertTrue( $outcome['ok'], $outcome['reason'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertStringNotContainsString( 'INFO-AUTHOR-MARKER', $this->everything_in( $bodies[0] ) );
		$this->assert_copy_was_made_in_the_temp_dir();
		$this->assertSame( [], $this->leftovers() );
	}

	public function test_a_dry_run_reads_a_copy_and_deletes_it_without_writing() : void {
		$source = $this->leaky_pdf();
		$this->queue_s3( ...$this->read_answers( $source ) );

		$outcome = Pdf\sanitize_attachment( 1, true );

		$this->assertTrue( $outcome['ok'], $outcome['reason'] );
		$this->assertSame( [], $this->meta );
		$this->assert_copy_was_made_in_the_temp_dir();
		$this->assertSame( [], $this->leftovers() );
		$this->assertNotContains( 'PutObject', $this->s3_command_names() );
	}

	public function test_the_copy_is_deleted_when_the_pdf_is_refused() : void {
		$source = (string) file_get_contents( $this->fixture_dir() . '/encrypted-user.pdf' );
		$this->queue_s3( ...$this->read_answers( $source ) );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertFalse( $outcome['ok'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertStringContainsString( 'Encrypted PDF', $outcome['reason'] );
		$this->assert_copy_was_made_in_the_temp_dir();
		$this->assertSame( [], $this->leftovers() );
	}

	public function test_the_copy_is_deleted_when_the_pdf_cannot_be_read() : void {
		$source = (string) file_get_contents( $this->fixture_dir() . '/damaged-xref.pdf' );
		$this->queue_s3( ...$this->read_answers( $source ) );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertSame( "Couldn't read the PDF structure (bad_offset).", $outcome['reason'] );
		$this->assertSame( [], $this->leftovers() );
	}

	public function test_the_copy_is_deleted_when_the_rewrite_throws() : void {
		$objects = $this->page_objects();

		for ( $number = 7; $number < 3007; $number++ ) {
			$objects[ $number ] = "<< /K $number >>";
		}
		$source = $this->classic_pdf( $objects );
		$this->queue_s3( ...$this->read_answers( $source ) );
		\Patchwork\redefine( 'ini_get', fn( string $name ) => 'memory_limit' === $name ? '18M' : \Patchwork\relay() );
		\Patchwork\redefine( 'memory_get_usage', fn() => 0 );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $outcome['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assert_copy_was_made_in_the_temp_dir();
		$this->assertSame( [], $this->leftovers() );
	}

	public function test_the_copy_is_deleted_when_an_error_escapes() : void {
		$source = $this->leaky_pdf();
		$this->queue_s3( ...$this->read_answers( $source ) );
		\Patchwork\redefine(
			'HM\\MediaPiiCleaner\\Pdf\\count_pages',
			static function () : ?int {
				throw new \LogicException( 'count failed' );
			}
		);

		try {
			Pdf\sanitize_attachment( 1, true, [] );
			$this->fail( 'The error was swallowed.' );
		} catch ( \LogicException $e ) {
			$this->assertSame( 'count failed', $e->getMessage() );
		}

		$this->assertSame( [], $this->leftovers() );
	}

	public function test_too_little_free_space_fails_the_attachment_without_quarantine_and_the_next_run_cleans_it() : void {
		$source = $this->leaky_pdf();
		$free   = 3 * 1024 * 1024.0;
		\Patchwork\redefine( 'disk_free_space', static function () use ( &$free ) {
			return $free;
		} );
		$this->quarantine = true;
		$this->queue_s3( $this->s3_head( strlen( $source ) ) );

		$outcome = Pdf\sanitize_attachment( 1 );

		$expected = sprintf( 'Not enough free temporary disk space to read this PDF (needs %s, %s free).', size_format( strlen( $source ) + 16 * 1024 * 1024 ), size_format( 3 * 1024 * 1024 ) );
		$this->assertFalse( $outcome['ok'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FAILED, $outcome['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FAILED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertSame( $expected, $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		$this->assertSame( $expected, $outcome['reason'] );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta, 'Nothing is quarantined.' );
		$this->assertSame( [ 'HeadObject' ], $this->s3_command_names(), 'The object is left where it is.' );
		$this->assertSame( '', RenderGuard\filter_attachment_url( 'https://example.test/uploads/file.pdf', 1 ), 'The URL is hidden while quarantine is on.' );
		$this->assertSame( [], $this->leftovers() );

		// The next run has room, finds the file in place and cleans it.
		$free   = 1.0e12;
		$bodies = [];
		Storage\flush_cache();
		$this->queue_s3(
			...$this->read_answers( $source ),
			...[
				$this->s3_acl( 'private' ),
				$this->s3_put_recording( $bodies ),
				function () use ( &$bodies ) : Result {
					return $this->s3_head( strlen( $bodies[0] ) );
				},
				function () use ( &$bodies ) : Result {
					return $this->s3_body( $bodies[0] );
				},
			]
		);

		$second = Pdf\sanitize_attachment( 1 );

		$this->assertTrue( $second['ok'], $second['reason'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertSame( [], $this->leftovers() );
		$this->assertSame( [], Storage\temp_files_to_delete(), 'No copy is left on the shutdown list.' );
	}

	public function test_a_failed_download_fails_the_attachment() : void {
		$source = $this->leaky_pdf();
		$this->queue_s3( $this->s3_head( strlen( $source ) ), $this->s3_error( 'GetObject', 'InternalError', 500 ) );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FAILED, $outcome['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FAILED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertStringStartsWith( 'The PDF could not be downloaded for checking.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		$this->assertSame( [], $this->leftovers() );
	}

	public function test_a_flagged_attachment_that_cannot_be_copied_keeps_its_status_and_detail() : void {
		$source = $this->leaky_pdf();
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_FLAGGED;
		$this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] = 'An earlier reason.';
		$this->queue_s3( $this->s3_head( strlen( $source ) ), $this->s3_error( 'GetObject', 'InternalError', 500 ) );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $outcome['status'] );
		$this->assertSame( 'The PDF could not be downloaded for checking.', $outcome['reason'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertSame( 'An earlier reason.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
	}

	public function test_a_dry_run_reports_the_failed_outcome_without_recording_it() : void {
		$source = $this->leaky_pdf();
		$this->queue_s3( $this->s3_head( strlen( $source ) ), $this->s3_error( 'GetObject', 'InternalError', 500 ) );

		$outcome = Pdf\sanitize_attachment( 1, true );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FAILED, $outcome['status'] );
		$this->assertSame( [], $this->meta );
	}

	public function test_a_large_file_needs_room_in_the_system_temp_dir_for_the_output() : void {
		$size = 9 * 1024 * 1024;
		\Patchwork\redefine( 'disk_free_space', fn( string $directory ) => rtrim( $directory, '/' ) === rtrim( sys_get_temp_dir(), '/' ) ? 20.0 * 1024 * 1024 : 1.0e12 );
		$this->queue_s3( $this->s3_head( $size ) );

		$local = Storage\local_copy( self::PATH );

		$this->assertSame( 'temp_space', $local['reason'] );
		$this->assertSame( $size + 16 * 1024 * 1024, $local['needed'] );
		$this->assertSame( 20 * 1024 * 1024, $local['free'] );
	}

	public function test_a_small_file_does_not_need_room_in_the_system_temp_dir() : void {
		\Patchwork\redefine( 'disk_free_space', fn( string $directory ) => rtrim( $directory, '/' ) === rtrim( sys_get_temp_dir(), '/' ) ? 0.0 : 1.0e12 );
		$this->queue_s3( $this->s3_head( 5 ), $this->download( 'bytes' ) );

		$local = Storage\local_copy( self::PATH );

		$this->assertTrue( $local['temporary'] );
		Storage\release_local_copy( $local );
	}

	public function test_a_temp_dir_inside_a_served_directory_is_not_used() : void {
		$GLOBALS['hm_test_upload_basedir'] = $this->temp_dir;
		$this->queue_s3( $this->s3_head( 5 ), $this->download( 'bytes' ) );

		try {
			$local = Storage\local_copy( self::PATH );
		} finally {
			unset( $GLOBALS['hm_test_upload_basedir'] );
		}

		$this->assertTrue( $local['temporary'] );
		$this->assertSame( realpath( sys_get_temp_dir() ), realpath( dirname( $local['path'] ) ) );
		$this->assertSame( [], $this->leftovers() );
		Storage\release_local_copy( $local );
	}

	public function test_output_that_cannot_be_held_in_a_temporary_stream_fails_the_attachment() : void {
		$source = $this->leaky_pdf();
		$this->queue_s3( ...$this->read_answers( $source ) );
		\Patchwork\redefine(
			'HM\\MediaPiiCleaner\\Pdf\\Rewrite\\Document::from_string',
			static function () : never {
				throw new Pdf\Rewrite\Exception( Pdf\Rewrite\Exception::TEMP_SPACE, 'No room.' );
			}
		);

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FAILED, $outcome['status'] );
		$this->assertStringStartsWith( 'Not enough free temporary disk space to check this PDF.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		$this->assertNotContains( 'PutObject', $this->s3_command_names() );
		$this->assertSame( [], $this->leftovers() );
	}

	public function test_a_local_pdf_is_never_deleted_as_a_copy() : void {
		$path = $this->temp_file( (string) file_get_contents( $this->fixture_dir() . '/damaged-xref.pdf' ) );
		Functions\when( 'get_attached_file' )->justReturn( $path );

		$refused = Pdf\sanitize_attachment( 1 );
		$this->assertFalse( $refused['ok'] );
		$this->assertFileExists( $path );

		$dry_run = Pdf\sanitize_attachment( 1, true );
		$this->assertFalse( $dry_run['ok'] );
		$this->assertFileExists( $path );
	}
}
