<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Pdf\Rewrite\Document;
use HM\MediaPiiCleaner\Pdf\Rewrite\Exception;
use HM\MediaPiiCleaner\Pdf\Rewrite\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfString;

require_once __DIR__ . '/PdfRewriteTestCase.php';

/**
 * Tests for the PDF rewrite writer: reachability, renumbering, stream copying, structure kept, overrides.
 */
class PdfRewriteWriterTest extends PdfRewriteTestCase {

	private function rewrite( string $pdf, array $overrides = [] ) : string {
		return Writer::write( Document::open( $this->temp_file( $pdf ) ), $overrides );
	}

	private function open_bytes( string $pdf ) : Document {
		return Document::open( $this->temp_file( $pdf ) );
	}

	/**
	 * Every stream in a PDF with its dictionary entries and stored bytes, by object number.
	 *
	 * @return array<int, array{0: array, 1: string}>
	 */
	private function streams_of( string $pdf ) : array {
		$document = $this->open_bytes( $pdf );
		$streams  = [];
		foreach ( $document->get_object_numbers() as $number ) {
			$value = $document->get( $number );
			if ( $value instanceof PdfStream ) {
				$streams[ $number ] = [ $value->value->value, $document->raw_stream( $value ) ];
			}
		}

		return $streams;
	}

	/**
	 * The stream whose dictionary has a /Marker entry of that name.
	 *
	 * @return array{0: array, 1: string}
	 */
	private function marked_stream( string $pdf, string $marker ) : array {
		foreach ( $this->streams_of( $pdf ) as $stream ) {
			if ( isset( $stream[0]['Marker'] ) && $marker === $stream[0]['Marker']->value ) {
				return $stream;
			}
		}
		$this->fail( "No stream marked $marker." );
	}

	/**
	 * Whether every object of the output is accounted for: numbered 1 to N with no gaps.
	 */
	private function assert_compact( Document $document ) : void {
		$numbers = $document->get_object_numbers();
		$this->assertSame( range( 1, count( $numbers ) ), $numbers );
	}

	public function test_output_is_one_clean_revision_with_object_streams() : void {
		$out = $this->rewrite( $this->classic_pdf( $this->page_objects(), [ 'version' => '1.5' ] ) );

		$this->assertStringStartsWith( "%PDF-1.5\n", $out );
		$this->assertStringContainsString( '/Type /ObjStm', $out );
		$this->assertSame( 1, substr_count( $out, 'startxref' ) );
		$this->assertSame( 1, substr_count( $out, '%%EOF' ) );
		$this->assert_qpdf_clean( $out );
		$this->assertSame( 1, $this->page_count( $out ) );
		$this->assertStringContainsString( 'Hello rewrite', $this->pdf_text( $out ) );
		$this->assertSame( 1, $this->open_bytes( $out )->get_section_count() );
	}

	public function test_a_source_below_pdf_15_stays_classic_and_keeps_its_version() : void {
		$out = $this->rewrite( $this->classic_pdf( $this->page_objects(), [ 'version' => '1.4' ] ) );

		$this->assertStringStartsWith( "%PDF-1.4\n", $out );
		$this->assertStringNotContainsString( '/ObjStm', $out );
		$this->assertStringNotContainsString( '/XRef', $out );
		$this->assertStringContainsString( "\nxref\n0 6\n", $out );
		$this->assertSame( 1, substr_count( $out, 'startxref' ) );
		$this->assert_qpdf_clean( $out );
		$this->assertStringContainsString( 'Hello rewrite', $this->pdf_text( $out ) );
		$this->assert_compact( $this->open_bytes( $out ) );
	}

	public function test_the_classic_override_keeps_a_newer_version_and_skips_object_streams() : void {
		$out = $this->rewrite( $this->classic_pdf( $this->page_objects(), [ 'version' => '1.7' ] ), [ 'classic' => true ] );

		$this->assertStringStartsWith( "%PDF-1.7\n", $out );
		$this->assertStringNotContainsString( '/ObjStm', $out );
		$this->assertStringNotContainsString( '/XRef', $out );
		$this->assert_qpdf_clean( $out );
		$this->assertSame( 5, count( $this->open_bytes( $out )->get_object_numbers() ) );
	}

	public function test_a_newer_header_version_is_kept() : void {
		$this->assertStringStartsWith( '%PDF-1.7', $this->rewrite( $this->classic_pdf( $this->page_objects(), [ 'version' => '1.7' ] ) ) );
		$this->assertStringStartsWith( '%PDF-2.0', $this->rewrite( (string) file_get_contents( $this->fixture_dir() . '/pdf20.pdf' ) ) );
	}

	public function test_objects_are_renumbered_compactly_and_unreferenced_ones_are_dropped() : void {
		$objects = [
			1  => '<< /Type /Catalog /Pages 20 0 R >>',
			20 => '<< /Type /Pages /Kids [30 0 R] /Count 1 >>',
			30 => '<< /Type /Page /Parent 20 0 R /MediaBox [0 0 200 200] /Contents 40 0 R /Resources << /Font << /F1 50 0 R >> >> >>',
			40 => $this->stream_body( '', 'BT /F1 12 Tf 20 100 Td (Kept text) Tj ET' ),
			50 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
			60 => '<< /Unreferenced (NEVER-COPIED-MARKER) >>',
			70 => $this->stream_body( '/Marker /Orphan', 'NEVER-COPIED-STREAM' ),
		];
		$source  = $this->classic_pdf( $objects );
		$out     = $this->rewrite( $source );

		$document = $this->open_bytes( $out );
		// Five reachable objects, one object stream and the cross-reference stream.
		$this->assertSame( range( 1, 7 ), $document->get_object_numbers() );
		$this->assertStringContainsString( 'NEVER-COPIED-MARKER', $source );
		$this->assertStringNotContainsString( 'NEVER-COPIED', $this->everything_in( $out ) );
		$this->assertStringContainsString( 'Kept text', $this->qdf( $out ) );
		$this->assert_qpdf_clean( $out );
	}

	public function test_superseded_revisions_are_dropped() : void {
		$source = $this->classic_pdf( $this->page_objects( 'OLD-REVISION-TEXT' ) );
		$source = $this->append_revision(
			$source,
			[ 4 => $this->stream_body( '', 'BT /F1 12 Tf 20 100 Td (NEW-REVISION-TEXT) Tj ET' ) ],
			6
		);
		$this->assertStringContainsString( 'OLD-REVISION-TEXT', $source );

		$out = $this->rewrite( $source );

		$this->assertStringContainsString( 'OLD-REVISION-TEXT', $this->everything_in( $source ) );
		$this->assertStringNotContainsString( 'OLD-REVISION-TEXT', $this->everything_in( $out ) );
		$this->assertStringContainsString( 'NEW-REVISION-TEXT', $this->everything_in( $out ) );
		$this->assertStringContainsString( 'NEW-REVISION-TEXT', $this->pdf_text( $out ) );
		$this->assertSame( 1, substr_count( $out, 'startxref' ) );
		$this->assert_qpdf_clean( $out );
	}

	public function test_every_cross_reference_form_gives_a_clean_equivalent_file() : void {
		$sources = [
			'classic'        => $this->classic_pdf( $this->page_objects() ),
			'xref stream'    => $this->xref_stream_pdf( $this->page_objects() ),
			'predictor'      => $this->xref_stream_pdf( $this->page_objects(), [], [ 'predictor' => true ] ),
			'object streams' => $this->xref_stream_pdf( $this->page_objects(), [ 1, 2, 3, 5 ] ),
			'hybrid'         => $this->hybrid_pdf( $this->page_objects(), [ 2, 3, 5 ] ),
			'junk header'    => $this->classic_pdf( $this->page_objects(), [ 'junk' => "JUNK\n" ] ),
		];

		foreach ( $sources as $name => $source ) {
			$out = $this->rewrite( $source );

			$this->assert_qpdf_clean( $out );
			$this->assertSame( 1, $this->page_count( $out ), $name );
			$this->assertStringContainsString( 'Hello rewrite', $this->pdf_text( $out ), $name );
			$this->assert_compact( $this->open_bytes( $out ) );
		}
	}

	public function test_an_indirect_length_is_written_as_a_direct_number() : void {
		$text       = 'BT /F1 12 Tf 20 100 Td (Hello rewrite) Tj ET';
		$objects    = $this->page_objects();
		$objects[4] = $this->stream_body( '', $text, '6 0 R' );
		$objects[6] = (string) strlen( $text );

		$out     = $this->rewrite( $this->classic_pdf( $objects ) );
		$streams = $this->streams_of( $out );

		$this->assert_qpdf_clean( $out );
		$this->assertStringContainsString( 'Hello rewrite', $this->pdf_text( $out ) );
		$this->assertInstanceOf( PdfNumeric::class, array_values( $streams )[0][0]['Length'] );
		// Four objects in the object stream, the content stream, the object stream and the cross-reference stream.
		$this->assertCount( 7, $this->open_bytes( $out )->get_object_numbers() );
	}

	public function test_filtered_streams_keep_their_bytes_and_filters() : void {
		$flate = gzcompress( str_repeat( 'abc', 200 ) );
		$image = "\xFF\xD8\xFF\xE0" . random_bytes( 300 ) . "\xFF\xD9";
		$lzw   = random_bytes( 64 );

		$objects    = $this->page_objects();
		$objects[6] = $this->stream_body( '/Marker /Flate /Filter /FlateDecode', $flate );
		$objects[7] = $this->stream_body( '/Marker /Image /Type /XObject /Subtype /Image /Width 1 /Height 1 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /DCTDecode', $image );
		$objects[8] = $this->stream_body( '/Marker /Lzw /Filter [/ASCII85Decode /LZWDecode] /DecodeParms [null << /EarlyChange 1 >>]', $lzw );
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /Extras [6 0 R 7 0 R 8 0 R] >>';

		$out = $this->rewrite( $this->classic_pdf( $objects ) );

		$flate_out = $this->marked_stream( $out, 'Flate' );
		$this->assertSame( $flate, $flate_out[1] );
		$this->assertSame( 'FlateDecode', $flate_out[0]['Filter']->value );
		$this->assertSame( $image, $this->marked_stream( $out, 'Image' )[1] );
		$this->assertSame( $lzw, $this->marked_stream( $out, 'Lzw' )[1] );
		$this->assertInstanceOf( PdfArray::class, $this->marked_stream( $out, 'Lzw' )[0]['Filter'] );
		$this->assertInstanceOf( PdfArray::class, $this->marked_stream( $out, 'Lzw' )[0]['DecodeParms'] );
	}

	public function test_unfiltered_streams_are_flate_compressed() : void {
		$text       = str_repeat( 'BT /F1 12 Tf 20 100 Td (Hello rewrite) Tj ET ', 200 );
		$objects    = $this->page_objects();
		$objects[4] = $this->stream_body( '/Marker /Content', $text );
		$source     = $this->classic_pdf( $objects );

		$out    = $this->rewrite( $source );
		$stream = $this->marked_stream( $out, 'Content' );

		$this->assertSame( 'FlateDecode', $stream[0]['Filter']->value );
		$this->assertSame( $text, gzuncompress( $stream[1] ) );
		$this->assertLessThan( strlen( $source ) / 3, strlen( $out ) );
		$this->assert_qpdf_clean( $out );
		$this->assertStringContainsString( 'Hello rewrite', $this->pdf_text( $out ) );
	}

	public function test_images_metadata_and_incompressible_streams_stay_as_they_are() : void {
		$pixels = str_repeat( "\x00\x01\x02\x03", 500 );
		$xmp    = '<?xpacket begin="" id="w"?><x:xmpmeta xmlns:x="adobe:ns:meta/">' . str_repeat( ' ', 400 ) . '</x:xmpmeta><?xpacket end="w"?>';
		$random = random_bytes( 8 );

		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /Metadata 8 0 R /Extras [6 0 R 7 0 R 9 0 R 10 0 R] >>';
		$objects[6] = $this->stream_body( '/Marker /Pixels /Type /XObject /Subtype /Image /Width 2000 /Height 1 /ColorSpace /DeviceGray /BitsPerComponent 8', $pixels );
		$objects[7] = $this->stream_body( '/Marker /Random', $random );
		$objects[8] = $this->stream_body( '/Type /Metadata /Subtype /XML /Marker /Xmp', $xmp );
		$objects[9] = $this->stream_body( '/Marker /External /F (data.bin)', str_repeat( 'x', 500 ) );
		$objects[10] = $this->stream_body( '/Marker /Empty', '' );

		$out = $this->rewrite( $this->classic_pdf( $objects ) );

		foreach ( [ 'Pixels' => $pixels, 'Random' => $random, 'Xmp' => $xmp, 'External' => str_repeat( 'x', 500 ), 'Empty' => '' ] as $marker => $bytes ) {
			$stream = $this->marked_stream( $out, $marker );
			$this->assertSame( $bytes, $stream[1], $marker );
			$this->assertArrayNotHasKey( 'Filter', $stream[0], $marker );
		}
	}

	public function test_the_id_is_fresh_on_every_write() : void {
		$source = $this->classic_pdf( $this->page_objects(), [ 'trailer' => '/ID [<00112233445566778899aabbccddeeff> <00112233445566778899aabbccddeeff>]' ] );

		$first  = $this->open_bytes( $this->rewrite( $source ) )->get_trailer()->value['ID']->value[0]->value;
		$second = $this->open_bytes( $this->rewrite( $source ) )->get_trailer()->value['ID']->value[0]->value;

		$this->assertSame( 32, strlen( $first ) );
		$this->assertNotSame( $first, $second );
		$this->assertNotSame( '00112233445566778899aabbccddeeff', $first );
	}

	public function test_a_rewrite_can_be_rewritten() : void {
		$once  = $this->rewrite( $this->xref_stream_pdf( $this->page_objects(), [ 1, 2, 3, 5 ] ) );
		$twice = $this->rewrite( $once );

		$this->assert_qpdf_clean( $twice );
		$this->assertStringContainsString( 'Hello rewrite', $this->pdf_text( $twice ) );
		$this->assertEquals( count( $this->open_bytes( $once )->get_object_numbers() ), count( $this->open_bytes( $twice )->get_object_numbers() ) );
	}

	public function test_non_stream_objects_go_into_object_streams_of_at_most_100() : void {
		$objects = $this->page_objects();
		$kids    = [];
		for ( $n = 6; $n < 256; $n++ ) {
			$objects[ $n ] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>';
			$kids[]        = "$n 0 R";
		}
		$objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . count( $kids ) . ' >>';
		$source     = $this->classic_pdf( $objects );

		$out      = $this->rewrite( $source );
		$document = $this->open_bytes( $out );
		$streams  = 0;
		foreach ( $document->get_object_numbers() as $number ) {
			$value = $document->get( $number );
			if ( $value instanceof PdfStream && 'ObjStm' === Document::name_of( $value->value->value['Type'] ?? null ) ) {
				$this->assertLessThanOrEqual( 100, $value->value->value['N']->value );
				++$streams;
			}
		}

		// 252 non-stream objects: catalog, pages, font and 250 pages.
		$this->assertSame( 3, $streams );
		$this->assertLessThan( strlen( $source ) / 2, strlen( $out ) );
		$this->assert_qpdf_clean( $out );
		$this->assertSame( 250, $this->page_count( $out ) );
	}

	public function test_encrypted_documents_are_refused() : void {
		foreach ( [ 'encrypted-user.pdf', 'encrypted-owner.pdf' ] as $name ) {
			try {
				Writer::write( Document::open( $this->fixture_dir() . '/' . $name ) );
				$this->fail( "$name was copied." );
			} catch ( Exception $e ) {
				$this->assertSame( Exception::ENCRYPTED, $e->get_reason() );
			}
		}
	}

	public function test_a_reachable_object_stream_is_refused() : void {
		// The object stream built for objects 2 and 3 is object 6, and the catalog points at it.
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /Bad 6 0 R >>';
		$source     = $this->xref_stream_pdf( $objects, [ 2, 3 ] );

		try {
			$this->rewrite( $source );
			$this->fail( 'The object stream was copied.' );
		} catch ( Exception $e ) {
			$this->assertSame( Exception::STRUCTURAL_LEAK, $e->get_reason() );
		}
	}

	public function test_signed_files_are_still_copied() : void {
		$document = Document::open( $this->fixture_dir() . '/signed.pdf' );
		$out      = Writer::write( $document );

		$this->assertTrue( $document->is_signed() );
		$this->assert_qpdf_clean( $out );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function copyable_fixtures() : array {
		$refused = [
			'damaged-xref.pdf',
			'encrypted-owner.pdf',
			'encrypted-user.pdf',
			'wrong-stream-length.pdf',
			'bytes-after-endstream.pdf',
		];
		$cases   = [];
		foreach ( array_merge( glob( dirname( __DIR__ ) . '/corpus/fixtures/*/*.pdf' ), glob( dirname( __DIR__ ) . '/corpus/fixtures/third-party/*/*.pdf' ) ) as $path ) {
			if ( ! in_array( basename( $path ), $refused, true ) ) {
				$cases[ basename( $path ) ] = [ $path ];
			}
		}

		return $cases;
	}

	#[DataProvider( 'copyable_fixtures' )]
	public function test_every_fixture_keeps_its_pages_and_text( string $path ) : void {
		$source = (string) file_get_contents( $path );
		$out    = $this->rewrite( $source );

		$this->assert_qpdf_clean( $out );
		$this->assertSame( $this->page_count( $source ), $this->page_count( $out ) );
		$this->assertSame( $this->pdf_text( $source ), $this->pdf_text( $out ) );
		$this->assert_compact( $this->open_bytes( $out ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refused_fixtures() : array {
		$base = dirname( __DIR__ ) . '/corpus/fixtures/';

		return [
			'damaged xref'              => [ $base . 'generated/damaged-xref.pdf', Exception::BAD_OFFSET ],
			'encrypted, owner password' => [ $base . 'generated/encrypted-owner.pdf', Exception::ENCRYPTED ],
			'encrypted, user password'  => [ $base . 'generated/encrypted-user.pdf', Exception::ENCRYPTED ],
			'wrong stream length'       => [ $base . 'harness/wrong-stream-length.pdf', Exception::BAD_STREAM ],
			'bytes after endstream'     => [ $base . 'harness/bytes-after-endstream.pdf', Exception::BAD_STREAM ],
		];
	}

	#[DataProvider( 'refused_fixtures' )]
	public function test_damaged_and_encrypted_fixtures_are_refused( string $path, string $reason ) : void {
		try {
			Writer::write( Document::open( $path ) );
			$this->fail( 'The file was copied.' );
		} catch ( Exception $e ) {
			$this->assertSame( $reason, $e->get_reason() );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function structures() : array {
		return [
			'tagged structure' => [ 'tagged.pdf', '/StructTreeRoot' ],
			'link annotations' => [ 'links.pdf', '/Subtype /Link' ],
			'bookmarks'        => [ 'outlines.pdf', '/Outlines' ],
			'form'             => [ 'forms.pdf', '/AcroForm' ],
			'page labels'      => [ 'multipage-labels.pdf', '/PageLabels' ],
		];
	}

	#[DataProvider( 'structures' )]
	public function test_document_structure_is_kept( string $file, string $needle ) : void {
		$source = (string) file_get_contents( $this->fixture_dir() . '/' . $file );
		$out    = $this->rewrite( $source );

		$before = $this->qdf( $source );
		$after  = $this->qdf( $out );

		$this->assertGreaterThan( 0, substr_count( $before, $needle ) );
		$this->assertSame( substr_count( $before, $needle ), substr_count( $after, $needle ) );
	}

	public function test_a_reference_to_an_object_recorded_at_offset_zero_is_written_as_null() : void {
		$objects    = $this->page_objects();
		$objects[3] = str_replace( '/Contents 4 0 R', '/Contents 4 0 R /Annots [6 0 R]', $objects[3] );
		$objects[6] = '<< /Type /Annot /Subtype /Text /Contents (OFFSET-ZERO-NOTE) >>';
		$source     = preg_replace( '/\d{10} 00000 n \n(?=trailer)/', "0000000000 00000 n \n", $this->classic_pdf( $objects ) );

		$out = $this->rewrite( $source );

		$this->assertStringContainsString( '/Annots [null]', $this->everything_in( $out ) );
		$this->assertStringNotContainsString( 'OFFSET-ZERO-NOTE', $this->everything_in( $out ) );
		$this->assertSame( 1, $this->page_count( $out ) );
	}

	public function test_overrides_replace_and_delete_objects() : void {
		$source = $this->classic_pdf( $this->page_objects() );

		$replaced = $this->rewrite( $source, [ 'objects' => [ 5 => PdfDictionary::create( [ 'Type' => PdfName::create( 'Font' ), 'Subtype' => PdfName::create( 'Type1' ), 'BaseFont' => PdfName::create( 'Courier' ) ] ) ] ] );
		$this->assertStringContainsString( '/BaseFont /Courier', $this->qdf( $replaced ) );
		$this->assertStringNotContainsString( 'Helvetica', $this->everything_in( $replaced ) );

		$deleted = $this->rewrite( $source, [ 'objects' => [ 5 => null ] ] );
		$content = $this->everything_in( $deleted );
		$this->assertStringContainsString( 'Helvetica', $this->everything_in( $source ) );
		$this->assertStringNotContainsString( 'Helvetica', $content );
		$this->assertSame( 0, preg_match( '/\/F1 \d+ 0 R/', $content ) );
		$this->assertCount( 6, $this->open_bytes( $deleted )->get_object_numbers() );
	}

	public function test_overrides_replace_a_stream_and_its_bytes() : void {
		$source = $this->classic_pdf( $this->page_objects() );
		$stream = PdfStream::create( PdfDictionary::create( [ 'Marker' => PdfName::create( 'Swapped' ) ] ), 'BT /F1 12 Tf 20 100 Td (Replaced text) Tj ET' );

		$out = $this->rewrite( $source, [ 'objects' => [ 4 => $stream ] ] );

		$this->assert_qpdf_clean( $out );
		$this->assertStringContainsString( 'Replaced text', $this->pdf_text( $out ) );
		$this->assertStringNotContainsString( 'Hello rewrite', $this->pdf_text( $out ) );
	}

	public function test_overrides_set_and_remove_dictionary_keys() : void {
		$objects    = $this->page_objects();
		$objects[3] = str_replace( '/MediaBox', '/CropBox [0 0 100 100] /MediaBox', $objects[3] );
		$source     = $this->classic_pdf( $objects );
		$this->assertStringContainsString( '/CropBox', $this->qdf( $source ) );

		$out = $this->rewrite(
			$source,
			[
				'keys' => [
					3 => [ 'CropBox' => null, 'UserUnit' => PdfNumeric::create( 2 ) ],
					4 => [ 'Marker' => PdfName::create( 'Tagged' ) ],
				],
			]
		);

		$this->assertStringContainsString( '/CropBox', $this->everything_in( $source ) );
		$this->assertStringNotContainsString( '/CropBox', $this->everything_in( $out ) );
		$decoded = $this->qdf( $out );
		$this->assertStringContainsString( '/UserUnit 2', $decoded );
		$this->assertStringContainsString( '/Marker /Tagged', $decoded );
		$this->assertStringContainsString( 'Hello rewrite', $this->qdf( $out ) );
	}

	public function test_overrides_control_the_info_dictionary() : void {
		$objects    = $this->page_objects();
		$objects[6] = '<< /Title (Kept title) /Author (INFO-AUTHOR-MARKER) >>';
		$source     = $this->classic_pdf( $objects, [ 'trailer' => '/Info 6 0 R' ] );

		$kept = $this->rewrite( $source );
		$this->assertStringContainsString( 'INFO-AUTHOR-MARKER', $this->qdf( $kept ) );
		$this->assertArrayHasKey( 'Info', $this->open_bytes( $kept )->get_trailer()->value );

		$this->assertStringContainsString( 'INFO-AUTHOR-MARKER', $this->everything_in( $kept ) );

		$trimmed = $this->rewrite( $source, [ 'keys' => [ 6 => [ 'Author' => null ] ] ] );
		$this->assertStringNotContainsString( 'INFO-AUTHOR-MARKER', $this->everything_in( $trimmed ) );
		$this->assertStringContainsString( 'Kept title', $this->everything_in( $trimmed ) );

		$dropped = $this->rewrite( $source, [ 'trailer' => [ 'Info' => null ] ] );
		$this->assertStringNotContainsString( 'Kept title', $this->everything_in( $dropped ) );
		$this->assertStringNotContainsString( 'INFO-AUTHOR-MARKER', $this->everything_in( $dropped ) );
		$this->assertArrayNotHasKey( 'Info', $this->open_bytes( $dropped )->get_trailer()->value );

		$added = $this->rewrite( $this->classic_pdf( $this->page_objects() ), [ 'trailer' => [ 'Info' => PdfDictionary::create( [ 'Title' => PdfString::create( 'New title' ) ] ) ] ] );
		$this->assertStringContainsString( 'New title', $this->qdf( $added ) );
		$this->assert_qpdf_clean( $added );
	}

	public function test_key_overrides_on_something_without_a_dictionary_are_rejected() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /Extras 6 0 R >>';
		$objects[6] = '[1 2 3]';

		$this->expectException( \InvalidArgumentException::class );

		$this->rewrite( $this->classic_pdf( $objects ), [ 'keys' => [ 6 => [ 'Key' => PdfNumeric::create( 1 ) ] ] ] );
	}

	public function test_an_encrypted_file_with_its_catalog_in_an_object_stream_is_refused() : void {
		$source = str_replace( '/Type /XRef', '/Type /XRef /Encrypt 5 0 R', $this->xref_stream_pdf( $this->page_objects(), [ 1, 2, 3, 5 ] ) );
		// Object streams of an encrypted file hold ciphertext, so make the zlib data unreadable.
		$source = preg_replace_callback( '/(\/Type \/ObjStm[^\n]*\nstream\n)(..)/s', fn( $m ) => $m[1] . 'zz', $source );

		$document = $this->open_bytes( $source );
		$this->assertTrue( $document->is_encrypted() );

		try {
			Writer::write( $document );
			$this->fail( 'The file was copied.' );
		} catch ( Exception $e ) {
			$this->assertSame( Exception::ENCRYPTED, $e->get_reason() );
		}
	}

	public function test_unknown_overrides_are_rejected() : void {
		$this->expectException( \InvalidArgumentException::class );

		$this->rewrite( $this->classic_pdf( $this->page_objects() ), [ 'object' => [] ] );
	}
}
