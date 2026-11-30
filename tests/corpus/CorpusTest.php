<?php
/**
 * Runs the PDF sanitizer over the corpus in tests/corpus/fixtures and checks the
 * result with qpdf and exiftool. See tests/corpus/README.md.
 */

namespace HM\MediaPiiCleaner\Tests\Corpus;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Tools.php';
require_once __DIR__ . '/Metadata.php';
require_once __DIR__ . '/Structure.php';

final class CorpusTest extends TestCase {

	private const MANIFEST = __DIR__ . '/manifest.json';

	/** @var array<string, array<string, mixed>> Result rows for manifest fixtures. */
	private static array $rows = [];

	/** @var array<string, array<string, mixed>> Result rows for HM_PII_CORPUS_EXTRA files. */
	private static array $extra_rows = [];

	/** @var array<string, array<string, mixed>> Observed `expect` values, used when HM_PII_CORPUS_UPDATE is set. */
	private static array $observed = [];

	private static string $scratch = '';

	protected function setUp() : void {
		// Update mode records what the sanitizer does. The self-tests check the harness against files
		// that must fail, which update mode lets through.
		if ( '1' === getenv( 'HM_PII_CORPUS_UPDATE' ) && ! str_starts_with( $this->name(), 'test_sanitizer_handles_fixture' ) ) {
			$this->markTestSkipped( 'Self-tests are skipped in update mode.' );
		}
	}

	public static function setUpBeforeClass() : void {
		$missing = array_values( array_filter( [ 'qpdf', 'exiftool', 'pdftotext' ], static fn( string $tool ) : bool => ! Tools::has( $tool ) ) );

		if ( [] !== $missing ) {
			$message = 'The corpus tests need ' . implode( ', ', $missing ) . ' on the PATH.';
			'1' === getenv( 'HM_PII_REQUIRE_TOOLS' ) ? self::fail( $message ) : self::markTestSkipped( $message . ' Set HM_PII_REQUIRE_TOOLS=1 to make this a failure.' );
		}

		ini_set( 'memory_limit', '1G' ); // The stream scan reads each output into memory.

		self::$scratch = sys_get_temp_dir() . '/hm-pii-corpus-' . getmypid() . '-' . bin2hex( random_bytes( 3 ) );
		mkdir( self::$scratch, 0777, true );
	}

	public static function tearDownAfterClass() : void {
		if ( '' === self::$scratch ) {
			return;
		}

		self::remove_directory( self::$scratch );
		self::write_report( self::$rows, __DIR__ . '/report.md', 'Corpus fixtures' );
		self::write_report( self::$extra_rows, __DIR__ . '/report-extra.md', 'Extra files' );

		if ( '1' === getenv( 'HM_PII_CORPUS_UPDATE' ) ) {
			self::update_manifest();
		}
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function manifest_entries() : array {
		$cases = [];

		foreach ( self::load_manifest() as $entry ) {
			$cases[ $entry['file'] ] = [ $entry ];
		}

		return $cases;
	}

	/**
	 * @return array<string, array{0: ?string}>
	 */
	public static function extra_files() : array {
		$directory = getenv( 'HM_PII_CORPUS_EXTRA' );

		if ( ! $directory || ! is_dir( $directory ) ) {
			return [ 'HM_PII_CORPUS_EXTRA is not set to a directory' => [ null ] ];
		}

		$directory = realpath( $directory );
		$files     = [];
		$iterator  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $iterator as $file ) {
			if ( $file->isFile() && 'pdf' === strtolower( $file->getExtension() ) ) {
				$files[] = $file->getPathname();
			}
		}

		sort( $files );

		$cases = [];
		foreach ( $files as $file ) {
			$cases[ substr( $file, strlen( $directory ) + 1 ) ] = [ $file ];
		}

		return $cases ?: [ 'no PDF files found in HM_PII_CORPUS_EXTRA' => [ null ] ];
	}

	public function test_manifest_lists_every_fixture() : void {
		$listed = array_column( self::load_manifest(), 'file' );
		$found  = [];

		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( __DIR__ . '/fixtures', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			$relative = substr( $file->getPathname(), strlen( __DIR__ . '/fixtures/' ) );
			if ( 'pdf' === strtolower( $file->getExtension() ) && ! str_starts_with( $relative, 'harness/' ) ) {
				$found[] = $relative;
			}
		}

		sort( $listed );
		sort( $found );

		$this->assertSame( $found, $listed, 'Every fixture needs exactly one manifest entry.' );
	}

	public function test_marker_scanner_finds_every_string_form() : void {
		$marker = 'PIIMARK-AUTHOR-Q7X';
		$utf16  = mb_convert_encoding( $marker, 'UTF-16BE' );
		$forms  = [
			"/Author ($marker)",
			'/Author <' . bin2hex( $marker ) . '>',
			'/Author <' . strtoupper( bin2hex( "\xFE\xFF" . $utf16 ) ) . '>',
			"\xFE\xFF" . $utf16,
		];
		$file   = tempnam( sys_get_temp_dir(), 'hm-pii-scan-' );

		foreach ( $forms as $form ) {
			file_put_contents( $file, str_repeat( 'x', 5000000 ) . $form );
			$this->assertSame( [ $marker ], Tools::find_markers( [ $marker ], [ $file ] ) );
		}

		file_put_contents( $file, '/Author (Someone else)' );
		$this->assertSame( [], Tools::find_markers( [ $marker ], [ $file ] ) );
		unlink( $file );
	}

	public function test_harness_reports_a_leak_hidden_in_a_superseded_revision() : void {
		$markers = [ 'PIIMARK-AUTHOR-Q7X', 'PIIMARK-XMPCREATOR-Q7X' ];
		$dir     = self::$scratch . '/' . bin2hex( random_bytes( 4 ) );
		$copy    = $dir . '/superseded-revision-leak.pdf';
		$qdf     = $copy . '.qdf';

		mkdir( $dir, 0777 );
		copy( __DIR__ . '/fixtures/harness/superseded-revision-leak.pdf', $copy );
		$this->assertTrue( Tools::qdf( $copy, $qdf ), 'qpdf must be able to read the file.' );

		$this->assertSame( [], Tools::find_markers( $markers, [ $copy, $qdf ] ), 'The raw bytes and the QDF view must not show the markers.' );
		$this->assertSame( [], Tools::disallowed_tags( (array) Tools::exiftool( $copy ) ), 'exiftool must not show the markers.' );

		$failures = [];
		$row      = self::new_row( 'superseded-revision-leak.pdf' );
		$this->check_sanitized( $copy, $copy, '', $markers, [ 'features' => [] ], $row, $failures );

		foreach ( $markers as $marker ) {
			$this->assertContains( "Marker leaked into the output: $marker.", $failures );
		}
		$this->assertCount( 1, array_filter( $failures, static fn( string $failure ) : bool => str_contains( $failure, '2 revisions' ) ) );
		$this->assertCount( 1, array_filter( $failures, static fn( string $failure ) : bool => str_contains( $failure, 'more than the current document' ) ) );

		self::remove_directory( $dir );
	}

	public function test_stream_scan_finds_a_marker_behind_a_stream_keyword_in_a_string() : void {
		$file   = __DIR__ . '/fixtures/harness/stream-keyword-in-string.pdf';
		$marker = 'PIIMARK-XMPCREATOR-Q7X';

		$this->assertSame( [], Tools::find_markers( [ $marker ], [ $file ] ), 'The raw bytes must not show the marker.' );
		$this->assertSame( [ $marker ], Tools::find_markers_in_streams( [ $marker ], $file ) );
	}

	public function test_tags_outside_the_allowlist_are_found() : void {
		$tags = Tools::exiftool( __DIR__ . '/fixtures/harness/personal-fields.pdf' );

		$this->assertNotNull( $tags );
		$this->assertEqualsCanonicalizing( [ 'XMP-iptcCore:CreatorWorkEmail', 'XMP-photoshop:AuthorsPosition' ], Tools::disallowed_tags( $tags ) );

		$this->assertSame(
			[ 'PDF:Author', 'XMP-x:XMPToolkit', 'XMP-dc:Creator', 'XMP-pdfaid:Author' ],
			Tools::disallowed_tags(
				[
					'System:FileName' => 'a.pdf',
					'PDF:Title'       => 'A title',
					'PDF:Title (1)'   => 'Another title',
					'PDF:PDFVersion'  => '1.4',
					'PDF:Author'      => 'A name',
					'PDF:Subject'     => '',
					'PDF:Producer'    => [ ' ' ],
					'XMP-pdfaid:Part' => '1',
					'XMP-x:XMPToolkit' => 'A tool',
					'XMP-dc:Creator'  => [ 'A name' ],
					'XMP-dc:Copy1:Creator' => 'Another name',
					'XMP-pdfaid:Part' => '1',
					'XMP-pdfaid:Author' => 'A name',
				]
			)
		);
	}

	public function test_allowlist_covers_the_default_fields() : void {
		$groups = [
			\HM\MediaPiiCleaner\Fields\DC_NS     => 'XMP-dc',
			\HM\MediaPiiCleaner\Fields\XMP_NS    => 'XMP-xmp',
			\HM\MediaPiiCleaner\Fields\XMP_MM_NS => 'XMP-xmpMM',
		];
		$info   = [
			'Title'        => 'PDF:Title',
			'CreationDate' => 'PDF:CreateDate',
		];
		$fields = \HM\MediaPiiCleaner\Fields\default_fields();

		foreach ( \HM\MediaPiiCleaner\Fields\xmp_properties( $fields ) as [ $namespace, $local_name ] ) {
			$this->assertArrayHasKey( $groups[ $namespace ] . ':' . ucfirst( $local_name ), Tools::ALLOWED_TAGS );
		}
		foreach ( \HM\MediaPiiCleaner\Fields\pdf_info_keys( $fields ) as $key ) {
			$this->assertArrayHasKey( $info[ $key ], Tools::ALLOWED_TAGS );
		}
	}

	public function test_exiftool_problems_are_reported() : void {
		$this->assertSame( [], Tools::exiftool_problems( [ 'ExifTool:ExifToolVersion' => 13.55, 'PDF:Title' => 'A title' ] ) );
		$this->assertSame( [ 'Some other warning' ], Tools::exiftool_problems( [ 'ExifTool:Warning' => 'Some other warning' ] ) );
		$this->assertSame( [ 'A second warning' ], Tools::exiftool_problems( [ 'ExifTool:Copy1:Warning' => 'A second warning' ] ) );
		$this->assertSame( [ 'Invalid xref table' ], Tools::exiftool_problems( [ 'ExifTool:Warning' => 'Invalid xref table' ] ) );
		$this->assertSame( [ 'Unsupported Filter /RunLengthDecode' ], Tools::exiftool_problems( [ 'ExifTool:Warning' => [ 'Unsupported Filter /RunLengthDecode' ] ] ) );
		$this->assertSame( [ 'File format error' ], Tools::exiftool_problems( [ 'ExifTool:Error' => 'File format error' ] ) );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}> A harness file, and whether exiftool warns about it as it is.
	 */
	public static function exiftool_blind_spots() : array {
		return [
			'19 byte cross-reference entries' => [ 'exiftool-short-xref.pdf', true ],
			'XMP behind a run-length filter'  => [ 'exiftool-runlength-xmp.pdf', true ],
			'XMP behind a Sub predictor'      => [ 'exiftool-predictor-xmp.pdf', true ],
			'more than 100 KB of XMP'         => [ 'exiftool-large-xmp.pdf', false ],
		];
	}

	#[DataProvider( 'exiftool_blind_spots' )]
	public function test_what_exiftool_cannot_read_is_reported( string $file, bool $warns ) : void {
		$markers = [ 'PIIMARK-AUTHOR-Q7X', 'PIIMARK-XMPCREATOR-Q7X' ];
		$dir     = self::$scratch . '/' . bin2hex( random_bytes( 4 ) );
		$copy    = $dir . '/' . $file;

		mkdir( $dir, 0777 );
		copy( __DIR__ . '/fixtures/harness/' . $file, $copy );

		if ( $warns ) {
			$raw = (array) Tools::exiftool( $copy );
			$this->assertNotSame( [], Tools::exiftool_problems( $raw ), 'exiftool must warn about the file as it is.' );
			$this->assertFalse( Tools::has_marker_prefix( $raw ), 'exiftool must not show the marker in the file as it is.' );
		}

		$failures = [];
		$row      = self::new_row( $file );
		$this->check_sanitized( $copy, $copy, '', $markers, [ 'features' => [] ], $row, $failures );

		$this->assertNotSame( [], array_filter( $failures, static fn( string $failure ) : bool => str_contains( $failure, 'not an allowed field' ) ), implode( "\n", $failures ) );

		self::remove_directory( $dir );
	}

	/**
	 * @return array<string, array{0: string, 1: ?string}> A harness file, and part of the problem the metadata check must report, or null when it is clean.
	 */
	public static function metadata_files() : array {
		return [
			'only allowed properties'             => [ 'metadata-allowed-only.pdf', null ],
			'an XMP packet that is not well-formed' => [ 'metadata-malformed-xmp.pdf', 'not well-formed' ],
			'a creator in the first of two descriptions' => [ 'metadata-two-descriptions.pdf', 'purl.org/dc/elements/1.1/ creator' ],
			'a metadata stream without a subtype' => [ 'metadata-no-subtype.pdf', 'purl.org/dc/elements/1.1/ creator' ],
			'an XMP stream the catalog does not link' => [ 'metadata-unlinked-xmp.pdf', 'purl.org/dc/elements/1.1/ creator' ],
			'a stream that is XMP by its data only' => [ 'metadata-untyped-xmp.pdf', 'purl.org/dc/elements/1.1/ creator' ],
			'a borrowed pdfaid prefix'            => [ 'metadata-pdfaid-custom.pdf', 'not-the-pdfa-namespace/ Author' ],
			'a /Metadata entry that is no stream' => [ 'metadata-catalog-not-stream.pdf', 'is not an XMP stream' ],
			'untyped UTF-16 XMP with a byte order mark' => [ 'metadata-utf16-xmp.pdf', 'purl.org/dc/elements/1.1/ creator' ],
			'XMP with other prefixes'             => [ 'metadata-other-prefixes.pdf', 'purl.org/dc/elements/1.1/ creator' ],
			'rdf:value under a description'       => [ 'metadata-rdf-value.pdf', '22-rdf-syntax-ns# value' ],
			'rdf:Bag directly under a description' => [ 'metadata-rdf-bag-under-description.pdf', '22-rdf-syntax-ns# Bag' ],
			'an rdf:about with a value'           => [ 'metadata-rdf-about.pdf', '22-rdf-syntax-ns# about' ],
			'an xml:lang that is not a language tag' => [ 'metadata-bad-language.pdf', 'xml:lang that is not a language tag' ],
			'a personal key in /Info'             => [ 'exiftool-short-xref.pdf', 'value for /Author' ],
		];
	}

	#[DataProvider( 'metadata_files' )]
	public function test_the_metadata_check_judges_the_file_itself( string $file, ?string $reason ) : void {
		$dir = self::$scratch . '/' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir . '/streams', 0777, true );

		$problems = Metadata::problems( __DIR__ . '/fixtures/harness/' . $file, $dir . '/streams' );

		if ( null === $reason ) {
			$this->assertSame( [], $problems );
		} else {
			$this->assertNotSame( [], array_filter( $problems, static fn( string $problem ) : bool => str_contains( $problem, $reason ) ), implode( "\n", $problems ) );
		}

		self::remove_directory( $dir );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function structural_files() : array {
		return [
			'a string in an object stream dictionary'     => [ 'objstm-dict-string.pdf', 'A string value in the object stream' ],
			'a file identifier outside a cross-reference stream' => [ 'objstm-dict-id.pdf', 'A string value in the object stream' ],
			'a string in a cross-reference stream dictionary' => [ 'xref-stream-dict-string.pdf', 'A string value in the cross-reference stream' ],
			'a /H entry that is not a hint stream'        => [ 'linearization-hint-not-stream.pdf', 'does not point at a hint stream' ],
		];
	}

	#[DataProvider( 'structural_files' )]
	public function test_structural_dictionaries_are_checked( string $file, string $reason ) : void {
		$leftovers = Tools::leftovers( __DIR__ . '/fixtures/harness/' . $file );

		$this->assertNotSame( [], array_filter( $leftovers, static fn( string $leftover ) : bool => str_contains( $leftover, $reason ) ), implode( "\n", $leftovers ) );
	}

	/**
	 * @return array<string, array{0: string, 1: ?int}>
	 */
	public static function revision_files() : array {
		return [
			'a linearized file'                          => [ 'linearized.pdf', 1 ],
			'a linearized file with an update appended' => [ 'linearized-update.pdf', 2 ],
			'a linearized file with an update and a matching /L' => [ 'linearized-update-full-length.pdf', 2 ],
			'a stale linearization dictionary and an update' => [ 'stale-linearization-update.pdf', 2 ],
			'a forged linearization dictionary over two revisions' => [ 'forged-linearization.pdf', 2 ],
			'startxref in page text'                     => [ 'startxref-in-page-text.pdf', 1 ],
			'a stream keyword inside a string'           => [ 'stream-keyword-in-string.pdf', 2 ],
			'an old object left without a cross-reference entry' => [ 'orphaned-objects.pdf', 1 ],
			'bytes after the last %%EOF'                 => [ '../generated/trailing-garbage.pdf', null ],
		];
	}

	#[DataProvider( 'revision_files' )]
	public function test_revisions_are_counted_correctly( string $file, ?int $revisions ) : void {
		$this->assertSame( $revisions, Tools::revisions( __DIR__ . '/fixtures/harness/' . $file ) );
	}

	public function test_a_cross_reference_chain_that_cannot_be_followed_fails() : void {
		$dir  = self::$scratch . '/' . bin2hex( random_bytes( 4 ) );
		$copy = $dir . '/trailing-garbage.pdf';
		mkdir( $dir, 0777 );
		copy( __DIR__ . '/fixtures/generated/trailing-garbage.pdf', $copy );

		$row      = self::new_row( 'trailing-garbage.pdf' );
		$failures = [];
		$this->check_sanitized( $copy, $copy, '', [], [ 'features' => [] ], $row, $failures );

		$this->assertCount( 1, array_filter( $failures, static fn( string $failure ) : bool => str_contains( $failure, 'could not be followed' ) ) );

		self::remove_directory( $dir );
	}

	/**
	 * @return array<string, array{0: string, 1: ?string}> A file under fixtures/, and part of the one reason it must be reported for, or null when it is clean.
	 */
	public static function leftover_files() : array {
		return [
			'a single revision'                           => [ 'harness/startxref-in-page-text.pdf', null ],
			'a linearized file'                           => [ 'harness/linearized.pdf', null ],
			'object streams and a cross-reference stream' => [ 'generated/object-streams.pdf', null ],
			'a hybrid cross-reference table'              => [ 'generated/hybrid-xref.pdf', null ],
			'a stream length that qpdf recovers'          => [ 'harness/wrong-stream-length.pdf', null ],
			'bytes after a recovered endstream'           => [ 'harness/bytes-after-endstream.pdf', 'does not end with endobj' ],
			'a superseded revision'                       => [ 'harness/superseded-revision-leak.pdf', 'not part of the document' ],
			'an update to a linearized file'              => [ 'harness/linearized-update.pdf', 'not part of the document' ],
			'a forged linearization dictionary'           => [ 'harness/forged-linearization.pdf', 'not part of the document' ],
			'a stream keyword inside a string'            => [ 'harness/stream-keyword-in-string.pdf', 'not part of the document' ],
			'an old object left without a cross-reference entry' => [ 'harness/orphaned-objects.pdf', 'not part of the document' ],
			'an object nothing refers to'                 => [ 'harness/unreferenced-object.pdf', 'not referenced' ],
			'an old copy in an object stream'             => [ 'harness/dead-object-stream-member.pdf', 'not the one in use' ],
			'a comment inside an object'                  => [ 'harness/comment-in-object.pdf', 'comment' ],
		];
	}

	#[DataProvider( 'leftover_files' )]
	public function test_leftovers_are_reported( string $file, ?string $reason ) : void {
		$leftovers = Tools::leftovers( __DIR__ . '/fixtures/' . $file );

		if ( null === $reason ) {
			$this->assertSame( [], $leftovers );
		} else {
			$this->assertCount( 1, $leftovers );
			$this->assertStringContainsString( $reason, $leftovers[0] );
		}
	}

	public function test_a_known_broken_output_is_reported_and_must_stay_broken() : void {
		$dir  = self::$scratch . '/' . bin2hex( random_bytes( 4 ) );
		$copy = $dir . '/classic-xref.pdf';
		mkdir( $dir, 0777 );
		copy( __DIR__ . '/fixtures/generated/classic-xref.pdf', $copy );

		$known = [ 'features' => [], 'text' => [ 'A string the file does not contain' ], 'expect' => [ 'broken' => true ] ];
		$row   = self::new_row( 'classic-xref.pdf' );
		$fails = [];
		$this->check_sanitized( $copy, $copy, '', [], $known, $row, $fails );

		$this->assertSame( 'BROKEN', $row['text'] );
		$this->assertTrue( $row['broken'] );
		$this->assertSame( [], array_filter( $fails, static fn( string $failure ) : bool => str_contains( $failure, 'Text is missing' ) ) );

		$unknown = $known;
		unset( $unknown['expect'] );
		$row   = self::new_row( 'classic-xref.pdf' );
		$fails = [];
		$this->check_sanitized( $copy, $copy, '', [], $unknown, $row, $fails );
		$this->assertCount( 1, array_filter( $fails, static fn( string $failure ) : bool => str_contains( $failure, 'Text is missing' ) ) );

		$expect = [ 'outcome' => 'sanitized', 'retains' => [], 'broken' => true ];
		$this->assertSame( [], self::expectation_failures( $expect, [ 'outcome' => 'sanitized', 'retains' => [], 'broken' => true ] ) );
		$this->assertCount( 1, array_filter( self::expectation_failures( $expect, [ 'outcome' => 'sanitized', 'retains' => [], 'broken' => false ] ), static fn( string $failure ) : bool => str_contains( $failure, 'no longer broken' ) ) );

		self::remove_directory( $dir );
	}

	/**
	 * The scanners must see in the original what they are meant to find in the
	 * output, otherwise a clean result proves nothing.
	 *
	 * @param array<string, mixed> $entry Manifest entry.
	 */
	#[DataProvider( 'manifest_entries' )]
	public function test_fixture_matches_its_manifest_entry( array $entry ) : void {
		$source   = self::fixture_path( $entry );
		$password = (string) ( $entry['password'] ?? '' );
		$qdf      = self::$scratch . '/' . bin2hex( random_bytes( 4 ) ) . '.qdf';

		$this->assertTrue( Tools::qdf( $source, $qdf, $password ), 'qpdf must be able to read the original.' );

		$markers = $entry['markers'];
		$found   = Tools::leaks( $markers, $source, $qdf );
		sort( $markers );
		sort( $found );
		$this->assertSame( $markers, $found, 'Every listed marker must be in the original.' );

		$present = Tools::features( $qdf );
		foreach ( array_intersect( $entry['features'], array_keys( Tools::FEATURE_PATTERNS ) ) as $feature ) {
			$this->assertTrue( $present[ $feature ], "The original must have the $feature feature." );
		}

		unlink( $qdf );

		if ( [] !== ( $entry['text'] ?? [] ) ) {
			$text = Tools::text( $source, $password );
			$this->assertNotNull( $text, 'pdftotext must be able to read the original.' );
			foreach ( $entry['text'] as $string ) {
				$this->assertStringContainsString( trim( (string) preg_replace( '/\s+/', ' ', $string ) ), $text );
			}
		}

		$readable = [] === array_intersect( $entry['features'], [ 'encrypted', 'damaged_xref', 'junk_header', 'trailing_garbage' ] );
		// exiftool reads only the latest revision, which is clean in the incremental fixture.
		$readable = $readable && ( ! in_array( 'incremental', $entry['features'], true ) || in_array( 'signed', $entry['features'], true ) );
		$tags     = Tools::exiftool( $source );
		if ( [] !== $markers && $readable ) {
			$this->assertNotNull( $tags, 'exiftool must be able to read the original.' );
			$this->assertNotSame( [], Tools::disallowed_tags( $tags ), 'The exiftool check must find personal fields in the original.' );
			$this->assertTrue( Tools::has_marker_prefix( $tags ), 'The exiftool check must find a marker in the original.' );
		}
	}

	/**
	 * @param array<string, mixed> $entry Manifest entry.
	 */
	#[DataProvider( 'manifest_entries' )]
	public function test_sanitizer_handles_fixture( array $entry ) : void {
		$this->sanitize_and_check( $entry['file'], self::fixture_path( $entry ), $entry );
	}

	#[Group( 'extra' )]
	#[DataProvider( 'extra_files' )]
	public function test_sanitizer_handles_extra_file( ?string $path ) : void {
		if ( null === $path ) {
			$this->markTestSkipped( 'Set HM_PII_CORPUS_EXTRA to a directory of PDFs to run these.' );
		}

		$base = (string) realpath( (string) getenv( 'HM_PII_CORPUS_EXTRA' ) );
		$this->sanitize_and_check( substr( $path, strlen( $base ) + 1 ), $path, null );
	}

	/**
	 * Run the sanitizer on a copy of a file, check the outcome and record a report row.
	 *
	 * @param string                    $label  Name shown in the report.
	 * @param string                    $source Path of the file to sanitize a copy of.
	 * @param array<string, mixed>|null $entry  Manifest entry, or null for an extra file.
	 */
	private function sanitize_and_check( string $label, string $source, ?array $entry ) : void {
		$extra    = null === $entry;
		$password = (string) ( $entry['password'] ?? '' );
		$markers  = $entry['markers'] ?? [];
		$copy_dir = self::$scratch . '/' . bin2hex( random_bytes( 4 ) );
		$copy     = $copy_dir . '/' . basename( $source );

		mkdir( $copy_dir, 0777 );
		copy( $source, $copy );
		$hash_before = hash_file( 'sha256', $copy );

		$run    = Tools::run( [ PHP_BINARY, '-d', 'memory_limit=256M', '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', __DIR__ . '/worker.php', $copy ], 180 );
		$result = json_decode( $run['stdout'], true );
		$row    = self::new_row( $label );

		$failures = [];

		if ( $run['timed_out'] ) {
			$row['outcome'] = 'timeout';
			$failures[]     = 'The sanitizer did not finish within 180 seconds.';
		} elseif ( ! is_array( $result ) || 0 !== $run['exit'] ) {
			$row['outcome'] = 'crash';
			$row['reason']  = self::one_line( 'exit ' . $run['exit'] . ': ' . $run['stderr'] );
			$failures[]     = 'The sanitizer process died (exit ' . $run['exit'] . '): ' . self::one_line( $run['stderr'] );
		} elseif ( null !== $result['crash'] ) {
			$row['outcome'] = 'crash';
			$row['reason']  = self::one_line( $result['crash'] );
			$failures[]     = 'The sanitizer threw: ' . $row['reason'];
		} else {
			$row['outcome'] = (string) $result['status'];
			$row['reason']  = self::one_line( (string) $result['reason'] );
		}

		$retains = null;

		if ( 'sanitized' === $row['outcome'] ) {
			if ( self::has_other_files( $copy_dir, $source ) ) {
				$failures[] = 'Files were left beside the sanitized output.';
			}
			$retains = $this->check_sanitized( $source, $copy, $password, $markers, $entry, $row, $failures );
		} elseif ( ! in_array( $row['outcome'], [ 'timeout', 'crash' ], true ) ) {
			if ( hash_file( 'sha256', $copy ) !== $hash_before ) {
				$failures[] = 'A flagged file was changed in place.';
			}
			if ( self::has_other_files( $copy_dir, $source ) ) {
				$failures[] = 'Files were written next to a flagged file.';
			}
			if ( ! empty( $result['quarantine_recorded'] ) ) {
				$failures[] = 'A quarantine was recorded although quarantine is off for this run.';
			}
			if ( 'flagged' !== $row['outcome'] ) {
				$failures[] = 'Unexpected status ' . $row['outcome'] . '.';
			}
		}

		if ( ! $extra ) {
			$observed = [
				'outcome' => $row['outcome'],
				'retains' => $retains ?? [],
				'broken'  => $row['broken'],
				'leaks'   => $row['leaks'],
			];
			self::$observed[ $entry['file'] ] = $observed;

			if ( '1' !== getenv( 'HM_PII_CORPUS_UPDATE' ) ) {
				array_push( $failures, ...self::expectation_failures( $entry['expect'] ?? null, $observed ) );
			}
		}

		if ( $extra ) {
			self::$extra_rows[ $label ] = $row;
		} else {
			self::$rows[ $label ] = $row;
		}

		self::remove_directory( $copy_dir );

		$this->assertSame( [], $failures, $label . ":\n- " . implode( "\n- ", $failures ) );
	}

	/**
	 * Checks for a file the sanitizer reported as sanitized.
	 *
	 * @param array<string, mixed>|null $entry    Manifest entry, or null for an extra file.
	 * @param array<string, mixed>      $row      Report row, updated in place.
	 * @param string[]                  $failures Failure messages, added to.
	 * @return array<string, bool> Retained structural features of the original.
	 */
	private function check_sanitized( string $source, string $copy, string $password, array $markers, ?array $entry, array &$row, array &$failures ) : array {
		$qdf       = $copy . '.qdf';
		$qdf_ready = Tools::qdf( $copy, $qdf );

		if ( ! $qdf_ready ) {
			$failures[] = 'qpdf could not produce a QDF view of the output.';
		}

		// An MSIP label key in the output is a leak whatever its value is.
		foreach ( Tools::leaks( array_merge( $markers, [ 'MSIP_Label_' ] ), $copy, $qdf_ready ? $qdf : null ) as $marker ) {
			$failures[] = "Marker leaked into the output: $marker.";
		}

		$revisions = Tools::revisions( $copy );
		if ( null === $revisions ) {
			$failures[] = 'The cross-reference sections of the output could not be followed, so its revisions can\'t be counted.';
		} elseif ( $revisions > 1 ) {
			$failures[] = "The output has $revisions revisions, so superseded objects may still hold removed data.";
		}

		foreach ( Tools::leftovers( $copy ) as $leftover ) {
			$failures[] = "The output holds more than the current document: $leftover";
		}

		// The /Info dictionary and every XMP packet, read by qpdf and judged without exiftool.
		$streams = $copy . '.streams';
		mkdir( $streams, 0777 );
		foreach ( Metadata::problems( $copy, $streams ) as $problem ) {
			$failures[] = "Metadata: $problem";
		}
		rmdir( $streams );

		// exiftool is a second opinion. It reads the QDF view: it can't read every encoding of the output itself.
		$tags = $qdf_ready ? Tools::exiftool( $qdf ) : null;
		if ( null === $tags ) {
			$failures[] = 'exiftool could not read the output.';
		} else {
			foreach ( Tools::exiftool_problems( $tags ) as $problem ) {
				$failures[] = "exiftool reports a problem reading the output: $problem";
			}

			$row['leaks'] = Tools::disallowed_tags( $tags );
			$known        = $entry['expect']['leaks'] ?? [];
			foreach ( $row['leaks'] as $tag ) {
				if ( ! in_array( $tag, $known, true ) && '1' !== getenv( 'HM_PII_CORPUS_UPDATE' ) ) {
					$failures[] = "exiftool reports $tag in the output, which is not an allowed field.";
				}
			}

			if ( [] !== $markers && Tools::has_marker_prefix( $tags ) ) {
				$failures[] = 'exiftool output contains a marker.';
			}
		}

		$passes       = Tools::qpdf_check( $copy );
		$row['check'] = $passes ? 'pass' : 'FAIL';
		if ( ! $passes && null === $entry && ! Tools::qpdf_check( $source, $password ) ) {
			$row['check'] = 'input already damaged';
		} elseif ( ! $passes ) {
			$failures[] = 'qpdf --check does not pass on the output.';
		}

		$expected_text = $entry['text'] ?? [];
		if ( [] !== $expected_text ) {
			$text    = Tools::text( $copy );
			$missing = array_values(
				array_filter(
					$expected_text,
					static fn( string $string ) : bool => null === $text || ! str_contains( $text, trim( (string) preg_replace( '/\s+/', ' ', $string ) ) )
				)
			);

			$row['text']   = [] === $missing ? 'ok' : 'BROKEN';
			$row['broken'] = [] !== $missing;
			if ( [] !== $missing && empty( $entry['expect']['broken'] ) && '1' !== getenv( 'HM_PII_CORPUS_UPDATE' ) ) {
				$failures[] = 'Text is missing from the output: ' . implode( ' | ', array_slice( $missing, 0, 3 ) ) . ( count( $missing ) > 3 ? ' (and ' . ( count( $missing ) - 3 ) . ' more)' : '' ) . '.';
			}
		}

		$pages_out    = Tools::page_count( $copy );
		$pages_source = Tools::page_count( $source, $password );
		$row['pages'] = ( $pages_out ?? '?' ) . '/' . ( $pages_source ?? '?' );
		if ( null === $pages_out ) {
			$failures[] = 'qpdf could not count the pages of the output.';
		} elseif ( null !== $pages_source && $pages_out !== $pages_source ) {
			$failures[] = "The output has $pages_out pages, the original has $pages_source.";
		}

		$size_source  = filesize( $source );
		$row['ratio'] = $size_source ? number_format( filesize( $copy ) / $size_source, 2 ) : '-';

		$present  = $qdf_ready ? Tools::features( $qdf ) : [];
		$retained = [];

		if ( null !== $entry ) {
			$declared = array_intersect( $entry['features'], array_keys( Tools::FEATURE_PATTERNS ) );
		} else {
			$source_qdf = $copy . '.source.qdf';
			$declared   = Tools::qdf( $source, $source_qdf, $password ) ? array_keys( array_filter( Tools::features( $source_qdf ) ) ) : [];
		}

		foreach ( $declared as $feature ) {
			$retained[ $feature ] = $present[ $feature ] ?? false;
			$row[ $retained[ $feature ] ? 'kept' : 'lost' ][] = $feature;
		}

		// The title is the one document property the sanitizer is meant to keep.
		$source_title = Tools::info_title( $source, $password );
		if ( null !== $source_title ) {
			$retained['title'] = Tools::info_title( $copy ) === $source_title;
			$row[ $retained['title'] ? 'kept' : 'lost' ][] = 'title';
		}

		return $retained;
	}

	/**
	 * Differences between what the manifest expects and what was observed.
	 *
	 * @param array<string, mixed>|null $expect   The manifest's `expect` entry.
	 * @param array<string, mixed>      $observed Observed outcome, retained features and broken flag.
	 * @return string[]
	 */
	private static function expectation_failures( ?array $expect, array $observed ) : array {
		if ( null === $expect ) {
			return [ 'The manifest has no expect entry; run with HM_PII_CORPUS_UPDATE=1 to record one.' ];
		}

		$failures = [];

		if ( $expect['outcome'] !== $observed['outcome'] ) {
			$failures[] = "Outcome is {$observed['outcome']}, the manifest expects {$expect['outcome']}.";
		}
		if ( ! empty( $expect['broken'] ) && ! $observed['broken'] ) {
			$failures[] = 'The output is no longer broken. Set expect.broken to false in the manifest.';
		}

		foreach ( array_diff( $expect['leaks'] ?? [], $observed['leaks'] ?? [] ) as $tag ) {
			$failures[] = "$tag is no longer in the output. Remove it from expect.leaks in the manifest.";
		}

		$wanted = (array) $expect['retains'];
		ksort( $wanted );
		$actual = $observed['retains'];
		ksort( $actual );
		if ( 'sanitized' === $observed['outcome'] && $wanted !== $actual ) {
			$failures[] = 'Retained features are ' . json_encode( $actual ) . ', the manifest expects ' . json_encode( $wanted ) . '.';
		}

		return $failures;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function new_row( string $label ) : array {
		return [
			'file'    => $label,
			'outcome' => '',
			'check'   => '-',
			'pages'   => '-',
			'kept'    => [],
			'lost'    => [],
			'ratio'   => '-',
			'text'    => '-',
			'broken'  => false,
			'leaks'   => [],
			'reason'  => '',
		];
	}

	/**
	 * Whether anything other than the file itself is in its directory.
	 */
	private static function has_other_files( string $directory, string $source ) : bool {
		return [ basename( $source ) ] !== array_values( array_diff( scandir( $directory ), [ '.', '..' ] ) );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function load_manifest() : array {
		return json_decode( (string) file_get_contents( self::MANIFEST ), true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * @param array<string, mixed> $entry Manifest entry.
	 */
	private static function fixture_path( array $entry ) : string {
		return __DIR__ . '/fixtures/' . $entry['file'];
	}

	private static function one_line( string $text ) : string {
		return trim( (string) preg_replace( '/\s+/', ' ', $text ) );
	}

	private static function remove_directory( string $directory ) : void {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		foreach ( array_diff( scandir( $directory ), [ '.', '..' ] ) as $entry ) {
			is_dir( "$directory/$entry" ) ? self::remove_directory( "$directory/$entry" ) : unlink( "$directory/$entry" );
		}

		rmdir( $directory );
	}

	/**
	 * Write the result matrix to a Markdown file and print it to STDERR.
	 *
	 * @param array<string, array<string, mixed>> $rows  Result rows.
	 * @param string                              $path  Report file.
	 * @param string                              $title Report heading.
	 */
	private static function write_report( array $rows, string $path, string $title ) : void {
		if ( [] === $rows ) {
			return;
		}

		ksort( $rows );

		$lines = [
			"# $title",
			'',
			'| Fixture | Outcome | qpdf --check | Pages (out/in) | Text | Kept | Lost | Size ratio |',
			'|---|---|---|---|---|---|---|---|',
		];

		foreach ( $rows as $row ) {
			$lines[] = sprintf(
				'| %s | %s | %s | %s | %s | %s | %s | %s |',
				$row['file'],
				$row['outcome'],
				$row['check'],
				$row['pages'],
				$row['text'],
				implode( ', ', $row['kept'] ) ?: '-',
				implode( ', ', $row['lost'] ) ?: '-',
				$row['ratio']
			);
		}

		$broken = array_filter( $rows, static fn( array $row ) : bool => $row['broken'] );
		if ( [] !== $broken ) {
			$lines[] = '';
			$lines[] = '## Sanitized but broken (text missing from the output)';
			$lines[] = '';
			foreach ( $broken as $row ) {
				$lines[] = sprintf( '- `%s`', $row['file'] );
			}
		}

		$leaks = array_filter( $rows, static fn( array $row ) : bool => [] !== $row['leaks'] );
		if ( [] !== $leaks ) {
			$lines[] = '';
			$lines[] = '## Tags outside the allowlist';
			$lines[] = '';
			foreach ( $leaks as $row ) {
				$lines[] = sprintf( '- `%s`: %s', $row['file'], implode( ', ', $row['leaks'] ) );
			}
		}

		$reasons = array_filter( $rows, static fn( array $row ) : bool => '' !== $row['reason'] && 'sanitized' !== $row['outcome'] );
		if ( [] !== $reasons ) {
			$lines[] = '';
			$lines[] = '## Why files were not sanitized';
			$lines[] = '';
			foreach ( $reasons as $row ) {
				$lines[] = sprintf( '- `%s` (%s): %s', $row['file'], $row['outcome'], $row['reason'] );
			}
		}

		$report = implode( "\n", $lines ) . "\n";

		file_put_contents( $path, $report );
		fwrite( STDERR, "\n" . $report );
	}

	/**
	 * Rewrite each manifest entry's `expect` from this run. Only after a full run.
	 */
	private static function update_manifest() : void {
		$entries = self::load_manifest();

		if ( count( self::$observed ) !== count( $entries ) ) {
			fwrite( STDERR, "\nHM_PII_CORPUS_UPDATE: not every fixture ran, so the manifest was left as it is.\n" );
			return;
		}

		foreach ( $entries as $index => $entry ) {
			$observed = self::$observed[ $entry['file'] ];
			$entries[ $index ]['expect'] = [
				'outcome' => $observed['outcome'],
				'retains' => [] === $observed['retains'] ? new \stdClass() : $observed['retains'],
			];
			if ( [] !== $observed['leaks'] ) {
				$entries[ $index ]['expect']['leaks'] = $observed['leaks'];
				fwrite( STDERR, "\nHM_PII_CORPUS_UPDATE: {$entry['file']} still carries tags outside the allowlist. Recorded as known leaks.\n" );
			}
			if ( $observed['broken'] ) {
				$entries[ $index ]['expect']['broken'] = true;
				fwrite( STDERR, "\nHM_PII_CORPUS_UPDATE: {$entry['file']} is sanitized but its text is missing. Recorded as a known defect.\n" );
			}
		}

		file_put_contents( self::MANIFEST, json_encode( $entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );

		$leaking = array_filter( $entries, static fn( array $entry ) : bool => [] !== ( $entry['expect']['leaks'] ?? [] ) );
		if ( [] !== $leaking ) {
			fwrite( STDERR, "\n!!! HM_PII_CORPUS_UPDATE recorded known leaks. Review every expect.leaks entry before committing: each one is personal data the sanitizer lets through.\n" );
			foreach ( $leaking as $entry ) {
				fwrite( STDERR, '!!!   ' . $entry['file'] . ': ' . implode( ', ', $entry['expect']['leaks'] ) . "\n" );
			}
		}
		fwrite( STDERR, "\nHM_PII_CORPUS_UPDATE: recorded the observed outcomes in the manifest.\n" );
	}
}
