<?php

namespace HM\MediaPiiCleaner\Tests;

use Aws\Result;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use HM\MediaPiiCleaner\Files;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

require_once __DIR__ . '/RestoreTestCase.php';

/**
 * `Files\restore_attachment()`: what is checked, copied and cleared for one quarantined attachment.
 */
class RestoreAttachmentTest extends RestoreTestCase {

	private function not_found() : \Exception {
		return $this->s3_error( 'HeadObject', 'NotFound', 404 );
	}

	private function assert_records_kept() : void {
		$this->assertSame( 'flagged', $this->meta[ self::ID ][ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertArrayHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta[ self::ID ] );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META, $this->meta[ self::ID ] );
	}

	public function test_dry_run_changes_nothing_and_fires_nothing() : void {
		$this->quarantined_attachment();
		Actions\expectDone( 'hm_media_pii_cleaner_restored' )->never();
		$before = $this->meta;

		$outcome = Files\restore_attachment( self::ID );

		$this->assertSame( 'would_restore', $outcome['result'] );
		$this->assertSame( 2, $outcome['files'] );
		$this->assertSame( hash( 'sha256', self::MAIN ), $outcome['sha256'] );
		$this->assertSame( $before, $this->meta );
		$this->assertSame( [], $this->cleaned );
		$this->assertFileDoesNotExist( $this->uploads( 'photo.jpg' ) );
		$this->assertFileDoesNotExist( $this->uploads( 'photo-150x150.jpg' ) );
	}

	public function test_apply_copies_every_file_backs_up_the_records_and_fires_the_action() : void {
		$this->quarantined_attachment();
		Actions\expectDone( 'hm_media_pii_cleaner_restored' )->once()->with( self::ID, [ $this->uploads( 'photo.jpg' ), $this->uploads( 'photo-150x150.jpg' ) ] );

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'restored', $outcome['result'] );
		$this->assertSame( self::MAIN, file_get_contents( $this->uploads( 'photo.jpg' ) ) );
		$this->assertSame( self::THUMB, file_get_contents( $this->uploads( 'photo-150x150.jpg' ) ) );
		$this->assertSame( self::MAIN, file_get_contents( $this->quarantine( 'photo.jpg' ) ) );

		$backup = $this->backup();
		$this->assertSame( 'flagged', $backup['status'] );
		$this->assertSame( 'Flagged: tag "x" in C:\\path', $backup['detail'] );
		$this->assertSame( $this->scratch . '/q/' . self::ID, $backup['quarantine'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $backup['restored_at'] );
		$this->assertSame( [ HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META ], array_keys( $this->meta[ self::ID ] ) );
		$this->assertSame( [ self::ID ], $this->cleaned );
	}

	public function test_a_multisite_record_path_is_restored_from() : void {
		$this->quarantined_attachment();
		$directory = $this->scratch . '/q/sites/3/' . self::ID;
		$this->put( $directory . '/photo.jpg', self::MAIN );
		$this->put( $directory . '/photo-150x150-1.jpg', self::THUMB );
		$this->remove_tree( $this->scratch . '/q/' . self::ID );
		$this->meta[ self::ID ][ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] = $directory;

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'restored', $outcome['result'] );
		$this->assertSame( self::MAIN, file_get_contents( $this->uploads( 'photo.jpg' ) ) );
		$this->assertSame( self::THUMB, file_get_contents( $this->uploads( 'photo-150x150.jpg' ) ) );
		$this->assertSame( $directory, $this->backup()['quarantine'] );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta[ self::ID ] );
	}

	public function test_a_record_of_none_has_nothing_to_copy_and_is_cleared_on_apply() : void {
		$this->quarantined_attachment();
		$this->meta[ self::ID ][ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] = 'none';
		Actions\expectDone( 'hm_media_pii_cleaner_restored' )->once()->with( self::ID, [] );

		$dry = Files\restore_attachment( self::ID );
		$this->assertSame( 'nothing_to_copy', $dry['result'] );
		$this->assertArrayHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta[ self::ID ] );

		$applied = Files\restore_attachment( self::ID, true );
		$this->assertSame( 'nothing_to_copy', $applied['result'] );
		$this->assertSame( 'none', $this->backup()['quarantine'] );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta[ self::ID ] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function records_without_a_copy() : array {
		return [
			'deleted'       => [ 'deleted' ],
			'not a path'    => [ 'quarantined somewhere' ],
			'relative path' => [ 'q/55' ],
		];
	}

	#[DataProvider( 'records_without_a_copy' )]
	public function test_a_record_that_is_not_a_directory_changes_nothing( string $record ) : void {
		$this->quarantined_attachment();
		$this->meta[ self::ID ][ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] = $record;
		Actions\expectDone( 'hm_media_pii_cleaner_restored' )->never();

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'no_copy', $outcome['result'] );
		$this->assertStringContainsString( 'backup or an S3 version', $outcome['detail'] );
		$this->assertArrayHasKey( HM_MEDIA_PII_CLEANER_STATUS_META, $this->meta[ self::ID ] );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META, $this->meta[ self::ID ] );
		$this->assertFileDoesNotExist( $this->uploads( 'photo.jpg' ) );
	}

	public function test_a_missing_copy_of_the_main_file_is_a_problem() : void {
		$this->quarantined_attachment();
		unlink( $this->quarantine( 'photo.jpg' ) );

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'source_missing', $outcome['result'] );
		$this->assertFileDoesNotExist( $this->uploads( 'photo-150x150.jpg' ) );
		$this->assert_records_kept();
	}

	public function test_a_missing_copy_of_another_file_is_skipped_and_reported() : void {
		$this->quarantined_attachment();
		unlink( $this->quarantine( 'photo-150x150-1.jpg' ) );

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'restored', $outcome['result'] );
		$this->assertStringContainsString( 'No quarantine copy for: photo-150x150.jpg.', $outcome['detail'] );
		$this->assertSame( 1, $outcome['missing'] );
		$this->assertFileExists( $this->uploads( 'photo.jpg' ) );
		$this->assertFileDoesNotExist( $this->uploads( 'photo-150x150.jpg' ) );
	}

	public function test_a_dry_run_reports_files_without_a_copy() : void {
		$this->quarantined_attachment();
		unlink( $this->quarantine( 'photo-150x150-1.jpg' ) );

		$outcome = Files\restore_attachment( self::ID );

		$this->assertSame( 'would_restore', $outcome['result'] );
		$this->assertStringContainsString( 'No quarantine copy for: photo-150x150.jpg.', $outcome['detail'] );
	}

	/**
	 * @return array<string, array{0: string, 1: string}> Attachment file name, and the name core gives its copy.
	 */
	public static function core_named_copies() : array {
		return [
			'upper case extension' => [ 'IMG_1.JPG', 'IMG_1.jpg' ],
			'size'                 => [ 'photo-150x150.jpg', 'photo-150x150-1.jpg' ],
			'scaled'               => [ 'photo-scaled.jpg', 'photo-scaled-1.jpg' ],
			'rotated'              => [ 'photo-rotated.png', 'photo-rotated-1.png' ],
			'space'                => [ 'my photo.pdf', 'my-photo.pdf' ],
		];
	}

	#[DataProvider( 'core_named_copies' )]
	public function test_a_copy_named_the_way_core_names_it_is_found( string $file, string $copy ) : void {
		$path = $this->core_quarantine( $file, 'x' );

		$this->assertSame( $this->scratch . '/q/' . self::ID . '/' . $copy, $path );
		$directory = dirname( $path );

		$this->assertSame( [ [ $path ], false ], Files\quarantine_copies( $directory, '/uploads/' . $file, Files\quarantine_listing( $directory ) ) );
	}

	public function test_a_copy_numbered_ten_or_more_is_found() : void {
		$last = '';

		foreach ( range( 1, 12 ) as $ignored ) {
			$last = $this->core_quarantine( 'photo.jpg', 'same' );
		}

		$directory = dirname( $last );
		$this->assertSame( 'photo-11.jpg', basename( $last ) );

		[ $found ] = Files\quarantine_copies( $directory, '/uploads/photo.jpg', Files\quarantine_listing( $directory ) );

		$this->assertCount( 12, $found );
		$this->assertContains( $last, $found );
	}

	public function test_an_upper_case_file_is_restored_from_its_lower_case_copy() : void {
		$this->quarantined_attachment();
		$this->attached[ self::ID ] = $this->uploads( 'IMG_1.JPG' );
		unset( $this->attachment_metadata[ self::ID ]['sizes'] );
		unlink( $this->quarantine( 'photo.jpg' ) );
		$this->core_quarantine( 'IMG_1.JPG', self::MAIN );

		$this->assertSame( 'restored', Files\restore_attachment( self::ID, true )['result'] );
		$this->assertSame( self::MAIN, file_get_contents( $this->uploads( 'IMG_1.JPG' ) ) );
	}

	public function test_links_and_directories_are_not_copies() : void {
		$this->put( $this->scratch . '/q/9/other.jpg', 'x' );
		symlink( $this->scratch . '/q/9/other.jpg', $this->scratch . '/q/9/photo.jpg' );
		mkdir( $this->scratch . '/q/9/photo-1.jpg' );

		[ $found ] = Files\quarantine_copies( $this->scratch . '/q/9', '/uploads/photo.jpg', Files\quarantine_listing( $this->scratch . '/q/9' ) );

		$this->assertSame( [], $found );
		rmdir( $this->scratch . '/q/9/photo-1.jpg' );
		unlink( $this->scratch . '/q/9/photo.jpg' );
	}

	public function test_an_unrelated_name_with_a_number_is_not_a_copy() : void {
		$this->put( $this->scratch . '/q/9/photo-150x150.jpg', 'x' );
		$this->put( $this->scratch . '/q/9/photographer-1.jpg', 'x' );

		[ $found ] = Files\quarantine_copies( $this->scratch . '/q/9', '/uploads/photo.jpg', Files\quarantine_listing( $this->scratch . '/q/9' ) );

		$this->assertSame( [], $found );
	}

	public function test_a_copy_that_keeps_its_plain_name_is_found() : void {
		$this->quarantined_attachment();
		rename( $this->quarantine( 'photo-150x150-1.jpg' ), $this->quarantine( 'photo-150x150.jpg' ) );

		$this->assertSame( 'restored', Files\restore_attachment( self::ID, true )['result'] );
		$this->assertSame( self::THUMB, file_get_contents( $this->uploads( 'photo-150x150.jpg' ) ) );
	}

	public function test_the_main_file_of_a_scaled_image_is_found_under_its_numbered_name() : void {
		$this->quarantined_attachment();
		$this->attached[ self::ID ]                           = $this->uploads( 'photo-scaled.jpg' );
		$this->attachment_metadata[ self::ID ]['sizes']       = [];
		rename( $this->quarantine( 'photo.jpg' ), $this->quarantine( 'photo-scaled-1.jpg' ) );

		$this->assertSame( 'restored', Files\restore_attachment( self::ID, true )['result'] );
		$this->assertSame( self::MAIN, file_get_contents( $this->uploads( 'photo-scaled.jpg' ) ) );
	}

	public function test_a_copy_is_found_under_the_sanitized_name() : void {
		$this->put( $this->scratch . '/q/9/my-photo.jpg', 'x' );

		[ $found, $unknown ] = Files\quarantine_copies( $this->scratch . '/q/9', '/uploads/my photo.jpg', Files\quarantine_listing( $this->scratch . '/q/9' ) );

		$this->assertSame( [ $this->scratch . '/q/9/my-photo.jpg' ], $found );
		$this->assertFalse( $unknown );
	}

	public function test_two_copies_with_different_content_are_not_guessed_between() : void {
		$this->quarantined_attachment();
		$this->put( $this->quarantine( 'photo-1.jpg' ), 'main bytes?' );

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'ambiguous_copy', $outcome['result'] );
		$this->assertFileDoesNotExist( $this->uploads( 'photo.jpg' ) );
		$this->assert_records_kept();
	}

	public function test_two_copies_with_the_same_content_are_one_copy() : void {
		$this->quarantined_attachment();
		$this->put( $this->quarantine( 'photo-1.jpg' ), self::MAIN );

		$this->assertSame( 'restored', Files\restore_attachment( self::ID, true )['result'] );
	}

	public function test_a_quarantine_directory_this_user_can_not_read_is_unreadable_not_missing() : void {
		$this->quarantined_attachment();
		$this->lock( $this->scratch . '/q/' . self::ID );

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'unreadable', $outcome['result'] );
		$this->assertStringContainsString( 'run the command as the web server user', $outcome['detail'] );
		$this->assertFileDoesNotExist( $this->uploads( 'photo.jpg' ) );
		$this->assert_records_kept();
	}

	public function test_a_quarantine_directory_in_a_parent_this_user_can_not_enter_is_unreadable() : void {
		$this->quarantined_attachment();
		$this->lock( $this->scratch . '/q' );

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'unreadable', $outcome['result'] );
		$this->assertStringContainsString( 'Could not read the quarantine directory as this user', $outcome['detail'] );
		$this->assert_records_kept();
	}

	public function test_a_quarantine_directory_that_is_a_file_is_unreadable() : void {
		$this->quarantined_attachment();
		$this->remove_tree( $this->scratch . '/q/' . self::ID );
		$this->put( $this->scratch . '/q/' . self::ID, 'not a directory' );

		$this->assertSame( 'unreadable', Files\restore_attachment( self::ID )['result'] );
	}

	public function test_a_quarantine_directory_that_is_not_there_is_still_missing() : void {
		$this->quarantined_attachment();
		$this->remove_tree( $this->scratch . '/q/' . self::ID );

		$this->assertSame( 'source_missing', Files\restore_attachment( self::ID )['result'] );
	}

	public function test_an_empty_copy_of_a_file_that_had_content_stops_the_whole_attachment() : void {
		$this->quarantined_attachment();
		$this->put( $this->quarantine( 'photo-150x150-1.jpg' ), '' );

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'empty_copy', $outcome['result'] );
		$this->assertFileDoesNotExist( $this->uploads( 'photo.jpg' ) );
		$this->assertFileDoesNotExist( $this->uploads( 'photo-150x150.jpg' ) );
		$this->assert_records_kept();
	}

	public function test_an_empty_copy_is_fine_when_no_size_is_recorded() : void {
		$this->quarantined_attachment();
		$this->put( $this->quarantine( 'photo-150x150-1.jpg' ), '' );
		unset( $this->attachment_metadata[ self::ID ]['sizes']['thumbnail']['filesize'] );

		$this->assertSame( 'restored', Files\restore_attachment( self::ID, true )['result'] );
	}

	public function test_a_file_already_back_with_the_same_hash_is_left_alone() : void {
		$this->quarantined_attachment();
		$this->put( $this->uploads( 'photo.jpg' ), self::MAIN );
		touch( $this->uploads( 'photo.jpg' ), 1000000000 );
		clearstatcache();
		$mtime = filemtime( $this->uploads( 'photo.jpg' ) );
		Actions\expectDone( 'hm_media_pii_cleaner_restored' )->once()->with( self::ID, [ $this->uploads( 'photo.jpg' ), $this->uploads( 'photo-150x150.jpg' ) ] );

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'restored', $outcome['result'] );
		$this->assertSame( 1, $outcome['files'] );
		clearstatcache();
		$this->assertSame( $mtime, filemtime( $this->uploads( 'photo.jpg' ) ) );
		$this->assertSame( self::THUMB, file_get_contents( $this->uploads( 'photo-150x150.jpg' ) ) );
	}

	public function test_an_empty_original_is_overwritten() : void {
		$this->quarantined_attachment();
		$this->put( $this->uploads( 'photo.jpg' ), '' );

		$this->assertSame( 'restored', Files\restore_attachment( self::ID, true )['result'] );
		$this->assertSame( self::MAIN, file_get_contents( $this->uploads( 'photo.jpg' ) ) );
	}

	public function test_an_original_with_other_content_stops_the_whole_attachment() : void {
		$this->quarantined_attachment();
		$this->put( $this->uploads( 'photo.jpg' ), 'main bytes?' );

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'original_differs', $outcome['result'] );
		$this->assertSame( 'main bytes?', file_get_contents( $this->uploads( 'photo.jpg' ) ) );
		$this->assertFileDoesNotExist( $this->uploads( 'photo-150x150.jpg' ) );
		$this->assert_records_kept();
	}

	public function test_an_original_of_another_size_stops_the_whole_attachment() : void {
		$this->quarantined_attachment();
		$this->put( $this->uploads( 'photo-150x150.jpg' ), 'a longer thumbnail' );

		$this->assertSame( 'original_differs', Files\restore_attachment( self::ID, true )['result'] );
		$this->assertFileDoesNotExist( $this->uploads( 'photo.jpg' ) );
	}

	public function test_a_copy_that_does_not_verify_is_reported_and_the_records_stay() : void {
		$directory = $this->scratch . '/hmpc-corrupt';
		mkdir( $directory );
		$this->quarantined_attachment( self::ID, $directory );
		Filters\expectApplied( 'hm_media_pii_cleaner_storage_handlers' )->zeroOrMoreTimes()->andReturn( [ new CorruptingHandler() ] );
		Actions\expectDone( 'hm_media_pii_cleaner_restored' )->never();

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'copy_failed', $outcome['result'] );
		$this->assertFileDoesNotExist( $directory . '/photo.jpg' );
		$this->assert_records_kept();
	}

	public function test_records_stay_when_the_backup_can_not_be_saved() : void {
		$this->quarantined_attachment();
		$this->meta_saves_fail = true;
		Actions\expectDone( 'hm_media_pii_cleaner_restored' )->never();

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'backup_failed', $outcome['result'] );
		$this->assert_records_kept();
	}

	public function test_quarantine_enabled_skips_the_attachment_even_in_a_dry_run() : void {
		$this->quarantined_attachment();
		$this->quarantine_enabled( true );

		foreach ( [ false, true ] as $apply ) {
			$outcome = Files\restore_attachment( self::ID, $apply );

			$this->assertSame( 'quarantine_enabled', $outcome['result'] );
			$this->assertStringContainsString( 'HM_MEDIA_PII_CLEANER_QUARANTINE', $outcome['detail'] );
		}

		$this->assertFileDoesNotExist( $this->uploads( 'photo.jpg' ) );
		$this->assert_records_kept();
	}

	public function test_force_restores_even_when_quarantine_is_enabled() : void {
		$this->quarantined_attachment();
		$this->quarantine_enabled( true );

		$this->assertSame( 'restored', Files\restore_attachment( self::ID, true, '', true )['result'] );
	}

	public function test_an_attachment_without_a_quarantine_record_is_not_touched() : void {
		$this->quarantined_attachment();
		unset( $this->meta[ self::ID ][ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );

		$this->assertSame( 'not_quarantined', Files\restore_attachment( self::ID, true )['result'] );
	}

	/**
	 * Set up an attachment whose files are in a bucket and whose quarantine is on the local disk, and queue the answers for one file.
	 */
	private function bucket_attachment() : void {
		$this->quarantined_attachment();
		$this->attached[ self::ID ] = 's3://bucket/uploads/photo.jpg';
		unset( $this->attachment_metadata[ self::ID ]['sizes'] );
		$this->queue_s3( $this->not_found(), new Result( [] ), $this->s3_head( strlen( self::MAIN ) ), $this->s3_streamed( self::MAIN ) );
	}

	public function test_bucket_files_get_the_default_acl() : void {
		$this->bucket_attachment();

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'restored', $outcome['result'] );
		$this->assertSame( 'public-read', $outcome['acl'] );
		$this->assertSame( 'public-read', $this->s3_calls( 'PutObject' )[0]['ACL'] );
	}

	public function test_the_acl_option_is_used_for_a_bucket() : void {
		$this->bucket_attachment();

		$outcome = Files\restore_attachment( self::ID, true, 'authenticated-read' );

		$this->assertSame( 'authenticated-read', $outcome['acl'] );
		$this->assertSame( 'authenticated-read', $this->s3_calls( 'PutObject' )[0]['ACL'] );
	}

	public function test_a_private_attachment_gets_private_whatever_the_option_or_filter_says() : void {
		$this->bucket_attachment();
		\S3_Uploads\Plugin::$private_attachments = [ self::ID ];
		Filters\expectApplied( 'hm_media_pii_cleaner_restore_acl' )->once()->andReturn( 'public-read' );

		$outcome = Files\restore_attachment( self::ID, true, 'public-read' );

		$this->assertSame( 'private', $outcome['acl'] );
		$this->assertSame( 'private', $this->s3_calls( 'PutObject' )[0]['ACL'] );
	}

	public function test_the_acl_filter_can_change_the_acl_of_a_public_attachment() : void {
		$this->bucket_attachment();
		Filters\expectApplied( 'hm_media_pii_cleaner_restore_acl' )->once()->with( 'public-read', self::ID )->andReturn( 'bucket-owner-full-control' );

		$outcome = Files\restore_attachment( self::ID, true );

		$this->assertSame( 'bucket-owner-full-control', $outcome['acl'] );
		$this->assertSame( 'bucket-owner-full-control', $this->s3_calls( 'PutObject' )[0]['ACL'] );
	}

	public function test_a_dry_run_shows_the_acl_and_sends_nothing() : void {
		$this->quarantined_attachment();
		$this->attached[ self::ID ] = 's3://bucket/uploads/photo.jpg';
		unset( $this->attachment_metadata[ self::ID ]['sizes'] );
		$this->queue_s3( $this->not_found() );

		$outcome = Files\restore_attachment( self::ID, false, 'authenticated-read' );

		$this->assertSame( 'would_restore', $outcome['result'] );
		$this->assertSame( 'authenticated-read', $outcome['acl'] );
		$this->assertSame( [], $this->s3_calls( 'PutObject' ) );
	}

	public function test_local_files_have_no_acl() : void {
		$this->quarantined_attachment();

		$this->assertSame( '', Files\restore_attachment( self::ID, false, 'private' )['acl'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_uploads_object_acl_constant_is_the_default() : void {
		define( 'S3_UPLOADS_OBJECT_ACL', 'authenticated-read' );

		$this->assertSame( 'authenticated-read', Files\restore_acl( self::ID ) );
		$this->assertSame( 'private', Files\restore_acl( self::ID, 'private' ) );
	}
}
