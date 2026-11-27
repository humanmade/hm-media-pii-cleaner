<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Dispatcher;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Limits;

/**
 * The `hm_media_pii_cleaner_mime_types` filter: which content types are processed.
 */
class MimeTypesFilterTest extends TestCase {

	private function only_pdf() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_mime_types' )->andReturn( [ 'application/pdf' ] );
	}

	public function test_every_covered_type_is_enabled_by_default() : void {
		$enabled = Limits\enabled_mime_types();

		$this->assertSame( Limits\covered_mime_types(), $enabled );
		$this->assertContains( 'image/jpeg', $enabled );
		$this->assertContains( 'application/pdf', $enabled );
		$this->assertContains( 'video/mp4', $enabled );
		$this->assertTrue( Limits\is_enabled_mime( 'image/svg+xml' ) );
		$this->assertFalse( Limits\is_enabled_mime( 'text/plain' ) );
	}

	public function test_filter_narrows_enabled_types() : void {
		$this->only_pdf();

		$this->assertSame( [ 'application/pdf' ], Limits\enabled_mime_types() );
	}

	public function test_unknown_and_non_string_types_are_ignored() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_mime_types' )->andReturn( [ 'application/pdf', 'text/plain', 42, null ] );

		$this->assertSame( [ 'application/pdf' ], Limits\enabled_mime_types() );
	}

	public function test_non_array_filter_result_enables_nothing() : void {
		Functions\when( 'esc_html__' )->returnArg();
		Functions\expect( '_doing_it_wrong' )->once()->with( 'hm_media_pii_cleaner_mime_types', \Mockery::type( 'string' ), \Mockery::type( 'string' ) );
		Filters\expectApplied( 'hm_media_pii_cleaner_mime_types' )->andReturn( 'application/pdf' );

		$this->assertSame( [], Limits\enabled_mime_types() );
	}

	public function test_dispatcher_leaves_a_disabled_type_untouched() : void {
		$this->only_pdf();
		$metadata = [ 'image_meta' => [ 'camera' => 'Secret camera' ], 'sizes' => [] ];
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/jpeg' );
		Functions\expect( 'update_post_meta' )->never();

		$this->assertSame( $metadata, Dispatcher\sanitize_images_before_ewww( $metadata, 123 ) );
		$this->assertSame( $metadata, Dispatcher\sanitize_and_verify( $metadata, 123 ) );
	}

	public function test_upload_prefilter_applies_limits_only_to_enabled_types() : void {
		$this->only_pdf();
		$path = tempnam( sys_get_temp_dir(), 'hm-mime-test-' );
		file_put_contents( $path, 'not a pdf' );
		$gif = [ 'name' => 'huge.gif', 'tmp_name' => $path, 'type' => 'image/gif', 'size' => HM_MEDIA_PII_CLEANER_MAX_IMAGE_BYTES + 1 ];
		$pdf = [ 'name' => 'doc.pdf', 'tmp_name' => $path, 'type' => 'application/pdf', 'size' => 9 ];

		try {
			$this->assertSame( $gif, Dispatcher\reject_unsafe_upload( $gif ) );
			$this->assertArrayHasKey( 'error', Dispatcher\reject_unsafe_upload( $pdf ) );
		} finally {
			unlink( $path );
		}
	}

	public function test_upload_prefilter_ignores_a_disabled_pdf() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_mime_types' )->andReturn( [ 'image/gif' ] );
		$path = tempnam( sys_get_temp_dir(), 'hm-mime-test-' );
		file_put_contents( $path, 'not a pdf' );
		$pdf = [ 'name' => 'doc.pdf', 'tmp_name' => $path, 'type' => 'application/pdf', 'size' => 9 ];

		try {
			$this->assertSame( $pdf, Dispatcher\reject_unsafe_upload( $pdf ) );
		} finally {
			unlink( $path );
		}
	}

	public function test_metadata_write_filter_leaves_a_disabled_type_untouched() : void {
		$this->only_pdf();
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/jpeg' );
		$metadata = [ 'image_meta' => [ 'title' => 'Title', 'camera' => 'Secret camera' ] ];

		$this->assertSame( $metadata, Images\filter_attachment_metadata( $metadata, 77 ) );
	}

	public function test_metadata_write_filter_still_filters_an_enabled_type() : void {
		Functions\when( 'get_post_mime_type' )->justReturn( 'image/jpeg' );
		$metadata = [ 'image_meta' => [ 'title' => 'Title', 'camera' => 'Secret camera' ] ];

		$this->assertSame( [ 'title' => 'Title' ], Images\filter_attachment_metadata( $metadata, 77 )['image_meta'] );
		$this->assertSame( [ 'title' => 'Title' ], Images\filter_attachment_metadata( $metadata )['image_meta'] );
	}
}
