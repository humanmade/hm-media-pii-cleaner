<?php
/**
 * Exception for files that are over a resource ceiling.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Limits;

/**
 * Thrown when a file is refused only because its size, or the memory it needs,
 * is over a ceiling in this plugin's limits. The file isn't known to be unsafe.
 *
 * It extends RuntimeException so callers that don't tell it apart treat it as
 * any other failure to process the file.
 */
class Too_Large_Exception extends \RuntimeException {

	public const CAUSE_MEMORY  = 'memory';
	public const CAUSE_MAXIMUM = 'maximum';

	/**
	 * Which ceiling was reached, one of the class constants.
	 *
	 * @var string
	 */
	private string $cause;

	/**
	 * @param string $message Explanation of the ceiling, free of file content.
	 * @param string $cause   CAUSE_MEMORY for the memory-safe size or CAUSE_MAXIMUM for the configured maximum.
	 */
	public function __construct( string $message, string $cause = self::CAUSE_MEMORY ) {
		parent::__construct( $message );
		$this->cause = $cause;
	}

	/**
	 * Which ceiling was reached.
	 *
	 * @return string CAUSE_MEMORY or CAUSE_MAXIMUM.
	 */
	public function get_cause() : string {
		return $this->cause;
	}
}
