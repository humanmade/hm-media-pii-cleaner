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
 * Is a path that exists a file that belongs to an attachment?
 *
 * The path's storage handler decides, so a directory that a broken row points at
 * is never moved or deleted.
 *
 * @param string $path Path that exists.
 * @return bool
 */
function is_attachment_file( string $path ) : bool {
	return Storage\handler_for( $path )->is_attachment_file( $path );
}

/**
 * Describe paths that exist but aren't files and were left alone.
 *
 * @param int $skipped Number of paths left alone.
 * @return string Sentence with a leading space, or an empty string when none were skipped.
 */
function not_files_note( int $skipped ) : string {
	return $skipped > 0 ? sprintf( ' %d path(s) that are not files were left in place.', $skipped ) : '';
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
 * Get the directory that holds the quarantine directories of newly quarantined attachments.
 *
 * It is the HM_MEDIA_PII_CLEANER_QUARANTINE_DIR constant when that is defined,
 * and a directory in the system temporary directory otherwise. The
 * `hm_media_pii_cleaner_quarantine_dir` filter can replace either.
 *
 * @return string Directory path or stream URL, without a trailing slash unless the host's setting has one.
 */
function quarantine_base_dir() : string {
	$constant = defined( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR' ) ? HM_MEDIA_PII_CLEANER_QUARANTINE_DIR : '';
	$default  = is_string( $constant ) && '' !== $constant
		? $constant
		: trailingslashit( get_temp_dir() ) . HM_MEDIA_PII_CLEANER_QUARANTINE_DIRNAME;

	/**
	 * Filter the directory that holds quarantined files.
	 *
	 * Quarantined files still contain the metadata that was being removed, so use
	 * a location that is private and persistent, and never one that is served
	 * publicly, such as a directory under uploads. A `s3://` location in a private
	 * bucket or prefix works with S3 Uploads. Attachments that are already
	 * quarantined keep the directory recorded for them.
	 *
	 * @param string $directory Directory path or stream URL. The default is the HM_MEDIA_PII_CLEANER_QUARANTINE_DIR constant, or a directory in the system temporary directory when that is not defined.
	 */
	$directory = apply_filters( 'hm_media_pii_cleaner_quarantine_dir', $default );

	if ( ! is_string( $directory ) || '' === $directory ) {
		_doing_it_wrong(
			'hm_media_pii_cleaner_quarantine_dir',
			esc_html( 'The filter must return a non-empty string. The unfiltered quarantine directory is used.' ),
			'1.0.0'
		);

		return $default;
	}

	return $directory;
}

/**
 * Is quarantine using the system temporary directory because no location is configured?
 *
 * @return bool False when the constant or the `hm_media_pii_cleaner_quarantine_dir` filter sets the location.
 */
function quarantine_dir_is_default_temp() : bool {
	$constant = defined( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR' ) ? HM_MEDIA_PII_CLEANER_QUARANTINE_DIR : '';

	return ( ! is_string( $constant ) || '' === $constant )
		&& quarantine_base_dir() === trailingslashit( get_temp_dir() ) . HM_MEDIA_PII_CLEANER_QUARANTINE_DIRNAME;
}

/**
 * Move public files for an unsafe attachment to the quarantine directory.
 *
 * The destination is set by `quarantine_base_dir()`. Each file is renamed into the quarantine when both paths are local. Otherwise
 * it is copied, and its public source is deleted only once the copy is verified.
 * The quarantine record is written only when every public file is confirmed gone.
 *
 * A path that exists but isn't a file, such as a directory, isn't the
 * attachment's to move and is left in place.
 *
 * Nothing is copied or deleted, and no record is written, while the state of
 * any file can't be confirmed, and the move stops at the first copy that fails
 * or delete that isn't confirmed. A later run tries again, and skips files an
 * earlier run already moved.
 *
 * The quarantine directory's storage handler prepares the directory and names
 * each destination file. An S3 Uploads quarantine directory is a key prefix, so
 * it is never created, and its files keep their basenames: they share one
 * directory, where basenames are unique.
 *
 * If the quarantine directory can't be created, public files whose handler
 * allows it are deleted without a copy: leaving a known unsafe file at its
 * uploads URL is worse than requiring restoration from a backup. Other files,
 * such as S3 Uploads objects, are left in place and no record is written,
 * because deleting one without a copy can't be undone and the render guard
 * keeps its URL hidden.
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
	$skipped = 0;
	foreach ( attachment_file_paths( $attachment_id ) as $path ) {
		$state = Storage\state( $path );

		if ( 'present' === $state ) {
			if ( is_attachment_file( $path ) ) {
				$paths[] = $path;
			} else {
				++$skipped;
			}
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
			'detail' => 'No public attachment files remained to quarantine.' . not_files_note( $skipped ),
		];
	}

	$directory   = trailingslashit( quarantine_base_dir() ) . $attachment_id;
	$handler     = Storage\handler_for( $directory );
	$unsupported = $handler->unsupported_reason( $directory );

	if ( '' !== $unsupported ) {
		return [
			'ok'     => false,
			'detail' => sprintf( 'The quarantine directory is %s; quarantine will be retried.', $unsupported ) . not_files_note( $skipped ),
		];
	}

	if ( ! $handler->prepare_directory( $directory ) ) {
		foreach ( $paths as $path ) {
			if ( ! Storage\handler_for( $path )->can_delete_without_copy( $path ) ) {
				return [
					'ok'     => false,
					'detail' => 'Could not create the quarantine directory, so the files were left in place and their URLs stay hidden. Set the hm_media_pii_cleaner_quarantine_dir filter or HM_MEDIA_PII_CLEANER_QUARANTINE_DIR to a private s3:// location, or disable quarantine.' . not_files_note( $skipped ),
				];
			}
		}

		$result = delete_unquarantinable_files( $paths, $attachment_id );

		$result['detail'] .= not_files_note( $skipped );

		return $result;
	}

	foreach ( $paths as $path ) {
		$destination = $handler->unique_destination( $directory, $path );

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
		'detail' => 'Public attachment files were quarantined.' . not_files_note( $skipped ),
	];
}

/**
 * Last-resort removal when no private copy can be created. This deliberately
 * favours preventing a known metadata leak over retaining a public copy.
 *
 * Only files that are present are deleted, and a path that exists but isn't a
 * file is left in place. A file counts as removed only when `Storage\delete()`
 * confirms it is gone. When every file is removed and an
 * attachment ID is given, the quarantine record is set to `deleted`, so the
 * attachment counts as quarantined. Otherwise nothing is recorded.
 *
 * @param string[] $paths         Public file paths.
 * @param int      $attachment_id Attachment post ID, or 0 to leave the quarantine record alone.
 * @return array{ok: bool, detail: string}
 */
function delete_unquarantinable_files( array $paths, int $attachment_id = 0 ) : array {
	$failed  = [];
	$skipped = 0;
	foreach ( $paths as $path ) {
		$state = Storage\state( $path );

		if ( 'present' === $state && ! is_attachment_file( $path ) ) {
			++$skipped;
			continue;
		}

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
		'detail' => 'Unsafe public attachment files were removed because quarantine storage was unavailable.' . not_files_note( $skipped ),
	];
}
