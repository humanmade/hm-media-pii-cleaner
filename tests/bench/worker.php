<?php
/**
 * Runs the plugin's sanitizers on one file in this PHP process and prints one
 * JSON line with the outcome, the time and the peak memory.
 *
 * Usage: php -d memory_limit=<limit> tests/bench/worker.php <path> <mime> [upload|upload-ewww|cli]
 *
 * Only a trimmed Composer loader (FPDI and FPDF), the WordPress stubs and the
 * plugin's own files are loaded, so the peak is not inflated by PHPUnit or the
 * AWS SDK. The file is rewritten in place, as it is on a site, so the runner
 * gives each run its own copy. A fatal error prints a JSON line from a
 * shutdown function; the runner also reads the exit code and stderr.
 *
 * `upload` runs what the hooks run on a site without EWWW: the upload prefilter,
 * then the priority-20 callback of wp_generate_attachment_metadata. `upload-ewww`
 * adds the priority-7 callback, which is registered only where EWWW is active.
 * `cli` runs what the WP-CLI sanitize commands run for that type.
 *
 * @package HM\MediaPiiCleaner
 */

use HM\MediaPiiCleaner\Dispatcher;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Ooxml;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Video;

$path = $argv[1] ?? '';
$mime = $argv[2] ?? '';
$mode = $argv[3] ?? 'upload';
$root = dirname( __DIR__, 2 );

require $root . '/vendor/composer/ClassLoader.php';
$loader = new Composer\Autoload\ClassLoader();
$loader->addPsr4( 'setasign\\Fpdi\\', $root . '/vendor/setasign/fpdi/src' );
$loader->addClassMap( [ 'FPDF' => $root . '/vendor/setasign/fpdf/fpdf.php' ] );
$loader->register();

require $root . '/tests/phpunit/Stubs/WPStubs.php';
require __DIR__ . '/stubs.php';
require $root . '/inc/constants.php';
require $root . '/inc/fields.php';
require $root . '/inc/class-too-large-exception.php';
require $root . '/inc/limits.php';
require $root . '/inc/storage/class-handler.php';
require $root . '/inc/storage/class-s3-uploads-handler.php';
require $root . '/inc/storage.php';
require $root . '/inc/files.php';
require $root . '/inc/xmp-filter.php';
require $root . '/inc/status.php';
require $root . '/inc/dispatcher.php';
require $root . '/inc/images/bootstrap.php';
require $root . '/inc/images/gif-sanitizer.php';
require $root . '/inc/images/svg-sanitizer.php';
require $root . '/inc/images/png-sanitizer.php';
require $root . '/inc/images/webp-sanitizer.php';
require $root . '/inc/images/jpeg-sanitizer.php';
require $root . '/inc/pdf/verifier.php';
require $root . '/inc/pdf/rewrite/class-exception.php';
require $root . '/inc/pdf/rewrite/class-parser.php';
require $root . '/inc/pdf/rewrite/class-document.php';
require $root . '/inc/pdf/rewrite/class-writer.php';
require $root . '/inc/pdf/rewrite/class-policy.php';
require $root . '/inc/pdf/rewrite/classify.php';
require $root . '/inc/pdf/bootstrap.php';
require $root . '/inc/video/sanitizer.php';
require $root . '/inc/video/bootstrap.php';
require $root . '/inc/ooxml/sanitizer.php';
require $root . '/inc/ooxml/bootstrap.php';

$GLOBALS['hm_bench_attachment']['path'] = $path;
$GLOBALS['hm_bench_attachment']['mime'] = $mime;

$input_size = is_file( $path ) ? filesize( $path ) : -1;
$started    = microtime( true );
$result     = [
	'input_bytes'    => $input_size,
	'baseline_bytes' => memory_get_usage( true ),
	'prefilter'      => 'n/a',
	'fatal'          => null,
	'crash'          => null,
];

/**
 * Print the result line. Also the shutdown handler, so a fatal error leaves a line.
 */
$emit = static function () use ( &$result, $path, $started ) : void {
	static $done = false;

	if ( $done ) {
		return;
	}

	$done  = true;
	$error = error_get_last();

	if ( null !== $error && in_array( $error['type'], [ E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ], true ) ) {
		$result['fatal']         = str_contains( $error['message'], 'Allowed memory size' ) ? 'out-of-memory' : 'fatal';
		$result['fatal_message'] = preg_replace( '/\s+in\s+\S+\s+on line.*$/s', '', substr( $error['message'], 0, 200 ) );
		$result['fatal_at']      = basename( $error['file'] ) . ':' . $error['line'];
	}

	clearstatcache( true, $path );
	$meta = $GLOBALS['hm_bench_meta'];

	$result['seconds']      = round( microtime( true ) - $started, 3 );
	$result['peak_bytes']   = memory_get_peak_usage( true );
	$result['rss_bytes']    = ( getrusage()['ru_maxrss'] ?? 0 ) * ( 'Darwin' === PHP_OS_FAMILY ? 1 : 1024 );
	$result['output_bytes'] = is_file( $path ) ? filesize( $path ) : -1;
	$result['status']       = $meta[ HM_MEDIA_PII_CLEANER_STATUS_META ] ?? '';
	$result['detail']       = $meta[ HM_MEDIA_PII_CLEANER_DETAIL_META ] ?? '';

	echo json_encode( $result, JSON_INVALID_UTF8_SUBSTITUTE ), "\n";
};

register_shutdown_function( $emit );

try {
	$metadata = [];

	if ( 'upload' === $mode || 'upload-ewww' === $mode ) {
		$prefilter = Dispatcher\reject_unsafe_upload(
			[
				'type'     => $mime,
				'tmp_name' => $path,
				'size'     => $input_size,
			]
		);

		$result['prefilter'] = isset( $prefilter['error'] ) ? 'refused' : 'allowed';

		if ( 'upload-ewww' === $mode ) {
			$first_pass                   = microtime( true );
			$metadata                     = Dispatcher\sanitize_images_before_ewww( $metadata, 1 );
			$result['first_pass_seconds'] = round( microtime( true ) - $first_pass, 3 );
		}

		$metadata = Dispatcher\sanitize_and_verify( $metadata, 1 );
	} else {
		switch ( $mime ) {
			case 'image/jpeg':
				Images\sanitize_stored_image_metadata( 1 );
				Images\sanitize_jpeg_attachment( 1, [] );
				break;
			case 'image/png':
				Images\sanitize_stored_image_metadata( 1 );
				Images\sanitize_png_attachment( 1, [] );
				break;
			case 'image/webp':
				Images\sanitize_stored_image_metadata( 1 );
				Images\sanitize_webp_attachment( 1, [] );
				break;
			case 'image/gif':
				Images\sanitize_stored_image_metadata( 1 );
				Images\sanitize_gif_attachment( 1, [] );
				break;
			case 'image/svg+xml':
				Images\sanitize_svg_attachment( 1 );
				break;
			case 'application/pdf':
				Pdf\sanitize_attachment( 1 );
				break;
			case 'video/mp4':
			case 'video/quicktime':
				Video\sanitize_video_attachment( 1, [] );
				break;
			default:
				Ooxml\sanitize_ooxml_attachment( 1, [] );
		}
	}
} catch ( \Throwable $e ) {
	$result['crash'] = get_class( $e ) . ': ' . substr( $e->getMessage(), 0, 200 );
}

$emit();
