<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Cli;
use HM\MediaPiiCleaner\Dispatcher;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Limits;
use HM\MediaPiiCleaner\Tests\Stubs\FakeWpdb;

/**
 * The `hm_media_pii_cleaner_mime_types` filter: which content types are processed.
 */
class MimeTypesFilterTest extends TestCase {

	private $previous_wpdb;

	private FakeWpdb $wpdb;

	protected function setUp() : void {
		parent::setUp();
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->wpdb          = new FakeWpdb();
		$GLOBALS['wpdb']     = $this->wpdb;
	}

	protected function tearDown() : void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		parent::tearDown();
	}

	private function only_pdf() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_mime_types' )->andReturn( [ 'application/pdf' ] );
	}

	public function test_every_covered_type_is_enabled_by_default() : void {
		$enabled = Limits\enabled_mime_types();

		$this->assertSame( Limits\covered_mime_types(), $enabled );
		$this->assertContains( 'image/jpeg', $enabled );
		$this->assertContains( 'application/pdf', $enabled );
		$this->assertContains( 'video/mp4', $enabled );
		$this->assertTrue( Limits\is_enabled_mime( 'image/svg+xml' ) );
		$this->assertFalse( Limits\is_enabled_mime( 'text/plain' ) );
	}

	public function test_filter_narrows_enabled_types() : void {
		$this->only_pdf();

		$this->assertSame( [ 'application/pdf' ], Limits\enabled_mime_types() );
	}

	public function test_unknown_and_non_string_types_are_ignored() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_mime_types' )->andReturn( [ 'application/pdf', 'text/plain', 42, null ] );

		$this->assertSame( [ 'application/pdf' ], Limits\enabled_mime_types() );
	}

	public function test_non_array_filter_result_enables_nothing() : void {
		Functions\when( 'esc_html__' )->returnArg();
		Functions\expect( '_doing_it_wrong' )->once()->with( 'hm_media_pii_cleaner_mime_types', \Mockery::type( 'string' ), \Mockery::type( 'string' ) );
		Filters\expectApplied( 'hm_media_pii_cleaner_mime_types' )->andReturn( 'application/pdf' );

		$this->assertSame( [], Limits\enabled_mime_types() );
	}

	public function test_dispatcher_leaves_a_disabled_type_untouched() : void {
		$this->only_pdf();
		$metadata = [ 'image_meta' => [ 'camera' => 'Secret camera' ], 'sizes' => [] ];
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/jpeg' );
		Functions\expect( 'update_post_meta' )->never();

		$this->assertSame( $metadata, Dispatcher\sanitize_images_before_ewww( $metadata, 123 ) );
		$this->assertSame( $metadata, Dispatcher\sanitize_and_verify( $metadata, 123 ) );
	}

	public function test_upload_prefilter_applies_limits_only_to_enabled_types() : void {
		$this->only_pdf();
		$path = tempnam( sys_get_temp_dir(), 'hm-mime-test-' );
		file_put_contents( $path, 'not a pdf' );
		$gif = [ 'name' => 'huge.gif', 'tmp_name' => $path, 'type' => 'image/gif', 'size' => HM_MEDIA_PII_CLEANER_MAX_IMAGE_BYTES + 1 ];
		$pdf = [ 'name' => 'doc.pdf', 'tmp_name' => $path, 'type' => 'application/pdf', 'size' => 9 ];

		try {
			$this->assertSame( $gif, Dispatcher\reject_unsafe_upload( $gif ) );
			$this->assertArrayHasKey( 'error', Dispatcher\reject_unsafe_upload( $pdf ) );
		} finally {
			unlink( $path );
		}
	}

	public function test_upload_prefilter_ignores_a_disabled_pdf() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_mime_types' )->andReturn( [ 'image/gif' ] );
		$path = tempnam( sys_get_temp_dir(), 'hm-mime-test-' );
		file_put_contents( $path, 'not a pdf' );
		$pdf = [ 'name' => 'doc.pdf', 'tmp_name' => $path, 'type' => 'application/pdf', 'size' => 9 ];

		try {
			$this->assertSame( $pdf, Dispatcher\reject_unsafe_upload( $pdf ) );
		} finally {
			unlink( $path );
		}
	}

	public function test_cli_walk_queries_only_enabled_types() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_mime_types' )->andReturn( [ 'image/gif' ] );
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_post' )->alias( fn( $id ) => (object) $this->wpdb->rows[ $id ] );
		$this->wpdb->rows = [
			1 => [ 'ID' => 1, 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ],
			2 => [ 'ID' => 2, 'post_status' => 'inherit', 'post_mime_type' => 'image/gif' ],
		];
		$visited = [];

		Cli\walk_attachments( [], [ 'all' => true ], [ 'image/jpeg', 'image/gif' ], function ( $post ) use ( &$visited ) { $visited[] = $post->ID; }, null, true );

		$this->assertSame( [ 2 ], $visited );
		$this->assertStringContainsString( "post_mime_type IN ( 'image/gif' )", $this->wpdb->sql[0] );
	}

	public function test_cli_walk_warns_and_stops_when_every_type_is_disabled() : void {
		$this->only_pdf();
		$cli = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'warning' )->once()->with( \Mockery::pattern( '/disabled/' ) );

		Cli\walk_attachments( [], [ 'all' => true ], 'image/gif', static function () {}, null, true );

		$this->assertSame( [], $this->wpdb->sql );
	}

	public function test_cli_walk_skips_explicit_ids_of_a_disabled_type() : void {
		$this->only_pdf();
		$cli = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'warning' )->once()->with( \Mockery::pattern( '/#7: .*disabled/' ) );
		Functions\expect( 'get_post' )->with( 7 )->once()->andReturn( (object) [ 'ID' => 7, 'post_type' => 'attachment', 'post_mime_type' => 'image/gif' ] );
		$visited = [];

		Cli\walk_attachments( [ '7' ], [], 'image/gif', static function ( $post ) use ( &$visited ) { $visited[] = $post->ID; }, null, true );

		$this->assertSame( [], $visited );
	}

	public function test_status_report_style_walk_ignores_the_filter() : void {
		$this->only_pdf();
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		Functions\when( 'get_post' )->alias( fn( $id ) => (object) $this->wpdb->rows[ $id ] );
		$this->wpdb->rows = [ 2 => [ 'ID' => 2, 'post_status' => 'inherit', 'post_mime_type' => 'image/gif' ] ];
		$visited          = [];

		Cli\walk_attachments( [], [ 'all' => true, 'force' => true ], [ 'image/gif' ], function ( $post ) use ( &$visited ) { $visited[] = $post->ID; } );

		$this->assertSame( [ 2 ], $visited );
	}

	public function test_sanitize_all_only_walks_enabled_types() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_mime_types' )->andReturn( [ 'image/gif' ] );
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/missing.gif' );
		Functions\when( 'get_post' )->alias( fn( $id ) => new \WP_Post( $this->wpdb->rows[ $id ] ) );
		$this->wpdb->rows = [
			1 => [ 'ID' => 1, 'post_status' => 'inherit', 'post_mime_type' => 'application/pdf' ],
			2 => [ 'ID' => 2, 'post_status' => 'inherit', 'post_mime_type' => 'image/gif' ],
			3 => [ 'ID' => 3, 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ],
		];
		$logged = [];
		$cli    = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'log' )->andReturnUsing( static function ( string $line ) use ( &$logged ) : void {
			$logged[] = $line;
		} );

		( new Cli\Command() )->sanitize_all( [], [ 'dry-run' => true ] );

		$this->assertContains( '== GIF', $logged );
		$this->assertContains( '#2: would mark unavailable: ' . HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL, $logged );
		$this->assertContains( '== PDF (disabled by the hm_media_pii_cleaner_mime_types filter, skipped)', $logged );
		$this->assertContains( '== JPEG/PNG/WebP (disabled by the hm_media_pii_cleaner_mime_types filter, skipped)', $logged );
		$this->assertCount( 1, $this->wpdb->sql );
		$this->assertStringContainsString( "post_mime_type IN ( 'image/gif' )", $this->wpdb->sql[0] );
	}

	public function test_sanitize_all_dry_run_skips_a_flagged_attachment_whose_file_is_gone() : void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $id, string $key ) : string => HM_MEDIA_PII_CLEANER_STATUS_META === $key ? 'flagged' : '/private/quarantine/2'
		);
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/moved-to-quarantine.gif' );
		Functions\when( 'get_post' )->alias( fn( $id ) => new \WP_Post( $this->wpdb->rows[ $id ] ) );
		$this->wpdb->rows = [ 2 => [ 'ID' => 2, 'post_status' => 'inherit', 'post_mime_type' => 'image/gif' ] ];
		$logged           = [];
		$cli              = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'log' )->andReturnUsing( static function ( string $line ) use ( &$logged ) : void {
			$logged[] = $line;
		} );

		( new Cli\Command() )->sanitize_all( [], [ 'dry-run' => true ] );

		$this->assertContains( '#2: would skip: Attachment file not found; the attachment is already flagged, so its status is left unchanged.', $logged );
	}

	public function test_metadata_write_filter_leaves_a_disabled_type_untouched() : void {
		$this->only_pdf();
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/jpeg' );
		$metadata = [ 'image_meta' => [ 'title' => 'Title', 'camera' => 'Secret camera' ] ];

		$this->assertSame( $metadata, Images\filter_attachment_metadata( $metadata, 77 ) );
	}

	public function test_metadata_write_filter_still_filters_an_enabled_type() : void {
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/jpeg' );
		$metadata = [ 'image_meta' => [ 'title' => 'Title', 'camera' => 'Secret camera' ] ];

		$this->assertSame( [ 'title' => 'Title' ], Images\filter_attachment_metadata( $metadata, 77 )['image_meta'] );
		$this->assertSame( [ 'title' => 'Title' ], Images\filter_attachment_metadata( $metadata )['image_meta'] );
	}
}
