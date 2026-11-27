<?php
/**
 * Attachment-level file handling: which files belong to an attachment, and
 * quarantine of an unsafe attachment's files. Reading, writing and deleting
 * files is done by the Storage functions.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Files;

use HM\MediaPiiCleaner\Storage;

/**
 * Return the paths replaced since the last call, and clear the list.
 *
 * @return string[]
 */
function take_replaced_paths() : array {
	return Storage\take_replaced_paths();
}

/**
 * Return every publicly-addressable file belonging to an attachment.
 *
 * WordPress keeps a large upload's unscaled source in `original_image` while
 * `_wp_attached_file` points to the scaled derivative. That source is exposed
 * through the REST media response, so it must be handled alongside sub-sizes.
 *
 * @param int         $attachment_id Attachment post ID.
 * @param array|null  $metadata Attachment metadata, fetched when omitted.
 * @return string[]
 */
function attachment_file_paths( int $attachment_id, ?array $metadata = null ) : array {
	$attached_file = get_attached_file( $attachment_id );

	if ( ! $attached_file ) {
		return [];
	}

	$metadata ??= wp_get_attachment_metadata( $attachment_id );
	$paths       = [ $attached_file ];
	$directory   = dirname( $attached_file );

	if ( ! empty( $metadata['original_image'] ) ) {
		$paths[] = $directory . '/' . wp_basename( $metadata['original_image'] );
	}

	if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
		foreach ( $metadata['sizes'] as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$paths[] = $directory . '/' . wp_basename( $size['file'] );
			}
		}
	}

	// Image edits retain earlier files under their original public URLs.
	$backups = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
	if ( is_array( $backups ) ) {
		foreach ( $backups as $backup ) {
			if ( ! empty( $backup['file'] ) && is_string( $backup['file'] ) ) {
				$paths[] = $directory . '/' . wp_basename( $backup['file'] );
			}
		}
	}

	return array_unique( $paths );
}

/**
 * Describe generated size files that were skipped because they don't exist.
 *
 * @param int $missing Number of skipped files.
 * @return string Sentence with a leading space, or an empty string when none were skipped.
 */
function missing_files_note( int $missing ) : string {
	return $missing > 0 ? sprintf( ' %d generated size file(s) not found; skipped.', $missing ) : '';
}

/**
 * Have this attachment's files been moved to quarantine?
 *
 * @param int $attachment_id Attachment post ID.
 * @return bool
 */
function is_quarantined( int $attachment_id ) : bool {
	return '' !== (string) get_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_QUARANTINE_META, true );
}

/**
 * Move public files for an unsafe attachment outside the document root.
 *
 * The destination can be overridden by hosts with a dedicated private volume.
 * Each file is renamed into the quarantine when both paths are local. Otherwise
 * it is copied, and its public source is deleted only once the copy is verified.
 * The quarantine record is written only when every public file is confirmed gone.
 *
 * Nothing is copied or deleted, and no record is written, while the state of
 * any file can't be confirmed, and the move stops at the first copy that fails
 * or delete that isn't confirmed. A later run tries again, and skips files an
 * earlier run already moved.
 *
 * If the quarantine directory can't be created, the public files are deleted
 * without a copy: leaving a known unsafe file at its uploads URL is worse than
 * requiring restoration from a backup.
 *
 * @param int $attachment_id Attachment post ID.
 * @return array{ok: bool, detail: string}
 */
function quarantine_attachment( int $attachment_id ) : array {
	if ( is_quarantined( $attachment_id ) ) {
		return [
			'ok'     => true,
			'detail' => 'Attachment files are already quarantined.',
		];
	}

	$paths   = [];
	$unknown = 0;
	foreach ( attachment_file_paths( $attachment_id ) as $path ) {
		$state = Storage\state( $path );

		if ( 'present' === $state ) {
			$paths[] = $path;
		} elseif ( 'unknown' === $state ) {
			++$unknown;
		}
	}

	if ( $unknown > 0 ) {
		return [
			'ok'     => false,
			'detail' => sprintf( 'Could not confirm the state of %d file(s); quarantine will be retried.', $unknown ),
		];
	}

	if ( empty( $paths ) ) {
		update_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_QUARANTINE_META, 'none' );

		return [
			'ok'     => true,
			'detail' => 'No public attachment files remained to quarantine.',
		];
	}

	$base_directory = defined( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR' )
		? HM_MEDIA_PII_CLEANER_QUARANTINE_DIR
		: dirname( ABSPATH ) . '/hm-media-pii-cleaner-quarantine';
	$directory      = trailingslashit( $base_directory ) . $attachment_id;

	if ( ! wp_mkdir_p( $directory ) ) {
		return delete_unquarantinable_files( $paths, $attachment_id );
	}

	@chmod( $base_directory, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- quarantine must not be world-readable; a failure here is non-fatal.
	@chmod( $directory, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- quarantine must not be world-readable; a failure here is non-fatal.

	foreach ( $paths as $path ) {
		$destination = $directory . '/' . wp_unique_filename( $directory, wp_basename( $path ) );

		if ( ! Storage\move_private( $path, $destination ) ) {
			return [
				'ok'     => false,
				'detail' => sprintf( 'Could not move %s to quarantine; quarantine will be retried.', $path ),
			];
		}
	}

	update_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_QUARANTINE_META, $directory );

	return [
		'ok'     => true,
		'detail' => 'Public attachment files were quarantined.',
	];
}

/**
 * Last-resort removal when no private copy can be created. This deliberately
 * favours preventing a known metadata leak over retaining a public copy.
 *
 * Only files that are present are deleted. A file counts as removed only when
 * `Storage\delete()` confirms it is gone. When every file is removed and an
 * attachment ID is given, the quarantine record is set to `deleted`, so the
 * attachment counts as quarantined. Otherwise nothing is recorded.
 *
 * @param string[] $paths         Public file paths.
 * @param int      $attachment_id Attachment post ID, or 0 to leave the quarantine record alone.
 * @return array{ok: bool, detail: string}
 */
function delete_unquarantinable_files( array $paths, int $attachment_id = 0 ) : array {
	$failed = [];
	foreach ( $paths as $path ) {
		$state = Storage\state( $path );

		if ( 'missing' === $state || ( 'present' === $state && Storage\delete( $path ) ) ) {
			continue;
		}

		$failed[] = $path;
	}

	if ( ! empty( $failed ) ) {
		return [
			'ok'     => false,
			'detail' => 'Could not remove unsafe public file(s): ' . implode( ', ', $failed ),
		];
	}

	if ( $attachment_id > 0 ) {
		update_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_QUARANTINE_META, 'deleted' );
	}

	return [
		'ok'     => true,
		'detail' => 'Unsafe public attachment files were removed because quarantine storage was unavailable.',
	];
}
