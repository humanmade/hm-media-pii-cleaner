<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Pdf\Rewrite\Document;
use HM\MediaPiiCleaner\Pdf\Rewrite\Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfStream;

require_once __DIR__ . '/PdfRewriteTestCase.php';

/**
 * Tests for the PDF rewrite reader: every cross-reference form, revisions, detection and refusals.
 */
class PdfRewriteDocumentTest extends PdfRewriteTestCase {

	private function open_bytes( string $pdf ) : Document {
		return Document::open( $this->temp_file( $pdf ) );
	}

	private function reason_of( string $pdf ) : string {
		try {
			$this->open_bytes( $pdf );
		} catch ( Exception $e ) {
			return $e->get_reason();
		}
		$this->fail( 'The reader accepted the file.' );
	}

	private function type_of( Document $document, int $number ) : ?string {
		$value = $document->get( $number );

		return $value instanceof PdfDictionary ? Document::name_of( $value->value['Type'] ?? null ) : null;
	}

	public function test_the_object_count_is_the_size_of_the_cross_reference_table() : void {
		$document = $this->open_bytes( $this->classic_pdf( $this->page_objects() ) );

		$this->assertSame( 6, $document->get_object_count(), 'Objects 1 to 5 and the free entry 0.' );
	}

	public function test_reads_a_classic_table() : void {
		$document = $this->open_bytes( $this->classic_pdf( $this->page_objects(), [ 'version' => '1.4' ] ) );

		$this->assertSame( '1.4', $document->get_version() );
		$this->assertSame( [ 1, 2, 3, 4, 5 ], $document->get_object_numbers() );
		$this->assertSame( 'Catalog', $this->type_of( $document, 1 ) );
		$this->assertSame( 'Font', $this->type_of( $document, 5 ) );
		$this->assertSame( 1, $document->get_trailer()->value['Root']->value );
		$this->assertFalse( $document->is_encrypted() );
		$this->assertFalse( $document->is_signed() );
		$this->assertInstanceOf( PdfNull::class, $document->get( 99 ) );
	}

	public function test_reads_a_cross_reference_stream() : void {
		$document = $this->open_bytes( $this->xref_stream_pdf( $this->page_objects() ) );

		$this->assertSame( 'Catalog', $this->type_of( $document, 1 ) );
		$this->assertSame( 'Page', $this->type_of( $document, 3 ) );
		$this->assertSame( 1, $document->get_trailer()->value['Root']->value );
	}

	public function test_reads_a_cross_reference_stream_with_png_predictor() : void {
		$document = $this->open_bytes( $this->xref_stream_pdf( $this->page_objects(), [], [ 'predictor' => true ] ) );

		$this->assertSame( [ 1, 2, 3, 4, 5, 6 ], $document->get_object_numbers() );
		$this->assertSame( 'Pages', $this->type_of( $document, 2 ) );
		$this->assertSame( 'Font', $this->type_of( $document, 5 ) );
	}

	public function test_reads_objects_from_an_object_stream() : void {
		$document = $this->open_bytes( $this->xref_stream_pdf( $this->page_objects(), [ 1, 2, 3, 5 ] ) );

		$this->assertSame( 'Catalog', $this->type_of( $document, 1 ) );
		$this->assertSame( 'Pages', $this->type_of( $document, 2 ) );
		$this->assertSame( 'Page', $this->type_of( $document, 3 ) );
		$this->assertSame( 'Font', $this->type_of( $document, 5 ) );
		$this->assertInstanceOf( PdfStream::class, $document->get( 4 ) );
		$this->assertSame( 0, $document->generation( 3 ) );
	}

	public function test_reads_a_hybrid_file() : void {
		$document = $this->open_bytes( $this->hybrid_pdf( $this->page_objects(), [ 2, 3, 5 ] ) );

		$this->assertSame( 'Catalog', $this->type_of( $document, 1 ) );
		$this->assertSame( 'Pages', $this->type_of( $document, 2 ) );
		$this->assertSame( 'Page', $this->type_of( $document, 3 ) );
		$this->assertSame( 'Font', $this->type_of( $document, 5 ) );
	}

	public function test_object_stream_that_cannot_be_decoded_is_refused() : void {
		$pdf = $this->xref_stream_pdf( $this->page_objects(), [ 2, 3 ] );
		// Break the object stream's zlib data without changing its length.
		$pdf      = preg_replace_callback(
			'/(\/Type \/ObjStm[^\n]*\nstream\n)(..)/s',
			fn( $m ) => $m[1] . 'zz',
			$pdf
		);
		$document = $this->open_bytes( $pdf );

		try {
			$document->get( 2 );
			$this->fail( 'The object stream was decoded.' );
		} catch ( Exception $e ) {
			$this->assertSame( Exception::OBJECT_STREAM, $e->get_reason() );
		}
	}

	public function test_an_object_stream_member_may_end_with_endobj() : void {
		$objects = $this->page_objects();
		foreach ( [ 1, 2, 3, 5 ] as $number ) {
			$objects[ $number ] .= "\nendobj";
		}
		$document = $this->open_bytes( $this->xref_stream_pdf( $objects, [ 1, 2, 3, 5 ] ) );

		$this->assertSame( 'Catalog', $this->type_of( $document, 1 ) );
		$this->assertSame( 'Pages', $this->type_of( $document, 2 ) );
		$this->assertSame( 'Page', $this->type_of( $document, 3 ) );
		$this->assertSame( 'Font', $this->type_of( $document, 5 ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function malformed_object_stream_endings() : array {
		return [
			'two endobj keywords'     => [ "\nendobj\nendobj" ],
			'a value after endobj'    => [ "\nendobj\n42" ],
			'a keyword other than endobj' => [ "\nendstream" ],
			'a second value'          => [ "\n<< /Extra true >>" ],
		];
	}

	#[DataProvider( 'malformed_object_stream_endings' )]
	public function test_an_object_stream_member_with_anything_else_after_the_value_is_refused( string $ending ) : void {
		$objects    = $this->page_objects();
		$objects[5] .= $ending;
		$document   = $this->open_bytes( $this->xref_stream_pdf( $objects, [ 1, 2, 3, 5 ] ) );

		try {
			$document->get( 5 );
			$this->fail( 'The object stream member was accepted.' );
		} catch ( Exception $e ) {
			$this->assertSame( Exception::OBJECT_STREAM, $e->get_reason() );
		}
	}

	public function test_a_table_entry_in_use_at_offset_zero_is_a_free_object() : void {
		$objects    = $this->page_objects();
		$objects[6] = '<< /Marker (unreferenced) >>';
		$pdf        = preg_replace( '/\d{10} 00000 n \n(?=trailer)/', "0000000000 00000 n \n", $this->classic_pdf( $objects ) );
		$document   = $this->open_bytes( $pdf );

		$this->assertFalse( $document->has( 6 ) );
		$this->assertSame( 0, $document->generation( 6 ) );
		$this->assertSame( [ 1, 2, 3, 4, 5 ], $document->get_object_numbers() );
		$this->assertInstanceOf( PdfNull::class, $document->get( 6 ) );
		$this->assertSame( 'Catalog', $this->type_of( $document, 1 ) );
	}

	public function test_a_table_entry_at_offset_zero_is_free_whatever_precedes_the_header() : void {
		$objects    = $this->page_objects();
		$objects[6] = '<< /Marker (unreferenced) >>';
		$pdf        = preg_replace( '/\d{10} 00000 n \n(?=trailer)/', "0000000000 00000 n \n", $this->classic_pdf( $objects, [ 'junk' => 'JUNK-BEFORE-HEADER' . "\n" ] ) );
		$document   = $this->open_bytes( $pdf );

		$this->assertFalse( $document->has( 6 ) );
		$this->assertInstanceOf( PdfNull::class, $document->get( 6 ) );
		$this->assertSame( 'Catalog', $this->type_of( $document, 1 ) );
	}

	public function test_a_table_entry_in_use_at_offset_zero_is_not_filled_in_by_the_hybrid_stream() : void {
		$pdf    = $this->hybrid_pdf( $this->page_objects(), [ 2, 3, 5 ] );
		$table  = strrpos( $pdf, "\nxref\n" );
		$lines  = explode( "\n", substr( $pdf, $table ) );
		$lines[ 3 + 5 ] = '0000000000 00000 n ';
		$pdf    = substr( $pdf, 0, $table ) . implode( "\n", $lines );

		$document = $this->open_bytes( $pdf );

		$this->assertFalse( $document->has( 5 ) );
		$this->assertInstanceOf( PdfNull::class, $document->get( 5 ) );
		$this->assertSame( 'Page', $this->type_of( $document, 3 ) );
		$this->assertNotContains( 5, $document->get_object_numbers() );
	}

	public function test_a_cross_reference_stream_entry_in_use_at_offset_zero_is_a_free_object() : void {
		$objects    = $this->page_objects();
		$objects[6] = '<< /Marker (unreferenced) >>';
		$document   = $this->open_bytes( $this->xref_stream_pdf( $objects, [], [ 'zero_offset' => [ 6 ] ] ) );

		$this->assertFalse( $document->has( 6 ) );
		$this->assertInstanceOf( PdfNull::class, $document->get( 6 ) );
		$this->assertSame( 'Catalog', $this->type_of( $document, 1 ) );
	}

	public function test_a_reference_to_an_object_at_offset_zero_resolves_to_null() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /Names 6 0 R >>';
		$objects[6] = '<< /Marker (referenced) >>';
		$pdf        = preg_replace( '/\d{10} 00000 n \n(?=trailer)/', "0000000000 00000 n \n", $this->classic_pdf( $objects ) );
		$document   = $this->open_bytes( $pdf );

		$this->assertInstanceOf( PdfNull::class, $document->resolve( $document->get( 1 )->value['Names'] ) );
	}

	public function test_an_offset_that_is_not_zero_must_still_point_at_its_object() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /Names 6 0 R >>';
		$objects[6] = '<< /Marker (misplaced) >>';
		$pdf        = preg_replace( '/\d{10} 00000 n \n(?=trailer)/', "0000000012 00000 n \n", $this->classic_pdf( $objects ) );
		$document   = $this->open_bytes( $pdf );

		try {
			$document->get( 6 );
			$this->fail( 'The misplaced object was read.' );
		} catch ( Exception $e ) {
			$this->assertSame( Exception::BAD_OFFSET, $e->get_reason() );
		}
	}

	public function test_newest_revision_wins_and_freed_objects_are_hidden() : void {
		$old = $this->classic_pdf( $this->page_objects( 'Old text' ) + [ 6 => '<< /Marker (older) >>' ] );
		$new = $this->append_revision( $old, [ 5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>', 6 => null ], 7 );

		$document = $this->open_bytes( $new );

		$this->assertSame( '/Courier', '/' . $document->get( 5 )->value['BaseFont']->value );
		$this->assertFalse( $document->has( 6 ) );
		$this->assertInstanceOf( PdfNull::class, $document->get( 6 ) );
		$this->assertSame( 'Catalog', $this->type_of( $document, 1 ) );
	}

	public function test_follows_a_chain_of_three_revisions() : void {
		$pdf = $this->classic_pdf( $this->page_objects() );
		$pdf = $this->append_revision( $pdf, [ 5 => '<< /Type /Font /BaseFont /First >>' ], 6 );
		$pdf = $this->append_revision( $pdf, [ 5 => '<< /Type /Font /BaseFont /Second >>' ], 6 );

		$document = $this->open_bytes( $pdf );

		$this->assertSame( 'Second', $document->get( 5 )->value['BaseFont']->value );
		$this->assertSame( 'Pages', $this->type_of( $document, 2 ) );
	}

	public function test_the_trailer_is_the_newest_revisions_alone() : void {
		$objects    = $this->page_objects();
		$objects[6] = '<< /Title (Old info) >>';
		$source     = $this->classic_pdf( $objects, [ 'trailer' => '/Info 6 0 R' ] );
		$source     = $this->append_revision( $source, [ 5 => '<< /Type /Font /BaseFont /Courier >>' ], 7 );

		$this->assertArrayNotHasKey( 'Info', $this->open_bytes( $source )->get_trailer()->value );

		// qpdf reads the newest trailer alone as well.
		$this->require_tool( 'qpdf' );
		$result = $this->run_command( [ 'qpdf', '--show-object=trailer', $this->temp_file( $source ) ] );
		$this->assertStringNotContainsString( '/Info', $result['stdout'] );
	}

	public function test_a_freed_object_one_hides_the_older_catalog() : void {
		$pdf = $this->classic_pdf( $this->page_objects() );
		preg_match_all( '/startxref\s+(\d+)\s+%%EOF/', $pdf, $matches );
		$xref = strlen( $pdf );
		$pdf .= "xref\n1 1\n0000000000 65535 f \ntrailer\n<< /Size 6 /Root 1 0 R /Prev " . end( $matches[1] ) . " >>\nstartxref\n$xref\n%%EOF\n";

		$this->assertSame( Exception::NO_ROOT, $this->reason_of( $pdf ) );
	}

	public function test_an_encrypted_file_opens_without_reading_an_object_stream() : void {
		$pdf = str_replace( '/Type /XRef', '/Type /XRef /Encrypt 5 0 R', $this->xref_stream_pdf( $this->page_objects(), [ 1, 2, 3, 5 ] ) );
		$pdf = preg_replace_callback( '/(\/Type \/ObjStm[^\n]*\nstream\n)(..)/s', fn( $m ) => $m[1] . 'zz', $pdf );

		$document = $this->open_bytes( $pdf );

		$this->assertTrue( $document->is_encrypted() );
		$this->assertSame( 1, $document->get_trailer()->value['Root']->value );
	}

	public function test_prev_cycle_is_refused() : void {
		$this->assertSame( Exception::PREV_CYCLE, $this->reason_of( $this->classic_pdf( $this->page_objects(), [ 'prev' => 'self' ] ) ) );
	}

	public function test_reads_a_linearized_file() : void {
		$document = Document::open( $this->fixture_dir() . '/linearized.pdf' );

		$this->assertSame( 'Catalog', $this->type_of( $document, $this->root_number( $document ) ) );
		$this->assertGreaterThanOrEqual( 5, count( $document->get_object_numbers() ) );
	}

	public function test_reads_a_file_with_junk_before_the_header() : void {
		$document = $this->open_bytes( $this->classic_pdf( $this->page_objects(), [ 'junk' => "JUNK-BEFORE-HEADER\n" ] ) );

		$this->assertSame( 'Page', $this->type_of( $document, 3 ) );
		$this->assertSame( 'Catalog', $this->type_of( Document::open( $this->fixture_dir() . '/junk-header.pdf' ), 1 ) );
	}

	public function test_reads_a_file_with_trailing_garbage() : void {
		$document = Document::open( $this->fixture_dir() . '/trailing-garbage.pdf' );

		$this->assertSame( 'Catalog', $this->type_of( $document, $this->root_number( $document ) ) );
	}

	public function test_uses_the_last_startxref() : void {
		$document = Document::open( dirname( __DIR__ ) . '/corpus/fixtures/harness/startxref-in-page-text.pdf' );

		$this->assertSame( 'Catalog', $this->type_of( $document, $this->root_number( $document ) ) );
	}

	public function test_reads_an_indirect_length() : void {
		$objects     = $this->page_objects();
		$objects[4]  = $this->stream_body( '', 'BT /F1 12 Tf 20 100 Td (Hello rewrite) Tj ET', '6 0 R' );
		$objects[6]  = (string) strlen( 'BT /F1 12 Tf 20 100 Td (Hello rewrite) Tj ET' );
		$document    = $this->open_bytes( $this->classic_pdf( $objects ) );
		$stream      = $document->get( 4 );

		$this->assertSame( 'BT /F1 12 Tf 20 100 Td (Hello rewrite) Tj ET', $document->raw_stream( $stream ) );
	}

	public function test_a_stream_with_the_wrong_length_is_refused() : void {
		$objects    = $this->page_objects();
		$objects[4] = $this->stream_body( '', 'BT /F1 12 Tf 20 100 Td (Hello rewrite) Tj ET', '5' );
		$document   = $this->open_bytes( $this->classic_pdf( $objects ) );

		try {
			$document->raw_stream( $document->get( 4 ) );
			$this->fail( 'The stream was read.' );
		} catch ( Exception $e ) {
			$this->assertSame( Exception::BAD_STREAM, $e->get_reason() );
		}
	}

	public function test_detects_encryption_from_the_trailer() : void {
		$document = $this->open_bytes( $this->classic_pdf( $this->page_objects(), [ 'trailer' => '/Encrypt 6 0 R' ] ) );

		$this->assertTrue( $document->is_encrypted() );

		$this->assertTrue( Document::open( $this->fixture_dir() . '/encrypted-user.pdf' )->is_encrypted() );
		$this->assertTrue( Document::open( $this->fixture_dir() . '/encrypted-owner.pdf' )->is_encrypted() );
	}

	public function test_detects_encryption_in_a_cross_reference_stream_file() : void {
		$pdf = str_replace( '/Type /XRef', '/Type /XRef /Encrypt 1 0 R', $this->xref_stream_pdf( $this->page_objects() ) );
		// Adding bytes moves nothing the reader needs: the stream is last and its /Length is unchanged.
		$document = $this->open_bytes( $pdf );

		$this->assertTrue( $document->is_encrypted() );
	}

	public function test_detects_a_signature_by_sigflags() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [] /SigFlags 3 >> >>';

		$this->assertTrue( $this->open_bytes( $this->classic_pdf( $objects ) )->is_signed() );
	}

	public function test_detects_a_signature_dictionary_by_byte_range() : void {
		$objects    = $this->page_objects();
		$objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Annots [6 0 R] >>';
		$objects[6] = '<< /Type /Annot /Subtype /Widget /FT /Sig /V 7 0 R >>';
		$objects[7] = '<< /Type /Sig /Filter /Adobe.PPKLite /ByteRange [0 10 20 30] /Contents <00> >>';

		$this->assertTrue( $this->open_bytes( $this->classic_pdf( $objects ) )->is_signed() );
		$this->assertTrue( Document::open( $this->fixture_dir() . '/signed.pdf' )->is_signed() );
	}

	public function test_an_unsigned_form_is_not_signed() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [] /SigFlags 0 >> >>';

		$this->assertFalse( $this->open_bytes( $this->classic_pdf( $objects ) )->is_signed() );
		$this->assertFalse( Document::open( $this->fixture_dir() . '/forms.pdf' )->is_signed() );
	}

	public function test_get_returns_a_fresh_object_each_time() : void {
		$document = $this->open_bytes( $this->classic_pdf( $this->page_objects() ) );

		$first = $document->get( 1 );
		unset( $first->value['Pages'] );

		$this->assertArrayHasKey( 'Pages', $document->get( 1 )->value );
	}

	public function test_refuses_a_file_that_is_not_a_pdf() : void {
		$this->assertSame( Exception::NOT_PDF, $this->reason_of( "not a pdf\n" ) );
	}

	public function test_refuses_a_file_without_startxref() : void {
		$pdf = $this->classic_pdf( $this->page_objects() );

		$this->assertSame( Exception::NO_XREF, $this->reason_of( substr( $pdf, 0, strrpos( $pdf, 'startxref' ) ) ) );
	}

	public function test_refuses_a_startxref_that_points_nowhere() : void {
		$pdf = $this->classic_pdf( $this->page_objects() );
		$pdf = preg_replace( '/startxref\n\d+/', "startxref\n3", $pdf );

		$this->assertSame( Exception::BAD_XREF, $this->reason_of( $pdf ) );
	}

	public function test_refuses_offsets_that_do_not_point_at_objects() : void {
		$this->assertSame( Exception::BAD_OFFSET, $this->reason_of( (string) file_get_contents( $this->fixture_dir() . '/damaged-xref.pdf' ) ) );
	}

	public function test_refuses_a_missing_file() : void {
		$this->expectException( Exception::class );

		Document::open( sys_get_temp_dir() . '/hmpc-rewrite-does-not-exist.pdf' );
	}

	public function test_close_releases_the_file_and_can_be_repeated() : void {
		$document = $this->open_bytes( $this->classic_pdf( $this->page_objects() ) );

		$document->close();
		$document->close();

		$this->expectException( Exception::class );
		$document->get( 1 );
	}

	public function test_bytes_that_cannot_be_written_to_the_temporary_stream_are_a_temp_space_error() : void {
		\Patchwork\redefine( 'fwrite', fn() => 0 );

		try {
			Document::from_string( $this->classic_pdf( $this->page_objects() ) );
			$this->fail( 'The short write was ignored.' );
		} catch ( Exception $e ) {
			$this->assertSame( Exception::TEMP_SPACE, $e->get_reason() );
		}
	}

	public function test_wraps_an_error_that_is_not_an_exception_as_a_parser_error() : void {
		$error   = new \InvalidArgumentException( 'Read failed.' );
		$wrapped = Exception::wrap( $error );

		$this->assertSame( Exception::PARSER_ERROR, $wrapped->get_reason() );
		$this->assertSame( 'parser_error', $wrapped->get_reason() );
		$this->assertStringContainsString( \InvalidArgumentException::class, $wrapped->getMessage() );
		$this->assertStringContainsString( 'Read failed.', $wrapped->getMessage() );
		$this->assertSame( $error, $wrapped->getPrevious() );
	}

	public function test_an_exception_passes_through_wrap_unchanged() : void {
		$exception = new Exception( Exception::BAD_OBJECT, 'Bad.' );

		$this->assertSame( $exception, Exception::wrap( $exception ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function readable_fixtures() : array {
		$cases = [];
		foreach ( glob( dirname( __DIR__ ) . '/corpus/fixtures/*/*.pdf' ) as $path ) {
			if ( 'damaged-xref.pdf' !== basename( $path ) ) {
				$cases[ basename( $path ) ] = [ $path ];
			}
		}
		foreach ( glob( dirname( __DIR__ ) . '/corpus/fixtures/third-party/*/*.pdf' ) as $path ) {
			$cases[ basename( $path ) ] = [ $path ];
		}

		return $cases;
	}

	#[DataProvider( 'readable_fixtures' )]
	public function test_opens_every_fixture_but_the_damaged_one( string $path ) : void {
		$document = Document::open( $path );

		$this->assertSame( 'Catalog', $this->type_of( $document, $this->root_number( $document ) ) );
	}

	private function root_number( Document $document ) : int {
		return $document->get_trailer()->value['Root']->value;
	}
}
