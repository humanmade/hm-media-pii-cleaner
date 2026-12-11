<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use HM\MediaPiiCleaner\Fields;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Pdf\Rewrite;
use HM\MediaPiiCleaner\Pdf\Rewrite\Document;
use HM\MediaPiiCleaner\Pdf\Rewrite\Policy;
use HM\MediaPiiCleaner\Pdf\Rewrite\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfStream;

require_once __DIR__ . '/PdfRewriteTestCase.php';

/**
 * Tests for what the PDF rewrite removes and what it keeps, and for the verifier that checks the result.
 */
class PdfRewritePolicyTest extends PdfRewriteTestCase {

	private function clean( string $pdf ) : string {
		$document = Document::open( $this->temp_file( $pdf ) );

		return Writer::write( $document, Policy::overrides( $document ) );
	}

	private function assert_verified( string $source, string $output ) : void {
		$result = Pdf\verify( Pdf\count_pages( Document::open( $this->temp_file( $source ) ) ), $output );

		$this->assertSame( [ 'ok' => true, 'reason' => '' ], $result );
	}

	private function xmp( string $properties ) : string {
		return '<?xpacket begin="" id="w"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF'
			. ' xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"'
			. ' xmlns:dc="http://purl.org/dc/elements/1.1/"'
			. ' xmlns:xmp="http://ns.adobe.com/xap/1.0/"'
			. ' xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/">'
			. '<rdf:Description rdf:about="">' . $properties . '</rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
	}

	/**
	 * A document with something to remove or keep of every kind.
	 *
	 * @return array<int, string> Object bodies by number.
	 */
	private function sink_objects() : array {
		$catalog = '<< /Type /Catalog /Pages 2 0 R /Metadata 20 0 R /PieceInfo << /App << /Private (CAT-PIECE) >> >>'
			. ' /OpenAction 30 0 R /AA << /WC 31 0 R >> /Names 40 0 R /AF [41 0 R] /Collection << /Type /Collection /View /D >>'
			. ' /AcroForm 50 0 R /Threads [60 0 R] /StructTreeRoot 70 0 R /MarkInfo << /Marked true >> /Lang (en-GB)'
			. ' /Outlines 80 0 R /PageLabels << /Nums [0 << /S /D >>] >>'
			. ' /OutputIntents [ << /Type /OutputIntent /S /GTS_PDFA1 /OutputConditionIdentifier (sRGB) >> ]'
			. ' /ViewerPreferences << /HideToolbar true >> >>';

		return [
			1  => $catalog,
			2  => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			3  => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R /Annots 90 0 R /PieceInfo << /App (PAGE-PIECE) >> /AA << /O 31 0 R >>'
				. ' /Resources << /Font << /F1 5 0 R >> /XObject << /Fm 25 0 R >> >> >>',
			4  => $this->stream_body( '', 'BT /F1 12 Tf 20 100 Td (Kept page text) Tj ET /Fm Do' ),
			5  => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
			20 => $this->stream_body( '/Type /Metadata /Subtype /XML /Filter /FlateDecode', gzcompress( $this->xmp( '<dc:title>Public title</dc:title><dc:creator>XMP-PRIVATE-AUTHOR</dc:creator>' ) ) ),
			25 => $this->stream_body( '/Type /XObject /Subtype /Form /BBox [0 0 10 10] /PieceInfo << /App (FORM-PIECE) >> /Metadata 26 0 R', 'q Q' ),
			26 => $this->stream_body( '/Type /Metadata /Subtype /XML', $this->xmp( '<photoshop:History>FORM-XMP-PRIVATE</photoshop:History>' ) ),
			30 => '<< /S /JavaScript /JS (OPEN-JS) >>',
			31 => '<< /S /JavaScript /JS (PAGE-AA-JS) >>',
			32 => '<< /S /JavaScript /JS (NAMES-JS) >>',
			40 => '<< /JavaScript << /Names [(a) 32 0 R] >> /EmbeddedFiles << /Names [(f.txt) 41 0 R] >> /Dests << /Names [] >> >>',
			41 => '<< /Type /Filespec /F (f.txt) /EF << /F 42 0 R >> >>',
			42 => $this->stream_body( '/Type /EmbeddedFile', 'EMBEDDED-FILE-DATA' ),
			50 => '<< /Fields [51 0 R] /XFA 52 0 R /DA (/Helv 0 Tf) >>',
			51 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (FIELD-NAME) /Rect [0 0 10 10] /A << /S /JavaScript /JS (WIDGET-JS) >> /AA << /K << /S /JavaScript /JS (WIDGET-AA-JS) >> >> >>',
			52 => $this->stream_body( '', 'XFA-DATA' ),
			60 => '<< /Type /Thread /F 61 0 R /I << /Title (THREAD-TITLE) >> >>',
			61 => '<< /N 61 0 R /V 61 0 R /P 3 0 R /R [0 0 10 10] /T 60 0 R >>',
			70 => '<< /Type /StructTreeRoot /K 71 0 R >>',
			71 => '<< /Type /StructElem /S /P /P 70 0 R /Pg 3 0 R >>',
			80 => '<< /Type /Outlines /First 81 0 R /Last 82 0 R /Count 2 >>',
			81 => '<< /Title (Scripted item) /Parent 80 0 R /Next 82 0 R /A << /S /JavaScript /JS (OUTLINE-JS) >> >>',
			82 => '<< /Title (Plain item) /Parent 80 0 R /Prev 81 0 R /Dest [3 0 R /Fit] >>',
			90 => '[91 0 R 92 0 R 93 0 R 94 0 R 51 0 R]',
			91 => '<< /Type /Annot /Subtype /Link /Rect [0 0 10 10] /A << /S /JavaScript /JS (LINK-JS) >> >>',
			92 => '<< /Type /Annot /Subtype /Link /Rect [10 10 20 20] /A << /S /URI /URI (https://example.com/kept) >> >>',
			93 => '<< /Type /Annot /Subtype /Text /Rect [20 20 30 30] /Contents (Kept note text) /T (ANNOT-AUTHOR) /M (D:20200101000000Z) >>',
			94 => '<< /Type /Annot /Subtype /FileAttachment /Rect [30 30 40 40] /FS 41 0 R /T (ATTACH-AUTHOR) >>',
			95 => '<< /Title (Public document title) /Author (INFO-AUTHOR) /Creator (INFO-CREATOR) /Producer (INFO-PRODUCER) /Subject (INFO-SUBJECT) /Keywords (INFO-KEYWORDS) /CreationDate (D:20200102030405Z) >>',
		];
	}

	private function sink_pdf() : string {
		return $this->classic_pdf( $this->sink_objects(), [ 'trailer' => '/Info 95 0 R' ] );
	}

	public function test_the_cleaned_sink_document_is_clean_and_complete() : void {
		$source = $this->sink_pdf();
		$out    = $this->clean( $source );

		$this->assert_qpdf_clean( $out );
		$this->assert_verified( $source, $out );
		$this->assertSame( $this->pdf_text( $source ), $this->pdf_text( $out ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function removed_markers() : array {
		$markers = [
			'XMP-PRIVATE-AUTHOR', 'FORM-XMP-PRIVATE', 'CAT-PIECE', 'PAGE-PIECE', 'FORM-PIECE', 'OPEN-JS', 'PAGE-AA-JS', 'NAMES-JS',
			'WIDGET-JS', 'WIDGET-AA-JS', 'LINK-JS', 'OUTLINE-JS', 'EMBEDDED-FILE-DATA', 'XFA-DATA', 'THREAD-TITLE', 'ANNOT-AUTHOR',
			'ATTACH-AUTHOR', 'INFO-AUTHOR', 'INFO-CREATOR', 'INFO-PRODUCER', 'INFO-SUBJECT', 'INFO-KEYWORDS', '/Collection',
		];

		return array_combine( $markers, array_map( static fn( string $marker ) : array => [ $marker ], $markers ) );
	}

	#[DataProvider( 'removed_markers' )]
	public function test_the_cleaned_document_no_longer_holds( string $marker ) : void {
		$source = $this->sink_pdf();

		$this->assertStringContainsString( $marker, $this->everything_in( $source ) );
		$this->assertStringNotContainsString( $marker, $this->everything_in( $this->clean( $source ) ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function kept_content() : array {
		$content = [ 'Kept note text', 'FIELD-NAME', 'Public title', 'Public document title', 'D:20200102030405Z', 'Scripted item', 'Plain item', 'https://example.com/kept', 'Kept page text', '/Dests', '/StructTreeRoot', '/MarkInfo', '/Lang (en-GB)', '/Outlines', '/PageLabels', '/OutputIntents', '/ViewerPreferences', '/Dest [' ];

		return array_combine( $content, array_map( static fn( string $item ) : array => [ $item ], $content ) );
	}

	#[DataProvider( 'kept_content' )]
	public function test_the_cleaned_document_still_holds( string $content ) : void {
		$this->assertStringContainsString( $content, $this->everything_in( $this->clean( $this->sink_pdf() ) ) );
	}

	public function test_links_form_fields_and_annotations_are_kept_without_their_scripts() : void {
		$decoded = $this->qdf( $this->clean( $this->sink_pdf() ) );

		$this->assertSame( 2, substr_count( $decoded, '/Subtype /Link' ) );
		$this->assertSame( 1, substr_count( $decoded, '/Subtype /Text' ) );
		$this->assertSame( 1, substr_count( $decoded, '/Subtype /Widget' ) );
		$this->assertSame( 0, substr_count( $decoded, '/FileAttachment' ) );
		$this->assertSame( 0, substr_count( $decoded, '/Subtype /FileAttachment' ) );
		$this->assertStringContainsString( '/AcroForm', $decoded );
		$this->assertStringNotContainsString( '/XFA', $decoded );
		$this->assertStringContainsString( '/T (FIELD-NAME)', $decoded );
	}

	public function test_the_info_dictionary_keeps_only_allowed_entries() : void {
		$out      = $this->clean( $this->sink_pdf() );
		$document = Document::open( $this->temp_file( $out ) );
		$info     = $document->resolve( $document->get_trailer()->value['Info'] );

		$this->assertInstanceOf( PdfDictionary::class, $info );
		$this->assertEqualsCanonicalizing( [ 'Title', 'CreationDate' ], array_keys( $info->value ) );
	}

	public function test_an_info_dictionary_with_nothing_allowed_is_dropped() : void {
		$objects    = $this->page_objects();
		$objects[6] = '<< /Author (INFO-AUTHOR) /Producer (INFO-PRODUCER) /Title ( ) >>';
		$out        = $this->clean( $this->classic_pdf( $objects, [ 'trailer' => '/Info 6 0 R' ] ) );

		$this->assertArrayNotHasKey( 'Info', Document::open( $this->temp_file( $out ) )->get_trailer()->value );
		$this->assertStringNotContainsString( 'INFO-', $this->everything_in( $out ) );
	}

	public function test_the_id_is_fresh() : void {
		$source = $this->classic_pdf( $this->page_objects(), [ 'trailer' => '/ID [<00112233445566778899aabbccddeeff> <00112233445566778899aabbccddeeff>]' ] );
		$id     = Document::open( $this->temp_file( $this->clean( $source ) ) )->get_trailer()->value['ID']->value[0]->value;

		$this->assertNotSame( '00112233445566778899aabbccddeeff', $id );
	}

	public function test_xmp_streams_are_replaced_by_their_filtered_form_without_a_filter() : void {
		$source   = $this->sink_pdf();
		$out      = $this->clean( $source );
		$document = Document::open( $this->temp_file( $out ) );

		$found = 0;
		foreach ( $document->reachable() as $value ) {
			if ( $value instanceof PdfStream && 'Metadata' === Document::name_of( $value->value->value['Type'] ?? null ) ) {
				++$found;
				$this->assertArrayNotHasKey( 'Filter', $value->value->value );
				$this->assertSame( $document->raw_stream( $value ), \HM\MediaPiiCleaner\XmpFilter\filter_xmp_packet( $document->raw_stream( $value ) ) );
				$this->assertStringContainsString( 'Public title', $document->raw_stream( $value ) );
			}
		}

		// The catalog's stream is kept. The form's holds nothing allowed, so it and the /Metadata entry pointing at it are gone.
		$this->assertSame( 1, $found );
		$this->assert_qpdf_clean( $out );
	}

	public function test_an_xmp_stream_that_cannot_be_read_is_removed() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /Metadata 6 0 R >>';
		$objects[6] = $this->stream_body( '/Type /Metadata /Subtype /XML', 'IMG-XMP-NOT-XML <<<' );
		$out        = $this->clean( $this->classic_pdf( $objects ) );

		$this->assertStringNotContainsString( 'IMG-XMP', $this->everything_in( $out ) );
		$this->assertStringNotContainsString( '/Metadata', $this->everything_in( $out ) );
		$this->assert_qpdf_clean( $out );
	}

	public function test_an_open_action_that_is_not_a_script_is_kept() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /OpenAction [3 0 R /Fit] >>';

		$this->assertStringContainsString( '/OpenAction', $this->everything_in( $this->clean( $this->classic_pdf( $objects ) ) ) );
	}

	public function test_an_open_action_chain_that_reaches_a_script_is_removed() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /OpenAction 6 0 R >>';
		$objects[6] = '<< /S /GoTo /D [3 0 R /Fit] /Next [7 0 R] >>';
		$objects[7] = '<< /S /URI /URI (https://example.com/) /Next 8 0 R >>';
		$objects[8] = '<< /S /JavaScript /JS (CHAINED-JS) >>';
		$out        = $this->clean( $this->classic_pdf( $objects ) );

		$this->assertStringNotContainsString( 'CHAINED-JS', $this->everything_in( $out ) );
		$this->assertStringNotContainsString( '/OpenAction', $this->everything_in( $out ) );
	}

	public function test_file_attachment_annotations_are_removed_from_direct_and_indirect_annots_arrays() : void {
		$objects    = $this->page_objects();
		$objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R /Resources << >> /Annots [6 0 R << /Type /Annot /Subtype /FileAttachment /Rect [0 0 1 1] /FS << /F (DIRECT-ATTACH) >> >> 7 0 R] >>';
		$objects[6] = '<< /Type /Annot /Subtype /FileAttachment /Rect [0 0 1 1] /FS << /F (INDIRECT-ATTACH) >> >>';
		$objects[7] = '<< /Type /Annot /Subtype /Link /Rect [0 0 1 1] /A << /S /URI /URI (https://example.com/) >> >>';
		$out        = $this->clean( $this->classic_pdf( $objects ) );
		$decoded    = $this->qdf( $out );

		$this->assertStringNotContainsString( 'ATTACH', $this->everything_in( $out ) );
		$this->assertSame( 1, substr_count( $decoded, '/Subtype /Link' ) );
		$this->assertStringNotContainsString( ' null', $decoded );
		$this->assert_qpdf_clean( $out );
	}

	public function test_a_field_name_is_not_touched_but_a_markup_annotation_author_is() : void {
		$objects    = $this->page_objects();
		$objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Resources << >> /Annots [6 0 R 7 0 R 8 0 R 9 0 R] >>';
		$objects[6] = '<< /Subtype /Widget /FT /Tx /T (KEPT-FIELD-NAME) /M (kept-field-date) /Rect [0 0 1 1] >>';
		$objects[7] = '<< /Subtype /Highlight /T (HIGHLIGHT-AUTHOR) /M (D:2020) /Contents (kept) /Rect [0 0 1 1] >>';
		$objects[8] = '<< /Type /Annot /Subtype /Stamp /T (STAMP-AUTHOR) >>';
		$objects[9] = '<< /Type /Annot /Subtype /Popup /Parent 7 0 R /Rect [0 0 1 1] /T (POPUP-AUTHOR) >>';
		$content    = $this->everything_in( $this->clean( $this->classic_pdf( $objects ) ) );

		$this->assertStringContainsString( 'KEPT-FIELD-NAME', $content );
		$this->assertStringContainsString( 'kept-field-date', $content );
		$this->assertStringNotContainsString( 'HIGHLIGHT-AUTHOR', $content );
		$this->assertStringNotContainsString( 'STAMP-AUTHOR', $content );
		$this->assertStringNotContainsString( 'POPUP-AUTHOR', $content );
	}

	public function test_a_script_hidden_where_the_policy_does_not_look_fails_verification() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /Custom << /S /JavaScript /JS (HIDDEN-JS) >> >>';
		$source     = $this->classic_pdf( $objects );

		$result = Pdf\verify( Pdf\count_pages( Document::open( $this->temp_file( $source ) ) ), $this->clean( $source ) );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'JavaScript', $result['reason'] );
	}

	/**
	 * A real 8x8 JPEG with an EXIF segment and a comment holding markers, and an ICC profile segment.
	 */
	private function jpeg_with_exif() : string {
		if ( ! function_exists( 'imagejpeg' ) ) {
			$this->markTestSkipped( 'GD is needed to make a JPEG.' );
		}

		$image = imagecreatetruecolor( 8, 8 );
		ob_start();
		imagejpeg( $image );
		$jpeg = (string) ob_get_clean();

		$segment = static fn( string $marker, string $payload ) : string => "\xFF" . $marker . pack( 'n', strlen( $payload ) + 2 ) . $payload;
		$exif    = "Exif\x00\x00MM\x00*\x00\x00\x00\x08\x00\x00\x00\x00\x00\x00PIIMARK-EXIF-Q7X";

		// Directly after the SOI, ahead of the JFIF segment GD writes.
		return substr( $jpeg, 0, 2 )
			. $segment( "\xE1", $exif )
			. $segment( "\xE2", "ICC_PROFILE\x00\x01\x01KEPT-ICC" )
			. $segment( "\xFE", 'PIIMARK-COMMENT-Q7X' )
			. substr( $jpeg, 2 );
	}

	private function image_pdf( string $image_bytes, string $filter = '/Filter /DCTDecode' ) : string {
		$objects    = $this->page_objects();
		$objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> /XObject << /Im 6 0 R >> >> >>';
		$objects[6] = $this->stream_body( '/Type /XObject /Subtype /Image /Width 1 /Height 1 /ColorSpace /DeviceGray /BitsPerComponent 8 ' . $filter, $image_bytes );

		return $this->classic_pdf( $objects );
	}

	public function test_jpeg_images_lose_their_exif_and_comments_but_keep_their_other_segments() : void {
		$jpeg   = $this->jpeg_with_exif();
		$source = $this->image_pdf( $jpeg );
		$out    = $this->clean( $source );
		$all    = $this->everything_in( $out );

		$this->assertStringContainsString( 'PIIMARK-EXIF-Q7X', $source );
		$this->assertStringNotContainsString( 'PIIMARK-EXIF-Q7X', $all );
		$this->assertStringNotContainsString( 'PIIMARK-COMMENT-Q7X', $all );
		$this->assertStringContainsString( 'KEPT-ICC', $all );
		$this->assertStringContainsString( "JFIF\x00", $all );
		$this->assert_qpdf_clean( $out );
		$this->assert_verified( $source, $out );
	}

	public function test_a_jpeg_with_another_filter_in_front_is_copied_as_stored() : void {
		$out = $this->clean( $this->image_pdf( $this->jpeg_with_exif(), '/Filter [/ASCIIHexDecode /DCTDecode]' ) );

		$this->assertStringContainsString( 'PIIMARK-EXIF-Q7X', $this->everything_in( $out ) );
	}

	public function test_a_dct_image_that_is_not_a_readable_jpeg_fails_verification() : void {
		$source = $this->image_pdf( 'not a jpeg PIIMARK-RAW-Q7X' );
		$out    = $this->clean( $source );

		$this->assertStringContainsString( 'PIIMARK-RAW-Q7X', $this->everything_in( $out ) );
		$result = Pdf\verify( Pdf\count_pages( Document::open( $this->temp_file( $source ) ) ), $out );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'JPEG', $result['reason'] );
	}

	public function test_the_verifier_rejects_a_jpeg_that_still_has_exif() : void {
		$source = $this->image_pdf( $this->jpeg_with_exif() );
		$result = Pdf\verify( Pdf\count_pages( Document::open( $this->temp_file( $source ) ) ), $source );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'JPEG', $result['reason'] );
	}

	public function test_a_pdfa_1_file_stays_classic_and_keeps_its_version() : void {
		$path   = dirname( __DIR__ ) . '/corpus/fixtures/third-party/verapdf/pdfa1a-6-8-2-2-t01-pass-a.pdf';
		$source = (string) file_get_contents( $path );
		$out    = $this->clean( $source );

		$this->assertStringStartsWith( '%PDF-1.4', $out );
		$this->assertStringNotContainsString( '/ObjStm', $out );
		$this->assertStringNotContainsString( '/XRef', $out );
		$this->assert_qpdf_clean( $out );
	}

	public function test_the_pdfa_identification_is_kept() : void {
		$path = dirname( __DIR__ ) . '/corpus/fixtures/third-party/verapdf/pdfa1a-6-8-2-2-t01-pass-a.pdf';
		$out  = $this->everything_in( $this->clean( (string) file_get_contents( $path ) ) );

		$this->assertMatchesRegularExpression( '/pdfaid:part=["\']1["\']/', $out );
		$this->assertMatchesRegularExpression( '/pdfaid:conformance=["\']A["\']/', $out );
	}

	public function test_embedded_file_streams_are_removed_wherever_they_are() : void {
		$objects    = $this->page_objects();
		$objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R /Resources << >> /Other << /Type /Filespec /F (x.bin) /EF << /F 6 0 R >> >> >>';
		$objects[6] = $this->stream_body( '/Type /EmbeddedFile', 'EF-STREAM-DATA' );
		$out        = $this->clean( $this->classic_pdf( $objects ) );

		$this->assertStringNotContainsString( 'EF-STREAM-DATA', $this->everything_in( $out ) );
		$this->assertStringNotContainsString( '/EF', $this->everything_in( $out ) );
		$this->assertStringContainsString( 'x.bin', $this->everything_in( $out ) );
	}

	public function test_rich_media_screen_and_movie_annotations_are_removed_and_the_rest_kept() : void {
		$objects    = $this->page_objects();
		$objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R /Resources << >> /Annots [6 0 R 7 0 R 8 0 R 9 0 R 10 0 R] >>';
		$objects[6] = '<< /Type /Annot /Subtype /RichMedia /Rect [0 0 1 1] /RichMediaContent << /Assets (RICH-MEDIA-DATA) >> >>';
		$objects[7] = '<< /Type /Annot /Subtype /Screen /Rect [0 0 1 1] /T (SCREEN-ANNOT) >>';
		$objects[8] = '<< /Subtype /Movie /Rect [0 0 1 1] /Movie << /F (MOVIE-DATA) >> >>';
		$objects[9] = '<< /Type /Annot /Subtype /Text /Rect [0 0 1 1] /Contents (Visible note) /Subj (Visible subject) /RC (Visible rich text) /T (NOTE-AUTHOR) >>';
		$objects[10] = '<< /Type /Annot /Subtype /Link /Rect [0 0 1 1] /A << /S /URI /URI (https://example.com/) >> >>';
		$out        = $this->clean( $this->classic_pdf( $objects ) );
		$content    = $this->everything_in( $out );

		foreach ( [ 'RICH-MEDIA-DATA', 'SCREEN-ANNOT', 'MOVIE-DATA', 'NOTE-AUTHOR' ] as $gone ) {
			$this->assertStringNotContainsString( $gone, $content );
		}
		foreach ( [ 'Visible note', 'Visible subject', 'Visible rich text', 'https://example.com/' ] as $kept ) {
			$this->assertStringContainsString( $kept, $content );
		}
		$this->assert_qpdf_clean( $out );
	}

	public function test_a_newer_pdfa_1_file_is_written_without_object_streams_and_keeps_its_version() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /Metadata 6 0 R >>';
		$objects[6] = $this->stream_body( '/Type /Metadata /Subtype /XML', '<?xpacket begin="" id="w"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:pdfaid="http://www.aiim.org/pdfa/ns/id/" xmlns:dc="http://purl.org/dc/elements/1.1/"><rdf:Description rdf:about="" pdfaid:part="1" pdfaid:conformance="B"><dc:title>Archive</dc:title></rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>' );

		$pdfa  = $this->clean( $this->classic_pdf( $objects, [ 'version' => '1.7' ] ) );
		$plain = $this->clean( $this->classic_pdf( $this->page_objects(), [ 'version' => '1.7' ] ) );

		$this->assertStringStartsWith( '%PDF-1.7', $pdfa );
		$this->assertStringNotContainsString( '/ObjStm', $pdfa );
		$this->assertStringNotContainsString( '/XRef', $pdfa );
		$this->assertStringStartsWith( '%PDF-1.7', $plain );
		$this->assertStringContainsString( '/ObjStm', $plain );
		$this->assert_qpdf_clean( $pdfa );
	}

	public function test_an_allowed_author_is_kept_in_info_and_xmp_and_verifies() : void {
		Filters\expectApplied( Fields\FILTER )->andReturnUsing(
			static function ( array $fields ) : array {
				$fields['author'] = [
					'xmp'      => [ [ 'http://purl.org/dc/elements/1.1/', 'creator', 'dc' ] ],
					'pdf_info' => [ 'Author' ],
				];

				return $fields;
			}
		);
		$source = $this->sink_pdf();
		$out    = $this->clean( $source );
		$all    = $this->everything_in( $out );

		$this->assertStringContainsString( 'INFO-AUTHOR', $all );
		$this->assertStringContainsString( 'XMP-PRIVATE-AUTHOR', $all );
		$this->assertStringNotContainsString( 'INFO-CREATOR', $all );
		$this->assert_verified( $source, $out );
	}

	public function test_classify_sorts_files() : void {
		$this->assertSame( 'ok', Rewrite\classify( $this->fixture_dir() . '/classic-xref.pdf' ) );
		$this->assertSame( 'ok', Rewrite\classify( $this->fixture_dir() . '/forms.pdf' ) );
		$this->assertSame( 'encrypted', Rewrite\classify( $this->fixture_dir() . '/encrypted-user.pdf' ) );
		$this->assertSame( 'signed', Rewrite\classify( $this->fixture_dir() . '/signed.pdf' ) );
		$this->assertSame( 'unreadable', Rewrite\classify( $this->fixture_dir() . '/damaged-xref.pdf' ) );
		$this->assertSame( 'unreadable', Rewrite\classify( sys_get_temp_dir() . '/hmpc-no-such-file.pdf' ) );
	}

	public function test_classify_gives_the_reason_a_file_is_unreadable() : void {
		$error = null;
		$this->assertSame( 'unreadable', Rewrite\classify( $this->fixture_dir() . '/damaged-xref.pdf', $error ) );
		$this->assertInstanceOf( Rewrite\Exception::class, $error );
		$this->assertSame( Rewrite\Exception::BAD_OFFSET, $error->get_reason() );

		$error = null;
		$this->assertSame( 'ok', Rewrite\classify( $this->fixture_dir() . '/classic-xref.pdf', $error ) );
		$this->assertNull( $error );
	}

	public function test_classify_document_gives_the_reason_an_object_is_unreadable() : void {
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /AcroForm 6 0 R >>';
		$objects[6] = '<< /XFA [] >>';
		$pdf        = preg_replace( '/\d{10} 00000 n \n(?=trailer)/', "0000000012 00000 n \n", $this->classic_pdf( $objects ) );

		$error = null;
		$this->assertSame( 'unreadable', Rewrite\classify_document( Document::open( $this->temp_file( $pdf ) ), $error ) );
		$this->assertSame( Rewrite\Exception::BAD_OFFSET, $error->get_reason() );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function xfa_catalogs() : array {
		return [
			'needs rendering'        => [ '<< /Type /Catalog /Pages 2 0 R /NeedsRendering true >>', 'dynamic_xfa' ],
			'XFA and no fields'      => [ '<< /Type /Catalog /Pages 2 0 R /AcroForm << /XFA [] >> >>', 'dynamic_xfa' ],
			'XFA and empty fields'   => [ '<< /Type /Catalog /Pages 2 0 R /AcroForm << /XFA [] /Fields [] >> >>', 'dynamic_xfa' ],
			'XFA and fields'         => [ '<< /Type /Catalog /Pages 2 0 R /AcroForm << /XFA [] /Fields [6 0 R] >> >>', 'ok' ],
			'fields and no XFA'      => [ '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [6 0 R] >> >>', 'ok' ],
			'does not need rendering' => [ '<< /Type /Catalog /Pages 2 0 R /NeedsRendering false >>', 'ok' ],
		];
	}

	#[DataProvider( 'xfa_catalogs' )]
	public function test_only_a_dynamic_xfa_form_is_refused( string $catalog, string $expected ) : void {
		$objects    = $this->page_objects();
		$objects[1] = $catalog;
		$objects[6] = '<< /Subtype /Widget /FT /Tx /T (Name) /Rect [0 0 1 1] >>';

		$this->assertSame( $expected, Rewrite\classify( $this->temp_file( $this->classic_pdf( $objects ) ) ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function fixtures_to_clean() : array {
		$cases = [];
		foreach ( glob( dirname( __DIR__ ) . '/corpus/fixtures/generated/*.pdf' ) as $path ) {
			if ( 'ok' === ( class_exists( Document::class ) ? Rewrite\classify( $path ) : 'ok' ) ) {
				$cases[ basename( $path ) ] = [ $path ];
			}
		}

		return $cases;
	}

	#[DataProvider( 'fixtures_to_clean' )]
	public function test_every_fixture_that_can_be_cleaned_verifies( string $path ) : void {
		$source = (string) file_get_contents( $path );
		$out    = $this->clean( $source );

		$this->assert_qpdf_clean( $out );
		$this->assert_verified( $source, $out );
		$this->assertStringNotContainsString( 'PIIMARK-', $this->everything_in( $out ) );
	}

	// The verifier.

	public function test_the_verifier_rejects_what_cleaning_would_have_removed() : void {
		$source = $this->classic_pdf( $this->page_objects() );

		$cases = [
			'/PieceInfo'              => '<< /Type /Catalog /Pages 2 0 R /PieceInfo << /App (x) >> >>',
			'/XFA'                    => '<< /Type /Catalog /Pages 2 0 R /AcroForm << /XFA [] >> >>',
			'/EmbeddedFiles'          => '<< /Type /Catalog /Pages 2 0 R /Names << /EmbeddedFiles << >> >> >>',
			'/JavaScript'             => '<< /Type /Catalog /Pages 2 0 R /Names << /JavaScript << >> >> >>',
			'a JavaScript action'     => '<< /Type /Catalog /Pages 2 0 R /Z << /S /JavaScript >> >>',
			'/EF'                     => '<< /Type /Catalog /Pages 2 0 R /Z << /EF << >> >> >>',
			'/Movie annotation'       => '<< /Type /Catalog /Pages 2 0 R /Z << /Subtype /Movie /Rect [0 0 1 1] >> >>',
			'/RichMedia annotation'   => '<< /Type /Catalog /Pages 2 0 R /Z << /Type /Annot /Subtype /RichMedia >> >>',
			'/Screen annotation'      => '<< /Type /Catalog /Pages 2 0 R /Z << /Subtype /Screen /Rect [0 0 1 1] >> >>',
			'/FileAttachment annotation' => '<< /Type /Catalog /Pages 2 0 R /Z << /Subtype /FileAttachment /Rect [0 0 1 1] >> >>',
		];
		foreach ( $cases as $reason => $catalog ) {
			$objects    = $this->page_objects();
			$objects[1] = $catalog;
			$result     = Pdf\verify( Pdf\count_pages( Document::open( $this->temp_file( $source ) ) ), $this->classic_pdf( $objects ) );

			$this->assertFalse( $result['ok'], $reason );
			$this->assertStringContainsString( ltrim( $reason, '/' ), $result['reason'] );
		}
	}

	public function test_the_verifier_rejects_an_info_entry_that_is_not_allowed() : void {
		$source     = $this->classic_pdf( $this->page_objects() );
		$objects    = $this->page_objects();
		$objects[6] = '<< /Title (ok) /Author (nope) >>';

		$result = Pdf\verify( Pdf\count_pages( Document::open( $this->temp_file( $source ) ) ), $this->classic_pdf( $objects, [ 'trailer' => '/Info 6 0 R' ] ) );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'Info', $result['reason'] );
	}

	public function test_the_verifier_rejects_xmp_that_is_not_in_its_filtered_form() : void {
		$source     = $this->classic_pdf( $this->page_objects() );
		$objects    = $this->page_objects();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /Metadata 6 0 R >>';
		$objects[6] = $this->stream_body( '/Type /Metadata /Subtype /XML', $this->xmp( '<dc:creator>Someone</dc:creator>' ) );

		$result = Pdf\verify( Pdf\count_pages( Document::open( $this->temp_file( $source ) ) ), $this->classic_pdf( $objects ) );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'XMP', $result['reason'] );
	}

	public function test_the_verifier_rejects_extra_revisions_a_changed_page_count_and_unreadable_output() : void {
		$source   = $this->classic_pdf( $this->page_objects() );
		$document = Document::open( $this->temp_file( $source ) );

		$revised = $this->append_revision( $source, [ 5 => '<< /Type /Font /BaseFont /Courier >>' ], 6 );
		$this->assertStringContainsString( 'revision', Pdf\verify( Pdf\count_pages( $document ), $revised )['reason'] );

		$objects    = $this->page_objects();
		$objects[2] = '<< /Type /Pages /Kids [3 0 R 3 0 R 6 0 R] /Count 2 >>';
		$objects[6] = $objects[3];
		$this->assertStringContainsString( 'Page count', Pdf\verify( Pdf\count_pages( $document ), $this->classic_pdf( $objects ) )['reason'] );

		$objects    = $this->page_objects();
		$objects[2] = '<< /Type /Pages /Kids [2 0 R 3 0 R] /Count 1 >>';
		$this->assertStringContainsString( 'loops', Pdf\verify( Pdf\count_pages( $document ), $this->classic_pdf( $objects ) )['reason'] );

		$this->assertStringContainsString( 'read back', Pdf\verify( Pdf\count_pages( $document ), 'not a pdf' )['reason'] );
		$this->assertStringContainsString( 'read back', Pdf\verify( Pdf\count_pages( $document ), '' )['reason'] );
	}
}
