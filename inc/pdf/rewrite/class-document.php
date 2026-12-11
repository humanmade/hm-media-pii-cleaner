<?php
/**
 * Read access to a PDF's objects, whatever cross-reference form it uses.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Pdf\Rewrite;

use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfType;

/**
 * A PDF opened for reading.
 *
 * Opening reads only the cross-reference data: classic tables, cross-reference
 * streams and hybrid files, followed along /Prev with the newest revision
 * winning. Objects are parsed when asked for and never kept, and a stream's
 * body stays in the file until raw_stream() or decode() reads it. There is no
 * repair: a file whose cross-reference data is missing or inconsistent is
 * refused with an Exception.
 */
final class Document {

	/**
	 * Bytes at the end of the file searched for the last startxref.
	 */
	private const TAIL_LENGTH = 131072;

	/**
	 * Largest decoded size accepted for a structural stream.
	 */
	private const MAX_DECODED = 67108864;

	/**
	 * Decoded object stream bytes kept in memory at most.
	 */
	private const CONTAINER_BUDGET = 16777216;

	/**
	 * Size an in-memory copy may reach before PHP moves it to a temporary file.
	 */
	private const MEMORY_COPY = HM_MEDIA_PII_CLEANER_PDF_MEMORY_COPY_BYTES;

	/**
	 * Trailer keys that belong to a cross-reference stream's own dictionary.
	 */
	private const XREF_STREAM_KEYS = [ 'Type', 'W', 'Index', 'Filter', 'DecodeParms', 'Length', 'Prev', 'XRefStm', 'DL' ];

	/**
	 * Reads values at byte offsets.
	 *
	 * @var Parser
	 */
	private Parser $parser;

	/**
	 * Version from the file header, such as `1.7`.
	 *
	 * @var string
	 */
	private string $version = '';

	/**
	 * Bytes before the header that offsets in the file are measured from.
	 *
	 * @var int
	 */
	private int $base = 0;

	/**
	 * Entries of the newest trailer.
	 *
	 * @var array<string, PdfType>
	 */
	private array $trailer = [];

	/**
	 * Number of cross-reference sections on the /Prev chain.
	 *
	 * @var int
	 */
	private int $sections = 0;

	/**
	 * Whether any trailer names an encryption dictionary.
	 *
	 * @var bool
	 */
	private bool $encrypted = false;

	/**
	 * Entry type (0 free, 1 in the file, 2 in an object stream) in the low two
	 * bits and the generation (type 1) or index in the object stream (type 2) above.
	 *
	 * @var array<int, int>
	 */
	private array $kinds = [];

	/**
	 * Byte offset (type 1) or object stream number (type 2) of each entry.
	 *
	 * @var array<int, int>
	 */
	private array $fields = [];

	/**
	 * Decoded object streams, least recently used first: data and member list.
	 *
	 * @var array<int, array{0: string, 1: int[]}>
	 */
	private array $containers = [];

	/**
	 * Total size of the decoded object streams kept.
	 *
	 * @var int
	 */
	private int $container_bytes = 0;

	/**
	 * Object streams being decoded, to stop a stream that needs itself.
	 *
	 * @var array<int, true>
	 */
	private array $loading = [];

	/**
	 * Start of each parsed stream's body in the file.
	 *
	 * @var \WeakMap<PdfStream, int>
	 */
	private \WeakMap $bodies;

	/**
	 * Cached answer of is_signed().
	 *
	 * @var bool|null
	 */
	private ?bool $signed = null;

	/**
	 * @param Parser $parser Reader over the file.
	 */
	private function __construct( Parser $parser ) {
		$this->parser = $parser;
		$this->bodies = new \WeakMap();
	}

	/**
	 * Open a PDF file and read its cross-reference data.
	 *
	 * @param string $path Path of a seekable file.
	 * @return self
	 * @throws Exception When the file is unreadable or its cross-reference data is unusable.
	 */
	public static function open( string $path ) : self {
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable file is reported by the exception below.
		if ( false === $handle ) {
			throw new Exception( Exception::UNREADABLE, 'PDF file could not be opened.' );
		}

		return self::from_stream( $handle );
	}

	/**
	 * Read a PDF held in memory.
	 *
	 * @param string $bytes The whole file.
	 * @return self
	 * @throws Exception When the cross-reference data is unusable, or the bytes can't be held in a temporary stream.
	 */
	public static function from_string( string $bytes ) : self {
		$handle = fopen( 'php://temp/maxmemory:' . self::MEMORY_COPY, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$written = fwrite( $handle, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		if ( strlen( $bytes ) !== $written ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			throw new Exception( Exception::TEMP_SPACE, 'PDF could not be copied to a temporary stream.' );
		}

		return self::from_stream( $handle );
	}

	/**
	 * Read a PDF from a seekable stream, which the document then owns.
	 *
	 * @param resource $handle Stream.
	 * @return self
	 * @throws Exception When the cross-reference data is unusable.
	 */
	private static function from_stream( $handle ) : self {
		try {
			$document = new self( new Parser( new StreamReader( $handle, true ) ) );
			$document->load();
		} catch ( \Throwable $error ) {
			throw Exception::wrap( $error );
		}

		return $document;
	}

	/**
	 * Close the file the document reads from.
	 *
	 * The document can't be read afterwards.
	 */
	public function close() : void {
		$this->parser->getStreamReader()->cleanUp();
	}

	/**
	 * Version from the file header.
	 *
	 * @return string Such as `1.7`.
	 */
	public function get_version() : string {
		return $this->version;
	}

	/**
	 * Entries of the newest trailer: Root, Info, ID and so on.
	 *
	 * @return PdfDictionary
	 */
	public function get_trailer() : PdfDictionary {
		return PdfDictionary::create( $this->trailer );
	}

	/**
	 * Whether the file names an encryption dictionary.
	 *
	 * @return bool
	 */
	public function is_encrypted() : bool {
		return $this->encrypted;
	}

	/**
	 * Whether the file carries a digital signature.
	 *
	 * That is an AcroForm whose /SigFlags has bit 1 set, or any signature
	 * dictionary (one with a /ByteRange) reachable from the trailer. The second
	 * check reads every reachable object.
	 *
	 * @return bool
	 * @throws Exception When an object can't be read.
	 */
	public function is_signed() : bool {
		if ( null === $this->signed ) {
			try {
				$this->signed = $this->detect_signature();
			} catch ( \Throwable $error ) {
				throw Exception::wrap( $error );
			}
		}

		return $this->signed;
	}

	/**
	 * Number of object numbers the cross-reference sections of every revision list, free entries included.
	 *
	 * Each number counts once, however many revisions list it. It is the size of the merged table
	 * built when the file is opened, so it is known without reading any object.
	 *
	 * @return int
	 */
	public function get_object_count() : int {
		return count( $this->kinds );
	}

	/**
	 * Number of cross-reference sections on the /Prev chain; one for a file with a single revision.
	 *
	 * @return int
	 */
	public function get_section_count() : int {
		return $this->sections;
	}

	/**
	 * Whether the newest cross-reference data lists an object as in use.
	 *
	 * @param int $number Object number.
	 * @return bool
	 */
	public function has( int $number ) : bool {
		return 0 !== ( ( $this->kinds[ $number ] ?? 0 ) & 3 );
	}

	/**
	 * Generation number of an object, as recorded in the cross-reference data.
	 *
	 * @param int $number Object number.
	 * @return int Zero for objects in an object stream and for objects not in use.
	 */
	public function generation( int $number ) : int {
		return 1 === ( ( $this->kinds[ $number ] ?? 0 ) & 3 ) ? $this->kinds[ $number ] >> 2 : 0;
	}

	/**
	 * Numbers of the objects the newest cross-reference data lists as in use.
	 *
	 * @return int[] In ascending order.
	 */
	public function get_object_numbers() : array {
		$numbers = [];
		foreach ( $this->kinds as $number => $kind ) {
			if ( 0 !== ( $kind & 3 ) ) {
				$numbers[] = $number;
			}
		}
		sort( $numbers );

		return $numbers;
	}

	/**
	 * Parse an object.
	 *
	 * A stream comes back as a PdfStream with its dictionary and no body; use
	 * raw_stream() or decode() for the body. Every call parses afresh, so the
	 * caller may change what it gets.
	 *
	 * @param int $number Object number.
	 * @return PdfType The value, or PdfNull for an object not in use.
	 * @throws Exception When the object can't be read.
	 */
	public function get( int $number ) : PdfType {
		try {
			return $this->read_object( $number );
		} catch ( \Throwable $error ) {
			throw Exception::wrap( $error );
		}
	}

	/**
	 * Follow references until a direct value is reached.
	 *
	 * A reference whose generation doesn't match the object resolves to null.
	 *
	 * @param PdfType|null $value A value, possibly a reference.
	 * @return PdfType The direct value, or PdfNull.
	 * @throws Exception On a reference loop or an unreadable object.
	 */
	public function resolve( ?PdfType $value ) : PdfType {
		$seen = [];
		while ( $value instanceof PdfIndirectObjectReference ) {
			if ( isset( $seen[ $value->value ] ) ) {
				throw new Exception( Exception::BAD_OBJECT, 'PDF references loop.' );
			}
			$seen[ $value->value ] = true;

			$value = $this->generation( $value->value ) === $value->generationNumber ? $this->get( $value->value ) : new PdfNull(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- FPDI property.
		}

		return $value ?? new PdfNull();
	}

	/**
	 * The name a value holds.
	 *
	 * @param PdfType|null $value A value.
	 * @return string|null The unescaped name, or null if the value isn't a name.
	 */
	public static function name_of( ?PdfType $value ) : ?string {
		return $value instanceof PdfName ? PdfName::unescape( $value->value ) : null;
	}

	/**
	 * Whether a stream is an image whose only filter is DCTDecode, so its bytes are a JPEG file.
	 *
	 * @param PdfStream $stream Stream.
	 * @return bool
	 * @throws Exception When a reference in its dictionary can't be read.
	 */
	public function is_jpeg_image( PdfStream $stream ) : bool {
		$entries = $stream->value->value;
		if ( 'Image' !== self::name_of( $this->resolve( $entries['Subtype'] ?? null ) ) ) {
			return false;
		}

		$filters = $this->resolve( $entries['Filter'] ?? null );
		$filters = $filters instanceof PdfArray ? array_values( $filters->value ) : [ $filters ];

		return 1 === count( $filters ) && 'DCTDecode' === self::name_of( $this->resolve( $filters[0] ) );
	}

	/**
	 * The stored bytes of a stream, filters still applied.
	 *
	 * A stream from get() is read from the file, and its /Length must match the
	 * file: `endstream` has to follow the last byte. A stream built in memory
	 * returns its own bytes.
	 *
	 * @param PdfStream $stream Stream from get() or built with PdfStream::create().
	 * @return string
	 * @throws Exception When the body can't be read.
	 */
	public function raw_stream( PdfStream $stream ) : string {
		try {
			return $this->read_body( $stream );
		} catch ( \Throwable $error ) {
			throw Exception::wrap( $error );
		}
	}

	/**
	 * Length of a stream's stored bytes.
	 *
	 * A stream from the file has its length checked against the file, as raw_stream() does.
	 *
	 * @param PdfStream $stream Stream from get() or built with PdfStream::create().
	 * @return int
	 * @throws Exception When the length is invalid or disagrees with the file.
	 */
	public function get_stream_length( PdfStream $stream ) : int {
		try {
			return isset( $this->bodies[ $stream ] ) ? $this->body_length( $stream ) : strlen( (string) $stream->getStream() );
		} catch ( \Throwable $error ) {
			throw Exception::wrap( $error );
		}
	}

	/**
	 * Read part of a stream's stored bytes, without reading the rest.
	 *
	 * Call get_stream_length() first to check the stream against the file.
	 *
	 * @param PdfStream $stream Stream from get() or built with PdfStream::create().
	 * @param int       $offset Offset from the start of the stored bytes.
	 * @param int       $length Number of bytes, cut short at the end of the stream.
	 * @return string
	 * @throws Exception When the stream can't be read.
	 */
	public function read_stream_part( PdfStream $stream, int $offset, int $length ) : string {
		try {
			if ( ! isset( $this->bodies[ $stream ] ) ) {
				return substr( (string) $stream->getStream(), $offset, $length );
			}

			$available = self::int_of( $this->resolve( $stream->value->value['Length'] ?? null ), Exception::BAD_STREAM ) - $offset;

			return $available > 0 && $length > 0 ? $this->parser->read_bytes( $this->bodies[ $stream ] + $offset, min( $length, $available ) ) : '';
		} catch ( \Throwable $error ) {
			throw Exception::wrap( $error );
		}
	}

	/**
	 * A stream's bytes with every filter undone.
	 *
	 * Supports FlateDecode with the PNG predictors. That covers the structural
	 * streams; other filters are refused.
	 *
	 * @param PdfStream $stream Stream from get().
	 * @return string
	 * @throws Exception When a filter is unsupported or the data is invalid.
	 */
	public function decode( PdfStream $stream ) : string {
		try {
			return $this->decode_body( $stream );
		} catch ( \Throwable $error ) {
			throw Exception::wrap( $error );
		}
	}

	/**
	 * Find the header and read the whole cross-reference chain.
	 *
	 * @throws Exception When the file has no usable cross-reference data.
	 */
	private function load() : void {
		$length = $this->parser->get_length();
		$head   = $this->parser->read_bytes( 0, min( $length, 1024 ) );
		if ( 1 !== preg_match( '/%PDF-(\d\.\d)/', $head, $header, PREG_OFFSET_CAPTURE ) ) {
			throw new Exception( Exception::NOT_PDF, 'File has no PDF header.' );
		}
		$this->version = $header[1][0];

		$window = min( $length, self::TAIL_LENGTH );
		$tail   = $this->parser->read_bytes( $length - $window, $window );
		if ( ! preg_match_all( '/startxref[\x00\x09\x0a\x0c\x0d ]+(\d+)[\x00\x09\x0a\x0c\x0d ]+%%EOF/', $tail, $markers ) ) {
			throw new Exception( Exception::NO_XREF, 'PDF has no startxref marker.' );
		}
		$start = (int) end( $markers[1] );

		// Offsets count from the header, which junk may precede.
		if ( $header[0][1] > 0 && ! $this->starts_section( $start ) ) {
			$this->base = $header[0][1];
		}

		$this->read_chain( $start );

		$root = $this->trailer['Root'] ?? null;
		if ( ! $root instanceof PdfIndirectObjectReference ) {
			throw new Exception( Exception::NO_ROOT, 'PDF trailer has no Root.' );
		}
		// Reading the catalog proves the cross-reference offsets point at objects. An encrypted file may keep it in an encrypted object stream, which can't be read.
		if ( ! $this->encrypted && ! $this->read_object( $root->value ) instanceof PdfDictionary ) {
			throw new Exception( Exception::NO_ROOT, 'PDF Root is not a dictionary.' );
		}
	}

	/**
	 * Whether an xref section or an object starts at an offset.
	 *
	 * @param int $offset Offset as recorded in the file.
	 * @return bool
	 */
	private function starts_section( int $offset ) : bool {
		$length = $this->parser->get_length();
		if ( $offset < 0 || $offset >= $length ) {
			return false;
		}

		return 1 === preg_match( '/^(?:xref\b|\d+\s+\d+\s+obj\b)/', $this->parser->read_bytes( $offset, min( 32, $length - $offset ) ) );
	}

	/**
	 * Read every cross-reference section from the newest to the oldest.
	 *
	 * An object keeps the first entry found, so the newest revision wins, and a
	 * free entry hides the object from older revisions.
	 *
	 * @param int $start Offset of the newest section.
	 * @throws Exception When a section is unreadable or the chain loops.
	 */
	private function read_chain( int $start ) : void {
		$seen  = [];
		$next  = $start;
		$first = true;

		while ( null !== $next ) {
			$offset = $next + $this->base;
			if ( isset( $seen[ $offset ] ) ) {
				throw new Exception( Exception::PREV_CYCLE, 'PDF cross-reference sections loop through /Prev.' );
			}
			$seen[ $offset ] = true;
			++$this->sections;

			[ $kinds, $fields, $trailer ] = $this->read_section( $offset );

			if ( [] === $this->kinds ) {
				$this->kinds  = $kinds;
				$this->fields = $fields;
			} else {
				foreach ( $kinds as $number => $kind ) {
					if ( ! isset( $this->kinds[ $number ] ) ) {
						$this->kinds[ $number ]  = $kind;
						$this->fields[ $number ] = $fields[ $number ];
					}
				}
			}
			if ( $first ) {
				$this->trailer = array_diff_key( $trailer, array_flip( self::XREF_STREAM_KEYS ) );
				$first         = false;
			}

			$next = isset( $trailer['Prev'] ) ? self::int_of( $trailer['Prev'], Exception::BAD_XREF ) : null;
			if ( 0 === $next ) {
				$next = null;
			}
		}
	}

	/**
	 * Read one cross-reference section: a table, or a stream.
	 *
	 * @param int $offset Absolute offset of the section.
	 * @return array{0: array<int, int>, 1: array<int, int>, 2: array<string, PdfType>} Kinds, fields and trailer entries.
	 * @throws Exception When the section is malformed.
	 */
	private function read_section( int $offset ) : array {
		$this->parser->seek( $offset );
		if ( 'xref' !== $this->parser->token() ) {
			return $this->read_xref_stream( $offset );
		}

		$kinds  = [];
		$fields = [];
		$zeroed = [];
		$first  = $this->parser->token();
		while ( 'trailer' !== $first ) {
			$count = $this->parser->token();
			if ( ! is_string( $first ) || ! ctype_digit( $first ) || ! is_string( $count ) || ! ctype_digit( $count ) ) {
				throw new Exception( Exception::BAD_XREF, 'PDF cross-reference table is malformed.' );
			}
			$first = (int) $first;
			for ( $i = 0; $i < (int) $count; $i++ ) {
				$entry_offset = $this->parser->token();
				$generation   = $this->parser->token();
				$status       = $this->parser->token();
				if ( ! is_string( $entry_offset ) || ! ctype_digit( $entry_offset ) || ! is_string( $generation ) || ! ctype_digit( $generation ) || ( 'n' !== $status && 'f' !== $status ) ) {
					throw new Exception( Exception::BAD_XREF, 'PDF cross-reference entry is malformed.' );
				}
				// An entry in use at offset 0 is stored as free, and a cross-reference stream can't fill it in.
				$number            = $first + $i;
				$kinds[ $number ]  = ( 'n' === $status && (int) $entry_offset > 0 ? 1 : 0 ) | ( (int) $generation << 2 );
				$fields[ $number ] = (int) $entry_offset;
				if ( 'n' === $status && 0 === (int) $entry_offset ) {
					$zeroed[ $number ] = true;
				} else {
					unset( $zeroed[ $number ] );
				}
			}
			$first = $this->parser->token();
		}

		$trailer = $this->parser->readValue();
		if ( ! $trailer instanceof PdfDictionary ) {
			throw new Exception( Exception::BAD_XREF, 'PDF trailer is malformed.' );
		}
		$entries = $trailer->value;
		if ( isset( $entries['Encrypt'] ) ) {
			$this->encrypted = true;
		}

		// A hybrid file lists compressed objects as free in the table and keeps their entries in a stream.
		if ( isset( $entries['XRefStm'] ) ) {
			$stream_offset = self::int_of( $entries['XRefStm'], Exception::BAD_XREF ) + $this->base;

			[ $stream_kinds, $stream_fields ] = $this->read_xref_stream( $stream_offset );
			foreach ( $stream_kinds as $number => $kind ) {
				if ( ! isset( $kinds[ $number ] ) || ( 0 === ( $kinds[ $number ] & 3 ) && ! isset( $zeroed[ $number ] ) ) ) {
					$kinds[ $number ]  = $kind;
					$fields[ $number ] = $stream_fields[ $number ];
				}
			}
		}

		return [ $kinds, $fields, $entries ];
	}

	/**
	 * Read a cross-reference stream.
	 *
	 * @param int $offset Absolute offset of the stream's object.
	 * @return array{0: array<int, int>, 1: array<int, int>, 2: array<string, PdfType>} Kinds, fields and trailer entries.
	 * @throws Exception When the stream is malformed.
	 */
	private function read_xref_stream( int $offset ) : array {
		try {
			[ , , $stream, $body ] = $this->parser->read_object_at( $offset );
		} catch ( Exception $error ) {
			throw new Exception( Exception::BAD_XREF, 'PDF cross-reference section is missing at its recorded offset.', $error );
		}
		if ( ! $stream instanceof PdfStream || 'XRef' !== self::name_of( $stream->value->value['Type'] ?? null ) ) {
			throw new Exception( Exception::BAD_XREF, 'PDF cross-reference stream is malformed.' );
		}
		$this->bodies[ $stream ] = $body;

		$entries = $stream->value->value;
		if ( isset( $entries['Encrypt'] ) ) {
			$this->encrypted = true;
		}

		$widths = $entries['W'] ?? null;
		if ( ! $widths instanceof PdfArray || 3 !== count( $widths->value ) ) {
			throw new Exception( Exception::BAD_XREF, 'PDF cross-reference stream has no valid /W.' );
		}
		$widths = array_map( fn( $width ) => self::int_of( $width, Exception::BAD_XREF ), array_values( $widths->value ) );
		if ( max( $widths ) > 8 || 0 === array_sum( $widths ) ) {
			throw new Exception( Exception::BAD_XREF, 'PDF cross-reference stream has an invalid /W.' );
		}

		$size  = self::int_of( $entries['Size'] ?? null, Exception::BAD_XREF );
		$index = $entries['Index'] ?? PdfArray::create( [ PdfNumeric::create( 0 ), PdfNumeric::create( $size ) ] );
		if ( ! $index instanceof PdfArray || 0 !== count( $index->value ) % 2 ) {
			throw new Exception( Exception::BAD_XREF, 'PDF cross-reference stream has an invalid /Index.' );
		}

		$data      = $this->decode_body( $stream );
		$position  = 0;
		$row_width = array_sum( $widths );
		$kinds     = [];
		$fields    = [];

		foreach ( array_chunk( array_values( $index->value ), 2 ) as [ $first, $count ] ) {
			$first = self::int_of( $first, Exception::BAD_XREF );
			$count = self::int_of( $count, Exception::BAD_XREF );
			if ( $count > intdiv( strlen( $data ) - $position, $row_width ) ) {
				throw new Exception( Exception::BAD_XREF, 'PDF cross-reference stream is shorter than its /Index.' );
			}

			for ( $number = $first; $number < $first + $count; $number++ ) {
				$type = 1;
				if ( $widths[0] > 0 ) {
					$type      = self::read_int( $data, $position, $widths[0] );
					$position += $widths[0];
				}
				$field2    = self::read_int( $data, $position, $widths[1] );
				$position += $widths[1];
				$field3    = self::read_int( $data, $position, $widths[2] );
				$position += $widths[2];

				if ( $field3 > 0xFFFFFFFF ) {
					throw new Exception( Exception::BAD_XREF, 'PDF cross-reference stream has an out-of-range field.' );
				}
				// Types above 2, and objects in the file at offset 0, are references to the null object.
				$kinds[ $number ]  = ( $type <= 2 && ( 1 !== $type || $field2 > 0 ) ? $type : 0 ) | ( $field3 << 2 );
				$fields[ $number ] = $field2;
			}
		}

		return [ $kinds, $fields, $entries ];
	}

	/**
	 * Read a big-endian unsigned integer.
	 *
	 * @param string $data     Bytes.
	 * @param int    $position Offset of the first byte.
	 * @param int    $width    Number of bytes.
	 * @return int
	 * @throws Exception When the value doesn't fit.
	 */
	private static function read_int( string $data, int $position, int $width ) : int {
		$value = 0;
		for ( $i = 0; $i < $width; $i++ ) {
			if ( $value > ( PHP_INT_MAX >> 8 ) ) {
				throw new Exception( Exception::BAD_XREF, 'PDF cross-reference stream has an out-of-range field.' );
			}
			$value = ( $value << 8 ) | ord( $data[ $position + $i ] );
		}

		return $value;
	}

	/**
	 * Require a direct non-negative integer.
	 *
	 * @param PdfType|null $value  Value to check.
	 * @param string       $reason Exception reason if it isn't one.
	 * @return int
	 * @throws Exception When the value is anything else.
	 */
	private static function int_of( ?PdfType $value, string $reason ) : int {
		if ( ! $value instanceof PdfNumeric || ! is_int( $value->value ) || $value->value < 0 ) {
			throw new Exception( $reason, 'PDF has an invalid integer where one is required.' );
		}

		return $value->value;
	}

	/**
	 * Parse an object from the file or from an object stream.
	 *
	 * @param int $number Object number.
	 * @return PdfType
	 * @throws Exception When the object can't be read.
	 */
	private function read_object( int $number ) : PdfType {
		$kind = $this->kinds[ $number ] ?? 0;

		if ( 1 === ( $kind & 3 ) ) {
			[ $found, $generation, $value, $body ] = $this->parser->read_object_at( $this->fields[ $number ] + $this->base );
			if ( $found !== $number || $generation !== $kind >> 2 ) {
				throw new Exception( Exception::BAD_OFFSET, 'PDF cross-reference entry and object header disagree.' );
			}
			if ( null !== $body ) {
				$this->bodies[ $value ] = $body;
			}

			return $value;
		}

		if ( 2 === ( $kind & 3 ) ) {
			return $this->read_compressed_object( $number, $this->fields[ $number ], $kind >> 2 );
		}

		return new PdfNull();
	}

	/**
	 * Parse an object that lives in an object stream.
	 *
	 * @param int $number    Object number.
	 * @param int $container Object number of the object stream.
	 * @param int $index     Position in the object stream.
	 * @return PdfType
	 * @throws Exception When the object stream is invalid or disagrees with the cross-reference.
	 */
	private function read_compressed_object( int $number, int $container, int $index ) : PdfType {
		[ $data, $members ] = $this->load_container( $container );

		if ( ! isset( $members[ 2 * $index + 3 ] ) || $members[ 2 * $index ] !== $number ) {
			throw new Exception( Exception::OBJECT_STREAM, 'PDF object stream disagrees with the cross-reference.' );
		}

		$start  = $members[ 2 * $index + 1 ];
		$parser = Parser::from_string( substr( $data, $start, $members[ 2 * $index + 3 ] - $start ) );
		$value  = $parser->readValue();
		$end    = $parser->token();
		if ( 'endobj' === $end ) {
			$end = $parser->token();
		}
		if ( ! $value instanceof PdfType || false !== $end ) {
			throw new Exception( Exception::OBJECT_STREAM, 'PDF object stream member is malformed.' );
		}

		return $value;
	}

	/**
	 * Decode an object stream, or take it from the cache.
	 *
	 * @param int $container Object number of the object stream.
	 * @return array{0: string, 1: int[]} Decoded data, and a flat list of each member's number and start offset, with an end marker.
	 * @throws Exception When the object stream is invalid.
	 */
	private function load_container( int $container ) : array {
		if ( isset( $this->containers[ $container ] ) ) {
			$entry = $this->containers[ $container ];
			unset( $this->containers[ $container ] );
			$this->containers[ $container ] = $entry;

			return $entry;
		}

		if ( 1 !== ( ( $this->kinds[ $container ] ?? 0 ) & 3 ) || isset( $this->loading[ $container ] ) ) {
			throw new Exception( Exception::OBJECT_STREAM, 'PDF object stream reference is invalid.' );
		}

		$this->loading[ $container ] = true;
		try {
			$stream  = $this->read_object( $container );
			$entries = $stream instanceof PdfStream ? $stream->value->value : [];
			if ( ! $stream instanceof PdfStream || 'ObjStm' !== self::name_of( $this->resolve( $entries['Type'] ?? null ) ) ) {
				throw new Exception( Exception::OBJECT_STREAM, 'PDF object stream is malformed.' );
			}

			$first = self::int_of( $this->resolve( $entries['First'] ?? null ), Exception::OBJECT_STREAM );
			$count = self::int_of( $this->resolve( $entries['N'] ?? null ), Exception::OBJECT_STREAM );
			try {
				$data = $this->decode_body( $stream );
			} catch ( Exception $error ) {
				throw new Exception( Exception::OBJECT_STREAM, 'PDF object stream could not be decoded.', $error );
			}
		} finally {
			unset( $this->loading[ $container ] );
		}

		if ( $first > strlen( $data ) ) {
			throw new Exception( Exception::OBJECT_STREAM, 'PDF object stream header is malformed.' );
		}
		$header = preg_split( '/[\x00\x09-\x0d ]+/', trim( substr( $data, 0, $first ), "\x00\x09\x0a\x0c\x0d " ), -1, PREG_SPLIT_NO_EMPTY );
		if ( count( $header ) !== 2 * $count ) {
			throw new Exception( Exception::OBJECT_STREAM, 'PDF object stream header is malformed.' );
		}

		$members  = [];
		$previous = -1;
		foreach ( array_chunk( $header, 2 ) as [ $number, $offset ] ) {
			if ( ! ctype_digit( $number ) || ! ctype_digit( $offset ) || (int) $offset <= $previous || $first + (int) $offset >= strlen( $data ) ) {
				throw new Exception( Exception::OBJECT_STREAM, 'PDF object stream header is malformed.' );
			}
			$previous  = (int) $offset;
			$members[] = (int) $number;
			$members[] = $first + $previous;
		}
		array_push( $members, 0, strlen( $data ) );

		$this->containers[ $container ] = [ $data, $members ];
		$this->container_bytes         += strlen( $data );
		while ( $this->container_bytes > self::CONTAINER_BUDGET && count( $this->containers ) > 1 ) {
			$oldest                 = array_key_first( $this->containers );
			$this->container_bytes -= strlen( $this->containers[ $oldest ][0] );
			unset( $this->containers[ $oldest ] );
		}

		return $this->containers[ $container ];
	}

	/**
	 * Read a stream's stored bytes.
	 *
	 * @param PdfStream $stream Stream.
	 * @return string
	 * @throws Exception When the body can't be read.
	 */
	private function read_body( PdfStream $stream ) : string {
		if ( ! isset( $this->bodies[ $stream ] ) ) {
			return (string) $stream->getStream();
		}

		return $this->parser->read_bytes( $this->bodies[ $stream ], $this->body_length( $stream ) );
	}

	/**
	 * Length of the stored bytes of a stream parsed from the file, checked against the file.
	 *
	 * @param PdfStream $stream Stream with a recorded start in the file.
	 * @return int
	 * @throws Exception When the length is invalid, the stream runs past the file, or `endstream` doesn't follow it.
	 */
	private function body_length( PdfStream $stream ) : int {
		$start  = $this->bodies[ $stream ];
		$length = self::int_of( $this->resolve( $stream->value->value['Length'] ?? null ), Exception::BAD_STREAM );
		if ( $start + $length >= $this->parser->get_length() ) {
			throw new Exception( Exception::BAD_STREAM, 'PDF stream is longer than the file.' );
		}

		$this->parser->seek( $start + $length );
		if ( 'endstream' !== $this->parser->token() || 'endobj' !== $this->parser->token() ) {
			throw new Exception( Exception::BAD_STREAM, 'PDF stream /Length disagrees with the file.' );
		}

		return $length;
	}

	/**
	 * Undo a stream's filters.
	 *
	 * @param PdfStream $stream Stream.
	 * @return string
	 * @throws Exception For a filter other than FlateDecode, or invalid data.
	 */
	private function decode_body( PdfStream $stream ) : string {
		$entries = $stream->value->value;
		$data    = $this->read_body( $stream );

		$filters = $this->resolve( $entries['Filter'] ?? null );
		$filters = $filters instanceof PdfArray ? $filters->value : ( $filters instanceof PdfNull ? [] : [ $filters ] );
		$params  = $this->resolve( $entries['DecodeParms'] ?? null );
		$params  = $params instanceof PdfArray ? array_values( $params->value ) : [ $params ];

		foreach ( array_values( $filters ) as $i => $filter ) {
			if ( 'FlateDecode' !== self::name_of( $this->resolve( $filter ) ) ) {
				throw new Exception( Exception::UNSUPPORTED, 'PDF stream uses a filter that is not supported here.' );
			}

			$data = @gzuncompress( $data, self::MAX_DECODED ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- corrupt data is reported by the exception below.
			if ( false === $data ) {
				throw new Exception( Exception::BAD_STREAM, 'PDF stream is not valid Flate data or is too large.' );
			}

			$parameters = $this->resolve( $params[ $i ] ?? null );
			if ( $parameters instanceof PdfDictionary ) {
				$data = $this->undo_predictor( $data, $parameters );
			} elseif ( ! $parameters instanceof PdfNull ) {
				throw new Exception( Exception::BAD_STREAM, 'PDF stream has invalid decode parameters.' );
			}
		}

		return $data;
	}

	/**
	 * Undo the PNG predictors of a Flate stream.
	 *
	 * @param string        $data       Inflated data.
	 * @param PdfDictionary $parameters Decode parameters.
	 * @return string
	 * @throws Exception For the TIFF predictor, or data that doesn't fit the parameters.
	 */
	private function undo_predictor( string $data, PdfDictionary $parameters ) : string {
		$entries   = $parameters->value;
		$predictor = isset( $entries['Predictor'] ) ? self::int_of( $this->resolve( $entries['Predictor'] ), Exception::BAD_STREAM ) : 1;
		if ( 1 === $predictor ) {
			return $data;
		}
		if ( $predictor < 10 || $predictor > 15 ) {
			throw new Exception( Exception::UNSUPPORTED, 'PDF stream uses a predictor that is not supported here.' );
		}

		$columns = isset( $entries['Columns'] ) ? self::int_of( $this->resolve( $entries['Columns'] ), Exception::BAD_STREAM ) : 1;
		$colours = isset( $entries['Colors'] ) ? self::int_of( $this->resolve( $entries['Colors'] ), Exception::BAD_STREAM ) : 1;
		$bits    = isset( $entries['BitsPerComponent'] ) ? self::int_of( $this->resolve( $entries['BitsPerComponent'] ), Exception::BAD_STREAM ) : 8;
		if ( $columns < 1 || $columns > 1000000 || $colours < 1 || $colours > 32 || ! in_array( $bits, [ 1, 2, 4, 8, 16 ], true ) ) {
			throw new Exception( Exception::BAD_STREAM, 'PDF stream has invalid predictor parameters.' );
		}

		$width = intdiv( $columns * $colours * $bits + 7, 8 );
		$pixel = intdiv( $colours * $bits + 7, 8 );
		if ( 0 !== strlen( $data ) % ( $width + 1 ) ) {
			throw new Exception( Exception::BAD_STREAM, 'PDF stream does not fit its predictor row length.' );
		}

		$previous = str_repeat( "\x00", $width );
		$output   = '';
		$length   = strlen( $data );
		for ( $offset = 0; $offset < $length; ) {
			$filter  = ord( $data[ $offset++ ] );
			$row     = substr( $data, $offset, $width );
			$offset += $width;
			if ( $filter > 4 ) {
				throw new Exception( Exception::BAD_STREAM, 'PDF stream has an invalid predictor row.' );
			}

			for ( $i = 0; $i < $width && 0 !== $filter; $i++ ) {
				$left     = $i >= $pixel ? ord( $row[ $i - $pixel ] ) : 0;
				$above    = ord( $previous[ $i ] );
				$diagonal = $i >= $pixel ? ord( $previous[ $i - $pixel ] ) : 0;

				$row[ $i ] = chr(
					( ord( $row[ $i ] ) + match ( $filter ) {
						1 => $left,
						2 => $above,
						3 => intdiv( $left + $above, 2 ),
						default => self::paeth( $left, $above, $diagonal ),
					} ) & 255
				);
			}

			$output  .= $row;
			$previous = $row;
		}

		return $output;
	}

	/**
	 * Paeth predictor from the PNG specification.
	 *
	 * @param int $left     Byte to the left.
	 * @param int $above    Byte above.
	 * @param int $diagonal Byte above and to the left.
	 * @return int
	 */
	private static function paeth( int $left, int $above, int $diagonal ) : int {
		$distance_left     = abs( $above - $diagonal );
		$distance_above    = abs( $left - $diagonal );
		$distance_diagonal = abs( $left + $above - 2 * $diagonal );

		if ( $distance_left <= $distance_above && $distance_left <= $distance_diagonal ) {
			return $left;
		}

		return $distance_above <= $distance_diagonal ? $above : $diagonal;
	}

	/**
	 * Every object reachable from the trailer, each parsed once.
	 *
	 * Objects come in the order they are found, with the catalog first. A stream
	 * is yielded as a PdfStream, with its body left in the file.
	 *
	 * @return \Generator<int, PdfType> Source object number => value.
	 * @throws Exception When an object can't be read.
	 */
	public function reachable() : \Generator {
		$seen  = [];
		$queue = new \SplQueue();
		foreach ( $this->trailer as $entry ) {
			$this->enqueue_references( $entry, $seen, $queue );
		}

		while ( ! $queue->isEmpty() ) {
			$number = $queue->dequeue();

			$value = $this->get( $number );
			yield $number => $value;

			$this->enqueue_references( $value, $seen, $queue );
		}
	}

	/**
	 * Queue the objects a value refers to that haven't been queued before.
	 *
	 * @param PdfType   $value Value.
	 * @param array     $seen  Numbers queued so far, by number.
	 * @param \SplQueue $queue Numbers waiting to be read.
	 */
	private function enqueue_references( PdfType $value, array &$seen, \SplQueue $queue ) : void {
		foreach ( self::descendants( $value ) as $inner ) {
			if ( ! $inner instanceof PdfIndirectObjectReference ) {
				continue;
			}

			$number = $inner->value;
			if ( isset( $seen[ $number ] ) || ! $this->has( $number ) || $this->generation( $number ) !== $inner->generationNumber ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- FPDI property.
				continue;
			}
			$seen[ $number ] = true;
			$queue->enqueue( $number );
		}
	}

	/**
	 * A value and every value nested inside it, without recursion.
	 *
	 * A stream counts as its dictionary. References are not followed.
	 *
	 * @param PdfType $value Value.
	 * @return \Generator<int, PdfType>
	 */
	public static function descendants( PdfType $value ) : \Generator {
		$pending = [ $value instanceof PdfStream ? $value->value : $value ];
		while ( [] !== $pending ) {
			$current = array_pop( $pending );
			yield $current;

			if ( $current instanceof PdfDictionary || $current instanceof PdfArray ) {
				array_push( $pending, ...array_values( $current->value ) );
			}
		}
	}

	/**
	 * Look for signatures: the AcroForm's /SigFlags, then any /ByteRange.
	 *
	 * @return bool
	 */
	private function detect_signature() : bool {
		$catalog = $this->read_object( $this->trailer['Root']->value );
		if ( $catalog instanceof PdfDictionary ) {
			$acroform = $this->resolve( $catalog->value['AcroForm'] ?? null );
			$flags    = $acroform instanceof PdfDictionary ? $this->resolve( $acroform->value['SigFlags'] ?? null ) : null;
			if ( $flags instanceof PdfNumeric && is_int( $flags->value ) && ( $flags->value & 1 ) ) {
				return true;
			}
		}

		foreach ( $this->reachable() as $value ) {
			foreach ( self::descendants( $value ) as $inner ) {
				if ( $inner instanceof PdfDictionary && ( $inner->value['ByteRange'] ?? null ) instanceof PdfArray ) {
					return true;
				}
			}
		}

		return false;
	}
}
