<?php

namespace HM\MediaPiiCleaner\Tests;

use Aws\Result;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\S3Mock;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

require_once __DIR__ . '/Stubs/S3Mock.php';

/**
 * `Storage\restore_copy()`: how a file gets back to its public location, and how the copy is checked.
 */
class RestoreCopyTest extends TestCase {

	use S3Mock;

	private const SOURCE_KEY = 's3://bucket/quarantine/7/file.pdf';

	private const TARGET_KEY = 's3://bucket/uploads/file.pdf';

	private string $scratch = '';

	protected function setUp() : void {
		parent::setUp();
		$this->set_up_s3();
		$this->scratch = sys_get_temp_dir() . '/hmpc-restore-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->scratch, 0755, true );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $directory ) : bool => is_dir( $directory ) || mkdir( $directory, 0755, true ) );
		Functions\when( 'wp_check_filetype' )->justReturn( [ 'type' => 'application/pdf' ] );
	}

	protected function tearDown() : void {
		try {
			$this->assert_s3_queue_used();
		} finally {
			$this->tear_down_s3();
			foreach ( glob( $this->scratch . '/{,.}*', GLOB_BRACE ) ?: [] as $entry ) {
				is_file( $entry ) && unlink( $entry );
			}
			@rmdir( $this->scratch . '/new' );
			@rmdir( $this->scratch );
			parent::tearDown();
		}
	}

	private function local( string $name, ?string $body = null ) : string {
		$path = $this->scratch . '/' . $name;

		if ( null !== $body ) {
			file_put_contents( $path, $body );
		}

		return $path;
	}

	/**
	 * The HEAD answer for an object that isn't there.
	 */
	private function not_found() : \Exception {
		return $this->s3_error( 'HeadObject', 'NotFound', 404 );
	}

	/**
	 * The GetObject commands sent, in order, with their `@http` options.
	 *
	 * @return array<int, array>
	 */
	private function get_object_options() : array {
		$options = [];

		foreach ( $this->s3_history as $entry ) {
			if ( 'GetObject' === $entry['command']->getName() ) {
				$options[] = $entry['command']['@http'];
			}
		}

		return $options;
	}

	public function test_local_copy_is_checked_and_takes_the_directory_mode_without_execute_bits() : void {
		$source      = $this->local( 'source.pdf', str_repeat( 'a', 3 * 1024 * 1024 ) );
		$destination = $this->local( 'dest.pdf' );
		chmod( $this->scratch, 0750 );

		$this->assertTrue( Storage\restore_copy( $source, $destination ) );

		$this->assertSame( hash_file( 'sha256', $source ), hash_file( 'sha256', $destination ) );
		$this->assertSame( 0640, fileperms( $destination ) & 0777 );
		$this->assertSame( [ 'dest.pdf', 'source.pdf' ], array_values( array_diff( scandir( $this->scratch ), [ '.', '..' ] ) ) );
	}

	public function test_local_copy_creates_a_missing_directory() : void {
		$source = $this->local( 'source.pdf', 'content' );

		$this->assertTrue( Storage\restore_copy( $source, $this->scratch . '/new/dest.pdf' ) );
		$this->assertSame( 'content', file_get_contents( $this->scratch . '/new/dest.pdf' ) );

		unlink( $this->scratch . '/new/dest.pdf' );
	}

	public function test_local_copy_replaces_an_empty_file_and_reads_fresh_sizes() : void {
		$source      = $this->local( 'source.pdf', 'content' );
		$destination = $this->local( 'dest.pdf', '' );
		clearstatcache();
		$this->assertSame( 0, filesize( $destination ) );

		$this->assertTrue( Storage\restore_copy( $source, $destination ) );
		$this->assertSame( 7, filesize( $destination ) );
	}

	public function test_a_missing_source_copies_nothing() : void {
		$destination = $this->local( 'dest.pdf', '' );

		$this->assertFalse( Storage\restore_copy( $this->local( 'nope.pdf' ), $destination ) );
		$this->assertSame( '', file_get_contents( $destination ) );
	}

	public function test_a_source_hash_that_is_not_the_files_fails_and_removes_a_new_destination() : void {
		$source      = $this->local( 'source.pdf', 'content' );
		$destination = $this->local( 'dest.pdf' );

		$this->assertFalse( Storage\restore_copy( $source, $destination, null, hash( 'sha256', 'other' ) ) );
		$this->assertFileDoesNotExist( $destination );
	}

	public function test_a_failed_copy_keeps_a_destination_that_had_content() : void {
		$source      = $this->local( 'source.pdf', 'content' );
		$destination = $this->local( 'dest.pdf', 'existing' );

		$this->assertFalse( Storage\restore_copy( $source, $destination, null, hash( 'sha256', 'other' ) ) );
		$this->assertSame( 'content', file_get_contents( $destination ) );
	}

	public function test_object_to_object_copy_is_one_server_side_request_with_the_acl() : void {
		$body = 'pdf bytes';
		$this->queue_s3(
			$this->s3_head( 9 ),
			$this->s3_streamed( $body ),
			$this->not_found(),
			new Result( [] ),
			$this->s3_head( 9 ),
			$this->s3_streamed( $body )
		);

		$this->assertTrue( Storage\restore_copy( self::SOURCE_KEY, self::TARGET_KEY, [ 'ACL' => 'public-read' ] ) );

		$this->assertSame( [ 'HeadObject', 'GetObject', 'HeadObject', 'CopyObject', 'HeadObject', 'GetObject' ], $this->s3_command_names() );
		$this->assertSame(
			[
				'Bucket'            => 'bucket',
				'Key'               => 'uploads/file.pdf',
				'CopySource'        => '/bucket/quarantine/7/file.pdf',
				'MetadataDirective' => 'COPY',
				'ACL'               => 'public-read',
			],
			$this->s3_calls( 'CopyObject' )[0]
		);
	}

	public function test_a_bucket_without_acls_gets_the_copy_again_without_one() : void {
		$body = 'pdf bytes';
		$this->queue_s3(
			$this->s3_head( 9 ),
			$this->s3_streamed( $body ),
			$this->not_found(),
			$this->s3_error( 'CopyObject', 'AccessControlListNotSupported', 400 ),
			new Result( [] ),
			$this->s3_head( 9 ),
			$this->s3_streamed( $body )
		);

		$this->assertTrue( Storage\restore_copy( self::SOURCE_KEY, self::TARGET_KEY, [ 'ACL' => 'public-read' ] ) );

		$copies = $this->s3_calls( 'CopyObject' );
		$this->assertCount( 2, $copies );
		$this->assertArrayNotHasKey( 'ACL', $copies[1] );
	}

	public function test_object_hashes_are_taken_from_a_write_only_sink() : void {
		$body = 'pdf bytes';
		$this->queue_s3( $this->s3_head( 9 ), $this->s3_streamed( $body ), $this->not_found(), new Result( [] ), $this->s3_head( 9 ), $this->s3_streamed( $body ) );

		Storage\restore_copy( self::SOURCE_KEY, self::TARGET_KEY, [ 'ACL' => 'private' ] );

		$options = $this->get_object_options();
		$this->assertCount( 2, $options );

		foreach ( $options as $option ) {
			$this->assertFalse( $option['decode_content'] );
			$this->assertFalse( $option['sink']->isReadable() );
			$this->assertFalse( $option['sink']->isSeekable() );
			$this->assertArrayNotHasKey( 'stream', $option );
		}
	}

	public function test_a_large_object_is_hashed_in_pieces_without_being_kept() : void {
		$body = str_repeat( 'abcdefghij', 300000 );
		$this->queue_s3( $this->s3_streamed( $body ) );

		$this->assertSame( hash( 'sha256', $body ), Storage\sha256( self::SOURCE_KEY ) );
	}

	public function test_a_request_sent_again_is_hashed_from_its_start() : void {
		$this->queue_s3( $this->s3_attempts( [ [ 'pdf ', 'by' ], [ 'pdf bytes' ] ], 9 ) );

		$this->assertSame( hash( 'sha256', 'pdf bytes' ), Storage\sha256( self::SOURCE_KEY ) );
	}

	public function test_an_attempt_that_ends_short_is_not_hashed_as_whole() : void {
		$this->queue_s3( $this->s3_attempts( [ [ 'pdf ' ] ], 9 ) );

		$this->assertNull( Storage\sha256( self::SOURCE_KEY ) );
	}

	public function test_a_hash_is_not_given_for_an_object_read_short_of_its_length() : void {
		$this->queue_s3( $this->s3_streamed( 'abc', 10 ) );

		$this->assertNull( Storage\sha256( self::SOURCE_KEY ) );
	}

	public function test_a_hash_is_not_given_for_an_object_that_can_not_be_read() : void {
		$this->queue_s3( $this->s3_error( 'GetObject', 'InternalError', 500 ) );

		$this->assertNull( Storage\sha256( self::SOURCE_KEY ) );
	}

	public function test_copy_with_the_same_size_but_other_bytes_is_deleted_and_reported() : void {
		$body = 'pdf bytes';
		$this->queue_s3(
			$this->s3_head( 9 ),
			$this->s3_streamed( $body ),
			$this->not_found(),
			new Result( [] ),
			$this->s3_head( 9 ),
			$this->s3_streamed( str_repeat( "\0", 9 ) ),
			new Result( [] ),
			$this->not_found()
		);

		$this->assertFalse( Storage\restore_copy( self::SOURCE_KEY, self::TARGET_KEY, [ 'ACL' => 'private' ] ) );

		$this->assertSame( 'uploads/file.pdf', $this->s3_calls( 'DeleteObject' )[0]['Key'] );
	}

	public function test_copy_of_another_size_is_deleted_and_reported() : void {
		$this->queue_s3(
			$this->s3_head( 9 ),
			$this->s3_streamed( 'pdf bytes' ),
			$this->not_found(),
			new Result( [] ),
			$this->s3_head( 3 ),
			new Result( [] ),
			$this->not_found()
		);

		$this->assertFalse( Storage\restore_copy( self::SOURCE_KEY, self::TARGET_KEY, [ 'ACL' => 'private' ] ) );
		$this->assertCount( 1, $this->s3_calls( 'DeleteObject' ) );
	}

	public function test_a_bad_copy_over_an_empty_object_is_deleted() : void {
		$this->queue_s3(
			$this->s3_head( 9 ),
			$this->s3_streamed( 'pdf bytes' ),
			$this->s3_head( 0 ),
			new Result( [] ),
			$this->s3_head( 9 ),
			$this->s3_streamed( str_repeat( "\0", 9 ) ),
			new Result( [] ),
			$this->not_found()
		);

		$this->assertFalse( Storage\restore_copy( self::SOURCE_KEY, self::TARGET_KEY, [ 'ACL' => 'private' ] ) );
		$this->assertCount( 1, $this->s3_calls( 'DeleteObject' ) );
	}

	public function test_a_bad_copy_over_an_object_with_content_is_not_deleted() : void {
		$this->queue_s3(
			$this->s3_head( 9 ),
			$this->s3_streamed( 'pdf bytes' ),
			$this->s3_head( 5 ),
			new Result( [] ),
			$this->s3_head( 9 ),
			$this->s3_streamed( str_repeat( "\0", 9 ) )
		);

		$this->assertFalse( Storage\restore_copy( self::SOURCE_KEY, self::TARGET_KEY, [ 'ACL' => 'private' ] ) );
		$this->assertSame( [], $this->s3_calls( 'DeleteObject' ) );
	}

	public function test_file_to_object_is_one_put_from_the_file_with_its_size_and_md5() : void {
		$body   = str_repeat( 'x', 2 * 1024 * 1024 + 5 );
		$source = $this->local( 'source.pdf', $body );
		$uri    = null;
		$this->queue_s3(
			$this->not_found(),
			static function ( $command ) use ( &$uri ) {
				$uri = $command['Body']->getMetadata( 'uri' );

				return new Result( [] );
			},
			$this->s3_head( strlen( $body ) ),
			$this->s3_streamed( $body )
		);

		$this->assertTrue( Storage\restore_copy( $source, self::TARGET_KEY, [ 'ACL' => 'public-read' ] ) );

		$put = $this->s3_calls( 'PutObject' )[0];
		$this->assertSame( base64_encode( md5( $body, true ) ), $put['ContentMD5'] );
		$this->assertSame( strlen( $body ), $put['ContentLength'] );
		$this->assertSame( 'public-read', $put['ACL'] );
		$this->assertSame( 'application/pdf', $put['ContentType'] );
		$this->assertSame( $source, $uri );
	}

	public function test_file_to_object_is_sent_again_without_an_acl_when_the_bucket_has_none() : void {
		$source = $this->local( 'source.pdf', 'content' );
		$this->queue_s3(
			$this->not_found(),
			$this->s3_error( 'PutObject', 'AccessControlListNotSupported', 400 ),
			new Result( [] ),
			$this->s3_head( 7 ),
			$this->s3_streamed( 'content' )
		);

		$this->assertTrue( Storage\restore_copy( $source, self::TARGET_KEY, [ 'ACL' => 'public-read' ] ) );

		$puts = $this->s3_calls( 'PutObject' );
		$this->assertCount( 2, $puts );
		$this->assertArrayNotHasKey( 'ACL', $puts[1] );
		$this->assertArrayHasKey( 'ContentMD5', $puts[1] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_to_object_gets_the_cache_headers_s3_uploads_adds() : void {
		define( 'S3_UPLOADS_HTTP_CACHE_CONTROL', 3600 );
		define( 'S3_UPLOADS_HTTP_EXPIRES', 'Fri, 01 Jan 2100 00:00:00 GMT' );
		$source = $this->local( 'source.pdf', 'content' );
		$this->queue_s3( $this->not_found(), new Result( [] ), $this->s3_head( 7 ), $this->s3_streamed( 'content' ) );

		$this->assertTrue( Storage\restore_copy( $source, self::TARGET_KEY, [ 'ACL' => 'public-read' ] ) );

		$put = $this->s3_calls( 'PutObject' )[0];
		$this->assertSame( 'max-age=3600', $put['CacheControl'] );
		$this->assertSame( 'Fri, 01 Jan 2100 00:00:00 GMT', $put['Expires'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_text_cache_control_is_sent_as_it_is() : void {
		define( 'S3_UPLOADS_HTTP_CACHE_CONTROL', 'public, max-age=60' );
		$source = $this->local( 'source.pdf', 'content' );
		$this->queue_s3( $this->not_found(), new Result( [] ), $this->s3_head( 7 ), $this->s3_streamed( 'content' ) );

		Storage\restore_copy( $source, self::TARGET_KEY, [ 'ACL' => 'public-read' ] );

		$put = $this->s3_calls( 'PutObject' )[0];
		$this->assertSame( 'public, max-age=60', $put['CacheControl'] );
		$this->assertArrayNotHasKey( 'Expires', $put );
	}

	public function test_file_to_object_keeps_the_acl_and_checksum_whatever_the_put_filter_returns() : void {
		$source = $this->local( 'source.pdf', 'content' );
		\Brain\Monkey\Filters\expectApplied( 's3_uploads_putObject_params' )->once()->andReturnUsing(
			static fn( array $params ) : array => [
				'ACL'        => 'public-read-write',
				'GrantRead'  => 'uri="x"',
				'ContentMD5' => 'wrong',
			] + $params
		);
		\Brain\Monkey\Filters\expectApplied( 'hm_media_pii_cleaner_s3_acl_params' )->once()->andReturnUsing( static fn( array $params ) : array => $params );
		$this->queue_s3( $this->not_found(), new Result( [] ), $this->s3_head( 7 ), $this->s3_streamed( 'content' ) );

		$this->assertTrue( Storage\restore_copy( $source, self::TARGET_KEY, [ 'ACL' => 'private' ] ) );

		$put = $this->s3_calls( 'PutObject' )[0];
		$this->assertSame( 'private', $put['ACL'] );
		$this->assertArrayNotHasKey( 'GrantRead', $put );
		$this->assertSame( base64_encode( md5( 'content', true ) ), $put['ContentMD5'] );
	}

	public function test_object_to_file_is_saved_to_a_temporary_file_beside_the_destination() : void {
		$body        = 'pdf bytes';
		$destination = $this->local( 'dest.pdf' );
		$sinks       = [];
		$this->queue_s3(
			$this->s3_head( 9 ),
			$this->s3_streamed( $body ),
			static function ( $command ) use ( $body, &$sinks ) {
				$sinks[] = $command['@http']['sink'];
				file_put_contents( $command['@http']['sink'], $body );

				return new Result( [] );
			}
		);

		$this->assertTrue( Storage\restore_copy( self::SOURCE_KEY, $destination ) );

		$this->assertSame( $body, file_get_contents( $destination ) );
		$this->assertCount( 1, $sinks );
		$this->assertSame( $this->scratch, dirname( $sinks[0] ) );
		$this->assertNotSame( $destination, $sinks[0] );
		$this->assertFileDoesNotExist( $sinks[0] );
	}

	public function test_an_object_that_downloads_other_bytes_leaves_no_destination() : void {
		$destination = $this->local( 'dest.pdf' );
		$this->queue_s3(
			$this->s3_head( 9 ),
			$this->s3_streamed( 'pdf bytes' ),
			static function ( $command ) {
				file_put_contents( $command['@http']['sink'], str_repeat( "\0", 9 ) );

				return new Result( [] );
			}
		);

		$this->assertFalse( Storage\restore_copy( self::SOURCE_KEY, $destination ) );
		$this->assertFileDoesNotExist( $destination );
	}
}
