<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Cli;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Status;
use HM\MediaPiiCleaner\Tests\Stubs\FakeWpdb;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Where quarantined files go, and who is told about it. Each test runs in its
 * own process because the location can be a constant.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class QuarantineDirectoryTest extends TestCase {

	private const TEMP_DEFAULT = '/scratch-temp/hm-media-pii-cleaner-quarantine';

	protected function setUp() : void {
		parent::setUp();
		$GLOBALS['hm_test_temp_dir'] = '/scratch-temp';
		Functions\when( 'trailingslashit' )->alias( static fn( string $path ) : string => rtrim( $path, '/' ) . '/' );
	}

	public function test_the_default_is_a_directory_in_the_system_temporary_directory() : void {
		$this->assertSame( self::TEMP_DEFAULT, Files\quarantine_base_dir() );
		$this->assertTrue( Files\quarantine_dir_is_default_temp() );
	}

	public function test_the_constant_replaces_the_default() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', '/private/volume' );

		$this->assertSame( '/private/volume', Files\quarantine_base_dir() );
		$this->assertFalse( Files\quarantine_dir_is_default_temp() );
	}

	public function test_the_filter_replaces_the_default() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->with( self::TEMP_DEFAULT )->andReturn( 's3://bucket/hm-media-pii-cleaner-quarantine' );

		$this->assertSame( 's3://bucket/hm-media-pii-cleaner-quarantine', Files\quarantine_base_dir() );
		$this->assertFalse( Files\quarantine_dir_is_default_temp() );
	}

	public function test_the_filter_replaces_the_constant() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', '/private/volume' );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->with( '/private/volume' )->andReturn( '/other/volume' );

		$this->assertSame( '/other/volume', Files\quarantine_base_dir() );
	}

	public function test_a_filter_that_returns_the_default_unchanged_still_counts_as_the_default() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->andReturn( self::TEMP_DEFAULT );

		$this->assertTrue( Files\quarantine_dir_is_default_temp() );
	}

	public function test_a_bad_filter_result_falls_back_to_the_default() : void {
		Functions\expect( '_doing_it_wrong' )->times( 3 )->with( 'hm_media_pii_cleaner_quarantine_dir', \Mockery::type( 'string' ), \Mockery::type( 'string' ) );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->times( 3 )->andReturn( '', [ '/a' ], null );

		$this->assertSame( self::TEMP_DEFAULT, Files\quarantine_base_dir() );
		$this->assertSame( self::TEMP_DEFAULT, Files\quarantine_base_dir() );
		$this->assertSame( self::TEMP_DEFAULT, Files\quarantine_base_dir() );
	}

	public function test_a_bad_filter_result_falls_back_to_the_constant() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', '/private/volume' );
		Functions\expect( '_doing_it_wrong' )->once();
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->andReturn( false );

		$this->assertSame( '/private/volume', Files\quarantine_base_dir() );
	}

	public function test_a_quarantined_attachment_keeps_its_recorded_directory() : void {
		Functions\when( 'get_post_meta' )->justReturn( '/old/location/12' );
		Functions\expect( 'update_post_meta' )->never();
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->never();

		$result = Files\quarantine_attachment( 12 );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'Attachment files are already quarantined.', $result['detail'] );
	}

	public function test_new_quarantine_directories_are_built_from_the_base_directory() : void {
		$path    = tempnam( sys_get_temp_dir(), 'hmpc-quarantine-dir-' );
		$created = [];
		file_put_contents( $path, 'unsafe bytes' );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->andReturn( '/private/volume' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( string $directory ) use ( &$created ) : bool {
				$created[] = $directory;

				return false;
			}
		);

		try {
			$result = Files\quarantine_attachment( 13 );

			$this->assertTrue( $result['ok'] );
			$this->assertSame( [ '/private/volume/13' ], $created );
			$this->assertStringNotContainsString( '/private/volume', $result['detail'] );
			$this->assertStringNotContainsString( 'scratch-temp', $result['detail'] );
		} finally {
			@unlink( $path );
		}
	}

	public function test_status_report_prints_the_directory_and_says_when_it_is_the_temporary_default() : void {
		$logged = $this->status_report_output();

		$this->assertContains( 'Quarantine directory: ' . self::TEMP_DEFAULT . ' (system temporary directory; it may not persist, so set a private, persistent location)', $logged );
	}

	public function test_status_report_prints_a_configured_directory_without_the_warning() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', '/private/volume' );

		$this->assertContains( 'Quarantine directory: /private/volume', $this->status_report_output() );
	}

	public function test_the_admin_notice_warns_an_administrator_when_the_default_is_in_use() : void {
		$html = $this->admin_notice( [ 'upload_files' => true, 'manage_options' => true ] );

		$this->assertStringContainsString( 'Quarantined copies are in a temporary directory that may not persist', $html );
		$this->assertStringNotContainsString( 'scratch-temp', $html );
	}

	public function test_the_admin_notice_does_not_warn_a_user_who_cannot_manage_options() : void {
		$html = $this->admin_notice( [ 'upload_files' => true, 'manage_options' => false ] );

		$this->assertStringContainsString( 'could not be automatically sanitized', $html );
		$this->assertStringNotContainsString( 'temporary directory', $html );
	}

	public function test_the_admin_notice_does_not_warn_when_a_location_is_configured() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', '/private/volume' );

		$html = $this->admin_notice( [ 'upload_files' => true, 'manage_options' => true ] );

		$this->assertStringContainsString( 'could not be automatically sanitized', $html );
		$this->assertStringNotContainsString( 'temporary directory', $html );
		$this->assertStringNotContainsString( '/private/volume', $html );
	}

	public function test_the_media_column_never_shows_the_directory() : void {
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $attachment_id, string $key ) : string => HM_MEDIA_PII_CLEANER_QUARANTINE_META === $key ? self::TEMP_DEFAULT . '/15' : 'flagged'
		);

		ob_start();
		Status\render_media_column( 'hm_media_pii_cleaner_status', 15 );
		$html = ob_get_clean();

		$this->assertStringNotContainsString( 'scratch-temp', $html );
	}

	/**
	 * Run `status-report` over no attachments and return the lines it logged.
	 *
	 * @return string[]
	 */
	private function status_report_output() : array {
		$wpdb            = new FakeWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$logged          = [];
		$cli             = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'log' )->andReturnUsing(
			static function ( string $line ) use ( &$logged ) : void {
				$logged[] = $line;
			}
		);

		( new Cli\Command() )->status_report( [], [] );

		return $logged;
	}

	/**
	 * Render the admin notice for one flagged attachment as a user with the given capabilities.
	 *
	 * @param array<string, bool> $capabilities Capability => whether the user has it.
	 * @return string
	 */
	private function admin_notice( array $capabilities ) : string {
		Functions\when( 'current_user_can' )->alias( static fn( string $capability ) : bool => $capabilities[ $capability ] ?? false );
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/upload.php' );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( '_n' )->alias(
			static fn( string $single, string $plural, int $number ) : string => 1 === $number ? $single : $plural
		);
		Functions\when( 'get_post_stati' )->justReturn( [ 'inherit' => 'inherit' ] );
		Functions\when( 'get_posts' )->alias(
			static fn( array $args ) : array => [ HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE ] === $args['meta_query'][0]['value'] ? [] : [ 1 ]
		);

		ob_start();
		Status\render_admin_notice();

		return (string) ob_get_clean();
	}
}
