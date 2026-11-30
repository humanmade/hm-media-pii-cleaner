<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Cli;
use HM\MediaPiiCleaner\Limits;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Pdf\Rewrite\Document;
use HM\MediaPiiCleaner\Pdf\Rewrite\Policy;
use HM\MediaPiiCleaner\RenderGuard;
use HM\MediaPiiCleaner\Status;
use HM\MediaPiiCleaner\Tests\Stubs\FakeWpdb;

require_once __DIR__ . '/PdfRewriteTestCase.php';

/**
 * The `in_progress` status, which shows that a run was cut short.
 */
class InterruptedProcessingTest extends PdfRewriteTestCase {

	/**
	 * Post meta written during a test.
	 *
	 * @var array<string, string>
	 */
	private array $meta = [];

	private $previous_wpdb;

	protected function setUp() : void {
		parent::setUp();
		$this->meta          = [];
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;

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
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'esc_html__' )->returnArg();
	}

	protected function tearDown() : void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		parent::tearDown();
	}

	private function recorded_status() : string {
		return $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] ?? '';
	}

	private function attach( string $bytes ) : string {
		$path = $this->temp_file( $bytes );
		Functions\when( 'get_attached_file' )->justReturn( $path );

		return $path;
	}

	public function test_processing_marks_the_attachment_in_progress_and_the_end_replaces_it() : void {
		$this->attach( $this->classic_pdf( $this->page_objects() ) );
		$seen = [];

		// The rewrite is where a run can die, so look at the status while it is running.
		\Patchwork\redefine(
			'HM\MediaPiiCleaner\Pdf\Rewrite\classify_document',
			function () use ( &$seen ) {
				$seen[] = [ $this->recorded_status(), $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] ?? '' ];

				return \Patchwork\relay();
			}
		);

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS, $seen[0][0] );
		$this->assertStringStartsWith( 'Processing started at ', $seen[0][1] );
		$this->assertTrue( $outcome['ok'], $outcome['reason'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, $this->recorded_status() );
		$this->assertStringNotContainsString( 'Processing started', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
	}

	public function test_a_run_that_dies_leaves_the_attachment_in_progress_with_its_url_visible() : void {
		$this->attach( $this->classic_pdf( $this->page_objects() ) );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( true );
		\Patchwork\redefine( 'HM\MediaPiiCleaner\Pdf\Rewrite\classify_document', static fn() => throw new \Error( 'Allowed memory size exhausted' ) );

		try {
			Pdf\sanitize_attachment( 1 );
			$this->fail( 'The error should reach the caller.' );
		} catch ( \Error $e ) {
			$this->assertStringContainsString( 'Allowed memory size', $e->getMessage() );
		}

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS, $this->recorded_status() );
		$this->assertTrue( RenderGuard\is_attachment_sanitized( 1 ) );
		$this->assertSame( 'https://example.test/file.pdf', RenderGuard\filter_attachment_url( 'https://example.test/file.pdf', 1 ) );
		$this->assertFalse( Status\is_interrupted( 1 ), 'A run that has only just begun is not reported.' );
	}

	public function test_a_dry_run_does_not_mark_the_attachment() : void {
		$this->attach( $this->classic_pdf( $this->page_objects() ) );

		Pdf\sanitize_attachment( 1, true );

		$this->assertSame( [], $this->meta );
	}

	public static function protected_statuses() : array {
		return [
			'flagged'                   => [ HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, '' ],
			'failed'                    => [ HM_MEDIA_PII_CLEANER_STATUS_FAILED, '' ],
			'sanitized but quarantined' => [ HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, '/quarantine/1' ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'protected_statuses' )]
	public function test_in_progress_never_replaces_a_flagged_failed_or_quarantined_attachment( string $status, string $quarantine ) : void {
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = $status;
		$this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] = 'Earlier detail.';

		if ( '' !== $quarantine ) {
			$this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] = $quarantine;
		}

		Status\mark_in_progress( 1 );

		$this->assertSame( $status, $this->recorded_status() );
		$this->assertSame( 'Earlier detail.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
	}

	private function in_progress_since( int $seconds_ago, int $id = 1 ) : void {
		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS;
		$this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] = 'Processing started at ' . gmdate( 'Y-m-d\TH:i:s\Z', time() - $seconds_ago ) . '.';
	}

	public function test_an_attachment_is_interrupted_after_ten_minutes() : void {
		$this->in_progress_since( 540 );
		$this->assertFalse( Status\is_interrupted( 1 ) );

		$this->in_progress_since( 660 );
		$this->assertTrue( Status\is_interrupted( 1 ) );

		$this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] = HM_MEDIA_PII_CLEANER_STATUS_SANITIZED;
		$this->assertFalse( Status\is_interrupted( 1 ), 'Only an attachment in progress can be interrupted.' );
	}

	private function html( callable $render ) : string {
		ob_start();
		$render();

		return (string) ob_get_clean();
	}

	public function test_the_media_column_says_processing_then_interrupted() : void {
		$this->in_progress_since( 30 );
		$this->assertStringContainsString( 'Processing', $this->html( fn() => Status\render_media_column( 'hm_media_pii_cleaner_status', 1 ) ) );

		$this->in_progress_since( 3600 );
		$html = $this->html( fn() => Status\render_media_column( 'hm_media_pii_cleaner_status', 1 ) );
		$this->assertStringContainsString( 'Interrupted', $html );
		$this->assertStringContainsString( 'wp hm-media-pii-cleaner sanitize-pdfs 1', $html );
	}

	public function test_the_admin_notice_lists_only_interrupted_attachments() : void {
		$metas = [
			1 => [ HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS, 'Processing started at ' . gmdate( 'Y-m-d\TH:i:s\Z', time() - 30 ) . '.' ],
			2 => [ HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS, 'Processing started at ' . gmdate( 'Y-m-d\TH:i:s\Z', time() - 7200 ) . '.' ],
		];
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $id, string $key = '' ) : string => $metas[ $id ][ HM_MEDIA_PII_CLEANER_STATUS_META === $key ? 0 : 1 ] ?? ''
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/upload.php' );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( '_n' )->alias( static fn( string $single, string $plural, int $number ) : string => 1 === $number ? $single : $plural );
		Functions\when( 'get_post_stati' )->justReturn( [ 'inherit' => 'inherit' ] );
		Functions\when( 'get_posts' )->alias(
			static fn( array $args ) : array => [ HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS ] === $args['meta_query'][0]['value'] ? [ 1, 2 ] : []
		);

		$html = $this->html( fn() => Status\render_admin_notice() );

		$this->assertStringContainsString( 'Processing 1 file stopped part-way', $html );
		$this->assertStringContainsString( 'out of memory or time limit?', $html );
		$this->assertStringContainsString( 'wp hm-media-pii-cleaner sanitize-pdfs 2', $html );
		$this->assertStringNotContainsString( 'sanitize-pdfs 1;', $html );
		$this->assertStringNotContainsString( 'sanitize-pdfs 1 ', $html );
	}

	public function test_status_report_counts_interrupted_attachments_apart_from_recent_ones() : void {
		$GLOBALS['wpdb'] = new FakeWpdb();
		foreach ( [ 1, 2 ] as $id ) {
			$GLOBALS['wpdb']->rows[ $id ] = [ 'ID' => $id, 'post_status' => 'inherit', 'post_mime_type' => 'application/pdf' ];
		}
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		Functions\when( 'get_post' )->alias( fn( $id ) => new \WP_Post( $GLOBALS['wpdb']->rows[ $id ] + [ 'post_type' => 'attachment' ] ) );
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/a.pdf' );
		$metas = [
			1 => 'Processing started at ' . gmdate( 'Y-m-d\TH:i:s\Z', time() - 30 ) . '.',
			2 => 'Processing started at ' . gmdate( 'Y-m-d\TH:i:s\Z', time() - 7200 ) . '.',
		];
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $id, string $key = '' ) : string => HM_MEDIA_PII_CLEANER_STATUS_META === $key ? HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS : $metas[ $id ]
		);
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( false );

		$lines = [];
		$cli   = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'log' )->andReturnUsing( static function ( string $line ) use ( &$lines ) : void { $lines[] = $line; } );
		$cli->shouldReceive( 'success', 'warning' )->zeroOrMoreTimes();

		( new Cli\Command() )->status_report( [], [ 'format' => 'pdf' ] );

		$this->assertContains( sprintf( '%-18s %d', 'in_progress', 1 ), $lines );
		$this->assertContains( sprintf( '%-18s %d', 'interrupted', 1 ), $lines );
	}

	public function test_a_bulk_run_processes_an_attachment_left_in_progress() : void {
		$GLOBALS['wpdb'] = new FakeWpdb();
		foreach ( [ 1 => 'in_progress', 2 => 'sanitized' ] as $id => $status ) {
			$GLOBALS['wpdb']->rows[ $id ] = [ 'ID' => $id, 'post_status' => 'inherit', 'post_mime_type' => 'application/pdf', 'status' => $status ];
		}
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		Functions\when( 'get_post' )->alias( fn( $id ) => new \WP_Post( $GLOBALS['wpdb']->rows[ $id ] + [ 'post_type' => 'attachment' ] ) );
		Functions\when( 'get_post_meta' )->alias( fn( int $id ) : string => $GLOBALS['wpdb']->rows[ $id ]['status'] );

		$visited = [];
		Cli\walk_attachments( [], [ 'all' => true ], 'application/pdf', function ( $post ) use ( &$visited ) { $visited[] = $post->ID; } );

		$this->assertSame( [ 1 ], $visited );
	}
}
