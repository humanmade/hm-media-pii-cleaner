<?php

namespace HM\MediaPiiCleaner\Tests\Bench;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Dispatcher;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once dirname( __DIR__ ) . '/integration/IntegrationTestCase.php';

/**
 * Counts the S3 requests the plugin sends per attachment, by command name,
 * against Moto. Not part of any test suite; run with `composer bench:s3`.
 *
 * The counts cover what the plugin does (reads, replacements, quarantine).
 * They leave out the requests WordPress core and S3 Uploads send to store the
 * upload and its sub-sizes. Each result is appended to
 * tests/bench/tmp/s3-requests.jsonl or, when
 * `HM_PII_BENCH_S3_OUT` names another file, appended to it as one JSON line.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class S3RequestCountTest extends IntegrationTestCase {

	private const ATTACHMENT_ID = 4242;

	/**
	 * Post meta written during the test.
	 *
	 * @var array<string, string>
	 */
	private array $meta = [];

	protected function setUp() : void {
		// Moto on port 5100 unless the environment names another server.
		if ( ! getenv( 'HM_PII_S3_ENDPOINT' ) ) {
			putenv( 'HM_PII_S3_ENDPOINT=http://127.0.0.1:5100' );
		}

		parent::setUp();

		$this->meta = [];

		Functions\when( 'get_post_meta' )->alias( fn( int $attachment_id, string $key = '' ) : string => $this->meta[ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $attachment_id, string $key, string $value ) : void {
				$this->meta[ $key ] = $value;
			}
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
	}

	private function report( string $scenario, string $step ) : void {
		$counts = array_count_values( $this->command_names() );
		ksort( $counts );
		$line = json_encode(
			[
				'scenario' => $scenario,
				'step'     => $step,
				'total'    => array_sum( $counts ),
				'commands' => $counts,
				'status'   => $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] ?? '',
			]
		);

		$out = getenv( 'HM_PII_BENCH_S3_OUT' );
		$out = is_string( $out ) && '' !== $out ? $out : __DIR__ . '/tmp/s3-requests.jsonl';

		if ( ! is_dir( dirname( $out ) ) ) {
			mkdir( dirname( $out ), 0777, true );
		}

		file_put_contents( $out, $line . "\n", FILE_APPEND );
	}

	private function corpus( string $name ) : string {
		return (string) file_get_contents( dirname( __DIR__ ) . '/corpus/fixtures/generated/' . $name );
	}

	/**
	 * A small JPEG with EXIF, GPS and XMP, written by GD and exiftool.
	 */
	private function jpeg() : string {
		$path  = tempnam( sys_get_temp_dir(), 'hmpc-bench-' ) . '.jpg';
		$image = imagecreatetruecolor( 200, 150 );
		imagejpeg( $image, $path, 85 );
		exec( 'exiftool -q -overwrite_original -Make=BenchCam -GPSLatitude=51.5 -GPSLatitudeRef=N -XMP-dc:Creator=Bench-Person ' . escapeshellarg( $path ) . ' 2>&1', $unused, $status );

		if ( 0 !== $status ) {
			$this->markTestSkipped( 'exiftool is needed to write the EXIF and XMP of the test JPEG.' );
		}

		$bytes = (string) file_get_contents( $path );
		unlink( $path );

		return $bytes;
	}

	/**
	 * Seed a JPEG with three sub-sizes and point the attachment at it.
	 *
	 * @return array Attachment metadata.
	 */
	private function seed_jpeg_with_sub_sizes() : array {
		$bytes = $this->jpeg();
		$files = [ 'photo.jpg', 'photo-150x150.jpg', 'photo-300x225.jpg', 'photo-1024x768.jpg' ];

		foreach ( $files as $file ) {
			$this->seed( 'uploads/2026/01/' . $file, $bytes, [ 'ACL' => 'public-read', 'ContentType' => 'image/jpeg' ] );
		}

		$metadata = [
			'sizes' => [
				[ 'file' => 'photo-150x150.jpg' ],
				[ 'file' => 'photo-300x225.jpg' ],
				[ 'file' => 'photo-1024x768.jpg' ],
			],
		];
		Functions\when( 'get_attached_file' )->justReturn( $this->url( 'uploads/2026/01/photo.jpg' ) );
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/jpeg' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( $metadata );

		return $metadata;
	}

	/**
	 * Without EWWW only the priority-20 callback is registered.
	 */
	public function test_jpeg_upload_with_three_sub_sizes_without_ewww() : void {
		$metadata = $this->seed_jpeg_with_sub_sizes();

		Dispatcher\sanitize_and_verify( $metadata, self::ATTACHMENT_ID );
		$this->report( 'jpeg-3-sub-sizes-without-ewww', 'priority 20 pass (the only pass)' );
		$this->assertSame( 'sanitized', $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] ?? '' );
	}

	/**
	 * With EWWW active the priority-7 callback runs first, then priority 20.
	 */
	public function test_jpeg_upload_with_three_sub_sizes_with_ewww() : void {
		$metadata = $this->seed_jpeg_with_sub_sizes();

		Dispatcher\sanitize_images_before_ewww( $metadata, self::ATTACHMENT_ID );
		$this->report( 'jpeg-3-sub-sizes-with-ewww', 'priority 7 pass (does the work)' );
		$this->assertSame( 'sanitized', $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] ?? '' );

		$this->history->clear();
		Dispatcher\sanitize_and_verify( $metadata, self::ATTACHMENT_ID );
		$this->report( 'jpeg-3-sub-sizes-with-ewww', 'priority 20 pass (verifies again)' );
	}

	public function test_clean_pdf() : void {
		$key = 'uploads/2026/01/report.pdf';
		$this->seed( $key, $this->corpus( 'office-metadata.pdf' ), [ 'ACL' => 'public-read', 'ContentType' => 'application/pdf' ] );
		Functions\when( 'get_attached_file' )->justReturn( $this->url( $key ) );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

		$outcome = Pdf\sanitize_attachment( self::ATTACHMENT_ID, false, [] );
		$this->report( 'pdf-sanitized', 'sanitize_attachment' );
		$this->assertTrue( $outcome['ok'], $outcome['reason'] );
	}

	private function flagged_pdf( string $scenario ) : void {
		$key = 'uploads/2026/01/report.pdf';
		$this->seed( $key, $this->corpus( 'encrypted-user.pdf' ), [ 'ACL' => 'public-read', 'ContentType' => 'application/pdf' ] );
		Functions\when( 'get_attached_file' )->justReturn( $this->url( $key ) );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

		$outcome = Pdf\sanitize_attachment( self::ATTACHMENT_ID, false, [] );
		$this->report( $scenario, 'sanitize_attachment' );
		$this->assertSame( 'flagged', $outcome['status'] );
	}

	public function test_flagged_pdf_with_quarantine_off() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->andReturn( false );
		$this->flagged_pdf( 'pdf-flagged-quarantine-off' );
	}

	public function test_flagged_pdf_quarantined_to_the_temporary_directory() : void {
		$scratch                     = sys_get_temp_dir() . '/hmpc-bench-temp-' . bin2hex( random_bytes( 6 ) );
		$GLOBALS['hm_test_temp_dir'] = $scratch;

		try {
			$this->flagged_pdf( 'pdf-flagged-quarantine-temp-dir' );
			$this->assertNotSame( '', $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] ?? '' );
		} finally {
			unset( $GLOBALS['hm_test_temp_dir'] );
			$this->remove_directory( $scratch );
		}
	}

	public function test_flagged_pdf_quarantined_to_an_s3_directory() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', $this->url( 'quarantine' ) );
		$this->flagged_pdf( 'pdf-flagged-quarantine-s3-dir' );
		$this->assertSame( $this->url( 'quarantine/' . self::ATTACHMENT_ID ), $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] ?? '' );
	}

	private function remove_directory( string $directory ) : void {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		foreach ( scandir( $directory ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$path = $directory . '/' . $entry;
			is_dir( $path ) ? $this->remove_directory( $path ) : unlink( $path );
		}

		rmdir( $directory );
	}
}
