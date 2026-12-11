<?php
/**
 * Mandatory verification gate for cleaned PDFs. A file is only treated as
 * sanitized if the output, read back from its own bytes, passes every check
 * here: nothing is inferred from the absence of byte patterns, which a
 * corrupt or truncated output would also show.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Pdf;

use HM\MediaPiiCleaner\Fields;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Pdf\Rewrite\Document;
use HM\MediaPiiCleaner\Pdf\Rewrite\Exception;
use HM\MediaPiiCleaner\XmpFilter;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfStream;

/**
 * Dictionary entries that must not be reachable in a cleaned PDF.
 */
const FORBIDDEN_KEYS = [ 'JavaScript', 'EmbeddedFiles', 'PieceInfo', 'XFA', 'AA', 'AF', 'EF' ];

/**
 * Annotation subtypes that must not be reachable in a cleaned PDF.
 */
const FORBIDDEN_SUBTYPES = [ 'FileAttachment', 'RichMedia', 'Screen', 'Movie' ];

/**
 * Verify the bytes of a cleaned PDF before it is trusted as clean.
 *
 * The source is passed as its page count so that the caller can release the
 * source document before the output is read back.
 *
 * @param int|null $source_pages Page count of the source, from count_pages(); null if its page tree loops.
 * @param string   $output       Bytes of the cleaned PDF.
 * @return array{ok: bool, reason: string}
 * @throws Exception When the output can't be held in a temporary stream because there is no room for it.
 */
function verify( ?int $source_pages, string $output ) : array {
	$document = null;

	try {
		$document = Document::from_string( $output );
		$problem  = verify_document( $document );

		if ( null === $problem ) {
			$output_pages = count_pages( $document );
			if ( null === $source_pages || null === $output_pages ) {
				$problem = 'The page tree loops, so its pages cannot be counted.';
			} elseif ( $source_pages !== $output_pages ) {
				$problem = "Page count mismatch: source had $source_pages, output has $output_pages.";
			}
		}
	} catch ( Exception $e ) {
		if ( Exception::TEMP_SPACE === $e->get_reason() ) {
			throw $e;
		}

		return fail( 'Cleaned output could not be read back (' . $e->get_reason() . ').' );
	} finally {
		$document?->close();
	}

	return null === $problem ? [
		'ok'     => true,
		'reason' => '',
	] : fail( $problem );
}

/**
 * Check a cleaned document for anything the cleaning should have removed.
 *
 * @param Document $document Cleaned document, read back from its bytes.
 * @return string|null The problem found, or null if there is none.
 * @throws Exception When an object can't be read.
 */
function verify_document( Document $document ) : ?string {
	if ( $document->is_encrypted() ) {
		return 'Output is encrypted.';
	}
	if ( 1 !== $document->get_section_count() ) {
		return 'Output has more than one revision.';
	}

	$info = $document->resolve( $document->get_trailer()->value['Info'] ?? null );
	if ( $info instanceof PdfDictionary && [] !== array_diff( array_keys( $info->value ), Fields\pdf_info_keys() ) ) {
		return 'Output Info dictionary has entries that are not allowed.';
	}

	foreach ( $document->reachable() as $value ) {
		if ( $value instanceof PdfStream && 'Metadata' === Document::name_of( $document->resolve( $value->value->value['Type'] ?? null ) ) && ! is_filtered_xmp( $document, $value ) ) {
			return 'Output has an XMP stream that is not in its filtered form.';
		}

		if ( $value instanceof PdfStream && $document->is_jpeg_image( $value ) && ! is_stripped_jpeg( $document, $value ) ) {
			return 'Output has a JPEG image that still has EXIF, XMP or IPTC metadata, or can\'t be checked.';
		}

		foreach ( Document::descendants( $value ) as $inner ) {
			if ( ! $inner instanceof PdfDictionary ) {
				continue;
			}
			$forbidden = array_intersect( FORBIDDEN_KEYS, array_keys( $inner->value ) );
			if ( [] !== $forbidden ) {
				return 'Output still has a /' . reset( $forbidden ) . ' entry.';
			}
			if ( 'JavaScript' === Document::name_of( $inner->value['S'] ?? null ) ) {
				return 'Output still has a JavaScript action.';
			}
			$subtype = Document::name_of( $inner->value['Subtype'] ?? null );
			if ( in_array( $subtype, FORBIDDEN_SUBTYPES, true ) && ( isset( $inner->value['Rect'] ) || 'Annot' === Document::name_of( $inner->value['Type'] ?? null ) ) ) {
				return "Output still has a /$subtype annotation.";
			}
		}
	}

	return null;
}

/**
 * Whether a JPEG image stream is unchanged by the metadata stripper, so it has nothing left to remove.
 *
 * The image is read in chunks, never as a whole.
 *
 * @param Document  $document Document the stream belongs to.
 * @param PdfStream $stream   The JPEG image stream.
 * @return bool
 */
function is_stripped_jpeg( Document $document, PdfStream $stream ) : bool {
	try {
		return Images\is_stripped_jpeg_stream(
			$document->get_stream_length( $stream ),
			static fn( int $offset, int $length ) : string => $document->read_stream_part( $stream, $offset, $length )
		);
	} catch ( \RuntimeException $e ) {
		return false;
	}
}

/**
 * Whether an XMP stream equals its own filtered form.
 *
 * @param Document  $document Document the stream belongs to.
 * @param PdfStream $stream   The /Type /Metadata stream.
 * @return bool
 */
function is_filtered_xmp( Document $document, PdfStream $stream ) : bool {
	try {
		$xmp = $document->decode( $stream );

		return XmpFilter\filter_xmp_packet( $xmp ) === $xmp;
	} catch ( \RuntimeException $e ) {
		return false;
	}
}

/**
 * Count the pages in a document's page tree.
 *
 * @param Document $document Document.
 * @return int|null The number of pages, or null if the page tree loops.
 * @throws Exception When a page tree node can't be read.
 */
function count_pages( Document $document ) : ?int {
	$catalog = $document->get( $document->get_trailer()->value['Root']->value );
	$stack   = $catalog instanceof PdfDictionary ? [ $catalog->value['Pages'] ?? null ] : [];
	$active  = [];
	$seen    = [];
	$pages   = 0;

	// The stack holds nodes to visit, and the number of a node whose children are all done.
	while ( [] !== $stack ) {
		$reference = array_pop( $stack );

		if ( is_int( $reference ) ) {
			unset( $active[ $reference ] );
			continue;
		}
		if ( $reference instanceof PdfIndirectObjectReference ) {
			$id = $reference->value;
			if ( isset( $active[ $id ] ) ) {
				return null;
			}
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ]   = true;
			$active[ $id ] = true;
			$stack[]       = $id;
		}

		$node = $document->resolve( $reference );
		if ( ! $node instanceof PdfDictionary ) {
			continue;
		}

		$kids = $document->resolve( $node->value['Kids'] ?? null );
		if ( $kids instanceof PdfArray ) {
			array_push( $stack, ...array_values( $kids->value ) );
		} else {
			++$pages;
		}
	}

	return $pages;
}

/**
 * Build a failed verification result.
 *
 * @param string $reason Human-readable failure reason.
 * @return array{ok: bool, reason: string}
 */
function fail( string $reason ) : array {
	return [
		'ok'     => false,
		'reason' => $reason,
	];
}
