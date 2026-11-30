<?php

namespace HM\MediaPiiCleaner\Tests\Integration;

use HM\MediaPiiCleaner\Limits;
use HM\MediaPiiCleaner\Storage;

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * A key without a file extension, which S3 Uploads' stream wrapper stats as an
 * empty directory without asking the bucket.
 */
class ExtensionlessKeyTest extends IntegrationTestCase {

	private const KEY = 'uploads/2026/01/photo';

	public function test_the_wrapper_reports_no_size_but_the_object_is_read_in_full() : void {
		$body = random_bytes( 3000 );
		$this->seed( self::KEY, $body );
		$path = $this->url( self::KEY );

		$this->assertSame( 0, filesize( $path ), 'The wrapper stats the key as an empty directory.' );
		$this->assertSame( strlen( $body ), Storage\size( $path ) );
		$this->assertSame( strlen( $body ), Limits\assert_file_processable( $path, 'application/pdf' ) );
		$this->history->clear();
		Storage\flush_cache();

		$this->assertSame( $body, Limits\read_file( $path, 'application/pdf' ) );
		$this->assertSame( 1, count( array_keys( $this->command_names(), 'HeadObject', true ) ), 'The size comes from one HeadObject.' );
		$this->assertSame( 1, count( array_keys( $this->command_names(), 'GetObject', true ) ), 'The body is read once.' );
	}

	public function test_the_size_of_a_missing_object_is_unknown() : void {
		$this->assertNull( Storage\size( $this->url( self::KEY ) ) );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Unable to determine the attachment file size.' );
		Limits\assert_file_processable( $this->url( self::KEY ), 'application/pdf' );
	}
}
