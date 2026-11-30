<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Storage\Handler;
use HM\MediaPiiCleaner\Storage\S3_Uploads_Handler;
use HM\MediaPiiCleaner\Tests\Stubs\DirectoryStreamWrapper;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/Stubs/DirectoryStreamWrapper.php';

/**
 * A handler for a made-up stream wrapper scheme, whose `file_exists()` the
 * handler distrusts for paths that contain "flaky".
 */
class HmpcxHandler extends Handler {

	/**
	 * Directories this handler was asked to prepare.
	 *
	 * @var string[]
	 */
	public array $prepared = [];

	public function supports( string $path ) : bool {
		return str_starts_with( $path, 'hmpcx://' );
	}

	public function state( string $path ) : string {
		return str_contains( $path, 'flaky' ) ? 'unknown' : parent::state( $path );
	}

	public function prepare_directory( string $dir, bool $check_owner = true ) : string {
		$this->prepared[] = $dir;

		return 'ok';
	}

	public function unique_destination( string $dir, string $path ) : string {
		return $dir . '/held-' . basename( $path );
	}
}

/**
 * A handler for a made-up storage that this site can't write to.
 */
class HmpcxReadOnlyHandler extends HmpcxHandler {

	public function state( string $path ) : string {
		return 'unknown';
	}

	public function unsupported_reason( string $path ) : string {
		return 'The hmpcx storage is read-only here.';
	}
}

/**
 * Which handler `Storage\handler_for()` picks, and that the `Storage` functions
 * and quarantine use it. Each test runs in its own process so the
 * `\S3_Uploads\Plugin` class is never loaded and the quarantine directory
 * constant is set only where a test sets it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class StorageHandlerForTest extends TestCase {

	private string $scratch = '';

	protected function setUp() : void {
		parent::setUp();

		$this->scratch = sys_get_temp_dir() . '/hmpc-handlers-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->scratch . '/bucket/uploads', 0777, true );
		DirectoryStreamWrapper::register( 'hmpcx', $this->scratch . '/bucket' );
		DirectoryStreamWrapper::register( 's3', $this->scratch );
		file_put_contents( $this->scratch . '/bucket/uploads/doc.pdf', 'unsafe bytes' );
		file_put_contents( $this->scratch . '/bucket/uploads/flaky.pdf', 'unsafe bytes' );
	}

	protected function tearDown() : void {
		DirectoryStreamWrapper::unregister( 'hmpcx' );
		DirectoryStreamWrapper::unregister( 's3' );

		foreach ( glob( $this->scratch . '/bucket/*/*' ) ?: [] as $file ) {
			is_dir( $file ) ? @rmdir( $file ) : @unlink( $file );
		}

		foreach ( glob( $this->scratch . '/bucket/*' ) ?: [] as $directory ) {
			@rmdir( $directory );
		}

		@rmdir( $this->scratch . '/bucket' );
		@rmdir( $this->scratch );

		parent::tearDown();
	}

	/**
	 * Register handlers ahead of the filter's default.
	 *
	 * @param Handler[] $handlers Handlers to put first.
	 */
	private function use_handlers( array $handlers ) : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_storage_handlers' )->andReturnUsing(
			static fn( array $defaults ) : array => array_merge( $handlers, $defaults )
		);
	}

	public function test_the_default_handlers_are_s3_uploads_then_the_base_handler() : void {
		$this->assertInstanceOf( S3_Uploads_Handler::class, Storage\handler_for( 's3://bucket/uploads/doc.pdf' ) );
		$this->assertSame( Handler::class, get_class( Storage\handler_for( '/var/www/uploads/doc.pdf' ) ) );
		$this->assertSame( Handler::class, get_class( Storage\handler_for( 'hmpcx://uploads/doc.pdf' ) ) );
		$this->assertSame( Storage\handler_for( '/a.pdf' ), Storage\handler_for( 'hmpcx://b.pdf' ), 'The base handler is shared.' );
	}

	public function test_entries_that_are_not_handlers_are_ignored() : void {
		Functions\expect( '_doing_it_wrong' )->twice();
		Filters\expectApplied( 'hm_media_pii_cleaner_storage_handlers' )->andReturnUsing(
			static fn( array $defaults ) : array => array_merge( [ 'not a handler', new \stdClass() ], $defaults )
		);

		$this->assertInstanceOf( S3_Uploads_Handler::class, Storage\handler_for( 's3://bucket/uploads/doc.pdf' ) );
	}

	public function test_each_kind_of_entry_that_is_not_a_handler_is_reported_once_per_request() : void {
		Functions\expect( '_doing_it_wrong' )->times( 3 )->with( 'hm_media_pii_cleaner_storage_handlers', \Mockery::type( 'string' ), '1.0.0' );
		Filters\expectApplied( 'hm_media_pii_cleaner_storage_handlers' )->andReturnUsing(
			static fn( array $defaults ) : array => array_merge( [ 'not a handler', 'another string', new \stdClass(), 7 ], $defaults )
		);

		for ( $call = 0; $call < 3; $call++ ) {
			$this->assertInstanceOf( S3_Uploads_Handler::class, Storage\handler_for( 's3://bucket/uploads/doc.pdf' ) );
		}
	}

	public function test_a_filter_result_that_is_not_an_array_leaves_the_defaults_in_place_and_is_reported_once() : void {
		Functions\expect( '_doing_it_wrong' )->once()->with( 'hm_media_pii_cleaner_storage_handlers', \Mockery::type( 'string' ), '1.0.0' );
		Filters\expectApplied( 'hm_media_pii_cleaner_storage_handlers' )->andReturn( 'nothing' );

		$this->assertInstanceOf( S3_Uploads_Handler::class, Storage\handler_for( 's3://bucket/uploads/doc.pdf' ) );
		$this->assertInstanceOf( S3_Uploads_Handler::class, Storage\handler_for( 's3://bucket/uploads/other.pdf' ) );
	}

	public function test_the_first_handler_that_supports_the_path_wins() : void {
		$first  = new HmpcxHandler();
		$second = new HmpcxHandler();
		$this->use_handlers( [ $first, $second ] );

		$this->assertSame( $first, Storage\handler_for( 'hmpcx://uploads/doc.pdf' ) );
	}

	public function test_a_handler_ahead_of_the_default_can_claim_an_s3_path() : void {
		$claims_all = new class() extends Handler {};
		$this->use_handlers( [ $claims_all ] );

		$this->assertSame( $claims_all, Storage\handler_for( 's3://bucket/uploads/doc.pdf' ) );
		$this->assertFalse( Storage\is_unsupported_s3_path( 's3://bucket/uploads/doc.pdf' ) );
		$this->assertSame( 'present', Storage\state( 's3://bucket/uploads/doc.pdf' ) );
	}

	public function test_a_custom_handler_is_used_for_state_write_and_delete() : void {
		$this->use_handlers( [ new HmpcxHandler() ] );

		$this->assertSame( 'present', Storage\state( 'hmpcx://uploads/doc.pdf' ) );
		$this->assertSame( 'missing', Storage\state( 'hmpcx://uploads/absent.pdf' ) );
		$this->assertSame( 'unknown', Storage\state( 'hmpcx://uploads/flaky.pdf' ) );
		$this->assertSame( 12, Storage\size( 'hmpcx://uploads/doc.pdf' ) );

		$this->assertTrue( Storage\write( 'hmpcx://uploads/doc.pdf', 'sanitized' ) );
		$this->assertSame( 'sanitized', file_get_contents( $this->scratch . '/bucket/uploads/doc.pdf' ) );
		$this->assertSame( [ 'hmpcx://uploads/doc.pdf' ], Files\take_replaced_paths() );

		$this->assertTrue( Storage\delete( 'hmpcx://uploads/doc.pdf' ) );
		$this->assertFileDoesNotExist( $this->scratch . '/bucket/uploads/doc.pdf' );
	}

	public function test_quarantine_uses_the_directory_handler_to_prepare_and_name_files() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', 'hmpcx://private' );

		$handler = new HmpcxHandler();
		$this->use_handlers( [ $handler ] );

		$local = $this->scratch . '/doc.pdf';
		file_put_contents( $local, 'unsafe bytes' );

		$meta = [];
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'trailingslashit' )->alias( static fn( string $path ) : string => rtrim( $path, '/' ) . '/' );
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $attachment_id, string $key, string $value ) use ( &$meta ) : void {
				$meta[ $key ] = $value;
			}
		);
		Functions\when( 'get_attached_file' )->justReturn( $local );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\expect( 'wp_mkdir_p' )->never();
		mkdir( $this->scratch . '/bucket/private/41', 0777, true );

		$result = Files\quarantine_attachment( 41 );

		$this->assertTrue( $result['ok'], $result['detail'] );
		$this->assertSame( [ 'hmpcx://private/41' ], $handler->prepared );
		$this->assertSame( 'hmpcx://private/41', $meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
		$this->assertSame( 'unsafe bytes', file_get_contents( $this->scratch . '/bucket/private/41/held-doc.pdf' ) );
		$this->assertFileDoesNotExist( $local );

		unlink( $this->scratch . '/bucket/private/41/held-doc.pdf' );
		rmdir( $this->scratch . '/bucket/private/41' );
	}

	public function test_the_base_handler_has_no_reason_to_refuse_a_path() : void {
		$this->assertSame( '', Storage\handler_for( '/var/www/uploads/doc.pdf' )->unsupported_reason( '/var/www/uploads/doc.pdf' ) );
	}

	public function test_a_handlers_reason_is_the_detail_of_a_flagged_pdf() : void {
		$this->use_handlers( [ new HmpcxReadOnlyHandler() ] );
		Functions\when( 'get_attached_file' )->justReturn( 'hmpcx://uploads/doc.pdf' );

		$outcome = Pdf\sanitize_attachment( 42, true );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $outcome['status'] );
		$this->assertSame( 'The hmpcx storage is read-only here.', $outcome['reason'] );
	}

	public function test_a_handlers_reason_ends_the_refusal_to_quarantine_into_its_directory() : void {
		define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR', 'hmpcx://private' );
		$this->use_handlers( [ new HmpcxReadOnlyHandler() ] );
		$local = $this->scratch . '/doc.pdf';
		file_put_contents( $local, 'unsafe bytes' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'trailingslashit' )->alias( static fn( string $path ) : string => rtrim( $path, '/' ) . '/' );
		Functions\when( 'get_attached_file' )->justReturn( $local );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );

		$result = Files\quarantine_attachment( 43 );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'The hmpcx storage is read-only here. Quarantine will be retried.', $result['detail'] );
		$this->assertFileExists( $local );
	}

	public function test_an_s3_path_no_handler_claims_still_fails_closed() : void {
		$this->use_handlers( [ new HmpcxHandler() ] );

		$this->assertFalse( class_exists( '\S3_Uploads\Plugin' ) );
		$this->assertTrue( Storage\is_unsupported_s3_path( 's3://bucket/uploads/doc.pdf' ) );
		$this->assertSame( 'unknown', Storage\state( 's3://bucket/uploads/doc.pdf' ) );
		$this->assertNull( Storage\size( 's3://bucket/uploads/doc.pdf' ) );
		$this->assertFalse( Storage\write( 's3://bucket/uploads/doc.pdf', 'sanitized' ) );
		$this->assertFalse( Storage\delete( 's3://bucket/uploads/doc.pdf' ) );
		$this->assertFalse( Storage\copy_private( 's3://bucket/uploads/doc.pdf', 'hmpcx://uploads/copy.pdf' ), 'A custom destination does not make an unsupported source readable.' );
		$this->assertFalse( Storage\move_private( 'hmpcx://uploads/doc.pdf', 's3://bucket/uploads/moved.pdf' ) );

		$this->assertSame( 'unsafe bytes', file_get_contents( $this->scratch . '/bucket/uploads/doc.pdf' ) );
		$this->assertFileDoesNotExist( $this->scratch . '/bucket/uploads/copy.pdf' );
	}
}
