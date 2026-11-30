<?php
/**
 * Command line helpers for the corpus tests: running processes, qpdf and
 * exiftool wrappers, marker scanning and structural feature detection.
 */

namespace HM\MediaPiiCleaner\Tests\Corpus;

class Tools {

	/**
	 * Structural features the corpus tracks through sanitization, and the pattern
	 * that finds each one in a qpdf QDF dump.
	 */
	public const FEATURE_PATTERNS = [
		'tagged'        => '#/StructTreeRoot\b#',
		'links'         => '#/Subtype\s*/Link\b#',
		'outlines'      => '#/Outlines\b#',
		'forms'         => '#/AcroForm\b#',
		'xfa'           => '#/XFA\b#',
		'embedded_file' => '#/EmbeddedFiles\b#',
		'javascript'    => '#/(?:JavaScript|JS)(?![A-Za-z])#',
		'page_labels'   => '#/PageLabels\b#',
	];

	/**
	 * Exiftool tag names (without the group) that must never carry a value after sanitizing.
	 */
	private const PERSONAL_TAG_PATTERN = '/^(?:Author|Creator|Producer|CreatorTool|MSIP)/i';

	/**
	 * Whether a command is on the PATH.
	 */
	public static function has( string $command ) : bool {
		$result = self::run( [ 'sh', '-c', 'command -v ' . escapeshellarg( $command ) ] );

		return 0 === $result['exit'];
	}

	/**
	 * Run a command without a shell.
	 *
	 * @param string[] $command Program and arguments.
	 * @param int      $timeout Seconds before the process is killed.
	 * @return array{exit: int, stdout: string, stderr: string, timed_out: bool}
	 */
	public static function run( array $command, int $timeout = 120 ) : array {
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );

		if ( ! is_resource( $process ) ) {
			return [
				'exit'      => 127,
				'stdout'    => '',
				'stderr'    => 'Could not start the process.',
				'timed_out' => false,
			];
		}

		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$stdout    = '';
		$stderr    = '';
		$deadline  = microtime( true ) + $timeout;
		$timed_out = false;

		while ( true ) {
			$read = [ $pipes[1], $pipes[2] ];
			$none = null;
			if ( false !== stream_select( $read, $none, $none, 0, 200000 ) ) {
				foreach ( $read as $stream ) {
					$chunk = fread( $stream, 1048576 );
					if ( false !== $chunk && '' !== $chunk ) {
						if ( $stream === $pipes[1] ) {
							$stdout .= $chunk;
						} else {
							$stderr .= $chunk;
						}
					}
				}
			}

			$status = proc_get_status( $process );
			if ( ! $status['running'] ) {
				break;
			}

			if ( microtime( true ) > $deadline ) {
				$timed_out = true;
				proc_terminate( $process, 9 );
				break;
			}
		}

		$stdout .= (string) stream_get_contents( $pipes[1] );
		$stderr .= (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit = proc_close( $process );

		return [
			'exit'      => $status['running'] ? $exit : $status['exitcode'],
			'stdout'    => $stdout,
			'stderr'    => $stderr,
			'timed_out' => $timed_out,
		];
	}

	/**
	 * Decompressed, decrypted view of a PDF with object streams expanded.
	 *
	 * @return string|null Null when qpdf can't read the file.
	 */
	public static function qdf( string $path, string $password = '' ) : ?string {
		$result = self::run( [ 'qpdf', '--qdf', '--object-streams=disable', '--decrypt', '--password=' . $password, $path, '-' ] );

		return 0 === $result['exit'] || 3 === $result['exit'] ? $result['stdout'] : null;
	}

	/**
	 * Whether `qpdf --check` passes with no errors and no warnings.
	 */
	public static function qpdf_check( string $path, string $password = '' ) : bool {
		return 0 === self::run( [ 'qpdf', '--check', '--password=' . $password, $path ] )['exit'];
	}

	/**
	 * Page count according to qpdf, or null when qpdf can't read the file.
	 */
	public static function page_count( string $path, string $password = '' ) : ?int {
		$result = self::run( [ 'qpdf', '--show-npages', '--password=' . $password, $path ] );

		return 0 === $result['exit'] || 3 === $result['exit'] ? (int) trim( $result['stdout'] ) : null;
	}

	/**
	 * The /Title of the document's Info dictionary, read through qpdf, or null when there is none.
	 */
	public static function info_title( string $path, string $password = '' ) : ?string {
		$result = self::run( [ 'qpdf', '--json=2', '--json-key=qpdf', '--password=' . $password, $path ] );
		$json   = 0 === $result['exit'] || 3 === $result['exit'] ? json_decode( $result['stdout'], true ) : null;
		$info   = $json['qpdf'][1]['trailer']['value']['/Info'] ?? null;
		$title  = is_string( $info ) ? ( $json['qpdf'][1][ 'obj:' . $info ]['value']['/Title'] ?? null ) : null;

		if ( ! is_string( $title ) || strlen( $title ) < 2 ) {
			return null;
		}

		$value = substr( $title, 2 );
		if ( 'b:' === substr( $title, 0, 2 ) ) {
			$bytes = (string) hex2bin( $value );
			$value = str_starts_with( $bytes, "\xFE\xFF" ) ? mb_convert_encoding( substr( $bytes, 2 ), 'UTF-8', 'UTF-16BE' ) : $bytes;
		}

		return '' === trim( $value ) ? null : trim( $value );
	}

	/**
	 * Every tag exiftool reads from a file, including earlier revisions, keyed `Group:Tag`.
	 *
	 * @return array<string, mixed>|null Null when exiftool fails.
	 */
	public static function exiftool( string $path ) : ?array {
		$result = self::run( [ 'exiftool', '-j', '-a', '-G1', $path ] );
		$json   = json_decode( $result['stdout'], true );

		return is_array( $json ) && isset( $json[0] ) && is_array( $json[0] ) ? $json[0] : null;
	}

	/**
	 * Names of personal tags that hold a value. Values are never returned.
	 *
	 * @param array<string, mixed> $tags Result of exiftool().
	 * @return string[]
	 */
	public static function personal_tags( array $tags ) : array {
		$found = [];

		foreach ( $tags as $key => $value ) {
			$name = substr( (string) strrchr( ':' . $key, ':' ), 1 );
			if ( 1 === preg_match( self::PERSONAL_TAG_PATTERN, $name ) && '' !== trim( self::flatten( $value ) ) ) {
				$found[] = $key;
			}
		}

		return $found;
	}

	/**
	 * Whether exiftool output mentions the generated marker prefix anywhere.
	 *
	 * @param array<string, mixed> $tags Result of exiftool().
	 */
	public static function has_marker_prefix( array $tags ) : bool {
		return str_contains( (string) json_encode( $tags ), 'PIIMARK' );
	}

	/**
	 * Markers found in the given byte strings, in plain, hex-string and UTF-16BE forms.
	 *
	 * @param string[] $markers Marker strings.
	 * @param string[] $haystacks Byte strings to search, such as raw file bytes and a QDF dump.
	 * @return string[] The markers that appear in any of them.
	 */
	public static function find_markers( array $markers, array $haystacks ) : array {
		$found = [];

		foreach ( $markers as $marker ) {
			foreach ( self::needles( $marker ) as $needle ) {
				foreach ( $haystacks as $haystack ) {
					if ( str_contains( $haystack, $needle ) ) {
						$found[] = $marker;
						continue 3;
					}
				}
			}
		}

		return $found;
	}

	/**
	 * Every byte pattern a marker can appear as in a PDF string.
	 *
	 * @return string[]
	 */
	private static function needles( string $marker ) : array {
		$utf16 = mb_convert_encoding( $marker, 'UTF-16BE', 'UTF-8' );

		return [
			$marker,
			$utf16,
			bin2hex( $marker ),
			strtoupper( bin2hex( $marker ) ),
			bin2hex( $utf16 ),
			strtoupper( bin2hex( $utf16 ) ),
		];
	}

	/**
	 * Which structural features a QDF dump contains.
	 *
	 * @return array<string, bool>
	 */
	public static function features( string $qdf ) : array {
		$present = [];

		foreach ( self::FEATURE_PATTERNS as $feature => $pattern ) {
			$present[ $feature ] = 1 === preg_match( $pattern, $qdf );
		}

		return $present;
	}

	private static function flatten( mixed $value ) : string {
		return is_array( $value ) ? implode( ' ', array_map( [ self::class, 'flatten' ], $value ) ) : (string) $value;
	}
}
