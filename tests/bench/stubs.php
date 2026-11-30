<?php
/**
 * The WordPress functions the sanitizers call, as plain PHP with no mocking
 * library. Post meta lives in $GLOBALS['hm_bench_meta'] and the attachment
 * under test in $GLOBALS['hm_bench_attachment'].
 *
 * @package HM\MediaPiiCleaner
 */

$GLOBALS['hm_bench_meta']       = [];
$GLOBALS['hm_bench_attachment'] = [
	'path'     => '',
	'mime'     => '',
	'metadata' => [],
];

function get_attached_file( $attachment_id ) {
	return $GLOBALS['hm_bench_attachment']['path'];
}

function get_post_mime_type( $attachment_id ) {
	return $GLOBALS['hm_bench_attachment']['mime'];
}

function wp_get_attachment_metadata( $attachment_id ) {
	return $GLOBALS['hm_bench_attachment']['metadata'];
}

function wp_update_attachment_metadata( $attachment_id, $metadata ) {
	$GLOBALS['hm_bench_attachment']['metadata'] = $metadata;

	return true;
}

function get_post_meta( $attachment_id, $key = '', $single = false ) {
	return $GLOBALS['hm_bench_meta'][ $key ] ?? '';
}

function update_post_meta( $attachment_id, $key, $value ) {
	$GLOBALS['hm_bench_meta'][ $key ] = $value;

	return true;
}

function delete_post_meta( $attachment_id, $key ) {
	unset( $GLOBALS['hm_bench_meta'][ $key ] );

	return true;
}

/**
 * Quarantine is off, so a flagged file stays where it is and can be measured.
 */
function apply_filters( $hook, $value, ...$args ) {
	return 'hm_media_pii_cleaner_quarantine' === $hook ? false : $value;
}

function do_action( $hook, ...$args ) {}

function wp_basename( $path, $suffix = '' ) {
	return basename( $path, $suffix );
}

function trailingslashit( $value ) {
	return rtrim( $value, '/' ) . '/';
}

function _doing_it_wrong( $function_name, $message, $version ) {}

function esc_html__( $text, $domain = 'default' ) {
	return $text;
}

function wp_get_attachment_url( $attachment_id ) {
	return 'http://example.test/file';
}
