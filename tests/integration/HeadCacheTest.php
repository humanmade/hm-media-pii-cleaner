<?php

namespace HM\MediaPiiCleaner\Tests\Integration;

use HM\MediaPiiCleaner\Storage;

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * The HeadObject answers the S3 handler keeps while an attachment is processed.
 */
class HeadCacheTest extends IntegrationTestCase {

	private const KEY = 'uploads/2026/01/file.pdf';

	private function head_count() : int {
		return count( array_keys( $this->command_names(), 'HeadObject', true ) );
	}

	public function test_a_state_and_two_sizes_cost_one_request() : void {
		$this->seed( self::KEY, 'abc' );
		$path = $this->url( self::KEY );
		$this->history->clear();

		$this->assertSame( 'present', Storage\state( $path ) );
		$this->assertSame( 3, Storage\size( $path ) );
		$this->assertSame( 3, Storage\size( $path ) );
		$this->assertSame( 1, $this->head_count() );
	}

	public function test_a_write_through_the_handler_is_seen_at_once() : void {
		$this->seed( self::KEY, 'abc', [ 'ACL' => 'public-read' ] );
		$path = $this->url( self::KEY );
		$this->assertSame( 3, Storage\size( $path ) );

		$this->assertTrue( Storage\write( $path, 'abcdef' ) );

		$this->assertSame( 6, Storage\size( $path ) );
		$this->assertSame( 'abcdef', $this->body( self::KEY ) );
		Storage\take_replaced_paths();
	}

	public function test_a_delete_is_seen_at_once() : void {
		$this->seed( self::KEY, 'abc' );
		$path = $this->url( self::KEY );
		$this->assertSame( 'present', Storage\state( $path ) );

		$this->assertTrue( Storage\delete( $path ) );

		$this->assertSame( 'missing', Storage\state( $path ) );
		$this->assertNull( Storage\size( $path ) );
	}

	public function test_a_change_made_elsewhere_is_seen_after_the_cache_is_flushed() : void {
		$this->seed( self::KEY, 'abc' );
		$path = $this->url( self::KEY );
		$this->assertSame( 3, Storage\size( $path ) );

		$this->seed( self::KEY, 'abcdefgh' );
		$this->assertSame( 3, Storage\size( $path ), 'The answer is kept until the cache is flushed.' );

		Storage\flush_cache();

		$this->assertSame( 8, Storage\size( $path ) );
	}

	public function test_a_private_copy_is_seen_at_once() : void {
		$this->seed( self::KEY, 'abc' );
		$source      = $this->url( self::KEY );
		$destination = $this->url( 'quarantine/1/file.pdf' );
		$this->assertSame( 'missing', Storage\state( $destination ) );

		$this->assertTrue( Storage\copy_private( $source, $destination ) );

		$this->assertSame( 3, Storage\size( $destination ) );
	}
}
