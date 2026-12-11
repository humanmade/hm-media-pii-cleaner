<?php
/**
 * Base storage handler: files that PHP's file and stream functions report on
 * reliably.
 *
 * Handlers are chosen per path by `Storage\handler_for()`. This class handles
 * local paths and any stream wrapper whose `file_exists()`, `filesize()` and
 * `unlink()` can be trusted. A handler for storage whose wrapper gets some of
 * that wrong extends it and overrides only those methods.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Storage;

/**
 * Handles files through PHP's file and stream functions.
 */
class Handler {

	/**
	 * Can this handler act on the path?
	 *
	 * The base handler handles every path no other handler claims.
	 *
	 * @param string $path File path or stream URL.
	 * @return bool
	 */
	public function supports( string $path ) : bool {
		return true;
	}

	/**
	 * Why this handler can't act on a path it supports.
	 *
	 * The reason is a complete sentence, because it is stored as the detail of an
	 * attachment's status.
	 *
	 * @param string $path File path or stream URL.
	 * @return string The reason, or an empty string when the handler can act on the path.
	 */
	public function unsupported_reason( string $path ) : string {
		return '';
	}

	/**
	 * Work out whether a file is there to be read.
	 *
	 * A file that exists is present, whether or not it can be read, and one that
	 * doesn't is missing.
	 *
	 * @param string $path File path or stream URL.
	 * @return string `present`, `missing` or `unknown`.
	 */
	public function state( string $path ) : string {
		return file_exists( $path ) ? 'present' : 'missing';
	}

	/**
	 * Get a file's size in bytes.
	 *
	 * @param string $path File path or stream URL.
	 * @return int|null Size in bytes, or null when it can't be determined.
	 */
	public function size( string $path ) : ?int {
		clearstatcache( true, $path );
		$size = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file that can't be sized is reported as null.

		return false === $size ? null : $size;
	}

	/**
	 * Is a path that exists a file that belongs to an attachment?
	 *
	 * A directory that a broken row points at is never moved or deleted.
	 *
	 * @param string $path Path that exists.
	 * @return bool
	 */
	public function is_attachment_file( string $path ) : bool {
		return is_file( $path );
	}

	/**
	 * Replace a file only when the full replacement has been written and can be
	 * read back unchanged.
	 *
	 * A path is recorded as replaced once the write has been made, even when the
	 * check that follows it fails.
	 *
	 * @param string $path Destination file path.
	 * @param string $data Complete replacement file contents.
	 * @return bool Whether the replacement was committed and verified.
	 */
	public function write( string $path, string $data ) : bool {
		if ( ! $this->put( $path, $data ) ) {
			return false;
		}

		record_replaced_path( $path );

		return $this->matches( $path, strlen( $data ), hash( 'sha256', $data ) );
	}

	/**
	 * Write complete contents to a path.
	 *
	 * A local path is written to a temporary file beside it and renamed into
	 * place. Any other stream path is written straight to the destination.
	 *
	 * @param string $path Destination file path.
	 * @param string $data Complete file contents.
	 * @return bool Whether the contents were written.
	 */
	protected function put( string $path, string $data ) : bool {
		$length = strlen( $data );

		if ( ! is_local_path( $path ) ) {
			return file_put_contents( $path, $data ) === $length; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$directory = dirname( $path );

		if ( ! is_dir( $directory ) || ! is_writable( $directory ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WP_Filesystem cannot express the atomic write-then-rename this function is built on.
			return false;
		}

		$tmp_path = $directory . '/.hm-media-pii-cleaner-' . wp_generate_uuid4() . '.tmp';
		$written  = file_put_contents( $tmp_path, $data, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		if ( $length !== $written ) {
			if ( is_file( $tmp_path ) ) {
				wp_delete_file( $tmp_path );
			}
			return false;
		}

		if ( ! rename( $tmp_path, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			wp_delete_file( $tmp_path );
			return false;
		}

		return true;
	}

	/**
	 * Check that a file has the given size and SHA-256 hash.
	 *
	 * @param string $path          File path or stream URL.
	 * @param int    $length        Expected size in bytes.
	 * @param string $expected_hash Expected SHA-256 hash.
	 * @return bool
	 */
	public function matches( string $path, int $length, string $expected_hash ) : bool {
		clearstatcache( true, $path );
		$written_size = filesize( $path );
		$written_hash = hash_file( 'sha256', $path );

		return $length === $written_size && is_string( $written_hash ) && hash_equals( $expected_hash, $written_hash );
	}

	/**
	 * Delete a file.
	 *
	 * @param string $path File path or stream URL.
	 * @return bool True only when the file is confirmed gone.
	 */
	public function delete( string $path ) : bool {
		wp_delete_file( $path );
		$this->clear_stat_cache( $path );

		return ! file_exists( $path );
	}

	/**
	 * Copy a file to a destination that is never public, and check the copy.
	 *
	 * A local destination is filled through a sibling temporary path and renamed
	 * into place, without loading the file into memory, and any other stream
	 * destination is copied to directly.
	 *
	 * `Storage\copy_private()` calls this when the handlers of both paths are of the same class.
	 * Any other copy goes through `open_read()` and `write_private_from()`.
	 *
	 * @param string $source      Source file path.
	 * @param string $destination Destination file path.
	 * @return bool Whether the destination was committed and verified.
	 */
	public function copy_private( string $source, string $destination ) : bool {
		if ( 'present' !== handler_for( $source )->state( $source ) ) {
			return false;
		}

		if ( ! is_local_path( $destination ) ) {
			if ( ! copy( $source, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
				return false;
			}

			return $this->files_match( $source, $destination );
		}

		$directory = dirname( $destination );
		if ( ! is_dir( $directory ) || ! is_writable( $directory ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WP_Filesystem cannot express the streamed copy-then-rename this function is built on.
			return false;
		}

		$tmp_path = $directory . '/.hm-media-pii-cleaner-' . wp_generate_uuid4() . '.tmp';
		if ( ! copy( $source, $tmp_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			if ( is_file( $tmp_path ) ) {
				wp_delete_file( $tmp_path );
			}
			return false;
		}

		if ( ! $this->files_match( $source, $tmp_path ) || ! rename( $tmp_path, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( is_file( $tmp_path ) ) {
				wp_delete_file( $tmp_path );
			}
			return false;
		}

		return $this->files_match( $source, $destination );
	}

	/**
	 * Open a file for reading.
	 *
	 * `Storage\copy_private()` reads a file that another handler is to write
	 * from this stream. A handler whose storage needs its own client to read
	 * from overrides this.
	 *
	 * @param string $path File path or stream URL.
	 * @return resource|null A readable stream positioned at the start, or null when the file can't be opened.
	 */
	public function open_read( string $path ) {
		$stream = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a file that can't be opened is reported as null.

		return is_resource( $stream ) ? $stream : null;
	}

	/**
	 * Write the whole of a stream to a destination that is never public, and check it.
	 *
	 * A local destination is filled through a sibling temporary file with mode
	 * 0600 and renamed into place, and any other stream destination is written to
	 * directly. The write counts only when the bytes written are `$expected_size`
	 * and the destination reads back with the same size and SHA-256 hash as the
	 * bytes streamed. A write that fails leaves nothing at the destination.
	 *
	 * @param string   $destination   Destination file path.
	 * @param resource $stream        Readable stream positioned at the start of the contents.
	 * @param int      $expected_size Size in bytes of the contents.
	 * @return bool Whether the destination was committed and verified.
	 */
	public function write_private_from( string $destination, $stream, int $expected_size ) : bool {
		if ( ! is_resource( $stream ) ) {
			return false;
		}

		$is_local = is_local_path( $destination );
		$target   = $destination;

		if ( $is_local ) {
			$directory = dirname( $destination );

			if ( ! is_dir( $directory ) || ! is_writable( $directory ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WP_Filesystem cannot express the streamed write-then-rename this function is built on.
				return false;
			}

			$target = $directory . '/.hm-media-pii-cleaner-' . wp_generate_uuid4() . '.tmp';
		}

		$handle = @fopen( $target, 'wb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a destination that can't be opened is reported as false.

		if ( false === $handle ) {
			return false;
		}

		if ( $is_local ) {
			@chmod( $target, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- quarantined files are for their owner only.
		}

		$hash    = hash_init( 'sha256' );
		$written = 0;

		while ( $written <= $expected_size ) {
			$chunk = fread( $stream, 1024 * 1024 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			if ( strlen( $chunk ) !== fwrite( $handle, $chunk ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$written = -1;
				break;
			}

			hash_update( $hash, $chunk );
			$written += strlen( $chunk );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$streamed_hash = hash_final( $hash );
		$stored_hash   = false;

		if ( $written === $expected_size ) {
			clearstatcache( true, $target );
			$stored_hash = hash_file( 'sha256', $target );
		}

		if ( ! is_string( $stored_hash ) || filesize( $target ) !== $expected_size || ! hash_equals( $streamed_hash, $stored_hash ) ) {
			$this->delete( $target );

			return false;
		}

		if ( $is_local && ! rename( $target, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			$this->delete( $target );

			return false;
		}

		$this->clear_stat_cache( $destination );

		return true;
	}

	/**
	 * Move a file to a destination that is never public.
	 *
	 * Two local paths are moved with a rename, which needs no read access to the
	 * file. Any other move, or a rename that fails, such as one across
	 * filesystems, copies the file and deletes the source once the copy is
	 * verified.
	 *
	 * @param string $source      Source file path.
	 * @param string $destination Destination file path.
	 * @return bool Whether the destination was committed and the source is confirmed gone.
	 */
	public function move_private( string $source, string $destination ) : bool {
		if ( is_local_path( $source ) && is_local_path( $destination ) && rename( $source, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			clearstatcache( true, $source );
			clearstatcache( true, $destination );

			return true;
		}

		return copy_private( $source, $destination ) && delete( $source );
	}

	/**
	 * Create a directory that other users can't read, for quarantined files.
	 *
	 * A local directory is checked and set up with one of two sets of rules. The
	 * strict rules are for the default location in the system temporary directory,
	 * where other users can create directories. The directory and its parent must
	 * not be links, must be owned by the user PHP runs as where that can be
	 * checked, and must end up with mode 0700. The other rules are for a location
	 * the site's implementer chose. The parent may be a link, such as a shared
	 * directory a deployment tool links to, but the directory itself may not be.
	 * Neither has to belong to the user PHP runs as, and neither may be accessible to
	 * other users after the plugin tries to set the mode 0700, so a directory
	 * that is shared with a group is accepted. For any other stream directory and
	 * its parent, a failure to change the mode is ignored.
	 *
	 * A local directory that can't be created is checked as well, because an
	 * existing parent that is a link, belongs to someone else or can't be made
	 * private is the likely reason, and that is a failed safety check. So is the
	 * nearest existing parent when this process can't write to it, such as a
	 * directory that another user owns. When none of those apply, a local
	 * directory that can't be created because the disk is full or a quota is
	 * used up is `no_space`.
	 *
	 * A directory that is there after `wp_mkdir_p()` reports a failure, such as one
	 * another process made first, is treated like one it made, unless it is a link.
	 *
	 * @param string $dir    Directory path or stream URL.
	 * @param bool   $strict Whether the strict rules apply to a local directory.
	 * @return string `ok` when the directory exists and, for a local path, is private. `no_space` when a local directory can't be created because the disk is full or a quota is used up. `uncreatable` when it can't be created for another reason. `unsafe:` followed by a short reason, such as `its parent directory is a symbolic link`, when a local directory exists but fails a safety check.
	 */
	public function prepare_directory( string $dir, bool $strict = true ) : string {
		$local = is_local_path( $dir );

		error_clear_last();

		$created = wp_mkdir_p( $dir );
		$error   = error_get_last();

		if ( ! $created ) {
			clearstatcache( true, $dir );
			$created = ! is_link( $dir ) && is_dir( $dir );
		}

		if ( ! $created ) {
			$unwritable = $local ? $this->unwritable_parent_problem( $dir ) : '';
			$problem    = $local ? $this->directory_problem( $dir, $strict, false ) : '';

			if ( '' === $problem ) {
				$problem = $unwritable;
			}

			if ( '' !== $problem ) {
				return 'unsafe:' . $problem;
			}

			return $local && $this->disk_is_full( $dir, $error ) ? 'no_space' : 'uncreatable';
		}

		if ( ! $local ) {
			@chmod( dirname( $dir ), 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- quarantine must not be world-readable; a failure here is non-fatal.
			@chmod( $dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- quarantine must not be world-readable; a failure here is non-fatal.

			return 'ok';
		}

		$problem = $this->directory_problem( $dir, $strict );

		return '' === $problem ? 'ok' : 'unsafe:' . $problem;
	}

	/**
	 * Check whether the nearest existing parent of a local directory stops this process creating it.
	 *
	 * @param string $dir Local directory path that couldn't be created.
	 * @return string The reason the nearest existing parent can't be written to, or an empty string when there is no such parent or it can be written to.
	 */
	private function unwritable_parent_problem( string $dir ) : string {
		$parent = $this->nearest_existing_parent( $dir );

		clearstatcache( true, $parent );

		return is_dir( $parent ) && ! wp_is_writable( $parent ) ? 'an existing parent directory is not writable by this process' : '';
	}

	/**
	 * Find the nearest parent of a local path that exists.
	 *
	 * @param string $dir Local directory path.
	 * @return string The parent path, or the root of the path when none of its parents exists.
	 */
	private function nearest_existing_parent( string $dir ) : string {
		$parent = dirname( rtrim( $dir, '/' ) );

		while ( $parent !== dirname( $parent ) && ! is_dir( $parent ) ) {
			$parent = dirname( $parent );
		}

		return $parent;
	}

	/**
	 * Check whether a local directory couldn't be created because the disk is full or a quota is used up.
	 *
	 * @param string                                                          $dir   Local directory path that couldn't be created.
	 * @param array{type: int, message: string, file: string, line: int}|null $error The last PHP error after the failed attempt, if any.
	 * @return bool Whether the error says there is no space or the quota is exceeded, or the nearest existing parent has less than 1 MiB free. A free space that PHP can't report, or a `disk_free_space()` that is disabled, is ignored.
	 */
	private function disk_is_full( string $dir, ?array $error ) : bool {
		if ( null !== $error && 1 === preg_match( '/No space left on device|Dis[ck] quota exceeded/i', $error['message'] ) ) {
			return true;
		}

		if ( ! function_exists( 'disk_free_space' ) ) {
			return false;
		}

		$free = @disk_free_space( $this->nearest_existing_parent( $dir ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failure means the free space is unknown.

		return false !== $free && $free < 1048576;
	}

	/**
	 * Check a local directory and its parent against the safety checks of `prepare_directory()`.
	 *
	 * @param string $dir        Local directory path.
	 * @param bool   $strict     Whether the strict rules apply.
	 * @param bool   $must_exist Whether a directory that doesn't exist fails the check. When false it is skipped, but a path that exists and isn't a directory still fails.
	 * @return string The reason a directory fails a check, or an empty string when none does.
	 */
	private function directory_problem( string $dir, bool $strict, bool $must_exist = true ) : string {
		$dir         = rtrim( $dir, '/' );
		$directories = [
			dirname( $dir ) => 'its parent directory',
			$dir            => 'the directory',
		];

		foreach ( $directories as $directory => $label ) {
			clearstatcache( true, $directory );

			if ( ! $must_exist && ! is_link( $directory ) && ! file_exists( $directory ) ) {
				continue;
			}

			$problem = $this->private_directory_problem( $directory, $label, $strict, ! $strict && dirname( $dir ) === $directory );

			if ( '' !== $problem ) {
				return $problem;
			}
		}

		return '';
	}

	/**
	 * Make a local directory private and check that it is.
	 *
	 * @param string $directory  Directory path.
	 * @param string $label      What to call the directory in the reason.
	 * @param bool   $strict     Whether the strict rules apply: the directory must belong to the user PHP runs as and end up with mode 0700. Otherwise only the access of other users is removed, when they have any, and the directory fails the check when they still have it.
	 * @param bool   $allow_link Whether the path may be a link to a directory.
	 * @return string The reason the path is a link, isn't a directory, belongs to another user, or can't be made private enough, or an empty string when it passes.
	 */
	private function private_directory_problem( string $directory, string $label, bool $strict, bool $allow_link ) : string {
		clearstatcache( true, $directory );

		if ( ! $allow_link && is_link( $directory ) ) {
			return $label . ' is a symbolic link';
		}

		if ( ! is_dir( $directory ) ) {
			return $label . ' is not a directory';
		}

		if ( $strict && function_exists( 'posix_geteuid' ) && fileowner( $directory ) !== posix_geteuid() ) {
			return $label . ' belongs to another user';
		}

		if ( ! $strict && 0 === ( fileperms( $directory ) & 0007 ) ) {
			return '';
		}

		@chmod( $directory, $strict ? 0700 : fileperms( $directory ) & 0770 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- quarantine must not be world-readable; the mode is checked below.
		clearstatcache( true, $directory );

		if ( ! $strict ) {
			return 0 === ( fileperms( $directory ) & 0007 ) ? '' : $label . ' can be accessed by other users';
		}

		return 0700 === ( fileperms( $directory ) & 0777 ) ? '' : $label . ' does not have mode 0700';
	}

	/**
	 * Build a destination path inside a directory that no existing file there uses.
	 *
	 * @param string $dir  Directory path or stream URL.
	 * @param string $path Path of the file that is going to be put there.
	 * @return string Destination path.
	 */
	public function unique_destination( string $dir, string $path ) : string {
		return $dir . '/' . wp_unique_filename( $dir, wp_basename( $path ) );
	}

	/**
	 * May a file at this path be deleted when it can't be copied somewhere private first?
	 *
	 * @param string $path File path or stream URL.
	 * @return bool
	 */
	public function can_delete_without_copy( string $path ) : bool {
		return true;
	}

	/**
	 * Drop cached `stat()` results for a path.
	 *
	 * @param string $path File path or stream URL.
	 */
	public function clear_stat_cache( string $path ) : void {
		clearstatcache( true, $path );
	}

	/**
	 * Get a file's SHA-256 hash, reading it in chunks.
	 *
	 * @param string $path File path or stream URL.
	 * @return string|null The hash, or null when the file can't be read.
	 */
	public function sha256( string $path ) : ?string {
		clearstatcache( true, $path );
		$hash = @hash_file( 'sha256', $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file that can't be read is reported as null.

		return is_string( $hash ) ? $hash : null;
	}

	/**
	 * Copy a file to a destination through a sibling temporary file.
	 *
	 * The destination's directory is created when it is missing. The temporary file
	 * gets the mode core gives an upload, the directory's mode without the execute
	 * bits, and is renamed into place, so the destination is never half written.
	 * The copy is not checked here.
	 *
	 * @param string     $source      Source file path or stream URL.
	 * @param string     $destination Destination file path.
	 * @param array|null $acl_params  ACL parameters, which only object storage uses.
	 * @return bool Whether the destination was written.
	 */
	public function restore_file( string $source, string $destination, ?array $acl_params = null ) : bool {
		$temporary = $this->temporary_beside( $destination );

		if ( null === $temporary ) {
			return false;
		}

		if ( ! copy( $source, $temporary ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			$this->discard( $temporary );

			return false;
		}

		return $this->commit_temporary( $temporary, $destination );
	}

	/**
	 * Name a temporary file beside a destination, after making sure its directory is there and can be written to.
	 *
	 * @param string $destination Destination file path.
	 * @return string|null The temporary path, or null when the directory can't be used.
	 */
	protected function temporary_beside( string $destination ) : ?string {
		$directory = dirname( $destination );

		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			return null;
		}

		if ( ! is_writable( $directory ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WP_Filesystem cannot express the streamed copy-then-rename this function is built on.
			return null;
		}

		return $directory . '/.hm-media-pii-cleaner-' . wp_generate_uuid4() . '.tmp';
	}

	/**
	 * Give a temporary file the mode of an upload and rename it to its destination.
	 *
	 * @param string $temporary   Temporary file path.
	 * @param string $destination Destination file path.
	 * @return bool Whether the destination was written.
	 */
	protected function commit_temporary( string $temporary, string $destination ) : bool {
		clearstatcache( true, dirname( $destination ) );
		$mode = fileperms( dirname( $destination ) );

		if ( false !== $mode ) {
			@chmod( $temporary, $mode & 0666 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- an upload gets its directory's mode without the execute bits, as in core.
		}

		if ( ! rename( $temporary, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			$this->discard( $temporary );

			return false;
		}

		$this->clear_stat_cache( $destination );

		return true;
	}

	/**
	 * Remove a temporary file that is no longer wanted.
	 *
	 * @param string $temporary Temporary file path.
	 */
	protected function discard( string $temporary ) : void {
		if ( is_file( $temporary ) ) {
			wp_delete_file( $temporary );
		}
	}

	/**
	 * Do two files have the same size and SHA-256 hash?
	 *
	 * @param string $first  First file path.
	 * @param string $second Second file path.
	 * @return bool
	 */
	protected function files_match( string $first, string $second ) : bool {
		clearstatcache( true, $first );
		clearstatcache( true, $second );
		$first_size  = filesize( $first );
		$second_size = filesize( $second );
		$first_hash  = hash_file( 'sha256', $first );
		$second_hash = hash_file( 'sha256', $second );

		return false !== $first_size
			&& $first_size === $second_size
			&& is_string( $first_hash )
			&& is_string( $second_hash )
			&& hash_equals( $first_hash, $second_hash );
	}
}
