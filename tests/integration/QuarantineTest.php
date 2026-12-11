<?php

namespace HM\MediaPiiCleaner\Tests\Integration;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * Quarantine of an attachment whose files are in a real bucket, with the
 * quarantine directory a prefix in the same bucket, in the temporary directory
 * and at a prefix set by the filter. Each test runs in its own process because
 * the quarantine directory can be a constant.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class QuarantineTest extends IntegrationTestCase {

	private const ATTACHMENT_ID = 4242;

	/**
	 * Post meta written during the test.
	 *
	 * @var array<string, string>
	 */
	private array $meta = [];

	protected function setUp() : void {
		parent::setUp();

		$this->meta = [];

		Functions\when( 'get_post_meta' )->alias( fn( int $attachment_id, string $key = '' ) : string => $this->meta[ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $attachment_id, string $key, string $value ) : void {
				$this->meta[ $key ] = $value;
			}
		);
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'trailingslashit' )->alias( static fn( string $path ) : string => rtrim( $path, '/' ) . '/' );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $directory ) : bool => is_dir( $directory ) || mkdir( $directory, 0777, true ) );
		Functions\when( 'wp_unique_filename' )->alias(
			static fn( string $directory, string $name ) : string => file_exists( $directory . '/' . $name ) ? bin2hex( random_bytes( 3 ) ) . '-' . $name : $name
		);
	}

	public function test_quarantine_moves_the_public_objects_to_private_ones() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', $this->url( 'quarantine' ) );
		$main_key  = 'uploads/2026/01/annual report.pdf';
		$thumb_key = 'uploads/2026/01/annual report-150x150.jpg';
		$main      = random_bytes( 2048 );
		$thumb     = random_bytes( 512 );
		$this->seed( $main_key, $main, [ 'ACL' => 'public-read', 'ContentType' => 'application/pdf' ] );
		$this->seed( $thumb_key, $thumb, [ 'ACL' => 'public-read', 'ContentType' => 'image/jpeg' ] );

		Functions\when( 'get_attached_file' )->justReturn( $this->url( $main_key ) );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [ 'sizes' => [ [ 'file' => 'annual report-150x150.jpg' ] ] ] );

		$result = Files\quarantine_attachment( self::ATTACHMENT_ID );
		$names  = $this->command_names();
		$this->assert_no_acl_and_grants_together();

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( 0, count( array_keys( $names, 'PutObject', true ) ), 'Objects are copied on the server; PHP only reads them to verify the copy.' );
		$this->assertSame( 2, count( array_keys( $names, 'CopyObject', true ) ), 'Each file is copied with one CopyObject.' );
		$this->assertSame( 4, count( array_keys( $names, 'GetObject', true ) ), 'Each copied file is read twice, at the source and at the copy, to verify it.' );
		$this->assertSame( $this->url( 'quarantine/' . self::ATTACHMENT_ID ), $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );

		$this->assertSame( 404, $this->head_status( $main_key ), 'The public file is gone.' );
		$this->assertSame( 404, $this->head_status( $thumb_key ), 'The public size is gone.' );

		foreach (
			[
				'quarantine/4242/annual report.pdf'          => $main,
				'quarantine/4242/annual report-150x150.jpg' => $thumb,
			] as $key => $bytes
		) {
			$this->assertSame( hash( 'sha256', $bytes ), hash( 'sha256', (string) $this->body( $key ) ), "{$key} holds the original bytes." );

			$grants = $this->grants( $key );
			$this->assertSame( [], array_filter( $grants, static fn( string $grant ) : bool => str_starts_with( $grant, 'Group|' ) ), "{$key} is not readable by a group." );
			$this->assertCount( 1, $grants, "{$key} is readable by its owner only." );
		}
	}

	public function test_sites_with_the_same_attachment_id_and_file_name_keep_separate_copies() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', $this->url( 'quarantine' ) );
		$GLOBALS['hm_test_multisite'] = true;
		$bytes                        = [];

		foreach ( [ 2, 3 ] as $blog_id ) {
			$GLOBALS['hm_test_blog_id'] = $blog_id;
			$this->meta                 = [];
			$key                        = 'uploads/sites/' . $blog_id . '/photo.jpg';
			$bytes[ $blog_id ]          = random_bytes( 512 );
			$this->seed( $key, $bytes[ $blog_id ], [ 'ACL' => 'public-read' ] );
			Functions\when( 'get_attached_file' )->justReturn( $this->url( $key ) );
			Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

			$result = Files\quarantine_attachment( self::ATTACHMENT_ID );

			$this->assertTrue( $result['ok'], $result['detail'] );
			$this->assertSame( $this->url( 'quarantine/sites/' . $blog_id . '/' . self::ATTACHMENT_ID ), $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		}

		foreach ( [ 2, 3 ] as $blog_id ) {
			$this->assertSame( $bytes[ $blog_id ], $this->body( 'quarantine/sites/' . $blog_id . '/' . self::ATTACHMENT_ID . '/photo.jpg' ) );
		}

		$this->assertSame( 404, $this->head_status( 'quarantine/' . self::ATTACHMENT_ID . '/photo.jpg' ) );
	}

	public function test_a_key_without_an_extension_is_quarantined_without_core_choosing_a_name() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', $this->url( 'quarantine' ) );
		$key   = 'uploads/2026/01/photo';
		$bytes = random_bytes( 1024 );
		$this->seed( $key, $bytes, [ 'ACL' => 'public-read' ] );
		Functions\when( 'get_attached_file' )->justReturn( $this->url( $key ) );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

		$calls = new \stdClass();
		$calls->count = 0;
		Functions\when( 'wp_mkdir_p' )->alias(
			static function () use ( $calls ) : bool {
				++$calls->count;

				return true;
			}
		);
		// The loop in core's wp_unique_filename(), which has no bound. The wrapper says every path without an extension exists, so it never ends.
		Functions\when( 'wp_unique_filename' )->alias(
			static function ( string $directory, string $filename ) use ( $calls ) : string {
				++$calls->count;
				$number = '';
				$loops  = 0;

				while ( file_exists( $directory . '/' . $filename ) ) {
					if ( ++$loops > 1000 ) {
						throw new \LogicException( 'wp_unique_filename() would loop forever on an s3:// path without an extension.' );
					}

					$new_number = (int) $number + 1;
					$filename   = '' === (string) $number ? "{$filename}-{$new_number}" : str_replace( [ "-{$number}", "{$number}" ], "-{$new_number}", $filename );
					$number     = $new_number;
				}

				return $filename;
			}
		);

		$result = Files\quarantine_attachment( self::ATTACHMENT_ID );
		$this->assert_no_acl_and_grants_together();

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( 0, $calls->count, 'Core is not asked to create the directory or pick a name.' );
		$this->assertSame( $this->url( 'quarantine/' . self::ATTACHMENT_ID ), $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertSame( 404, $this->head_status( $key ), 'The public file is gone.' );
		$this->assertSame( hash( 'sha256', $bytes ), hash( 'sha256', (string) $this->body( 'quarantine/4242/photo' ) ), 'The quarantined file holds the original bytes under its own name.' );
		$this->assertCount( 1, $this->grants( 'quarantine/4242/photo' ), 'The quarantined file is readable by its owner only.' );
	}

	public function test_a_second_run_finds_the_attachment_already_quarantined() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', $this->url( 'quarantine' ) );
		$key = 'uploads/2026/01/report.pdf';
		$this->seed( $key, 'bytes', [ 'ACL' => 'public-read' ] );
		Functions\when( 'get_attached_file' )->justReturn( $this->url( $key ) );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

		$this->assertTrue( Files\quarantine_attachment( self::ATTACHMENT_ID )['ok'] );
		$this->history->clear();
		$result = Files\quarantine_attachment( self::ATTACHMENT_ID );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'Attachment files are already quarantined.', $result['detail'] );
		$this->assertSame( [], $this->command_names() );
	}

	public function test_with_no_location_set_an_object_is_streamed_into_the_temporary_directory_and_deleted_after_a_verified_copy() : void {
		$scratch                     = sys_get_temp_dir() . '/hmpc-integration-temp-' . bin2hex( random_bytes( 6 ) );
		$GLOBALS['hm_test_temp_dir'] = $scratch;
		$key                         = 'uploads/2026/01/report.pdf';
		$bytes                       = random_bytes( 4096 );
		$this->seed( $key, $bytes, [ 'ACL' => 'public-read' ] );
		Functions\when( 'get_attached_file' )->justReturn( $this->url( $key ) );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		$directory = Files\quarantine_base_dir() . '/' . self::ATTACHMENT_ID;

		try {
			$this->assertTrue( Files\quarantine_dir_is_default_temp() );

			$result = Files\quarantine_attachment( self::ATTACHMENT_ID );
			$names  = $this->command_names();

			$this->assertTrue( $result['ok'], $result['detail'] );
			$this->assertSame( $directory, $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
			$this->assertSame( hash( 'sha256', $bytes ), hash_file( 'sha256', $directory . '/report.pdf' ), 'The temporary copy holds the original bytes.' );
			$this->assertSame( 0700, fileperms( $directory ) & 0777, 'Only the owner can open the directory.' );
			$this->assertSame( 404, $this->head_status( $key ), 'The public object is gone.' );
			$this->assertContains( 'GetObject', $names, 'The object is streamed down.' );
			$this->assertNotContains( 'PutObject', $names );
			$this->assertLessThan( array_search( 'DeleteObject', $names, true ), array_search( 'GetObject', $names, true ), 'The source is deleted only after the copy.' );
		} finally {
			$this->remove_directory( $scratch );
			unset( $GLOBALS['hm_test_temp_dir'] );
		}
	}

	public function test_a_filter_can_point_quarantine_at_a_private_prefix_outside_uploads() : void {
		$prefix = 'hm-media-pii-cleaner-quarantine';
		$key    = 'uploads/2026/01/report.pdf';
		$bytes  = random_bytes( 2048 );
		$this->seed( $key, $bytes, [ 'ACL' => 'public-read' ] );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine_dir' )->andReturn( $this->url( $prefix ) );
		Functions\when( 'get_attached_file' )->justReturn( $this->url( $key ) );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

		$this->assertFalse( Files\quarantine_dir_is_default_temp() );

		$result = Files\quarantine_attachment( self::ATTACHMENT_ID );
		$this->assert_no_acl_and_grants_together();

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( $this->url( $prefix . '/' . self::ATTACHMENT_ID ), $this->meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertSame( 404, $this->head_status( $key ), 'The public object is gone.' );

		$quarantined = $prefix . '/' . self::ATTACHMENT_ID . '/report.pdf';
		$this->assertSame( hash( 'sha256', $bytes ), hash( 'sha256', (string) $this->body( $quarantined ) ) );
		$this->assertSame( [], array_filter( $this->grants( $quarantined ), static fn( string $grant ) : bool => str_starts_with( $grant, 'Group|' ) ), 'The copy is not readable by a group.' );
		$this->assertCount( 1, $this->grants( $quarantined ), 'The copy is readable by its owner only.' );
	}

	private function remove_directory( string $directory ) : void {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		foreach ( scandir( $directory ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				is_dir( $directory . '/' . $entry ) ? $this->remove_directory( $directory . '/' . $entry ) : @unlink( $directory . '/' . $entry );
			}
		}

		@rmdir( $directory );
	}
}
