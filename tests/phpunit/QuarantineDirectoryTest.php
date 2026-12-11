<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Cli;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Status;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Storage\Handler;
use HM\MediaPiiCleaner\Tests\Stubs\FakeWpdb;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A handler that never lets a file be deleted without a copy, as the S3 Uploads handler does.
 */
class KeepWithoutCopyHandler extends Handler {

	public function supports( string $path ) : bool {
		return str_contains( $path, 'hmpc-keep-' );
	}

	public function can_delete_without_copy( string $path ) : bool {
		return false;
	}
}

/**
 * Where quarantined files go, and who is told about it. Each test runs in its
 * own process because the location can be a constant.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class QuarantineDirectoryTest extends TestCase {

	private const SUFFIX = 'a1b2c3d4e5f60718';

	private const NO_LOCATION_MESSAGE = "No private quarantine location is available, so flagged files that can't be copied are deleted (files on S3 are left in place with their URL hidden). Set a private location.";

	/**
	 * A real directory that holds the test's temporary directory, so there is something to write to.
	 */
	private string $root = '';

	/**
	 * The default quarantine directory when the temporary directory is the test's own.
	 */
	private string $temp_default = '';

	protected function setUp() : void {
		parent::setUp();
		$this->root                        = sys_get_temp_dir() . '/hmpc-qd-' . bin2hex( random_bytes( 6 ) );
		$this->temp_default                = $this->root . '/scratch-temp/hm-media-pii-cleaner-quarantine-' . self::SUFFIX;
		mkdir( $this->root, 0700 );
		$GLOBALS['hm_test_temp_dir']       = $this->root . '/scratch-temp';
		$GLOBALS['hm_test_site_options']   = [ HM_MEDIA_PII_CLEANER_QUARANTINE_SUFFIX_OPTION => self::SUFFIX ];
		$GLOBALS['hm_test_upload_basedir'] = '/srv/site/uploads';
		Functions\when( 'trailingslashit' )->alias( static fn( string $path ) : string => rtrim( $path, '/' ) . '/' );
	}

	protected function tearDown() : void {
		$this->remove_directory( $this->root );
		parent::tearDown();
	}

	public function test_the_default_is_a_directory_in_the_system_temporary_directory() : void {
		$this->assertSame( $this->temp_default, Files\quarantine_base_dir() );
		$this->assertTrue( Files\quarantine_dir_is_default_temp() );
	}

	public function test_the_default_name_has_a_random_suffix_that_is_made_once() : void {
		$GLOBALS['hm_test_site_options'] = [];
		$GLOBALS['hm_test_site_option_adds'] = [];

		$first  = Files\quarantine_base_dir();
		$second = Files\quarantine_base_dir();

		$this->assertMatchesRegularExpression( '#^' . preg_quote( $this->root . '/scratch-temp/hm-media-pii-cleaner-quarantine-', '#' ) . '[0-9a-f]{16}$#', $first );
		$this->assertSame( $first, $second );
		$this->assertSame( [ HM_MEDIA_PII_CLEANER_QUARANTINE_SUFFIX_OPTION ], $GLOBALS['hm_test_site_option_adds'], 'The suffix is stored once.' );
		$this->assertSame( basename( $first ), 'hm-media-pii-cleaner-quarantine-' . $GLOBALS['hm_test_site_options'][ HM_MEDIA_PII_CLEANER_QUARANTINE_SUFFIX_OPTION ] );
	}

	public function test_the_suffix_another_request_added_first_is_used() : void {
		$GLOBALS['hm_test_site_options']     = [];
		$GLOBALS['hm_test_site_option_race'] = [ HM_MEDIA_PII_CLEANER_QUARANTINE_SUFFIX_OPTION => '0123456789abcdef' ];

		$expected = $this->root . '/scratch-temp/hm-media-pii-cleaner-quarantine-0123456789abcdef';

		$this->assertSame( $expected, Files\quarantine_base_dir() );
		$this->assertSame( $expected, Files\quarantine_base_dir() );
	}

	public function test_a_stored_suffix_that_is_not_16_hex_characters_leaves_no_default() : void {
		$GLOBALS['hm_test_site_options'] = [ HM_MEDIA_PII_CLEANER_QUARANTINE_SUFFIX_OPTION => '../etc' ];

		$this->assertSame( '', Files\quarantine_base_dir() );
		$this->assertFalse( Files\quarantine_dir_is_default_temp() );
	}

	public function test_a_temporary_directory_inside_the_content_directory_falls_back_to_the_system_one() : void {
		define( 'WP_CONTENT_DIR', '/srv/site/content' );
		$GLOBALS['hm_test_temp_dir'] = '/srv/site/content/tmp';

		$this->assertSame( rtrim( sys_get_temp_dir(), '/' ) . '/hm-media-pii-cleaner-quarantine-' . self::SUFFIX, Files\quarantine_base_dir() );
		$this->assertTrue( Files\quarantine_dir_is_default_temp() );
	}

	public function test_a_temporary_directory_inside_the_install_or_uploads_falls_back_to_the_system_one() : void {
		define( 'ABSPATH', '/srv/site/wordpress/' );
		$expected = rtrim( sys_get_temp_dir(), '/' ) . '/hm-media-pii-cleaner-quarantine-' . self::SUFFIX;

		$GLOBALS['hm_test_temp_dir'] = '/srv/site/wordpress';
		$this->assertSame( $expected, Files\quarantine_base_dir(), 'The install directory itself counts as inside.' );

		$GLOBALS['hm_test_temp_dir'] = '/srv/site/wordpress/wp-content/tmp';
		$this->assertSame( $expected, Files\quarantine_base_dir() );

		$GLOBALS['hm_test_temp_dir'] = '/srv/site/uploads/tmp';
		$this->assertSame( $expected, Files\quarantine_base_dir() );
	}

	public function test_a_temporary_directory_beside_a_served_directory_is_not_inside_it() : void {
		define( 'WP_CONTENT_DIR', $this->root . '/content' );

		$this->assertSame( $this->temp_default, Files\quarantine_base_dir() );
	}

	public function test_a_link_to_a_served_directory_counts_as_inside_it() : void {
		$served = sys_get_temp_dir() . '/hmpc-served-' . bin2hex( random_bytes( 4 ) );
		$link   = $served . '-link';
		mkdir( $served );
		symlink( $served, $link );
		define( 'WP_CONTENT_DIR', $served );
		$GLOBALS['hm_test_temp_dir'] = $link;

		try {
			$this->assertSame( rtrim( sys_get_temp_dir(), '/' ) . '/hm-media-pii-cleaner-quarantine-' . self::SUFFIX, Files\quarantine_base_dir() );
		} finally {
			unlink( $link );
			rmdir( $served );
		}
	}

	public function test_there_is_no_default_when_both_temporary_directories_are_served() : void {
		define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		$GLOBALS['hm_test_temp_dir'] = sys_get_temp_dir() . '/hmpc-served';

		$this->assertSame( '', Files\quarantine_base_dir() );
		$this->assertFalse( Files\quarantine_dir_is_default_temp() );
	}

	public function test_a_temporary_directory_that_does_not_exist_yet_is_used_when_its_nearest_parent_can_be_written_to() : void {
		$GLOBALS['hm_test_temp_dir'] = $this->root . '/not/yet/there';

		$this->assertSame( $this->root . '/not/yet/there/hm-media-pii-cleaner-quarantine-' . self::SUFFIX, Files\quarantine_base_dir() );
		$this->assertTrue( Files\quarantine_dir_is_default_temp() );
	}

	public function test_a_temporary_directory_that_cannot_be_written_to_falls_back_to_the_system_one() : void {
		$this->skip_when_everything_is_writable();
		$locked = $this->root . '/locked';
		mkdir( $locked, 0500 );
		$GLOBALS['hm_test_temp_dir'] = $locked;

		$this->assertSame( rtrim( sys_get_temp_dir(), '/' ) . '/hm-media-pii-cleaner-quarantine-' . self::SUFFIX, Files\quarantine_base_dir() );

		$GLOBALS['hm_test_temp_dir'] = $locked . '/below';

		$this->assertSame( rtrim( sys_get_temp_dir(), '/' ) . '/hm-media-pii-cleaner-quarantine-' . self::SUFFIX, Files\quarantine_base_dir(), 'A directory whose nearest parent cannot be written to is skipped too.' );
	}

	public function test_there_is_no_default_when_neither_temporary_directory_can_be_used() : void {
		$this->skip_when_everything_is_writable();
		define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		$GLOBALS['hm_test_temp_dir'] = '/usr';

		$this->assertSame( '', Files\quarantine_base_dir() );
		$this->assertFalse( Files\quarantine_dir_is_default_temp() );
	}

	/**
	 * Skip a test that needs `/usr` to be a directory this process can't write to.
	 */
	private function skip_when_everything_is_writable() : void {
		if ( ! is_dir( '/usr' ) || is_writable( '/usr' ) ) {
			$this->markTestSkipped( 'Needs a process that cannot write to /usr.' );
		}
	}

	public function test_a_filter_still_sets_the_location_when_there_is_no_default() : void {
		define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		$GLOBALS['hm_test_temp_dir'] = sys_get_temp_dir() . '/hmpc-served';
		Functions\expect( '_doing_it_wrong' )->never();
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->with( '' )->andReturn( '' );

		$this->assertSame( '', Files\quarantine_base_dir(), 'A filter that passes the empty default on is not reported.' );
	}

	public function test_files_stay_in_place_when_there_is_no_default_and_their_handler_never_deletes_without_a_copy() : void {
		define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		$GLOBALS['hm_test_temp_dir'] = sys_get_temp_dir() . '/hmpc-served';
		$path                        = $this->attachment_file( 'hmpc-keep-' );
		Filters\expectApplied( 'hm_media_pii_cleaner_storage_handlers' )->andReturn( [ new KeepWithoutCopyHandler() ] );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 31 );

			$this->assertFalse( $result['ok'] );
			$this->assertStringContainsString( 'Could not create the quarantine directory', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( [], $meta, 'No quarantine record is written.' );
		} finally {
			@unlink( $path );
		}
	}

	public function test_files_stay_in_place_when_the_disk_is_full() : void {
		$path = $this->attachment_to_quarantine( '' );
		$this->disk_free_space_is( 0.0 );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 36 );

			$this->assertFalse( $result['ok'] );
			$this->assertSame( 'Not enough disk space to create the quarantine directory, so the files were left in place and their URLs stay hidden; quarantine will be retried.', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( 'unsafe bytes', file_get_contents( $path ) );
			$this->assertSame( [], $meta, 'No quarantine record is written.' );
		} finally {
			@unlink( $path );
		}
	}

	public function test_files_stay_in_place_when_the_directory_error_says_there_is_no_space() : void {
		$path = $this->attachment_to_quarantine( '' );
		$this->disk_free_space_is( 10.0 * 1024 * 1024 * 1024 );
		$this->last_error_is( 'mkdir(): No space left on device' );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 37 );

			$this->assertFalse( $result['ok'] );
			$this->assertStringContainsString( 'Not enough disk space', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( [], $meta );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_local_file_is_still_deleted_when_the_directory_cannot_be_created_and_there_is_space() : void {
		$path = $this->attachment_to_quarantine( '' );
		$this->disk_free_space_is( 10.0 * 1024 * 1024 * 1024 );
		$this->last_error_is( null );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 38 );

			$this->assertTrue( $result['ok'] );
			$this->assertFileDoesNotExist( $path );
			$this->assertSame( 'deleted', $meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_quarantine_that_found_no_disk_space_is_retried_by_a_later_run() : void {
		$this->enable_quarantine();
		$path  = $this->attachment_to_quarantine( '' );
		$store = &$this->stored_meta(
			[
				HM_MEDIA_PII_CLEANER_STATUS_META => HM_MEDIA_PII_CLEANER_STATUS_FLAGGED,
				HM_MEDIA_PII_CLEANER_DETAIL_META => 'Metadata found.',
			]
		);
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/jpeg' );
		$this->disk_free_space_is( 0.0 );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );
		$no_space = 'Not enough disk space to create the quarantine directory, so the files were left in place and their URLs stay hidden; quarantine will be retried.';

		try {
			Status\resume_quarantine( 39, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED );
			Status\resume_quarantine( 39, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED );

			$this->assertFileExists( $path );
			$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $store );
			$this->assertSame( 'Metadata found. ' . $no_space, $store[ HM_MEDIA_PII_CLEANER_DETAIL_META ], 'The detail is added once.' );

			$this->disk_free_space_is( 10.0 * 1024 * 1024 * 1024 );
			$this->mkdir_p_stand_in();
			Status\resume_quarantine( 39, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED );

			$this->assertFileDoesNotExist( $path );
			$this->assertSame( $this->temp_default . '/39', $store[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
			$this->assertFileExists( $this->temp_default . '/39/' . basename( $path ) );
			$this->assertStringEndsWith( 'Public attachment files were quarantined.', $store[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_flagged_file_is_quarantined_by_the_next_sanitizer_run_after_a_full_disk() : void {
		$this->enable_quarantine();
		$path  = $this->attachment_to_quarantine( '' );
		$store = &$this->stored_meta( [] );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		$this->disk_free_space_is( 0.0 );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		try {
			$first = Pdf\sanitize_attachment( 40 );

			$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $first['status'] );
			$this->assertSame( 'unsafe bytes', file_get_contents( $path ), 'The first run leaves the file in place.' );
			$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $store );
			$this->assertStringContainsString( 'Not enough disk space', $store[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );

			$this->disk_free_space_is( 10.0 * 1024 * 1024 * 1024 );
			$this->mkdir_p_stand_in();
			$second = Pdf\sanitize_attachment( 40 );

			$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $second['status'] );
			$this->assertFileDoesNotExist( $path );
			$this->assertSame( $this->temp_default . '/40', $store[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
			$this->assertFileExists( $this->temp_default . '/40/' . basename( $path ) );
			$this->assertStringEndsWith( 'Public attachment files were quarantined.', $store[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_local_file_is_deleted_when_there_is_no_default() : void {
		define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		$GLOBALS['hm_test_temp_dir'] = sys_get_temp_dir() . '/hmpc-served';
		$path                        = $this->attachment_file( 'hmpc-local-' );
		$meta                        = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 32 );

			$this->assertTrue( $result['ok'] );
			$this->assertFileDoesNotExist( $path );
			$this->assertSame( 'deleted', $meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_base_directory_that_others_can_write_to_is_made_private() : void {
		$this->mkdir_p_stand_in();
		$base = $this->scratch_directory();
		mkdir( $base, 0777 );
		chmod( $base, 0777 );

		try {
			$this->assertSame( 'ok', Storage\default_handler()->prepare_directory( $base . '/51' ) );
			$this->assertSame( 0700, fileperms( $base ) & 0777 );
			$this->assertSame( 0700, fileperms( $base . '/51' ) & 0777 );
		} finally {
			$this->remove_directory( $base );
		}
	}

	public function test_a_configured_base_directory_that_is_a_link_is_accepted_and_the_attachment_directory_is_made_inside_its_target() : void {
		$this->mkdir_p_stand_in();
		$real = $this->scratch_directory();
		$link = $real . '-link';
		mkdir( $real, 0700 );
		symlink( $real, $link );

		try {
			$this->assertSame( 'ok', Storage\default_handler()->prepare_directory( $link . '/57', false ) );
			$this->assertDirectoryExists( $real . '/57' );
		} finally {
			unlink( $link );
			$this->remove_directory( $real );
		}
	}

	public function test_a_configured_attachment_directory_that_is_a_link_is_refused() : void {
		$this->mkdir_p_stand_in();
		$base   = $this->scratch_directory();
		$target = $this->scratch_directory();
		mkdir( $base, 0700 );
		mkdir( $target, 0755 );
		symlink( $target, $base . '/58' );

		try {
			$this->assertSame( 'unsafe:the directory is a symbolic link', Storage\default_handler()->prepare_directory( $base . '/58', false ) );
			$this->assertSame( 0755, fileperms( $target ) & 0777, 'The link target is left alone.' );
		} finally {
			unlink( $base . '/58' );
			$this->remove_directory( $base );
			$this->remove_directory( $target );
		}
	}

	public function test_a_configured_base_directory_that_is_a_dangling_link_is_refused() : void {
		$this->mkdir_p_stand_in();
		$link = $this->scratch_directory() . '-link';
		symlink( $this->scratch_directory(), $link );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		try {
			$this->assertSame( 'unsafe:its parent directory is not a directory', Storage\default_handler()->prepare_directory( $link . '/59', false ) );
		} finally {
			unlink( $link );
		}
	}

	public function test_a_configured_directory_shared_with_a_group_is_accepted_as_it_is() : void {
		$this->mkdir_p_stand_in();
		$base = $this->scratch_directory();
		mkdir( $base, 0770 );
		chmod( $base, 0770 );

		try {
			$this->assertSame( 'ok', Storage\default_handler()->prepare_directory( $base . '/60', false ) );
			$this->assertSame( 0770, fileperms( $base ) & 0777, 'The group keeps its access.' );
			$this->assertSame( 0, fileperms( $base . '/60' ) & 0007, 'Other users have no access to the attachment directory.' );
		} finally {
			$this->remove_directory( $base );
		}
	}

	public function test_a_configured_directory_that_others_can_read_is_made_private() : void {
		$this->mkdir_p_stand_in();
		$base = $this->scratch_directory();
		mkdir( $base, 0755 );
		chmod( $base, 0755 );

		try {
			$this->assertSame( 'ok', Storage\default_handler()->prepare_directory( $base . '/61', false ) );
			$this->assertSame( 0750, fileperms( $base ) & 0777, 'Only the access of other users is removed.' );
			$this->assertSame( 0, fileperms( $base . '/61' ) & 0007 );
		} finally {
			$this->remove_directory( $base );
		}
	}

	public function test_a_configured_directory_that_others_can_access_keeps_its_group_access() : void {
		$this->mkdir_p_stand_in();
		$base = $this->scratch_directory();
		mkdir( $base, 0775 );
		chmod( $base, 0775 );

		try {
			$this->assertSame( 'ok', Storage\default_handler()->prepare_directory( $base . '/63', false ) );
			$this->assertSame( 0770, fileperms( $base ) & 0777 );
			$this->assertSame( 'ok', Storage\default_handler()->prepare_directory( $base . '/64', false ) );
			$this->assertSame( 0770, fileperms( $base ) & 0777, 'A second run leaves the mode as it is.' );
		} finally {
			$this->remove_directory( $base );
		}
	}

	public function test_the_default_location_does_not_accept_a_directory_shared_with_a_group() : void {
		$this->mkdir_p_stand_in();
		$base = $this->scratch_directory();
		mkdir( $base, 0770 );
		chmod( $base, 0770 );

		try {
			$this->assertSame( 'ok', Storage\default_handler()->prepare_directory( $base . '/62' ) );
			$this->assertSame( 0700, fileperms( $base ) & 0777, 'The strict rules set the mode 0700.' );
		} finally {
			$this->remove_directory( $base );
		}
	}

	public function test_a_base_directory_that_is_a_link_is_refused() : void {
		$this->mkdir_p_stand_in();
		$real = $this->scratch_directory();
		$link = $real . '-link';
		mkdir( $real, 0700 );
		symlink( $real, $link );

		try {
			$this->assertSame( 'unsafe:its parent directory is a symbolic link', Storage\default_handler()->prepare_directory( $link . '/52' ) );
			$this->assertSame( 0700, fileperms( $real ) & 0777 );
		} finally {
			unlink( $link );
			$this->remove_directory( $real );
		}
	}

	public function test_an_attachment_directory_that_is_a_link_is_refused() : void {
		$this->mkdir_p_stand_in();
		$base   = $this->scratch_directory();
		$target = $this->scratch_directory();
		mkdir( $base, 0700 );
		mkdir( $target, 0755 );
		symlink( $target, $base . '/53' );

		try {
			$this->assertSame( 'unsafe:the directory is a symbolic link', Storage\default_handler()->prepare_directory( $base . '/53' ) );
			$this->assertSame( 0755, fileperms( $target ) & 0777, 'The link target is left alone.' );
		} finally {
			unlink( $base . '/53' );
			$this->remove_directory( $base );
			$this->remove_directory( $target );
		}
	}

	public function test_a_base_directory_owned_by_another_user_is_refused() : void {
		$base = realpath( '/tmp' );

		if ( ! function_exists( 'posix_geteuid' ) || 0 === posix_geteuid() || false === $base || is_link( $base ) || 0 !== fileowner( $base ) ) {
			$this->markTestSkipped( 'Needs a directory owned by root and a process that is not root.' );
		}

		Functions\when( 'wp_mkdir_p' )->justReturn( true );

		$this->assertSame( 'unsafe:its parent directory belongs to another user', Storage\default_handler()->prepare_directory( $base . '/hmpc-not-created' ) );
		$this->assertSame( 0, fileowner( $base ), 'The directory is left alone.' );
	}

	public function test_a_configured_directory_that_others_can_access_and_cannot_be_changed_fails_the_check_without_the_owner_check() : void {
		$base = realpath( '/tmp' );

		if ( ! function_exists( 'posix_geteuid' ) || 0 === posix_geteuid() || false === $base || is_link( $base ) || 0 !== fileowner( $base ) ) {
			$this->markTestSkipped( 'Needs a directory owned by root and a process that is not root.' );
		}

		Functions\when( 'wp_mkdir_p' )->justReturn( true );

		$this->assertSame( 'unsafe:its parent directory can be accessed by other users', Storage\default_handler()->prepare_directory( $base . '/hmpc-not-created', false ) );
		$this->assertSame( 0, fileowner( $base ), 'The directory is left alone.' );
	}

	/**
	 * Make the directory owner check see a directory as belonging to another user.
	 *
	 * @param string $directory A directory the process owns.
	 */
	private function pretend_directories_belong_to_another_user( string $directory ) : void {
		Functions\when( 'posix_geteuid' )->justReturn( fileowner( $directory ) + 1 );
	}

	public function test_the_owner_check_applies_only_when_it_is_asked_for() : void {
		$this->mkdir_p_stand_in();
		$base = $this->scratch_directory();
		mkdir( $base, 0700 );
		$this->pretend_directories_belong_to_another_user( $base );

		try {
			$this->assertSame( 'unsafe:its parent directory belongs to another user', Storage\default_handler()->prepare_directory( $base . '/54', true ) );
			$this->assertSame( 'ok', Storage\default_handler()->prepare_directory( $base . '/54', false ), 'A configured directory is accepted when it is private and can be written to.' );
		} finally {
			$this->remove_directory( $base );
		}
	}

	public function test_a_directory_that_cannot_be_created_under_a_link_is_unsafe_not_uncreatable() : void {
		$real = $this->scratch_directory();
		$link = $real . '-link';
		mkdir( $real, 0700 );
		symlink( $real, $link );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		try {
			$this->assertSame( 'unsafe:its parent directory is a symbolic link', Storage\default_handler()->prepare_directory( $link . '/55' ) );
		} finally {
			unlink( $link );
			$this->remove_directory( $real );
		}
	}

	public function test_a_directory_that_cannot_be_created_under_a_missing_parent_is_uncreatable() : void {
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		$this->assertSame( 'uncreatable', Storage\default_handler()->prepare_directory( $this->scratch_directory() . '/56' ) );
	}

	public function test_a_directory_that_cannot_be_created_on_a_full_disk_is_no_space() : void {
		$this->disk_free_space_is( 0.0 );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		$this->assertSame( 'no_space', Storage\default_handler()->prepare_directory( $this->scratch_directory() . '/80' ) );
		$this->assertSame( 'no_space', Storage\default_handler()->prepare_directory( $this->scratch_directory() . '/80', false ) );
	}

	public function test_a_directory_that_cannot_be_created_is_no_space_when_the_error_says_so() : void {
		$this->disk_free_space_is( 10.0 * 1024 * 1024 * 1024 );
		$this->last_error_is( 'mkdir(): No space left on device' );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		$this->assertSame( 'no_space', Storage\default_handler()->prepare_directory( $this->scratch_directory() . '/81' ) );
	}

	public function test_a_directory_that_cannot_be_created_is_no_space_when_the_error_says_the_quota_is_exceeded() : void {
		$this->disk_free_space_is( 10.0 * 1024 * 1024 * 1024 );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		foreach ( [ 'mkdir(): Disk quota exceeded', 'mkdir(): Disc quota exceeded' ] as $message ) {
			$this->last_error_is( $message );

			$this->assertSame( 'no_space', Storage\default_handler()->prepare_directory( $this->scratch_directory() . '/85' ), $message );
		}
	}

	public function test_a_directory_that_cannot_be_created_with_space_left_is_uncreatable() : void {
		$this->disk_free_space_is( 10.0 * 1024 * 1024 * 1024 );
		$this->last_error_is( 'mkdir(): Permission denied' );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		$this->assertSame( 'uncreatable', Storage\default_handler()->prepare_directory( $this->scratch_directory() . '/82' ) );
	}

	public function test_a_free_space_that_cannot_be_read_is_ignored() : void {
		\Patchwork\redefine( 'disk_free_space', static fn() => false );
		$this->last_error_is( null );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		$this->assertSame( 'uncreatable', Storage\default_handler()->prepare_directory( $this->scratch_directory() . '/83' ) );
	}

	public function test_a_directory_that_cannot_be_created_under_a_link_is_unsafe_on_a_full_disk() : void {
		$real = $this->scratch_directory();
		$link = $real . '-link';
		mkdir( $real, 0700 );
		symlink( $real, $link );
		$this->disk_free_space_is( 0.0 );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		try {
			$this->assertSame( 'unsafe:its parent directory is a symbolic link', Storage\default_handler()->prepare_directory( $link . '/84' ) );
		} finally {
			unlink( $link );
			$this->remove_directory( $real );
		}
	}

	public function test_a_directory_that_cannot_be_created_in_a_parent_that_cannot_be_written_to_is_unsafe_in_both_modes() : void {
		$this->skip_when_a_read_only_directory_is_writable();
		$this->mkdir_p_stand_in();
		$base = $this->scratch_directory();
		mkdir( $base, 0500 );
		chmod( $base, 0500 );

		try {
			$this->assertSame( 'unsafe:an existing parent directory is not writable by this process', Storage\default_handler()->prepare_directory( $base . '/65', false ) );
			$this->assertSame( 'unsafe:an existing parent directory is not writable by this process', Storage\default_handler()->prepare_directory( $base . '/missing/66', false ) );
			$this->assertSame( 'unsafe:an existing parent directory is not writable by this process', Storage\default_handler()->prepare_directory( $base . '/65' ) );
			$this->assertSame( 0700, fileperms( $base ) & 0777, 'The strict rules make the owner\'s directory usable for the next run.' );
		} finally {
			$this->remove_directory( $base );
		}
	}

	public function test_a_file_is_left_in_place_when_a_configured_base_directory_cannot_be_written_to() : void {
		$this->skip_when_a_read_only_directory_is_writable();
		$base = $this->scratch_directory();
		mkdir( $base, 0500 );
		chmod( $base, 0500 );
		$path = $this->attachment_to_quarantine( $base );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 39 );

			$this->assertFalse( $result['ok'] );
			$this->assertSame( 'Quarantine directory failed a safety check (an existing parent directory is not writable by this process); quarantine will be retried.', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( [], $meta, 'No quarantine record is written.' );
		} finally {
			@unlink( $path );
			$this->remove_directory( $base );
		}
	}

	/**
	 * Skip a test that needs a mode 0500 directory this process can't write to.
	 */
	private function skip_when_a_read_only_directory_is_writable() : void {
		$directory = $this->root . '/read-only-probe';
		mkdir( $directory, 0500 );
		chmod( $directory, 0500 );
		$writable = wp_is_writable( $directory );
		rmdir( $directory );

		if ( $writable ) {
			$this->markTestSkipped( 'Needs a process that cannot write to a mode 0500 directory.' );
		}
	}

	/**
	 * Point quarantine at a directory through the filter, and give an attachment a local file to move there.
	 *
	 * @param string $base Directory that holds the quarantine directories, or an empty string to keep the default.
	 * @return string The attachment's file.
	 */
	private function attachment_to_quarantine( string $base ) : string {
		$path = $this->attachment_file( 'hmpc-quarantine-flow-' );
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'wp_unique_filename' )->alias( static fn( string $directory, string $name ) : string => $name );

		if ( '' !== $base ) {
			Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->andReturn( $base );
		}

		return $path;
	}

	/**
	 * Make a scratch directory that holds a link where the default quarantine base directory would be.
	 *
	 * @return array{0: string, 1: string} The temporary directory and the real directory the link points to.
	 */
	private function default_base_that_is_a_link() : array {
		$temp   = $this->root . '/linked-temp';
		$target = $this->root . '/linked-target';
		mkdir( $temp, 0700 );
		mkdir( $target, 0700 );
		symlink( $target, $temp . '/hm-media-pii-cleaner-quarantine-' . self::SUFFIX );
		$GLOBALS['hm_test_temp_dir'] = $temp;

		return [ $temp, $target ];
	}

	public function test_a_file_is_left_in_place_when_the_default_base_directory_is_a_link() : void {
		$this->default_base_that_is_a_link();
		$path = $this->attachment_to_quarantine( '' );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 33 );

			$this->assertFalse( $result['ok'] );
			$this->assertSame( 'Quarantine directory failed a safety check (its parent directory is a symbolic link); quarantine will be retried.', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( [], $meta, 'No quarantine record is written.' );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_file_is_left_in_place_when_the_default_base_directory_is_a_link_and_the_directory_cannot_be_created() : void {
		$this->default_base_that_is_a_link();
		$path = $this->attachment_to_quarantine( '' );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 34 );

			$this->assertFalse( $result['ok'] );
			$this->assertStringContainsString( 'failed a safety check (its parent directory is a symbolic link)', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( [], $meta );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_configured_base_directory_that_is_a_link_is_used() : void {
		$real = $this->root . '/shared';
		$link = $this->root . '/current';
		mkdir( $real, 0700 );
		symlink( $real, $link );
		$path = $this->attachment_to_quarantine( $link );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 37 );

			$this->assertTrue( $result['ok'], $result['detail'] );
			$this->assertFileDoesNotExist( $path );
			$this->assertSame( $link . '/37', $meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
			$this->assertSame( 'unsafe bytes', file_get_contents( $real . '/37/' . basename( $path ) ) );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_file_is_left_in_place_when_the_attachment_directory_in_a_configured_location_is_a_link() : void {
		$base   = $this->root . '/configured';
		$target = $this->root . '/elsewhere';
		mkdir( $base, 0700 );
		mkdir( $target, 0700 );
		symlink( $target, $base . '/38' );
		$path = $this->attachment_to_quarantine( $base );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 38 );

			$this->assertFalse( $result['ok'] );
			$this->assertSame( 'Quarantine directory failed a safety check (the directory is a symbolic link); quarantine will be retried.', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( [], $meta );
			$this->assertSame( [], array_diff( scandir( $target ), [ '.', '..' ] ) );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_regular_file_where_a_directory_belongs_is_unsafe_in_both_modes() : void {
		$this->mkdir_p_stand_in();
		$base = $this->scratch_directory();
		mkdir( $base, 0700 );
		file_put_contents( $base . '/71', 'x' );
		file_put_contents( $base . '-file', 'x' );

		try {
			$this->assertSame( 'unsafe:the directory is not a directory', Storage\default_handler()->prepare_directory( $base . '/71', false ) );
			$this->assertSame( 'unsafe:the directory is not a directory', Storage\default_handler()->prepare_directory( $base . '/71' ) );
			$this->assertSame( 'unsafe:its parent directory is not a directory', Storage\default_handler()->prepare_directory( $base . '-file/72', false ) );
			$this->assertSame( 'unsafe:its parent directory is not a directory', Storage\default_handler()->prepare_directory( $base . '-file/72' ) );
		} finally {
			unlink( $base . '-file' );
			$this->remove_directory( $base );
		}
	}

	public function test_a_file_is_left_in_place_when_a_configured_base_directory_is_a_regular_file() : void {
		$base = $this->root . '/configured';
		file_put_contents( $base, 'x' );
		$path = $this->attachment_to_quarantine( $base );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 40 );

			$this->assertFalse( $result['ok'] );
			$this->assertSame( 'Quarantine directory failed a safety check (its parent directory is not a directory); quarantine will be retried.', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( [], $meta, 'No quarantine record is written.' );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_file_is_left_in_place_when_the_attachment_directory_in_a_configured_location_is_a_regular_file() : void {
		$base = $this->root . '/configured';
		mkdir( $base, 0700 );
		file_put_contents( $base . '/41', 'x' );
		$path = $this->attachment_to_quarantine( $base );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 41 );

			$this->assertFalse( $result['ok'] );
			$this->assertSame( 'Quarantine directory failed a safety check (the directory is not a directory); quarantine will be retried.', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( [], $meta );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_file_is_left_in_place_when_the_default_base_directory_is_a_regular_file() : void {
		mkdir( $this->root . '/scratch-temp', 0700 );
		file_put_contents( $this->temp_default, 'x' );
		$path = $this->attachment_to_quarantine( '' );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 42 );

			$this->assertFalse( $result['ok'] );
			$this->assertSame( 'Quarantine directory failed a safety check (its parent directory is not a directory); quarantine will be retried.', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( [], $meta );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_file_is_left_in_place_when_the_attachment_directory_in_the_default_location_is_a_regular_file() : void {
		mkdir( $this->temp_default, 0700, true );
		file_put_contents( $this->temp_default . '/43', 'x' );
		$path = $this->attachment_to_quarantine( '' );
		$meta = &$this->record_meta();

		try {
			$result = Files\quarantine_attachment( 43 );

			$this->assertFalse( $result['ok'] );
			$this->assertSame( 'Quarantine directory failed a safety check (the directory is not a directory); quarantine will be retried.', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( [], $meta );
		} finally {
			@unlink( $path );
		}
	}

	public function test_a_file_is_left_in_place_when_the_default_temporary_location_belongs_to_another_user() : void {
		$temp                        = $this->scratch_directory();
		$GLOBALS['hm_test_temp_dir'] = $temp;
		mkdir( $temp, 0700 );
		$this->pretend_directories_belong_to_another_user( $temp );
		$path = $this->attachment_to_quarantine( '' );
		$meta = &$this->record_meta();

		try {
			$this->assertTrue( Files\quarantine_dir_is_default_temp() );

			$result = Files\quarantine_attachment( 35 );

			$this->assertFalse( $result['ok'] );
			$this->assertSame( 'Quarantine directory failed a safety check (its parent directory belongs to another user); quarantine will be retried.', $result['detail'] );
			$this->assertFileExists( $path );
			$this->assertSame( [], $meta );
		} finally {
			@unlink( $path );
			$this->remove_directory( $temp );
		}
	}

	public function test_a_configured_directory_that_belongs_to_another_user_is_used_when_it_can_be_written_to() : void {
		$base = $this->scratch_directory();
		mkdir( $base, 0700 );
		$this->pretend_directories_belong_to_another_user( $base );
		$path = $this->attachment_to_quarantine( $base );
		$meta = &$this->record_meta();

		try {
			$this->assertFalse( Files\quarantine_dir_is_default_temp() );

			$result = Files\quarantine_attachment( 36 );

			$this->assertTrue( $result['ok'], $result['detail'] );
			$this->assertFileDoesNotExist( $path );
			$this->assertSame( $base . '/36', $meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
			$this->assertSame( 'unsafe bytes', file_get_contents( $base . '/36/' . basename( $path ) ) );
		} finally {
			@unlink( $path );
			$this->remove_directory( $base );
		}
	}

	public function test_the_constant_replaces_the_default() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', '/private/volume' );

		$this->assertSame( '/private/volume', Files\quarantine_base_dir() );
		$this->assertFalse( Files\quarantine_dir_is_default_temp() );
	}

	public function test_the_filter_replaces_the_default() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->with( $this->temp_default )->andReturn( 's3://bucket/hm-media-pii-cleaner-quarantine' );

		$this->assertSame( 's3://bucket/hm-media-pii-cleaner-quarantine', Files\quarantine_base_dir() );
		$this->assertFalse( Files\quarantine_dir_is_default_temp() );
	}

	public function test_the_filter_replaces_the_constant() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', '/private/volume' );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->with( '/private/volume' )->andReturn( '/other/volume' );

		$this->assertSame( '/other/volume', Files\quarantine_base_dir() );
	}

	public function test_a_filter_that_returns_the_default_unchanged_still_counts_as_the_default() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->andReturn( $this->temp_default );

		$this->assertTrue( Files\quarantine_dir_is_default_temp() );
	}

	public function test_a_bad_filter_result_falls_back_to_the_default() : void {
		Functions\expect( '_doing_it_wrong' )->times( 3 )->with( 'hm_media_pii_cleaner_quarantine_dir', \Mockery::type( 'string' ), \Mockery::type( 'string' ) );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->times( 3 )->andReturn( '', [ '/a' ], null );

		$this->assertSame( $this->temp_default, Files\quarantine_base_dir() );
		$this->assertSame( $this->temp_default, Files\quarantine_base_dir() );
		$this->assertSame( $this->temp_default, Files\quarantine_base_dir() );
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
		$volume  = $this->root . '/volume';
		file_put_contents( $path, 'unsafe bytes' );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->andReturn( $volume );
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
			$this->assertSame( [ $volume . '/13' ], $created );
			$this->assertStringNotContainsString( $volume, $result['detail'] );
			$this->assertStringNotContainsString( 'scratch-temp', $result['detail'] );
		} finally {
			@unlink( $path );
		}
	}

	public function test_status_report_prints_the_directory_and_says_when_it_is_the_temporary_default() : void {
		$this->enable_quarantine();
		$logged = $this->status_report_output();

		$this->assertContains( 'Quarantine directory: ' . $this->temp_default . ' (system temporary directory; it may not persist, so set a private, persistent location)', $logged );
	}

	public function test_status_report_prints_a_configured_directory_without_the_warning() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', '/private/volume' );

		$this->assertContains( 'Quarantine directory: /private/volume', $this->status_report_output() );
	}

	public function test_the_admin_notice_warns_an_administrator_when_the_default_is_in_use() : void {
		$this->enable_quarantine();
		$html = $this->admin_notice( [ 'upload_files' => true, 'manage_options' => true ] );

		$this->assertStringContainsString( 'Quarantined copies are in a temporary directory that may not persist', $html );
		$this->assertStringNotContainsString( 'scratch-temp', $html );
	}

	public function test_the_admin_notice_does_not_warn_when_quarantine_is_off() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->with( false, 0, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED )->andReturn( false );
		$GLOBALS['hm_test_site_options'] = [];

		$html = $this->admin_notice( [ 'upload_files' => true, 'manage_options' => true ] );

		$this->assertStringContainsString( 'could not be automatically sanitized', $html );
		$this->assertStringNotContainsString( 'temporary directory', $html );
		$this->assertSame( [], $GLOBALS['hm_test_site_options'], 'A site that does not quarantine never makes a directory name.' );
	}

	public function test_status_report_leaves_out_the_temporary_note_when_quarantine_is_off() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->andReturn( false );

		$this->assertContains( 'Quarantine directory: ' . $this->temp_default, $this->status_report_output() );
	}

	public function test_status_report_says_when_there_is_no_usable_default() : void {
		$this->enable_quarantine();
		define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		$GLOBALS['hm_test_temp_dir'] = sys_get_temp_dir() . '/hmpc-served';

		$this->assertContains( 'Quarantine directory: none. ' . self::NO_LOCATION_MESSAGE, $this->status_report_output() );
	}

	public function test_status_report_says_nothing_about_a_missing_location_when_quarantine_is_off() : void {
		define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		$GLOBALS['hm_test_temp_dir'] = sys_get_temp_dir() . '/hmpc-served';
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->andReturn( false );

		$this->assertContains( 'Quarantine directory: none', $this->status_report_output() );
	}

	public function test_the_admin_notice_tells_an_administrator_when_there_is_no_usable_location() : void {
		$this->enable_quarantine();
		define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		$GLOBALS['hm_test_temp_dir'] = sys_get_temp_dir() . '/hmpc-served';

		$html = $this->admin_notice( [ 'upload_files' => true, 'manage_options' => true ] );

		$this->assertStringContainsString( esc_html( self::NO_LOCATION_MESSAGE ), $html );
		$this->assertStringNotContainsString( 'temporary directory', $html );
	}

	public function test_the_admin_notice_does_not_tell_a_user_who_cannot_manage_options_about_a_missing_location() : void {
		define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		$GLOBALS['hm_test_temp_dir'] = sys_get_temp_dir() . '/hmpc-served';

		$this->assertStringNotContainsString( 'No private quarantine location', $this->admin_notice( [ 'upload_files' => true, 'manage_options' => false ] ) );
	}

	public function test_the_admin_notice_does_not_report_a_missing_location_when_quarantine_is_off() : void {
		define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		$GLOBALS['hm_test_temp_dir'] = sys_get_temp_dir() . '/hmpc-served';
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->andReturn( false );

		$this->assertStringNotContainsString( 'No private quarantine location', $this->admin_notice( [ 'upload_files' => true, 'manage_options' => true ] ) );
	}

	public function test_the_admin_notice_does_not_report_a_missing_location_when_one_is_configured() : void {
		define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
		$GLOBALS['hm_test_temp_dir'] = sys_get_temp_dir() . '/hmpc-served';
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', '/private/volume' );

		$this->assertStringNotContainsString( 'No private quarantine location', $this->admin_notice( [ 'upload_files' => true, 'manage_options' => true ] ) );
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
		$default = $this->temp_default;
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $attachment_id, string $key ) : string => HM_MEDIA_PII_CLEANER_QUARANTINE_META === $key ? $default . '/15' : 'flagged'
		);

		ob_start();
		Status\render_media_column( 'hm_media_pii_cleaner_status', 15 );
		$html = ob_get_clean();

		$this->assertStringNotContainsString( 'scratch-temp', $html );
	}

	/**
	 * Make a local file for an attachment and mock the functions that find it.
	 *
	 * @param string $prefix Start of the file's name.
	 * @return string The file's path.
	 */
	private function attachment_file( string $prefix ) : string {
		$path = tempnam( sys_get_temp_dir(), $prefix );
		file_put_contents( $path, 'unsafe bytes' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		$this->mkdir_p_stand_in();

		return $path;
	}

	/**
	 * Mock the post meta functions and record what is written.
	 *
	 * @return array<string, string> Reference to the meta written, by key.
	 */
	private function &record_meta() : array {
		$meta = [];
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $attachment_id, string $key, string $value ) use ( &$meta ) : void {
				$meta[ $key ] = $value;
			}
		);

		return $meta;
	}

	/**
	 * Back the post meta functions with an array.
	 *
	 * @param array<string, string> $initial Meta to start with, by key.
	 * @return array<string, string> Reference to the meta, by key.
	 */
	private function &stored_meta( array $initial ) : array {
		$store = $initial;
		Functions\when( 'get_post_meta' )->alias( static fn( int $id, string $key = '' ) : string => $store[ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $id, string $key, string $value ) use ( &$store ) : void {
				$store[ $key ] = $value;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			static function ( int $id, string $key ) use ( &$store ) : void {
				unset( $store[ $key ] );
			}
		);

		return $store;
	}

	private function disk_free_space_is( float $bytes ) : void {
		\Patchwork\redefine( 'disk_free_space', static fn() => $bytes );
	}

	/**
	 * Make `error_get_last()` report the given message, or no error when null.
	 */
	private function last_error_is( ?string $message ) : void {
		\Patchwork\redefine(
			'error_get_last',
			static fn() => null === $message ? null : [
				'type'    => E_WARNING,
				'message' => $message,
				'file'    => __FILE__,
				'line'    => __LINE__,
			]
		);
	}

	private function mkdir_p_stand_in() : void {
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $directory ) : bool => is_dir( $directory ) || @mkdir( $directory, 0777, true ) );
	}

	private function scratch_directory() : string {
		return sys_get_temp_dir() . '/hmpc-private-dir-' . bin2hex( random_bytes( 6 ) );
	}

	private function remove_directory( string $directory ) : void {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		chmod( $directory, 0700 );

		foreach ( scandir( $directory ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				is_dir( $directory . '/' . $entry ) && ! is_link( $directory . '/' . $entry ) ? $this->remove_directory( $directory . '/' . $entry ) : unlink( $directory . '/' . $entry );
			}
		}

		rmdir( $directory );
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
			static fn( array $args ) : array => [ HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, HM_MEDIA_PII_CLEANER_STATUS_FAILED ] === $args['meta_query'][0]['value'] ? [ 1 ] : []
		);

		ob_start();
		Status\render_admin_notice();

		return (string) ob_get_clean();
	}
}
