<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Pdf;

require_once __DIR__ . '/PdfRewriteTestCase.php';

/**
 * Tests for Pdf\sanitize_attachment(): rewrite, verify, and only then write.
 */
class PdfSanitizeAttachmentTest extends PdfRewriteTestCase {

	/**
	 * Recorded post meta.
	 *
	 * @var array<string, string>
	 */
	private array $meta = [];

	protected function setUp() : void {
		parent::setUp();

		$this->meta = [];
		$meta       = &$this->meta;

		Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
		Functions\when( 'get_post_meta' )->alias( static fn( int $id, string $key = '' ) : string => $meta[ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $id, string $key, string $value ) use ( &$meta ) : void {
				$meta[ $key ] = $value;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			static function ( int $id, string $key ) use ( &$meta ) : bool {
				unset( $meta[ $key ] );

				return true;
			}
		);
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( false );
	}

	private function attach( string $bytes ) : string {
		$path = $this->temp_file( $bytes );
		Functions\when( 'get_attached_file' )->justReturn( $path );

		return $path;
	}

	private function leaky_pdf() : string {
		$objects    = $this->page_objects();
		$objects[6] = '<< /Title (Kept title) /Author (INFO-AUTHOR-MARKER) >>';
		$objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> /PieceInfo << /App (PIECE-MARKER) >> >>';

		return $this->classic_pdf( $objects, [ 'trailer' => '/Info 6 0 R' ] );
	}

	public function test_a_pdf_is_rewritten_in_place_and_recorded_as_sanitized() : void {
		$path = $this->attach( $this->leaky_pdf() );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertTrue( $outcome['ok'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$written = (string) file_get_contents( $path );
		$this->assertStringNotContainsString( 'INFO-AUTHOR-MARKER', $this->everything_in( $written ) );
		$this->assertStringNotContainsString( 'PIECE-MARKER', $this->everything_in( $written ) );
		$this->assertStringContainsString( 'Kept title', $this->everything_in( $written ) );
		$this->assert_qpdf_clean( $written );
		$this->assertStringContainsString( 'Hello rewrite', $this->pdf_text( $written ) );
	}

	public function test_the_budget_before_the_rewrite_also_covers_the_output() : void {
		$path = $this->attach( $this->leaky_pdf() );

		// The memory in use grows after the first reading, as it does once the file and its output are in memory.
		$readings = 0;
		\Patchwork\redefine( 'ini_get', fn( string $name ) => 'memory_limit' === $name ? '24M' : \Patchwork\relay() );
		\Patchwork\redefine( 'memory_get_usage', static function () use ( &$readings ) : int {
			return 1 === ++$readings ? 0 : 22 * 1024 * 1024;
		} );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertTrue( $outcome['ok'], $outcome['reason'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertStringNotContainsString( 'INFO-AUTHOR-MARKER', $this->everything_in( (string) file_get_contents( $path ) ) );
	}

	private function many_objects_pdf() : string {
		$objects = $this->page_objects();

		for ( $number = 7; $number < 3007; $number++ ) {
			$objects[ $number ] = "<< /K $number >>";
		}

		return $this->classic_pdf( $objects );
	}

	public function test_a_pdf_with_too_many_objects_for_the_memory_is_too_large_and_untouched() : void {
		$source = $this->many_objects_pdf();
		$path   = $this->attach( $source );

		// 3,000 objects need about 2.1 MiB at 700 bytes each; 2 MiB is left once the reserve is taken off.
		\Patchwork\redefine( 'ini_get', fn( string $name ) => 'memory_limit' === $name ? '18M' : \Patchwork\relay() );
		\Patchwork\redefine( 'memory_get_usage', fn() => 0 );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $outcome['status'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertStringContainsString( 'PDF has 3007 objects', $this->meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] );
		$this->assertSame( $source, file_get_contents( $path ), 'The file is not rewritten.' );
	}

	public function test_a_pdf_with_many_objects_is_cleaned_when_the_memory_is_there() : void {
		$path = $this->attach( $this->many_objects_pdf() );

		\Patchwork\redefine( 'ini_get', fn( string $name ) => 'memory_limit' === $name ? '40M' : \Patchwork\relay() );
		\Patchwork\redefine( 'memory_get_usage', fn() => 0 );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertTrue( $outcome['ok'], $outcome['reason'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertNotSame( '', (string) file_get_contents( $path ) );
	}

	public function test_a_dry_run_changes_nothing() : void {
		$source = $this->leaky_pdf();
		$path   = $this->attach( $source );

		$outcome = Pdf\sanitize_attachment( 1, true );

		$this->assertTrue( $outcome['ok'] );
		$this->assertSame( $source, file_get_contents( $path ) );
		$this->assertSame( [], $this->meta );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refused_files() : array {
		$fixtures = dirname( __DIR__ ) . '/corpus/fixtures/generated/';

		return [
			'encrypted'  => [ $fixtures . 'encrypted-user.pdf', "Encrypted PDF; can't be cleaned without the password. Review and replace it manually." ],
			'signed'     => [ $fixtures . 'signed.pdf', 'Signed PDF; cleaning would invalidate the signature. Review and replace it manually.' ],
			'unreadable' => [ $fixtures . 'damaged-xref.pdf', "Couldn't read the PDF structure (bad_offset)." ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'refused_files' )]
	public function test_a_file_that_cannot_be_rewritten_is_flagged_and_left_alone( string $fixture, string $reason ) : void {
		$source = (string) file_get_contents( $fixture );
		$path   = $this->attach( $source );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertFalse( $outcome['ok'] );
		$this->assertSame( $reason, $outcome['reason'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertSame( $source, file_get_contents( $path ) );
	}

	public function test_the_reason_an_object_cannot_be_read_is_in_the_detail_of_a_flagged_file() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /AcroForm 6 0 R >>';
		$objects[6] = '<< /Fields [] >>';
		$source     = preg_replace( '/\d{10} 00000 n \n(?=trailer)/', "0000000012 00000 n \n", $this->classic_pdf( $objects ) );
		$path       = $this->attach( $source );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertFalse( $outcome['ok'] );
		$this->assertSame( "Couldn't read the PDF structure (bad_offset).", $outcome['reason'] );
		$this->assertSame( $source, file_get_contents( $path ) );
	}

	public function test_a_dynamic_xfa_form_is_flagged_and_left_alone() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /NeedsRendering true /AcroForm << /XFA [] >> >>';
		$source     = $this->classic_pdf( $objects );
		$path       = $this->attach( $source );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertFalse( $outcome['ok'] );
		$this->assertSame( "Dynamic XFA form; its content exists only in the XFA data, which can't be kept safely. Review and replace it manually.", $outcome['reason'] );
		$this->assertSame( $source, file_get_contents( $path ) );
	}

	public function test_output_that_fails_verification_is_not_written() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /Custom << /S /JavaScript /JS (HIDDEN-JS) >> >>';
		$source     = $this->classic_pdf( $objects );
		$path       = $this->attach( $source );

		$outcome = Pdf\sanitize_attachment( 1 );

		$this->assertFalse( $outcome['ok'] );
		$this->assertStringContainsString( 'JavaScript', $outcome['reason'] );
		$this->assertSame( HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $this->meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] );
		$this->assertSame( $source, file_get_contents( $path ) );
	}
}
