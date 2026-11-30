<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Cli;
use HM\MediaPiiCleaner\Limits;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Pdf\Rewrite\Document;
use HM\MediaPiiCleaner\Pdf\Rewrite\Policy;
use HM\MediaPiiCleaner\RenderGuard;
use HM\MediaPiiCleaner\Status;
use HM\MediaPiiCleaner\Tests\Stubs\FakeWpdb;

require_once __DIR__ . '/PdfRewriteTestCase.php';

/**
 * The budget for the largest JPEG image in a PDF.
 */
class PdfImageBudgetTest extends PdfRewriteTestCase {

	/**
	 * Post meta written during a test.
	 *
	 * @var array<string, string>
	 */
	private array $meta = [];

	protected function setUp() : void {
		parent::setUp();
		$this->meta = [];

		Functions\when( 'get_post_meta' )->alias( fn( int $id, string $key = '' ) : string => $this->meta[ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, string $value ) : void {
				$this->meta[ $key ] = $value;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( int $id, string $key ) : bool {
				unset( $this->meta[ $key ] );

				return true;
			}
		);
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'esc_html__' )->returnArg();
	}

	private function recorded_status() : string {
		return $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] ?? '';
	}

	/**
	 * A PDF with one image stream of the given length, which has the DCTDecode filter but is not a real JPEG.
	 */
	private function pdf_with_image( int $image_bytes ) : string {
		$objects    = $this->page_objects();
		$objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> /XObject << /Im0 6 0 R >> >> >>';
		$objects[6] = $this->stream_body( '/Type /XObject /Subtype /Image /Width 10 /Height 10 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode', str_repeat( 'x', $image_bytes ) );

		return $this->classic_pdf( $objects );
	}

	private function attach( string $bytes ) : string {
		$path = $this->temp_file( $bytes );
		Functions\when( 'get_attached_file' )->justReturn( $path );

		return $path;
	}

	private function limit_memory( string $limit ) : void {
		\Patchwork\redefine( 'ini_get', fn( string $name ) => 'memory_limit' === $name ? $limit : \Patchwork\relay() );
		\Patchwork\redefine( 'memory_get_usage', fn() => 0 );
	}

	public function test_policy_reports_the_longest_jpeg_image_stream() : void {
		$document = Document::open( $this->attach( $this->pdf_with_image( 5000 ) ) );

		Policy::overrides( $document, $largest );
		$this->assertSame( 5000, $largest );

		$plain = Document::open( $this->attach( $this->classic_pdf( $this->page_objects() ) ) );

		Policy::overrides( $plain, $largest );
		$this->assertSame( 0, $largest );
	}

	public function test_the_budget_counts_twice_the_largest_image_on_top_of_the_file() : void {
		$mib = 1024 * 1024;

		// 108 MiB is left at 128M with 4 MiB in use: a file of 20 MiB and four copies of a 22 MiB image make 108.
		Limits\assert_pdf_images_processable( 22 * $mib, 20 * $mib, 128 * $mib, 4 * $mib );
		Limits\assert_pdf_images_processable( 1, 1, -1, 4 * $mib );

		try {
			Limits\assert_pdf_images_processable( 22 * $mib + 1, 20 * $mib, 128 * $mib, 4 * $mib );
			$this->fail( 'A larger image should not fit.' );
		} catch ( Limits\Too_Large_Exception $e ) {
			$this->assertSame( Limits\Too_Large_Exception::CAUSE_MEMORY, $e->get_cause() );
			$this->assertStringContainsString( 'PDF has a JPEG image of 22 MiB', $e->getMessage() );
		}
	}

	public function test_a_pdf_of_many_small_images_needs_no_more_than_the_usual_copies_of_the_file() : void {
		$mib = 1024 * 1024;

		// 35.5 MiB in images of 7 MiB: three file sizes (106.5) are within the 108 MiB left, and the image bound (63.5) is lower.
		Limits\assert_pdf_images_processable( 7 * $mib, (int) ( 35.5 * $mib ), 128 * $mib, 4 * $mib );
		$this->assertTrue( true );
	}

	public function test_a_pdf_with_an_image_that_does_not_fit_is_too_large_and_untouched() : void {
		$source = $this->pdf_with_image( 2 * 1024 * 1024 );
		$path   = $this->attach( $source );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( true );

		// 24M leaves 8 MiB: the 2 MiB file passes the budget of three file sizes, but its image needs 2 + 8 MiB.
		$this->limit_memory( '24M' );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $outcome['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $this->recorded_status() );
		$this->assertStringContainsString( 'PDF has a JPEG image of 2 MiB', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		$this->assertSame( $source, file_get_contents( $path ), 'The file is not rewritten.' );
		$this->assertArrayNotHasKey( HM_MEDIA_PII_CLEANER_QUARANTINE_META, $this->meta );
	}

	public function test_the_same_pdf_is_not_refused_for_its_image_when_the_memory_is_there() : void {
		$this->attach( $this->pdf_with_image( 2 * 1024 * 1024 ) );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( false );
		$this->limit_memory( '64M' );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertNotSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $outcome['status'] );
	}
}
