<?php

namespace HM\MediaPiiCleaner\Tests\Integration;

use Brain\Monkey\Filters;
use HM\MediaPiiCleaner\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/IntegrationTestCase.php';

/**
 * `Storage\write()` on objects in a real bucket: one PUT, the object's headers
 * and ACL kept, and a fresh size through S3 Uploads' stream wrapper.
 */
class StorageWriteTest extends IntegrationTestCase {

	private const KEY = 'uploads/2026/01/report.pdf';

	public function test_write_replaces_an_object_with_one_put_and_keeps_its_headers() : void {
		$old = str_repeat( 'old bytes ', 10 );
		$new = random_bytes( 4096 );
		$this->seed(
			self::KEY,
			$old,
			[
				'ACL'                => 'public-read',
				'ContentType'        => 'application/pdf',
				'CacheControl'       => 'max-age=3600',
				'ContentDisposition' => 'inline; filename="report.pdf"',
				'Metadata'           => [ 'origin' => 'upload' ],
			]
		);
		$path = $this->url( self::KEY );

		$this->assertSame( strlen( $old ), filesize( $path ), 'The wrapper caches the size of the old object.' );
		$this->history->clear();

		$this->assertTrue( Storage\write( $path, $new ) );

		$puts = $this->calls( 'PutObject' );
		$this->assertCount( 1, $puts, 'The object is replaced with exactly one PUT.' );
		$this->assertSame( $new, (string) $puts[0][0]['Body'], 'No PUT carries an empty body.' );
		$this->assertGreaterThan( 0, (int) $puts[0][1]->getHeaderLine( 'Content-Length' ) );
		$this->assertSame( [], array_diff( $this->command_names(), [ 'HeadObject', 'GetObjectAcl', 'PutObject', 'GetObject' ] ), 'Only the commands that read the object, put it and check it are sent.' );
		$this->assert_no_acl_and_grants_together();

		$object = $this->s3->headObject(
			[
				'Bucket' => $this->bucket,
				'Key'    => self::KEY,
			]
		);
		$this->assertSame( 'application/pdf', $object['ContentType'] );
		$this->assertSame( 'max-age=3600', $object['CacheControl'] );
		$this->assertSame( 'inline; filename="report.pdf"', $object['ContentDisposition'] );
		$this->assertSame( [ 'origin' => 'upload' ], $object['Metadata'] );
		$this->assertSame( strlen( $new ), (int) $object['ContentLength'] );

		$body = $this->body( self::KEY );
		$this->assertSame( strlen( $new ), strlen( $body ) );
		$this->assertSame( hash( 'sha256', $new ), hash( 'sha256', $body ) );
		$this->assertSame( [ $path ], Storage\take_replaced_paths() );
	}

	public function test_the_size_is_fresh_straight_after_a_write() : void {
		$this->seed( self::KEY, 'short', [ 'ContentType' => 'application/pdf' ] );
		$path = $this->url( self::KEY );

		$this->assertSame( 5, filesize( $path ) );
		$this->assertTrue( Storage\write( $path, str_repeat( 'x', 1234 ) ) );

		$this->assertSame( 1234, filesize( $path ) );
		Storage\take_replaced_paths();
	}

	public function test_the_wrapper_keeps_a_stale_size_after_a_put_that_bypasses_the_storage_layer() : void {
		$this->seed( self::KEY, 'short' );
		$path = $this->url( self::KEY );
		$this->assertSame( 5, filesize( $path ) );

		$this->seed( self::KEY, str_repeat( 'x', 1234 ) );

		$this->assertSame( 5, filesize( $path ), 'Without Storage\\write() clearing it, the cached size is stale.' );
	}

	public static function acls() : array {
		$owner_only = [ 'private', [ 'ACL' => 'private' ], null ];

		return [
			'public-read'        => [ 'public-read', [ 'ACL' => 'public-read' ], 'AllUsers' ],
			'private'            => $owner_only,
			'authenticated-read' => [ 'authenticated-read', [ 'ACL' => 'authenticated-read' ], 'AuthenticatedUsers' ],
		];
	}

	/**
	 * @param array<string, string> $acl_params Canned ACL the object starts with.
	 * @param string|null           $group      Group that can read the object, if any.
	 */
	#[DataProvider( 'acls' )]
	public function test_a_canned_acl_survives_a_write( string $label, array $acl_params, ?string $group ) : void {
		$this->seed( self::KEY, 'old bytes', $acl_params + [ 'ContentType' => 'application/pdf' ] );
		$before = $this->grants( self::KEY );

		$this->assertTrue( Storage\write( $this->url( self::KEY ), 'new bytes' ) );

		$after = $this->grants( self::KEY );
		$this->assertSame( $before, $after, "A {$label} object keeps the same grants." );

		if ( null === $group ) {
			$this->assertSame( [], array_filter( $after, static fn( string $grant ) : bool => str_starts_with( $grant, 'Group|' ) ), 'A private object stays private.' );
		} else {
			$this->assertContains( $this->group_read_grant( $group ), $after );
		}

		$this->assert_no_acl_and_grants_together();
		Storage\take_replaced_paths();
	}

	public function test_a_grant_to_another_account_survives_a_write() : void {
		$account = hash( 'sha256', 'another account' );
		$this->seed( self::KEY, 'old bytes', [ 'GrantRead' => 'id="' . $account . '"' ] );
		$before = $this->grants( self::KEY );
		$this->assertContains( 'CanonicalUser|' . $account . '|READ', $before );

		$this->assertTrue( Storage\write( $this->url( self::KEY ), 'new bytes' ) );

		$after = $this->grants( self::KEY );
		$this->assertContains( 'CanonicalUser|' . $account . '|READ', $after );
		$this->assertSame( $before, $after );
		$this->assertSame( [], array_filter( $after, static fn( string $grant ) : bool => str_starts_with( $grant, 'Group|' ) ), 'No group gains access.' );
		$this->assert_no_acl_and_grants_together();
		Storage\take_replaced_paths();
	}

	public function test_a_put_params_filter_that_sets_an_acl_replaces_the_grants() : void {
		$this->seed( self::KEY, 'old bytes', [ 'ACL' => 'public-read' ] );
		Filters\expectApplied( 's3_uploads_putObject_params' )->andReturnUsing(
			static fn( array $params ) : array => array_merge( $params, [ 'ACL' => 'authenticated-read' ] )
		);

		$this->assertTrue( Storage\write( $this->url( self::KEY ), 'new bytes' ) );

		$puts = $this->calls( 'PutObject' );
		$this->assertCount( 1, $puts );
		$this->assertSame( 'authenticated-read', $puts[0][0]['ACL'] );
		$this->assertSame( [], array_filter( array_keys( $puts[0][0] ), static fn( string $key ) : bool => str_starts_with( $key, 'Grant' ) ), 'No Grant parameter is sent.' );
		$this->assertSame( 'authenticated-read', $puts[0][1]->getHeaderLine( 'x-amz-acl' ) );
		$this->assert_no_acl_and_grants_together();
		$this->assertContains( $this->group_read_grant( 'AuthenticatedUsers' ), $this->grants( self::KEY ) );
		$this->assertSame( 'new bytes', $this->body( self::KEY ) );
		Storage\take_replaced_paths();
	}
}
