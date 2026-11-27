<?php

namespace HM\MediaPiiCleaner\Tests;

use Aws\LruArrayCache;
use Aws\Result;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\MemoryStreamWrapper;
use HM\MediaPiiCleaner\Tests\Stubs\S3Mock;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/Stubs/S3Mock.php';
require_once __DIR__ . '/Stubs/MemoryStreamWrapper.php';

/**
 * Writes to `s3://` paths through S3 Uploads: one PUT that keeps the object's
 * ACL, and the missing/error distinction for `s3://` files.
 */
class StorageClientBackedTest extends TestCase {

	use S3Mock;

	private const PATH = 's3://bucket/uploads/2026/01/file.pdf';

	private const WRITE_COMMANDS = [ 'HeadObject', 'GetObjectAcl', 'PutObject', 'HeadObject', 'GetObject' ];

	protected function setUp() : void {
		parent::setUp();
		$this->set_up_s3();
		Files\take_replaced_paths();
	}

	protected function tearDown() : void {
		Files\take_replaced_paths();
		try {
			$this->assert_s3_queue_used();
		} finally {
			$this->tear_down_s3();
			parent::tearDown();
		}
	}

	/**
	 * Params of the one PutObject command sent.
	 */
	private function the_put() : array {
		$puts = $this->s3_calls( 'PutObject' );
		$this->assertCount( 1, $puts );

		return $puts[0];
	}

	public function test_public_object_stays_public_in_one_put() : void {
		$this->queue_replacement(
			'sanitized bytes',
			[
				'ContentType'        => 'application/pdf',
				'CacheControl'       => 'max-age=3600',
				'ContentDisposition' => 'inline',
			]
		);

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( self::WRITE_COMMANDS, $this->s3_command_names() );
		$this->assertSame(
			[
				'Bucket'             => 'bucket',
				'Key'                => 'uploads/2026/01/file.pdf',
				'Body'               => 'sanitized bytes',
				'ContentType'        => 'application/pdf',
				'CacheControl'       => 'max-age=3600',
				'ContentDisposition' => 'inline',
				'GrantFullControl'   => 'id="owner"',
				'GrantRead'          => 'uri="http://acs.amazonaws.com/groups/global/AllUsers"',
			],
			$this->the_put()
		);
		$this->assertSame( [ self::PATH ], Files\take_replaced_paths() );
	}

	public function test_object_is_never_written_empty() : void {
		$this->queue_replacement( 'sanitized bytes' );

		Storage\write( self::PATH, 'sanitized bytes' );

		foreach ( $this->s3_calls( 'PutObject' ) as $put ) {
			$this->assertNotSame( '', $put['Body'] );
		}
	}

	public function test_authenticated_read_is_preserved() : void {
		$this->queue_replacement( 'sanitized bytes', [], 'authenticated-read' );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->the_put();
		$this->assertSame( 'uri="http://acs.amazonaws.com/groups/global/AuthenticatedUsers"', $put['GrantRead'] );
		$this->assertArrayNotHasKey( 'ACL', $put );
	}

	public function test_owner_only_object_stays_owner_only() : void {
		$this->queue_replacement( 'sanitized bytes', [], 'private' );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->the_put();
		$this->assertSame( 'id="owner"', $put['GrantFullControl'] );
		$this->assertArrayNotHasKey( 'GrantRead', $put );
		$this->assertArrayNotHasKey( 'ACL', $put );
	}

	public function test_a_cross_account_grant_is_preserved() : void {
		$grants = [
			[
				'Grantee'    => [ 'Type' => 'CanonicalUser', 'ID' => 'owner' ],
				'Permission' => 'FULL_CONTROL',
			],
			[
				'Grantee'    => [ 'Type' => 'CanonicalUser', 'ID' => 'partner-account', 'DisplayName' => 'partner' ],
				'Permission' => 'READ',
			],
			[
				'Grantee'    => [ 'Type' => 'CanonicalUser', 'ID' => 'second-partner' ],
				'Permission' => 'READ',
			],
			[
				'Grantee'    => [ 'Type' => 'CanonicalUser', 'ID' => 'partner-account' ],
				'Permission' => 'READ_ACP',
			],
			[
				'Grantee'    => [ 'Type' => 'AmazonCustomerByEmail', 'EmailAddress' => 'acl@example.com' ],
				'Permission' => 'WRITE_ACP',
			],
			[
				'Grantee'    => [ 'Type' => 'Group', 'URI' => 'http://acs.amazonaws.com/groups/s3/LogDelivery' ],
				'Permission' => 'WRITE',
			],
		];
		$this->queue_replacement( 'sanitized bytes', [], 'private', $grants );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->the_put();
		$this->assertSame( 'id="owner"', $put['GrantFullControl'] );
		$this->assertSame( 'id="partner-account", id="second-partner"', $put['GrantRead'] );
		$this->assertSame( 'id="partner-account"', $put['GrantReadACP'] );
		$this->assertSame( 'emailAddress="acl@example.com"', $put['GrantWriteACP'] );
		$this->assertArrayNotHasKey( 'ACL', $put );
		$this->assertSame(
			[ 'Bucket', 'Key', 'Body', 'GrantFullControl', 'GrantRead', 'GrantReadACP', 'GrantWriteACP' ],
			array_keys( $put ),
			'The WRITE grant is left out.'
		);
	}

	public function test_every_existing_header_is_carried_over() : void {
		$headers = [
			'ContentType'             => 'application/pdf',
			'CacheControl'            => 'max-age=60',
			'ContentDisposition'      => 'attachment',
			'ContentEncoding'         => 'identity',
			'ContentLanguage'         => 'en-GB',
			'Expires'                 => 'Wed, 21 Oct 2026 07:28:00 GMT',
			'Metadata'                => [ 'owner' => 'team' ],
			'StorageClass'            => 'STANDARD_IA',
			'ServerSideEncryption'    => 'aws:kms',
			'SSEKMSKeyId'             => 'key-id',
			'WebsiteRedirectLocation' => '/elsewhere',
		];
		$this->queue_replacement( 'sanitized bytes', $headers + [ 'VersionId' => 'v1' ], 'private' );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->the_put();
		$this->assertSame( $headers, array_intersect_key( $put, $headers ) );
		$this->assertArrayNotHasKey( 'VersionId', $put );
		$this->assertArrayNotHasKey( 'ContentLength', $put );
	}

	public function test_absent_headers_are_not_sent() : void {
		$this->queue_replacement( 'sanitized bytes', [ 'ContentType' => 'application/pdf', 'Metadata' => [], 'ContentEncoding' => '' ], 'private' );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame(
			[ 'Bucket', 'Key', 'Body', 'ContentType', 'GrantFullControl' ],
			array_keys( $this->the_put() )
		);
	}

	#[DataProvider( 'acl_unsupported_errors' )]
	public function test_bucket_without_acls_gets_no_acl_param( string $code, int $status ) : void {
		$this->queue_s3(
			$this->s3_head( 8 ),
			$this->s3_error( 'GetObjectAcl', $code, $status ),
			new Result( [] ),
			...$this->s3_read_back( 'sanitized bytes' )
		);

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( self::WRITE_COMMANDS, $this->s3_command_names() );
		$this->assertSame( [ 'Bucket', 'Key', 'Body' ], array_keys( $this->the_put() ) );
	}

	public static function acl_unsupported_errors() : array {
		return [
			'ACLs disabled'   => [ 'AccessControlListNotSupported', 400 ],
			'not implemented' => [ 'NotImplemented', 501 ],
			'status only'     => [ '', 501 ],
		];
	}

	public function test_bucket_with_acls_disabled_gets_the_put_retried_without_an_acl() : void {
		$this->queue_s3(
			$this->s3_head( 8 ),
			$this->s3_acl( 'private' ),
			$this->s3_error( 'PutObject', 'AccessControlListNotSupported', 400 ),
			new Result( [] ),
			...$this->s3_read_back( 'sanitized bytes' )
		);

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$puts = $this->s3_calls( 'PutObject' );
		$this->assertCount( 2, $puts );
		$this->assertSame( 'id="owner"', $puts[0]['GrantFullControl'] );
		$this->assertSame( [ 'Bucket', 'Key', 'Body' ], array_keys( $puts[1] ) );
		$this->assertSame( 'sanitized bytes', $puts[1]['Body'] );
		$this->assertSame( [ self::PATH ], Files\take_replaced_paths() );
	}

	public function test_other_put_errors_are_not_retried() : void {
		$this->queue_s3(
			$this->s3_head( 8 ),
			$this->s3_acl( 'private' ),
			$this->s3_error( 'PutObject', 'AccessDenied', 403 )
		);

		$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );
		$this->assertSame( [ 'HeadObject', 'GetObjectAcl', 'PutObject' ], $this->s3_command_names() );
	}

	public function test_private_quarantine_copy_is_retried_without_an_acl_when_acls_are_disabled() : void {
		$source = tempnam( sys_get_temp_dir(), 'hmpc-s3-src-' );
		file_put_contents( $source, 'unsafe bytes' );
		$destination = 's3://private-bucket/quarantine/12/file.pdf';
		$this->queue_s3(
			$this->s3_error( 'PutObject', 'AccessControlListNotSupported', 400 ),
			new Result( [] ),
			...$this->s3_read_back( 'unsafe bytes' )
		);

		try {
			$this->assertTrue( Storage\copy_private( $source, $destination ) );
		} finally {
			unlink( $source );
		}

		$puts = $this->s3_calls( 'PutObject' );
		$this->assertCount( 2, $puts );
		$this->assertSame( 'private', $puts[0]['ACL'] );
		$this->assertArrayNotHasKey( 'ACL', $puts[1] );
		$this->assertSame( 'unsafe bytes', $puts[1]['Body'] );
	}

	public function test_failed_acl_read_means_no_write() : void {
		$this->queue_s3(
			$this->s3_head( 8 ),
			$this->s3_error( 'GetObjectAcl', 'AccessDenied', 403 )
		);

		$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( [ 'HeadObject', 'GetObjectAcl' ], $this->s3_command_names() );
		$this->assertSame( [], Files\take_replaced_paths() );
	}

	public function test_failed_head_means_no_write() : void {
		$this->queue_s3( $this->s3_error( 'HeadObject', 'InternalError', 500 ) );

		$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( [ 'HeadObject' ], $this->s3_command_names() );
	}

	public function test_failed_put_is_not_recorded() : void {
		$this->queue_s3(
			$this->s3_head( 8 ),
			$this->s3_acl(),
			$this->s3_error( 'PutObject', 'SlowDown', 503 )
		);

		$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( [ 'HeadObject', 'GetObjectAcl', 'PutObject' ], $this->s3_command_names() );
		$this->assertSame( [], Files\take_replaced_paths() );
	}

	public function test_a_write_that_cannot_be_read_back_fails_but_is_recorded() : void {
		$this->queue_s3(
			$this->s3_head( 8 ),
			$this->s3_acl(),
			new Result( [] ),
			$this->s3_head( strlen( 'sanitized bytes' ) ),
			$this->s3_error( 'GetObject', 'InternalError', 500 )
		);

		$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( self::WRITE_COMMANDS, $this->s3_command_names() );
		$this->assertSame( [ self::PATH ], Files\take_replaced_paths() );
	}

	public function test_a_size_mismatch_fails_verification() : void {
		$this->queue_s3(
			$this->s3_error( 'HeadObject', 'NoSuchKey', 404 ),
			$this->s3_head( 6 ),
			$this->s3_head( 5 ),
			$this->s3_body( 'hellp' ),
			...$this->s3_read_back( 'hello' )
		);

		$this->assertFalse( Storage\s3_object_matches( self::PATH, 5, hash( 'sha256', 'hello' ) ), 'A missing object does not match.' );
		$this->assertFalse( Storage\s3_object_matches( self::PATH, 5, hash( 'sha256', 'hello' ) ), 'A longer object does not match.' );
		$this->assertFalse( Storage\s3_object_matches( self::PATH, 5, hash( 'sha256', 'hello' ) ), 'Other bytes of the same length do not match.' );
		$this->assertTrue( Storage\s3_object_matches( self::PATH, 5, hash( 'sha256', 'hello' ) ) );
		$this->assertSame( [ 'HeadObject', 'HeadObject', 'HeadObject', 'GetObject', 'HeadObject', 'GetObject' ], $this->s3_command_names() );
	}

	public function test_acl_params_filter_overrides_the_preserved_grants() : void {
		$this->queue_replacement( 'sanitized bytes' );
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->with(
			[
				'GrantFullControl' => 'id="owner"',
				'GrantRead'        => 'uri="http://acs.amazonaws.com/groups/global/AllUsers"',
			],
			self::PATH
		)->andReturn( [ 'ACL' => 'private' ] );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->the_put();
		$this->assertSame( 'private', $put['ACL'] );
		$this->assertArrayNotHasKey( 'GrantRead', $put );
	}

	public function test_acl_params_filter_returning_an_empty_array_sends_no_acl() : void {
		$this->queue_replacement( 'sanitized bytes' );
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->andReturn( [] );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( [ 'Bucket', 'Key', 'Body' ], array_keys( $this->the_put() ) );
	}

	public function test_acl_params_filter_cannot_change_other_parameters() : void {
		$this->queue_replacement( 'sanitized bytes', [], 'private' );
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->andReturn( [ 'Body' => 'other', 'Bucket' => 'elsewhere', 'GrantRead' => 'id="reader"' ] );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->the_put();
		$this->assertSame( 'sanitized bytes', $put['Body'] );
		$this->assertSame( 'bucket', $put['Bucket'] );
		$this->assertSame( 'id="reader"', $put['GrantRead'] );
	}

	public function test_s3_uploads_put_params_filter_is_applied() : void {
		$this->queue_replacement( 'sanitized bytes', [], 'private' );
		Filters\expectApplied( 's3_uploads_putObject_params' )->once()->andReturnUsing(
			static fn( array $params ) : array => $params + [ 'StorageClass' => 'STANDARD_IA' ]
		);

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( 'STANDARD_IA', $this->the_put()['StorageClass'] );
	}

	public function test_quarantine_copy_is_private_and_needs_no_lookup() : void {
		$source = tempnam( sys_get_temp_dir(), 'hmpc-s3-src-' );
		file_put_contents( $source, 'unsafe bytes' );
		$destination = 's3://private-bucket/quarantine/12/file.pdf';
		$this->queue_s3( new Result( [] ), ...$this->s3_read_back( 'unsafe bytes' ) );

		try {
			$this->assertTrue( Storage\copy_private( $source, $destination ) );
		} finally {
			unlink( $source );
		}

		$put = $this->the_put();
		$this->assertSame( 'private', $put['ACL'] );
		$this->assertSame( 'unsafe bytes', $put['Body'] );
		$this->assertSame( [ 'PutObject', 'HeadObject', 'GetObject' ], $this->s3_command_names(), 'The destination is not looked up before the PUT.' );
		$this->assertSame( [], Files\take_replaced_paths() );
	}

	public function test_a_private_copy_between_buckets_goes_through_the_client() : void {
		$destination = 's3://private-bucket/quarantine/13/doc.pdf';
		$this->queue_s3(
			$this->s3_head( 12 ),
			$this->s3_body( 'unsafe bytes' ),
			new Result( [] ),
			...$this->s3_read_back( 'unsafe bytes' )
		);

		$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $destination ) );

		$put = $this->the_put();
		$this->assertSame( 'private', $put['ACL'] );
		$this->assertSame( 'unsafe bytes', $put['Body'] );
		$this->assertSame( 'private-bucket', $put['Bucket'] );
		$this->assertSame( [], $this->s3_calls( 'DeleteObject' ), 'The source is kept.' );
	}

	public function test_a_private_copy_is_refused_when_the_source_is_unknown() : void {
		$this->queue_s3( $this->s3_error( 'HeadObject', 'InternalError', 500 ) );

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );
		$this->assertSame( [ 'HeadObject' ], $this->s3_command_names() );
	}

	public function test_a_source_read_that_comes_back_short_is_not_copied() : void {
		$this->queue_s3(
			$this->s3_head( 12 ),
			$this->s3_body( 'unsafe byte', 12 )
		);

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );
		$this->assertSame( [ 'HeadObject', 'GetObject' ], $this->s3_command_names() );
	}

	/**
	 * Run a callback with a local directory to copy into, and remove it afterwards.
	 */
	private function with_local_directory( callable $callback ) : void {
		$directory = sys_get_temp_dir() . '/hmpc-private-copy-' . bin2hex( random_bytes( 6 ) );
		mkdir( $directory );

		try {
			$callback( $directory );
		} finally {
			array_map( 'unlink', glob( $directory . '/{,.}*[!.]', GLOB_BRACE ) ?: [] );
			rmdir( $directory );
		}
	}

	public function test_a_private_copy_of_an_s3_object_to_a_local_file_is_read_through_the_client() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_body( 'unsafe bytes' ) );
		// A wrapper that would answer for the object, but must never be asked.
		stream_wrapper_register( 's3', MemoryStreamWrapper::class );
		MemoryStreamWrapper::$objects = [ 's3://bucket/uploads/doc.pdf' => 'bytes from the wrapper' ];

		try {
			$this->with_local_directory(
				function ( string $directory ) : void {
					$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

					$this->assertSame( 'unsafe bytes', file_get_contents( $directory . '/doc.pdf' ) );
					$this->assertSame( [ 'doc.pdf' ], array_values( array_diff( scandir( $directory ), [ '.', '..' ] ) ), 'No temporary file is left behind.' );
				}
			);
		} finally {
			stream_wrapper_unregister( 's3' );
			MemoryStreamWrapper::$objects = [];
		}

		$this->assertSame( [ 'HeadObject', 'GetObject' ], $this->s3_command_names() );
		$get = $this->s3_calls( 'GetObject' )[0];
		$this->assertSame( [ 'bucket', 'uploads/doc.pdf' ], [ $get['Bucket'], $get['Key'] ] );
		$this->assertSame( [], Files\take_replaced_paths(), 'A copy is not a replacement.' );
	}

	public function test_a_private_copy_of_an_s3_object_to_another_stream_wrapper_is_read_through_the_client() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_body( 'unsafe bytes' ) );
		MemoryStreamWrapper::register();

		$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 'hmpcmem://quarantine/doc.pdf' ) );

		$this->assertSame( [ 'hmpcmem://quarantine/doc.pdf' => 'unsafe bytes' ], MemoryStreamWrapper::$objects );
		$this->assertSame( [ 'HeadObject', 'GetObject' ], $this->s3_command_names() );
	}

	public function test_a_private_copy_is_not_written_when_the_source_read_comes_back_short() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_body( 'unsafe byte', 12 ) );

		$this->with_local_directory(
			function ( string $directory ) : void {
				$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

				$this->assertSame( [], array_values( array_diff( scandir( $directory ), [ '.', '..' ] ) ) );
			}
		);
	}

	public function test_a_private_copy_is_not_written_when_the_source_read_fails() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_error( 'GetObject', 'InternalError', 500 ) );

		$this->with_local_directory(
			function ( string $directory ) : void {
				$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

				$this->assertSame( [], array_values( array_diff( scandir( $directory ), [ '.', '..' ] ) ) );
			}
		);
	}

	public function test_a_private_copy_is_not_written_when_the_response_has_no_content_length() : void {
		$this->queue_s3( $this->s3_head( 12 ), new Result( [ 'Body' => \GuzzleHttp\Psr7\Utils::streamFor( 'unsafe bytes' ) ] ) );

		$this->with_local_directory(
			function ( string $directory ) : void {
				$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

				$this->assertSame( [], array_values( array_diff( scandir( $directory ), [ '.', '..' ] ) ) );
			}
		);
	}

	public function test_an_acl_added_by_the_put_params_filter_replaces_the_grants() : void {
		$this->queue_replacement( 'sanitized bytes' );
		Filters\expectApplied( 's3_uploads_putObject_params' )->once()->andReturnUsing(
			static fn( array $params ) : array => $params + [ 'ACL' => 'private' ]
		);

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->the_put();
		$this->assertSame( 'private', $put['ACL'] );
		$this->assertSame( [ 'Bucket', 'Key', 'Body', 'ACL' ], array_keys( $put ) );
	}

	public function test_an_acl_and_grants_from_the_acl_params_filter_are_not_sent_together() : void {
		$this->queue_replacement( 'sanitized bytes', [], 'private' );
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->andReturn( [ 'ACL' => 'private', 'GrantRead' => 'id="reader"' ] );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->the_put();
		$this->assertSame( 'private', $put['ACL'] );
		$this->assertArrayNotHasKey( 'GrantRead', $put );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_s3_uploads_local_mode_is_not_treated_as_s3() : void {
		define( 'S3_UPLOADS_USE_LOCAL', true );
		// S3 Uploads registers a local-filesystem wrapper for `s3://` in this mode.
		stream_wrapper_register( 's3', MemoryStreamWrapper::class );
		MemoryStreamWrapper::$objects = [ self::PATH => 'original' ];

		$this->assertFalse( Storage\is_client_backed( self::PATH ) );
		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );
		$this->assertSame( [ self::PATH => 'sanitized bytes' ], MemoryStreamWrapper::$objects );
		$this->assertSame( [], $this->s3_commands(), 'The S3 client is never used in local mode.' );
	}

	public function test_quarantine_acl_can_be_overridden_by_the_filter() : void {
		$source = tempnam( sys_get_temp_dir(), 'hmpc-s3-src-' );
		file_put_contents( $source, 'unsafe bytes' );
		$destination = 's3://private-bucket/quarantine/14/file.pdf';
		$this->queue_s3( new Result( [] ), ...$this->s3_read_back( 'unsafe bytes' ) );
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->with( [ 'ACL' => 'private' ], $destination )->andReturn( [ 'ACL' => 'bucket-owner-full-control' ] );

		try {
			$this->assertTrue( Storage\copy_private( $source, $destination ) );
		} finally {
			unlink( $source );
		}

		$this->assertSame( 'bucket-owner-full-control', $this->the_put()['ACL'] );
	}

	public function test_file_state_of_an_s3_object() : void {
		$this->queue_s3(
			$this->s3_head( 4 ),
			$this->s3_error( 'HeadObject', 'NoSuchKey', 404 ),
			$this->s3_error( 'HeadObject', 'AccessDenied', 403 ),
			$this->s3_error( 'HeadObject', 'InternalError', 500 ),
			$this->s3_error( 'HeadObject', '', 404 ),
			$this->s3_error( 'HeadObject', 'NotFound', 0 )
		);

		$this->assertSame( 'present', Storage\state( self::PATH ) );
		$this->assertSame( 'missing', Storage\state( 's3://bucket/uploads/absent.pdf' ) );
		$this->assertSame( 'unknown', Storage\state( self::PATH ), 'A 403 is not a missing file.' );
		$this->assertSame( 'unknown', Storage\state( self::PATH ), 'A 500 is not a missing file.' );
		$this->assertSame( 'missing', Storage\state( self::PATH ), 'A 404 with no error code is missing.' );
		$this->assertSame( 'missing', Storage\state( self::PATH ), 'A NotFound code with no response is missing.' );
		$this->assertSame( array_fill( 0, 6, 'HeadObject' ), $this->s3_command_names() );
	}

	/**
	 * Point the quarantine at a file the S3 client doesn't know about, and stub the post meta.
	 *
	 * @return array<string, string> The meta written, by reference.
	 */
	private function stub_quarantine_of_two_files( array &$meta ) : void {
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $attachment_id, string $key, string $value ) use ( &$meta ) : void {
				$meta[ $key ] = $value;
			}
		);
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'get_attached_file' )->justReturn( self::PATH );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn(
			[ 'sizes' => [ [ 'file' => 'file-150x150.png' ] ] ]
		);
	}

	public function test_quarantine_does_not_record_none_when_a_file_state_cannot_be_confirmed() : void {
		$meta = [];
		$this->stub_quarantine_of_two_files( $meta );
		$this->queue_s3(
			$this->s3_error( 'HeadObject', 'AccessDenied', 403 ),
			$this->s3_error( 'HeadObject', 'AccessDenied', 403 )
		);

		// A registered wrapper that stats every file as missing, as S3 Uploads' does for an error.
		stream_wrapper_register( 's3', MemoryStreamWrapper::class );

		try {
			$result = Files\quarantine_attachment( 30 );
		} finally {
			stream_wrapper_unregister( 's3' );
		}

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'Could not confirm the state of 2 file(s); quarantine will be retried.', $result['detail'] );
		$this->assertSame( [], $meta );
		$this->assertSame( [ 'HeadObject', 'HeadObject' ], $this->s3_command_names() );
	}

	public function test_quarantine_moves_nothing_when_only_some_file_states_are_unknown() : void {
		$meta = [];
		$this->stub_quarantine_of_two_files( $meta );
		$this->queue_s3(
			$this->s3_head( 12 ),
			$this->s3_error( 'HeadObject', 'InternalError', 500 )
		);

		stream_wrapper_register( 's3', MemoryStreamWrapper::class );

		try {
			$result = Files\quarantine_attachment( 31 );
		} finally {
			stream_wrapper_unregister( 's3' );
		}

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'Could not confirm the state of 1 file(s); quarantine will be retried.', $result['detail'] );
		$this->assertSame( [], $meta );
		$this->assertSame( [ 'HeadObject', 'HeadObject' ], $this->s3_command_names(), 'Nothing is copied or deleted.' );
	}

	/**
	 * Run a callback with a stat cache in the default stream context, as S3 Uploads keeps one.
	 */
	private function with_stat_cache( object $cache, callable $callback ) : void {
		$previous = stream_context_get_options( stream_context_get_default() )['s3']['cache'] ?? null;
		stream_context_set_option( stream_context_get_default(), 's3', 'cache', $cache );

		try {
			$callback();
		} finally {
			stream_context_set_option( stream_context_get_default(), 's3', 'cache', $previous );
		}
	}

	public function test_a_successful_put_clears_the_stream_wrapper_stat_cache_entry() : void {
		$cache = new LruArrayCache();
		$cache->set( self::PATH, [ 'size' => 8 ] );
		$cache->set( 's3://bucket/uploads/other.pdf', [ 'size' => 8 ] );
		$this->queue_replacement( 'sanitized bytes' );

		$this->with_stat_cache(
			$cache,
			function () : void {
				$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );
			}
		);

		$this->assertNull( $cache->get( self::PATH ) );
		$this->assertNotNull( $cache->get( 's3://bucket/uploads/other.pdf' ), 'Other paths stay cached.' );
	}

	public function test_a_failed_put_leaves_the_stat_cache_alone() : void {
		$cache = new LruArrayCache();
		$cache->set( self::PATH, [ 'size' => 8 ] );
		$this->queue_s3(
			$this->s3_head( 8 ),
			$this->s3_acl(),
			$this->s3_error( 'PutObject', 'SlowDown', 503 )
		);

		$this->with_stat_cache(
			$cache,
			function () : void {
				$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );
			}
		);

		$this->assertNotNull( $cache->get( self::PATH ) );
	}

	public function test_private_copy_and_delete_clear_the_stat_cache_entries() : void {
		$destination = 's3://private-bucket/quarantine/15/doc.pdf';
		$source      = 's3://bucket/uploads/doc.pdf';
		$cache       = new LruArrayCache();
		$cache->set( $destination, [ 'size' => 1 ] );
		$cache->set( $source, [ 'size' => 12 ] );
		$this->queue_s3(
			$this->s3_head( 12 ),
			$this->s3_body( 'unsafe bytes' ),
			new Result( [] ),
			...$this->s3_read_back( 'unsafe bytes' ),
			...[ new Result( [] ), $this->s3_error( 'HeadObject', 'NotFound', 404 ) ]
		);

		$this->with_stat_cache(
			$cache,
			function () use ( $source, $destination ) : void {
				$this->assertTrue( Storage\copy_private( $source, $destination ) );
				$this->assertTrue( Storage\delete( $source ) );
			}
		);

		$this->assertNull( $cache->get( $destination ) );
		$this->assertNull( $cache->get( $source ) );
	}

	public function test_a_foreign_stat_cache_option_is_ignored() : void {
		$this->queue_replacement( 'sanitized bytes' );

		$this->with_stat_cache(
			new \stdClass(),
			function () : void {
				$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );
			}
		);
	}

	public function test_file_state_of_a_local_file() : void {
		$path = tempnam( sys_get_temp_dir(), 'hmpc-state-' );

		try {
			$this->assertSame( 'present', Storage\state( $path ) );
			$this->assertSame( 'missing', Storage\state( $path . '-absent' ) );

			if ( ! function_exists( 'posix_geteuid' ) || 0 !== posix_geteuid() ) {
				chmod( $path, 0000 );
				$this->assertSame( 'present', Storage\state( $path ), 'A file that exists but can not be read is present.' );
			}
		} finally {
			@chmod( $path, 0600 );
			@unlink( $path );
		}
	}
}
