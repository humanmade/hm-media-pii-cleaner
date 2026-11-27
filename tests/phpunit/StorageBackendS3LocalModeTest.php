<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Tests\Stubs\DirectoryStreamWrapper;
use HM\MediaPiiCleaner\Tests\Stubs\FakeS3Client;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/StorageBackendTestCase.php';
require_once __DIR__ . '/Stubs/DirectoryStreamWrapper.php';
require_once __DIR__ . '/Stubs/S3UploadsPlugin.php';

/**
 * S3 Uploads' local mode: `s3://` maps to a local directory and S3 Uploads is
 * loaded, but its S3 client is never used. Each test runs in its own process
 * because the mode is a constant.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class StorageBackendS3LocalModeTest extends StorageBackendTestCase {

	protected function prepare_backend() : void {
		if ( ! defined( 'S3_UPLOADS_USE_LOCAL' ) ) {
			define( 'S3_UPLOADS_USE_LOCAL', true );
		}

		FakeS3Client::reset();
		DirectoryStreamWrapper::register( 's3', $this->scratch . '/bucket' );
	}

	protected function release_backend() : void {
		DirectoryStreamWrapper::unregister( 's3' );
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
		$this->assertSame( [], FakeS3Client::instance()->calls, 'The S3 client is never used in local mode.' );
		parent::tearDown();
	}

	public function test_local_mode_is_not_client_backed() : void {
		$this->assertTrue( class_exists( '\S3_Uploads\Plugin' ) );
		$this->assertFalse( Storage\is_client_backed( $this->path( 'uploads/doc.pdf' ) ) );
	}
}
