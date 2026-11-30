<?php
/**
 * What the rewrite removes from a PDF.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Pdf\Rewrite;

use HM\MediaPiiCleaner\Fields;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\XmpFilter;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfHexString;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfString;
use setasign\Fpdi\PdfParser\Type\PdfType;

/**
 * Works out the Writer overrides that clean a document.
 *
 * It reads every object reachable from the catalog once and removes:
 *
 * - /Info entries that aren't on the allowlist, and the whole dictionary if nothing is left;
 * - personal data in XMP packets, by replacing each /Type /Metadata stream with its filtered form;
 * - /PieceInfo, /AA and /AF entries, wherever they are;
 * - JavaScript: the name tree, the open action and link, field or outline actions that run it;
 * - embedded files and media: the name tree, /Collection, every /EF entry, and file attachment, rich media, screen and movie annotations;
 * - EXIF, XMP and IPTC segments in JPEG images, which are otherwise copied as stored;
 * - the /XFA entry of the AcroForm;
 * - author names and dates on markup annotations, and the /I info of article threads.
 *
 * Structure, links, bookmarks, form fields and page labels stay as they are.
 */
final class Policy {

	/**
	 * Entries removed from every dictionary.
	 */
	private const STRIPPED_KEYS = [ 'PieceInfo', 'AA', 'AF', 'EF' ];

	/**
	 * Annotation subtypes that embed a file or media, and so are removed.
	 */
	private const EMBEDDED_SUBTYPES = [ 'FileAttachment', 'RichMedia', 'Screen', 'Movie' ];

	/**
	 * Annotation subtypes that carry an author name (/T) and a modification date (/M).
	 */
	private const MARKUP_SUBTYPES = [ 'Text', 'FreeText', 'Line', 'Square', 'Circle', 'Polygon', 'PolyLine', 'Highlight', 'Underline', 'Squiggly', 'StrikeOut', 'Stamp', 'Caret', 'Ink', 'Sound', 'Redact', 'Popup' ];

	/**
	 * Most actions followed along a /Next chain.
	 */
	private const MAX_ACTION_CHAIN = 64;

	/**
	 * Document to clean.
	 *
	 * @var Document
	 */
	private Document $document;

	/**
	 * Replacement or deleted objects, by source number.
	 *
	 * @var array<int, PdfType|null>
	 */
	private array $objects = [];

	/**
	 * Changed dictionary entries of streams, by source number.
	 *
	 * @var array<int, array<string, PdfType|null>>
	 */
	private array $keys = [];

	/**
	 * Functions that clean the bytes of a stream, by source number.
	 *
	 * @var array<int, callable>
	 */
	private array $streams = [];

	/**
	 * Length in bytes of the longest DCTDecode image stream found.
	 *
	 * @var int
	 */
	private int $largest_image = 0;

	/**
	 * What each object is, from where it was first found: catalog, names, acroform, threads, thread, annots or annot. An object that is none of these has no entry.
	 *
	 * @var array<int, string>
	 */
	private array $roles = [];

	/**
	 * Source objects to read, in the order they were found.
	 *
	 * @var int[]
	 */
	private array $queue = [];

	/**
	 * Source objects found so far.
	 *
	 * @var array<int, true>
	 */
	private array $found = [];

	/**
	 * Work out the Writer overrides for a document.
	 *
	 * @param Document $document      Document to clean.
	 * @param int|null $largest_image Set to the length of the longest DCTDecode image stream.
	 * @return array The overrides for Writer::write().
	 * @throws Exception When an object can't be read.
	 */
	public static function overrides( Document $document, ?int &$largest_image = null ) : array {
		try {
			$policy    = new self( $document );
			$overrides = $policy->build();
		} catch ( \Throwable $error ) {
			throw Exception::wrap( $error );
		}

		$largest_image = $policy->largest_image;

		return $overrides;
	}

	/**
	 * @param Document $document Document to clean.
	 */
	private function __construct( Document $document ) {
		$this->document = $document;
	}

	/**
	 * Read the document and collect the overrides.
	 *
	 * @return array
	 */
	private function build() : array {
		$trailer = $this->document->get_trailer()->value;

		$this->discover( $trailer['Root'], 'catalog' );
		for ( $position = 0; $position < count( $this->queue ); $position++ ) {
			$this->process( $this->queue[ $position ] );
		}

		$overrides = [
			'objects' => $this->objects,
			'keys'    => $this->keys,
			'streams' => $this->streams,
			'trailer' => [ 'Info' => $this->clean_info( $trailer['Info'] ?? null ) ],
		];
		if ( $this->declares_pdfa_1( $trailer['Root']->value ) ) {
			$overrides['classic'] = true;
		}

		return $overrides;
	}

	/**
	 * Clean one reachable object.
	 *
	 * @param int $number Source object number.
	 */
	private function process( int $number ) : void {
		if ( array_key_exists( $number, $this->objects ) && null === $this->objects[ $number ] ) {
			return;
		}

		$value = $this->document->get( $number );
		$role  = $this->roles[ $number ] ?? 'any';

		if ( ! $value instanceof PdfStream ) {
			$clean = $this->clean( $value, $role );
			if ( $clean !== $value ) {
				$this->objects[ $number ] = $clean;
			}

			return;
		}

		if ( 'Metadata' === Document::name_of( $this->document->resolve( $value->value->value['Type'] ?? null ) ) ) {
			$this->clean_metadata_stream( $number, $value );

			return;
		}

		if ( $this->document->is_jpeg_image( $value ) ) {
			$this->streams[ $number ] = [ $this, 'strip_jpeg' ];
			$this->largest_image      = max( $this->largest_image, $this->document->get_stream_length( $value ) );
		}

		$clean = $this->clean_dictionary( $value->value, $role );
		if ( $clean !== $value->value ) {
			$this->keys[ $number ] = $this->changed_entries( $value->value, $clean );
		}
	}

	/**
	 * Remove EXIF, XMP and IPTC segments from a JPEG image, without re-encoding it.
	 *
	 * A JPEG that can't be walked is returned as it is, and the verifier then flags the file.
	 *
	 * @param string $jpeg JPEG file bytes.
	 * @return string
	 */
	public function strip_jpeg( string $jpeg ) : string {
		try {
			return Images\strip_jpeg_metadata( $jpeg )['data'];
		} catch ( \RuntimeException $error ) {
			return $jpeg;
		}
	}

	/**
	 * Clean a value, returning the same object when nothing changes.
	 *
	 * @param PdfType $value Value.
	 * @param string  $role  What the value is.
	 * @return PdfType
	 */
	private function clean( PdfType $value, string $role ) : PdfType {
		if ( $value instanceof PdfDictionary ) {
			return $this->clean_dictionary( $value, $role );
		}
		if ( $value instanceof PdfArray ) {
			return $this->clean_array( $value, $role );
		}
		if ( $value instanceof PdfIndirectObjectReference ) {
			$this->discover( $value, $role );
		}

		return $value;
	}

	/**
	 * Apply the rules for dictionaries.
	 *
	 * @param PdfDictionary $dictionary Dictionary.
	 * @param string        $role       What the dictionary is.
	 * @return PdfDictionary
	 */
	private function clean_dictionary( PdfDictionary $dictionary, string $role ) : PdfDictionary {
		$entries = $this->remove_keys( $dictionary->value, self::STRIPPED_KEYS );
		$entries = $this->remove_javascript_actions( $entries, 'catalog' === $role ? [ 'A', 'OpenAction' ] : [ 'A' ] );
		$entries = $this->clean_catalog( $entries, $role );
		$entries = $this->clean_names( $entries, $role );
		$entries = $this->clean_acroform( $entries, $role );
		$entries = $this->clean_thread( $entries, $role );
		$entries = $this->clean_markup_annotation( $entries );

		foreach ( $entries as $key => $value ) {
			$clean = $this->clean( $value, $this->child_role( $role, $key ) );
			if ( $clean !== $value ) {
				$entries[ $key ] = $clean;
			}
		}

		return $entries === $dictionary->value ? $dictionary : PdfDictionary::create( $entries );
	}

	/**
	 * Clean the elements of an array, leaving annotations that embed files or media out of /Annots.
	 *
	 * @param PdfArray $elements_in Array.
	 * @param string   $role  What the array is.
	 * @return PdfArray
	 */
	private function clean_array( PdfArray $elements_in, string $role ) : PdfArray {
		$element_role = [
			'annots'  => 'annot',
			'threads' => 'thread',
		][ $role ] ?? 'any';

		$elements = [];
		foreach ( $elements_in->value as $element ) {
			if ( 'annots' === $role && $this->is_embedded_content( $element ) ) {
				continue;
			}
			$elements[] = $this->clean( $element, $element_role );
		}

		return $elements === $elements_in->value ? $elements_in : PdfArray::create( $elements );
	}

	/**
	 * Role of the value of a dictionary entry.
	 *
	 * @param string $role Role of the dictionary.
	 * @param string $key  Entry key.
	 * @return string
	 */
	private function child_role( string $role, string $key ) : string {
		if ( 'Annots' === $key ) {
			return 'annots';
		}
		if ( 'catalog' === $role ) {
			return [
				'Names'    => 'names',
				'AcroForm' => 'acroform',
				'Threads'  => 'threads',
			][ $key ] ?? 'any';
		}

		return 'any';
	}

	/**
	 * Queue an object for cleaning.
	 *
	 * @param PdfIndirectObjectReference $reference Reference.
	 * @param string                     $role      What the object is.
	 */
	private function discover( PdfIndirectObjectReference $reference, string $role ) : void {
		$number = $reference->value;
		if ( ! $this->document->has( $number ) ) {
			return;
		}

		if ( 'any' !== $role && ! isset( $this->roles[ $number ] ) ) {
			$this->roles[ $number ] = $role;
		}
		if ( ! isset( $this->found[ $number ] ) ) {
			$this->found[ $number ] = true;
			$this->queue[]          = $number;
		}
	}

	/**
	 * Remove entries.
	 *
	 * @param array    $entries Dictionary entries.
	 * @param string[] $keys    Keys to remove.
	 * @return array
	 */
	private function remove_keys( array $entries, array $keys ) : array {
		return array_diff_key( $entries, array_flip( $keys ) );
	}

	/**
	 * Remove actions that run JavaScript.
	 *
	 * @param array    $entries Dictionary entries.
	 * @param string[] $keys    Entries that hold an action.
	 * @return array
	 */
	private function remove_javascript_actions( array $entries, array $keys ) : array {
		foreach ( $keys as $key ) {
			if ( isset( $entries[ $key ] ) && $this->is_javascript_action( $entries[ $key ] ) ) {
				unset( $entries[ $key ] );
			}
		}

		return $entries;
	}

	/**
	 * Whether an action, or any action chained after it with /Next, runs JavaScript.
	 *
	 * @param PdfType $action Action, or a destination.
	 * @return bool
	 */
	private function is_javascript_action( PdfType $action ) : bool {
		$pending = [ $action ];
		for ( $steps = 0; [] !== $pending && $steps < self::MAX_ACTION_CHAIN; $steps++ ) {
			$current = $this->document->resolve( array_pop( $pending ) );
			if ( ! $current instanceof PdfDictionary ) {
				continue;
			}
			if ( 'JavaScript' === Document::name_of( $this->document->resolve( $current->value['S'] ?? null ) ) ) {
				return true;
			}

			$next = $this->document->resolve( $current->value['Next'] ?? null );
			array_push( $pending, ...( $next instanceof PdfArray ? array_values( $next->value ) : [ $next ] ) );
		}

		return false;
	}

	/**
	 * Remove attached and associated files from the catalog.
	 *
	 * @param array  $entries Dictionary entries.
	 * @param string $role    What the dictionary is.
	 * @return array
	 */
	private function clean_catalog( array $entries, string $role ) : array {
		return 'catalog' === $role ? $this->remove_keys( $entries, [ 'Collection' ] ) : $entries;
	}

	/**
	 * Remove the JavaScript and embedded file name trees.
	 *
	 * @param array  $entries Dictionary entries.
	 * @param string $role    What the dictionary is.
	 * @return array
	 */
	private function clean_names( array $entries, string $role ) : array {
		return 'names' === $role ? $this->remove_keys( $entries, [ 'JavaScript', 'EmbeddedFiles' ] ) : $entries;
	}

	/**
	 * Remove the XFA form from the AcroForm, keeping its fields.
	 *
	 * @param array  $entries Dictionary entries.
	 * @param string $role    What the dictionary is.
	 * @return array
	 */
	private function clean_acroform( array $entries, string $role ) : array {
		return 'acroform' === $role ? $this->remove_keys( $entries, [ 'XFA' ] ) : $entries;
	}

	/**
	 * Remove the info dictionary from an article thread.
	 *
	 * @param array  $entries Dictionary entries.
	 * @param string $role    What the dictionary is.
	 * @return array
	 */
	private function clean_thread( array $entries, string $role ) : array {
		return 'thread' === $role ? $this->remove_keys( $entries, [ 'I' ] ) : $entries;
	}

	/**
	 * Remove the author name and modification date of a markup annotation.
	 *
	 * Widgets and fields are left alone: their /T is the field name.
	 *
	 * @param array $entries Dictionary entries.
	 * @return array
	 */
	private function clean_markup_annotation( array $entries ) : array {
		$subtype = Document::name_of( $this->document->resolve( $entries['Subtype'] ?? null ) );
		if ( ! in_array( $subtype, self::MARKUP_SUBTYPES, true ) ) {
			return $entries;
		}
		if ( 'Annot' !== Document::name_of( $this->document->resolve( $entries['Type'] ?? null ) ) && ! isset( $entries['Rect'] ) ) {
			return $entries;
		}

		return $this->remove_keys( $entries, [ 'T', 'M' ] );
	}

	/**
	 * Whether a value is an annotation that embeds a file or media, or a reference to one.
	 *
	 * An annotation found this way is deleted, so other references to it become null.
	 *
	 * @param PdfType $value Element of an /Annots array.
	 * @return bool
	 */
	private function is_embedded_content( PdfType $value ) : bool {
		$annotation = $this->document->resolve( $value );
		if ( ! $annotation instanceof PdfDictionary || ! in_array( Document::name_of( $this->document->resolve( $annotation->value['Subtype'] ?? null ) ), self::EMBEDDED_SUBTYPES, true ) ) {
			return false;
		}

		if ( $value instanceof PdfIndirectObjectReference ) {
			$this->objects[ $value->value ] = null;
		}

		return true;
	}

	/**
	 * Replace an XMP stream with its filtered form, or delete it if nothing is left.
	 *
	 * @param int       $number Source object number.
	 * @param PdfStream $stream The /Type /Metadata stream.
	 */
	private function clean_metadata_stream( int $number, PdfStream $stream ) : void {
		try {
			$packet = XmpFilter\filter_xmp_packet( $this->document->decode( $stream ) );
		} catch ( \Throwable $error ) {
			$packet = XmpFilter\EMPTY_PACKET;
		}

		if ( XmpFilter\EMPTY_PACKET === $packet ) {
			$this->objects[ $number ] = null;

			return;
		}

		$entries = $this->remove_keys( $stream->value->value, [ 'Filter', 'DecodeParms', 'Length', 'DL', 'F', 'FFilter', 'FDecodeParms' ] );

		$this->objects[ $number ] = PdfStream::create( PdfDictionary::create( $entries ), $packet );
	}

	/**
	 * Entries of a dictionary that a cleaned copy removes or changes.
	 *
	 * @param PdfDictionary $original Dictionary as read.
	 * @param PdfDictionary $clean    Cleaned copy.
	 * @return array<string, PdfType|null> New value by key, null for a removed entry.
	 */
	private function changed_entries( PdfDictionary $original, PdfDictionary $clean ) : array {
		$changed = [];
		foreach ( $original->value as $key => $value ) {
			if ( ! array_key_exists( $key, $clean->value ) ) {
				$changed[ $key ] = null;
			} elseif ( $clean->value[ $key ] !== $value ) {
				$changed[ $key ] = $clean->value[ $key ];
			}
		}

		return $changed;
	}

	/**
	 * A new Info dictionary holding only the allowed entries.
	 *
	 * @param PdfType|null $info /Info value of the trailer.
	 * @return PdfDictionary|null Null when nothing is left.
	 */
	private function clean_info( ?PdfType $info ) : ?PdfDictionary {
		$source = $this->document->resolve( $info );
		if ( ! $source instanceof PdfDictionary ) {
			return null;
		}

		$kept = [];
		foreach ( Fields\pdf_info_keys() as $key ) {
			$value = $this->document->resolve( $source->value[ $key ] ?? null );
			if ( ( $value instanceof PdfString && '' !== trim( $value->value ) ) || ( $value instanceof PdfHexString && '' !== trim( $value->value ) ) ) {
				$kept[ $key ] = $value;
			}
		}

		return [] === $kept ? null : PdfDictionary::create( $kept );
	}

	/**
	 * Whether the catalog's XMP says the file is PDF/A-1.
	 *
	 * PDF/A-1 forbids object streams, so such a file is written with a classic table.
	 *
	 * @param int $root Source number of the catalog.
	 * @return bool
	 */
	private function declares_pdfa_1( int $root ) : bool {
		$catalog = $this->document->get( $root );
		if ( ! $catalog instanceof PdfDictionary ) {
			return false;
		}

		$metadata = $this->document->resolve( $catalog->value['Metadata'] ?? null );
		if ( ! $metadata instanceof PdfStream ) {
			return false;
		}

		try {
			$xmp = $this->document->decode( $metadata );
		} catch ( Exception $error ) {
			return false;
		}

		return 1 === preg_match( '/pdfaid:part\s*(?:=\s*["\']1["\']|>\s*1\s*<)/', $xmp );
	}
}
