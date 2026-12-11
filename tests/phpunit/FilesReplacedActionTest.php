<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Status;
use HM\MediaPiiCleaner\Tests\Stubs\MemoryStreamWrapper;

require_once __DIR__ . '/Stubs/MemoryStreamWrapper.php';

/**
 * Status\set_status() reports rewritten files through
 * `hm_media_pii_cleaner_files_replaced`.
 */
class FilesReplacedActionTest extends TestCase {

	protected function setUp() : void {
		parent::setUp();
		$this->enable_quarantine();
		MemoryStreamWrapper::register();
		Files\take_replaced_paths();
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'delete_post_meta' )->justReturn( true );
	}

	protected function tearDown() : void {
		Files\take_replaced_paths();
		parent::tearDown();
	}

	public function test_action_fires_once_with_the_replaced_paths_and_status() : void {
		$first  = 'hmpcmem://bucket/uploads/a.pdf';
		$second = 'hmpcmem://bucket/uploads/a-150x150.jpg';
		Storage\write( $first, 'a' );
		Storage\write( $second, 'b' );

		Actions\expectDone( 'hm_media_pii_cleaner_files_replaced' )
			->once()
			->with( 77, [ $first, $second ], HM_MEDIA_PII_CLEANER_STATUS_SANITIZED );

		Status\set_status( 77, HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, 'Stripped 1.' );
		Status\set_status( 77, HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, 'Stripped 0.' );
	}

	public function test_action_does_not_fire_when_nothing_was_written() : void {
		Actions\expectDone( 'hm_media_pii_cleaner_files_replaced' )->never();

		Status\set_status( 78, HM_MEDIA_PII_CLEANER_STATUS_SANITIZED );
	}

	public function test_paths_do_not_carry_over_to_the_next_attachment() : void {
		$path = 'hmpcmem://bucket/uploads/b.pdf';
		Storage\write( $path, 'a' );

		Actions\expectDone( 'hm_media_pii_cleaner_files_replaced' )
			->once()
			->with( 79, [ $path ], HM_MEDIA_PII_CLEANER_STATUS_SANITIZED );

		Status\set_status( 79, HM_MEDIA_PII_CLEANER_STATUS_SANITIZED );
		Status\set_status( 80, HM_MEDIA_PII_CLEANER_STATUS_SANITIZED );
	}

	public function test_a_final_check_leak_fires_the_action_once_with_the_flagged_status() : void {
		$png  = (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' );
		$path = tempnam( sys_get_temp_dir(), 'hmpc-final-check-' );
		file_put_contents( $path, $png . 'trailing bytes' );
		Functions\when( 'get_attached_file' )->justReturn( $path );
		Functions\when( 'wp_basename' )->alias( 'basename' );
		// Flagging quarantines; report the attachment as already quarantined so no files move.
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $attachment_id, string $key ) : string => HM_MEDIA_PII_CLEANER_QUARANTINE_META === $key ? '/quarantine' : ''
		);
		$statuses = [];
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $attachment_id, string $key, string $value ) use ( &$statuses ) : void {
				if ( HM_MEDIA_PII_CLEANER_STATUS_META === $key ) {
					$statuses[] = $value;
				}
			}
		);
		Actions\expectDone( 'hm_media_pii_cleaner_files_replaced' )
			->once()
			->with( 81, [ $path ], HM_MEDIA_PII_CLEANER_STATUS_FLAGGED );

		try {
			Images\strip_chunked_image_attachment(
				81,
				[],
				static fn( string $data ) : array => [
					'data'            => $png,
					'stripped_chunks' => 1,
				],
				'stripped_chunks',
				'PNG',
				static fn( int $attachment_id ) : string => 'Residual metadata found.'
			);
		} finally {
			unlink( $path );
		}

		$this->assertSame( [ HM_MEDIA_PII_CLEANER_STATUS_FLAGGED ], $statuses );
	}
}
