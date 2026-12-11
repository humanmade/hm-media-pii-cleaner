<?php

namespace HM\MediaPiiCleaner\Tests;

use Aws\Result;
use HM\MediaPiiCleaner\Files;

require_once __DIR__ . '/RestoreTestCase.php';

/**
 * `Files\delete_quarantine_copies()`: which copies of a restored attachment are deleted, and which are kept.
 */
class DeleteQuarantineCopiesTest extends RestoreTestCase {

	/**
	 * Make the attachment look restored: originals in place, a backup, and no quarantine record.
	 */
	private function restored_attachment() : void {
		$this->quarantined_attachment();
		$this->put( $this->uploads( 'photo.jpg' ), self::MAIN );
		$this->put( $this->uploads( 'photo-150x150.jpg' ), self::THUMB );

		$this->meta[ self::ID ] = [
			HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META => json_encode(
				[
					'status'      => 'flagged',
					'detail'      => 'detail',
					'quarantine'  => $this->scratch . '/q/' . self::ID,
					'restored_at' => '2026-12-10T10:00:00+00:00',
				]
			),
		];
	}

	public function test_a_dry_run_deletes_nothing() : void {
		$this->restored_attachment();

		$outcome = Files\delete_quarantine_copies( self::ID );

		$this->assertSame( 'would_delete', $outcome['result'] );
		$this->assertSame( 2, $outcome['files'] );
		$this->assertFileExists( $this->quarantine( 'photo.jpg' ) );
		$this->assertFileExists( $this->quarantine( 'photo-150x150-1.jpg' ) );
	}

	public function test_copies_whose_originals_match_are_deleted() : void {
		$this->restored_attachment();

		$outcome = Files\delete_quarantine_copies( self::ID, true );

		$this->assertSame( 'deleted', $outcome['result'] );
		$this->assertSame( hash( 'sha256', self::MAIN ), $outcome['sha256'] );
		$this->assertFileDoesNotExist( $this->quarantine( 'photo.jpg' ) );
		$this->assertFileDoesNotExist( $this->quarantine( 'photo-150x150-1.jpg' ) );
		$this->assertSame( self::MAIN, file_get_contents( $this->uploads( 'photo.jpg' ) ) );
	}

	public function test_a_copy_is_kept_when_its_original_is_missing() : void {
		$this->restored_attachment();
		unlink( $this->uploads( 'photo.jpg' ) );

		$outcome = Files\delete_quarantine_copies( self::ID, true );

		$this->assertSame( 'kept', $outcome['result'] );
		$this->assertStringContainsString( 'is missing', $outcome['detail'] );
		$this->assertFileExists( $this->quarantine( 'photo.jpg' ) );
		$this->assertFileDoesNotExist( $this->quarantine( 'photo-150x150-1.jpg' ) );
	}

	public function test_a_copy_is_kept_when_its_original_has_other_content() : void {
		$this->restored_attachment();
		$this->put( $this->uploads( 'photo.jpg' ), 'main bytes?' );

		$outcome = Files\delete_quarantine_copies( self::ID, true );

		$this->assertSame( 'kept', $outcome['result'] );
		$this->assertStringContainsString( 'does not match', $outcome['detail'] );
		$this->assertFileExists( $this->quarantine( 'photo.jpg' ) );
	}

	public function test_a_copy_is_kept_when_its_original_is_empty() : void {
		$this->restored_attachment();
		$this->put( $this->uploads( 'photo.jpg' ), '' );

		$this->assertSame( 'kept', Files\delete_quarantine_copies( self::ID, true )['result'] );
		$this->assertFileExists( $this->quarantine( 'photo.jpg' ) );
	}

	public function test_only_the_copy_that_matches_the_original_is_deleted() : void {
		$this->restored_attachment();
		$this->put( $this->quarantine( 'photo-1.jpg' ), 'an older version' );

		$outcome = Files\delete_quarantine_copies( self::ID, true );

		$this->assertSame( 'kept', $outcome['result'] );
		$this->assertFileDoesNotExist( $this->quarantine( 'photo.jpg' ) );
		$this->assertFileExists( $this->quarantine( 'photo-1.jpg' ) );
	}

	public function test_a_file_in_the_directory_that_matches_nothing_is_kept_and_listed() : void {
		$this->restored_attachment();
		$this->put( $this->quarantine( 'stray.txt' ), 'x' );

		$outcome = Files\delete_quarantine_copies( self::ID, true );

		$this->assertSame( 'kept', $outcome['result'] );
		$this->assertStringContainsString( 'stray.txt matches no file of the attachment.', $outcome['detail'] );
		$this->assertFileExists( $this->quarantine( 'stray.txt' ) );
		$this->assertFileDoesNotExist( $this->quarantine( 'photo.jpg' ) );
	}

	public function test_a_copy_with_a_numbered_name_and_a_lower_case_extension_is_deleted() : void {
		$this->restored_attachment();
		$this->attached[ self::ID ] = $this->uploads( 'IMG_1.JPG' );
		unset( $this->attachment_metadata[ self::ID ]['sizes'] );
		unlink( $this->quarantine( 'photo.jpg' ) );
		unlink( $this->quarantine( 'photo-150x150-1.jpg' ) );
		$this->put( $this->uploads( 'IMG_1.JPG' ), self::MAIN );
		$copy = $this->core_quarantine( 'IMG_1.JPG', self::MAIN );

		$this->assertSame( 'deleted', Files\delete_quarantine_copies( self::ID, true )['result'] );
		$this->assertFileDoesNotExist( $copy );
	}

	public function test_a_quarantine_directory_this_user_can_not_read_is_not_nothing_to_delete() : void {
		$this->restored_attachment();
		$this->lock( $this->scratch . '/q/' . self::ID );

		$outcome = Files\delete_quarantine_copies( self::ID, true );

		$this->assertSame( 'unreadable', $outcome['result'] );
		$this->assertStringContainsString( 'run the command as the web server user', $outcome['detail'] );
	}

	public function test_a_quarantine_directory_in_a_parent_this_user_can_not_enter_is_unreadable() : void {
		$this->restored_attachment();
		$this->lock( $this->scratch . '/q' );

		$this->assertSame( 'unreadable', Files\delete_quarantine_copies( self::ID, true )['result'] );
	}

	public function test_an_attachment_without_a_backup_is_not_touched() : void {
		$this->restored_attachment();
		unset( $this->meta[ self::ID ][ HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META ] );

		$this->assertSame( 'not_restored', Files\delete_quarantine_copies( self::ID, true )['result'] );
		$this->assertFileExists( $this->quarantine( 'photo.jpg' ) );
	}

	public function test_an_attachment_that_is_quarantined_again_keeps_its_copies() : void {
		$this->restored_attachment();
		$this->meta[ self::ID ][ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] = $this->scratch . '/q/' . self::ID;

		$this->assertSame( 'not_restored', Files\delete_quarantine_copies( self::ID, true )['result'] );
		$this->assertFileExists( $this->quarantine( 'photo.jpg' ) );
	}

	public function test_a_backup_without_a_directory_has_nothing_to_delete() : void {
		$this->restored_attachment();
		$this->meta[ self::ID ][ HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META ] = json_encode( [ 'quarantine' => 'none' ] );

		$this->assertSame( 'nothing_to_delete', Files\delete_quarantine_copies( self::ID, true )['result'] );
	}

	/**
	 * Set up a restored attachment whose copy is in a bucket, with the originals still local.
	 */
	private function bucket_copy() : void {
		$this->restored_attachment();
		unset( $this->attachment_metadata[ self::ID ]['sizes'] );
		unlink( $this->quarantine( 'photo.jpg' ) );
		unlink( $this->quarantine( 'photo-150x150-1.jpg' ) );
		$this->meta[ self::ID ][ HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META ] = json_encode( [ 'quarantine' => 's3://bucket/q/55' ] );
		$this->put( $this->uploads( 'photo-150x150.jpg' ), self::THUMB );
	}

	public function test_a_bucket_copy_is_deleted_and_the_delete_is_confirmed() : void {
		$this->bucket_copy();
		$this->queue_s3( $this->s3_head( 11 ), $this->s3_streamed( self::MAIN ), new Result( [] ), $this->s3_error( 'HeadObject', 'NotFound', 404 ) );

		$outcome = Files\delete_quarantine_copies( self::ID, true );

		$this->assertSame( 'deleted', $outcome['result'] );
		$this->assertSame( 'q/55/photo.jpg', $this->s3_calls( 'DeleteObject' )[0]['Key'] );
	}

	public function test_a_bucket_copy_that_is_still_there_after_the_delete_is_kept() : void {
		$this->bucket_copy();
		$this->queue_s3( $this->s3_head( 11 ), $this->s3_streamed( self::MAIN ), new Result( [] ), $this->s3_head( 11 ) );

		$outcome = Files\delete_quarantine_copies( self::ID, true );

		$this->assertSame( 'kept', $outcome['result'] );
		$this->assertStringContainsString( 'could not be deleted', $outcome['detail'] );
	}

	public function test_a_dry_run_sends_no_delete_to_the_bucket() : void {
		$this->bucket_copy();
		$this->queue_s3( $this->s3_head( 11 ), $this->s3_streamed( self::MAIN ) );

		$this->assertSame( 'would_delete', Files\delete_quarantine_copies( self::ID )['result'] );
		$this->assertSame( [], $this->s3_calls( 'DeleteObject' ) );
	}
}
