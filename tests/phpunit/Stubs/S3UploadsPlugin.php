<?php
/**
 * Stand-ins for the parts of S3 Uploads that this plugin calls: the plugin
 * class that hands out the S3 client, and the `s3://` stream wrapper.
 */

namespace S3_Uploads {

	class Plugin {

		/**
		 * The client `s3()` returns.
		 */
		public static ?\Aws\S3\S3Client $client = null;

		private static ?self $instance = null;

		public static function get_instance() : self {
			return self::$instance ??= new self();
		}

		public function s3() : \Aws\S3\S3Client {
			return self::$client ?? throw new \LogicException( 'No S3 client is configured for this test.' );
		}
	}
}

namespace HM\MediaPiiCleaner\Tests\Stubs {

	/**
	 * A read-only `s3://` stream wrapper over an in-memory list of object
	 * bodies. Like S3 Uploads' wrapper it reports an object it can't find as
	 * missing, and it can't tell that apart from an error.
	 */
	class FakeS3StreamWrapper {

		/**
		 * Object bodies keyed by `bucket/key`.
		 *
		 * @var array<string, string>
		 */
		public static array $objects = [];

		/**
		 * Keys of objects the wrapper can't open, although it can stat them.
		 *
		 * @var string[]
		 */
		public static array $unreadable = [];

		/**
		 * @var resource|null
		 */
		public $context;

		private string $body     = '';
		private int    $position = 0;

		public static function register() : void {
			self::$objects    = [];
			self::$unreadable = [];
			stream_wrapper_register( 's3', self::class );
		}

		public static function unregister() : void {
			stream_wrapper_unregister( 's3' );
			self::$objects    = [];
			self::$unreadable = [];
		}

		public function stream_open( string $path, string $mode, int $options, ?string &$opened_path ) : bool {
			$key = substr( $path, 5 );

			if ( ! isset( self::$objects[ $key ] ) || in_array( $key, self::$unreadable, true ) || str_contains( $mode, 'w' ) ) {
				return false;
			}

			$this->body     = self::$objects[ $key ];
			$this->position = 0;

			return true;
		}

		public function stream_read( int $count ) : string|false {
			$chunk           = substr( $this->body, $this->position, $count );
			$this->position += strlen( $chunk );

			return $chunk;
		}

		public function stream_eof() : bool {
			return $this->position >= strlen( $this->body );
		}

		public function stream_stat() : array|false {
			return [
				'mode' => 0100644,
				'size' => strlen( $this->body ),
			];
		}

		public function url_stat( string $path, int $flags ) : array|false {
			$body = self::$objects[ substr( $path, 5 ) ] ?? null;

			return null === $body ? false : [
				'mode' => 0100644,
				'size' => strlen( $body ),
			];
		}

		public function stream_set_option( int $option, int $arg1, ?int $arg2 ) : bool {
			return false;
		}
	}
}
