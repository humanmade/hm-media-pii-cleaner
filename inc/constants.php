<?php
/**
 * Plugin-wide constants.
 *
 * This file only calls define() — no side effects beyond constant registration.
 *
 * @package HM\MediaPiiCleaner
 */

define( 'HM_MEDIA_PII_CLEANER_DIR', __DIR__ );
define( 'HM_MEDIA_PII_CLEANER_URL', plugin_dir_url( dirname( __DIR__ ) . '/hm-media-pii-cleaner.php' ) );

// Post-meta keys used on attachment posts.
define( 'HM_MEDIA_PII_CLEANER_STATUS_META', '_hm_media_pii_cleaner_status' );
define( 'HM_MEDIA_PII_CLEANER_DETAIL_META', '_hm_media_pii_cleaner_detail' );
define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_META', '_hm_media_pii_cleaner_quarantine' );
define( 'HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META', '_hm_media_pii_cleaner_restore_backup' );

// Status values stored in HM_MEDIA_PII_CLEANER_STATUS_META.
define( 'HM_MEDIA_PII_CLEANER_STATUS_SANITIZED', 'sanitized' );
define( 'HM_MEDIA_PII_CLEANER_STATUS_FLAGGED', 'flagged' );
define( 'HM_MEDIA_PII_CLEANER_STATUS_FAILED', 'failed' );
define( 'HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE', 'unavailable' );
define( 'HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE', 'too_large' );
define( 'HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS', 'in_progress' );

// Seconds after which an attachment still in progress is reported as interrupted.
define( 'HM_MEDIA_PII_CLEANER_INTERRUPTED_AFTER', 600 );

// Detail recorded when an attachment's main file can't be found.
define( 'HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL', 'Attachment file not found; not processed.' );

// Detail recorded when an attachment's main file is on an s3:// path that can't be handled safely. S3_Uploads_Handler gives it as its reason.
define( 'HM_MEDIA_PII_CLEANER_UNSUPPORTED_S3_DETAIL', 's3:// storage is not supported without humanmade/s3-uploads 3.0 or later; file not processed.' );

// Name prefix of the default quarantine directory inside the system temporary directory. A random per-install suffix follows it.
define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_DIRNAME', 'hm-media-pii-cleaner-quarantine' );

// Name prefix of every temporary file the plugin makes. They go in get_temp_dir(), or in sys_get_temp_dir() when that is inside a served directory.
define( 'HM_MEDIA_PII_CLEANER_TEMP_PREFIX', 'hm-media-pii-cleaner-tmp-' );

// Seconds after which a temporary file of the plugin that is still there is swept away.
define( 'HM_MEDIA_PII_CLEANER_TEMP_MAX_AGE', 3600 );

// Free bytes a temporary directory needs on top of a remote PDF's size before the PDF is checked.
define( 'HM_MEDIA_PII_CLEANER_TEMP_HEADROOM_BYTES', 16 * 1024 * 1024 );

// Size above which a cleaned PDF that is read back for verification spills from memory to PHP's system temporary directory.
define( 'HM_MEDIA_PII_CLEANER_PDF_MEMORY_COPY_BYTES', 8 * 1024 * 1024 );

// Network option that holds the random suffix of the default quarantine directory's name.
define( 'HM_MEDIA_PII_CLEANER_QUARANTINE_SUFFIX_OPTION', 'hm_media_pii_cleaner_quarantine_suffix' );

// Whether flagged and failed attachments have their files moved out of the document root.
// Hosts may define this as true in wp-config.php before WordPress loads the plugin.
defined( 'HM_MEDIA_PII_CLEANER_QUARANTINE' ) || define( 'HM_MEDIA_PII_CLEANER_QUARANTINE', false );

// Attachments the WP-CLI commands process between object cache cleanups.
define( 'HM_MEDIA_PII_CLEANER_CLI_BATCH_SIZE', 100 );

// MIME types this plugin actively processes.
define(
	'HM_MEDIA_PII_CLEANER_IMAGE_MIMES',
	[ 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/svg+xml' ]
);
define( 'HM_MEDIA_PII_CLEANER_PDF_MIME', 'application/pdf' );

// ISOBMFF containers (MP4 and QuickTime .mov share the same box structure).
// WebM (Matroska/EBML) is a different container format and is not covered —
// see LIMITATIONS.md.
define(
	'HM_MEDIA_PII_CLEANER_VIDEO_MIMES',
	[ 'video/mp4', 'video/quicktime' ]
);

// Modern (ZIP-based) OOXML documents only — legacy binary .doc/.xls/.ppt
// (Compound File Binary Format) are a different container and are not
// covered — see LIMITATIONS.md.
define(
	'HM_MEDIA_PII_CLEANER_OOXML_MIMES',
	[
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation',
	]
);

/*
 * Resource ceilings. Hosts may define any of these in wp-config.php before
 * WordPress loads the plugin. The effective per-file limit is also reduced at
 * runtime when PHP's remaining memory cannot safely hold the parser's working
 * copies of the file.
 */
defined( 'HM_MEDIA_PII_CLEANER_MAX_IMAGE_BYTES' ) || define( 'HM_MEDIA_PII_CLEANER_MAX_IMAGE_BYTES', 50 * 1024 * 1024 );
defined( 'HM_MEDIA_PII_CLEANER_MAX_PDF_BYTES' ) || define( 'HM_MEDIA_PII_CLEANER_MAX_PDF_BYTES', 100 * 1024 * 1024 );
defined( 'HM_MEDIA_PII_CLEANER_MAX_VIDEO_BYTES' ) || define( 'HM_MEDIA_PII_CLEANER_MAX_VIDEO_BYTES', 512 * 1024 * 1024 );
defined( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_BYTES' ) || define( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_BYTES', 50 * 1024 * 1024 );
// Memory a PDF needs for each object in its cross-reference data, over every pass (reading, classifying, rewriting, verifying). Measured peaks are up to about 600 bytes an object.
defined( 'HM_MEDIA_PII_CLEANER_PDF_BYTES_PER_OBJECT' ) || define( 'HM_MEDIA_PII_CLEANER_PDF_BYTES_PER_OBJECT', 700 );
defined( 'HM_MEDIA_PII_CLEANER_MEMORY_RESERVE_BYTES' ) || define( 'HM_MEDIA_PII_CLEANER_MEMORY_RESERVE_BYTES', 16 * 1024 * 1024 );

// Expanded-ZIP budgets for OOXML packages. These are checked before an entry is decompressed.
defined( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_ENTRIES' ) || define( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_ENTRIES', 10000 );
defined( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_ENTRY_BYTES' ) || define( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_ENTRY_BYTES', 64 * 1024 * 1024 );
defined( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_EXPANDED_BYTES' ) || define( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_EXPANDED_BYTES', 256 * 1024 * 1024 );
defined( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_PROPERTY_BYTES' ) || define( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_PROPERTY_BYTES', 1024 * 1024 );
defined( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_COMPRESSION_RATIO' ) || define( 'HM_MEDIA_PII_CLEANER_MAX_OOXML_COMPRESSION_RATIO', 200 );
