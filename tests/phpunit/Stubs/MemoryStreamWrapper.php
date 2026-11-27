<?php
/**
 * A tiny in-memory stream wrapper standing in for an object store such as
 * `s3://`. Like those wrappers it has no `stream_lock()`, so PHP refuses
 * `LOCK_EX` writes to it.
 */

namespace HM\MediaPiiCleaner\Tests\Stubs;

class MemoryStreamWrapper {

	/**
	 * Stored objects keyed by full URL.
	 *
	 * @var array<string, string>
	 */
	public static array $objects = [];

	/**
	 * Sizes to report from a stat instead of the stored length, keyed by full URL.
	 *
	 * @var array<string, int>
	 */
	public static array $reported_sizes = [];

	/**
	 * @var resource|null
	 */
	public $context;

	private string $key = '';
	private int $position = 0;

	public static function register() : void {
		if ( ! in_array( 'hmpcmem', stream_get_wrappers(), true ) ) {
			stream_wrapper_register( 'hmpcmem', self::class );
		}
		self::$objects        = [];
		self::$reported_sizes = [];
	}

	public function stream_open( string $path, string $mode, int $options, ?string &$opened_path ) : bool {
		$this->key      = $path;
		$this->position = 0;

		if ( str_contains( $mode, 'r' ) && ! isset( self::$objects[ $path ] ) ) {
			return false;
		}

		if ( str_contains( $mode, 'w' ) ) {
			self::$objects[ $path ] = '';
		}

		self::$objects[ $path ] ??= '';

		return true;
	}

	public function stream_read( int $count ) : string|false {
		$chunk           = substr( self::$objects[ $this->key ], $this->position, $count );
		$this->position += strlen( $chunk );

		return $chunk;
	}

	public function stream_write( string $data ) : int {
		self::$objects[ $this->key ] = substr( self::$objects[ $this->key ], 0, $this->position ) . $data;
		$this->position             += strlen( $data );

		return strlen( $data );
	}

	public function stream_eof() : bool {
		return $this->position >= strlen( self::$objects[ $this->key ] );
	}

	public function stream_stat() : array|false {
		return $this->stat( $this->key );
	}

	public function url_stat( string $path, int $flags ) : array|false {
		return $this->stat( $path );
	}

	public function stream_set_option( int $option, int $arg1, ?int $arg2 ) : bool {
		return false;
	}

	public function unlink( string $path ) : bool {
		unset( self::$objects[ $path ] );

		return true;
	}

	private function stat( string $path ) : array|false {
		if ( ! isset( self::$objects[ $path ] ) ) {
			return false;
		}

		return [
			'mode' => 0100644,
			'size' => self::$reported_sizes[ $path ] ?? strlen( self::$objects[ $path ] ),
		];
	}
}
