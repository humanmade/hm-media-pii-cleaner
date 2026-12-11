<?php
/**
 * Sanitize-status bookkeeping for attachments: post-meta read/write, a Media
 * Library list-table column, and admin notices for flagged/failed files.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Status;

use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Limits;

/**
 * Bootstrap status-related hooks.
 */
function bootstrap() {
	add_filter( 'manage_upload_columns', __NAMESPACE__ . '\\add_media_column' );
	add_action( 'manage_media_custom_column', __NAMESPACE__ . '\\render_media_column', 10, 2 );
	add_action( 'admin_notices', __NAMESPACE__ . '\\render_admin_notice' );
}

/**
 * Should a flagged or failed attachment have its files moved out of the document root?
 *
 * @param int    $attachment_id Attachment post ID.
 * @param string $status        The flagged or failed status being recorded.
 * @return bool
 */
function should_quarantine( int $attachment_id, string $status ) : bool {
	/**
	 * Filter whether a flagged or failed attachment is quarantined.
	 *
	 * The default is the HM_MEDIA_PII_CLEANER_QUARANTINE constant, false when it
	 * is not defined. When false, the status is recorded and the files stay where
	 * they are, so the attachment keeps its URL and still shows up for review.
	 *
	 * @param bool   $quarantine    Whether to quarantine the attachment's files.
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $status        The flagged or failed status being recorded.
	 */
	return (bool) apply_filters( 'hm_media_pii_cleaner_quarantine', (bool) HM_MEDIA_PII_CLEANER_QUARANTINE, $attachment_id, $status );
}

/**
 * Set the sanitize status (and optional detail) for an attachment.
 *
 * @param int    $attachment_id Attachment post ID.
 * @param string $status        One of the HM_MEDIA_PII_CLEANER_STATUS_* constants.
 * @param string $detail        Free-text explanation, e.g. the reason a file was flagged.
 * @param bool   $quarantine    Whether a flagged/failed status should also move the
 *                              attachment's files out of the document root, when
 *                              should_quarantine() agrees. Video is the
 *                              one exception (see Video\sanitize_video_attachment()): video is
 *                              commonly used as a hardcoded <video src> literal baked directly
 *                              into saved page content (e.g. a Cover block background), not
 *                              resolved dynamically — quarantining a file still referenced that way
 *                              would 404 a live page with no graceful fallback. Video status
 *                              is recorded for admin visibility only; it never gates access.
 */
function set_status( int $attachment_id, string $status, string $detail = '', bool $quarantine = true ) : void {
	$flagged = $quarantine && in_array( $status, [ HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, HM_MEDIA_PII_CLEANER_STATUS_FAILED ], true );

	update_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_STATUS_META, $status );
	store_detail( $attachment_id, $detail );

	if ( $flagged ) {
		if ( should_quarantine( $attachment_id, $status ) ) {
			$quarantine_result = Files\quarantine_attachment( $attachment_id );
			$detail           .= ( '' === $detail ? '' : ' ' ) . $quarantine_result['detail'];
		} else {
			$detail .= ( '' === $detail ? '' : ' ' ) . ( Files\is_quarantined( $attachment_id ) ? 'Attachment files are already quarantined.' : 'Not quarantined (quarantine disabled).' );
		}

		store_detail( $attachment_id, $detail );
	}

	$replaced_paths = Files\take_replaced_paths();

	if ( [] !== $replaced_paths ) {
		/**
		 * Fires after a run has rewritten attachment files in place.
		 *
		 * A site can use this to purge a CDN cache for the rewritten URLs. Dry runs write
		 * nothing, so they never fire it.
		 *
		 * @param int      $attachment_id  Attachment post ID.
		 * @param string[] $replaced_paths Paths of the files that were rewritten.
		 * @param string   $status         The status recorded for the attachment.
		 */
		do_action( 'hm_media_pii_cleaner_files_replaced', $attachment_id, $replaced_paths, $status );
	}
}

/**
 * Save the detail for an attachment's sanitize status, or remove it when empty.
 *
 * @param int    $attachment_id Attachment post ID.
 * @param string $detail        Free-text explanation.
 */
function store_detail( int $attachment_id, string $detail ) : void {
	if ( '' !== $detail ) {
		update_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_DETAIL_META, $detail );
	} else {
		delete_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_DETAIL_META );
	}
}

/**
 * Finish a quarantine that an earlier run left part-way.
 *
 * Quarantine moves the main file first, so when a later file can't be moved the
 * main file is already gone and the sanitizers stop at "file not found" without
 * reaching `set_status()`. This runs the quarantine again for a flagged or
 * failed attachment with no quarantine record, and adds the outcome to its
 * detail. Video is never quarantined.
 *
 * @param int    $attachment_id Attachment post ID.
 * @param string $status        The attachment's flagged or failed status.
 */
function resume_quarantine( int $attachment_id, string $status ) : void {
	if (
		Files\is_quarantined( $attachment_id )
		|| in_array( get_post_mime_type( $attachment_id ), HM_MEDIA_PII_CLEANER_VIDEO_MIMES, true )
		|| ! should_quarantine( $attachment_id, $status )
	) {
		return;
	}

	$result = Files\quarantine_attachment( $attachment_id );
	$detail = get_detail( $attachment_id );

	if ( ! str_ends_with( $detail, $result['detail'] ) ) {
		store_detail( $attachment_id, $detail . ( '' === $detail ? '' : ' ' ) . $result['detail'] );
	}
}

/**
 * Record that an attachment's main file wasn't there to process.
 *
 * A flagged or failed attachment, and one with a quarantine record, keeps its
 * status and detail. A flagged or failed attachment whose quarantine didn't
 * finish has the quarantine run again, unless this is a dry run.
 *
 * @param int    $attachment_id Attachment post ID.
 * @param string $detail        Free-text explanation.
 * @param bool   $dry_run       Whether to report the outcome without writing it.
 * @return bool Whether the unavailable status is recorded.
 */
function record_unavailable( int $attachment_id, string $detail, bool $dry_run = false ) : bool {
	$status  = get_status( $attachment_id );
	$flagged = in_array( $status, [ HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, HM_MEDIA_PII_CLEANER_STATUS_FAILED ], true );

	if ( $flagged || Files\is_quarantined( $attachment_id ) ) {
		if ( $flagged && ! $dry_run ) {
			resume_quarantine( $attachment_id, $status );
		}

		return false;
	}

	if ( ! $dry_run ) {
		set_status( $attachment_id, HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE, $detail );
	}

	return true;
}

/**
 * Name the WP-CLI command that processes one attachment.
 *
 * @param int $attachment_id Attachment post ID.
 * @return string For example `wp hm-media-pii-cleaner sanitize-pdfs 12`.
 */
function cli_command( int $attachment_id ) : string {
	$mime    = (string) get_post_mime_type( $attachment_id );
	$command = match ( true ) {
		HM_MEDIA_PII_CLEANER_PDF_MIME === $mime                              => 'sanitize-pdfs',
		in_array( $mime, [ 'image/jpeg', 'image/png', 'image/webp' ], true ) => 'verify-images',
		'image/gif' === $mime                                                => 'sanitize-gifs',
		'image/svg+xml' === $mime                                            => 'sanitize-svgs',
		in_array( $mime, HM_MEDIA_PII_CLEANER_VIDEO_MIMES, true )            => 'sanitize-videos',
		in_array( $mime, HM_MEDIA_PII_CLEANER_OOXML_MIMES, true )            => 'sanitize-ooxml',
		default                                                              => 'sanitize-all',
	};

	return sprintf( 'wp hm-media-pii-cleaner %s %d', $command, $attachment_id );
}

/**
 * Record that processing of an attachment has begun.
 *
 * If the request dies part-way (out of memory, time limit), the status stays
 * `in_progress` and the attachment can be found afterwards. A flagged or failed
 * attachment, and one with a quarantine record, keeps its status.
 *
 * @param int $attachment_id Attachment post ID.
 */
function mark_in_progress( int $attachment_id ) : void {
	$status = get_status( $attachment_id );

	if ( in_array( $status, [ HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, HM_MEDIA_PII_CLEANER_STATUS_FAILED ], true ) || Files\is_quarantined( $attachment_id ) ) {
		return;
	}

	update_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_STATUS_META, HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS );
	store_detail( $attachment_id, 'Processing started at ' . gmdate( 'Y-m-d\TH:i:s\Z' ) . '.' );
}

/**
 * Has an attachment been in progress for so long that its run must have stopped?
 *
 * @param int $attachment_id Attachment post ID.
 * @return bool
 */
function is_interrupted( int $attachment_id ) : bool {
	if ( HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS !== get_status( $attachment_id ) ) {
		return false;
	}

	// The detail holds the start time, as `Processing started at 2026-11-30T16:40:00Z.`
	$started = 1 === preg_match( '/\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ/', get_detail( $attachment_id ), $match ) ? strtotime( $match[0] ) : false;

	return false === $started || $started < time() - HM_MEDIA_PII_CLEANER_INTERRUPTED_AFTER;
}

/**
 * Describe an attachment whose processing stopped part-way.
 *
 * @param int $attachment_id Attachment post ID.
 * @return string
 */
function interrupted_detail( int $attachment_id ) : string {
	return sprintf(
		'Interrupted (out of memory or time limit?). Run `%s` with a higher memory_limit.',
		cli_command( $attachment_id )
	);
}

/**
 * Explain what an administrator can do about a file that is too large to check.
 *
 * @param int                        $attachment_id Attachment post ID.
 * @param Limits\Too_Large_Exception $error         The refusal.
 * @return string
 */
function too_large_detail( int $attachment_id, Limits\Too_Large_Exception $error ) : string {
	$run = sprintf( '`wp hm-media-pii-cleaner sanitize-all` (or, for this file only, `%s`)', cli_command( $attachment_id ) );

	if ( Limits\Too_Large_Exception::CAUSE_MAXIMUM === $error->get_cause() ) {
		return sprintf(
			'Too large to check: the file is over the configured maximum size for its type (the HM_MEDIA_PII_CLEANER_MAX_*_BYTES constants). Raise the maximum, then run %s. %s',
			$run,
			$error->getMessage()
		);
	}

	return sprintf(
		'Too large to check with the current memory limit (%s). Run %s with a higher PHP memory_limit. %s',
		(string) ini_get( 'memory_limit' ),
		$run,
		$error->getMessage()
	);
}

/**
 * Record that a file was too large to check with the current limits.
 *
 * The file isn't known to be unsafe, so it is neither flagged nor quarantined,
 * and it stays unsanitized so a bulk run processes it again. A flagged or failed
 * attachment, and one with a quarantine record, keeps its status and detail. A
 * failed attachment with no quarantine record keeps its status and gets the new detail.
 *
 * @param int    $attachment_id Attachment post ID.
 * @param string $detail        Free-text explanation, from too_large_detail().
 * @param bool   $dry_run       Whether to report the outcome without writing it.
 * @return bool Whether the too-large status is recorded.
 */
function record_too_large( int $attachment_id, string $detail, bool $dry_run = false ) : bool {
	$status = get_status( $attachment_id );

	if ( HM_MEDIA_PII_CLEANER_STATUS_FAILED === $status && ! Files\is_quarantined( $attachment_id ) ) {
		if ( ! $dry_run ) {
			store_detail( $attachment_id, $detail );
		}

		return false;
	}

	if ( in_array( $status, [ HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, HM_MEDIA_PII_CLEANER_STATUS_FAILED ], true ) || Files\is_quarantined( $attachment_id ) ) {
		return false;
	}

	if ( ! $dry_run ) {
		set_status( $attachment_id, HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE, $detail );
	}

	return true;
}

/**
 * Describe why a missing file left an attachment's status unchanged.
 *
 * @param int $attachment_id Attachment post ID.
 * @return string
 */
function unchanged_unavailable_detail( int $attachment_id ) : string {
	$status = get_status( $attachment_id );

	return sprintf(
		'Attachment file not found; the attachment is already %s, so its status is left unchanged.',
		in_array( $status, [ HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, HM_MEDIA_PII_CLEANER_STATUS_FAILED ], true ) ? $status : 'quarantined'
	);
}

/**
 * Get the sanitize status for an attachment, or '' if never processed.
 *
 * @param int $attachment_id Attachment post ID.
 * @return string
 */
function get_status( int $attachment_id ) : string {
	return (string) get_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_STATUS_META, true );
}

/**
 * Get the stored detail/reason for an attachment's sanitize status.
 *
 * @param int $attachment_id Attachment post ID.
 * @return string
 */
function get_detail( int $attachment_id ) : string {
	return (string) get_post_meta( $attachment_id, HM_MEDIA_PII_CLEANER_DETAIL_META, true );
}

/**
 * Is this attachment's current status one that means it's safe to expose publicly?
 *
 * @param int $attachment_id Attachment post ID.
 * @return bool
 */
function is_sanitized( int $attachment_id ) : bool {
	return HM_MEDIA_PII_CLEANER_STATUS_SANITIZED === get_status( $attachment_id );
}

/**
 * Add a "Metadata" column to the Media Library list table.
 *
 * @param array $columns Existing columns.
 * @return array
 */
function add_media_column( array $columns ) : array {
	$columns['hm_media_pii_cleaner_status'] = __( 'Metadata', 'hm-media-pii-cleaner' );
	return $columns;
}

/**
 * Render the "Metadata" column for a given attachment.
 *
 * @param string $column_name Column being rendered.
 * @param int    $attachment_id Attachment post ID.
 */
function render_media_column( string $column_name, int $attachment_id ) : void {
	if ( 'hm_media_pii_cleaner_status' !== $column_name ) {
		return;
	}

	$status = get_status( $attachment_id );

	if ( '' === $status ) {
		echo '<span style="color:#999;">' . esc_html__( 'Not processed', 'hm-media-pii-cleaner' ) . '</span>';
		return;
	}

	$labels = [
		HM_MEDIA_PII_CLEANER_STATUS_SANITIZED   => [ '#046B2B', __( 'Sanitized', 'hm-media-pii-cleaner' ) ],
		HM_MEDIA_PII_CLEANER_STATUS_FLAGGED     => [ '#B32D2E', __( 'Flagged for review', 'hm-media-pii-cleaner' ) ],
		HM_MEDIA_PII_CLEANER_STATUS_FAILED      => [ '#B32D2E', __( 'Failed', 'hm-media-pii-cleaner' ) ],
		HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE => [ '#646970', __( 'File not available', 'hm-media-pii-cleaner' ) ],
		HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE   => [ '#646970', __( 'Too large to check', 'hm-media-pii-cleaner' ) ],
		HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS => [ '#646970', __( 'Processing', 'hm-media-pii-cleaner' ) ],
	];

	[ $color, $label ] = $labels[ $status ] ?? [ '#999', $status ];
	$detail            = get_detail( $attachment_id );

	if ( is_interrupted( $attachment_id ) ) {
		$label  = __( 'Interrupted', 'hm-media-pii-cleaner' );
		$detail = interrupted_detail( $attachment_id );
	}

	printf(
		'<span style="color:%1$s;font-weight:600;" title="%2$s">%3$s</span>',
		esc_attr( $color ),
		esc_attr( $detail ),
		esc_html( $label )
	);
}

/**
 * Find a capped list of attachment IDs recorded with any of the given statuses.
 *
 * @param string[] $statuses Status values to match.
 * @return int[]
 */
function find_attachments_with_status( array $statuses ) : array {
	return get_posts(
		[
			'post_type'      => 'attachment',
			'post_status'    => get_post_stati(),
			'posts_per_page' => 20,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small, capped (posts_per_page: 20) admin-notice query, not a hot path.
			'meta_query'     => [
				[
					'key'     => HM_MEDIA_PII_CLEANER_STATUS_META,
					'value'   => $statuses,
					'compare' => 'IN', // phpcs:ignore HM.Performance.SlowMetaQuery.nonperformant_comparison -- small, capped (posts_per_page: 20) admin-notice query, not a hot path.
				],
			],
			'fields'         => 'ids',
		]
	);
}

/**
 * Show persistent admin notices enumerating flagged/failed attachments,
 * attachments whose files weren't available to process, and attachments that
 * were too large to check, and attachments whose processing stopped part-way.
 */
function render_admin_notice() : void {
	if ( ! current_user_can( 'upload_files' ) ) {
		return;
	}

	$flagged     = find_attachments_with_status( [ HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, HM_MEDIA_PII_CLEANER_STATUS_FAILED ] );
	$unavailable = find_attachments_with_status( [ HM_MEDIA_PII_CLEANER_STATUS_UNAVAILABLE ] );
	$too_large   = find_attachments_with_status( [ HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE ] );
	$interrupted = array_values( array_filter( find_attachments_with_status( [ HM_MEDIA_PII_CLEANER_STATUS_IN_PROGRESS ] ), __NAMESPACE__ . '\\is_interrupted' ) );

	if ( ! empty( $flagged ) ) {
		echo '<div class="notice notice-warning"><p>';
		printf(
			/* translators: %d: number of flagged attachments. */
			esc_html( _n(
				'%d file could not be automatically sanitized of hidden metadata and needs manual review.',
				'%d files could not be automatically sanitized of hidden metadata and need manual review.',
				count( $flagged ),
				'hm-media-pii-cleaner'
			) ),
			count( $flagged )
		);
		echo ' <a href="' . esc_url( admin_url( 'upload.php' ) ) . '">' . esc_html__( 'Review in Media Library', 'hm-media-pii-cleaner' ) . '</a>';

		if ( current_user_can( 'manage_options' ) && should_quarantine( 0, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED ) ) {
			if ( '' === Files\quarantine_base_dir() ) {
				echo ' ' . esc_html( Files\no_quarantine_location_message() );
			} elseif ( Files\quarantine_dir_is_default_temp() ) {
				echo ' ' . esc_html__( 'Quarantined copies are in a temporary directory that may not persist; set a private, persistent location (see https://github.com/humanmade/hm-media-pii-cleaner#quarantine-location).', 'hm-media-pii-cleaner' );
			}
		}

		echo '</p></div>';
	}

	if ( ! empty( $unavailable ) ) {
		echo '<div class="notice notice-info"><p>';
		printf(
			/* translators: %d: number of attachments whose file was not available. */
			esc_html( _n(
				'%d file was not available to sanitize, so it was not processed.',
				'%d files were not available to sanitize, so they were not processed.',
				count( $unavailable ),
				'hm-media-pii-cleaner'
			) ),
			count( $unavailable )
		);
		echo ' <a href="' . esc_url( admin_url( 'upload.php' ) ) . '">' . esc_html__( 'View in Media Library', 'hm-media-pii-cleaner' ) . '</a>';
		echo '</p></div>';
	}

	if ( ! empty( $too_large ) ) {
		echo '<div class="notice notice-info"><p>';
		printf(
			/* translators: %d: number of attachments that were too large to check. */
			esc_html( _n(
				'%d file was too large to check with the current memory limit, so it was not processed. Run the WP-CLI commands with a higher PHP memory_limit to process it.',
				'%d files were too large to check with the current memory limit, so they were not processed. Run the WP-CLI commands with a higher PHP memory_limit to process them.',
				count( $too_large ),
				'hm-media-pii-cleaner'
			) ),
			count( $too_large )
		);
		echo ' <a href="' . esc_url( admin_url( 'upload.php' ) ) . '">' . esc_html__( 'View in Media Library', 'hm-media-pii-cleaner' ) . '</a>';
		echo '</p></div>';
	}

	if ( ! empty( $interrupted ) ) {
		echo '<div class="notice notice-info"><p>';
		printf(
			/* translators: %d: number of attachments whose processing stopped part-way. */
			esc_html( _n(
				'Processing %d file stopped part-way, so it was not checked (out of memory or time limit?). Run the WP-CLI command for it with a higher PHP memory_limit.',
				'Processing %d files stopped part-way, so they were not checked (out of memory or time limit?). Run the WP-CLI commands for them with a higher PHP memory_limit.',
				count( $interrupted ),
				'hm-media-pii-cleaner'
			) ),
			count( $interrupted )
		);
		echo ' ' . esc_html( implode( '; ', array_map( static fn( int $id ) : string => cli_command( $id ), array_slice( $interrupted, 0, 5 ) ) ) );
		echo ' <a href="' . esc_url( admin_url( 'upload.php' ) ) . '">' . esc_html__( 'View in Media Library', 'hm-media-pii-cleaner' ) . '</a>';
		echo '</p></div>';
	}
}
