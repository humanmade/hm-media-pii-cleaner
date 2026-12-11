<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Cli;
use HM\MediaPiiCleaner\Tests\Stubs\FakeWpdb;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/RestoreTestCase.php';

/**
 * `wp hm-media-pii-cleaner restore` and `delete-quarantine-copies`: which attachments they find, and what they report.
 */
class RestoreCommandTest extends RestoreTestCase {

	private $previous_wpdb;

	private FakeWpdb $wpdb;

	/**
	 * Lines passed to WP_CLI::log() and warning(), in order.
	 *
	 * @var string[]
	 */
	private array $lines = [];

	protected function setUp() : void {
		parent::setUp();
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->wpdb          = new FakeWpdb();
		$GLOBALS['wpdb']     = $this->wpdb;
		$this->lines         = [];

		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'clean_attachment_cache' )->justReturn( null );
		Functions\when( 'get_post' )->alias(
			fn( $id ) => isset( $this->wpdb->rows[ $id ] ) ? new \WP_Post( $this->wpdb->rows[ $id ] + [ 'post_type' => 'attachment' ] ) : null
		);

		$cli = \Mockery::mock( 'alias:WP_CLI' );
		$cli->shouldReceive( 'log' )->andReturnUsing( fn( string $line ) => $this->lines[] = $line );
		$cli->shouldReceive( 'warning' )->andReturnUsing( fn( string $line ) => $this->lines[] = 'warning: ' . $line );
		$cli->shouldReceive( 'success' )->andReturnUsing( fn( string $line ) => $this->lines[] = 'success: ' . $line );
		$cli->shouldReceive( 'error' )->andReturnUsing(
			static function ( string $message ) : void {
				throw new \RuntimeException( $message );
			}
		);
	}

	protected function tearDown() : void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		parent::tearDown();
	}

	private function row( int $id, string $status, array $meta ) : void {
		$this->wpdb->rows[ $id ] = [
			'ID'             => $id,
			'post_status'    => $status,
			'post_mime_type' => 'application/pdf',
			'meta'           => $meta,
		];
		$this->meta[ $id ]       = $meta;
	}

	public function test_an_all_run_finds_every_status_including_one_excluded_from_search() : void {
		foreach ( [ 1 => 'publish', 2 => 'archived', 3 => 'trash', 4 => 'inherit' ] as $id => $status ) {
			$this->row( $id, $status, [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'none' ] );
		}
		$this->row( 5, 'publish', [] );

		( new Cli\Command() )->restore( [], [ 'all' => true ] );

		$sql = $this->wpdb->sql[0];
		$this->assertStringNotContainsString( 'post_status', $sql );
		$this->assertStringContainsString( "meta_key = '_hm_media_pii_cleaner_quarantine'", $sql );
		foreach ( [ 1, 2, 3, 4 ] as $id ) {
			$this->assertContains( sprintf( '#%d: nothing_to_copy — No public files existed. The records would be backed up and cleared.', $id ), $this->lines );
		}
		$this->assertNotContains( '#5: nothing_to_copy — No public files existed. The records would be backed up and cleared.', $this->lines );
		$this->assertContains( 'Dry run, nothing changed. Use --apply to make the changes: 4 nothing_to_copy.', $this->lines );
		$this->assertArrayHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta[2] );
	}

	public function test_an_all_run_restores_an_attachment_whose_status_is_not_registered() : void {
		$this->row( 1, 'publish', [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'none' ] );
		$this->row( 2, 'unregistered-status', [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'none' ] );

		( new Cli\Command() )->restore( [], [ 'all' => true ] );

		$this->assertContains( '#2: nothing_to_copy — No public files existed. The records would be backed up and cleared.', $this->lines );
		$this->assertContains( 'Dry run, nothing changed. Use --apply to make the changes: 2 nothing_to_copy.', $this->lines );
	}

	public function test_post_status_limits_an_all_run_to_a_status_that_is_not_registered() : void {
		$this->row( 1, 'publish', [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'none' ] );
		$this->row( 2, 'unregistered-status', [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'none' ] );
		$this->row( 3, 'trash', [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'none' ] );

		( new Cli\Command() )->restore( [], [ 'all' => true, 'post_status' => 'Unregistered-Status' ] );

		$this->assertStringContainsString( "post_status IN ( 'unregistered-status' )", $this->wpdb->sql[0] );
		$this->assertContains( 'Dry run, nothing changed. Use --apply to make the changes: 1 nothing_to_copy.', $this->lines );
		$this->assertContains( '#2: nothing_to_copy — No public files existed. The records would be backed up and cleared.', $this->lines );
	}

	public function test_post_status_any_walks_every_status() : void {
		$this->row( 1, 'publish', [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'none' ] );
		$this->row( 2, 'unregistered-status', [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'none' ] );

		( new Cli\Command() )->restore( [], [ 'all' => true, 'post_status' => 'any' ] );

		$this->assertStringNotContainsString( 'post_status', $this->wpdb->sql[0] );
		$this->assertContains( 'Dry run, nothing changed. Use --apply to make the changes: 2 nothing_to_copy.', $this->lines );
	}

	public function test_a_post_status_without_names_is_refused() : void {
		$this->expectExceptionMessage( '--post_status must list one or more post statuses' );

		( new Cli\Command() )->restore( [], [ 'all' => true, 'post_status' => ',' ] );
	}

	public function test_explicit_ids_ignore_post_status_and_reach_an_attachment_whose_status_is_not_registered() : void {
		$this->row( 2, 'unregistered-status', [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'none' ] );

		( new Cli\Command() )->restore( [ '2' ], [ 'post_status' => 'publish' ] );

		$this->assertSame( [], $this->wpdb->sql );
		$this->assertContains( '#2: nothing_to_copy — No public files existed. The records would be backed up and cleared.', $this->lines );
	}

	public function test_batches_advance_by_id() : void {
		foreach ( range( 1, 101 ) as $id ) {
			$this->row( $id, 'publish', [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'none' ] );
		}

		( new Cli\Command() )->restore( [], [ 'all' => true ] );

		$this->assertCount( 2, $this->wpdb->sql );
		$this->assertStringContainsString( 'p.ID > 100', $this->wpdb->sql[1] );
		$this->assertContains( 'Dry run, nothing changed. Use --apply to make the changes: 101 nothing_to_copy.', $this->lines );
	}

	public function test_apply_restores_and_writes_a_report_row_for_the_attachment() : void {
		$this->quarantined_attachment();
		$this->wpdb->rows[ self::ID ] = [ 'ID' => self::ID, 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'meta' => [] ];
		$report                       = tempnam( sys_get_temp_dir(), 'hmpc-report-' );

		try {
			( new Cli\Command() )->restore( [ (string) self::ID ], [ 'apply' => true, 'report' => $report ] );

			$rows = array_map( static fn( string $line ) : array => str_getcsv( $line, ',', '"', '' ), file( $report, FILE_IGNORE_NEW_LINES ) );
		} finally {
			unlink( $report );
		}

		$this->assertSame( [ 'attachment_id', 'result', 'status', 'detail', 'acl', 'files', 'sha256', 'missing' ], $rows[0] );
		$this->assertSame( [ '55', 'restored', 'flagged' ], array_slice( $rows[1], 0, 3 ) );
		$this->assertSame( [ '', '2', hash( 'sha256', self::MAIN ), '0' ], array_slice( $rows[1], 4 ) );
		$this->assertContains( 'Applied: 1 restored.', $this->lines );
		$this->assertFileExists( $this->uploads( 'photo.jpg' ) );
	}

	public function test_a_problem_is_a_warning_and_an_invalid_id_is_a_row() : void {
		$this->quarantined_attachment();
		$this->meta[ self::ID ][ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] = 'deleted';
		$this->wpdb->rows[ self::ID ]                                   = [ 'ID' => self::ID, 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'meta' => [] ];

		( new Cli\Command() )->restore( [ (string) self::ID, '999' ], [] );

		$this->assertContains( 'warning: #55: no_copy — There is no quarantine copy of the files; they need a backup or an S3 version.', $this->lines );
		$this->assertContains( 'warning: #999: Not a valid attachment ID.', $this->lines );
		$this->assertContains( 'Dry run, nothing changed. Use --apply to make the changes: 1 no_copy.', $this->lines );
	}

	public function test_ids_or_all_are_needed() : void {
		$this->expectExceptionMessage( 'Specify one or more attachment IDs, or pass --all.' );

		( new Cli\Command() )->restore( [], [] );
	}

	public function test_an_acl_that_is_not_a_canned_acl_is_refused() : void {
		$this->expectExceptionMessage( '--acl must be one of: private, public-read' );

		( new Cli\Command() )->restore( [ '55' ], [ 'acl' => 'everyone' ] );
	}

	public function test_delete_quarantine_copies_walks_attachments_with_a_restore_backup() : void {
		$this->row( 1, 'archived', [ HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META => '{"quarantine":"none","status":"flagged"}' ] );
		$this->row( 2, 'publish', [ HM_MEDIA_PII_CLEANER_QUARANTINE_META => 'none' ] );

		( new Cli\Command() )->delete_quarantine_copies( [], [ 'all' => true ] );

		$this->assertStringContainsString( "meta_key = '_hm_media_pii_cleaner_restore_backup'", $this->wpdb->sql[0] );
		$this->assertContains( '#1: nothing_to_delete — The backup names no quarantine directory.', $this->lines );
		$this->assertContains( 'Dry run, nothing changed. Use --apply to make the changes: 1 nothing_to_delete.', $this->lines );
	}

	public function test_delete_quarantine_copies_walks_an_unregistered_status_and_post_status_narrows_it() : void {
		$backup = '{"quarantine":"none","status":"flagged"}';
		$this->row( 1, 'publish', [ HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META => $backup ] );
		$this->row( 2, 'unregistered-status', [ HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META => $backup ] );

		( new Cli\Command() )->delete_quarantine_copies( [], [ 'all' => true ] );

		$this->assertStringNotContainsString( 'post_status', $this->wpdb->sql[0] );
		$this->assertContains( 'Dry run, nothing changed. Use --apply to make the changes: 2 nothing_to_delete.', $this->lines );

		$this->lines = [];

		( new Cli\Command() )->delete_quarantine_copies( [], [ 'all' => true, 'post_status' => 'unregistered-status' ] );

		$this->assertStringContainsString( "post_status IN ( 'unregistered-status' )", $this->wpdb->sql[1] );
		$this->assertContains( 'Dry run, nothing changed. Use --apply to make the changes: 1 nothing_to_delete.', $this->lines );
	}

	public function test_delete_quarantine_copies_with_an_id_ignores_post_status() : void {
		$this->row( 2, 'unregistered-status', [ HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META => '{"quarantine":"none","status":"flagged"}' ] );

		( new Cli\Command() )->delete_quarantine_copies( [ '2' ], [ 'post_status' => 'publish' ] );

		$this->assertSame( [], $this->wpdb->sql );
		$this->assertContains( '#2: nothing_to_delete — The backup names no quarantine directory.', $this->lines );
	}

	/**
	 * @return array<string, array{0: mixed}> What WP-CLI passes for `--no-flag` and `--flag=false`.
	 */
	public static function switched_off() : array {
		return [
			'--no-flag'    => [ false ],
			'--flag=false' => [ 'false' ],
			'--flag=0'     => [ '0' ],
		];
	}

	#[DataProvider( 'switched_off' )]
	public function test_restore_stays_a_dry_run_when_apply_is_switched_off( mixed $value ) : void {
		$this->quarantined_attachment();
		$this->wpdb->rows[ self::ID ] = [ 'ID' => self::ID, 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'meta' => [] ];

		( new Cli\Command() )->restore( [ (string) self::ID ], [ 'apply' => $value ] );

		$this->assertFileDoesNotExist( $this->uploads( 'photo.jpg' ) );
		$this->assertArrayHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta[ self::ID ] );
		$this->assertContains( 'Dry run, nothing changed. Use --apply to make the changes: 1 would_restore.', $this->lines );
	}

	#[DataProvider( 'switched_off' )]
	public function test_restore_still_guards_against_requarantine_when_force_is_switched_off( mixed $value ) : void {
		$this->quarantined_attachment();
		$this->quarantine_enabled( true );
		$this->wpdb->rows[ self::ID ] = [ 'ID' => self::ID, 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'meta' => [] ];

		( new Cli\Command() )->restore( [ (string) self::ID ], [ 'apply' => true, 'force' => $value ] );

		$this->assertFileDoesNotExist( $this->uploads( 'photo.jpg' ) );
		$this->assertContains( 'Applied: 1 quarantine_enabled.', $this->lines );
	}

	public function test_force_restores_when_quarantine_is_enabled() : void {
		$this->quarantined_attachment();
		$this->quarantine_enabled( true );
		$this->wpdb->rows[ self::ID ] = [ 'ID' => self::ID, 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'meta' => [] ];

		( new Cli\Command() )->restore( [ (string) self::ID ], [ 'apply' => true, 'force' => true ] );

		$this->assertFileExists( $this->uploads( 'photo.jpg' ) );
	}

	#[DataProvider( 'switched_off' )]
	public function test_all_switched_off_is_not_all( mixed $value ) : void {
		$this->expectExceptionMessage( 'Specify one or more attachment IDs, or pass --all.' );

		( new Cli\Command() )->restore( [], [ 'all' => $value ] );
	}

	#[DataProvider( 'switched_off' )]
	public function test_delete_quarantine_copies_stays_a_dry_run_when_apply_is_switched_off( mixed $value ) : void {
		$this->quarantined_attachment();
		$this->put( $this->uploads( 'photo.jpg' ), self::MAIN );
		$this->put( $this->uploads( 'photo-150x150.jpg' ), self::THUMB );
		$this->meta[ self::ID ] = [ HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META => json_encode( [ 'quarantine' => $this->scratch . '/q/' . self::ID ] ) ];
		$this->wpdb->rows[ self::ID ] = [ 'ID' => self::ID, 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'meta' => [] ];

		( new Cli\Command() )->delete_quarantine_copies( [ (string) self::ID ], [ 'apply' => $value ] );

		$this->assertFileExists( $this->quarantine( 'photo.jpg' ) );
		$this->assertContains( 'Dry run, nothing changed. Use --apply to make the changes: 1 would_delete.', $this->lines );
	}
}
