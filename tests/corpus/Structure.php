<?php
/**
 * Reads the byte layout of a PDF for the corpus tests: its chain of cross-reference sections,
 * and whether every byte belongs to the document qpdf reads from it.
 */

namespace HM\MediaPiiCleaner\Tests\Corpus;

class Structure {

	private const WHITESPACE = "\0\t\n\f\r ";

	/** Regex for one PDF whitespace byte. */
	private const SPACE = '[\x00\t\n\f\r ]';

	/** Regex lookahead for the end of a token: whitespace, a delimiter or the end of the data. */
	private const BOUNDARY = '(?![^\x00\t\n\f\r ()<>\[\]{}\/%])';

	private string $data;

	private int $length;

	/** @var int[] Offsets of the comments read so far. */
	private array $comments = [];

	/**
	 * @param string      $file Path of the PDF.
	 * @param string|null $data Bytes to read instead of the file's, such as a decoded object stream.
	 */
	public function __construct( private string $file, ?string $data = null ) {
		$this->data   = $data ?? (string) file_get_contents( $file );
		$this->length = strlen( $this->data );
	}

	/**
	 * Number of revisions in the file: the cross-reference sections a reader visits from the last
	 * `startxref` through each `/Prev`, not counting the first-page section of a linearized file.
	 *
	 * @return int|null Null when the chain can't be followed, or qpdf reads it differently.
	 */
	public function revisions() : ?int {
		$sections = $this->sections();
		$trailer  = $this->qpdf_objects()['trailer']['value'] ?? null;

		if ( null === $sections || ! is_array( $trailer ) || isset( $trailer['/Prev'] ) !== count( $sections ) > 1 ) {
			return null;
		}

		return count( $sections ) - ( null === $this->linearization( $sections ) ? 0 : 1 );
	}

	/**
	 * Reasons the file holds more than the document qpdf reads from it. Empty when every byte is
	 * the header, an object in use, a cross-reference section or whitespace, every object in use
	 * can be reached from the trailer, and there are no comments.
	 *
	 * @return string[]
	 */
	public function leftovers() : array {
		$xref     = $this->xref();
		$sections = $this->sections();
		$objects  = $this->qpdf_objects();

		if ( null === $xref || null === $sections || null === $objects ) {
			return [ 'The cross-reference data could not be read.' ];
		}

		// Objects that hold the file together and are never referenced from the document.
		$structural = [];
		$first      = $this->linearization( $sections );
		$hint       = false;
		if ( null !== $first ) {
			$hint         = array_search( $first['value']['dict']['/H']['array'][0] ?? null, $xref['offsets'], true );
			$structural[] = $first['id'];
			$structural[] = $hint;
		}

		$this->comments = [];

		try {
			$parsed = $this->tile( $xref['offsets'], $sections );
		} catch ( \RuntimeException $e ) {
			return [ $e->getMessage() ];
		}

		$problems = [];
		if ( [] !== $this->comments ) {
			$problems[] = sprintf( '%d comment(s) outside the header, the first at byte %d.', count( $this->comments ), $this->comments[0] );
		}

		// Dictionaries the parser accepts as they are. A string in one can't be told from personal data.
		$dictionaries = [];
		$identified   = [];
		if ( null !== $first ) {
			$dictionaries["the linearization dictionary (object {$first['id']})"] = $first['value']['dict'];

			$hint_object = false === $hint ? null : ( $parsed[ $hint ] ?? null );
			if ( null === $hint_object || null === $hint_object['stream'] || ! is_int( $hint_object['value']['dict']['/S'] ?? null ) ) {
				$problems[] = 'The /H entry of the linearization dictionary does not point at a hint stream.';
			} else {
				$dictionaries["the hint stream (object $hint)"] = $hint_object['value']['dict'];
			}
		}

		foreach ( $sections as $section ) {
			if ( null !== $section['id'] ) {
				$dictionaries[ "the cross-reference stream (object {$section['id']})" ] = $section['trailer'];
				$identified[]                                                       = "the cross-reference stream (object {$section['id']})";
			}
			$structural[] = $section['id'];
			$hybrid       = $section['trailer']['/XRefStm'] ?? null;
			if ( null !== $hybrid ) {
				$id           = array_search( $hybrid, $xref['offsets'], true );
				$structural[] = $id;
				if ( false === $id || '/XRef' !== ( $parsed[ $id ]['value']['dict']['/Type'] ?? null ) ) {
					$problems[] = 'An /XRefStm entry does not point at a cross-reference stream.';
				}
			}
		}

		$containers = array_unique( array_column( $xref['compressed'], 0 ) );
		foreach ( $containers as $number ) {
			if ( '/ObjStm' !== ( $parsed[ "$number 0" ]['value']['dict']['/Type'] ?? null ) ) {
				$problems[] = "Object $number is used as an object stream but is not one.";
			}
		}
		foreach ( $parsed as $id => $object ) {
			if ( '/ObjStm' === ( $object['value']['dict']['/Type'] ?? null ) && null !== $object['stream'] ) {
				$dictionaries[ "the object stream (object $id)" ] = $object['value']['dict'];
				array_push( $problems, ...$this->object_stream_leftovers( $id, $object['value']['dict'], $xref['compressed'] ) );
				if ( in_array( (int) $id, $containers, true ) ) {
					$structural[] = $id;
				}
			}
		}

		foreach ( $dictionaries as $name => $dictionary ) {
			foreach ( $dictionary as $key => $value ) {
				// The file identifier, in a cross-reference stream, is the one value the specification defines as a string here.
				if ( ( '/ID' !== $key || ! in_array( $name, $identified, true ) ) && self::has_string( $value ) ) {
					$problems[] = "A string value in $name ($key).";
				}
			}
		}

		$unreferenced = array_values( array_diff( self::unreferenced( $objects ), $structural ) );
		if ( [] !== $unreferenced ) {
			$problems[] = sprintf( '%d object(s) are not referenced from the document, the first is object %s.', count( $unreferenced ), $unreferenced[0] );
		}

		return $problems;
	}

	/**
	 * Check that the header, the objects qpdf lists and the cross-reference sections cover the
	 * file from its first byte to its last, with only whitespace between them and a `startxref`
	 * line after each section.
	 *
	 * @param array<string, int>               $offsets  Offset of each object in use, keyed "number generation".
	 * @param array<int, array<string, mixed>> $sections Result of sections().
	 * @return array<string, array<string, mixed>> The objects read, keyed "number generation".
	 * @throws \RuntimeException When a byte can't be placed.
	 */
	private function tile( array $offsets, array $sections ) : array {
		$anchors = [];
		foreach ( $offsets as $id => $offset ) {
			$anchors[] = [ $offset, (string) $id ];
		}
		foreach ( $sections as $section ) {
			if ( null === $section['id'] ) {
				$anchors[] = [ $section['offset'], null ];
			} elseif ( ( $offsets[ $section['id'] ] ?? null ) !== $section['offset'] ) {
				throw new \RuntimeException( "The cross-reference stream at byte {$section['offset']} is not an object qpdf lists." );
			}
		}
		usort( $anchors, static fn( array $a, array $b ) : int => $a[0] <=> $b[0] );

		$pos     = $this->header_end();
		$objects = [];
		$streams = array_column( $sections, 'id' );
		$tail    = false;

		foreach ( $anchors as [ $offset, $id ] ) {
			$this->gap( $pos, $offset, $tail );
			$tail = null === $id || in_array( $id, $streams, true );

			if ( null === $id ) {
				$pos = $this->section( $offset )['end'];
				continue;
			}

			$object = $this->object( $offset, $offsets );
			if ( $object['id'] !== $id ) {
				throw new \RuntimeException( "Byte $offset holds object {$object['id']}, but qpdf lists object $id there." );
			}

			$objects[ $id ] = $object;
			$pos            = $object['end'];
		}

		$this->gap( $pos, $this->length, $tail );

		return $objects;
	}

	/**
	 * Check that the bytes between two items are whitespace, with one `startxref` line and its
	 * `%%EOF` allowed after a cross-reference section.
	 *
	 * @param int  $from    Offset after the first item.
	 * @param int  $to      Offset of the second item, or the length of the file.
	 * @param bool $section Whether the first item is a cross-reference section.
	 * @throws \RuntimeException When they hold anything else, or the second item starts inside the first.
	 */
	private function gap( int $from, int $to, bool $section ) : void {
		if ( $to < $from ) {
			throw new \RuntimeException( "The item at byte $to starts inside the one before it." );
		}

		$pos = $from + strspn( $this->data, self::WHITESPACE, $from );
		if ( $section && 1 === preg_match( '/\Gstartxref' . self::SPACE . '+\d+' . self::SPACE . '+%%EOF' . self::SPACE . '*/', $this->data, $match, 0, $pos ) ) {
			$pos += strlen( $match[0] );
		}

		if ( $pos !== $to ) {
			throw new \RuntimeException( sprintf( 'The bytes from %d to %d are not part of the document qpdf reads.', min( $pos, $to ), $to ) );
		}
	}

	/**
	 * Offset of the first byte after the `%PDF-` line and the binary marker line.
	 *
	 * @throws \RuntimeException When the file starts with anything else.
	 */
	private function header_end() : int {
		if ( 1 !== preg_match( '/\G%PDF-\d\.\d(?:\r\n|\r|\n)(?:%[\x80-\xFF]{1,8}(?:\r\n|\r|\n))?/', $this->data, $match ) ) {
			throw new \RuntimeException( 'The file does not start with a plain PDF header.' );
		}

		return strlen( $match[0] );
	}

	/**
	 * The cross-reference sections a reader visits, newest first: the one the last `startxref`
	 * points at, then each one its `/Prev` points at.
	 *
	 * @return array<int, array{offset: int, id: ?string, trailer: array<string, mixed>, end: int}>|null Null when the chain can't be followed.
	 */
	private function sections() : ?array {
		if ( 1 !== preg_match( '/startxref' . self::SPACE . '+(\d+)' . self::SPACE . '+%%EOF' . self::SPACE . '*$/D', substr( $this->data, -1024 ), $match ) ) {
			return null;
		}

		$sections = [];
		$offset   = (int) $match[1];

		try {
			while ( null !== $offset ) {
				if ( isset( $sections[ $offset ] ) ) {
					return null;
				}

				$sections[ $offset ] = $this->section( $offset );
				$offset              = $sections[ $offset ]['trailer']['/Prev'] ?? null;

				if ( null !== $offset && ! is_int( $offset ) ) {
					return null;
				}
			}
		} catch ( \RuntimeException ) {
			return null;
		}

		return array_values( $sections );
	}

	/**
	 * Read the cross-reference section at an offset: a table with its trailer, or the dictionary
	 * of a cross-reference stream.
	 *
	 * @return array{offset: int, id: ?string, trailer: array<string, mixed>, end: int} `id` is the stream's object, null for a table. `end` is the offset after the trailer or the stream's dictionary.
	 * @throws \RuntimeException When there is no section there.
	 */
	private function section( int $offset ) : array {
		$pos = $offset;
		$id  = null;

		if ( $this->keyword( 'xref', $pos ) ) {
			while ( true ) {
				$pos += strspn( $this->data, self::WHITESPACE, $pos );
				if ( 1 !== preg_match( '/\G\d+ +(\d+)[ \t]*(?:\r\n|\r|\n)/', $this->data, $match, 0, $pos ) ) {
					break;
				}

				$pos += strlen( $match[0] );
				for ( $entry = 0; $entry < (int) $match[1]; $entry++ ) {
					$pos += strspn( $this->data, self::WHITESPACE, $pos );
					if ( 1 !== preg_match( '/\G\d{10} \d{5} [nf]' . self::BOUNDARY . '/', $this->data, $ignored, 0, $pos ) ) {
						throw new \RuntimeException( "The cross-reference table at byte $offset has a malformed entry at byte $pos." );
					}
					$pos += 18;
				}
			}

			if ( ! $this->keyword( 'trailer', $pos ) ) {
				throw new \RuntimeException( "The cross-reference table at byte $offset has no trailer." );
			}

			$trailer = $this->value( $pos );
		} else {
			$id      = $this->object_start( $pos );
			$trailer = $this->value( $pos );

			if ( '/XRef' !== ( $trailer['dict']['/Type'] ?? null ) ) {
				throw new \RuntimeException( "The object at byte $offset is not a cross-reference stream." );
			}
		}

		if ( ! isset( $trailer['dict'] ) ) {
			throw new \RuntimeException( "The trailer at byte $offset is not a dictionary." );
		}

		return [
			'offset'  => $offset,
			'id'      => $id,
			'trailer' => $trailer['dict'],
			'end'     => $pos,
		];
	}

	/**
	 * The linearization dictionary object, when the file is laid out as a linearized one: the chain
	 * ends with a section that sits before the one it continues from, and that section directly
	 * follows a first object holding /Linearized.
	 *
	 * @param array<int, array<string, mixed>> $sections Result of sections().
	 * @return array<string, mixed>|null
	 */
	private function linearization( array $sections ) : ?array {
		$count = count( $sections );
		if ( $count < 2 || $sections[ $count - 2 ]['offset'] > $sections[ $count - 1 ]['offset'] ) {
			return null;
		}

		try {
			$first = $this->object( $this->header_end(), [] );
		} catch ( \RuntimeException ) {
			return null;
		}

		$end = $first['end'] + strspn( $this->data, self::WHITESPACE, $first['end'] );

		return isset( $first['value']['dict']['/Linearized'] ) && $end === $sections[ $count - 2 ]['offset'] ? $first : null;
	}

	/**
	 * Problems with one object stream: a member that is not the copy in use, or bytes outside its members.
	 *
	 * @param string                               $id         The stream's "number generation".
	 * @param array<string, mixed>                 $dictionary The stream's dictionary.
	 * @param array<string, array{0: int, 1: int}> $compressed Stream number and index of each compressed object in use.
	 * @return string[]
	 */
	private function object_stream_leftovers( string $id, array $dictionary, array $compressed ) : array {
		$count  = $dictionary['/N'] ?? null;
		$first  = $dictionary['/First'] ?? null;
		$result = Tools::run( [ 'qpdf', '--show-object=' . str_replace( ' ', ',', $id ), '--filtered-stream-data', $this->file ] );

		if ( ! is_int( $count ) || ! is_int( $first ) || 0 !== $result['exit'] ) {
			return [ "Object stream $id could not be decoded." ];
		}

		$inner    = new self( $this->file, $result['stdout'] );
		$problems = [];

		try {
			$pos     = 0;
			$members = [];
			for ( $index = 0; $index < $count; $index++ ) {
				$members[] = [ $inner->value( $pos ), $inner->value( $pos ) ];
			}

			foreach ( $members as $index => [ $number, $offset ] ) {
				$inner->skip( $pos );
				if ( ! is_int( $number ) || ! is_int( $offset ) || $pos !== $first + $offset ) {
					throw new \RuntimeException( 'A member does not start where the previous one ends.' );
				}

				$inner->value( $pos );
				if ( [ (int) $id, $index ] !== ( $compressed[ "$number 0" ] ?? null ) ) {
					$problems[] = "Object stream $id holds a copy of object $number that is not the one in use.";
				}
			}

			$inner->skip( $pos );
			if ( $pos !== $inner->length || [] !== $inner->comments ) {
				throw new \RuntimeException( 'There are bytes after the last member.' );
			}
		} catch ( \RuntimeException ) {
			return [ "Object stream $id has bytes outside its objects." ];
		}

		return $problems;
	}

	/**
	 * Whether a value read by value() is, or holds, a string.
	 */
	private static function has_string( mixed $value ) : bool {
		if ( ! is_array( $value ) ) {
			return false;
		}

		if ( isset( $value['string'] ) ) {
			return true;
		}

		foreach ( $value['dict'] ?? $value['array'] ?? [] as $item ) {
			if ( self::has_string( $item ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Objects qpdf lists that can't be reached from the trailer. Bare integers, such as a stream
	 * length kept in its own object, are left out.
	 *
	 * @param array<string, mixed> $objects Result of qpdf_objects().
	 * @return string[] "number generation" of each one.
	 */
	private static function unreferenced( array $objects ) : array {
		$seen  = [];
		$queue = [ $objects['trailer']['value'] ?? null ];

		while ( [] !== $queue ) {
			$value = array_pop( $queue );

			if ( is_array( $value ) ) {
				array_push( $queue, ...array_values( $value ) );
			} elseif ( is_string( $value ) && 1 === preg_match( '/^\d+ \d+ R$/', $value ) && ! isset( $seen[ $value ] ) ) {
				$seen[ $value ] = true;
				$object         = $objects[ 'obj:' . $value ] ?? [];
				$queue[]        = $object['value'] ?? $object['stream']['dict'] ?? null;
			}
		}

		$unreferenced = [];
		foreach ( $objects as $key => $object ) {
			$reference = substr( (string) $key, 4 );
			if ( str_starts_with( (string) $key, 'obj:' ) && ! isset( $seen[ $reference ] ) && ! is_int( $object['value'] ?? null ) ) {
				$unreferenced[] = substr( $reference, 0, -2 );
			}
		}

		return $unreferenced;
	}

	/**
	 * Where qpdf finds each object: `qpdf --show-xref`.
	 *
	 * @return array{offsets: array<string, int>, compressed: array<string, array{0: int, 1: int}>}|null Keyed "number generation". Null when qpdf reports a problem or prints a line this doesn't know.
	 */
	private function xref() : ?array {
		$result = Tools::run( [ 'qpdf', '--show-xref', $this->file ] );
		$xref   = [
			'offsets'    => [],
			'compressed' => [],
		];

		if ( 0 !== $result['exit'] ) {
			return null;
		}

		foreach ( (array) preg_split( '/\R/', trim( $result['stdout'] ) ) as $line ) {
			if ( 1 === preg_match( '/^(\d+)\/(\d+): uncompressed; offset = (\d+)$/', (string) $line, $match ) ) {
				$xref['offsets'][ "$match[1] $match[2]" ] = (int) $match[3];
			} elseif ( 1 === preg_match( '/^(\d+)\/(\d+): compressed; stream = (\d+), index = (\d+)$/', (string) $line, $match ) ) {
				$xref['compressed'][ "$match[1] $match[2]" ] = [ (int) $match[3], (int) $match[4] ];
			} else {
				return null;
			}
		}

		return $xref;
	}

	/**
	 * Every object and the trailer as qpdf reads them, without stream data: the "qpdf" object of
	 * `qpdf --json`, keyed `obj:N G R` and `trailer`.
	 *
	 * @return array<string, mixed>|null Null when qpdf can't read the file.
	 */
	private function qpdf_objects() : ?array {
		$result = Tools::run( [ 'qpdf', '--json=2', '--json-key=qpdf', $this->file ] );
		$json   = 0 === $result['exit'] || 3 === $result['exit'] ? json_decode( $result['stdout'], true ) : null;

		return is_array( $json['qpdf'][1] ?? null ) ? $json['qpdf'][1] : null;
	}

	/**
	 * Read the indirect object at an offset, up to and including its `endobj`.
	 *
	 * @param int                $offset  Offset of its `N G obj`.
	 * @param array<string, int> $offsets Offset of each object in use, to resolve an indirect /Length.
	 * @return array{id: string, value: mixed, stream: ?array{0: int, 1: int}, end: int} `stream` is the offset and length of the stream data.
	 * @throws \RuntimeException When the bytes are not one well-formed object.
	 */
	private function object( int $offset, array $offsets ) : array {
		$pos    = $offset;
		$id     = $this->object_start( $pos );
		$value  = $this->value( $pos );
		$stream = null;

		$this->skip( $pos );

		if ( $this->keyword( 'stream', $pos ) ) {
			if ( "\r\n" === substr( $this->data, $pos, 2 ) ) {
				$pos += 2;
			} elseif ( "\n" === ( $this->data[ $pos ] ?? '' ) ) {
				++$pos;
			} else {
				throw new \RuntimeException( "The stream keyword of the object at byte $offset is not followed by a line end." );
			}

			$length = $value['dict']['/Length'] ?? null;
			if ( isset( $length['ref'], $offsets[ $length['ref'] ] ) ) {
				$length = $this->object( $offsets[ $length['ref'] ], [] )['value'];
			}

			$stream = [ $pos, $this->stream_length( $id, $pos, $length ) ];
			$pos   += $stream[1];
			$pos   += strspn( $this->data, self::WHITESPACE, $pos );

			if ( ! $this->keyword( 'endstream', $pos ) ) {
				throw new \RuntimeException( "The stream of the object at byte $offset is not followed by endstream." );
			}

			$this->skip( $pos );
		}

		if ( ! $this->keyword( 'endobj', $pos ) ) {
			throw new \RuntimeException( "The object at byte $offset does not end with endobj." );
		}

		return [
			'id'     => $id,
			'value'  => $value,
			'stream' => $stream,
			'end'    => $pos,
		];
	}

	/**
	 * Length of the stream data that starts at an offset: its /Length when `endstream` follows that
	 * many bytes. Otherwise the length of the data qpdf recovers for the object, when the file
	 * holds exactly those bytes there.
	 *
	 * @param string $id     The object's "number generation".
	 * @param int    $start  Offset of the first byte of stream data.
	 * @param mixed  $length The value of /Length.
	 * @throws \RuntimeException When neither gives the stream's end.
	 */
	private function stream_length( string $id, int $start, mixed $length ) : int {
		if ( is_int( $length ) && $length >= 0 && $start + $length <= $this->length ) {
			$end = $start + $length + strspn( $this->data, self::WHITESPACE, $start + $length );
			if ( $this->keyword( 'endstream', $end ) ) {
				return $length;
			}
		}

		$result = Tools::run( [ 'qpdf', '--show-object=' . str_replace( ' ', ',', $id ), '--raw-stream-data', $this->file ] );
		$raw    = $result['stdout'];

		if ( ! in_array( $result['exit'], [ 0, 3 ], true ) || substr( $this->data, $start, strlen( $raw ) ) !== $raw ) {
			throw new \RuntimeException( "The stream of object $id does not end where its /Length says, or where qpdf says." );
		}

		return strlen( $raw );
	}

	/**
	 * Read `N G obj` at a position and move past it.
	 *
	 * @return string "number generation".
	 * @throws \RuntimeException When no object starts there.
	 */
	private function object_start( int &$pos ) : string {
		if ( 1 !== preg_match( '/\G(\d+)' . self::SPACE . '+(\d+)' . self::SPACE . '+obj' . self::BOUNDARY . '/', $this->data, $match, 0, $pos ) ) {
			throw new \RuntimeException( "No object starts at byte $pos." );
		}

		$pos += strlen( $match[0] );

		return (int) $match[1] . ' ' . (int) $match[2];
	}

	/**
	 * Read one PDF value at a position and move past it.
	 *
	 * @return mixed An int, float, bool or null as itself, a name as a string starting with "/", and
	 *               `[ 'dict' => [ name => value ] ]`, `[ 'array' => [ values ] ]`,
	 *               `[ 'ref' => 'number generation' ]` or `[ 'string' => true ]`.
	 * @throws \RuntimeException When the bytes are not a value.
	 */
	private function value( int &$pos, int $depth = 0 ) : mixed {
		$this->skip( $pos );

		$char = $this->data[ $pos ] ?? '';
		$pair = substr( $this->data, $pos, 2 );

		if ( $depth > 200 ) {
			throw new \RuntimeException( "The value at byte $pos is nested too deeply." );
		}

		if ( '<<' === $pair ) {
			$pos  += 2;
			$items = [];

			while ( true ) {
				$this->skip( $pos );
				if ( '>>' === substr( $this->data, $pos, 2 ) ) {
					$pos += 2;

					return [ 'dict' => $items ];
				}

				$key = $this->value( $pos, $depth + 1 );
				if ( ! is_string( $key ) || isset( $items[ $key ] ) ) {
					throw new \RuntimeException( "A dictionary has a key that is not a name, or has one twice, before byte $pos." );
				}

				$items[ $key ] = $this->value( $pos, $depth + 1 );
			}
		}

		if ( '[' === $char ) {
			++$pos;
			$items = [];

			while ( true ) {
				$this->skip( $pos );
				if ( ']' === ( $this->data[ $pos ] ?? '' ) ) {
					++$pos;

					return [ 'array' => $items ];
				}

				$items[] = $this->value( $pos, $depth + 1 );
			}
		}

		if ( '(' === $char ) {
			$open = 0;

			do {
				$pos  += strcspn( $this->data, '()\\', $pos );
				$found = $this->data[ $pos ] ?? '';

				if ( '' === $found || ( '\\' === $found && $pos + 2 > $this->length ) ) {
					throw new \RuntimeException( 'A string is not closed before the end of the data.' );
				}

				$open += [ '(' => 1, ')' => -1, '\\' => 0 ][ $found ];
				$pos  += '\\' === $found ? 2 : 1;
			} while ( $open > 0 );

			return [ 'string' => true ];
		}

		if ( '<' === $char ) {
			$pos += 1 + strspn( $this->data, "0123456789abcdefABCDEF\0\t\n\f\r ", $pos + 1 );
			if ( '>' !== ( $this->data[ $pos ] ?? '' ) ) {
				throw new \RuntimeException( "A hex string is not closed at byte $pos." );
			}
			++$pos;

			return [ 'string' => true ];
		}

		if ( '/' === $char ) {
			$size = strcspn( $this->data, "\0\t\n\f\r ()<>[]{}/%", $pos + 1 );
			$name = substr( $this->data, $pos + 1, $size );
			$pos += 1 + $size;

			return '/' . preg_replace_callback( '/#([0-9A-Fa-f]{2})/', static fn( array $hex ) : string => chr( (int) hexdec( $hex[1] ) ), $name );
		}

		if ( 1 === preg_match( '/\G(\d+)' . self::SPACE . '+(\d+)' . self::SPACE . '+R' . self::BOUNDARY . '/', $this->data, $match, 0, $pos ) ) {
			$pos += strlen( $match[0] );

			return [ 'ref' => (int) $match[1] . ' ' . (int) $match[2] ];
		}

		if ( 1 === preg_match( '/\G[+-]?(?:\d+\.?\d*|\.\d+)' . self::BOUNDARY . '/', $this->data, $match, 0, $pos ) ) {
			$pos += strlen( $match[0] );

			return ctype_digit( ltrim( $match[0], '+-' ) ) ? (int) $match[0] : (float) $match[0];
		}

		if ( 1 === preg_match( '/\G(?:true|false|null)' . self::BOUNDARY . '/', $this->data, $match, 0, $pos ) ) {
			$pos += strlen( $match[0] );

			return [ 'true' => true, 'false' => false, 'null' => null ][ $match[0] ];
		}

		throw new \RuntimeException( "The bytes at $pos are not a PDF value." );
	}

	/**
	 * Move past a keyword if it is at a position.
	 */
	private function keyword( string $word, int &$pos ) : bool {
		if ( 1 !== preg_match( '/\G' . $word . self::BOUNDARY . '/', $this->data, $match, 0, $pos ) ) {
			return false;
		}

		$pos += strlen( $word );

		return true;
	}

	/**
	 * Move past whitespace and comments, recording each comment.
	 */
	private function skip( int &$pos ) : void {
		while ( true ) {
			$pos += strspn( $this->data, self::WHITESPACE, $pos );
			if ( '%' !== ( $this->data[ $pos ] ?? '' ) ) {
				return;
			}

			$this->comments[] = $pos;
			$pos             += strcspn( $this->data, "\r\n", $pos );
		}
	}
}
