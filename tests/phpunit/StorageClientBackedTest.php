<?php

namespace HM\MediaPiiCleaner\Tests;

use Aws\LruArrayCache;
use Aws\Result;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Storage\Handler;
use HM\MediaPiiCleaner\Tests\Stubs\DirectoryStreamWrapper;
use HM\MediaPiiCleaner\Tests\Stubs\MemoryStreamWrapper;
use HM\MediaPiiCleaner\Tests\Stubs\RecordingStream;
use HM\MediaPiiCleaner\Tests\Stubs\S3Mock;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/Stubs/DirectoryStreamWrapper.php';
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
				'ContentLength'      => 15,
				'ContentMD5'         => base64_encode( md5( 'sanitized bytes', true ) ),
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

	public function test_a_put_carries_the_length_and_md5_of_its_body() : void {
		$body = str_repeat( 'sanitized bytes ', 1000 );
		$this->queue_replacement( $body );

		$this->assertTrue( Storage\write( self::PATH, $body ) );

		$put = $this->the_put();
		$this->assertSame( strlen( $body ), $put['ContentLength'] );
		$this->assertSame( base64_encode( md5( $body, true ) ), $put['ContentMD5'] );
	}

	public function test_an_empty_body_still_carries_its_md5() : void {
		$this->queue_replacement( '' );

		$this->assertTrue( Storage\write( self::PATH, '' ) );

		$put = $this->the_put();
		$this->assertSame( 0, $put['ContentLength'] );
		$this->assertSame( base64_encode( md5( '', true ) ), $put['ContentMD5'] );
	}

	public function test_a_put_params_filter_that_removes_the_checksum_is_obeyed() : void {
		$this->queue_replacement( 'sanitized bytes', [], 'private' );
		Filters\expectApplied( 's3_uploads_putObject_params' )->once()->andReturnUsing(
			static fn( array $params ) : array => array_diff_key( $params, array_flip( [ 'ContentMD5' ] ) )
		);

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->the_put();
		$this->assertArrayNotHasKey( 'ContentMD5', $put );
		$this->assertSame( 15, $put['ContentLength'] );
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
			[ 'Bucket', 'Key', 'Body', 'ContentLength', 'ContentMD5', 'GrantFullControl', 'GrantRead', 'GrantReadACP', 'GrantWriteACP' ],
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
		$this->assertSame( 15, $put['ContentLength'], 'The length is the new body\'s, not the existing object\'s.' );
	}

	public function test_absent_headers_are_not_sent() : void {
		$this->queue_replacement( 'sanitized bytes', [ 'ContentType' => 'application/pdf', 'Metadata' => [], 'ContentEncoding' => '' ], 'private' );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame(
			[ 'Bucket', 'Key', 'Body', 'ContentLength', 'ContentMD5', 'ContentType', 'GrantFullControl' ],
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
		$this->assertSame( [ 'Bucket', 'Key', 'Body', 'ContentLength', 'ContentMD5' ], array_keys( $this->the_put() ) );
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
		$this->assertSame( [ 'Bucket', 'Key', 'Body', 'ContentLength', 'ContentMD5' ], array_keys( $puts[1] ) );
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
		$bodies = [];
		$this->queue_s3(
			$this->s3_put_recording( $bodies, $this->s3_error( 'PutObject', 'AccessControlListNotSupported', 400 ) ),
			$this->s3_put_recording( $bodies ),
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
		$this->assertSame( [ 'unsafe bytes', 'unsafe bytes' ], $bodies, 'The stream is rewound for the retry.' );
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

	public function test_a_write_after_a_state_check_reuses_the_head_but_verifies_with_a_new_one() : void {
		$bytes = 'sanitized bytes';
		$this->queue_s3(
			$this->s3_head( 99 ),
			$this->s3_acl(),
			new Result( [] ),
			...$this->s3_read_back( $bytes )
		);

		$this->assertSame( 'present', Storage\state( self::PATH ) );
		$this->assertTrue( Storage\write( self::PATH, $bytes ) );

		$this->assertSame( self::WRITE_COMMANDS, $this->s3_command_names(), 'One HeadObject before the write, from the state check, and one to verify it.' );
		$this->assertSame( strlen( $bytes ), Storage\size( self::PATH ), 'The size after the write is the verified one.' );
		$this->assertSame( self::WRITE_COMMANDS, $this->s3_command_names(), 'Reading the new size sends no request.' );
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

		$this->assertSame( [ 'Bucket', 'Key', 'Body', 'ContentLength', 'ContentMD5' ], array_keys( $this->the_put() ) );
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
		$bodies = [];
		$this->queue_s3( $this->s3_put_recording( $bodies ), ...$this->s3_read_back( 'unsafe bytes' ) );

		try {
			$this->assertTrue( Storage\copy_private( $source, $destination ) );
		} finally {
			unlink( $source );
		}

		$put = $this->the_put();
		$this->assertSame( 'private', $put['ACL'] );
		$this->assertSame( 12, $put['ContentLength'] );
		$this->assertSame( base64_encode( md5( 'unsafe bytes', true ) ), $put['ContentMD5'] );
		$this->assertSame( [ 'unsafe bytes' ], $bodies );
		$this->assertSame( [ 'PutObject', 'HeadObject', 'GetObject' ], $this->s3_command_names(), 'The destination is not looked up before the PUT, and is read back and hashed after it.' );
		$this->assertSame( [], Files\take_replaced_paths() );
	}

	/**
	 * Run a callback with a made-up `hmpcx://` storage backed by a local directory, with its own handler.
	 */
	private function with_custom_storage( callable $callback ) : void {
		$directory = sys_get_temp_dir() . '/hmpc-custom-' . bin2hex( random_bytes( 6 ) );
		mkdir( $directory );
		DirectoryStreamWrapper::register( 'hmpcx', $directory );
		$custom = new class() extends Handler {
			public function supports( string $path ) : bool {
				return str_starts_with( $path, 'hmpcx://' );
			}
		};
		Filters\expectApplied( 'hm_media_pii_cleaner_storage_handlers' )->andReturnUsing(
			static fn( array $defaults ) : array => array_merge( [ $custom ], $defaults )
		);

		try {
			$callback( $directory );
		} finally {
			DirectoryStreamWrapper::unregister( 'hmpcx' );
			array_map( 'unlink', glob( $directory . '/*' ) ?: [] );
			rmdir( $directory );
		}
	}

	public function test_a_private_copy_from_a_custom_handlers_storage_into_s3_is_one_private_put_without_the_wrapper() : void {
		$bodies = [];
		$this->queue_s3( $this->s3_put_recording( $bodies ), ...$this->s3_read_back( 'unsafe bytes' ) );
		// A wrapper that would take the write, but must never be asked.
		stream_wrapper_register( 's3', MemoryStreamWrapper::class );
		MemoryStreamWrapper::$objects = [];

		try {
			$this->with_custom_storage(
				function ( string $directory ) : void {
					file_put_contents( $directory . '/doc.pdf', 'unsafe bytes' );

					$this->assertTrue( Storage\copy_private( 'hmpcx://doc.pdf', 's3://private-bucket/quarantine/12/doc.pdf' ) );
				}
			);

			$this->assertSame( [], MemoryStreamWrapper::$objects, 'The wrapper is never opened, so it never PUTs an empty object.' );
		} finally {
			stream_wrapper_unregister( 's3' );
			MemoryStreamWrapper::$objects = [];
		}

		$put = $this->the_put();
		$this->assertSame( [ 'PutObject', 'HeadObject', 'GetObject' ], $this->s3_command_names(), 'The PUT is read back and hashed.' );
		$this->assertSame( 'private', $put['ACL'] );
		$this->assertSame( 12, $put['ContentLength'] );
		$this->assertSame( base64_encode( md5( 'unsafe bytes', true ) ), $put['ContentMD5'] );
		$this->assertSame( [ 'unsafe bytes' ], $bodies, 'The one PUT carries the whole body.' );
	}

	public function test_a_private_copy_from_a_custom_handlers_storage_that_cannot_be_read_sends_nothing() : void {
		$this->with_custom_storage(
			function () : void {
				$this->assertFalse( Storage\copy_private( 'hmpcx://absent.pdf', 's3://private-bucket/quarantine/12/absent.pdf' ) );
			}
		);

		$this->assertSame( [], $this->s3_command_names() );
	}

	public function test_a_private_copy_into_s3_that_is_stored_with_another_size_is_deleted() : void {
		$this->queue_s3(
			new Result( [] ),
			$this->s3_head( 11 ),
			new Result( [] ),
			$this->s3_error( 'HeadObject', 'NotFound', 404 )
		);

		$this->with_custom_storage(
			function ( string $directory ) : void {
				file_put_contents( $directory . '/doc.pdf', 'unsafe bytes' );

				$this->assertFalse( Storage\copy_private( 'hmpcx://doc.pdf', 's3://private-bucket/quarantine/12/doc.pdf' ) );
			}
		);

		$this->assertSame( [ 'PutObject', 'HeadObject', 'DeleteObject', 'HeadObject' ], $this->s3_command_names(), 'The object is removed and the removal confirmed.' );
	}

	public function test_a_private_copy_into_s3_that_is_stored_with_other_bytes_of_the_same_size_is_deleted() : void {
		$this->queue_s3(
			new Result( [] ),
			$this->s3_head( 12 ),
			$this->s3_body( 'other bytes!' ),
			new Result( [] ),
			$this->s3_error( 'HeadObject', 'NotFound', 404 )
		);

		$this->with_custom_storage(
			function ( string $directory ) : void {
				file_put_contents( $directory . '/doc.pdf', 'unsafe bytes' );

				$this->assertFalse( Storage\move_private( 'hmpcx://doc.pdf', 's3://private-bucket/quarantine/12/doc.pdf' ) );
				$this->assertFileExists( $directory . '/doc.pdf' );
			}
		);

		$this->assertSame( [ 'PutObject', 'HeadObject', 'GetObject', 'DeleteObject', 'HeadObject' ], $this->s3_command_names() );
	}

	public static function wrong_sizes() : array {
		return [
			'size one byte too small, so the stream is longer' => [ -1 ],
			'size one byte too large, so the stream is shorter' => [ 1 ],
		];
	}

	#[DataProvider( 'wrong_sizes' )]
	public function test_a_stream_that_is_not_the_size_the_source_handler_reported_is_never_sent_to_s3( int $offset ) : void {
		$custom = new class( $offset ) extends Handler {
			public function __construct( private int $offset ) {}

			public function supports( string $path ) : bool {
				return str_starts_with( $path, 'hmpcx://' );
			}

			public function size( string $path ) : ?int {
				$size = parent::size( $path );

				return null === $size ? null : $size + $this->offset;
			}
		};
		Filters\expectApplied( 'hm_media_pii_cleaner_storage_handlers' )->andReturnUsing(
			static fn( array $defaults ) : array => array_merge( [ $custom ], $defaults )
		);
		$directory = sys_get_temp_dir() . '/hmpc-custom-' . bin2hex( random_bytes( 6 ) );
		mkdir( $directory );
		DirectoryStreamWrapper::register( 'hmpcx', $directory );
		file_put_contents( $directory . '/doc.pdf', 'unsafe bytes' );

		try {
			$this->assertFalse( Storage\copy_private( 'hmpcx://doc.pdf', 's3://private-bucket/quarantine/12/doc.pdf' ) );
			$this->assertFalse( Storage\move_private( 'hmpcx://doc.pdf', 's3://private-bucket/quarantine/12/doc.pdf' ) );
			$this->assertSame( 'unsafe bytes', file_get_contents( $directory . '/doc.pdf' ), 'The source stays in place.' );
		} finally {
			DirectoryStreamWrapper::unregister( 'hmpcx' );
			unlink( $directory . '/doc.pdf' );
			rmdir( $directory );
		}

		$this->assertSame( [], $this->s3_command_names(), 'Nothing is sent.' );
	}

	public function test_a_handler_made_fresh_by_the_filter_each_time_still_copies_and_moves_within_its_own_class() : void {
		$directory = sys_get_temp_dir() . '/hmpc-custom-' . bin2hex( random_bytes( 6 ) );
		mkdir( $directory );
		DirectoryStreamWrapper::register( 'hmpcx', $directory );
		Filters\expectApplied( 'hm_media_pii_cleaner_storage_handlers' )->andReturnUsing(
			static function ( array $defaults ) : array {
				return array_merge(
					[
						new class() extends Handler {
							public function supports( string $path ) : bool {
								return str_starts_with( $path, 'hmpcx://' );
							}

							public function copy_private( string $source, string $destination ) : bool {
								$GLOBALS['hm_test_own_copies'] = ( $GLOBALS['hm_test_own_copies'] ?? 0 ) + 1;

								return parent::copy_private( $source, $destination );
							}
						},
					],
					$defaults
				);
			}
		);
		$GLOBALS['hm_test_own_copies'] = 0;
		file_put_contents( $directory . '/doc.pdf', 'unsafe bytes' );

		try {
			$this->assertTrue( Storage\copy_private( 'hmpcx://doc.pdf', 'hmpcx://copy.pdf' ) );
			$this->assertTrue( Storage\move_private( 'hmpcx://doc.pdf', 'hmpcx://moved.pdf' ) );

			$this->assertSame( 2, $GLOBALS['hm_test_own_copies'], 'One handler class copies both, though every lookup builds a new instance.' );
			$this->assertSame( 'unsafe bytes', file_get_contents( $directory . '/moved.pdf' ) );
			$this->assertFileDoesNotExist( $directory . '/doc.pdf' );
		} finally {
			unset( $GLOBALS['hm_test_own_copies'] );
			DirectoryStreamWrapper::unregister( 'hmpcx' );
			array_map( 'unlink', glob( $directory . '/*' ) ?: [] );
			rmdir( $directory );
		}
	}

	public function test_a_failed_put_into_s3_deletes_nothing() : void {
		$this->queue_s3( $this->s3_error( 'PutObject', 'AccessDenied', 403 ) );

		$this->with_custom_storage(
			function ( string $directory ) : void {
				file_put_contents( $directory . '/doc.pdf', 'unsafe bytes' );

				$this->assertFalse( Storage\copy_private( 'hmpcx://doc.pdf', 's3://private-bucket/quarantine/12/doc.pdf' ) );
			}
		);

		$this->assertSame( [ 'PutObject' ], $this->s3_command_names() );
	}

	public function test_a_move_from_a_custom_handlers_storage_into_s3_deletes_the_source_after_the_copy() : void {
		$this->queue_s3( new Result( [] ), ...$this->s3_read_back( 'unsafe bytes' ) );

		$this->with_custom_storage(
			function ( string $directory ) : void {
				file_put_contents( $directory . '/doc.pdf', 'unsafe bytes' );

				$this->assertTrue( Storage\move_private( 'hmpcx://doc.pdf', 's3://private-bucket/quarantine/12/doc.pdf' ) );

				$this->assertFileDoesNotExist( $directory . '/doc.pdf' );
			}
		);
	}

	public function test_a_move_keeps_the_source_when_the_copy_fails() : void {
		$this->queue_s3( $this->s3_error( 'PutObject', 'AccessDenied', 403 ) );

		$this->with_custom_storage(
			function ( string $directory ) : void {
				file_put_contents( $directory . '/doc.pdf', 'unsafe bytes' );

				$this->assertFalse( Storage\move_private( 'hmpcx://doc.pdf', 's3://private-bucket/quarantine/12/doc.pdf' ) );

				$this->assertFileExists( $directory . '/doc.pdf' );
			}
		);
	}

	public function test_a_move_of_an_s3_object_to_local_storage_deletes_the_object_after_the_copy() : void {
		$this->queue_s3(
			$this->s3_head( 12 ),
			$this->s3_body( 'unsafe bytes' ),
			new Result( [] ),
			$this->s3_error( 'HeadObject', 'NotFound', 404 )
		);

		$this->with_local_directory(
			function ( string $directory ) : void {
				$this->assertTrue( Storage\move_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

				$this->assertSame( 'unsafe bytes', file_get_contents( $directory . '/doc.pdf' ) );
			}
		);

		$this->assertSame( [ 'HeadObject', 'GetObject', 'DeleteObject', 'HeadObject' ], $this->s3_command_names() );
	}

	public function test_a_move_of_an_s3_object_keeps_it_when_the_copy_comes_back_short() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_body( 'unsafe byte', 12 ) );

		$this->with_local_directory(
			function ( string $directory ) : void {
				$this->assertFalse( Storage\move_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

				$this->assertSame( [], $this->files_in( $directory ) );
			}
		);

		$this->assertSame( [ 'HeadObject', 'GetObject' ], $this->s3_command_names(), 'The object is not deleted.' );
	}

	/**
	 * Queue the answers for a server-side copy: the source's size, the copy, the destination's size, and the source and destination read back.
	 *
	 * @param int         $length      Size of the source and the copy.
	 * @param string|null $copied_body Bytes the destination holds, when they differ from the source's.
	 */
	private function queue_server_side_copy( int $length = 12, ?string $copied_body = null ) : void {
		$source_body = str_repeat( 'a', $length );

		$this->queue_s3(
			$this->s3_head( $length ),
			new Result( [] ),
			$this->s3_head( strlen( $copied_body ?? $source_body ) ),
			$this->s3_body( $source_body ),
			$this->s3_body( $copied_body ?? $source_body )
		);
	}

	public function test_a_private_copy_between_buckets_is_copied_on_the_server() : void {
		$this->queue_server_side_copy();

		$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc pdf.pdf' ) );

		$this->assertSame( [ 'HeadObject', 'CopyObject', 'HeadObject', 'GetObject', 'GetObject' ], $this->s3_command_names(), 'The object is copied on the server, and the source and the copy are read back to compare their hashes.' );
		$this->assertSame(
			[
				'Bucket'            => 'private-bucket',
				'Key'               => 'quarantine/13/doc pdf.pdf',
				'CopySource'        => '/bucket/uploads/doc.pdf',
				'MetadataDirective' => 'COPY',
				'ACL'               => 'private',
			],
			$this->s3_calls( 'CopyObject' )[0]
		);
		$this->assertSame( 'private-bucket', $this->s3_calls( 'HeadObject' )[1]['Bucket'], 'The copy is looked up at the destination.' );
		$this->assertSame( [], Files\take_replaced_paths() );
	}

	public function test_a_server_side_copy_is_retried_without_an_acl_when_acls_are_disabled() : void {
		$this->queue_s3(
			$this->s3_head( 12 ),
			$this->s3_error( 'CopyObject', 'AccessControlListNotSupported', 400 ),
			new Result( [] ),
			$this->s3_head( 12 ),
			$this->s3_body( 'unsafe bytes' ),
			$this->s3_body( 'unsafe bytes' )
		);

		$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );

		$copies = $this->s3_calls( 'CopyObject' );
		$this->assertCount( 2, $copies );
		$this->assertSame( 'private', $copies[0]['ACL'] );
		$this->assertArrayNotHasKey( 'ACL', $copies[1] );
		$this->assertSame( 'COPY', $copies[1]['MetadataDirective'] );
	}

	public function test_other_copy_errors_are_not_retried() : void {
		$this->queue_s3(
			$this->s3_head( 12 ),
			$this->s3_error( 'CopyObject', 'AccessDenied', 403 )
		);

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );
		$this->assertSame( [ 'HeadObject', 'CopyObject' ], $this->s3_command_names() );
	}

	public function test_a_server_side_copy_of_another_size_is_not_verified_and_is_deleted() : void {
		$this->queue_s3(
			$this->s3_head( 12 ),
			new Result( [] ),
			$this->s3_head( 11 ),
			new Result( [] ),
			$this->s3_error( 'HeadObject', 'NotFound', 404 )
		);

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );

		$this->assertSame( [ 'HeadObject', 'CopyObject', 'HeadObject', 'DeleteObject', 'HeadObject' ], $this->s3_command_names() );
		$this->assertSame( 'private-bucket', $this->s3_calls( 'DeleteObject' )[0]['Bucket'] );
	}

	public function test_a_server_side_copy_of_other_bytes_of_the_same_length_is_deleted() : void {
		$this->queue_server_side_copy( 12, 'other bytes!' );
		$this->queue_s3( new Result( [] ), $this->s3_error( 'HeadObject', 'NotFound', 404 ) );

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );

		$this->assertSame( [ 'HeadObject', 'CopyObject', 'HeadObject', 'GetObject', 'GetObject', 'DeleteObject', 'HeadObject' ], $this->s3_command_names() );
		$delete = $this->s3_calls( 'DeleteObject' );
		$this->assertCount( 1, $delete );
		$this->assertSame( [ 'private-bucket', 'quarantine/13/doc.pdf' ], [ $delete[0]['Bucket'], $delete[0]['Key'] ] );
	}

	public function test_a_server_side_copy_that_cannot_be_read_back_is_deleted() : void {
		$this->queue_s3(
			$this->s3_head( 12 ),
			new Result( [] ),
			$this->s3_head( 12 ),
			$this->s3_body( 'unsafe bytes' ),
			$this->s3_error( 'GetObject', 'InternalError', 500 ),
			new Result( [] ),
			$this->s3_error( 'HeadObject', 'NotFound', 404 )
		);

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );

		$this->assertSame( [ 'HeadObject', 'CopyObject', 'HeadObject', 'GetObject', 'GetObject', 'DeleteObject', 'HeadObject' ], $this->s3_command_names() );
	}

	public function test_every_read_for_verification_streams_the_body() : void {
		$this->queue_s3( ...$this->s3_read_back( 'hello' ) );
		$this->queue_s3( $this->s3_body( 'hello' ) );
		$this->queue_server_side_copy( 5 );

		$this->assertTrue( Storage\s3_object_matches( self::PATH, 5, hash( 'sha256', 'hello' ) ) );
		$stream = Storage\handler_for( self::PATH )->open_read( self::PATH );
		$this->assertIsResource( $stream );
		fclose( $stream );
		$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );

		$reads = 0;
		foreach ( $this->s3_history as $entry ) {
			if ( 'GetObject' === $entry['command']->getName() ) {
				++$reads;
				$this->assertTrue( $entry['command']['@http']['stream'] ?? false );
			}
		}

		$this->assertSame( 4, $reads );
	}

	public function test_a_server_side_copy_is_not_sent_when_the_source_cannot_be_looked_up() : void {
		$this->queue_s3( $this->s3_error( 'HeadObject', 'InternalError', 500 ) );

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );
		$this->assertSame( [ 'HeadObject' ], $this->s3_command_names() );
	}

	public function test_a_server_side_copy_acl_can_be_overridden_by_the_filter() : void {
		$destination = 's3://private-bucket/quarantine/13/doc.pdf';
		$this->queue_server_side_copy();
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->with( [ 'ACL' => 'private' ], $destination )->andReturn( [ 'ACL' => 'bucket-owner-full-control' ] );

		$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $destination ) );

		$this->assertSame( 'bucket-owner-full-control', $this->s3_calls( 'CopyObject' )[0]['ACL'] );
	}

	public function test_a_server_side_copy_sends_a_canned_acl_instead_of_grants_from_the_filter() : void {
		$this->queue_server_side_copy();
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->andReturn( [ 'ACL' => 'private', 'GrantRead' => 'id="reader"' ] );

		$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );

		$copy = $this->s3_calls( 'CopyObject' )[0];
		$this->assertSame( 'private', $copy['ACL'] );
		$this->assertArrayNotHasKey( 'GrantRead', $copy );
	}

	public function test_a_server_side_copy_can_send_grants_from_the_filter() : void {
		$this->queue_server_side_copy();
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->andReturn( [ 'GrantRead' => 'id="reader"' ] );

		$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );

		$copy = $this->s3_calls( 'CopyObject' )[0];
		$this->assertSame( 'id="reader"', $copy['GrantRead'] );
		$this->assertArrayNotHasKey( 'ACL', $copy );
	}

	public function test_a_private_copy_is_refused_when_the_source_is_unknown() : void {
		$this->queue_s3( $this->s3_error( 'HeadObject', 'InternalError', 500 ) );

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );
		$this->assertSame( [ 'HeadObject' ], $this->s3_command_names() );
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

	/**
	 * The names of the files in a directory.
	 *
	 * @return string[]
	 */
	private function files_in( string $directory ) : array {
		return array_values( array_diff( scandir( $directory ), [ '.', '..' ] ) );
	}

	public function test_a_private_copy_of_an_s3_object_to_a_local_file_is_streamed_from_the_client() : void {
		$size = 2 * 1024 * 1024 + 5;
		$body = new RecordingStream( str_repeat( 'a', $size ) );
		$this->queue_s3( $this->s3_head( $size ), new Result( [ 'Body' => $body, 'ContentLength' => $size ] ) );
		// A wrapper that would answer for the object, but must never be asked.
		stream_wrapper_register( 's3', MemoryStreamWrapper::class );
		MemoryStreamWrapper::$objects = [ 's3://bucket/uploads/doc.pdf' => 'bytes from the wrapper' ];

		try {
			$this->with_local_directory(
				function ( string $directory ) use ( $size ) : void {
					$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

					$this->assertSame( str_repeat( 'a', $size ), file_get_contents( $directory . '/doc.pdf' ) );
					$this->assertSame( [ 'doc.pdf' ], $this->files_in( $directory ), 'No temporary file is left behind.' );
					$this->assertSame( 0600, fileperms( $directory . '/doc.pdf' ) & 0777, 'Only the owner can read the copy.' );
				}
			);
		} finally {
			stream_wrapper_unregister( 's3' );
			MemoryStreamWrapper::$objects = [];
		}

		$this->assertSame( [ 'HeadObject', 'GetObject' ], $this->s3_command_names(), 'The size comes from the object, and the body is fetched once.' );
		$get = $this->s3_calls( 'GetObject' )[0];
		$this->assertSame( [ 'bucket', 'uploads/doc.pdf' ], [ $get['Bucket'], $get['Key'] ] );
		$this->assertGreaterThan( 1, count( $body->reads ), 'The body is read in chunks.' );
		$this->assertLessThanOrEqual( 1024 * 1024, max( $body->reads ), 'No read asks for more than 1 MiB.' );
		$this->assertSame( [], Files\take_replaced_paths(), 'A copy is not a replacement.' );
	}

	public function test_a_private_copy_of_an_s3_object_to_another_stream_wrapper_is_streamed_from_the_client() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_body( 'unsafe bytes' ) );
		MemoryStreamWrapper::register();

		$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 'hmpcmem://quarantine/doc.pdf' ) );

		$this->assertSame( [ 'hmpcmem://quarantine/doc.pdf' => 'unsafe bytes' ], MemoryStreamWrapper::$objects );
		$this->assertSame( [ 'HeadObject', 'GetObject' ], $this->s3_command_names() );
	}

	public function test_a_private_copy_into_a_custom_handlers_storage_is_streamed_from_the_client_without_reading_the_wrapper() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_body( 'unsafe bytes' ) );
		// A wrapper that would answer for the object, but must never be asked.
		stream_wrapper_register( 's3', MemoryStreamWrapper::class );
		MemoryStreamWrapper::$objects = [ 's3://bucket/uploads/doc.pdf' => 'bytes from the wrapper' ];

		try {
			$this->with_custom_storage(
				function ( string $directory ) : void {
					$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 'hmpcx://quarantine.pdf' ) );

					$this->assertSame( 'unsafe bytes', file_get_contents( $directory . '/quarantine.pdf' ) );
				}
			);

			$this->assertSame( [ 's3://bucket/uploads/doc.pdf' => 'bytes from the wrapper' ], MemoryStreamWrapper::$objects, 'The wrapper is left alone.' );
			$this->assertSame( [ 'HeadObject', 'GetObject' ], $this->s3_command_names(), 'The source is read through the client only.' );
		} finally {
			stream_wrapper_unregister( 's3' );
			MemoryStreamWrapper::$objects = [];
		}
	}

	public function test_a_copy_that_comes_back_short_writes_nothing() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_body( 'unsafe byte' ) );

		$this->with_local_directory(
			function ( string $directory ) : void {
				$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

				$this->assertSame( [], $this->files_in( $directory ), 'The temporary file is removed.' );
			}
		);
	}

	public function test_a_copy_that_comes_back_long_writes_nothing() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_body( 'unsafe bytes!' ) );

		$this->with_local_directory(
			function ( string $directory ) : void {
				$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

				$this->assertSame( [], $this->files_in( $directory ) );
			}
		);
	}

	public function test_a_copy_into_another_stream_wrapper_that_comes_back_short_leaves_nothing_there() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_body( 'unsafe byte' ) );
		MemoryStreamWrapper::register();

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 'hmpcmem://quarantine/doc.pdf' ) );

		$this->assertSame( [], MemoryStreamWrapper::$objects );
	}

	public function test_a_copy_that_fails_writes_nothing() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_error( 'GetObject', 'InternalError', 500 ) );

		$this->with_local_directory(
			function ( string $directory ) : void {
				$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

				$this->assertSame( [], $this->files_in( $directory ) );
			}
		);
	}

	public function test_a_copy_of_an_object_with_no_known_size_is_not_fetched() : void {
		$this->queue_s3( new Result( [] ) );

		$this->with_local_directory(
			function ( string $directory ) : void {
				$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

				$this->assertSame( [], $this->files_in( $directory ) );
			}
		);

		$this->assertSame( [ 'HeadObject' ], $this->s3_command_names() );
	}

	public function test_a_copy_into_a_missing_directory_writes_nothing() : void {
		$this->queue_s3( $this->s3_head( 12 ), $this->s3_body( 'unsafe bytes' ) );
		$directory = sys_get_temp_dir() . '/hmpc-absent-' . bin2hex( random_bytes( 4 ) );

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $directory . '/doc.pdf' ) );

		$this->assertDirectoryDoesNotExist( $directory );
	}

	public function test_an_acl_added_by_the_put_params_filter_replaces_the_grants() : void {
		$this->queue_replacement( 'sanitized bytes' );
		Filters\expectApplied( 's3_uploads_putObject_params' )->once()->andReturnUsing(
			static fn( array $params ) : array => $params + [ 'ACL' => 'private' ]
		);

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->the_put();
		$this->assertSame( 'private', $put['ACL'] );
		$this->assertSame( [ 'Bucket', 'Key', 'Body', 'ContentLength', 'ContentMD5', 'ACL' ], array_keys( $put ) );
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

	public function test_a_put_params_callback_cannot_make_a_quarantined_copy_public() : void {
		$source = tempnam( sys_get_temp_dir(), 'hmpc-s3-src-' );
		file_put_contents( $source, 'unsafe bytes' );
		$destination = 's3://private-bucket/quarantine/15/file.pdf';
		$this->queue_s3( new Result( [] ), ...$this->s3_read_back( 'unsafe bytes' ) );
		Filters\expectApplied( 's3_uploads_putObject_params' )->once()->andReturnUsing(
			static fn( array $params ) : array => array_merge( $params, [ 'ACL' => 'public-read', 'GrantRead' => 'uri="http://acs.amazonaws.com/groups/global/AllUsers"' ] )
		);

		try {
			$this->assertTrue( Storage\copy_private( $source, $destination ) );
		} finally {
			unlink( $source );
		}

		$put = $this->the_put();
		$this->assertSame( 'private', $put['ACL'] );
		$this->assertArrayNotHasKey( 'GrantRead', $put );
	}

	public function test_a_put_params_callback_cannot_replace_the_acl_filter_value_of_a_quarantined_copy() : void {
		$source = tempnam( sys_get_temp_dir(), 'hmpc-s3-src-' );
		file_put_contents( $source, 'unsafe bytes' );
		$destination = 's3://private-bucket/quarantine/16/file.pdf';
		$this->queue_s3( new Result( [] ), ...$this->s3_read_back( 'unsafe bytes' ) );
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->andReturn( [ 'ACL' => 'bucket-owner-full-control' ] );
		Filters\expectApplied( 's3_uploads_putObject_params' )->once()->andReturnUsing(
			static fn( array $params ) : array => array_merge( $params, [ 'ACL' => 'public-read' ] )
		);

		try {
			$this->assertTrue( Storage\copy_private( $source, $destination ) );
		} finally {
			unlink( $source );
		}

		$this->assertSame( 'bucket-owner-full-control', $this->the_put()['ACL'] );
	}

	public function test_a_put_params_callback_can_still_change_other_parameters_of_a_quarantined_copy() : void {
		$source = tempnam( sys_get_temp_dir(), 'hmpc-s3-src-' );
		file_put_contents( $source, 'unsafe bytes' );
		$this->queue_s3( new Result( [] ), ...$this->s3_read_back( 'unsafe bytes' ) );
		Filters\expectApplied( 's3_uploads_putObject_params' )->once()->andReturnUsing(
			static fn( array $params ) : array => $params + [ 'StorageClass' => 'STANDARD_IA' ]
		);

		try {
			$this->assertTrue( Storage\copy_private( $source, 's3://private-bucket/quarantine/17/file.pdf' ) );
		} finally {
			unlink( $source );
		}

		$put = $this->the_put();
		$this->assertSame( 'STANDARD_IA', $put['StorageClass'] );
		$this->assertSame( 'private', $put['ACL'] );
	}

	public function test_a_state_and_a_size_cost_one_head_request_until_the_object_changes() : void {
		$this->queue_s3( $this->s3_head( 4 ), $this->s3_head( 9 ) );

		$this->assertSame( 'present', Storage\state( self::PATH ) );
		$this->assertSame( 4, Storage\size( self::PATH ) );
		$this->assertSame( 'present', Storage\state( self::PATH ) );
		$this->assertSame( [ 'HeadObject' ], $this->s3_command_names() );

		Storage\clear_stat_cache( self::PATH );

		$this->assertSame( 9, Storage\size( self::PATH ), 'A write or delete clears what was kept.' );
		$this->assertSame( [ 'HeadObject', 'HeadObject' ], $this->s3_command_names() );
	}

	public function test_a_missing_object_is_kept_as_missing_and_flush_forgets_it() : void {
		$this->queue_s3( $this->s3_error( 'HeadObject', 'NoSuchKey', 404 ), $this->s3_head( 4 ) );

		$this->assertSame( 'missing', Storage\state( self::PATH ) );
		$this->assertNull( Storage\size( self::PATH ) );
		$this->assertSame( [ 'HeadObject' ], $this->s3_command_names() );

		Storage\flush_cache();

		$this->assertSame( 'present', Storage\state( self::PATH ) );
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
		Storage\flush_cache();
		$this->assertSame( 'unknown', Storage\state( self::PATH ), 'A 403 is not a missing file.' );
		$this->assertSame( 'unknown', Storage\state( self::PATH ), 'A 500 is not a missing file, and an unknown answer is not kept.' );
		$this->assertSame( 'missing', Storage\state( self::PATH ), 'A 404 with no error code is missing.' );
		Storage\flush_cache();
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
		$this->queue_server_side_copy();
		$this->queue_s3( new Result( [] ), $this->s3_error( 'HeadObject', 'NotFound', 404 ) );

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
