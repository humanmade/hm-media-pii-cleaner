<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\DirectoryStreamWrapper;
use HM\MediaPiiCleaner\Tests\Stubs\S3Mock;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/StorageStatBackedTestCase.php';
require_once __DIR__ . '/Stubs/DirectoryStreamWrapper.php';
require_once __DIR__ . '/Stubs/S3Mock.php';

/**
 * S3 Uploads' local mode: `s3://` maps to a local directory and S3 Uploads is
 * loaded, but its S3 client is never used. Each test runs in its own process
 * because the mode is a constant.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class StorageBackendS3LocalModeTest extends StorageStatBackedTestCase {

	use S3Mock;

	protected function prepare_backend() : void {
		if ( ! defined( 'S3_UPLOADS_USE_LOCAL' ) ) {
			define( 'S3_UPLOADS_USE_LOCAL', true );
		}

		$this->set_up_s3();
		DirectoryStreamWrapper::register( 's3', $this->scratch . '/bucket' );
	}

	protected function release_backend() : void {
		DirectoryStreamWrapper::unregister( 's3' );
		$this->tear_down_s3();
	}

	protected function path( string $name ) : string {
		return 's3://bucket/' . $name;
	}

	protected function seed( string $path, string $data ) : void {
		$this->write_real_file( DirectoryStreamWrapper::map( $path ), $data );
	}

	protected function body( string $path ) : ?string {
		return $this->read_real_file( DirectoryStreamWrapper::map( $path ) );
	}

	protected function make_unreadable( string $path ) : bool {
		return $this->lock_file( DirectoryStreamWrapper::map( $path ) );
	}

	protected function tearDown() : void {
		$this->assertSame( [], $this->s3_command_names(), 'The S3 client is never used in local mode.' );
		parent::tearDown();
	}

	public function test_local_mode_is_not_client_backed() : void {
		$this->assertTrue( class_exists( '\S3_Uploads\Plugin' ) );
		$this->assertFalse( Storage\is_client_backed( $this->path( 'uploads/doc.pdf' ) ) );
	}
}
