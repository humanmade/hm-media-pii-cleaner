<?php

namespace HM\MediaPiiCleaner\Tests\Integration;

use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Storage;

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * `Storage\restore_copy()` and `Storage\sha256()` against a real bucket: the body is hashed as it
 * arrives, and each way of copying leaves an object or file with the source's content.
 */
class StorageRestoreCopyTest extends IntegrationTestCase {

	private string $directory = '';

	protected function setUp() : void {
		parent::setUp();
		Functions\when( 'wp_check_filetype' )->justReturn( [ 'type' => 'application/pdf' ] );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $dir ) : bool => is_dir( $dir ) || mkdir( $dir, 0777, true ) );
		$this->directory = sys_get_temp_dir() . '/hmpc-restore-it-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->directory, 0777, true );
	}

	protected function tearDown() : void {
		foreach ( glob( $this->directory . '/{,.}*', GLOB_BRACE ) ?: [] as $file ) {
			is_file( $file ) && unlink( $file );
		}

		is_dir( $this->directory ) && rmdir( $this->directory );
		parent::tearDown();
	}

	private function content() : string {
		return str_repeat( 'quarantined bytes ', 200000 );
	}

	public function test_an_object_is_hashed_as_it_arrives() : void {
		$this->seed( 'quarantine/7/file.pdf', $this->content() );

		$this->assertSame( hash( 'sha256', $this->content() ), Storage\sha256( $this->url( 'quarantine/7/file.pdf' ) ) );
	}

	public function test_a_missing_object_has_no_hash() : void {
		$this->assertNull( Storage\sha256( $this->url( 'quarantine/7/none.pdf' ) ) );
	}

	public function test_an_object_is_copied_in_the_bucket_with_the_acl() : void {
		$this->seed( 'quarantine/7/file.pdf', $this->content(), [ 'ContentType' => 'application/pdf', 'ACL' => 'private' ] );

		$this->assertTrue( Storage\restore_copy( $this->url( 'quarantine/7/file.pdf' ), $this->url( 'uploads/file.pdf' ), [ 'ACL' => 'public-read' ] ) );

		$this->assertSame( $this->content(), $this->body( 'uploads/file.pdf' ) );
		$this->assertContains( $this->group_read_grant( 'AllUsers' ), $this->grants( 'uploads/file.pdf' ) );
		$this->assertContains( 'CopyObject', $this->command_names() );
		$this->assert_no_acl_and_grants_together();
	}

	public function test_a_file_is_put_with_its_size_and_md5() : void {
		$source = $this->directory . '/source.pdf';
		file_put_contents( $source, $this->content() );

		$this->assertTrue( Storage\restore_copy( $source, $this->url( 'uploads/file.pdf' ), [ 'ACL' => 'public-read' ] ) );

		$this->assertSame( $this->content(), $this->body( 'uploads/file.pdf' ) );
		$this->assertContains( $this->group_read_grant( 'AllUsers' ), $this->grants( 'uploads/file.pdf' ) );
		[ $params, $request ] = $this->calls( 'PutObject' )[0];
		$this->assertSame( base64_encode( md5( $this->content(), true ) ), $request->getHeaderLine( 'Content-MD5' ) );
		$this->assertSame( (string) strlen( $this->content() ), $request->getHeaderLine( 'Content-Length' ) );
		$this->assertSame( 'application/pdf', $params['ContentType'] );
	}

	public function test_an_object_is_downloaded_to_a_local_file() : void {
		$this->seed( 'quarantine/7/file.pdf', $this->content() );
		$destination = $this->directory . '/restored.pdf';

		$this->assertTrue( Storage\restore_copy( $this->url( 'quarantine/7/file.pdf' ), $destination ) );

		$this->assertSame( $this->content(), file_get_contents( $destination ) );
		$this->assertSame( [ 'restored.pdf' ], array_values( array_diff( scandir( $this->directory ), [ '.', '..' ] ) ) );
	}
}
