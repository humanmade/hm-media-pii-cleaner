<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Cli;
use HM\MediaPiiCleaner\Tests\Stubs\FakeWpdb;

class CliWalkerTest extends TestCase {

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

	/**
	 * Fill the fake table with attachments 1..$count.
	 *
	 * @param int      $count    Number of rows.
	 * @param string[] $statuses Post statuses, cycled through the rows.
	 * @param string   $mime     MIME type of every row.
	 */
	private function add_rows( int $count, array $statuses = [ 'inherit' ], string $mime = 'application/pdf' ) : void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->alias(
			fn( $id ) => isset( $this->wpdb->rows[ $id ] ) ? (object) ( $this->wpdb->rows[ $id ] + [ 'post_type' => 'attachment' ] ) : null
		);
		foreach ( range( 1, $count ) as $id ) {
			$this->wpdb->rows[ $id ] = [
				'ID'             => $id,
				'post_status'    => $statuses[ ( $id - 1 ) % count( $statuses ) ],
				'post_mime_type' => $mime,
			];
		}
	}

	public function test_cursor_survives_deletion_and_skipped_sanitized_posts() : void {
		$this->add_rows( 201 );
		Functions\when( 'get_post_meta' )->alias( fn( $id ) => 100 === $id ? 'sanitized' : '' );
		Functions\expect( 'clean_attachment_cache' )->times( 201 );
		$visited = [];
		Cli\walk_attachments( [], [ 'all' => true ], 'application/pdf',
			function ( $post ) use ( &$visited ) {
				$visited[] = $post->ID;
				if ( 99 === $post->ID ) {
					unset( $this->wpdb->rows[1] );
				}
			}
		);
		$this->assertSame( array_values( array_diff( range( 1, 201 ), [ 100 ] ) ), $visited );
		$this->assertCount( 3, $this->wpdb->sql );
	}

	public function test_walk_includes_attachments_of_every_post_status() : void {
		$this->add_rows( 6, [ 'inherit', 'publish', 'draft', 'private', 'trash', 'custom-status' ] );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		$visited = [];
		Cli\walk_attachments( [], [ 'all' => true ], 'application/pdf', function ( $post ) use ( &$visited ) { $visited[] = $post->post_status; } );
		$this->assertSame( [ 'inherit', 'publish', 'draft', 'private', 'trash', 'custom-status' ], $visited );
		$this->assertStringNotContainsString( 'post_status', $this->wpdb->sql[0] );
		$this->assertStringContainsString( "post_type = 'attachment'", $this->wpdb->sql[0] );
		$this->assertStringContainsString( "post_mime_type IN ( 'application/pdf' )", $this->wpdb->sql[0] );
		$this->assertStringContainsString( 'ORDER BY ID ASC LIMIT ' . HM_MEDIA_PII_CLEANER_CLI_BATCH_SIZE, $this->wpdb->sql[0] );
	}

	public function test_post_status_argument_limits_the_walk() : void {
		$this->add_rows( 6, [ 'inherit', 'publish', 'draft', 'private', 'trash', 'custom-status' ] );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		$visited = [];
		Cli\walk_attachments( [], [ 'all' => true, 'post_status' => 'Publish, trash,,custom-status' ], 'application/pdf', function ( $post ) use ( &$visited ) { $visited[] = $post->post_status; } );
		$this->assertSame( [ 'publish', 'trash', 'custom-status' ], $visited );
		$this->assertStringContainsString( "post_status IN ( 'publish', 'trash', 'custom-status' )", $this->wpdb->sql[0] );
	}

	public function test_post_status_any_applies_no_status_filter() : void {
		$this->add_rows( 6, [ 'inherit', 'publish', 'draft', 'private', 'trash', 'custom-status' ] );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		$visited = [];
		Cli\walk_attachments( [], [ 'all' => true, 'post_status' => 'any' ], 'application/pdf', function ( $post ) use ( &$visited ) { $visited[] = $post->post_status; } );
		$this->assertSame( [ 'inherit', 'publish', 'draft', 'private', 'trash', 'custom-status' ], $visited );
		$this->assertStringNotContainsString( 'post_status', $this->wpdb->sql[0] );
	}

	public function test_post_status_argument_without_a_status_is_an_error() : void {
		$cli = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'error' )->once()->with( \Mockery::pattern( '/post_status/' ) )->andThrow( new \RuntimeException( 'cli error' ) );
		$this->expectExceptionMessage( 'cli error' );
		Cli\walk_attachments( [], [ 'all' => true, 'post_status' => true ], 'application/pdf', static function () {} );
	}

	public function test_explicit_ids_include_private_attachments_and_report_invalid_ids() : void {
		$cli = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'warning' )->times( 3 );
		Functions\expect( 'get_post' )->with( 1 )->once()->andReturn( (object) [ 'ID' => 1, 'post_type' => 'attachment', 'post_status' => 'private', 'post_mime_type' => 'application/pdf' ] );
		Functions\expect( 'get_post' )->with( 2 )->once()->andReturn( (object) [ 'ID' => 2, 'post_type' => 'post' ] );
		Functions\expect( 'get_post' )->with( 999 )->once()->andReturnNull();
		Functions\expect( 'clean_attachment_cache' )->with( 1 )->once();
		$path = tempnam( sys_get_temp_dir(), 'hm-cli-test-' );
		$results = new Cli\Results( $path );
		$visited = [];
		try {
			Cli\walk_attachments( [ '1', '2', '999', 'oops' ], [], 'application/pdf',
				function ( $post ) use ( &$visited, $results ) {
					$visited[] = $post->ID;
					$results->add( [ 'attachment_id' => $post->ID, 'file' => 'test.pdf', 'ok' => 'yes', 'reason' => 'clean' ], true );
				}, $results
			);
			$this->assertTrue( $results->finish() );
			$this->assertSame( [ 1 ], $visited );
			$this->assertSame( 4, $results->total() );
			$this->assertSame( 1, $results->passed() );
			$lines = file( $path );
			$this->assertCount( 5, $lines );
			$this->assertStringContainsString( '999,,no,', $lines[3] );
			$this->assertStringContainsString( 'oops,,no,', $lines[4] );
		} finally {
			unlink( $path );
		}
	}

	public function test_batch_cache_is_evicted_when_the_callback_throws() : void {
		$this->add_rows( 2 );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\expect( 'clean_attachment_cache' )->with( 1 )->once();
		Functions\expect( 'clean_attachment_cache' )->with( 2 )->once();
		$this->expectExceptionMessage( 'Callback failed' );
		Cli\walk_attachments( [], [ 'all' => true ], 'application/pdf', static function () { throw new \RuntimeException( 'Callback failed' ); } );
	}
}
