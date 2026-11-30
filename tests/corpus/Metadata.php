<?php
/**
 * Checks the metadata of a PDF without exiftool: the /Info dictionary and every XMP packet, as
 * qpdf decodes them, against what the plugin keeps. See tests/corpus/README.md.
 */

namespace HM\MediaPiiCleaner\Tests\Corpus;

use HM\MediaPiiCleaner\Fields;

class Metadata {

	private const RDF_NS = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

	private const X_NS = 'adobe:ns:meta/';

	/** A language tag: a language, then optional script, region, variant and extension subtags, or x-default. */
	private const LANGUAGE_TAG = '/^(?:x-default|[a-z]{2,3}(?:-[a-z]{3}){0,3}(?:-[a-z]{4})?(?:-(?:[a-z]{2}|\d{3}))?(?:-(?:[a-z0-9]{5,8}|\d[a-z0-9]{3}))*(?:-[a-wyz0-9](?:-[a-z0-9]{2,8})+)*(?:-x(?:-[a-z0-9]{1,8})+)?)$/i';

	/** Largest decoded stream the check reads into memory, in bytes. */
	private const MAX_PACKET = 67108864;

	/**
	 * XMP properties allowed besides the plugin's kept fields: the PDF/A and PDF/UA identification.
	 * They name a conformance level and no person.
	 */
	public const IDENTIFICATION = [
		[ 'http://www.aiim.org/pdfa/ns/id/', 'part' ],
		[ 'http://www.aiim.org/pdfa/ns/id/', 'conformance' ],
		[ 'http://www.aiim.org/pdfa/ns/id/', 'amd' ],
		[ 'http://www.aiim.org/pdfa/ns/id/', 'rev' ],
		[ 'http://www.aiim.org/pdfua/ns/id/', 'part' ],
	];

	/**
	 * Problems with the metadata of a PDF. Empty when /Info holds only allowed keys, every XMP packet
	 * is well-formed and holds only allowed properties, and the catalog's /Metadata was among them.
	 * The messages name keys and properties, never their values.
	 *
	 * @param string $file    The PDF.
	 * @param string $workdir An empty directory to write decoded streams to; it is emptied afterwards.
	 * @return string[]
	 */
	public static function problems( string $file, string $workdir ) : array {
		$prefix = $workdir . '/stream';
		$result = Tools::run( [ 'qpdf', '--json=2', '--json-key=qpdf', '--json-stream-data=file', '--json-stream-prefix=' . $prefix, $file ] );
		$json   = in_array( $result['exit'], [ 0, 3 ], true ) ? json_decode( $result['stdout'], true ) : null;
		$objects = $json['qpdf'][1] ?? null;

		if ( ! is_array( $objects ) ) {
			return [
				sprintf(
					'qpdf could not read the file, so its metadata could not be checked. (exit %d%s; %d bytes of output, %s; stderr: %s)',
					$result['exit'],
					$result['timed_out'] ? ', timed out' : '',
					strlen( $result['stdout'] ),
					in_array( $result['exit'], [ 0, 3 ], true ) ? ( null === $json ? 'JSON error: ' . json_last_error_msg() : 'no "qpdf" objects in the JSON' ) : 'not parsed',
					'' === trim( $result['stderr'] ) ? 'none' : substr( trim( $result['stderr'] ), 0, 500 )
				),
			];
		}

		unset( $json, $result );

		$linked = [];
		self::metadata_references( $objects, $linked );

		$problems = array_merge( self::info_problems( $objects ), self::xmp_problems( $objects, $linked, $found ) );

		foreach ( array_keys( $linked ) as $reference ) {
			if ( ! in_array( $reference, $found, true ) ) {
				$problems[] = "A /Metadata entry points at $reference, which is not an XMP stream that could be read and checked.";
			}
		}

		foreach ( glob( $prefix . '*' ) ?: [] as $stream ) {
			unlink( $stream );
		}

		return $problems;
	}

	/**
	 * Every object that a /Metadata key points at, in any dictionary.
	 *
	 * @param mixed                $value The qpdf JSON, or part of it.
	 * @param array<string, true>  $refs  "N G R" of each object found.
	 */
	private static function metadata_references( mixed $value, array &$refs ) : void {
		if ( ! is_array( $value ) ) {
			return;
		}

		foreach ( $value as $key => $item ) {
			if ( '/Metadata' === $key && is_string( $item ) && 1 === preg_match( '/^\d+ \d+ R$/', $item ) ) {
				$refs[ $item ] = true;
			} else {
				self::metadata_references( $item, $refs );
			}
		}
	}

	/**
	 * The /Info dictionary: any key the plugin doesn't keep, with a value, is a problem.
	 *
	 * @param array<string, mixed> $objects The "qpdf" objects of qpdf's JSON.
	 * @return string[]
	 */
	private static function info_problems( array $objects ) : array {
		$info = self::resolve( $objects, $objects['trailer']['value']['/Info'] ?? null );
		if ( null === $info ) {
			return [];
		}

		$allowed  = Fields\pdf_info_keys( Fields\default_fields() );
		$problems = [];

		foreach ( $info as $key => $value ) {
			if ( ! in_array( substr( (string) $key, 1 ), $allowed, true ) && ! self::is_empty( $value ) ) {
				$problems[] = "The /Info dictionary has a value for $key.";
			}
		}

		return $problems;
	}

	/**
	 * Every stream that is XMP, by its /Type, by a /Metadata key that points at it or by its decoded
	 * data: parse it and judge its properties.
	 *
	 * @param array<string, mixed> $objects The "qpdf" objects of qpdf's JSON.
	 * @param array<string, true>  $linked  "N G R" of each object a /Metadata key points at.
	 * @param string[]|null        $found   Set to the "N G R" of each stream that was parsed.
	 * @return string[]
	 */
	private static function xmp_problems( array $objects, array $linked, ?array &$found ) : array {
		$found    = [];
		$problems = [];

		foreach ( $objects as $key => $object ) {
			$stream = is_array( $object ) ? ( $object['stream'] ?? null ) : null;
			if ( ! is_array( $stream ) || ! str_starts_with( (string) $key, 'obj:' ) ) {
				continue;
			}

			$reference = substr( (string) $key, 4 );
			$data      = $stream['datafile'] ?? null;
			$typed     = '/Metadata' === ( $stream['dict']['/Type'] ?? null );

			if ( ! is_string( $data ) || ! is_file( $data ) || ( ! $typed && ! isset( $linked[ $reference ] ) && ! self::looks_like_xmp( $data ) ) ) {
				continue;
			}

			if ( filesize( $data ) > self::MAX_PACKET ) {
				$problems[] = "The XMP stream $reference is too large to check.";
				continue;
			}

			$found[] = $reference;
			foreach ( self::packet_problems( (string) file_get_contents( $data ) ) as $problem ) {
				$problems[] = "XMP stream $reference: $problem";
			}
		}

		return $problems;
	}

	/**
	 * Whether a decoded stream looks like an XMP packet: it holds the XMP or RDF namespace URI, an
	 * XMP start tag or a packet instruction, in UTF-8 or UTF-16 with either byte order, with or
	 * without a byte order mark and whatever the prefixes.
	 */
	private static function looks_like_xmp( string $file ) : bool {
		$needles = [];
		foreach ( [ 'adobe:ns:meta/', self::RDF_NS, '<?xpacket', '<x:xmpmeta', '<rdf:RDF' ] as $word ) {
			array_push( $needles, $word, mb_convert_encoding( $word, 'UTF-16LE', 'UTF-8' ), mb_convert_encoding( $word, 'UTF-16BE', 'UTF-8' ) );
		}

		$overlap = max( array_map( 'strlen', $needles ) );
		$handle  = fopen( $file, 'rb' );
		$carry   = '';

		while ( false !== $handle && ! feof( $handle ) ) {
			$text = $carry . (string) fread( $handle, 1048576 );

			foreach ( $needles as $needle ) {
				if ( str_contains( $text, $needle ) ) {
					fclose( $handle );

					return true;
				}
			}

			$carry = substr( $text, -$overlap );
		}

		if ( false !== $handle ) {
			fclose( $handle );
		}

		return false;
	}

	/**
	 * Parse an XMP packet and judge each property under every rdf:Description.
	 *
	 * @return string[]
	 */
	private static function packet_problems( string $xml ) : array {
		$previous = libxml_use_internal_errors( true );
		libxml_clear_errors();

		$dom                     = new \DOMDocument();
		$dom->resolveExternals   = false;
		$dom->substituteEntities = false;
		$loaded                  = '' !== trim( $xml ) && $dom->loadXML( $xml, LIBXML_NONET );
		$errors                  = array_filter( libxml_get_errors(), static fn( \LibXMLError $error ) : bool => $error->level >= LIBXML_ERR_ERROR );

		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded || [] !== $errors || ! $dom->documentElement ) {
			return [ 'The packet is not well-formed XML.' ];
		}

		if ( null !== $dom->doctype ) {
			return [ 'The packet has a DTD.' ];
		}

		$allowed = [];
		foreach ( array_merge( Fields\xmp_properties( Fields\default_fields() ), self::IDENTIFICATION ) as $property ) {
			$allowed[ $property[0] . ' ' . $property[1] ] = true;
		}

		$found = [];
		self::walk( $dom, $found );

		$problems = [];
		foreach ( $found as $property ) {
			if ( ! isset( $allowed[ $property ] ) ) {
				$problems[] = 'The property ' . $property . ' has a value.';
			}
		}

		return $problems;
	}

	/**
	 * Collect, as "namespace local-name", every property with a value under a container (the
	 * document, x:xmpmeta or rdf:RDF), and note anything that is not part of the RDF structure:
	 * a comment, text outside a property, another instruction.
	 *
	 * @param string[] $found Properties found so far.
	 */
	private static function walk( \DOMNode $node, array &$found ) : void {
		foreach ( $node->childNodes as $child ) {
			if ( XML_COMMENT_NODE === $child->nodeType ) {
				$found[] = 'xml comment';
			} elseif ( XML_PI_NODE === $child->nodeType ) {
				if ( 'xpacket' !== $child->nodeName ) {
					$found[] = 'processing instruction ' . $child->nodeName;
				}
			} elseif ( $child instanceof \DOMElement ) {
				self::walk_element( $child, $found );
			} elseif ( '' !== trim( (string) $child->nodeValue ) ) {
				$found[] = 'text outside a property';
			}
		}
	}

	/**
	 * Judge an element: the packet wrappers and descriptions are walked, a property is judged.
	 *
	 * @param string[] $found Properties found so far.
	 */
	private static function walk_element( \DOMElement $element, array &$found ) : void {
		$namespace = (string) $element->namespaceURI;
		$name      = $element->localName;

		if ( self::X_NS === $namespace || ( self::RDF_NS === $namespace && 'RDF' === $name ) ) {
			// x:xmpmeta and rdf:RDF hold descriptions. An attribute such as x:xmptk names a toolkit.
			self::attributes( $element, $found, true );
			self::walk( $element, $found );

			return;
		}

		if ( self::RDF_NS === $namespace && 'Description' === $name ) {
			self::attributes( $element, $found, true );
			foreach ( $element->childNodes as $child ) {
				if ( $child instanceof \DOMElement ) {
					// A container or value written straight under the description is not a property.
					if ( self::property( $child, $found ) && self::RDF_NS === (string) $child->namespaceURI ) {
						$found[] = self::RDF_NS . ' ' . $child->localName;
					}
				} elseif ( XML_COMMENT_NODE === $child->nodeType || '' !== trim( (string) $child->nodeValue ) ) {
					$found[] = XML_COMMENT_NODE === $child->nodeType ? 'xml comment' : 'text outside a property';
				}
			}

			return;
		}

		$found[] = $namespace . ' ' . $name;
	}

	/**
	 * Add the properties written as attributes of an element. An xml:lang value must be a language
	 * tag. On a description or a wrapper, an RDF attribute is a problem too, except an empty
	 * rdf:about and rdf:parseType.
	 *
	 * @param string[] $found       Properties found so far.
	 * @param bool     $description Whether the element is a description or a wrapper.
	 */
	private static function attributes( \DOMElement $element, array &$found, bool $description = false ) : void {
		foreach ( $element->attributes as $attribute ) {
			$namespace = (string) $attribute->namespaceURI;
			$local     = $attribute->localName;

			if ( 'http://www.w3.org/XML/1998/namespace' === $namespace && 'lang' === $local ) {
				if ( '' !== $attribute->value && 1 !== preg_match( self::LANGUAGE_TAG, $attribute->value ) ) {
					$found[] = 'xml:lang that is not a language tag';
				}
				continue;
			}

			if ( '' === trim( $attribute->value ) || str_starts_with( $namespace, 'http://www.w3.org/2000/xmlns' ) ) {
				continue;
			}

			if ( self::RDF_NS === $namespace && ( ! $description || 'parseType' === $local ) ) {
				continue;
			}

			$found[] = $namespace . ' ' . $local;
		}
	}

	/**
	 * Judge a property element: it is recorded when it, or anything inside it, has a value.
	 * Containers (rdf:Alt, rdf:Bag, rdf:Seq), list items and nested descriptions are looked through.
	 *
	 * @param string[] $found Properties found so far.
	 * @return bool Whether the element holds a value.
	 */
	private static function property( \DOMElement $element, array &$found ) : bool {
		$before = count( $found );
		$value  = false;

		self::attributes( $element, $found );
		foreach ( $element->attributes as $attribute ) {
			if ( self::RDF_NS === (string) $attribute->namespaceURI && in_array( $attribute->localName, [ 'resource', 'nodeID' ], true ) && '' !== trim( $attribute->value ) ) {
				$value = true;
			}
		}

		foreach ( $element->childNodes as $child ) {
			if ( $child instanceof \DOMElement ) {
				$namespace = (string) $child->namespaceURI;
				$local     = $child->localName;

				if ( self::RDF_NS === $namespace && 'Description' === $local ) {
					$inner = count( $found );
					self::walk_element( $child, $found );
					$value = $value || count( $found ) > $inner;
				} else {
					// A container (rdf:Alt, rdf:Bag, rdf:Seq), a list item or a field of a structure.
					$value = self::property( $child, $found ) || $value;
				}
			} elseif ( XML_COMMENT_NODE === $child->nodeType ) {
				$found[] = 'xml comment';
			} elseif ( '' !== trim( (string) $child->nodeValue ) ) {
				$value = true;
			}
		}

		$namespace = (string) $element->namespaceURI;
		if ( self::RDF_NS !== $namespace && ( $value || count( $found ) > $before ) ) {
			$found[] = $namespace . ' ' . $element->localName;
		}

		return $value || count( $found ) > $before;
	}

	/**
	 * A value from qpdf's JSON, with an indirect reference followed.
	 *
	 * @param array<string, mixed> $objects The "qpdf" objects of qpdf's JSON.
	 * @param mixed                $value   A dictionary, or an "N G R" reference to one.
	 * @return array<string, mixed>|null
	 */
	private static function resolve( array $objects, mixed $value ) : ?array {
		if ( is_string( $value ) && 1 === preg_match( '/^\d+ \d+ R$/', $value ) ) {
			$value = $objects[ 'obj:' . $value ]['value'] ?? null;
		}

		return is_array( $value ) ? $value : null;
	}

	/**
	 * Whether a value in qpdf's JSON is empty: null, or a string with nothing in it but whitespace.
	 */
	private static function is_empty( mixed $value ) : bool {
		if ( null === $value ) {
			return true;
		}

		if ( is_string( $value ) && 1 === preg_match( '/^[ub]:/', $value ) ) {
			$text = substr( $value, 2 );

			return '' === trim( 'b:' === substr( $value, 0, 2 ) ? (string) hex2bin( $text ) : $text );
		}

		return false;
	}
}
