<?php
/**
 * Writes a PDF holding only the objects reachable from the trailer.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Pdf\Rewrite;

use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfBoolean;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfHexString;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNull;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfString;
use setasign\Fpdi\PdfParser\Type\PdfType;

/**
 * Copies a document into a single new revision.
 *
 * It walks from the trailer's /Root and /Info and copies what it reaches, so
 * superseded revisions, unreferenced objects and linearization data are left
 * behind. Objects are renumbered from 1 in the order they are found. Streams
 * keep their stored bytes and filters, with /Length corrected, except that a
 * stream with no filter is Flate-compressed unless it is an image or XMP
 * metadata. Objects that aren't streams go into compressed object streams,
 * and a cross-reference stream locates everything, unless the output is classic.
 *
 * The overrides change what is copied. They have three optional parts:
 *
 * - `objects`: source object number => a PdfType that replaces the object (a
 *   PdfStream built with PdfStream::create() for a stream), or null to delete
 *   it. References to a deleted object become null.
 * - `keys`: source object number => [ key => PdfType|null ]. It sets or, with
 *   null, removes entries of that object's dictionary, or of a stream's
 *   dictionary. Keys are written as the reader holds them (names escaped).
 * - `streams`: source object number => callable( string $bytes ) : string. It
 *   changes the stored bytes of that stream as it is copied, with the filters
 *   as they are. The dictionary's /Length is set from the result.
 * - `trailer`: key => PdfType|null. It sets or removes `Root` or `Info`. A
 *   reference is followed; any other value is written as a new object.
 * - `classic`: true to write every object in the file under a classic
 *   cross-reference table, with no object streams. This is also the default
 *   for a source whose header is below 1.5, so the version is never raised.
 */
final class Writer {

	/**
	 * Most objects in one object stream.
	 */
	private const GROUP_SIZE = 100;

	/**
	 * Lowest PDF version that allows object streams and cross-reference streams.
	 */
	private const MIN_VERSION = '1.5';

	/**
	 * Document being copied.
	 *
	 * @var Document
	 */
	private Document $document;

	/**
	 * Replacement objects by source number; null deletes.
	 *
	 * @var array<int, PdfType|null>
	 */
	private array $replacements;

	/**
	 * Dictionary entry overrides by source number.
	 *
	 * @var array<int, array<string, PdfType|null>>
	 */
	private array $key_overrides;

	/**
	 * Whether to write a classic cross-reference table and no object streams.
	 *
	 * @var bool
	 */
	private bool $classic;

	/**
	 * Functions that change the stored bytes of a stream, by source number.
	 *
	 * @var array<int, callable>
	 */
	private array $stream_changes;

	/**
	 * Trailer entry overrides.
	 *
	 * @var array<string, PdfType|null>
	 */
	private array $trailer_overrides;

	/**
	 * New object number of each source object found so far.
	 *
	 * @var array<int|string, int>
	 */
	private array $numbers = [];

	/**
	 * Source objects in the order they were found; a new number is position + 1.
	 *
	 * @var array<int, int|string>
	 */
	private array $queue = [];

	/**
	 * Values for objects the overrides add, by synthetic key.
	 *
	 * @var array<string, PdfType>
	 */
	private array $added = [];

	/**
	 * Output so far.
	 *
	 * @var string
	 */
	private string $output = '';

	/**
	 * Cross-reference type of each new object (1 in the file, 2 in an object stream) in the low two bits, and its index in the object stream above.
	 *
	 * @var array<int, int>
	 */
	private array $kinds = [];

	/**
	 * Byte offset, or object stream number, of each new object.
	 *
	 * @var array<int, int>
	 */
	private array $fields = [];

	/**
	 * Encoded objects waiting to go into the next object stream: number and text.
	 *
	 * @var array<int, array{0: int, 1: string}>
	 */
	private array $group = [];

	/**
	 * Finished object streams: compressed data, first-offset and member numbers.
	 *
	 * @var array<int, array{data: string, first: int, members: int[]}>
	 */
	private array $containers = [];

	/**
	 * Copy the reachable objects of a document into a new PDF.
	 *
	 * @param Document $document  Document to copy.
	 * @param array    $overrides Optional `objects`, `keys` and `trailer` overrides.
	 * @return string The new PDF.
	 * @throws \InvalidArgumentException For an unknown override or key overrides on something that has no dictionary.
	 * @throws Exception When the document is encrypted, has no Root, or can't be read.
	 */
	public static function write( Document $document, array $overrides = [] ) : string {
		$unknown = array_diff( array_keys( $overrides ), [ 'objects', 'keys', 'streams', 'trailer', 'classic' ] );
		if ( $unknown ) {
			throw new \InvalidArgumentException( 'Unknown PDF rewrite override: ' . implode( ', ', $unknown ) );
		}

		$writer = new self( $document, $overrides );

		try {
			return $writer->run();
		} catch ( \InvalidArgumentException $error ) {
			throw $error;
		} catch ( \Throwable $error ) {
			throw Exception::wrap( $error );
		}
	}

	/**
	 * @param Document $document  Document to copy.
	 * @param array    $overrides Overrides.
	 */
	private function __construct( Document $document, array $overrides ) {
		$this->document          = $document;
		$this->replacements      = $overrides['objects'] ?? [];
		$this->key_overrides     = $overrides['keys'] ?? [];
		$this->stream_changes    = $overrides['streams'] ?? [];
		$this->trailer_overrides = $overrides['trailer'] ?? [];
		$this->classic           = ! empty( $overrides['classic'] ) || version_compare( $document->get_version(), self::MIN_VERSION, '<' );
	}

	/**
	 * Copy the document.
	 *
	 * @return string
	 * @throws Exception When the document can't be copied.
	 */
	private function run() : string {
		if ( $this->document->is_encrypted() ) {
			throw new Exception( Exception::ENCRYPTED, 'Encrypted PDFs cannot be copied.' );
		}

		$trailer = $this->document->get_trailer()->value;
		foreach ( $this->trailer_overrides as $key => $value ) {
			if ( null === $value ) {
				unset( $trailer[ $key ] );
			} else {
				$trailer[ $key ] = $value;
			}
		}

		$root = isset( $trailer['Root'] ) ? $this->reference_to( $trailer['Root'] ) : 'null';
		if ( 'null' === $root ) {
			throw new Exception( Exception::NO_ROOT, 'PDF has no Root to copy.' );
		}
		$info = isset( $trailer['Info'] ) ? $this->reference_to( $trailer['Info'] ) : 'null';

		$this->output = '%PDF-' . $this->document->get_version() . "\n%\xE2\xE3\xCF\xD3\n";

		for ( $position = 0; $position < count( $this->queue ); $position++ ) {
			$this->copy_object( $position + 1, $this->queue[ $position ] );
		}
		$this->flush_group();

		return $this->finish( $root, $info );
	}

	/**
	 * Write one object, or queue it for an object stream.
	 *
	 * @param int        $number New object number.
	 * @param int|string $key    Source object number, or the key of an added object.
	 * @throws \InvalidArgumentException For key overrides on something that has no dictionary.
	 */
	private function copy_object( int $number, int|string $key ) : void {
		if ( is_string( $key ) ) {
			$value = $this->added[ $key ];
		} elseif ( array_key_exists( $key, $this->replacements ) ) {
			$value = $this->replacements[ $key ];
		} else {
			$value = $this->document->get( $key );
		}

		if ( $value instanceof PdfStream ) {
			$this->write_stream( $number, $value, $this->with_key_overrides( $key, $value->value ), $key );

			return;
		}

		if ( $value instanceof PdfDictionary ) {
			$value = $this->with_key_overrides( $key, $value );
		} elseif ( isset( $this->key_overrides[ $key ] ) ) {
			throw new \InvalidArgumentException( 'Key overrides apply only to dictionaries and streams.' );
		}

		$text = $this->encode( $value );
		if ( $this->classic ) {
			$this->record( $number, 1, strlen( $this->output ) );
			$this->output .= "$number 0 obj\n$text\nendobj\n";

			return;
		}

		$this->group[] = [ $number, $text ];
		if ( count( $this->group ) >= self::GROUP_SIZE ) {
			$this->flush_group();
		}
	}

	/**
	 * Apply the key overrides of a source object to its dictionary.
	 *
	 * @param int|string    $key        Source object number, or the key of an added object.
	 * @param PdfDictionary $dictionary Dictionary as read.
	 * @return PdfDictionary The same dictionary when nothing changes, otherwise a copy.
	 */
	private function with_key_overrides( int|string $key, PdfDictionary $dictionary ) : PdfDictionary {
		if ( empty( $this->key_overrides[ $key ] ) ) {
			return $dictionary;
		}

		$entries = $dictionary->value;
		foreach ( $this->key_overrides[ $key ] as $name => $value ) {
			if ( null === $value ) {
				unset( $entries[ $name ] );
			} else {
				$entries[ $name ] = $value;
			}
		}

		return PdfDictionary::create( $entries );
	}

	/**
	 * Write a stream object with its stored bytes.
	 *
	 * @param int           $number     New object number.
	 * @param PdfStream     $stream     Stream whose body is copied.
	 * @param PdfDictionary $dictionary Dictionary to write, before /Length is set.
	 * @param int|string    $key        Source object number, or the key of an added object.
	 * @throws Exception When the stream is a cross-reference or object stream, or can't be read.
	 */
	private function write_stream( int $number, PdfStream $stream, PdfDictionary $dictionary, int|string $key ) : void {
		$entries = $dictionary->value;
		$type    = Document::name_of( $this->document->resolve( $entries['Type'] ?? null ) );
		if ( 'XRef' === $type || 'ObjStm' === $type ) {
			throw new Exception( Exception::STRUCTURAL_LEAK, 'A cross-reference or object stream is reachable from the document.' );
		}

		$bytes = $this->document->raw_stream( $stream );
		if ( isset( $this->stream_changes[ $key ] ) ) {
			$bytes = ( $this->stream_changes[ $key ] )( $bytes );
		}

		if ( $this->should_compress( $entries, $bytes ) ) {
			$compressed = gzcompress( $bytes );
			if ( false !== $compressed && strlen( $compressed ) < strlen( $bytes ) ) {
				$bytes             = $compressed;
				$entries['Filter'] = PdfName::create( 'FlateDecode' );
			}
		}

		unset( $entries['Length'] );
		$entries['Length'] = PdfNumeric::create( strlen( $bytes ) );

		// Appended in parts so a large body is not copied into a temporary string first.
		$this->record( $number, 1, strlen( $this->output ) );
		$this->output .= "$number 0 obj\n" . $this->encode( PdfDictionary::create( $entries ) ) . "\nstream\n";
		$this->output            .= $bytes;
		$this->output            .= "\nendstream\nendobj\n";
	}

	/**
	 * Whether a stream with no filter should be Flate-compressed.
	 *
	 * Images, XMP metadata and streams whose data lives outside the file are left alone.
	 *
	 * @param array  $entries Stream dictionary entries.
	 * @param string $bytes   Stored bytes.
	 * @return bool
	 */
	private function should_compress( array $entries, string $bytes ) : bool {
		if ( '' === $bytes || isset( $entries['Filter'] ) || isset( $entries['DecodeParms'] ) || isset( $entries['F'] ) ) {
			return false;
		}

		$type    = Document::name_of( $this->document->resolve( $entries['Type'] ?? null ) );
		$subtype = Document::name_of( $this->document->resolve( $entries['Subtype'] ?? null ) );

		return 'Metadata' !== $type && 'Image' !== $subtype;
	}

	/**
	 * Compress the waiting objects into an object stream.
	 */
	private function flush_group() : void {
		if ( [] === $this->group ) {
			return;
		}

		$header  = '';
		$body    = '';
		$members = [];
		foreach ( $this->group as [ $number, $text ] ) {
			$header   .= $number . ' ' . strlen( $body ) . ' ';
			$body     .= $text . "\n";
			$members[] = $number;
		}

		$this->containers[] = [
			'data'    => gzcompress( $header . $body ),
			'first'   => strlen( $header ),
			'members' => $members,
		];
		$this->group        = [];
	}

	/**
	 * Write the object streams and the cross-reference stream, and finish the file.
	 *
	 * @param string $root Reference to the catalog.
	 * @param string $info Reference to the Info dictionary, or `null`.
	 * @return string
	 */
	private function finish( string $root, string $info ) : string {
		if ( $this->classic ) {
			return $this->finish_classic( $root, $info );
		}

		$next = count( $this->queue ) + 1;

		foreach ( $this->containers as $container ) {
			$this->record( $next, 1, strlen( $this->output ) );
			foreach ( $container['members'] as $index => $member ) {
				$this->record( $member, 2, $next, $index );
			}

			$this->output .= "$next 0 obj\n<< /Type /ObjStm /N " . count( $container['members'] ) . ' /First ' . $container['first'] . ' /Filter /FlateDecode /Length ' . strlen( $container['data'] ) . " >>\nstream\n" . $container['data'] . "\nendstream\nendobj\n";
			++$next;
		}

		$xref_offset = strlen( $this->output );
		$this->record( $next, 1, $xref_offset );
		$size = $next + 1;

		$widest = max( 1, intdiv( strlen( decbin( max( $this->fields ) ) ) + 7, 8 ) );

		$rows = pack( 'C', 0 ) . str_repeat( "\x00", $widest ) . pack( 'n', 65535 );
		for ( $number = 1; $number < $size; $number++ ) {
			$rows .= pack( 'C', $this->kinds[ $number ] & 3 ) . substr( pack( 'J', $this->fields[ $number ] ), 8 - $widest ) . pack( 'n', $this->kinds[ $number ] >> 2 );
		}
		$rows = gzcompress( $rows );

		$id = bin2hex( random_bytes( 16 ) );

		$this->output .= "$next 0 obj\n<< /Type /XRef /Size $size /W [1 $widest 2] /Root $root"
			. ( 'null' === $info ? '' : " /Info $info" )
			. " /ID [<$id> <$id>] /Filter /FlateDecode /Length " . strlen( $rows ) . " >>\nstream\n" . $rows . "\nendstream\nendobj\n";

		$this->output .= "startxref\n$xref_offset\n%%EOF\n";

		return $this->output;
	}

	/**
	 * Note where an object is for the cross-reference.
	 *
	 * @param int $number Object number.
	 * @param int $type   1 for an object in the file, 2 for one in an object stream.
	 * @param int $field  Byte offset, or the number of the object stream.
	 * @param int $index  Position in the object stream.
	 */
	private function record( int $number, int $type, int $field, int $index = 0 ) : void {
		$this->kinds[ $number ]  = $type | ( $index << 2 );
		$this->fields[ $number ] = $field;
	}

	/**
	 * Write a classic cross-reference table and trailer, and finish the file.
	 *
	 * @param string $root Reference to the catalog.
	 * @param string $info Reference to the Info dictionary, or `null`.
	 * @return string
	 * @throws Exception When an offset doesn't fit a table entry.
	 */
	private function finish_classic( string $root, string $info ) : string {
		$size   = count( $this->queue ) + 1;
		$offset = strlen( $this->output );
		if ( $offset > 9999999999 ) {
			throw new Exception( Exception::LIMIT, 'PDF is too large for a classic cross-reference table.' );
		}

		$this->output .= "xref\n0 $size\n0000000000 65535 f \n";
		for ( $number = 1; $number < $size; $number++ ) {
			$this->output .= sprintf( "%010d 00000 n \n", $this->fields[ $number ] );
		}

		$id = bin2hex( random_bytes( 16 ) );

		$this->output .= "trailer\n<< /Size $size /Root $root" . ( 'null' === $info ? '' : " /Info $info" ) . " /ID [<$id> <$id>] >>\nstartxref\n$offset\n%%EOF\n";

		return $this->output;
	}

	/**
	 * Reference to the new object for a trailer value.
	 *
	 * @param PdfType $value A reference, or a direct value to write as a new object.
	 * @return string `N 0 R`, or `null` when the target is deleted or not in use.
	 */
	private function reference_to( PdfType $value ) : string {
		if ( $value instanceof PdfIndirectObjectReference ) {
			return $this->encode_reference( $value );
		}

		$key               = 'added-' . count( $this->added );
		$this->added[ $key ] = $value;

		return $this->number( $key ) . ' 0 R';
	}

	/**
	 * New number of a source object, assigning the next one on first sight.
	 *
	 * @param int|string $key Source object number, or the key of an added object.
	 * @return int
	 */
	private function number( int|string $key ) : int {
		if ( ! isset( $this->numbers[ $key ] ) ) {
			$this->queue[]         = $key;
			$this->numbers[ $key ] = count( $this->queue );
		}

		return $this->numbers[ $key ];
	}

	/**
	 * Write a reference to the new number of its target.
	 *
	 * @param PdfIndirectObjectReference $reference Reference as read.
	 * @return string
	 */
	private function encode_reference( PdfIndirectObjectReference $reference ) : string {
		$source = $reference->value;

		if ( array_key_exists( $source, $this->replacements ) ) {
			if ( null === $this->replacements[ $source ] ) {
				return 'null';
			}
		} elseif ( ! $this->document->has( $source ) || $this->document->generation( $source ) !== $reference->generationNumber ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- FPDI property.
			return 'null';
		}

		return $this->number( $source ) . ' 0 R';
	}

	/**
	 * Write a value as PDF syntax, with references pointing at the new numbers.
	 *
	 * @param PdfType $value Value.
	 * @return string
	 * @throws Exception For a value with no PDF syntax of its own, such as a stray keyword.
	 */
	private function encode( PdfType $value ) : string {
		return match ( true ) {
			$value instanceof PdfIndirectObjectReference => $this->encode_reference( $value ),
			$value instanceof PdfDictionary => $this->encode_dictionary( $value ),
			$value instanceof PdfArray => '[' . implode( ' ', array_map( [ $this, 'encode' ], $value->value ) ) . ']',
			$value instanceof PdfName => '/' . $value->value,
			$value instanceof PdfString => '(' . $value->value . ')',
			$value instanceof PdfHexString => '<' . $value->value . '>',
			$value instanceof PdfNumeric => self::format_number( $value->value ),
			$value instanceof PdfBoolean => $value->value ? 'true' : 'false',
			$value instanceof PdfNull => 'null',
			default => throw new Exception( Exception::BAD_OBJECT, 'PDF object holds a value that has no PDF syntax.' ),
		};
	}

	/**
	 * Write a dictionary, leaving out entries whose value is null.
	 *
	 * @param PdfDictionary $dictionary Dictionary.
	 * @return string
	 */
	private function encode_dictionary( PdfDictionary $dictionary ) : string {
		$parts = [];
		foreach ( $dictionary->value as $key => $entry ) {
			$text = $this->encode( $entry );
			if ( 'null' !== $text ) {
				$parts[] = "/$key $text";
			}
		}

		return '<< ' . implode( ' ', $parts ) . ' >>';
	}

	/**
	 * Write a number without an exponent.
	 *
	 * @param int|float $value Number.
	 * @return string
	 */
	private static function format_number( int|float $value ) : string {
		$number = json_encode( $value, JSON_THROW_ON_ERROR );
		if ( ! str_contains( $number, 'e' ) ) {
			return $number;
		}

		[ $mantissa, $exponent ] = explode( 'e', $number );
		$sign                    = '-' === $mantissa[0] ? '-' : '';
		[ $whole, $fraction ]    = array_pad( explode( '.', ltrim( $mantissa, '-' ) ), 2, '' );
		$digits                  = $whole . $fraction;
		$point                   = strlen( $whole ) + (int) $exponent;

		if ( $point <= 0 ) {
			return $sign . '0.' . str_repeat( '0', -$point ) . $digits;
		}
		if ( $point >= strlen( $digits ) ) {
			return $sign . str_pad( $digits, $point, '0' );
		}

		return $sign . substr( $digits, 0, $point ) . '.' . substr( $digits, $point );
	}
}
