<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\FakeS3Client;
use HM\MediaPiiCleaner\Tests\Stubs\FakeS3Exception;
use HM\MediaPiiCleaner\Tests\Stubs\FakeStatCache;
use HM\MediaPiiCleaner\Tests\Stubs\MemoryStreamWrapper;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/Stubs/S3UploadsPlugin.php';
require_once __DIR__ . '/Stubs/MemoryStreamWrapper.php';

/**
 * Writes to `s3://` paths through S3 Uploads: one PUT that keeps the object's
 * ACL, and the missing/error distinction for `s3://` files.
 */
class StorageClientBackedTest extends TestCase {

	private const PATH = 's3://bucket/uploads/2026/01/file.pdf';

	private FakeS3Client $s3;

	protected function setUp() : void {
		parent::setUp();
		FakeS3Client::reset();
		$this->s3 = FakeS3Client::instance();
		Files\take_replaced_paths();
	}

	protected function tearDown() : void {
		Files\take_replaced_paths();
		FakeS3Client::reset();
		parent::tearDown();
	}

	private function stored_acl() : string {
		$grants = $this->s3->objects['bucket/uploads/2026/01/file.pdf']['Grants'];

		foreach ( $grants as $grant ) {
			$uri = $grant['Grantee']['URI'] ?? '';
			if ( str_ends_with( $uri, '/AllUsers' ) ) {
				return 'public-read';
			}
			if ( str_ends_with( $uri, '/AuthenticatedUsers' ) ) {
				return 'authenticated-read';
			}
		}

		return 'private';
	}

	public function test_public_object_stays_public_in_one_put() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'public-read', [
			'ContentType'        => 'application/pdf',
			'CacheControl'       => 'max-age=3600',
			'ContentDisposition' => 'inline',
		] );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$puts = $this->s3->calls_to( 'putObject' );
		$this->assertCount( 1, $puts );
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
			$puts[0]
		);
		$this->assertSame( 'sanitized bytes', $this->s3->objects['bucket/uploads/2026/01/file.pdf']['Body'] );
		$this->assertSame( 'public-read', $this->stored_acl() );
		$this->assertSame( [ self::PATH ], Files\take_replaced_paths() );
	}

	public function test_object_is_never_written_empty() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original' );

		Storage\write( self::PATH, 'sanitized bytes' );

		foreach ( $this->s3->calls_to( 'putObject' ) as $put ) {
			$this->assertNotSame( '', $put['Body'] );
		}
	}

	public function test_authenticated_read_is_preserved() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'authenticated-read' );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->s3->calls_to( 'putObject' )[0];
		$this->assertSame( 'uri="http://acs.amazonaws.com/groups/global/AuthenticatedUsers"', $put['GrantRead'] );
		$this->assertArrayNotHasKey( 'ACL', $put );
		$this->assertSame( 'authenticated-read', $this->stored_acl() );
	}

	public function test_owner_only_object_stays_owner_only() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'private' );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->s3->calls_to( 'putObject' )[0];
		$this->assertSame( 'id="owner"', $put['GrantFullControl'] );
		$this->assertArrayNotHasKey( 'GrantRead', $put );
		$this->assertArrayNotHasKey( 'ACL', $put );
		$this->assertSame( 'private', $this->stored_acl() );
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
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'private', [], $grants );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->s3->calls_to( 'putObject' )[0];
		$this->assertSame( 'id="owner"', $put['GrantFullControl'] );
		$this->assertSame( 'id="partner-account", id="second-partner"', $put['GrantRead'] );
		$this->assertSame( 'id="partner-account"', $put['GrantReadACP'] );
		$this->assertSame( 'emailAddress="acl@example.com"', $put['GrantWriteACP'] );
		$this->assertArrayNotHasKey( 'ACL', $put );

		$stored = $this->s3->objects['bucket/uploads/2026/01/file.pdf']['Grants'];
		$this->assertCount( 5, $stored, 'The WRITE grant is left out.' );
		$this->assertContains( 'partner-account', array_column( array_column( $stored, 'Grantee' ), 'ID' ) );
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
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'private', $headers + [ 'VersionId' => 'v1' ] );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->s3->calls_to( 'putObject' )[0];
		$this->assertSame( $headers, array_intersect_key( $put, $headers ) );
		$this->assertArrayNotHasKey( 'VersionId', $put );
		$this->assertArrayNotHasKey( 'ContentLength', $put );
	}

	public function test_absent_headers_are_not_sent() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'private', [ 'ContentType' => 'application/pdf', 'Metadata' => [], 'ContentEncoding' => '' ] );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame(
			[ 'Bucket', 'Key', 'Body', 'ContentType', 'GrantFullControl' ],
			array_keys( $this->s3->calls_to( 'putObject' )[0] )
		);
	}

	#[DataProvider( 'acl_unsupported_errors' )]
	public function test_bucket_without_acls_gets_no_acl_param( string $code, int $status ) : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original' );
		$this->s3->failures['getObjectAcl'] = new FakeS3Exception( $code, $status );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$puts = $this->s3->calls_to( 'putObject' );
		$this->assertCount( 1, $puts );
		$this->assertSame( [ 'Bucket', 'Key', 'Body' ], array_keys( $puts[0] ) );
	}

	public static function acl_unsupported_errors() : array {
		return [
			'ACLs disabled' => [ 'AccessControlListNotSupported', 400 ],
			'not implemented' => [ 'NotImplemented', 501 ],
			'status only'   => [ '', 501 ],
		];
	}

	public function test_bucket_with_acls_disabled_gets_the_put_retried_without_an_acl() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'private' );
		$this->s3->acls_disabled = true;

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$puts = $this->s3->calls_to( 'putObject' );
		$this->assertCount( 2, $puts );
		$this->assertSame( 'id="owner"', $puts[0]['GrantFullControl'] );
		$this->assertSame( [ 'Bucket', 'Key', 'Body' ], array_keys( $puts[1] ) );
		$this->assertSame( 'sanitized bytes', $this->s3->objects['bucket/uploads/2026/01/file.pdf']['Body'] );
		$this->assertSame( [ self::PATH ], Files\take_replaced_paths() );
	}

	public function test_other_put_errors_are_not_retried() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'private' );
		$this->s3->failures['putObject'] = new FakeS3Exception( 'AccessDenied', 403 );

		$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );
		$this->assertCount( 1, $this->s3->calls_to( 'putObject' ) );
	}

	public function test_private_quarantine_copy_is_retried_without_an_acl_when_acls_are_disabled() : void {
		$source = tempnam( sys_get_temp_dir(), 'hmpc-s3-src-' );
		file_put_contents( $source, 'unsafe bytes' );
		$destination             = 's3://private-bucket/quarantine/12/file.pdf';
		$this->s3->acls_disabled = true;

		try {
			$this->assertTrue( Storage\copy_private( $source, $destination ) );
		} finally {
			unlink( $source );
		}

		$puts = $this->s3->calls_to( 'putObject' );
		$this->assertCount( 2, $puts );
		$this->assertSame( 'private', $puts[0]['ACL'] );
		$this->assertArrayNotHasKey( 'ACL', $puts[1] );
		$this->assertSame( 'unsafe bytes', $this->s3->objects['private-bucket/quarantine/12/file.pdf']['Body'] );
	}

	public function test_failed_acl_read_means_no_write() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original' );
		$this->s3->failures['getObjectAcl'] = new FakeS3Exception( 'AccessDenied', 403 );

		$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( [], $this->s3->calls_to( 'putObject' ) );
		$this->assertSame( 'original', $this->s3->objects['bucket/uploads/2026/01/file.pdf']['Body'] );
		$this->assertSame( [], Files\take_replaced_paths() );
	}

	public function test_failed_head_means_no_write() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original' );
		$this->s3->failures['headObject'] = new FakeS3Exception( 'InternalError', 500 );

		$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( [], $this->s3->calls_to( 'putObject' ) );
	}

	public function test_failed_put_is_not_recorded() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original' );
		$this->s3->failures['putObject'] = new FakeS3Exception( 'SlowDown', 503 );

		$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( 'original', $this->s3->objects['bucket/uploads/2026/01/file.pdf']['Body'] );
		$this->assertSame( [], Files\take_replaced_paths() );
	}

	public function test_a_write_that_cannot_be_read_back_fails_but_is_recorded() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original' );
		$this->s3->failures['getObject'] = new FakeS3Exception( 'InternalError', 500 );

		$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( [ self::PATH ], Files\take_replaced_paths() );
	}

	public function test_a_size_mismatch_fails_verification() : void {
		$this->assertFalse( Storage\s3_object_matches( self::PATH, 5, hash( 'sha256', 'hello' ) ) );

		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'hello!' );
		$this->assertFalse( Storage\s3_object_matches( self::PATH, 5, hash( 'sha256', 'hello' ) ) );

		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'hellp' );
		$this->assertFalse( Storage\s3_object_matches( self::PATH, 5, hash( 'sha256', 'hello' ) ) );

		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'hello' );
		$this->assertTrue( Storage\s3_object_matches( self::PATH, 5, hash( 'sha256', 'hello' ) ) );
	}

	public function test_acl_params_filter_overrides_the_preserved_grants() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'public-read' );
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->with(
			[
				'GrantFullControl' => 'id="owner"',
				'GrantRead'        => 'uri="http://acs.amazonaws.com/groups/global/AllUsers"',
			],
			self::PATH
		)->andReturn( [ 'ACL' => 'private' ] );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->s3->calls_to( 'putObject' )[0];
		$this->assertSame( 'private', $put['ACL'] );
		$this->assertArrayNotHasKey( 'GrantRead', $put );
		$this->assertSame( 'private', $this->stored_acl() );
	}

	public function test_acl_params_filter_returning_an_empty_array_sends_no_acl() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'public-read' );
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->andReturn( [] );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( [ 'Bucket', 'Key', 'Body' ], array_keys( $this->s3->calls_to( 'putObject' )[0] ) );
	}

	public function test_acl_params_filter_cannot_change_other_parameters() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'private' );
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->andReturn( [ 'Body' => 'other', 'Bucket' => 'elsewhere', 'GrantRead' => 'id="reader"' ] );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->s3->calls_to( 'putObject' )[0];
		$this->assertSame( 'sanitized bytes', $put['Body'] );
		$this->assertSame( 'bucket', $put['Bucket'] );
		$this->assertSame( 'id="reader"', $put['GrantRead'] );
	}

	public function test_s3_uploads_put_params_filter_is_applied() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original' );
		Filters\expectApplied( 's3_uploads_putObject_params' )->once()->andReturnUsing(
			static fn( array $params ) : array => $params + [ 'StorageClass' => 'STANDARD_IA' ]
		);

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$this->assertSame( 'STANDARD_IA', $this->s3->calls_to( 'putObject' )[0]['StorageClass'] );
	}

	public function test_quarantine_copy_is_private_and_needs_no_lookup() : void {
		$source = tempnam( sys_get_temp_dir(), 'hmpc-s3-src-' );
		file_put_contents( $source, 'unsafe bytes' );
		$destination = 's3://private-bucket/quarantine/12/file.pdf';

		try {
			$this->assertTrue( Storage\copy_private( $source, $destination ) );
		} finally {
			unlink( $source );
		}

		$puts = $this->s3->calls_to( 'putObject' );
		$this->assertCount( 1, $puts );
		$this->assertSame( 'private', $puts[0]['ACL'] );
		$this->assertSame( 'unsafe bytes', $puts[0]['Body'] );
		$this->assertSame( [], $this->s3->calls_to( 'getObjectAcl' ) );
		$this->assertSame( [], Files\take_replaced_paths() );
	}

	public function test_a_private_copy_between_buckets_goes_through_the_client() : void {
		$this->s3->seed( 'bucket', 'uploads/doc.pdf', 'unsafe bytes' );
		$destination = 's3://private-bucket/quarantine/13/doc.pdf';

		$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $destination ) );

		$puts = $this->s3->calls_to( 'putObject' );
		$this->assertCount( 1, $puts );
		$this->assertSame( 'private', $puts[0]['ACL'] );
		$this->assertSame( 'unsafe bytes', $puts[0]['Body'] );
		$this->assertSame( 'unsafe bytes', $this->s3->objects['bucket/uploads/doc.pdf']['Body'], 'The source is kept.' );
	}

	public function test_a_private_copy_is_refused_when_the_source_is_unknown() : void {
		$this->s3->seed( 'bucket', 'uploads/doc.pdf', 'unsafe bytes' );
		$this->s3->failures['headObject'] = new FakeS3Exception( 'InternalError', 500 );

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );
		$this->assertSame( [], $this->s3->calls_to( 'putObject' ) );
	}

	public function test_a_source_read_that_comes_back_short_is_not_copied() : void {
		$this->s3->seed( 'bucket', 'uploads/doc.pdf', 'unsafe bytes' );
		$this->s3->truncates_reads = true;

		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 's3://private-bucket/quarantine/13/doc.pdf' ) );
		$this->assertSame( [], $this->s3->calls_to( 'putObject' ) );
	}

	public function test_an_acl_added_by_the_put_params_filter_replaces_the_grants() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'public-read' );
		Filters\expectApplied( 's3_uploads_putObject_params' )->once()->andReturnUsing(
			static fn( array $params ) : array => $params + [ 'ACL' => 'private' ]
		);

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$puts = $this->s3->calls_to( 'putObject' );
		$this->assertCount( 1, $puts );
		$this->assertSame( 'private', $puts[0]['ACL'] );
		$this->assertSame( [ 'Bucket', 'Key', 'Body', 'ACL' ], array_keys( $puts[0] ) );
	}

	public function test_an_acl_and_grants_from_the_acl_params_filter_are_not_sent_together() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original', 'private' );
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->andReturn( [ 'ACL' => 'private', 'GrantRead' => 'id="reader"' ] );

		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );

		$put = $this->s3->calls_to( 'putObject' )[0];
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
		$this->s3                     = FakeS3Client::instance();

		$this->assertFalse( Storage\is_client_backed( self::PATH ) );
		$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );
		$this->assertSame( [ self::PATH => 'sanitized bytes' ], MemoryStreamWrapper::$objects );
		$this->assertSame( [], $this->s3->calls, 'The S3 client is never used in local mode.' );
	}

	public function test_quarantine_acl_can_be_overridden_by_the_filter() : void {
		$source = tempnam( sys_get_temp_dir(), 'hmpc-s3-src-' );
		file_put_contents( $source, 'unsafe bytes' );
		$destination = 's3://private-bucket/quarantine/14/file.pdf';
		Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->with( [ 'ACL' => 'private' ], $destination )->andReturn( [ 'ACL' => 'bucket-owner-full-control' ] );

		try {
			$this->assertTrue( Storage\copy_private( $source, $destination ) );
		} finally {
			unlink( $source );
		}

		$this->assertSame( 'bucket-owner-full-control', $this->s3->calls_to( 'putObject' )[0]['ACL'] );
	}

	public function test_file_state_of_an_s3_object() : void {
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'data' );

		$this->assertSame( 'present', Storage\state( self::PATH ) );
		$this->assertSame( 'missing', Storage\state( 's3://bucket/uploads/absent.pdf' ) );

		$this->s3->failures['headObject'] = new FakeS3Exception( 'AccessDenied', 403 );
		$this->assertSame( 'unknown', Storage\state( self::PATH ) );

		$this->s3->failures['headObject'] = new FakeS3Exception( 'InternalError', 500 );
		$this->assertSame( 'unknown', Storage\state( self::PATH ) );

		$this->s3->failures['headObject'] = new FakeS3Exception( '', 404 );
		$this->assertSame( 'missing', Storage\state( self::PATH ) );

		$this->s3->failures['headObject'] = new FakeS3Exception( 'NotFound', 0 );
		$this->assertSame( 'missing', Storage\state( self::PATH ) );
	}

	public function test_quarantine_does_not_record_none_when_a_file_state_cannot_be_confirmed() : void {
		$meta = [];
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
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'unsafe bytes' );
		$this->s3->failures['headObject'] = new FakeS3Exception( 'AccessDenied', 403 );

		stream_wrapper_register( 's3', MemoryStreamWrapper::class );

		try {
			$result = Files\quarantine_attachment( 30 );
		} finally {
			stream_wrapper_unregister( 's3' );
		}

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'Could not confirm the state of 2 file(s); quarantine will be retried.', $result['detail'] );
		$this->assertSame( [], $meta );
		$this->assertSame( [], $this->s3->calls_to( 'putObject' ) );
		$this->assertArrayHasKey( 'bucket/uploads/2026/01/file.pdf', $this->s3->objects );
	}

	public function test_quarantine_moves_nothing_when_only_some_file_states_are_unknown() : void {
		$meta = [];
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
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'unsafe bytes' );
		$this->s3->seed( 'bucket', 'uploads/2026/01/file-150x150.png', 'thumb' );
		$this->s3->failures['headObject'] = new FakeS3Exception( 'InternalError', 500 );

		stream_wrapper_register( 's3', MemoryStreamWrapper::class );

		try {
			$result = Files\quarantine_attachment( 31 );
		} finally {
			stream_wrapper_unregister( 's3' );
		}

		$this->assertFalse( $result['ok'] );
		$this->assertSame( [], $meta );
		$this->assertCount( 2, $this->s3->objects );
	}

	public function test_a_successful_put_clears_the_stream_wrapper_stat_cache_entry() : void {
		$cache    = new FakeStatCache();
		$previous = stream_context_get_options( stream_context_get_default() )['s3']['cache'] ?? null;
		stream_context_set_option( stream_context_get_default(), 's3', 'cache', $cache );
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original' );

		try {
			$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );
		} finally {
			stream_context_set_option( stream_context_get_default(), 's3', 'cache', $previous );
		}

		$this->assertSame( [ self::PATH ], $cache->removed );
	}

	public function test_a_failed_put_leaves_the_stat_cache_alone() : void {
		$cache    = new FakeStatCache();
		$previous = stream_context_get_options( stream_context_get_default() )['s3']['cache'] ?? null;
		stream_context_set_option( stream_context_get_default(), 's3', 'cache', $cache );
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original' );
		$this->s3->failures['putObject'] = new FakeS3Exception( 'SlowDown', 503 );

		try {
			$this->assertFalse( Storage\write( self::PATH, 'sanitized bytes' ) );
		} finally {
			stream_context_set_option( stream_context_get_default(), 's3', 'cache', $previous );
		}

		$this->assertSame( [], $cache->removed );
	}

	public function test_private_copy_and_delete_clear_the_stat_cache_entries() : void {
		$cache    = new FakeStatCache();
		$previous = stream_context_get_options( stream_context_get_default() )['s3']['cache'] ?? null;
		stream_context_set_option( stream_context_get_default(), 's3', 'cache', $cache );
		$this->s3->seed( 'bucket', 'uploads/doc.pdf', 'unsafe bytes' );
		$destination = 's3://private-bucket/quarantine/15/doc.pdf';

		try {
			$this->assertTrue( Storage\copy_private( 's3://bucket/uploads/doc.pdf', $destination ) );
			$this->assertTrue( Storage\delete( 's3://bucket/uploads/doc.pdf' ) );
		} finally {
			stream_context_set_option( stream_context_get_default(), 's3', 'cache', $previous );
		}

		$this->assertSame( [ $destination, 's3://bucket/uploads/doc.pdf' ], $cache->removed );
	}

	public function test_a_foreign_stat_cache_option_is_ignored() : void {
		$previous = stream_context_get_options( stream_context_get_default() )['s3']['cache'] ?? null;
		stream_context_set_option( stream_context_get_default(), 's3', 'cache', new \stdClass() );
		$this->s3->seed( 'bucket', 'uploads/2026/01/file.pdf', 'original' );

		try {
			$this->assertTrue( Storage\write( self::PATH, 'sanitized bytes' ) );
		} finally {
			stream_context_set_option( stream_context_get_default(), 's3', 'cache', $previous );
		}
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
