<?php
/**
 * Attachment-level file handling: which files belong to an attachment, and
 * quarantine of an unsafe attachment's files. Reading, writing and deleting
 * files is done by the Storage functions.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Files;

use HM\MediaPiiCleaner\Status;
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
 * Get the directories that lead from the quarantine base to a new quarantine directory, outermost first.
 *
 * The last one holds the attachment's files: `<base>/<attachment id>`, or
 * `<base>/sites/<blog id>/<attachment id>` on multisite.
 *
 * @param string $base          Quarantine base directory.
 * @param int    $attachment_id Attachment post ID.
 * @return string[]
 */
function quarantine_directory_chain( string $base, int $attachment_id ) : array {
	$segments = is_multisite() ? [ 'sites', (string) get_current_blog_id(), (string) $attachment_id ] : [ (string) $attachment_id ];
	$chain    = [];
	$path     = rtrim( $base, '/' );

	foreach ( $segments as $segment ) {
		$path    .= '/' . $segment;
		$chain[] = $path;
	}

	return $chain;
}

/**
 * Move public files for an unsafe attachment to the quarantine directory.
 *
 * The destination is set by `quarantine_base_dir()` and, on multisite, the current site. Each file is renamed into the quarantine when both paths are local. Otherwise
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
	$chain     = '' === $base ? [] : quarantine_directory_chain( $base, $attachment_id );
	$directory = [] === $chain ? '' : end( $chain );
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

	$prepared = null === $handler ? 'uncreatable' : 'ok';
	$strict   = null === $handler ? false : quarantine_dir_is_default_temp();

	foreach ( null === $handler ? [] : $chain as $level ) {
		$prepared = $handler->prepare_directory( $level, $strict );

		if ( 'ok' !== $prepared ) {
			break;
		}
	}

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

/**
 * Get the directory a quarantine record names.
 *
 * A record is a directory path or URL, `none` when no public file existed, or `deleted` when the files
 * were removed without a copy.
 *
 * @param string $record Value of the quarantine meta.
 * @return string The directory, or an empty string when the record names none.
 */
function quarantine_record_directory( string $record ) : string {
	return 1 === preg_match( '#^(?:[a-z][a-z0-9+.-]*://|/|[A-Za-z]:[\\\\/])#i', $record ) ? $record : '';
}

/**
 * Say that a quarantine directory can't be read.
 *
 * @return string
 */
function quarantine_unreadable_detail() : string {
	return 'Could not read the quarantine directory as this user; run the command as the web server user.';
}

/**
 * Does an existing parent of a missing local directory stop this user entering it?
 *
 * @param string $directory Local directory that isn't there as far as this user can tell.
 * @return bool
 */
function quarantine_parent_blocked( string $directory ) : bool {
	$parent = dirname( $directory );

	while ( $parent !== dirname( $parent ) ) {
		if ( is_dir( $parent ) ) {
			return ! is_executable( $parent );
		}

		$parent = dirname( $parent );
	}

	return false;
}

/**
 * List the files in an attachment's quarantine directory.
 *
 * A quarantine directory in a bucket keeps basenames, so it is not listed and copies are looked up by
 * name. A local one is listed once: only regular files that aren't links are kept. A directory that
 * exists but can't be read or entered by this user, or that a parent hides, counts as unreadable.
 *
 * @param string $directory Quarantine directory of the attachment.
 * @return array{0: string[]|null, 1: bool} The file names, or null for a bucket, and whether the directory couldn't be read.
 */
function quarantine_listing( string $directory ) : array {
	if ( Storage\is_client_backed( rtrim( $directory, '/' ) . '/x' ) ) {
		return [ null, false ];
	}

	$local = Storage\is_local_path( $directory );

	if ( ! is_dir( $directory ) ) {
		return [ [], file_exists( $directory ) || ( $local && quarantine_parent_blocked( $directory ) ) ];
	}

	if ( $local && ( ! is_readable( $directory ) || ! is_executable( $directory ) ) ) {
		return [ [], true ];
	}

	$entries = @scandir( $directory ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a directory that can't be read is reported as unknown.

	if ( false === $entries ) {
		return [ [], true ];
	}

	$names = array_values(
		array_filter(
			$entries,
			static fn( string $entry ) : bool => ! is_link( $directory . '/' . $entry ) && is_file( $directory . '/' . $entry )
		)
	);

	return [ $names, false ];
}

/**
 * Get the existing quarantine copies of one of an attachment's files.
 *
 * In a bucket the copy keeps the file's basename. A local quarantine directory names a copy with
 * `wp_unique_filename()`, which sanitizes the name, lowercases the extension, always adds `-1` to a
 * name that ends in a size such as `-150x150` or in `-scaled` or `-rotated`, and numbers a name that
 * is taken. So a local copy is any file named `<stem>.<extension>` or `<stem>-<number>.<extension>`,
 * where the stem is the basename's, raw or sanitized, and the extension matches ignoring case.
 *
 * @param string                      $directory Quarantine directory of the attachment.
 * @param string                      $path      Path of the file in the uploads directory.
 * @param array{0: string[]|null, 1: bool} $listing   Result of `quarantine_listing()` for the directory.
 * @return array{0: string[], 1: bool} The copies that exist, and whether their state couldn't be confirmed.
 */
function quarantine_copies( string $directory, string $path, array $listing ) : array {
	$directory = rtrim( $directory, '/' );
	$name      = wp_basename( $path );
	[ $names, $unknown ] = $listing;

	if ( null === $names ) {
		$state = Storage\state( $directory . '/' . $name );

		return [ 'present' === $state ? [ $directory . '/' . $name ] : [], 'unknown' === $state ];
	}

	$stems = array_unique( [ pathinfo( $name, PATHINFO_FILENAME ), pathinfo( sanitize_file_name( $name ), PATHINFO_FILENAME ) ] );
	$types = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
	$found = [];

	foreach ( $names as $entry ) {
		if ( strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) ) !== $types ) {
			continue;
		}

		foreach ( $stems as $stem ) {
			if ( 1 === preg_match( '/^' . preg_quote( $stem, '/' ) . '(?:-\d+)?$/', pathinfo( $entry, PATHINFO_FILENAME ) ) ) {
				$found[] = $directory . '/' . $entry;
				break;
			}
		}
	}

	return [ $found, $unknown ];
}

/**
 * Get the ACL that restored `s3://` files get.
 *
 * A private attachment gets `private`. Any other gets the requested ACL, else `S3_UPLOADS_OBJECT_ACL` when
 * it is defined, else `public-read`. The `hm_media_pii_cleaner_restore_acl` filter can change that, except
 * for a private attachment.
 *
 * @param int    $attachment_id Attachment post ID.
 * @param string $requested     ACL asked for with `--acl`, or an empty string.
 * @return string
 */
function restore_acl( int $attachment_id, string $requested = '' ) : string {
	$plugin  = class_exists( '\S3_Uploads\Plugin' ) ? \S3_Uploads\Plugin::get_instance() : null;
	$private = null !== $plugin && method_exists( $plugin, 'is_private_attachment' ) && $plugin->is_private_attachment( $attachment_id );

	if ( $private ) {
		$acl = 'private';
	} elseif ( '' !== $requested ) {
		$acl = $requested;
	} else {
		$acl = defined( 'S3_UPLOADS_OBJECT_ACL' ) ? (string) S3_UPLOADS_OBJECT_ACL : 'public-read';
	}

	/**
	 * Filters the ACL given to the `s3://` files of a restored attachment.
	 *
	 * The default is `private` for a private attachment, the ACL passed to the command, the value of
	 * `S3_UPLOADS_OBJECT_ACL` or `public-read`. A private attachment keeps `private` whatever the filter returns.
	 *
	 * @param string $acl           Canned ACL.
	 * @param int    $attachment_id Attachment post ID.
	 */
	$filtered = apply_filters( 'hm_media_pii_cleaner_restore_acl', $acl, $attachment_id );

	if ( $private ) {
		return 'private';
	}

	return is_string( $filtered ) && '' !== $filtered ? $filtered : $acl;
}

/**
 * Get the size recorded for one of an attachment's files in its metadata.
 *
 * @param string $path          File path.
 * @param string $main          Path of the attachment's main file.
 * @param array  $metadata      Attachment metadata.
 * @return int|null Size in bytes, or null when none is recorded.
 */
function recorded_file_size( string $path, string $main, array $metadata ) : ?int {
	if ( $path === $main ) {
		return isset( $metadata['filesize'] ) && is_numeric( $metadata['filesize'] ) ? (int) $metadata['filesize'] : null;
	}

	foreach ( (array) ( $metadata['sizes'] ?? [] ) as $size ) {
		if ( ! empty( $size['file'] ) && wp_basename( $size['file'] ) === wp_basename( $path ) && isset( $size['filesize'] ) && is_numeric( $size['filesize'] ) ) {
			return (int) $size['filesize'];
		}
	}

	return null;
}

/**
 * Build the result of restoring or cleaning up an attachment.
 *
 * @param string $result Result code.
 * @param string $detail Sentence that says what happened.
 * @param array  $extra  Other fields: `acl`, `files`, `sha256`, `missing` and `paths`.
 * @return array{result: string, detail: string, acl: string, files: int, sha256: string, missing: int, paths: string[]}
 */
function restore_outcome( string $result, string $detail, array $extra = [] ) : array {
	return $extra + [
		'result' => $result,
		'detail' => $detail,
		'acl'     => '',
		'files'   => 0,
		'sha256'  => '',
		'missing' => 0,
		'paths'   => [],
	];
}

/**
 * Put an attachment's files back from its quarantine copies and clear its quarantine records.
 *
 * Every file of the attachment is checked before one is copied, and nothing is copied or cleared when a
 * check finds a problem. The checks are:
 *
 * - The quarantine copy of the main file exists. A missing copy of another file is skipped.
 * - A copy that is empty while the file's recorded size isn't is `empty_copy`.
 * - A file that is already in place with the copy's SHA-256 hash is left alone.
 * - A file that is in place and empty is replaced. One with other content is `original_differs`.
 *
 * Each copy is checked after it is made. When every file is in place, the status, detail and quarantine
 * records are saved as JSON in the restore backup meta and then deleted, and the
 * `hm_media_pii_cleaner_restored` action fires. The quarantine copies are kept. A dry run reports what
 * would happen and changes nothing.
 *
 * With quarantine enabled, a later run could quarantine the attachment again, so it is skipped unless
 * `$force` is true.
 *
 * @param int    $attachment_id Attachment post ID.
 * @param bool   $apply         Whether to make the changes.
 * @param string $acl_option    ACL asked for with `--acl`, or an empty string.
 * @param bool   $force         Whether to restore even though quarantine is enabled.
 * @return array{result: string, detail: string, acl: string, files: int, sha256: string, missing: int, paths: string[]}
 */
function restore_attachment( int $attachment_id, bool $apply = false, string $acl_option = '', bool $force = false ) : array {
	$record = (string) get_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_QUARANTINE_META, true );

	if ( '' === $record ) {
		return restore_outcome( 'not_quarantined', 'The attachment has no quarantine record.' );
	}

	if ( ! $force && Status\should_quarantine( $attachment_id, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED ) ) {
		return restore_outcome( 'quarantine_enabled', 'Quarantine is enabled, so a later run could quarantine the attachment again. Set HM_MEDIA_PII_CLEANER_QUARANTINE to false first, or use --force.' );
	}

	if ( 'none' === $record ) {
		if ( ! $apply ) {
			return restore_outcome( 'nothing_to_copy', 'No public files existed. The records would be backed up and cleared.' );
		}

		$problem = clear_quarantine_records( $attachment_id, $record, [] );

		return null === $problem
			? restore_outcome( 'nothing_to_copy', 'No public files existed. The records were backed up and cleared.' )
			: restore_outcome( 'backup_failed', $problem );
	}

	$directory = quarantine_record_directory( $record );

	if ( '' === $directory ) {
		return restore_outcome( 'no_copy', 'There is no quarantine copy of the files; they need a backup or an S3 version.' );
	}

	$main     = (string) get_attached_file( $attachment_id );
	$metadata = wp_get_attachment_metadata( $attachment_id );
	$metadata = is_array( $metadata ) ? $metadata : [];
	$paths    = attachment_file_paths( $attachment_id, $metadata );
	$acl      = restore_acl( $attachment_id, $acl_option );
	$copies   = [];
	$in_place = [];
	$problems = [];
	$sha256   = '';

	if ( [] === $paths ) {
		return restore_outcome( 'unreadable', 'The attachment has no file path.' );
	}

	$listing    = quarantine_listing( $directory );
	$no_copies  = [];

	if ( $listing[1] ) {
		return restore_outcome( 'unreadable', quarantine_unreadable_detail() );
	}

	foreach ( $paths as $path ) {
		[ $found, $unknown ] = quarantine_copies( $directory, $path, $listing );

		if ( $unknown ) {
			$problems[] = [ 'unreadable', sprintf( 'The quarantine copy of %s could not be looked up.', $path ) ];
			continue;
		}

		if ( [] === $found ) {
			if ( $path === $main ) {
				$problems[] = [ 'source_missing', sprintf( 'The quarantine copy of %s is missing.', $path ) ];
			} else {
				$no_copies[] = wp_basename( $path );
			}

			continue;
		}

		$hashes = array_unique( array_map( static fn( string $copy ) : ?string => Storage\sha256( $copy ), $found ), SORT_REGULAR );

		if ( in_array( null, $hashes, true ) ) {
			$problems[] = [ 'unreadable', sprintf( 'A quarantine copy of %s could not be read.', $path ) ];
			continue;
		}

		if ( count( $hashes ) > 1 ) {
			$problems[] = [ 'ambiguous_copy', sprintf( 'There is more than one quarantine copy of %s, with different content.', $path ) ];
			continue;
		}

		$source = $found[0];

		$size     = Storage\size( $source );
		$recorded = recorded_file_size( $path, $main, $metadata );
		$hash     = null === $size ? null : Storage\sha256( $source );

		if ( null === $hash ) {
			$problems[] = [ 'unreadable', sprintf( 'The quarantine copy %s could not be read.', $source ) ];
			continue;
		}

		if ( 0 === $size && null !== $recorded && $recorded > 0 ) {
			$problems[] = [ 'empty_copy', sprintf( 'The quarantine copy %s is empty but the file was %d bytes.', $source, $recorded ) ];
			continue;
		}

		if ( $path === $main ) {
			$sha256 = $hash;
		}

		$original = Storage\state( $path );

		if ( 'unknown' === $original ) {
			$problems[] = [ 'unreadable', sprintf( 'The state of %s could not be confirmed.', $path ) ];
			continue;
		}

		if ( 'missing' === $original ) {
			$copies[] = [ $source, $path, $hash ];
			continue;
		}

		$original_size = Storage\size( $path );

		if ( null === $original_size ) {
			$problems[] = [ 'unreadable', sprintf( 'The size of %s could not be read.', $path ) ];
		} elseif ( 0 === $original_size && $size > 0 ) {
			$copies[] = [ $source, $path, $hash ];
		} elseif ( $original_size !== $size ) {
			$problems[] = [ 'original_differs', sprintf( '%s exists with other content than its quarantine copy.', $path ) ];
		} else {
			$original_hash = Storage\sha256( $path );

			if ( null === $original_hash ) {
				$problems[] = [ 'unreadable', sprintf( '%s could not be read.', $path ) ];
			} elseif ( ! hash_equals( $hash, $original_hash ) ) {
				$problems[] = [ 'original_differs', sprintf( '%s exists with other content than its quarantine copy.', $path ) ];
			} else {
				$in_place[] = $path;
			}
		}
	}

	$client_backed = '' !== $main && Storage\is_client_backed( $main );
	$outcome       = [
		'acl'     => $client_backed ? $acl : '',
		'files'   => count( $copies ),
		'sha256'  => $sha256,
		'missing' => count( $no_copies ),
	];
	$note          = [] === $no_copies ? '' : ' No quarantine copy for: ' . implode( ', ', $no_copies ) . '.';

	if ( [] !== $problems ) {
		return restore_outcome( $problems[0][0], implode( ' ', array_column( $problems, 1 ) ) . $note, $outcome );
	}

	if ( ! $apply ) {
		return restore_outcome( 'would_restore', sprintf( '%d file(s) would be copied and %d are already in place.', count( $copies ), count( $in_place ) ) . $note, $outcome );
	}

	$restored = $in_place;

	foreach ( $copies as [ $source, $path, $hash ] ) {
		if ( ! Storage\restore_copy( $source, $path, Storage\is_client_backed( $path ) ? [ 'ACL' => $acl ] : null, $hash ) ) {
			return restore_outcome( 'copy_failed', sprintf( 'Could not copy %s to %s, or the copy did not match. The quarantine records are kept.', $source, $path ) . $note, $outcome );
		}

		$restored[] = $path;
	}

	$problem = clear_quarantine_records( $attachment_id, $record, $restored );

	if ( null !== $problem ) {
		return restore_outcome( 'backup_failed', $problem . $note, $outcome );
	}

	return restore_outcome( 'restored', sprintf( '%d file(s) copied and %d already in place. The records were backed up and cleared.', count( $copies ), count( $in_place ) ) . $note, $outcome + [ 'paths' => $restored ] );
}

/**
 * Save an attachment's status and quarantine records as a backup, then delete them.
 *
 * The records stay when the backup can't be saved and read back. After they are deleted the
 * `hm_media_pii_cleaner_restored` action fires.
 *
 * @param int      $attachment_id Attachment post ID.
 * @param string   $record        Value of the quarantine meta.
 * @param string[] $paths         Files that are in place.
 * @return string|null A sentence that says why the backup failed, or null when the records are cleared.
 */
function clear_quarantine_records( int $attachment_id, string $record, array $paths ) : ?string {
	$backup = wp_json_encode(
		[
			'status'      => (string) get_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_STATUS_META, true ),
			'detail'      => (string) get_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_DETAIL_META, true ),
			'quarantine'  => $record,
			'restored_at' => gmdate( 'c' ),
		]
	);

	if ( ! is_string( $backup ) ) {
		return 'The records could not be encoded for a backup, so they were kept.';
	}

	update_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META, wp_slash( $backup ) );

	if ( $backup !== get_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META, true ) ) {
		return 'The records could not be backed up, so they were kept.';
	}

	delete_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_STATUS_META );
	delete_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_DETAIL_META );
	delete_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_QUARANTINE_META );
	clean_post_cache( $attachment_id );

	/**
	 * Fires after an attachment's files are put back from quarantine and its records are cleared.
	 *
	 * Use it to purge CDN caches that may hold the files' earlier responses.
	 *
	 * @param int      $attachment_id Attachment post ID.
	 * @param string[] $paths         Files of the attachment that are in place.
	 */
	do_action( 'hm_media_pii_cleaner_restored', $attachment_id, $paths );

	return null;
}

/**
 * Delete the quarantine copies of an attachment that has been restored.
 *
 * Only an attachment with a restore backup and no quarantine record is handled. A copy is deleted only
 * when the file it came from exists and has the same SHA-256 hash. Any other copy is kept, and the
 * detail says why. A dry run deletes nothing.
 *
 * @param int  $attachment_id Attachment post ID.
 * @param bool $apply         Whether to delete the copies.
 * @return array{result: string, detail: string, acl: string, files: int, sha256: string, missing: int, paths: string[]}
 */
function delete_quarantine_copies( int $attachment_id, bool $apply = false ) : array {
	$backup = json_decode( (string) get_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META, true ), true );

	if ( ! is_array( $backup ) ) {
		return restore_outcome( 'not_restored', 'The attachment has no restore backup.' );
	}

	if ( is_quarantined( $attachment_id ) ) {
		return restore_outcome( 'not_restored', 'The attachment is quarantined again, so its copies are in use.' );
	}

	$directory = quarantine_record_directory( (string) ( $backup['quarantine'] ?? '' ) );

	if ( '' === $directory ) {
		return restore_outcome( 'nothing_to_delete', 'The backup names no quarantine directory.' );
	}

	$deleted = 0;
	$kept    = [];
	$sha256  = '';
	$main    = (string) get_attached_file( $attachment_id );
	$listing = quarantine_listing( $directory );
	$claimed = [];

	if ( $listing[1] ) {
		return restore_outcome( 'unreadable', quarantine_unreadable_detail() );
	}

	foreach ( attachment_file_paths( $attachment_id ) as $path ) {
		[ $copies, $unknown ] = quarantine_copies( $directory, $path, $listing );
		$original             = [] === $copies ? '' : Storage\state( $path );

		if ( $unknown ) {
			$kept[] = sprintf( 'The copies of %s could not be looked up.', $path );
		}

		foreach ( $copies as $copy ) {
			if ( isset( $claimed[ $copy ] ) ) {
				continue;
			}

			$claimed[ $copy ] = true;

			if ( 'present' !== $original ) {
				$kept[] = sprintf( 'The original of %s %s.', $copy, 'missing' === $original ? 'is missing' : 'could not be checked' );
				continue;
			}

			$copy_hash     = Storage\sha256( $copy );
			$original_hash = Storage\sha256( $path );

			if ( null === $copy_hash || null === $original_hash || ! hash_equals( $copy_hash, $original_hash ) ) {
				$kept[] = sprintf( '%s does not match its original.', $copy );
				continue;
			}

			if ( $apply && ! Storage\delete( $copy ) ) {
				$kept[] = sprintf( '%s could not be deleted.', $copy );
				continue;
			}

			++$deleted;

			if ( $path === $main ) {
				$sha256 = $copy_hash;
			}
		}
	}

	foreach ( $listing[0] ?? [] as $name ) {
		$copy = rtrim( $directory, '/' ) . '/' . $name;

		if ( ! isset( $claimed[ $copy ] ) ) {
			$kept[] = sprintf( '%s matches no file of the attachment.', $copy );
		}
	}

	$detail = sprintf( $apply ? '%d copy(ies) deleted.' : '%d copy(ies) would be deleted.', $deleted ) . ( [] === $kept ? '' : ' Kept: ' . implode( ' ', $kept ) );
	$extra  = [
		'files'  => $deleted,
		'sha256' => $sha256,
	];

	if ( [] !== $kept ) {
		return restore_outcome( 'kept', $detail, $extra );
	}

	if ( 0 === $deleted ) {
		return restore_outcome( 'nothing_to_delete', 'No quarantine copies are left.', $extra );
	}

	return restore_outcome( $apply ? 'deleted' : 'would_delete', $detail, $extra );
}
