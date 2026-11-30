<?php
/**
 * Upload-time dispatch: routes newly-generated attachment metadata to the
 * per-MIME-type sanitizer, and rejects obviously-unsafe uploads up front.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Dispatcher;

use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Video;
use HM\MediaPiiCleaner\Ooxml;
use HM\MediaPiiCleaner\Limits;
use HM\MediaPiiCleaner\Storage;

/**
 * Bootstrap dispatcher hooks.
 */
function bootstrap() {
	add_filter( 'wp_handle_upload_prefilter', __NAMESPACE__ . '\\reject_unsafe_upload' );
	// EWWW hooks this filter at priorities 8 and 15. Where it is active, sanitize
	// supported images before optimization, then run the normal idempotent pass
	// afterward to catch anything an optimizer introduced or rewrote. Without it
	// the second pass would only repeat the first.
	if ( defined( 'EWWW_IMAGE_OPTIMIZER_VERSION' ) ) {
		add_filter( 'wp_generate_attachment_metadata', __NAMESPACE__ . '\\sanitize_images_before_ewww', 7, 2 );
	}
	add_filter( 'wp_generate_attachment_metadata', __NAMESPACE__ . '\\sanitize_and_verify', 20, 2 );
}

/**
 * Sanitize image formats EWWW processes before its upload-time callbacks.
 * PDFs and formats EWWW does not optimize remain on the priority-20 pass.
 * Types left out by the `hm_media_pii_cleaner_mime_types` filter are skipped.
 *
 * @param array $metadata      Attachment metadata, per wp_generate_attachment_metadata.
 * @param int   $attachment_id Attachment post ID.
 * @return array
 */
function sanitize_images_before_ewww( array $metadata, int $attachment_id ) : array {
	$mime = get_post_mime_type( $attachment_id );

	if ( in_array( $mime, [ 'image/jpeg', 'image/png', 'image/webp' ], true ) ) {
		return sanitize_and_verify( $metadata, $attachment_id );
	}

	return $metadata;
}

/**
 * Cheap pre-attachment reject for files this plugin can't safely handle at all.
 *
 * This runs before an attachment exists, so no sanitization happens here —
 * only a hard reject for uploads over the configured maximum size and for
 * structurally unsafe uploads (e.g. unparseable PDFs). An upload that only
 * exceeds what the current memory limit allows is accepted, and recorded as too
 * large to check when processing it is attempted.
 *
 * @param array $file Upload data, per wp_handle_upload_prefilter.
 * @return array
 */
function reject_unsafe_upload( array $file ) : array {
	$mime    = (string) ( $file['type'] ?? '' );
	$enabled = Limits\is_enabled_mime( $mime );

	if ( $enabled ) {
		$size = false;
		if ( isset( $file['tmp_name'] ) && is_file( $file['tmp_name'] ) ) {
			clearstatcache( true, $file['tmp_name'] );
			$size = filesize( $file['tmp_name'] );
		} elseif ( isset( $file['size'] ) && is_numeric( $file['size'] ) ) {
			$size = (int) $file['size'];
		}

		if ( false !== $size ) {
			$error = Limits\size_error( $size, $mime, configured_only: true );
			if ( '' !== $error ) {
				$file['error'] = sprintf(
					/* translators: %s: explanation of the active resource limit. */
					__( 'This upload cannot be safely sanitized: %s', 'hm-media-pii-cleaner' ),
					$error
				);
				return $file;
			}
		}
	}

	if ( HM_MEDIA_PII_CLEANER_PDF_MIME !== $mime || ! $enabled ) {
		return $file;
	}

	if ( ! is_readable( $file['tmp_name'] ) ) {
		return $file;
	}

	$header = file_get_contents( $file['tmp_name'], false, null, 0, 5 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

	if ( '%PDF-' !== $header ) {
		$file['error'] = __( 'This does not appear to be a valid PDF file.', 'hm-media-pii-cleaner' );
	}

	return $file;
}

/**
 * Route a newly-generated attachment's metadata to the matching sanitizer.
 * Attachments of a type left out by the `hm_media_pii_cleaner_mime_types`
 * filter are returned untouched and get no status.
 *
 * @param array $metadata      Attachment metadata, per wp_generate_attachment_metadata.
 * @param int   $attachment_id Attachment post ID.
 * @return array
 */
function sanitize_and_verify( array $metadata, int $attachment_id ) : array {
	$mime = get_post_mime_type( $attachment_id );

	if ( ! Limits\is_enabled_mime( (string) $mime ) ) {
		return $metadata;
	}

	Limits\raise_memory_limit();
	Storage\flush_cache();

	$metadata = Images\filter_attachment_metadata( $metadata );

	switch ( $mime ) {
		case 'image/jpeg':
			Images\sanitize_jpeg_attachment( $attachment_id, $metadata );
			break;

		case 'image/png':
			Images\sanitize_png_attachment( $attachment_id, $metadata );
			break;

		case 'image/webp':
			Images\sanitize_webp_attachment( $attachment_id, $metadata );
			break;

		case 'image/gif':
			Images\sanitize_gif_attachment( $attachment_id, $metadata );
			break;

		case 'image/svg+xml':
			Images\sanitize_svg_attachment( $attachment_id );
			break;

		case HM_MEDIA_PII_CLEANER_PDF_MIME:
			Pdf\sanitize_attachment( $attachment_id, false, $metadata );
			break;

		case 'video/mp4':
		case 'video/quicktime':
			Video\sanitize_video_attachment( $attachment_id, $metadata );
			break;

		case 'application/vnd.openxmlformats-officedocument.wordprocessingml.document':
		case 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet':
		case 'application/vnd.openxmlformats-officedocument.presentationml.presentation':
			Ooxml\sanitize_ooxml_attachment( $attachment_id, $metadata );
			break;
	}

	return $metadata;
}
