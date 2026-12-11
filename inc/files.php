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
 * Get the random suffix of the default quarantine directory's name.
 *
 * It is 16 hexadecimal characters, made once and kept in a network option, so
 * the name differs between installs and can't be guessed.
 *
 * @return string The suffix, or an empty string when none can be made or read.
 */
function quarantine_dir_suffix() : string {
	$valid  = static fn( $value ) : bool => is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{16}$/', $value );
	$suffix = get_site_option( HM_MEDIA_PII_CLEANER_QUARANTINE_SUFFIX_OPTION, '' );

	if ( $valid( $suffix ) ) {
		return $suffix;
	}

	try {
		$suffix = bin2hex( random_bytes( 8 ) );
	} catch ( \Exception $error ) {
		return '';
	}

	// Adding fails when another request has added a suffix first, so read it back.
	if ( ! add_site_option( HM_MEDIA_PII_CLEANER_QUARANTINE_SUFFIX_OPTION, $suffix ) ) {
		$suffix = get_site_option( HM_MEDIA_PII_CLEANER_QUARANTINE_SUFFIX_OPTION, '' );
	}

	return $valid( $suffix ) ? $suffix : '';
}

/**
 * Is a local directory inside the WordPress install, its content directory or its uploads directory?
 *
 * Files there can be served publicly. Paths are compared after links are resolved, as far as they exist.
 *
 * @param string $directory Directory path.
 * @return bool
 */
function is_in_served_directory( string $directory ) : bool {
	$resolve = static function ( string $path ) : string {
		$path = rtrim( $path, '/' );
		$rest = '';

		// A path that doesn't exist yet is resolved through its nearest parent that does.
		while ( '' !== $path ) {
			$real = realpath( $path );

			if ( false !== $real ) {
				return rtrim( $real, '/' ) . $rest;
			}

			$rest = '/' . basename( $path ) . $rest;
			$path = rtrim( dirname( $path ), '/' );
		}

		return $rest;
	};

	$roots   = [];
	$uploads = wp_upload_dir( null, false );

	if ( defined( 'ABSPATH' ) ) {
		$roots[] = ABSPATH;
	}

	if ( defined( 'WP_CONTENT_DIR' ) ) {
		$roots[] = WP_CONTENT_DIR;
	}

	if ( is_array( $uploads ) && ! empty( $uploads['basedir'] ) && is_string( $uploads['basedir'] ) && Storage\is_local_path( $uploads['basedir'] ) ) {
		$roots[] = $uploads['basedir'];
	}

	$directory = $resolve( $directory );

	foreach ( $roots as $root ) {
		$root = $resolve( (string) $root );

		if ( '' !== $root && str_starts_with( $directory . '/', $root . '/' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Can PHP write to a directory, or to the nearest parent of it that exists?
 *
 * @param string $directory Directory path.
 * @return bool
 */
function is_writable_location( string $directory ) : bool {
	$path = rtrim( $directory, '/' );

	while ( '' !== $path && ! file_exists( $path ) ) {
		$parent = dirname( $path );

		if ( $parent === $path ) {
			return false;
		}

		$path = $parent;
	}

	return '' !== $path && is_dir( $path ) && wp_is_writable( $path );
}

/**
 * Get the default directory that holds the quarantine directories.
 *
 * It is a directory in the system temporary directory, named with the install's
 * random suffix. WordPress's temporary directory is used unless it is inside a
 * served directory or can't be written to. Then PHP's system temporary directory
 * is tried the same way, and there is no default when it can't be used either.
 *
 * @return string Directory path, or an empty string when there is no usable default.
 */
function default_quarantine_base_dir() : string {
	foreach ( [ get_temp_dir(), sys_get_temp_dir() ] as $temp_dir ) {
		if ( '' === $temp_dir || is_in_served_directory( $temp_dir ) || ! is_writable_location( $temp_dir ) ) {
			continue;
		}

		$suffix = quarantine_dir_suffix();

		return '' === $suffix ? '' : trailingslashit( $temp_dir ) . HM_MEDIA_PII_CLEANER_QUARANTINE_DIRNAME . '-' . $suffix;
	}

	return '';
}

/**
 * Get the directory that holds the quarantine directories of newly quarantined attachments.
 *
 * It is the HM_MEDIA_PII_CLEANER_QUARANTINE_DIR constant when that is defined,
 * and a directory in the system temporary directory otherwise. The
 * `hm_media_pii_cleaner_quarantine_dir` filter can replace either.
 *
 * @return string Directory path or stream URL, without a trailing slash unless the host's setting has one. Empty when no location is configured and the default isn't usable.
 */
function quarantine_base_dir() : string {
	$constant = defined( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR' ) ? HM_MEDIA_PII_CLEANER_QUARANTINE_DIR : '';
	$default  = is_string( $constant ) && '' !== $constant ? $constant : default_quarantine_base_dir();

	/**
	 * Filter the directory that holds quarantined files.
	 *
	 * Quarantined files still contain the metadata that was being removed, so use
	 * a location that is private and persistent, and never one that is served
	 * publicly, such as a directory under uploads. A `s3://` location in a private
	 * bucket or prefix works with S3 Uploads. Attachments that are already
	 * quarantined keep the directory recorded for them.
	 *
	 * @param string $directory Directory path or stream URL. The default is the HM_MEDIA_PII_CLEANER_QUARANTINE_DIR constant, or a directory in the system temporary directory when that is not defined. It is empty when the default isn't usable.
	 */
	$directory = apply_filters( 'hm_media_pii_cleaner_quarantine_dir', $default );

	if ( ! is_string( $directory ) || '' === $directory ) {
		if ( $directory !== $default ) {
			_doing_it_wrong(
				'hm_media_pii_cleaner_quarantine_dir',
				esc_html( 'The filter must return a non-empty string. The unfiltered quarantine directory is used.' ),
				'1.0.0'
			);
		}

		return $default;
	}

	return $directory;
}

/**
 * Is quarantine using the system temporary directory because no location is configured?
 *
 * @return bool False when the constant or the `hm_media_pii_cleaner_quarantine_dir` filter sets the location, or when there is no usable default.
 */
function quarantine_dir_is_default_temp() : bool {
	$constant = defined( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIR' ) ? HM_MEDIA_PII_CLEANER_QUARANTINE_DIR : '';

	if ( is_string( $constant ) && '' !== $constant ) {
		return false;
	}

	$default = default_quarantine_base_dir();

	return '' !== $default && quarantine_base_dir() === $default;
}

/**
 * Say that there is no private quarantine location.
 *
 * @return string A complete sentence for an administrator.
 */
function no_quarantine_location_message() : string {
	return __( "No private quarantine location is available, so flagged files that can't be copied are deleted (files on S3 are left in place with their URL hidden). Set a private location.", 'hm-media-pii-cleaner' );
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
 * A file that is empty although the metadata records a size for it is a lost
 * file, not an unsafe one, so it is never copied or deleted. The other files
 * are quarantined, no record is written, and the detail says to restore the
 * empty file from a backup. A later run tries again.
 *
 * The quarantine directory's storage handler prepares the directory and names
 * each destination file. An S3 Uploads quarantine directory is a key prefix, so
 * it is never created, and its files keep their basenames: they share one
 * directory, where basenames are unique.
 *
 * If the quarantine directory can't be created, or there is no directory to
 * use, public files whose handler allows it are deleted without a copy: leaving
 * a known unsafe file at its uploads URL is worse than requiring restoration
 * from a backup. Other files, such as S3 Uploads objects, are left in place and
 * no record is written, because deleting one without a copy can't be undone and
 * the render guard keeps its URL hidden.
 *
 * A local quarantine directory that exists but fails a safety check, such as a
 * link, a directory that belongs to another user in the default temporary
 * location, or one that can't be made private, never leads to a deletion. Every
 * file is left in place, no record is written, and the next run tries again.
 *
 * A local quarantine directory that can't be created because the disk is full
 * or a quota is used up never leads to a deletion either. Every file is left in
 * place, no record is written, and the next run tries again.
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

	$held   = hold_back_empty_files( $attachment_id, $paths );
	$paths  = $held['paths'];
	$notes  = ( '' === $held['detail'] ? '' : ' ' . $held['detail'] ) . not_files_note( $skipped );
	$record = '' === $held['detail'];

	if ( empty( $paths ) ) {
		return [
			'ok'     => false,
			'detail' => ltrim( $notes ),
		];
	}

	$base      = quarantine_base_dir();
	$directory = '' === $base ? '' : trailingslashit( $base ) . $attachment_id;
	$handler   = '' === $directory ? null : Storage\handler_for( $directory );

	if ( null !== $handler ) {
		$unsupported = $handler->unsupported_reason( $directory );

		if ( '' !== $unsupported ) {
			return [
				'ok'     => false,
				'detail' => $unsupported . ' Quarantine will be retried.' . $notes,
			];
		}
	}

	$prepared = null === $handler ? 'uncreatable' : $handler->prepare_directory( $directory, quarantine_dir_is_default_temp() );

	if ( str_starts_with( $prepared, 'unsafe:' ) ) {
		return [
			'ok'     => false,
			'detail' => sprintf( 'Quarantine directory failed a safety check (%s); quarantine will be retried.', substr( $prepared, 7 ) ) . $notes,
		];
	}

	if ( 'no_space' === $prepared ) {
		return [
			'ok'     => false,
			'detail' => 'Not enough disk space to create the quarantine directory, so the files were left in place and their URLs stay hidden; quarantine will be retried.' . not_files_note( $skipped ),
		];
	}

	if ( null === $handler || 'ok' !== $prepared ) {
		foreach ( $paths as $path ) {
			if ( ! Storage\handler_for( $path )->can_delete_without_copy( $path ) ) {
				return [
					'ok'     => false,
					'detail' => 'Could not create the quarantine directory, so the files were left in place and their URLs stay hidden. Set the hm_media_pii_cleaner_quarantine_dir filter or HM_MEDIA_PII_CLEANER_QUARANTINE_DIR to a private s3:// location, or disable quarantine.' . $notes,
				];
			}
		}

		$result = delete_unquarantinable_files( $paths, $record ? $attachment_id : 0 );

		$result['ok']      = $result['ok'] && $record;
		$result['detail'] .= $notes;

		return $result;
	}

	foreach ( $paths as $path ) {
		$destination = $handler->unique_destination( $directory, $path );

		if ( ! Storage\move_private( $path, $destination ) ) {
			return [
				'ok'     => false,
				'detail' => sprintf( 'Could not move %s to quarantine; quarantine will be retried.', $path ) . $notes,
			];
		}
	}

	if ( $record ) {
		update_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_QUARANTINE_META, $directory );
	}

	return [
		'ok'     => $record,
		'detail' => 'Public attachment files were quarantined.' . $notes,
	];
}

/**
 * Split off the files that are empty although the attachment's metadata records a size.
 *
 * The main file's recorded size is the metadata `filesize`, and a generated
 * size file's is the `filesize` of the size whose file has the same name. Files
 * with no recorded size are never held back.
 *
 * @param int      $attachment_id Attachment post ID.
 * @param string[] $paths         Paths of files that exist, the main file first.
 * @return array{paths: string[], detail: string} The paths that are not held back, and a description of the first file that is, or an empty string when none is.
 */
function hold_back_empty_files( int $attachment_id, array $paths ) : array {
	$metadata = null;
	$main     = null;
	$detail   = '';
	$kept     = [];

	foreach ( $paths as $path ) {
		$recorded = 0;

		if ( 0 === Storage\size( $path ) ) {
			$metadata ??= wp_get_attachment_metadata( $attachment_id );
			$main     ??= get_attached_file( $attachment_id );

			if ( $path === $main ) {
				$recorded = (int) ( $metadata['filesize'] ?? 0 );
			} elseif ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
				foreach ( $metadata['sizes'] as $size ) {
					if ( ! empty( $size['file'] ) && wp_basename( $size['file'] ) === wp_basename( $path ) ) {
						$recorded = (int) ( $size['filesize'] ?? 0 );
						break;
					}
				}
			}
		}

		if ( $recorded <= 0 ) {
			$kept[] = $path;
		} elseif ( '' === $detail ) {
			$detail = sprintf( 'The file %s is empty, but its recorded size is %d bytes. Restore it from a backup.', wp_basename( $path ), $recorded );
		}
	}

	return [
		'paths'  => $kept,
		'detail' => $detail,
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
