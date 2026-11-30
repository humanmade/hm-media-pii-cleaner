<?php
/**
 * Byte-level reader on top of FPDI's tokenizer and value parser.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Pdf\Rewrite;

use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfType;

// phpcs:disable WordPress.NamingConventions.ValidVariableName -- FPDI property and parameter names.
/**
 * Reads values and indirect objects at byte offsets.
 *
 * It never searches for objects and never loads the cross-reference: the
 * document tells it where to look. Every read starts with seek(), because
 * read_bytes() moves the file pointer without telling the stream reader.
 */
final class Parser extends PdfParser {

	/**
	 * Deepest nesting of arrays and dictionaries accepted.
	 */
	private const MAX_DEPTH = 100;

	/**
	 * Current nesting depth of readValue().
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Parser over bytes held in memory.
	 *
	 * @param string $data Bytes to read.
	 * @return self
	 */
	public static function from_string( string $data ) : self {
		return new self( StreamReader::createByString( $data ) );
	}

	/**
	 * Read the next value, refusing deeply nested ones.
	 *
	 * @param null|bool|string $token         Token already read, if any.
	 * @param null|string      $expectedType Expected value class, if any.
	 * @return mixed
	 * @throws Exception When the value nests too deeply.
	 */
	public function readValue( $token = null, $expectedType = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- FPDI method name.
		if ( ++$this->depth > self::MAX_DEPTH ) {
			$this->depth = 0;
			throw new Exception( Exception::LIMIT, 'PDF value nests too deeply.' );
		}

		try {
			return parent::readValue( $token, $expectedType );
		} finally {
			$this->depth = max( 0, $this->depth - 1 );
		}
	}

	/**
	 * Length of the underlying data.
	 *
	 * @return int
	 */
	public function get_length() : int {
		return $this->streamReader->getTotalLength();
	}

	/**
	 * Move to a byte offset and clear any pushed-back tokens.
	 *
	 * @param int $offset Absolute offset.
	 * @throws Exception When the offset is outside the data.
	 */
	public function seek( int $offset ) : void {
		if ( $offset < 0 || $offset >= $this->get_length() ) {
			throw new Exception( Exception::BAD_OFFSET, 'PDF byte offset is outside the file.' );
		}

		$this->streamReader->reset( $offset );
		$this->tokenizer->clearStack();
	}

	/**
	 * Read the next token.
	 *
	 * @return false|string The token, or false at the end of the data.
	 */
	public function token() {
		return $this->tokenizer->getNextToken();
	}

	/**
	 * Read bytes from the data without going through the buffer.
	 *
	 * @param int $offset Absolute offset.
	 * @param int $length Number of bytes.
	 * @return string
	 * @throws Exception When the range is outside the data or can't be read.
	 */
	public function read_bytes( int $offset, int $length ) : string {
		if ( $offset < 0 || $length < 0 || $offset + $length > $this->get_length() ) {
			throw new Exception( Exception::BAD_OFFSET, 'PDF byte range is outside the file.' );
		}
		if ( 0 === $length ) {
			return '';
		}

		$handle = $this->streamReader->getStream();
		fseek( $handle, $offset );

		// A stream may return fewer bytes than asked for.
		$data = '';
		while ( strlen( $data ) < $length ) {
			$chunk = fread( $handle, $length - strlen( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk || '' === $chunk ) {
				throw new Exception( Exception::UNREADABLE, 'PDF data could not be read.' );
			}
			$data .= $chunk;
		}

		return $data;
	}

	/**
	 * Read an indirect object that starts at an offset.
	 *
	 * A stream's body is not read. Its start offset is returned instead.
	 *
	 * @param int $offset Absolute offset of the `N G obj` header.
	 * @return array{0: int, 1: int, 2: PdfType, 3: int|null} Object number, generation,
	 *                                                       value, and the offset of the
	 *                                                       stream body (null if none).
	 * @throws Exception When no well-formed object starts there.
	 */
	public function read_object_at( int $offset ) : array {
		$this->seek( $offset );

		$number     = $this->token();
		$generation = $this->token();
		$keyword    = $this->token();
		if ( ! is_string( $number ) || ! ctype_digit( $number ) || ! is_string( $generation ) || ! ctype_digit( $generation ) || 'obj' !== $keyword ) {
			throw new Exception( Exception::BAD_OFFSET, 'PDF object header is missing at its recorded offset.' );
		}

		$value = $this->readValue();
		if ( ! $value instanceof PdfType ) {
			throw new Exception( Exception::BAD_OBJECT, 'PDF object has no value.' );
		}

		$end = $this->token();
		if ( 'stream' === $end ) {
			if ( ! $value instanceof PdfDictionary ) {
				throw new Exception( Exception::BAD_STREAM, 'PDF stream has no dictionary.' );
			}
			$value = PdfStream::parse( $value, $this->streamReader );

			return [ (int) $number, (int) $generation, $value, $this->streamReader->getPosition() + $this->streamReader->getOffset() ];
		}
		if ( 'endobj' !== $end ) {
			throw new Exception( Exception::BAD_OBJECT, 'PDF object is not closed by endobj.' );
		}

		return [ (int) $number, (int) $generation, $value, null ];
	}
}
// phpcs:enable WordPress.NamingConventions.ValidVariableName
