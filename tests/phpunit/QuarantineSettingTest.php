<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\RenderGuard;
use HM\MediaPiiCleaner\Status;

/**
 * Flagging with and without taking files offline.
 */
class QuarantineSettingTest extends TestCase {

	/**
	 * Post meta written during a test.
	 *
	 * @var array<string, string>
	 */
	private array $meta = [];

	protected function setUp() : void {
		parent::setUp();
		$this->meta = [];
		Functions\when( 'delete_post_meta' )->justReturn( true );
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $attachment_id, string $key, string $value ) : void {
				$this->meta[ $key ] = $value;
			}
		);
	}

	public function test_quarantine_is_off_by_default_and_the_filter_can_turn_it_on() : void {
		$this->assertFalse( (bool) HM_MEDIA_PII_CLEANER_QUARANTINE );
		$this->assertFalse( Status\should_quarantine( 5, 'flagged' ) );

		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->with( false, 5, 'failed' )->andReturn( true );
		$this->assertTrue( Status\should_quarantine( 5, 'failed' ) );
	}

	public function test_default_records_the_status_and_leaves_files_in_place() : void {
		$path = tempnam( sys_get_temp_dir(), 'hm-quarantine-test-' );
		file_put_contents( $path, 'unsafe bytes' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'get_post_meta' )->justReturn( '' );

		try {
			Status\set_status( 20, 'flagged', 'Could not be proven clean.' );

			$this->assertFileExists( $path );
			$this->assertSame( 'unsafe bytes', file_get_contents( $path ) );
			$this->assertSame( 'flagged', $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
			$this->assertSame( 'Could not be proven clean. Not quarantined (quarantine disabled).', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
			$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
		} finally {
			unlink( $path );
		}
	}

	public function test_disabled_quarantine_note_is_the_whole_detail_when_none_was_given() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->andReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' );

		Status\set_status( 21, 'failed' );

		$this->assertSame( 'Not quarantined (quarantine disabled).', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
	}

	public function test_disabled_quarantine_does_not_claim_files_are_public_when_already_quarantined() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->andReturn( false );
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $attachment_id, string $key ) : string => HM_MEDIA_PII_CLEANER_QUARANTINE_META === $key ? '/private/25' : ''
		);

		Status\set_status( 25, 'flagged', 'Could not be proven clean.' );

		$this->assertSame( 'Could not be proven clean. Attachment files are already quarantined.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
	}

	public function test_quarantine_with_no_files_still_records_the_quarantine() : void {
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_attached_file' )->justReturn( '/uploads/already-gone.pdf' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

		$result = Files\quarantine_attachment( 26 );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'none', $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
	}

	public function test_the_deletion_fallback_records_the_quarantine() : void {
		$path = tempnam( sys_get_temp_dir(), 'hm-quarantine-delete-' );
		file_put_contents( $path, 'unsafe bytes' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );
		Functions\when( 'trailingslashit' )->alias( static fn( $path ) => rtrim( $path, '/' ) . '/' );

		try {
			$result = Files\quarantine_attachment( 27 );

			$this->assertTrue( $result['ok'] );
			$this->assertFileDoesNotExist( $path );
			$this->assertSame( 'deleted', $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		} finally {
			@unlink( $path );
		}
	}

	public function test_an_unreadable_local_file_is_deleted_when_the_quarantine_directory_cannot_be_made() : void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'File permissions are not enforced for root.' );
		}

		$path = tempnam( sys_get_temp_dir(), 'hm-quarantine-unreadable-' );
		file_put_contents( $path, 'unsafe bytes' );
		chmod( $path, 0000 );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'wp_mkdir_p' )->justReturn( false );
		Functions\when( 'trailingslashit' )->alias( static fn( $path ) => rtrim( $path, '/' ) . '/' );

		try {
			$this->assertSame( 'present', Storage\state( $path ) );

			$result = Files\quarantine_attachment( 29 );

			$this->assertTrue( $result['ok'] );
			$this->assertFileDoesNotExist( $path );
			$this->assertSame( 'deleted', $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		} finally {
			@chmod( $path, 0600 );
			@unlink( $path );
		}
	}

	public function test_a_failed_deletion_does_not_record_a_quarantine() : void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'File permissions are not enforced for root.' );
		}

		$directory = sys_get_temp_dir() . '/hmpc-undeletable-' . wp_generate_uuid4();
		mkdir( $directory );
		$path = $directory . '/doc.pdf';
		file_put_contents( $path, 'unsafe bytes' );
		chmod( $directory, 0500 );

		try {
			$result = Files\delete_unquarantinable_files( [ $path ], 28 );

			$this->assertFalse( $result['ok'] );
			$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
		} finally {
			chmod( $directory, 0700 );
			@unlink( $path );
			@rmdir( $directory );
		}
	}

	public function test_a_quarantine_record_of_none_or_deleted_blocks_the_url_of_a_flagged_attachment() : void {
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );

		foreach ( [ 'none', 'deleted' ] as $record ) {
			Functions\when( 'get_post_meta' )->alias(
				static fn( int $attachment_id, string $key ) : string => HM_MEDIA_PII_CLEANER_QUARANTINE_META === $key ? $record : 'flagged'
			);

			$this->assertTrue( Files\is_quarantined( 29 ) );
			$this->assertSame( '', RenderGuard\filter_attachment_url( 'https://example.test/uploads/doc.pdf', 29 ) );
		}
	}

	public function test_sanitized_status_never_asks_about_quarantine() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->never();

		Status\set_status( 22, 'sanitized' );

		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_DETAIL_META, $this->meta );
	}

	public function test_video_is_never_quarantined_and_never_asks() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->never();

		Status\set_status( 23, 'flagged', 'Video flagged.', false );

		$this->assertSame( 'Video flagged.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_enabled_quarantine_moves_the_files() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->with( false, 24, 'flagged' )->andReturn( true );
		$directory = sys_get_temp_dir() . '/hmpc-quarantine-' . wp_generate_uuid4();
		mkdir( $directory );
		$GLOBALS['hm_test_temp_dir'] = $directory;
		$path = $directory . '/doc.pdf';
		file_put_contents( $path, 'unsafe bytes' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'trailingslashit' )->alias( static fn( $path ) => rtrim( $path, '/' ) . '/' );
		Functions\when( 'wp_unique_filename' )->alias( static fn( $dir, $name ) => $name );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( $path ) => mkdir( $path, 0700, true ) );
		$quarantine = Files\quarantine_base_dir();

		try {
			Status\set_status( 24, 'flagged', 'Could not be proven clean.' );

			$this->assertFileDoesNotExist( $path );
			$this->assertSame( 'unsafe bytes', file_get_contents( $quarantine . '/24/doc.pdf' ) );
			$this->assertSame( $quarantine . '/24', $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
			$this->assertSame( 'Could not be proven clean. Public attachment files were quarantined.', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		} finally {
			foreach ( [ $path, $quarantine . '/24/doc.pdf' ] as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
			foreach ( [ $quarantine . '/24', $quarantine, $directory ] as $dir ) {
				if ( is_dir( $dir ) ) {
					rmdir( $dir );
				}
			}
		}
	}

	public function test_url_is_blocked_for_a_flagged_attachment_unless_quarantine_is_off() : void {
		$this->enable_quarantine();
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		$url = 'https://example.test/uploads/doc.pdf';

		$set_meta = function ( string $status, string $quarantine ) : void {
			Functions\when( 'get_post_meta' )->alias(
				static fn( int $attachment_id, string $key ) : string => HM_MEDIA_PII_CLEANER_QUARANTINE_META === $key ? $quarantine : $status
			);
		};

		$set_meta( 'flagged', '/private/30' );
		$this->assertSame( '', RenderGuard\filter_attachment_url( $url, 30 ) );

		$set_meta( 'failed', '/private/30' );
		$this->assertSame( '', RenderGuard\filter_attachment_url( $url, 30 ) );

		// Quarantine is on but not recorded, as when it was deferred or the fallback delete failed.
		$set_meta( 'flagged', '' );
		$this->assertSame( '', RenderGuard\filter_attachment_url( $url, 30 ) );
		$set_meta( 'failed', '' );
		$this->assertSame( '', RenderGuard\filter_attachment_url( $url, 30 ) );
		$this->assertFalse( RenderGuard\is_attachment_sanitized( 30 ) );

		$set_meta( 'sanitized', '/private/30' );
		$this->assertSame( $url, RenderGuard\filter_attachment_url( $url, 30 ) );
		$set_meta( 'sanitized', '' );
		$this->assertSame( $url, RenderGuard\filter_attachment_url( $url, 30 ) );
	}

	public function test_url_stays_hidden_for_an_attachment_quarantined_while_quarantine_is_off() : void {
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $attachment_id, string $key ) : string => HM_MEDIA_PII_CLEANER_QUARANTINE_META === $key ? '/private/32' : 'flagged'
		);

		$this->assertFalse( Status\should_quarantine( 32, 'flagged' ) );
		$this->assertSame( '', RenderGuard\filter_attachment_url( 'https://example.test/uploads/doc.pdf', 32 ) );
	}

	public function test_url_is_exposed_for_a_flagged_attachment_only_when_quarantine_is_off() : void {
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $attachment_id, string $key ) : string => HM_MEDIA_PII_CLEANER_QUARANTINE_META === $key ? '' : 'flagged'
		);
		$url = 'https://example.test/uploads/doc.pdf';

		$this->assertSame( $url, RenderGuard\filter_attachment_url( $url, 31 ) );
		$this->assertFalse( RenderGuard\is_attachment_sanitized( 31 ) );
	}
}
