<?php
/**
 * Sorting PDFs into those the rewrite can clean and those it refuses.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Pdf\Rewrite;

use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfBoolean;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;

/**
 * Say whether a PDF file can be cleaned.
 *
 * @param string $path Path of the PDF.
 * @return string `ok`, `encrypted`, `signed`, `dynamic_xfa`, or `unreadable` when its structure can't be read.
 */
function classify( string $path ) : string {
	try {
		return classify_document( Document::open( $path ) );
	} catch ( Exception $error ) {
		return 'unreadable';
	}
}

/**
 * Say whether an open PDF can be cleaned.
 *
 * @param Document $document Open document.
 * @return string `ok`, `encrypted`, `signed`, `dynamic_xfa`, or `unreadable` when its objects can't be read.
 */
function classify_document( Document $document ) : string {
	if ( $document->is_encrypted() ) {
		return 'encrypted';
	}

	try {
		if ( has_dynamic_xfa( $document ) ) {
			return 'dynamic_xfa';
		}

		return $document->is_signed() ? 'signed' : 'ok';
	} catch ( Exception $error ) {
		return 'unreadable';
	}
}

/**
 * Whether a form's content exists only in its XFA data.
 *
 * That is a catalog with /NeedsRendering true, or an AcroForm with an /XFA entry and no fields.
 * A form with fields is a static XFA form, and keeps the fields when /XFA is removed.
 *
 * @param Document $document Open document.
 * @return bool
 * @throws Exception When the catalog can't be read.
 */
function has_dynamic_xfa( Document $document ) : bool {
	$catalog = $document->get( $document->get_trailer()->value['Root']->value );
	if ( ! $catalog instanceof PdfDictionary ) {
		return false;
	}

	$needs_rendering = $document->resolve( $catalog->value['NeedsRendering'] ?? null );
	if ( $needs_rendering instanceof PdfBoolean && $needs_rendering->value ) {
		return true;
	}

	$acroform = $document->resolve( $catalog->value['AcroForm'] ?? null );
	if ( ! $acroform instanceof PdfDictionary || ! isset( $acroform->value['XFA'] ) ) {
		return false;
	}

	$fields = $document->resolve( $acroform->value['Fields'] ?? null );

	return ! $fields instanceof PdfArray || [] === $fields->value;
}
