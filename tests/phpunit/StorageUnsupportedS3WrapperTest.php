<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\RenderGuard;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\DirectoryStreamWrapper;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/Stubs/DirectoryStreamWrapper.php';

/**
 * An `s3://` wrapper that isn't S3 Uploads 3's, such as S3 Uploads 2 or the
 * AWS SDK's own, with S3 Uploads' local mode off. Each test runs in its own
 * process so the `\S3_Uploads\Plugin` class is never loaded and the local mode
 * constant is set only where a test sets it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class StorageUnsupportedS3WrapperTest extends TestCase {

	private string $scratch = '';

	protected function setUp() : void {
		parent::setUp();

		$this->scratch = sys_get_temp_dir() . '/hmpc-unsupported-s3-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->scratch . '/bucket/uploads/2026/01', 0777, true );
		DirectoryStreamWrapper::register( 's3', $this->scratch );
		file_put_contents( $this->scratch . '/bucket/uploads/2026/01/doc.pdf', 'unsafe bytes' );
		file_put_contents( $this->scratch . '/bucket/uploads/2026/01/doc-150x150.jpg', 'unsafe thumb' );
		mkdir( $this->scratch . '/private' );
	}

	protected function tearDown() : void {
		DirectoryStreamWrapper::unregister( 's3' );

		foreach ( glob( $this->scratch . '/{bucket/uploads/2026/01,private}/*', GLOB_BRACE ) as $file ) {
			unlink( $file );
		}

		foreach ( [ '/bucket/uploads/2026/01', '/bucket/uploads/2026', '/bucket/uploads', '/bucket', '/private', '' ] as $directory ) {
			@rmdir( $this->scratch . $directory );
		}

		parent::tearDown();
	}

	private function doc() : string {
		return 's3://bucket/uploads/2026/01/doc.pdf';
	}

	private function stored( string $name ) : ?string {
		$data = @file_get_contents( $this->scratch . '/' . $name );

		return false === $data ? null : $data;
	}

	public function test_the_path_has_no_backend() : void {
		$this->assertFalse( class_exists( '\S3_Uploads\Plugin' ) );
		$this->assertFalse( Storage\is_client_backed( $this->doc() ) );
		$this->assertTrue( Storage\is_unsupported_s3_path( $this->doc() ) );
	}

	public function test_its_state_is_unknown_even_for_a_file_that_exists() : void {
		$this->assertTrue( file_exists( $this->doc() ) );
		$this->assertSame( 'unknown', Storage\state( $this->doc() ) );
		$this->assertSame( 'unknown', Storage\state( 's3://bucket/uploads/absent.pdf' ) );
	}

	public function test_it_is_never_written() : void {
		$this->assertFalse( Storage\write( $this->doc(), 'sanitized bytes' ) );

		$this->assertSame( 'unsafe bytes', $this->stored( 'bucket/uploads/2026/01/doc.pdf' ) );
		$this->assertSame( [], Files\take_replaced_paths() );
	}

	public function test_it_is_never_deleted() : void {
		$this->assertFalse( Storage\delete( $this->doc() ) );
		$this->assertFalse( Storage\delete( 's3://bucket/uploads/absent.pdf' ) );

		$this->assertSame( 'unsafe bytes', $this->stored( 'bucket/uploads/2026/01/doc.pdf' ) );
	}

	public function test_it_is_never_copied_from_or_to() : void {
		$this->assertFalse( Storage\copy_private( $this->doc(), $this->scratch . '/private/doc.pdf' ) );
		$this->assertFalse( Storage\copy_private( $this->scratch . '/bucket/uploads/2026/01/doc.pdf', 's3://bucket/private/doc.pdf' ) );

		$this->assertNull( $this->stored( 'private/doc.pdf' ) );
		$this->assertNull( $this->stored( 'bucket/private/doc.pdf' ) );
	}

	public function test_it_is_never_moved_from_or_to() : void {
		$this->assertFalse( Storage\move_private( $this->doc(), $this->scratch . '/private/doc.pdf' ) );
		$this->assertFalse( Storage\move_private( $this->scratch . '/bucket/uploads/2026/01/doc.pdf', 's3://bucket/private/doc.pdf' ) );

		$this->assertSame( 'unsafe bytes', $this->stored( 'bucket/uploads/2026/01/doc.pdf' ) );
		$this->assertNull( $this->stored( 'private/doc.pdf' ) );
	}

	public function test_quarantine_moves_nothing_and_writes_no_record() : void {
		$meta = [];
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $attachment_id, string $key, string $value ) use ( &$meta ) : void {
				$meta[ $key ] = $value;
			}
		);
		Functions\when( 'get_attached_file' )->justReturn( $this->doc() );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [ 'sizes' => [ [ 'file' => 'doc-150x150.jpg' ] ] ] );

		$result = Files\quarantine_attachment( 40 );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'Could not confirm the state of 2 file(s); quarantine will be retried.', $result['detail'] );
		$this->assertSame( [], $meta );
		$this->assertSame( 'unsafe bytes', $this->stored( 'bucket/uploads/2026/01/doc.pdf' ) );
		$this->assertSame( 'unsafe thumb', $this->stored( 'bucket/uploads/2026/01/doc-150x150.jpg' ) );
	}

	public function test_an_unsupported_s3_quarantine_directory_leaves_local_files_in_place() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', 's3://bucket/private' );

		$local = $this->scratch . '/private/doc.pdf';
		file_put_contents( $local, 'unsafe bytes' );

		$meta      = [];
		$mkdir_arg = null;
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $attachment_id, string $key ) : string => HM_MEDIA_PII_CLEANER_STATUS_META === $key ? 'flagged' : ''
		);
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $attachment_id, string $key, string $value ) use ( &$meta ) : void {
				$meta[ $key ] = $value;
			}
		);
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'trailingslashit' )->alias( static fn( string $path ) : string => rtrim( $path, '/' ) . '/' );
		Functions\when( 'get_attached_file' )->justReturn( $local );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( string $directory ) use ( &$mkdir_arg ) : bool {
				$mkdir_arg = $directory;

				return false;
			}
		);

		$this->assertTrue( Storage\is_unsupported_s3_path( 's3://bucket/private/41' ) );

		$result = Files\quarantine_attachment( 41 );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'The quarantine directory is an s3:// location this site can\'t write to (needs humanmade/s3-uploads 3.0 or later); quarantine will be retried.', $result['detail'] );
		$this->assertNull( $mkdir_arg );
		$this->assertSame( [], $meta );
		$this->assertSame( 'unsafe bytes', $this->stored( 'private/doc.pdf' ) );
		$this->assertSame( '', RenderGuard\filter_attachment_url( 'https://example.test/uploads/doc.pdf', 41 ) );
	}

	/**
	 * Mock the post meta functions and record what is written.
	 *
	 * @return array<string, string> Reference to the post meta written.
	 */
	private function &record_meta() : array {
		$meta = [];
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $attachment_id, string $key, string $value ) use ( &$meta ) : void {
				$meta[ $key ] = $value;
			}
		);
		Functions\when( 'get_attached_file' )->justReturn( $this->doc() );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

		return $meta;
	}

	public function test_a_pdf_is_flagged_with_the_reason_the_path_is_not_supported() : void {
		$meta = &$this->record_meta();

		$outcome = Pdf\sanitize_attachment( 40 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $outcome['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_UNSUPPORTED_S3_DETAIL, $outcome['reason'] );
		$this->assertStringStartsWith( 's3:// storage is not supported without humanmade/s3-uploads 3.0 or later; file not processed.', $meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertSame( 'unsafe bytes', $this->stored( 'bucket/uploads/2026/01/doc.pdf' ) );
	}

	public function test_an_svg_is_flagged_with_the_reason_the_path_is_not_supported() : void {
		$meta = &$this->record_meta();
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/svg+xml' );

		Images\sanitize_svg_attachment( 40 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertStringStartsWith( HM_MEDIA_PII_CLEANER_UNSUPPORTED_S3_DETAIL, $meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		$this->assertSame( 'unsafe bytes', $this->stored( 'bucket/uploads/2026/01/doc.pdf' ) );
	}

	public function test_it_has_no_size() : void {
		$this->assertTrue( file_exists( $this->doc() ) );
		$this->assertNull( Storage\size( $this->doc() ) );
	}

	public function test_local_mode_keeps_the_path_stat_backed() : void {
		define( 'S3_UPLOADS_USE_LOCAL', true );

		$this->assertFalse( Storage\is_unsupported_s3_path( $this->doc() ) );
		$this->assertSame( 'present', Storage\state( $this->doc() ) );
		$this->assertTrue( Storage\write( $this->doc(), 'sanitized bytes' ) );
		$this->assertSame( 'sanitized bytes', $this->stored( 'bucket/uploads/2026/01/doc.pdf' ) );
		$this->assertTrue( Storage\delete( $this->doc() ) );
		$this->assertNull( $this->stored( 'bucket/uploads/2026/01/doc.pdf' ) );
	}

	public function test_other_schemes_stay_stat_backed() : void {
		DirectoryStreamWrapper::register( 'hmpcother', $this->scratch . '/bucket' );

		try {
			$path = 'hmpcother://uploads/2026/01/doc.pdf';

			$this->assertFalse( Storage\is_unsupported_s3_path( $path ) );
			$this->assertSame( 'present', Storage\state( $path ) );
			$this->assertTrue( Storage\delete( $path ) );
		} finally {
			DirectoryStreamWrapper::unregister( 'hmpcother' );
		}
	}
}
