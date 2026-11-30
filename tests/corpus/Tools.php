<?php
/**
 * Command line helpers for the corpus tests: running processes, qpdf and
 * exiftool wrappers, marker scanning and structural feature detection.
 */

namespace HM\MediaPiiCleaner\Tests\Corpus;

class Tools {

	/**
	 * Structural features the corpus tracks through sanitization, and the pattern
	 * that finds each one in a qpdf QDF dump.
	 */
	public const FEATURE_PATTERNS = [
		'tagged'        => '#/StructTreeRoot\b#',
		'links'         => '#/Subtype\s*/Link\b#',
		'outlines'      => '#/Outlines\b#',
		'forms'         => '#/AcroForm\b#',
		'xfa'           => '#/XFA\b#',
		'embedded_file' => '#/EmbeddedFiles\b#',
		'javascript'    => '#/(?:JavaScript|JS)(?![A-Za-z])#',
		'page_labels'   => '#/PageLabels\b#',
		'signature'     => '#/FT\s*/Sig\b|/ByteRange\b#',
		'annotations'   => '#/Subtype\s*/(?:Text|FreeText|Highlight|Underline|Squiggly|StrikeOut|Stamp|Caret|Ink|Line|Square|Circle|Polygon|PolyLine|FileAttachment)\b#',
	];

	/**
	 * The exiftool tags a sanitized output may carry, keyed `Group:Tag`. Any other tag in the PDF or
	 * an XMP group, with a value, is a failure.
	 * `test_allowlist_covers_the_default_fields` checks the kept fields against inc/fields.php.
	 */
	public const ALLOWED_TAGS = [
		// Kept fields: inc/fields.php default_fields() and what exiftool calls them.
		'PDF:Title'         => 'title: /Info /Title',
		'PDF:CreateDate'    => 'created date: /Info /CreationDate',
		'XMP-dc:Title'      => 'title: dc:title',
		'XMP-dc:Publisher'  => 'organisation: dc:publisher',
		'XMP-dc:Rights'     => 'copyright: dc:rights',
		'XMP-xmp:CreateDate' => 'created date: xmp:CreateDate',
		'XMP-xmpMM:VersionID' => 'version: xmpMM:VersionID',
		'XMP-dc:Language'   => 'language: dc:language',
		// Document facts that hold no personal data.
		'PDF:PDFVersion'    => 'the version in the header',
		'PDF:Linearized'    => 'whether the file is linearized',
		'PDF:PageCount'     => 'number of pages',
		'PDF:Language'      => 'the catalog /Lang, the language of the text (as the language field)',
		'PDF:TaggedPDF'     => 'whether the file has /MarkInfo /Marked',
		'PDF:PageMode'      => 'the catalog /PageMode, a viewer setting',
		'PDF:PageLayout'    => 'the catalog /PageLayout, a viewer setting',
		'PDF:Encryption'    => 'the kind of encryption, when there is any',
		'PDF:HasXFA'        => 'whether the file has an XFA form',
		'PDF:MediaBox'      => 'the size of the first page',
		'XMP-pdfaid:Part'   => 'PDF/A part',
		'XMP-pdfaid:Conformance' => 'PDF/A conformance level',
		'XMP-pdfaid:Amd'    => 'PDF/A amendment',
		'XMP-pdfaid:Rev'    => 'PDF/A revision',
		'XMP-pdfuaid:Part'  => 'PDF/UA part',
	];


	/**
	 * Whether a command is on the PATH.
	 */
	public static function has( string $command ) : bool {
		$result = self::run( [ 'sh', '-c', 'command -v ' . escapeshellarg( $command ) ] );

		return 0 === $result['exit'];
	}

	/**
	 * Run a command without a shell.
	 *
	 * @param string[] $command Program and arguments.
	 * @param int      $timeout Seconds before the process is killed.
	 * @return array{exit: int, stdout: string, stderr: string, timed_out: bool}
	 */
	public static function run( array $command, int $timeout = 120 ) : array {
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );

		if ( ! is_resource( $process ) ) {
			return [
				'exit'      => 127,
				'stdout'    => '',
				'stderr'    => 'Could not start the process.',
				'timed_out' => false,
			];
		}

		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$stdout    = '';
		$stderr    = '';
		$deadline  = microtime( true ) + $timeout;
		$timed_out = false;

		while ( true ) {
			$read = [ $pipes[1], $pipes[2] ];
			$none = null;
			if ( false !== stream_select( $read, $none, $none, 0, 200000 ) ) {
				foreach ( $read as $stream ) {
					$chunk = fread( $stream, 1048576 );
					if ( false !== $chunk && '' !== $chunk ) {
						if ( $stream === $pipes[1] ) {
							$stdout .= $chunk;
						} else {
							$stderr .= $chunk;
						}
					}
				}
			}

			$status = proc_get_status( $process );
			if ( ! $status['running'] ) {
				break;
			}

			if ( microtime( true ) > $deadline ) {
				$timed_out = true;
				proc_terminate( $process, 9 );
				break;
			}
		}

		$stdout .= (string) stream_get_contents( $pipes[1] );
		$stderr .= (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit = proc_close( $process );

		return [
			'exit'      => $status['running'] ? $exit : $status['exitcode'],
			'stdout'    => $stdout,
			'stderr'    => $stderr,
			'timed_out' => $timed_out,
		];
	}

	/**
	 * Write a decompressed, decrypted view of a PDF, with object streams expanded, to a file.
	 *
	 * @param string $path     PDF to read.
	 * @param string $target   File to write the view to.
	 * @param string $password Password of the PDF, if any.
	 * @return bool Whether qpdf could read the PDF.
	 */
	public static function qdf( string $path, string $target, string $password = '' ) : bool {
		$result = self::run( [ 'qpdf', '--qdf', '--object-streams=disable', '--decrypt', '--password=' . $password, $path, $target ] );

		return ( 0 === $result['exit'] || 3 === $result['exit'] ) && is_file( $target );
	}

	/**
	 * Whether `qpdf --check` passes with no errors and no warnings.
	 */
	public static function qpdf_check( string $path, string $password = '' ) : bool {
		return 0 === self::run( [ 'qpdf', '--check', '--password=' . $password, $path ] )['exit'];
	}

	/**
	 * Text of a PDF as `pdftotext -layout` extracts it, with runs of whitespace collapsed.
	 *
	 * @return string|null Null when pdftotext can't read the file.
	 */
	public static function text( string $path, string $password = '' ) : ?string {
		$result = self::run( [ 'pdftotext', '-layout', '-upw', $password, '-opw', $password, $path, '-' ] );

		return 0 === $result['exit'] ? trim( (string) preg_replace( '/\s+/', ' ', $result['stdout'] ) ) : null;
	}

	/**
	 * Page count according to qpdf, or null when qpdf can't read the file.
	 */
	public static function page_count( string $path, string $password = '' ) : ?int {
		$result = self::run( [ 'qpdf', '--show-npages', '--password=' . $password, $path ] );

		return 0 === $result['exit'] || 3 === $result['exit'] ? (int) trim( $result['stdout'] ) : null;
	}

	/**
	 * The /Title of the document's Info dictionary, read through qpdf, or null when there is none.
	 */
	public static function info_title( string $path, string $password = '' ) : ?string {
		$trailer = self::qpdf_json( $path, $password, 'trailer' );
		$info    = $trailer[1]['trailer']['value']['/Info'] ?? null;

		if ( ! is_string( $info ) || 1 !== preg_match( '/^(\d+) (\d+) R$/', $info, $match ) ) {
			return null;
		}

		$object = self::qpdf_json( $path, $password, $match[1] . ',' . $match[2] );
		$title  = $object[1][ 'obj:' . $info ]['value']['/Title'] ?? null;

		if ( ! is_string( $title ) || strlen( $title ) < 2 ) {
			return null;
		}

		$value = substr( $title, 2 );
		if ( 'b:' === substr( $title, 0, 2 ) ) {
			$bytes = (string) hex2bin( $value );
			$value = str_starts_with( $bytes, "\xFE\xFF" ) ? mb_convert_encoding( substr( $bytes, 2 ), 'UTF-8', 'UTF-16BE' ) : $bytes;
		}

		return '' === trim( $value ) ? null : trim( $value );
	}

	/**
	 * One object, or the trailer, as qpdf's JSON "qpdf" list.
	 *
	 * @return array<int, array<string, mixed>>|null
	 */
	private static function qpdf_json( string $path, string $password, string $object ) : ?array {
		$result = self::run( [ 'qpdf', '--json=2', '--json-key=qpdf', '--json-object=' . $object, '--password=' . $password, $path ] );
		$json   = 0 === $result['exit'] || 3 === $result['exit'] ? json_decode( $result['stdout'], true ) : null;

		return is_array( $json['qpdf'] ?? null ) ? $json['qpdf'] : null;
	}

	/**
	 * The tags exiftool reads from the latest revision of a file, keyed `Group:Tag`, with its own
	 * `ExifTool:Warning` and `ExifTool:Error`. Duplicate tags within that revision are kept (`-a`),
	 * the later copies keyed `Group:Copy1:Tag` (`-G1:4`).
	 * Earlier revisions of an incrementally updated file are not read.
	 *
	 * @return array<string, mixed>|null Null when exiftool fails.
	 */
	public static function exiftool( string $path ) : ?array {
		$result = self::run( [ 'exiftool', '-j', '-a', '-G1:4', $path ] );
		$json   = json_decode( $result['stdout'], true );

		return is_array( $json ) && isset( $json[0] ) && is_array( $json[0] ) ? $json[0] : null;
	}

	/**
	 * What exiftool says went wrong while reading a file: every warning and every error. A file it
	 * could not read must not count as one with nothing in it.
	 *
	 * @param array<string, mixed> $tags Result of exiftool().
	 * @return string[] Its messages.
	 */
	public static function exiftool_problems( array $tags ) : array {
		$problems = [];

		foreach ( $tags as $key => $value ) {
			if ( 1 === preg_match( '/^ExifTool:(?:Copy\d+:)?(?:Warning|Error)$/', (string) $key ) ) {
				foreach ( (array) $value as $message ) {
					$problems[] = (string) $message;
				}
			}
		}

		return $problems;
	}

	/**
	 * Names of the tags in the PDF and XMP groups that hold a value and are not in ALLOWED_TAGS.
	 * Values are never returned.
	 *
	 * @param array<string, mixed> $tags Result of exiftool().
	 * @return string[]
	 */
	public static function disallowed_tags( array $tags ) : array {
		$found = [];

		foreach ( $tags as $key => $value ) {
			$name      = (string) preg_replace( [ '/:Copy\d+(?=:)/', '/ \(\d+\)$/' ], '', (string) $key );
			[ $group ] = explode( ':', $name, 2 );

			if ( ( 'PDF' !== $group && ! str_starts_with( $group, 'XMP' ) ) || '' === trim( self::flatten( $value ) ) ) {
				continue;
			}

			if ( ! isset( self::ALLOWED_TAGS[ $name ] ) ) {
				$found[] = $name;
			}
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * Whether exiftool output mentions the generated marker prefix anywhere.
	 *
	 * @param array<string, mixed> $tags Result of exiftool().
	 */
	public static function has_marker_prefix( array $tags ) : bool {
		return str_contains( (string) json_encode( $tags ), 'PIIMARK' );
	}

	/**
	 * Markers found in the given files, in plain, hex-string and UTF-16BE forms.
	 *
	 * @param string[] $markers Marker strings.
	 * @param string[] $files   Files to search, such as the raw PDF and its QDF view.
	 * @return string[] The markers that appear in any of them.
	 */
	public static function find_markers( array $markers, array $files ) : array {
		$needles = self::needle_map( $markers );
		$found   = [];

		foreach ( $files as $file ) {
			self::scan(
				$file,
				self::longest( $needles ),
				static function ( string $buffer ) use ( &$needles, &$found ) : bool {
					return self::match_needles( $buffer, $needles, $found );
				}
			);
		}

		return $found;
	}

	/**
	 * Markers found in zlib-compressed data anywhere in a file. Inflation is tried at every byte
	 * pair that can start a zlib stream, so it does not depend on where the PDF says its streams
	 * are. This reaches compressed objects that qpdf --qdf and exiftool never show, such as objects
	 * of a superseded revision.
	 *
	 * @param string[] $markers Marker strings.
	 * @return string[] The markers found.
	 */
	public static function find_markers_in_streams( array $markers, string $file ) : array {
		$needles = self::needle_map( $markers );
		$overlap = self::longest( $needles );
		$found   = [];
		$data    = (string) file_get_contents( $file );
		$size    = strlen( $data );
		$offset  = 0;

		while ( [] !== $needles && 1 === preg_match( self::zlib_header_pattern(), $data, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start   = $match[0][1];
			$offset  = $start + 1;
			$context = inflate_init( ZLIB_ENCODING_DEFLATE );
			$carry   = '';
			$total   = 0;

			// A small first piece keeps a false start cheap.
			for ( $at = $start, $step = 256; false !== $context && $at < $size; $at += $step, $step = 65536 ) {
				$inflated = @inflate_add( $context, substr( $data, $at, $step ) );
				if ( false === $inflated ) {
					break;
				}

				$total += strlen( $inflated );
				$buffer = $carry . $inflated;
				if ( ! self::match_needles( $buffer, $needles, $found ) || $total > 67108864 || ZLIB_STREAM_END === inflate_get_status( $context ) ) {
					break;
				}

				$carry = substr( $buffer, -max( 1, $overlap - 1 ) );
			}
		}

		return $found;
	}

	/**
	 * Regex for the two bytes a zlib stream can start with: a deflate method byte with a window of
	 * up to 32 KB, then a flag byte that passes the header check and names no preset dictionary.
	 */
	private static function zlib_header_pattern() : string {
		static $pattern = null;

		if ( null === $pattern ) {
			$pairs = [];
			for ( $method = 0x08; $method <= 0x78; $method += 0x10 ) {
				$flags = '';
				for ( $flag = 0; $flag < 256; $flag++ ) {
					if ( 0 === ( $flag & 0x20 ) && 0 === ( $method * 256 + $flag ) % 31 ) {
						$flags .= sprintf( '\\x%02X', $flag );
					}
				}
				$pairs[] = sprintf( '\\x%02X[%s]', $method, $flags );
			}
			$pattern = '/' . implode( '|', $pairs ) . '/';
		}

		return $pattern;
	}

	/**
	 * Markers found anywhere in a PDF: its raw bytes, its QDF view and its zlib-compressed data.
	 *
	 * @param string[]    $markers Marker strings.
	 * @param string      $file    The PDF.
	 * @param string|null $qdf     Its QDF view, when qpdf could write one.
	 * @return string[]
	 */
	public static function leaks( array $markers, string $file, ?string $qdf ) : array {
		return array_values(
			array_unique(
				array_merge(
					self::find_markers( $markers, null === $qdf ? [ $file ] : [ $file, $qdf ] ),
					self::find_markers_in_streams( $markers, $file )
				)
			)
		);
	}

	/**
	 * Number of revisions in a file: the cross-reference sections a reader visits from the last
	 * `startxref` through each `/Prev`, not counting the first-page section of a linearized file.
	 *
	 * @return int|null Null when the chain can't be followed, or qpdf reads it differently.
	 */
	public static function revisions( string $file ) : ?int {
		return ( new Structure( $file ) )->revisions();
	}

	/**
	 * Reasons a file holds more than the document qpdf reads from it, such as an object that is no
	 * longer in use, bytes between objects, an unreferenced object or a comment.
	 *
	 * @return string[] Empty when every byte is accounted for.
	 */
	public static function leftovers( string $file ) : array {
		return ( new Structure( $file ) )->leftovers();
	}

	/**
	 * @param string[] $markers Marker strings.
	 * @return array<string, string[]> Byte patterns for each marker.
	 */
	private static function needle_map( array $markers ) : array {
		$needles = [];
		foreach ( $markers as $marker ) {
			$needles[ $marker ] = self::needles( $marker );
		}

		return $needles;
	}

	/**
	 * @param array<string, string[]> $needles Byte patterns for each marker.
	 */
	private static function longest( array $needles ) : int {
		return max( array_map( 'strlen', array_merge( [ '' ], ...array_values( $needles ) ) ) );
	}

	/**
	 * Move every marker found in a buffer from $needles to $found.
	 *
	 * @param array<string, string[]> $needles Byte patterns for the markers still to find.
	 * @param string[]                $found   Markers found so far.
	 * @return bool Whether any marker is still to be found.
	 */
	private static function match_needles( string $buffer, array &$needles, array &$found ) : bool {
		foreach ( $needles as $marker => $forms ) {
			foreach ( $forms as $form ) {
				if ( str_contains( $buffer, $form ) ) {
					$found[] = $marker;
					unset( $needles[ $marker ] );
					break;
				}
			}
		}

		return [] !== $needles;
	}

	/**
	 * Every byte pattern a marker can appear as in a PDF string.
	 *
	 * @return string[]
	 */
	private static function needles( string $marker ) : array {
		$utf16 = mb_convert_encoding( $marker, 'UTF-16BE', 'UTF-8' );

		return [
			$marker,
			$utf16,
			bin2hex( $marker ),
			strtoupper( bin2hex( $marker ) ),
			bin2hex( $utf16 ),
			strtoupper( bin2hex( $utf16 ) ),
		];
	}

	/**
	 * Which structural features a QDF view contains.
	 *
	 * @param string $file Path of the QDF view.
	 * @return array<string, bool>
	 */
	public static function features( string $file ) : array {
		$present = array_fill_keys( array_keys( self::FEATURE_PATTERNS ), false );

		self::scan(
			$file,
			64,
			static function ( string $buffer ) use ( &$present ) : bool {
				foreach ( self::FEATURE_PATTERNS as $feature => $pattern ) {
					if ( ! $present[ $feature ] && 1 === preg_match( $pattern, $buffer ) ) {
						$present[ $feature ] = true;
					}
				}

				return in_array( false, $present, true );
			}
		);

		return $present;
	}

	/**
	 * Read a file in chunks and hand each chunk, with the end of the previous one, to a callback.
	 *
	 * @param string   $file     File to read.
	 * @param int      $overlap  Bytes of the previous chunk to keep, so a match across a boundary is found.
	 * @param callable $callback Receives the buffer; returns false to stop reading.
	 */
	private static function scan( string $file, int $overlap, callable $callback ) : void {
		$handle = fopen( $file, 'rb' );
		if ( false === $handle ) {
			return;
		}

		$carry = '';
		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, 4194304 );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			$buffer = $carry . $chunk;
			if ( ! $callback( $buffer ) ) {
				break;
			}

			$carry = substr( $buffer, -max( 1, $overlap - 1 ) );
		}

		fclose( $handle );
	}

	private static function flatten( mixed $value ) : string {
		return is_array( $value ) ? implode( ' ', array_map( [ self::class, 'flatten' ], $value ) ) : (string) $value;
	}
}
