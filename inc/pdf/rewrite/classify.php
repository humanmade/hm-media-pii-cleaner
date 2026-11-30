<?php
/**
 * Sorting PDFs into those the rewrite can clean and those it refuses.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Pdf\Rewrite;

/**
 * Say whether a PDF file can be cleaned.
 *
 * @param string $path Path of the PDF.
 * @return string `ok`, `encrypted`, `signed`, or `unreadable` when its structure can't be read.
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
 * @return string `ok`, `encrypted`, `signed`, or `unreadable` when its objects can't be read.
 */
function classify_document( Document $document ) : string {
	if ( $document->is_encrypted() ) {
		return 'encrypted';
	}

	try {
		return $document->is_signed() ? 'signed' : 'ok';
	} catch ( Exception $error ) {
		return 'unreadable';
	}
}
