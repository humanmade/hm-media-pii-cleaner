<?php
/**
 * Prints the byte ceilings the Limits module derives per format, as Markdown.
 *
 * Usage: php -d memory_limit=<limit> tests/bench/ceilings.php
 *
 * The first table is what Limits\processing_limit_for_mime() returns in this
 * process, right after loading the plugin. The second gives it for fixed
 * memory usage, standing in for a WordPress request that has already loaded
 * core, plugins and the upload.
 *
 * @package HM\MediaPiiCleaner
 */

use HM\MediaPiiCleaner\Limits;

$root = dirname( __DIR__, 2 );

require $root . '/tests/phpunit/Stubs/WPStubs.php';
require $root . '/inc/constants.php';
require $root . '/inc/limits.php';

$formats = [
	'image (JPEG, PNG, WebP, GIF, SVG)' => 'image/jpeg',
	'PDF'                               => 'application/pdf',
	'video (MP4, QuickTime)'            => 'video/mp4',
	'OOXML (DOCX, XLSX, PPTX)'          => HM_MEDIA_PII_CLEANER_OOXML_MIMES[0],
];

$mib   = static fn( int $bytes ) : string => number_format( $bytes / 1048576, 1 );
$limit = Limits\parse_ini_bytes( (string) ini_get( 'memory_limit' ) );
$usage = memory_get_usage( true );

echo sprintf( "memory_limit %s, usage at start %s MiB, reserve %s MiB\n\n", ini_get( 'memory_limit' ), $mib( $usage ), $mib( HM_MEDIA_PII_CLEANER_MEMORY_RESERVE_BYTES ) );
echo "| Format | Configured ceiling MiB | Buffer multiplier | Effective ceiling MiB at start |\n|---|---:|---:|---:|\n";

foreach ( $formats as $label => $mime ) {
	echo sprintf( "| %s | %s | %d | %s |\n", $label, $mib( Limits\configured_limit_for_mime( $mime ) ), Limits\memory_multiplier_for_mime( $mime ), $mib( Limits\processing_limit_for_mime( $mime ) ) );
}

echo "\nEffective ceiling in MiB when memory already in use is:\n\n| Format | " . implode( ' | ', array_map( static fn( $m ) => "$m MiB", [ 2, 16, 32, 48, 64 ] ) ) . " |\n|---|---:|---:|---:|---:|---:|\n";

foreach ( $formats as $label => $mime ) {
	$cells = array_map( static fn( $m ) => $mib( Limits\processing_limit_for_mime( $mime, $limit, $m * 1048576 ) ), [ 2, 16, 32, 48, 64 ] );
	echo sprintf( "| %s | %s |\n", $label, implode( ' | ', $cells ) );
}
