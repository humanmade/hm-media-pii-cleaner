<?php

namespace HM\MediaPiiCleaner\Tests\Integration;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * Quarantine of an attachment whose files are in a real bucket, with the
 * quarantine directory a prefix in the same bucket. Each test runs in its own
 * process because the quarantine directory is a constant.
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
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', $this->url( 'quarantine' ) );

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
		$this->assertSame( [], array_intersect( $names, [ 'GetObject', 'PutObject' ] ), 'Objects are copied on the server, not through PHP.' );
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

	public function test_a_second_run_finds_the_attachment_already_quarantined() : void {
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
}
