<?php
/**
 * Exception for PDFs the rewrite can't read or write.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Pdf\Rewrite;

/**
 * Thrown for any PDF the reader or writer can't handle safely.
 *
 * It extends RuntimeException so existing callers that catch that class see it.
 * Messages are fixed text and never quote the file, so they are safe to store.
 */
class Exception extends \RuntimeException {

	public const UNREADABLE      = 'unreadable';
	public const NOT_PDF         = 'not_pdf';
	public const NO_XREF         = 'no_xref';
	public const BAD_XREF        = 'bad_xref';
	public const BAD_OFFSET      = 'bad_offset';
	public const PREV_CYCLE      = 'prev_cycle';
	public const OBJECT_STREAM   = 'object_stream';
	public const BAD_OBJECT      = 'bad_object';
	public const BAD_STREAM      = 'bad_stream';
	public const UNSUPPORTED     = 'unsupported';
	public const LIMIT           = 'limit';
	public const ENCRYPTED       = 'encrypted';
	public const NO_ROOT         = 'no_root';
	public const STRUCTURAL_LEAK = 'structural_leak';

	/**
	 * Machine-readable cause, one of the class constants.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * @param string          $reason   One of the class constants.
	 * @param string          $message  Fixed description, free of file content.
	 * @param \Throwable|null $previous Underlying error.
	 */
	public function __construct( string $reason, string $message, ?\Throwable $previous = null ) {
		parent::__construct( $message, 0, $previous );
		$this->reason = $reason;
	}

	/**
	 * Machine-readable cause.
	 *
	 * @return string One of the class constants.
	 */
	public function get_reason() : string {
		return $this->reason;
	}

	/**
	 * Turn any error from the PDF parser into this exception.
	 *
	 * An Exception passes through unchanged. Anything else, such as an FPDI
	 * parser error or an out-of-range buffer offset, becomes BAD_OBJECT.
	 *
	 * @param \Throwable $error Error to convert.
	 * @return self
	 */
	public static function wrap( \Throwable $error ) : self {
		if ( $error instanceof self ) {
			return $error;
		}

		return new self( self::BAD_OBJECT, 'PDF data could not be parsed (' . get_class( $error ) . ').', $error );
	}
}
