<?php
/**
 * Benchmark case list: name, MIME type, group and generator arguments.
 *
 * Generated cases are built by generate.php from the name; fixture cases are
 * every file under tests/corpus/fixtures.
 *
 * @package HM\MediaPiiCleaner
 */

const HM_BENCH_PDF  = 'application/pdf';
const HM_BENCH_DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
const HM_BENCH_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
const HM_BENCH_PPTX = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';

/**
 * Cases that need a generated input.
 *
 * @return array<string, array{mime: string, ext: string, group: string}>
 */
function hm_bench_generated_cases() : array {
	return [
		'jpeg-2mp'            => [ 'mime' => 'image/jpeg', 'ext' => 'jpg', 'group' => 'image' ],
		'jpeg-12mp'           => [ 'mime' => 'image/jpeg', 'ext' => 'jpg', 'group' => 'image' ],
		'jpeg-24mp'           => [ 'mime' => 'image/jpeg', 'ext' => 'jpg', 'group' => 'image' ],
		'png-4mp'             => [ 'mime' => 'image/png', 'ext' => 'png', 'group' => 'image' ],
		'png-20mp'            => [ 'mime' => 'image/png', 'ext' => 'png', 'group' => 'image' ],
		'png-12mp-photo'      => [ 'mime' => 'image/png', 'ext' => 'png', 'group' => 'image' ],
		'webp-12mp'           => [ 'mime' => 'image/webp', 'ext' => 'webp', 'group' => 'image' ],
		'gif-animated-50'     => [ 'mime' => 'image/gif', 'ext' => 'gif', 'group' => 'image' ],
		'svg-1mb'             => [ 'mime' => 'image/svg+xml', 'ext' => 'svg', 'group' => 'image' ],
		'docx-1mb'            => [ 'mime' => HM_BENCH_DOCX, 'ext' => 'docx', 'group' => 'ooxml' ],
		'docx-20mb'           => [ 'mime' => HM_BENCH_DOCX, 'ext' => 'docx', 'group' => 'ooxml' ],
		'xlsx-1mb'            => [ 'mime' => HM_BENCH_XLSX, 'ext' => 'xlsx', 'group' => 'ooxml' ],
		'xlsx-20mb'           => [ 'mime' => HM_BENCH_XLSX, 'ext' => 'xlsx', 'group' => 'ooxml' ],
		'pptx-1mb'            => [ 'mime' => HM_BENCH_PPTX, 'ext' => 'pptx', 'group' => 'ooxml' ],
		'pptx-20mb'           => [ 'mime' => HM_BENCH_PPTX, 'ext' => 'pptx', 'group' => 'ooxml' ],
		'mp4-10mb'            => [ 'mime' => 'video/mp4', 'ext' => 'mp4', 'group' => 'video' ],
		'mp4-100mb'           => [ 'mime' => 'video/mp4', 'ext' => 'mp4', 'group' => 'video' ],
		'pdf-text-10p'        => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-text-100p'       => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-text-500p'       => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-images-10mb'     => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-images-20mb'     => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-images-35mb'     => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-images-60mb'     => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-tagged-1000p'    => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-onejpeg-20mb'    => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-onejpeg-34mb'    => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-onejpeg-60mb'    => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-onejpeg-75mb'    => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
		'pdf-300k-objects'    => [ 'mime' => HM_BENCH_PDF, 'ext' => 'pdf', 'group' => 'pdf' ],
	];
}
