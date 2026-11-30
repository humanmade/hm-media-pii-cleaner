<?php
/**
 * A stream wrapper that maps `scheme://path` to a directory on disk, standing
 * in for S3 Uploads' local mode and for any other wrapper whose stat can be
 * trusted. Like those wrappers it has no `stream_lock()`, so PHP refuses
 * `LOCK_EX` writes to it.
 */

namespace HM\MediaPiiCleaner\Tests\Stubs;

class DirectoryStreamWrapper {

	/**
	 * Directory each registered scheme maps to.
	 *
	 * @var array<string, string>
	 */
	public static array $roots = [];

	/**
	 * @var resource|null
	 */
	public $context;

	/**
	 * @var resource|null
	 */
	private $handle;

	/**
	 * Map a scheme to a directory, registering the wrapper if needed.
	 */
	public static function register( string $scheme, string $root ) : void {
		if ( in_array( $scheme, stream_get_wrappers(), true ) ) {
			stream_wrapper_unregister( $scheme );
		}

		stream_wrapper_register( $scheme, self::class );
		self::$roots[ $scheme ] = rtrim( $root, '/' );
	}

	public static function unregister( string $scheme ) : void {
		if ( in_array( $scheme, stream_get_wrappers(), true ) ) {
			stream_wrapper_unregister( $scheme );
		}

		unset( self::$roots[ $scheme ] );
	}

	/**
	 * Turn a wrapper URL into the path it maps to.
	 */
	public static function map( string $url ) : string {
		[ $scheme, $rest ] = explode( '://', $url, 2 );

		return self::$roots[ $scheme ] . '/' . ltrim( $rest, '/' );
	}

	public function stream_open( string $path, string $mode, int $options, ?string &$opened_path ) : bool {
		$mapped = self::map( $path );

		if ( ! str_contains( $mode, 'r' ) && ! is_dir( dirname( $mapped ) ) ) {
			return false;
		}

		$handle = @fopen( $mapped, $mode ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return false;
		}

		$this->handle = $handle;

		return true;
	}

	public function stream_read( int $count ) : string|false {
		return fread( $this->handle, $count ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
	}

	public function stream_write( string $data ) : int|false {
		return fwrite( $this->handle, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}

	public function stream_eof() : bool {
		return feof( $this->handle );
	}

	public function stream_close() : void {
		fclose( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	public function stream_stat() : array|false {
		return fstat( $this->handle );
	}

	public function stream_set_option( int $option, int $arg1, ?int $arg2 ) : bool {
		return false;
	}

	public function url_stat( string $path, int $flags ) : array|false {
		clearstatcache( true, self::map( $path ) );

		return @stat( self::map( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	public function unlink( string $path ) : bool {
		return @unlink( self::map( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
	}

	public function rename( string $path_from, string $path_to ) : bool {
		return @rename( self::map( $path_from ), self::map( $path_to ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
	}

	public function mkdir( string $path, int $mode, int $options ) : bool {
		return @mkdir( self::map( $path ), $mode, (bool) ( $options & STREAM_MKDIR_RECURSIVE ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
	}
}
