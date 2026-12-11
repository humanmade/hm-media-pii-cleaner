<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Cli;
use HM\MediaPiiCleaner\Dispatcher;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Limits;
use HM\MediaPiiCleaner\Ooxml;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\RenderGuard;
use HM\MediaPiiCleaner\Status;
use HM\MediaPiiCleaner\Tests\Stubs\FakeWpdb;
use HM\MediaPiiCleaner\Video;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The `too_large` status: files refused only because of a size, memory or
 * object-count ceiling are reported, never flagged or quarantined.
 */
class TooLargeStatusTest extends TestCase {

	private const MEMORY_LIMIT = '24M';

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

	private $previous_wpdb;

	protected function setUp() : void {
		parent::setUp();
		$this->meta          = [];
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;

		\Patchwork\redefine( 'ini_get', fn( string $name ) => 'memory_limit' === $name ? self::MEMORY_LIMIT : \Patchwork\relay() );
		\Patchwork\redefine( 'memory_get_usage', fn() => 0 );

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
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'esc_html__' )->returnArg();
	}

	protected function tearDown() : void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;

		foreach ( $this->cleanup as $path ) {
			@unlink( $path );
		}

		parent::tearDown();
	}

	/**
	 * Make a file of the given size that is not valid in any format.
	 */
	private function big_file( string $mime, string $extension, int $bytes = 3 * 1024 * 1024 ) : string {
		$path = tempnam( sys_get_temp_dir(), 'hmpc-too-large-' ) . '.' . $extension;
		file_put_contents( $path, str_repeat( 'x', $bytes ) );
		$this->cleanup[] = $path;

		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'get_post_mime_type' )->justReturn( $mime );

		return $path;
	}

	private function recorded_status() : string {
		return $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] ?? '';
	}

	private function detail() : string {
		return $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] ?? '';
	}

	public static function formats() : array {
		return [
			'JPEG'  => [ 'image/jpeg', 'jpg', static fn() => Images\sanitize_jpeg_attachment( 1, [] ) ],
			'PNG'   => [ 'image/png', 'png', static fn() => Images\sanitize_png_attachment( 1, [] ) ],
			'WebP'  => [ 'image/webp', 'webp', static fn() => Images\sanitize_webp_attachment( 1, [] ) ],
			'GIF'   => [ 'image/gif', 'gif', static fn() => Images\sanitize_gif_attachment( 1, [] ) ],
			'SVG'   => [ 'image/svg+xml', 'svg', static fn() => Images\sanitize_svg_attachment( 1 ) ],
			'video' => [ 'video/mp4', 'mp4', static fn() => Video\sanitize_video_attachment( 1, [] ) ],
			'OOXML' => [ 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx', static fn() => Ooxml\sanitize_ooxml_attachment( 1, [] ) ],
		];
	}

	#[DataProvider( 'formats' )]
	public function test_a_file_over_the_memory_ceiling_is_too_large_in_every_format( string $mime, string $extension, callable $sanitize ) : void {
		$path = $this->big_file( $mime, $extension );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( true );

		$sanitize();

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $this->recorded_status() );
		$this->assertStringStartsWith( 'Too large to check with the current memory limit (24M). Run `wp hm-media-pii-cleaner sanitize-all`', $this->detail() );
		$this->assertStringContainsString( 'with a higher PHP memory_limit', $this->detail() );
		$this->assertFileExists( $path, 'The file is not moved.' );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
	}

	public function test_the_detail_names_the_command_for_the_attachment() : void {
		$this->big_file( 'application/pdf', 'pdf' );

		$outcome = Pdf\sanitize_attachment( 31 );

		$this->assertStringContainsString( '`wp hm-media-pii-cleaner sanitize-pdfs 31`', $outcome['reason'] );
	}

	public function test_a_pdf_over_the_memory_ceiling_is_reported_and_not_quarantined() : void {
		$path = $this->big_file( 'application/pdf', 'pdf' );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( true );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertFalse( $outcome['ok'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $outcome['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $this->recorded_status() );
		$this->assertFileExists( $path );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
	}

	public function test_a_dry_run_reports_too_large_without_recording_it() : void {
		$this->big_file( 'application/pdf', 'pdf' );

		$outcome = Pdf\sanitize_attachment( 1, true );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $outcome['status'] );
		$this->assertSame( [], $this->meta );
	}

	public static function protected_statuses() : array {
		return [
			'flagged' => [ HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, '' ],
			'failed and quarantined' => [ HM_MEDIA_PII_CLEANER_STATUS_FAILED, '/quarantine/1' ],
			'sanitized but quarantined' => [ HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, '/quarantine/1' ],
		];
	}

	#[DataProvider( 'protected_statuses' )]
	public function test_too_large_never_downgrades_a_flagged_failed_or_quarantined_attachment( string $status, string $quarantine ) : void {
		$this->big_file( 'application/pdf', 'pdf' );
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = $status;
		$this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] = 'Earlier detail.';

		if ( '' !== $quarantine ) {
			$this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] = $quarantine;
		}

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertSame( $status, $this->recorded_status() );
		$this->assertSame( 'Earlier detail.', $this->detail() );
		$this->assertStringContainsString( 'status is left unchanged', $outcome['reason'] );
		$this->assertFalse( Status\record_too_large( 1, 'Too large.' ) );
	}

	public function test_a_failed_attachment_keeps_its_status_and_takes_the_too_large_detail() : void {
		$this->big_file( 'application/pdf', 'pdf' );
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_FAILED;
		$this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] = 'Not enough free temporary disk space to read this PDF (needs 20 MB, 1 MB free).';

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FAILED, $this->recorded_status() );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FAILED, $outcome['status'] );
		$this->assertStringStartsWith( 'Too large to check', $this->detail() );
		$this->assertStringStartsWith( $this->detail(), $outcome['reason'] );
	}

	public function test_a_dry_run_leaves_the_detail_of_a_failed_attachment_alone() : void {
		$this->big_file( 'application/pdf', 'pdf' );
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_FAILED;
		$this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] = 'Earlier detail.';

		Pdf\sanitize_attachment( 1, true );

		$this->assertSame( 'Earlier detail.', $this->detail() );
	}

	public function test_too_large_replaces_a_sanitized_or_missing_status() : void {
		$this->assertTrue( Status\record_too_large( 1, 'Too large.' ) );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $this->recorded_status() );

		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_SANITIZED;
		$this->assertTrue( Status\record_too_large( 1, 'Too large.' ) );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $this->recorded_status() );
	}

	public function test_a_structural_failure_is_still_flagged() : void {
		$path = tempnam( sys_get_temp_dir(), 'hmpc-bad-' ) . '.pdf';
		file_put_contents( $path, 'not a pdf at all' );
		$this->cleanup[] = $path;
		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( false );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $outcome['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->recorded_status() );

		$jpeg = $this->big_file( 'image/jpeg', 'jpg', 1024 );
		Images\sanitize_jpeg_attachment( 2, [] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->recorded_status() );
		$this->assertFileExists( $jpeg );
	}

	public function test_the_render_guard_does_not_hide_the_url_of_a_too_large_attachment() : void {
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE;
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( true );

		$this->assertTrue( RenderGuard\is_attachment_sanitized( 12 ) );
		$this->assertSame( 'https://example.test/uploads/file.pdf', RenderGuard\filter_attachment_url( 'https://example.test/uploads/file.pdf', 12 ) );
	}

	public function test_the_upload_prefilter_rejects_only_above_the_configured_maximum() : void {
		$path = $this->big_file( 'application/pdf', 'pdf' );
		file_put_contents( $path, '%PDF-1.7' . str_repeat( 'x', 3 * 1024 * 1024 ) );

		$this->assertLessThan( 3 * 1024 * 1024, Limits\processing_limit_for_mime( 'application/pdf' ), 'The memory ceiling is below the file size.' );
		$accepted = Dispatcher\reject_unsafe_upload( [ 'name' => 'big.pdf', 'tmp_name' => $path, 'type' => 'application/pdf', 'size' => 3 * 1024 * 1024 ] );
		$this->assertArrayNotHasKey( 'error', $accepted );

		$rejected = Dispatcher\reject_unsafe_upload( [ 'name' => 'huge.pdf', 'tmp_name' => '/missing', 'type' => 'application/pdf', 'size' => HM_MEDIA_PII_CLEANER_MAX_PDF_BYTES + 1 ] );
		$this->assertStringContainsString( 'cannot be safely sanitized', $rejected['error'] );
		$this->assertStringContainsString( 'the maximum size for application/pdf', $rejected['error'] );
	}

	public function test_an_upload_over_the_memory_ceiling_is_marked_too_large_after_processing() : void {
		$this->big_file( 'application/pdf', 'pdf' );

		Dispatcher\sanitize_and_verify( [], 1 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $this->recorded_status() );
	}

	public function test_a_file_over_the_configured_maximum_is_too_large_with_its_own_advice() : void {
		$error = new Limits\Too_Large_Exception( 'File is big.', Limits\too_large_cause( HM_MEDIA_PII_CLEANER_MAX_PDF_BYTES + 1, 'application/pdf' ) );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );

		$this->assertInstanceOf( \RuntimeException::class, $error );
		$this->assertSame( Limits\Too_Large_Exception::CAUSE_MAXIMUM, $error->get_cause() );
		$this->assertStringStartsWith( 'Too large to check: the file is over the configured maximum', Status\too_large_detail( 5, $error ) );
		$this->assertSame( Limits\Too_Large_Exception::CAUSE_MEMORY, Limits\too_large_cause( 1024, 'application/pdf' ) );
	}

	public function test_a_bulk_run_processes_a_too_large_attachment_again() : void {
		$GLOBALS['wpdb'] = new FakeWpdb();
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		Functions\when( 'get_post' )->alias(
			fn( $id ) => new \WP_Post( $GLOBALS['wpdb']->rows[ $id ] + [ 'post_type' => 'attachment' ] )
		);
		foreach ( [ 1 => 'too_large', 2 => 'sanitized', 3 => '' ] as $id => $status ) {
			$GLOBALS['wpdb']->rows[ $id ] = [ 'ID' => $id, 'post_status' => 'inherit', 'post_mime_type' => 'application/pdf', 'status' => $status ];
		}
		Functions\when( 'get_post_meta' )->alias( fn( int $id ) : string => $GLOBALS['wpdb']->rows[ $id ]['status'] );

		$visited = [];
		Cli\walk_attachments( [], [ 'all' => true ], 'application/pdf', function ( $post ) use ( &$visited ) { $visited[] = $post->ID; } );

		$this->assertSame( [ 1, 3 ], $visited );
	}

	private function html( callable $render ) : string {
		ob_start();
		$render();

		return (string) ob_get_clean();
	}

	public function test_the_media_column_labels_the_status() : void {
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE;

		$html = $this->html( fn() => Status\render_media_column( 'hm_media_pii_cleaner_status', 13 ) );

		$this->assertStringContainsString( 'Too large to check', $html );
	}

	public function test_the_admin_notice_counts_too_large_files_separately_and_neutrally() : void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/upload.php' );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( '_n' )->alias( static fn( string $single, string $plural, int $number ) : string => 1 === $number ? $single : $plural );
		Functions\when( 'get_post_stati' )->justReturn( [ 'inherit' => 'inherit' ] );
		Functions\when( 'get_posts' )->alias(
			static fn( array $args ) : array => [ HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE ] === $args['meta_query'][0]['value'] ? [ 1, 2, 3 ] : []
		);

		$html = $this->html( fn() => Status\render_admin_notice() );

		$this->assertStringContainsString( '3 files were too large to check with the current memory limit', $html );
		$this->assertStringContainsString( 'notice-info', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );
		$this->assertStringNotContainsString( 'flagged', $html );
	}

	public function test_status_report_lists_the_status() : void {
		$GLOBALS['wpdb'] = new FakeWpdb();
		$GLOBALS['wpdb']->rows[1] = [ 'ID' => 1, 'post_status' => 'inherit', 'post_mime_type' => 'application/pdf' ];
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		Functions\when( 'get_post' )->alias( fn( $id ) => new \WP_Post( $GLOBALS['wpdb']->rows[ $id ] + [ 'post_type' => 'attachment' ] ) );
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/big.pdf' );
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE;
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( false );

		$lines = [];
		$cli   = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'log' )->andReturnUsing( static function ( string $line ) use ( &$lines ) : void { $lines[] = $line; } );
		$cli->shouldReceive( 'success', 'warning' )->zeroOrMoreTimes();

		( new Cli\Command() )->status_report( [], [ 'format' => 'pdf' ] );

		$this->assertContains( sprintf( '%-18s %d', 'too_large', 1 ), $lines );
	}
}
