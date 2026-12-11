<?php

namespace HM\MediaPiiCleaner\Tests;

use HM\MediaPiiCleaner\Pdf\Rewrite\Document;
use setasign\Fpdi\PdfParser\Type\PdfStream;

/**
 * Builds small PDFs byte by byte, and runs qpdf and pdftotext, for the PDF rewrite tests.
 */
abstract class PdfRewriteTestCase extends TestCase {

	/**
	 * Directory of the generated corpus fixtures.
	 */
	protected function fixture_dir() : string {
		return dirname( __DIR__ ) . '/corpus/fixtures/generated';
	}

	/**
	 * Objects of a one-page document: catalog, pages, page, content stream, font.
	 *
	 * @param string $text Text the page shows.
	 * @return array<int, string> Object bodies by number.
	 */
	protected function page_objects( string $text = 'Hello rewrite' ) : array {
		return [
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
			4 => $this->stream_body( '', 'BT /F1 12 Tf 20 100 Td (' . $text . ') Tj ET' ),
			5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
		];
	}

	/**
	 * Body of a stream object.
	 *
	 * @param string $entries Extra dictionary entries.
	 * @param string $data    Stored bytes.
	 * @param string $length  What to write after /Length, by default the real length.
	 * @return string
	 */
	protected function stream_body( string $entries, string $data, ?string $length = null ) : string {
		return '<< ' . $entries . ' /Length ' . ( $length ?? strlen( $data ) ) . " >>\nstream\n" . $data . "\nendstream";
	}

	/**
	 * A PDF with a classic cross-reference table.
	 *
	 * @param array<int, string> $objects Object bodies by number.
	 * @param array              $options `version`, `trailer` (extra trailer entries), `prev` (an offset, or `self`), `junk` (bytes before the header).
	 * @return string
	 */
	protected function classic_pdf( array $objects, array $options = [] ) : string {
		$junk = $options['junk'] ?? '';
		$pdf  = $junk . '%PDF-' . ( $options['version'] ?? '1.5' ) . "\n%\xE2\xE3\xCF\xD3\n";

		$offsets = [];
		foreach ( $objects as $number => $body ) {
			$offsets[ $number ] = strlen( $pdf ) - strlen( $junk );
			$pdf               .= "$number 0 obj\n$body\nendobj\n";
		}

		$size  = max( array_keys( $objects ) ) + 1;
		$xref  = strlen( $pdf ) - strlen( $junk );
		$pdf  .= "xref\n0 $size\n0000000000 65535 f \n";
		for ( $number = 1; $number < $size; $number++ ) {
			$pdf .= isset( $offsets[ $number ] ) ? sprintf( "%010d 00000 n \n", $offsets[ $number ] ) : "0000000000 00000 f \n";
		}

		$prev = $options['prev'] ?? null;
		$prev = 'self' === $prev ? $xref : $prev;

		return $pdf . "trailer\n<< /Size $size /Root 1 0 R" . ( null === $prev ? '' : " /Prev $prev" ) . ' ' . ( $options['trailer'] ?? '' ) . " >>\nstartxref\n$xref\n%%EOF\n";
	}

	/**
	 * A PDF with a cross-reference stream, and optionally an object stream.
	 *
	 * @param array<int, string> $objects    Object bodies by number.
	 * @param int[]              $compressed Numbers of the non-stream objects to put in an object stream.
	 * @param array              $options    `predictor` (PNG Up predictor on the cross-reference stream), `hybrid` (write a classic table that points at the stream), `zero_offset` (numbers of objects to record in use at offset 0).
	 * @return string
	 */
	protected function xref_stream_pdf( array $objects, array $compressed = [], array $options = [] ) : string {
		$pdf = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";

		$container = max( array_keys( $objects ) ) + 1;
		$xref_num  = $compressed ? $container + 1 : $container;
		$entries   = [ 0 => [ 0, 0, 65535 ] ];
		$offsets   = [];

		foreach ( $objects as $number => $body ) {
			if ( in_array( $number, $compressed, true ) ) {
				continue;
			}
			$offsets[ $number ] = strlen( $pdf );
			$entries[ $number ] = [ 1, strlen( $pdf ), 0 ];
			$pdf               .= "$number 0 obj\n$body\nendobj\n";
		}

		if ( $compressed ) {
			$header = '';
			$body   = '';
			foreach ( $compressed as $index => $number ) {
				$header            .= $number . ' ' . strlen( $body ) . ' ';
				$body              .= $objects[ $number ] . "\n";
				$entries[ $number ] = [ 2, $container, $index ];
			}
			$data                = gzcompress( $header . $body );
			$offsets[ $container ] = strlen( $pdf );
			$entries[ $container ] = [ 1, strlen( $pdf ), 0 ];
			$pdf                .= "$container 0 obj\n" . $this->stream_body( '/Type /ObjStm /N ' . count( $compressed ) . ' /First ' . strlen( $header ) . ' /Filter /FlateDecode', $data ) . "\nendobj\n";
		}

		$xref_offset         = strlen( $pdf );
		$entries[ $xref_num ] = [ 1, $xref_offset, 0 ];
		foreach ( $options['zero_offset'] ?? [] as $number ) {
			$entries[ $number ][1] = 0;
		}
		ksort( $entries );

		$rows = '';
		foreach ( $entries as $row ) {
			$rows .= chr( $row[0] ) . substr( pack( 'N', $row[1] ), 1 ) . pack( 'n', $row[2] );
		}

		$extra = '';
		if ( ! empty( $options['predictor'] ) ) {
			$predicted = '';
			$previous  = str_repeat( "\x00", 6 );
			foreach ( str_split( $rows, 6 ) as $row ) {
				$predicted .= "\x02";
				for ( $i = 0; $i < 6; $i++ ) {
					$predicted .= chr( ( ord( $row[ $i ] ) - ord( $previous[ $i ] ) ) & 255 );
				}
				$previous = $row;
			}
			$rows  = $predicted;
			$extra = ' /DecodeParms << /Predictor 12 /Columns 6 >>';
		}

		$size = $xref_num + 1;
		$pdf .= "$xref_num 0 obj\n" . $this->stream_body( "/Type /XRef /Size $size /W [1 3 2] /Root 1 0 R /Filter /FlateDecode" . $extra, gzcompress( $rows ) ) . "\nendobj\n";

		return $pdf . "startxref\n$xref_offset\n%%EOF\n";
	}

	/**
	 * A hybrid-reference PDF: a classic table that lists some objects as free, and a stream that has them.
	 *
	 * @param array<int, string> $objects    Object bodies by number.
	 * @param int[]              $compressed Numbers of the objects held in an object stream.
	 * @return string
	 */
	protected function hybrid_pdf( array $objects, array $compressed ) : string {
		$pdf       = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
		$container = max( array_keys( $objects ) ) + 1;
		$stream    = $container + 1;
		$offsets   = [];

		foreach ( $objects as $number => $body ) {
			if ( ! in_array( $number, $compressed, true ) ) {
				$offsets[ $number ] = strlen( $pdf );
				$pdf               .= "$number 0 obj\n$body\nendobj\n";
			}
		}

		$header  = '';
		$content = '';
		$rows    = '';
		foreach ( $compressed as $index => $number ) {
			$header  .= $number . ' ' . strlen( $content ) . ' ';
			$content .= $objects[ $number ] . "\n";
			$rows    .= "\x02" . substr( pack( 'N', $container ), 1 ) . pack( 'n', $index );
		}
		$offsets[ $container ] = strlen( $pdf );
		$pdf                  .= "$container 0 obj\n" . $this->stream_body( '/Type /ObjStm /N ' . count( $compressed ) . ' /First ' . strlen( $header ) . ' /Filter /FlateDecode', gzcompress( $header . $content ) ) . "\nendobj\n";

		// The stream lists the compressed objects, one row each, as a run per object.
		$stream_offset = strlen( $pdf );
		$index         = [];
		foreach ( $compressed as $number ) {
			$index[] = "$number 1";
		}
		$pdf .= "$stream 0 obj\n" . $this->stream_body( '/Type /XRef /Size ' . ( $stream + 1 ) . ' /W [1 3 2] /Index [' . implode( ' ', $index ) . '] /Filter /FlateDecode', gzcompress( $rows ) ) . "\nendobj\n";

		$size  = $stream + 1;
		$xref  = strlen( $pdf );
		$pdf  .= "xref\n0 $size\n0000000000 65535 f \n";
		for ( $number = 1; $number < $size; $number++ ) {
			$pdf .= isset( $offsets[ $number ] ) ? sprintf( "%010d 00000 n \n", $offsets[ $number ] ) : "0000000000 00000 f \n";
		}

		return $pdf . "trailer\n<< /Size $size /Root 1 0 R /XRefStm $stream_offset >>\nstartxref\n$xref\n%%EOF\n";
	}

	/**
	 * Append an incremental update: new versions of some objects and a table that chains to the old one.
	 *
	 * @param string             $pdf     Classic-table PDF.
	 * @param array<int, string> $objects New bodies by number. A null body frees the object.
	 * @param int                $size    /Size of the new trailer.
	 * @return string
	 */
	protected function append_revision( string $pdf, array $objects, int $size ) : string {
		preg_match_all( '/startxref\s+(\d+)\s+%%EOF/', $pdf, $matches );
		$previous = (int) end( $matches[1] );

		$table = "xref\n";
		foreach ( $objects as $number => $body ) {
			if ( null === $body ) {
				$table .= "$number 1\n0000000000 00001 f \n";
				continue;
			}
			$offset = strlen( $pdf );
			$pdf   .= "$number 0 obj\n$body\nendobj\n";
			$table .= "$number 1\n" . sprintf( "%010d 00000 n \n", $offset );
		}

		$xref = strlen( $pdf );

		return $pdf . $table . "trailer\n<< /Size $size /Root 1 0 R /Prev $previous >>\nstartxref\n$xref\n%%EOF\n";
	}

	/**
	 * Write bytes to a temporary file that is removed when the test ends.
	 *
	 * @param string $bytes File content.
	 * @return string Path.
	 */
	protected function temp_file( string $bytes ) : string {
		$path = tempnam( sys_get_temp_dir(), 'hmpc-rewrite-' );
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->temp_files[] = $path;

		return $path;
	}

	/**
	 * Temporary files to remove in tearDown().
	 *
	 * @var string[]
	 */
	private array $temp_files = [];

	protected function tearDown() : void {
		foreach ( $this->temp_files as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path );
			}
		}
		$this->temp_files = [];
		parent::tearDown();
	}

	/**
	 * Skip the test when a command-line tool is missing, or fail if the tools are required.
	 *
	 * @param string $tool Command name.
	 */
	protected function require_tool( string $tool ) : void {
		$result = $this->run_command( [ 'sh', '-c', 'command -v ' . escapeshellarg( $tool ) ] );
		if ( 0 === $result['exit'] ) {
			return;
		}
		if ( getenv( 'HM_PII_REQUIRE_TOOLS' ) ) {
			$this->fail( "$tool is required but not on the PATH." );
		}
		$this->markTestSkipped( "$tool is not installed." );
	}

	/**
	 * Run a command without a shell.
	 *
	 * @param string[] $command Program and arguments.
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	protected function run_command( array $command ) : array {
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$stdout  = stream_get_contents( $pipes[1] );
		$stderr  = stream_get_contents( $pipes[2] );

		return [
			'exit'   => proc_close( $process ),
			'stdout' => $stdout,
			'stderr' => $stderr,
		];
	}

	/**
	 * Assert that qpdf finds no problem in a PDF.
	 *
	 * @param string $pdf Bytes.
	 */
	protected function assert_qpdf_clean( string $pdf ) : void {
		$this->require_tool( 'qpdf' );
		$result = $this->run_command( [ 'qpdf', '--check', $this->temp_file( $pdf ) ] );
		$this->assertSame( 0, $result['exit'], $result['stdout'] . $result['stderr'] );
		$this->assertStringNotContainsString( 'WARNING', $result['stdout'] . $result['stderr'] );
	}

	/**
	 * The PDF as qpdf's QDF view: objects in the open, streams inflated.
	 *
	 * @param string $pdf Bytes.
	 * @return string
	 */
	protected function qdf( string $pdf ) : string {
		$this->require_tool( 'qpdf' );
		$result = $this->run_command( [ 'qpdf', '--qdf', '--object-streams=disable', $this->temp_file( $pdf ), '-' ] );
		$this->assertContains( $result['exit'], [ 0, 3 ], $result['stderr'] );

		return $result['stdout'];
	}

	/**
	 * Every byte a PDF holds in the open: the file, and each stream inflated where it is Flate data.
	 *
	 * Object streams are streams, so objects inside them are covered. Use this for "must not be there" checks, because qpdf's
	 * QDF view leaves out unreferenced objects and so hides them from a check on the output.
	 *
	 * @param string $pdf Bytes of a PDF the reader can open.
	 * @return string
	 */
	protected function everything_in( string $pdf ) : string {
		$document = Document::open( $this->temp_file( $pdf ) );
		$content  = $pdf;
		foreach ( $document->get_object_numbers() as $number ) {
			$value = $document->get( $number );
			if ( $value instanceof PdfStream ) {
				$bytes    = $document->raw_stream( $value );
				$inflated = @gzuncompress( $bytes );
				$content .= "\n" . ( false === $inflated ? $bytes : $inflated );
			}
		}

		return $content;
	}

	/**
	 * The text of a PDF as pdftotext reads it.
	 *
	 * @param string $pdf Bytes.
	 * @return string
	 */
	protected function pdf_text( string $pdf ) : string {
		$this->require_tool( 'pdftotext' );
		$result = $this->run_command( [ 'pdftotext', '-layout', $this->temp_file( $pdf ), '-' ] );
		$this->assertSame( 0, $result['exit'], $result['stderr'] );

		return $result['stdout'];
	}

	/**
	 * Number of pages as qpdf counts them.
	 *
	 * @param string $pdf Bytes.
	 * @return int
	 */
	protected function page_count( string $pdf ) : int {
		$this->require_tool( 'qpdf' );
		$result = $this->run_command( [ 'qpdf', '--show-npages', $this->temp_file( $pdf ) ] );
		$this->assertContains( $result['exit'], [ 0, 3 ], $result['stderr'] );

		return (int) trim( $result['stdout'] );
	}
}
