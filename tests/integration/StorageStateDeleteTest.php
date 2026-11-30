<?php

namespace HM\MediaPiiCleaner\Tests\Integration;

use HM\MediaPiiCleaner\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * `Storage\state()` and `Storage\delete()` against a real bucket.
 */
class StorageStateDeleteTest extends IntegrationTestCase {

	public static function keys() : array {
		return [
			'plain'                  => [ 'uploads/2026/01/report.pdf' ],
			'slashes and spaces'     => [ 'uploads/2026/01/annual report/final copy (1).pdf' ],
			'plus signs and accents' => [ 'uploads/2026/01/résumé + notes.pdf' ],
		];
	}

	#[DataProvider( 'keys' )]
	public function test_state_tells_a_present_object_from_a_missing_one( string $key ) : void {
		$this->seed( $key, 'bytes' );

		$this->assertSame( 'present', Storage\state( $this->url( $key ) ) );
		$this->assertSame( 'missing', Storage\state( $this->url( $key . '.absent.pdf' ) ) );
		$this->assertSame( [ 'HeadObject', 'HeadObject' ], $this->command_names() );
	}

	public function test_a_missing_object_is_a_404_not_an_unknown_state() : void {
		$this->assertSame( 404, $this->head_status( 'uploads/absent.pdf' ) );
		$this->assertSame( 'missing', Storage\state( $this->url( 'uploads/absent.pdf' ) ) );
	}

	public function test_a_path_with_no_key_is_missing_without_a_request() : void {
		$this->assertSame( 'missing', Storage\state( 's3://' . $this->bucket ), 'A path with no key is missing.' );
		$this->assertSame( [], $this->command_names(), 'No request is sent for a path with no key.' );
	}

	#[DataProvider( 'keys' )]
	public function test_delete_removes_the_object_and_is_true( string $key ) : void {
		$this->seed( $key, 'bytes' );
		$path = $this->url( $key );
		$this->assertTrue( file_exists( $path ), 'The wrapper caches that the object exists.' );
		$this->history->clear();

		$this->assertTrue( Storage\delete( $path ) );

		$this->assertSame( 404, $this->head_status( $key ) );
		$this->assertNull( $this->body( $key ) );
		$this->assertSame( [ 'DeleteObject', 'HeadObject' ], array_slice( $this->command_names(), 0, 2 ) );
		$this->assertFalse( file_exists( $path ), 'The wrapper no longer reports the object.' );
	}

	public function test_deleting_a_missing_object_counts_as_deleted() : void {
		$this->assertTrue( Storage\delete( $this->url( 'uploads/2026/01/absent.pdf' ) ) );
		$this->assertSame( 'missing', Storage\state( $this->url( 'uploads/2026/01/absent.pdf' ) ) );
	}
}
