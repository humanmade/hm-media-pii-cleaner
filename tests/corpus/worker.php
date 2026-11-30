<?php
/**
 * Runs the real Pdf\sanitize_attachment() on one file in its own PHP process
 * and prints the recorded outcome as JSON. A fatal error, a hang or a memory
 * exhaustion on a malformed file then shows up as a failed row instead of
 * taking the whole test run down.
 *
 * Usage: php tests/corpus/worker.php <path to a PDF the plugin may rewrite>
 */

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Pdf;

require dirname( __DIR__ ) . '/phpunit/bootstrap.php';

$path = $argv[1] ?? '';
$meta = [];

Monkey\setUp();

Functions\when( 'get_attached_file' )->justReturn( $path );
Functions\when( 'wp_get_attachment_metadata' )->justReturn( [] );
Functions\when( 'get_post_mime_type' )->justReturn( 'application/pdf' );
Functions\when( 'get_post_meta' )->alias(
	static function ( int $attachment_id, string $key = '' ) use ( &$meta ) : string {
		return $meta[ $key ] ?? '';
	}
);
Functions\when( 'update_post_meta' )->alias(
	static function ( int $attachment_id, string $key, string $value ) use ( &$meta ) : void {
		$meta[ $key ] = $value;
	}
);
Functions\when( 'delete_post_meta' )->alias(
	static function ( int $attachment_id, string $key ) use ( &$meta ) : bool {
		unset( $meta[ $key ] );

		return true;
	}
);
Functions\when( 'wp_basename' )->alias( 'basename' );

// Quarantine is off, so a flagged file stays where it is and can be compared with the original.
Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( false );

$started = microtime( true );
$result  = [
	'crash' => null,
];

try {
	$outcome          = Pdf\sanitize_attachment( 1 );
	$result['ok']     = $outcome['ok'];
	$result['status'] = $meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] ?? '';
	$result['reason'] = $meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] ?? $outcome['reason'];
	$result['quarantine_recorded'] = isset( $meta[ HM_MEDIA_PII_CLEANER_QUARANTINE_META ] );
} catch ( \Throwable $e ) {
	$result['crash'] = get_class( $e ) . ': ' . $e->getMessage();
}

$result['seconds']        = round( microtime( true ) - $started, 2 );
$result['peak_memory_mb'] = round( memory_get_peak_usage( true ) / 1048576, 1 );

echo json_encode( $result );
