<?php

namespace HM\MediaPiiCleaner\Tests\Integration;

use HM\MediaPiiCleaner\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * `Storage\copy_private()` from a real bucket into the same bucket and into a
 * local directory.
 */
class StorageCopyTest extends IntegrationTestCase {

	private string $directory = '';

	protected function setUp() : void {
		parent::setUp();
		$this->directory = sys_get_temp_dir() . '/hmpc-integration-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->directory, 0777, true );
	}

	protected function tearDown() : void {
		foreach ( $this->local_files() as $file ) {
			unlink( $this->directory . '/' . $file );
		}

		if ( is_dir( $this->directory ) ) {
			rmdir( $this->directory );
		}

		parent::tearDown();
	}

	/**
	 * Names of the files in the local directory, hidden ones included.
	 *
	 * @return string[]
	 */
	private function local_files() : array {
		return is_dir( $this->directory ) ? array_values( array_diff( scandir( $this->directory ), [ '.', '..' ] ) ) : [];
	}

	public static function keys() : array {
		return [
			'plain'              => [ 'uploads/2026/01/report.pdf', 'quarantine/7/report.pdf' ],
			'slashes and spaces' => [ 'uploads/2026/01/annual report/final copy (1).pdf', 'quarantine/7/annual report/final copy (1).pdf' ],
		];
	}

	#[DataProvider( 'keys' )]
	public function test_a_copy_within_the_store_is_one_server_side_request_and_private( string $source, string $destination ) : void {
		$body = random_bytes( 3000 );
		$this->seed(
			$source,
			$body,
			[
				'ACL'         => 'public-read',
				'ContentType' => 'application/pdf',
				'Metadata'    => [ 'origin' => 'upload' ],
			]
		);
		$this->assertContains( $this->group_read_grant( 'AllUsers' ), $this->grants( $source ) );

		$this->assertTrue( Storage\copy_private( $this->url( $source ), $this->url( $destination ) ) );

		$names = $this->command_names();
		$this->assertSame( 1, count( array_keys( $names, 'CopyObject', true ) ), 'The object is copied with one CopyObject.' );
		$this->assertSame( [], array_intersect( $names, [ 'GetObject', 'PutObject' ] ), 'The body is never downloaded or uploaded.' );
		$this->assertSame( 'private', $this->calls( 'CopyObject' )[0][0]['ACL'] );
		$this->assert_no_acl_and_grants_together();

		$copy = $this->s3->headObject(
			[
				'Bucket' => $this->bucket,
				'Key'    => $destination,
			]
		);
		$this->assertSame( strlen( $body ), (int) $copy['ContentLength'] );
		$this->assertSame( 'application/pdf', $copy['ContentType'] );
		$this->assertSame( [ 'origin' => 'upload' ], $copy['Metadata'] );
		$this->assertSame( hash( 'sha256', $body ), hash( 'sha256', $this->body( $destination ) ) );

		$grants = $this->grants( $destination );
		$this->assertSame( [], array_filter( $grants, static fn( string $grant ) : bool => str_starts_with( $grant, 'Group|' ) ), 'The copy has no group grants.' );
		$this->assertCount( 1, $grants, 'Only the owner can read the copy.' );
		$this->assertStringEndsWith( '|FULL_CONTROL', $grants[0] );

		$this->assertContains( $this->group_read_grant( 'AllUsers' ), $this->grants( $source ), 'The source stays as it was.' );
	}

	public function test_a_copy_of_a_missing_object_fails_and_creates_nothing() : void {
		$this->assertFalse( Storage\copy_private( $this->url( 'uploads/absent.pdf' ), $this->url( 'quarantine/absent.pdf' ) ) );
		$this->assertNull( $this->body( 'quarantine/absent.pdf' ) );
	}

	public function test_a_copy_to_a_local_directory_is_streamed_and_leaves_no_temporary_file() : void {
		$body = random_bytes( 2_500_000 );
		$key  = 'uploads/2026/01/annual report/big file.pdf';
		$this->seed( $key, $body, [ 'ACL' => 'public-read' ] );

		$this->assertTrue( Storage\copy_private( $this->url( $key ), $this->directory . '/copy.pdf' ) );

		$this->assertSame( [ 'GetObject' ], $this->command_names(), 'The object is read once and never written.' );
		$this->assertSame( strlen( $body ), filesize( $this->directory . '/copy.pdf' ) );
		$this->assertSame( hash( 'sha256', $body ), hash_file( 'sha256', $this->directory . '/copy.pdf' ) );
		$this->assertSame( [ 'copy.pdf' ], $this->local_files(), 'No temporary file is left behind.' );
	}

	public function test_a_failed_copy_to_a_local_directory_leaves_nothing_behind() : void {
		$this->assertFalse( Storage\copy_private( $this->url( 'uploads/absent.pdf' ), $this->directory . '/absent.pdf' ) );
		$this->assertSame( [], $this->local_files() );
	}
}
