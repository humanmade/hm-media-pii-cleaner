<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Ooxml;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\RenderGuard;
use HM\MediaPiiCleaner\Status;
use HM\MediaPiiCleaner\Tests\Stubs\S3Mock;
use HM\MediaPiiCleaner\Video;

require_once __DIR__ . '/Stubs/S3Mock.php';

/**
 * The `unavailable` status: attachments whose files can't be found, and
 * generated sizes that don't exist.
 */
class UnavailableStatusTest extends TestCase {

	use S3Mock;

	/**
	 * Post meta written during a test.
	 *
	 * @var array<string, string>
	 */
	private array $meta = [];

	/**
	 * Files created during a test.
	 *
	 * @var string[]
	 */
	private array $cleanup = [];

	protected function setUp() : void {
		parent::setUp();
		$this->set_up_s3();
		$this->meta = [];
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'delete_post_meta' )->justReturn( true );
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $attachment_id, string $key, string $value ) : void {
				$this->meta[ $key ] = $value;
			}
		);
	}

	protected function tearDown() : void {
		foreach ( $this->cleanup as $path ) {
			@chmod( $path, 0600 );
			@unlink( $path );
		}

		try {
			$this->assert_s3_queue_used();
		} finally {
			$this->tear_down_s3();
			parent::tearDown();
		}
	}

	private function recorded_status() : string {
		return $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] ?? '';
	}

	private function png_bytes() : string {
		return (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' );
	}

	private function temp_file( string $contents ) : string {
		$path = tempnam( sys_get_temp_dir(), 'hmpc-unavailable-' );
		file_put_contents( $path, $contents );
		$this->cleanup[] = $path;

		return $path;
	}

	private function passthrough_stripper() : callable {
		return static fn( string $data ) : array => [
			'data'            => $data,
			'stripped_chunks' => 0,
		];
	}

	public function test_unavailable_status_is_never_quarantined() : void {
		// Quarantine starts by reading the quarantine meta, so an unmocked-call failure shows a regression.
		Functions\expect( 'get_post_meta' )->never();

		Status\set_status( 11, HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->recorded_status() );
		$this->assertSame( HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL, $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
	}

	public function test_render_guard_allows_an_unavailable_attachment() : void {
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'get_post_meta' )->justReturn( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE );

		$this->assertTrue( RenderGuard\is_attachment_sanitized( 12 ) );
		$this->assertSame( 'https://example.test/uploads/file.pdf', RenderGuard\filter_attachment_url( 'https://example.test/uploads/file.pdf', 12 ) );
	}

	public function test_media_column_labels_the_status_neutrally() : void {
		Functions\when( 'get_post_meta' )->justReturn( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE );

		ob_start();
		Status\render_media_column( 'hm_media_pii_cleaner_status', 13 );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'File not available', $html );
	}

	public function test_admin_notice_counts_unavailable_files_separately() : void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/upload.php' );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( '_n' )->alias(
			static fn( string $single, string $plural, int $number ) : string => 1 === $number ? $single : $plural
		);
		$post_statuses = [];
		Functions\when( 'get_post_stati' )->justReturn( [ 'publish' => 'publish', 'inherit' => 'inherit', 'trash' => 'trash' ] );
		Functions\when( 'get_posts' )->alias(
			static function ( array $args ) use ( &$post_statuses ) : array {
				$post_statuses[] = $args['post_status'];

				return [ HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE ] === $args['meta_query'][0]['value'] ? [ 1, 2 ] : [];
			}
		);

		ob_start();
		Status\render_admin_notice();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'notice-info', $html );
		$this->assertStringContainsString( '2 files were not available to sanitize', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );
		$this->assertSame( [ 'publish', 'inherit', 'trash' ], array_values( $post_statuses[0] ), 'The notice looks at every post status.' );
	}

	public function test_pdf_with_missing_file_is_unavailable_not_flagged() : void {
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/missing.pdf' );

		$result = Pdf\sanitize_attachment( 14 );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $result['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->recorded_status() );
	}

	public function test_pdf_dry_run_with_missing_file_persists_nothing() : void {
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/missing.pdf' );

		$result = Pdf\sanitize_attachment( 15, true );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $result['status'] );
		$this->assertSame( [], $this->meta );
	}

	public function test_video_and_ooxml_with_missing_files_are_unavailable() : void {
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/missing.mp4' );

		Video\sanitize_video_attachment( 16, [] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->recorded_status() );

		$this->meta = [];
		Ooxml\sanitize_ooxml_attachment( 17, [] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->recorded_status() );
	}

	public function test_attachment_without_an_attached_file_is_unavailable() : void {
		Functions\when( 'get_attached_file' )->justReturn( false );

		Images\sanitize_gif_attachment( 18, [] );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->recorded_status() );
	}

	public function test_missing_generated_size_is_skipped_without_flagging() : void {
		$main = $this->temp_file( $this->png_bytes() );
		Functions\when( 'get_attached_file' )->justReturn( $main );

		Images\strip_chunked_image_attachment(
			19,
			[ 'sizes' => [ 'thumbnail' => [ 'file' => 'hmpc-does-not-exist-150x150.png' ] ] ],
			$this->passthrough_stripper(),
			'stripped_chunks',
			'PNG'
		);

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, $this->recorded_status() );
		$this->assertStringContainsString( '1 generated size file(s) not found; skipped.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
	}

	public function test_unreadable_generated_size_still_flags() : void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'File permissions are not enforced for root.' );
		}

		$main = $this->temp_file( $this->png_bytes() );
		$size = $this->temp_file( $this->png_bytes() );
		chmod( $size, 0000 );
		Functions\when( 'get_attached_file' )->justReturn( $main );
		// A flagged status quarantines; report the attachment as already quarantined so no files move.
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $attachment_id, string $key ) : string => HM_MEDIA_PII_CLEANER_QUARANTINE_META === $key ? '/quarantine' : ''
		);

		Images\strip_chunked_image_attachment(
			20,
			[ 'sizes' => [ 'thumbnail' => [ 'file' => basename( $size ) ] ] ],
			$this->passthrough_stripper(),
			'stripped_chunks',
			'PNG'
		);

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->recorded_status() );
	}

	public function test_missing_pdf_preview_is_skipped_without_flagging() : void {
		$pdf = $this->temp_file( '%PDF-1.4' );
		Functions\when( 'get_attached_file' )->justReturn( $pdf );

		$result = Images\sanitize_pdf_preview_images(
			21,
			[ 'sizes' => [ 'full' => [ 'file' => 'hmpc-does-not-exist-pdf.jpg', 'mime-type' => 'image/jpeg' ] ] ]
		);

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertStringContainsString( '1 generated size file(s) not found; skipped.', $result['detail'] );
		$this->assertStringContainsString( 'from 0 PDF preview JPEG', $result['detail'] );
	}

	/**
	 * Report the attachment as already quarantined, so flagging it moves no files.
	 */
	private function stub_quarantined() : void {
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $attachment_id, string $key ) : string => HM_MEDIA_PII_CLEANER_QUARANTINE_META === $key ? '/quarantine' : ''
		);
	}

	private function unreadable_file() : ?string {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'File permissions are not enforced for root.' );
		}

		$path = $this->temp_file( $this->png_bytes() );
		chmod( $path, 0000 );

		return $path;
	}

	public function test_unreadable_main_file_is_flagged_not_unavailable() : void {
		$this->stub_quarantined();
		Functions\when( 'get_attached_file' )->justReturn( $this->unreadable_file() );

		Images\sanitize_gif_attachment( 22, [] );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->recorded_status() );
		$this->assertStringContainsString( 'Unable to open the attachment file for reading', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
	}

	public function test_unreadable_pdf_and_svg_are_flagged_not_unavailable() : void {
		$this->stub_quarantined();
		Functions\when( 'get_attached_file' )->justReturn( $this->unreadable_file() );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

		set_error_handler( static fn() : bool => true ); // The PDF parser warns when it can't open the file.

		try {
			$result = Pdf\sanitize_attachment( 23 );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $result['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->recorded_status() );

		$this->meta = [];
		Images\sanitize_svg_attachment( 24 );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->recorded_status() );
	}

	public function test_s3_main_file_that_returns_403_is_flagged() : void {
		$this->queue_s3(
			$this->s3_error( 'HeadObject', 'AccessDenied', 403 ),
			$this->s3_error( 'HeadObject', 'AccessDenied', 403 )
		);
		$this->stub_quarantined();
		Functions\when( 'get_attached_file' )->justReturn( 's3://bucket/uploads/a.gif' );

		Images\sanitize_gif_attachment( 25, [ 'sizes' => [ 'thumbnail' => [ 'file' => 'a-150x150.gif' ] ] ] );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->recorded_status() );
		$this->assertSame( [ 'HeadObject', 'HeadObject' ], $this->s3_command_names(), 'The main file and its size are both looked up.' );
	}

	public function test_s3_main_file_that_is_missing_is_unavailable() : void {
		$this->queue_s3( $this->s3_error( 'HeadObject', 'NoSuchKey', 404 ) );
		Functions\when( 'get_attached_file' )->justReturn( 's3://bucket/uploads/missing.gif' );

		Images\sanitize_gif_attachment( 26, [] );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->recorded_status() );
		$this->assertSame( [ 'HeadObject' ], $this->s3_command_names() );
	}

	public function test_each_upload_run_and_each_cli_attachment_starts_without_kept_head_answers() : void {
		$path = 's3://bucket/uploads/doc.pdf';
		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'get_post' )->alias( static fn( int $id ) => new \WP_Post( [ 'ID' => $id, 'post_type' => 'attachment', 'post_mime_type' => 'application/pdf' ] ) );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );

		// The object was there when it was last looked at, and is gone when the next run starts.
		$this->queue_s3( $this->s3_head( 4 ), $this->s3_error( 'HeadObject', 'NoSuchKey', 404 ) );
		$this->assertSame( 'present', \HM\MediaPiiCleaner\Storage\state( $path ) );
		\HM\MediaPiiCleaner\Dispatcher\sanitize_and_verify( [], 28 );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->recorded_status() );

		$this->meta = [];
		\HM\MediaPiiCleaner\Storage\flush_cache();
		$this->queue_s3( $this->s3_head( 4 ), $this->s3_error( 'HeadObject', 'NoSuchKey', 404 ) );
		$this->assertSame( 'present', \HM\MediaPiiCleaner\Storage\state( $path ) );
		$previous_wpdb   = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new \HM\MediaPiiCleaner\Tests\Stubs\FakeWpdb();
		try {
			\HM\MediaPiiCleaner\Cli\walk_attachments( [ '29' ], [], 'application/pdf', static fn( \WP_Post $attachment ) => Pdf\sanitize_attachment( $attachment->ID ) );
		} finally {
			$GLOBALS['wpdb'] = $previous_wpdb;
		}
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->recorded_status() );
	}

	public function test_s3_generated_size_that_returns_404_is_skipped_and_one_that_errors_is_not() : void {
		Functions\when( 'get_attached_file' )->justReturn( 's3://bucket/uploads/doc.pdf' );

		// A size that returns 404 is skipped.
		$this->queue_s3( $this->s3_error( 'HeadObject', 'NoSuchKey', 404 ) );
		$result = Images\sanitize_pdf_preview_images(
			27,
			[ 'sizes' => [ 'full' => [ 'file' => 'absent.jpg', 'mime-type' => 'image/jpeg' ] ] ]
		);
		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertStringContainsString( '1 generated size file(s) not found; skipped.', $result['detail'] );

		// A size whose HEAD fails with anything but a 404 is not treated as missing.
		$this->queue_s3( $this->s3_error( 'HeadObject', 'InternalError', 500 ) );
		$result = Images\sanitize_pdf_preview_images(
			27,
			[ 'sizes' => [ 'full' => [ 'file' => 'broken.jpg', 'mime-type' => 'image/jpeg' ] ] ]
		);
		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'not readable', $result['detail'] );
		$this->assertSame( [ 'HeadObject', 'HeadObject' ], $this->s3_command_names() );
	}

	/**
	 * Serve the given post meta, as the database would hold it before a re-run.
	 *
	 * @param array<string, string> $stored Meta values keyed by meta key.
	 */
	private function stub_stored_meta( array $stored ) : void {
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $attachment_id, string $key ) : string => $stored[ $key ] ?? ''
		);
	}

	public function test_a_rerun_does_not_downgrade_a_quarantined_flagged_attachment() : void {
		$this->stub_stored_meta(
			[
				HM_MEDIA_PII_CLEANER_STATUS_META     => HM_MEDIA_PII_CLEANER_STATUS_FLAGGED,
				HM_MEDIA_PII_CLEANER_QUARANTINE_META => '/private/quarantine/30',
			]
		);
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		// The files were moved to quarantine, so the attached file is gone.
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/moved-to-quarantine.pdf' );

		Images\sanitize_gif_attachment( 30, [] );
		Video\sanitize_video_attachment( 30, [] );
		Ooxml\sanitize_ooxml_attachment( 30, [] );
		Images\sanitize_svg_attachment( 30 );
		Images\strip_chunked_image_attachment( 30, [], $this->passthrough_stripper(), 'stripped_chunks', 'PNG' );

		$this->assertSame( [], $this->meta, 'Status and detail must not be rewritten.' );
		$this->assertFalse( RenderGuard\is_attachment_sanitized( 30 ) );
		$this->assertSame( '', RenderGuard\filter_attachment_url( 'https://example.test/uploads/doc.pdf', 30 ) );
	}

	public function test_a_rerun_reports_the_pdf_as_already_flagged() : void {
		$this->stub_stored_meta(
			[
				HM_MEDIA_PII_CLEANER_STATUS_META     => HM_MEDIA_PII_CLEANER_STATUS_FLAGGED,
				HM_MEDIA_PII_CLEANER_QUARANTINE_META => '/private/quarantine/31',
			]
		);
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/moved-to-quarantine.pdf' );

		$result = Pdf\sanitize_attachment( 31 );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $result['status'] );
		$this->assertStringContainsString( 'already flagged', $result['reason'] );
		$this->assertSame( [], $this->meta );
	}

	public function test_failed_status_is_kept_even_without_a_quarantine_record() : void {
		$this->stub_stored_meta( [ HM_MEDIA_PII_CLEANER_STATUS_META => HM_MEDIA_PII_CLEANER_STATUS_FAILED ] );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/moved-to-quarantine.pdf' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

		$this->assertFalse( Status\record_unavailable( 32, HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL ) );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_STATUS_META, $this->meta, 'The status is not rewritten.' );
	}

	public function test_quarantine_record_alone_keeps_the_status() : void {
		$this->stub_stored_meta( [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'deleted' ] );

		$this->assertFalse( Status\record_unavailable( 33, HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL ) );
		$this->assertSame( [], $this->meta );
	}

	public function test_sanitized_and_unprocessed_attachments_become_unavailable() : void {
		$this->stub_stored_meta( [ HM_MEDIA_PII_CLEANER_STATUS_META => HM_MEDIA_PII_CLEANER_STATUS_SANITIZED ] );
		$this->assertTrue( Status\record_unavailable( 34, HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL ) );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->recorded_status() );

		$this->meta = [];
		$this->stub_stored_meta( [] );
		$this->assertTrue( Status\record_unavailable( 35, HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL ) );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $this->recorded_status() );
	}

	public function test_a_dry_run_predicts_that_a_flagged_attachment_is_left_alone() : void {
		$this->stub_stored_meta(
			[
				HM_MEDIA_PII_CLEANER_STATUS_META     => HM_MEDIA_PII_CLEANER_STATUS_FLAGGED,
				HM_MEDIA_PII_CLEANER_QUARANTINE_META => '/private/quarantine/36',
			]
		);
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/png' );
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/moved-to-quarantine.png' );

		$pdf = Pdf\sanitize_attachment( 36, true );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $pdf['status'] );
		$this->assertStringContainsString( 'already flagged', $pdf['reason'] );

		$image = Images\inspect_chunked_image_attachment( 36, [] );
		$this->assertFalse( $image['ok'] );
		$this->assertTrue( $image['unchanged'] );
		$this->assertArrayNotHasKey( 'unavailable', $image );
		$this->assertStringContainsString( 'already flagged', $image['detail'] );

		$this->assertFalse( Status\record_unavailable( 37, HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL, true ) );
		$this->assertSame( [], $this->meta, 'A dry run never writes.' );
	}

	public function test_a_dry_run_predicts_unavailable_for_an_unprocessed_attachment() : void {
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/png' );
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/missing.png' );

		$this->assertTrue( Status\record_unavailable( 38, HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL, true ) );
		$this->assertTrue( Images\inspect_chunked_image_attachment( 38, [] )['unavailable'] );
		$this->assertSame( [], $this->meta, 'A dry run never writes.' );
	}
}
