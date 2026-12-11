<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Cli;
use HM\MediaPiiCleaner\Dispatcher;
use HM\MediaPiiCleaner\Tests\Stubs\FakeWpdb;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests that every processing entry point raises the memory limit first.
 */
class MemoryLimitRaiseTest extends TestCase {

	private $previous_wpdb;

	protected function setUp() : void {
		parent::setUp();
		$GLOBALS['hm_test_raised_memory'] = [];
		$this->previous_wpdb              = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']                  = new FakeWpdb();
	}

	protected function tearDown() : void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		unset( $GLOBALS['hm_test_raised_memory'] );
		parent::tearDown();
	}

	private function attachment_without_a_file( string $mime ) : void {
		Functions\when( 'get_post_mime_type' )->justReturn( $mime );
		Functions\when( 'get_attached_file' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'delete_post_meta' )->justReturn( true );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
	}

	public function test_the_upload_filters_raise_the_memory_limit_for_a_processed_type() : void {
		$this->attachment_without_a_file( 'image/jpeg' );

		Dispatcher\sanitize_images_before_ewww( [], 1 );
		$this->assertSame( [ 'hm_media_pii_cleaner' ], $GLOBALS['hm_test_raised_memory'] );

		Dispatcher\sanitize_and_verify( [], 1 );
		$this->assertSame( [ 'hm_media_pii_cleaner', 'hm_media_pii_cleaner' ], $GLOBALS['hm_test_raised_memory'] );
	}

	public function test_a_type_left_out_by_the_filter_does_not_raise_the_memory_limit() : void {
		$this->attachment_without_a_file( 'image/jpeg' );
		\Brain\Monkey\Filters\expectApplied( 'hm_media_pii_cleaner_mime_types' )->andReturn( [ 'application/pdf' ] );

		Dispatcher\sanitize_and_verify( [], 1 );

		$this->assertSame( [], $GLOBALS['hm_test_raised_memory'] );
	}

	#[DataProvider( 'commands' )]
	public function test_each_cli_command_raises_the_memory_limit_before_its_loop( string $method ) : void {
		$cli = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'log', 'warning', 'success' )->zeroOrMoreTimes();

		( new Cli\Command() )->$method( [], [ 'all' => true ] );

		$this->assertSame( [ 'hm_media_pii_cleaner' ], $GLOBALS['hm_test_raised_memory'] );
	}

	#[DataProvider( 'commands' )]
	public function test_each_cli_command_sweeps_its_old_temp_files_once_even_in_a_dry_run( string $method ) : void {
		$directory                   = sys_get_temp_dir() . '/hmpc-sweep-' . bin2hex( random_bytes( 6 ) );
		$GLOBALS['hm_test_temp_dir'] = $directory;
		mkdir( $directory, 0700, true );
		$stale = $directory . '/' . HM_MEDIA_PII_CLEANER_TEMP_PREFIX . 'stale';
		file_put_contents( $stale, 'bytes' );
		touch( $stale, time() - 7200 );
		$cli = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'log', 'warning', 'success' )->zeroOrMoreTimes();

		try {
			( new Cli\Command() )->$method( [], [ 'all' => true, 'dry-run' => true ] );

			$this->assertFileDoesNotExist( $stale );
		} finally {
			unset( $GLOBALS['hm_test_temp_dir'] );
			@unlink( $stale );
			@rmdir( $directory );
		}
	}

	public static function commands() : array {
		return [
			'sanitize-all'    => [ 'sanitize_all' ],
			'sanitize-pdfs'   => [ 'sanitize_pdfs' ],
			'verify-images'   => [ 'verify_images' ],
			'sanitize-gifs'   => [ 'sanitize_gifs' ],
			'sanitize-svgs'   => [ 'sanitize_svgs' ],
			'sanitize-videos' => [ 'sanitize_videos' ],
			'sanitize-ooxml'  => [ 'sanitize_ooxml' ],
		];
	}
}
