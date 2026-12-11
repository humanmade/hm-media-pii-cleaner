<?php
/**
 * PDF sanitization orchestration: rewrites the file, runs the verification
 * gate, and records the outcome.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Pdf;

use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Status;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Limits;

/**
 * Bootstrap PDF-sanitization hooks. Currently a no-op — the dispatcher calls
 * sanitize_attachment() directly — reserved for future hook wiring.
 */
function bootstrap() {}

/**
 * Sanitize a PDF attachment in place: rewrite it without metadata, scripts
 * and attachments, verify the result, and replace the file at its existing
 * path only if verification passes.
 *
 * Encrypted and signed files are never rewritten. On failure the attachment
 * is flagged and, when quarantine is on, its public files are quarantined by
 * Status\set_status(), preventing the original URL from remaining live.
 *
 * @param int        $attachment_id Attachment post ID.
 * @param bool       $dry_run       If true, compute and return the outcome without
 *                                  writing to disk or persisting status meta.
 * @param array|null $metadata      Attachment metadata containing generated JPEG previews.
 * @return array{ok: bool, reason: string, status: string} Outcome, also recorded to
 *                                                          post-meta (unless $dry_run).
 */
function sanitize_attachment( int $attachment_id, bool $dry_run = false, ?array $metadata = null ) : array {
	$path  = get_attached_file( $attachment_id );
	$state = $path ? Storage\state( $path ) : 'missing';

	if ( 'missing' === $state ) {
		return finish( $attachment_id, $dry_run, HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL, false );
	}

	if ( 'unknown' === $state ) {
		$reason = Storage\handler_for( $path )->unsupported_reason( $path );
		$detail = '' !== $reason ? $reason : 'Attachment file could not be read.';

		return finish( $attachment_id, $dry_run, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $detail, false );
	}
	$metadata ??= wp_get_attachment_metadata( $attachment_id ) ?: [];

	if ( ! class_exists( Rewrite\Document::class, false ) ) {
		return finish( $attachment_id, $dry_run, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, 'The PDF library (setasign/fpdi) is not installed.', false );
	}

	if ( ! $dry_run ) {
		Status\mark_in_progress( $attachment_id );
	}

	try {
		// One budget, worked out before the file is read, covers the source and the output. The output is checked against it too, so a file that passed is never refused after the rewrite.
		$memory_usage = memory_get_usage( true );
		$budget       = Limits\processing_limit_for_mime( HM_MEDIA_PII_CLEANER_PDF_MIME, null, $memory_usage );
		$size         = Limits\assert_file_processable( $path, HM_MEDIA_PII_CLEANER_PDF_MIME, $budget );
		$document     = Rewrite\Document::open( $path );
		Limits\assert_pdf_objects_processable( $document->get_object_count(), $size, null, $memory_usage );

		$refusal = refusal_detail( Rewrite\classify_document( $document ) );
		if ( '' !== $refusal ) {
			return finish( $attachment_id, $dry_run, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $refusal, false );
		}

		$overrides = Rewrite\Policy::overrides( $document, $largest_image );
		Limits\assert_pdf_images_processable( $largest_image, $size, null, $memory_usage );
		$output       = Rewrite\Writer::write( $document, $overrides );
		$source_pages = count_pages( $document );
		$document     = null;
		Limits\assert_data_processable( $output, HM_MEDIA_PII_CLEANER_PDF_MIME, $budget );
	} catch ( Limits\Too_Large_Exception $e ) {
		return finish( $attachment_id, $dry_run, HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, Status\too_large_detail( $attachment_id, $e ), false );
	} catch ( Rewrite\Exception $e ) {
		return finish( $attachment_id, $dry_run, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, refusal_detail( 'unreadable', $e ), false );
	} catch ( \RuntimeException $e ) {
		return finish( $attachment_id, $dry_run, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, 'PDF rewrite failed: ' . $e->getMessage(), false );
	}

	$verification = verify( $source_pages, $output );

	if ( ! $verification['ok'] ) {
		return finish( $attachment_id, $dry_run, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $verification['reason'], false );
	}

	$detail = 'PDF rewritten without metadata, scripts or attachments.';

	if ( ! $dry_run ) {
		if ( ! write_file( $path, $output ) ) {
			return finish( $attachment_id, false, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, 'Sanitized PDF could not be safely written.', false );
		}
	}

	$preview_result = Images\sanitize_pdf_preview_images( $attachment_id, $metadata, $dry_run );
	if ( ! $preview_result['ok'] ) {
		if ( isset( $preview_result['too_large'] ) ) {
			return finish( $attachment_id, $dry_run, HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $preview_result['detail'], false );
		}

		if ( ! $dry_run ) {
			$removed = Images\remove_pdf_preview_images( $attachment_id, $metadata );
			$preview_result['detail'] .= $removed
				? ' Generated preview files were removed.'
				: ' One or more unsafe preview files could not be removed.';
		}
		return finish( $attachment_id, $dry_run, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, $preview_result['detail'], false );
	}
	$detail .= ' ' . $preview_result['detail'];

	return finish( $attachment_id, $dry_run, HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, $detail, true );
}

/**
 * Why a PDF isn't rewritten, as the detail stored with its status.
 *
 * @param string                 $result Result of Rewrite\classify_document(), or `unreadable`.
 * @param Rewrite\Exception|null $error  What went wrong, for an unreadable file.
 * @return string Empty when the file can be rewritten.
 */
function refusal_detail( string $result, ?Rewrite\Exception $error = null ) : string {
	return match ( $result ) {
		'encrypted' => "Encrypted PDF; can't be cleaned without the password. Review and replace it manually.",
		'signed' => 'Signed PDF; cleaning would invalidate the signature. Review and replace it manually.',
		'dynamic_xfa' => "Dynamic XFA form; its content exists only in the XFA data, which can't be kept safely. Review and replace it manually.",
		'unreadable' => "Couldn't read the PDF structure (" . ( $error ? $error->get_reason() : 'unreadable' ) . ').',
		default => '',
	};
}

/**
 * Write sanitized PDF bytes atomically and verify the committed replacement.
 *
 * @param string $path Destination path.
 * @param string $data Bytes to write.
 */
function write_file( string $path, string $data ) : bool {
	return Storage\write( $path, $data );
}

/**
 * Persist (unless dry-run) and return a sanitize_attachment() outcome.
 *
 * An unavailable or too-large outcome for an attachment that is already
 * flagged, failed or quarantined leaves its status alone, and the outcome
 * reports that status. A dry run reports the same outcome without writing it.
 *
 * @param int    $attachment_id Attachment post ID.
 * @param bool   $dry_run       Whether to skip persisting status meta.
 * @param string $status        Status constant to record.
 * @param string $reason        Detail/reason text.
 * @param bool   $ok            Whether this counts as an overall success.
 * @return array{ok: bool, reason: string, status: string}
 */
function finish( int $attachment_id, bool $dry_run, string $status, string $reason, bool $ok ) : array {
	if ( HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE === $status ) {
		if ( ! Status\record_unavailable( $attachment_id, $reason, $dry_run ) ) {
			$status = Status\get_status( $attachment_id ) ?: HM_MEDIA_PII_CLEANER_STATUS_FLAGGED;
			$reason = Status\unchanged_unavailable_detail( $attachment_id );
		}
	} elseif ( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE === $status ) {
		if ( ! Status\record_too_large( $attachment_id, $reason, $dry_run ) ) {
			$status  = Status\get_status( $attachment_id ) ?: HM_MEDIA_PII_CLEANER_STATUS_FLAGGED;
			$reason .= sprintf( ' The attachment is already %s, so its status is left unchanged.', Files\is_quarantined( $attachment_id ) ? 'quarantined' : $status );
		}
	} elseif ( ! $dry_run ) {
		Status\set_status( $attachment_id, $status, $reason );
	}
	return [
		'ok' => $ok,
		'reason' => $reason,
		'status' => $status,
	];
}
