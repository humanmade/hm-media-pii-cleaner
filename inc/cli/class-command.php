<?php
/**
 * WP-CLI commands for auditing and remediating existing attachments:
 *
 *   wp hm-media-pii-cleaner sanitize-all   [--include-videos] [--force] [--post_status=<csv>] [--dry-run] [--report=<path>]
 *   wp hm-media-pii-cleaner sanitize-pdfs  [<id>...] [--all] [--force] [--post_status=<csv>] [--dry-run] [--report=<path>]
 *   wp hm-media-pii-cleaner sanitize-gifs  [<id>...] [--all] [--force] [--post_status=<csv>] [--dry-run] [--report=<path>]
 *   wp hm-media-pii-cleaner sanitize-svgs  [<id>...] [--all] [--force] [--post_status=<csv>] [--dry-run] [--report=<path>]
 *   wp hm-media-pii-cleaner sanitize-videos [<id>...] [--all] [--force] [--post_status=<csv>] [--dry-run] [--report=<path>]
 *   wp hm-media-pii-cleaner sanitize-ooxml [<id>...] [--all] [--force] [--post_status=<csv>] [--dry-run] [--report=<path>]
 *   wp hm-media-pii-cleaner verify-images  [<id>...] [--all] [--force] [--post_status=<csv>] [--dry-run] [--report=<path>]
 *   wp hm-media-pii-cleaner set-status <id> <status> [--detail=<text>]
 *   wp hm-media-pii-cleaner status-report [--format=<all|pdf|image|video|ooxml>] [--output=<path>]
 *   wp hm-media-pii-cleaner restore [<id>...] [--all] [--post_status=<csv>] [--apply] [--force] [--acl=<acl>] [--report=<path>]
 *   wp hm-media-pii-cleaner delete-quarantine-copies [<id>...] [--all] [--post_status=<csv>] [--apply] [--report=<path>]
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Cli;

use HM\MediaPiiCleaner\Files;
use HM\MediaPiiCleaner\Status;
use HM\MediaPiiCleaner\Storage;
use HM\MediaPiiCleaner\Images;
use HM\MediaPiiCleaner\Pdf;
use HM\MediaPiiCleaner\Video;
use HM\MediaPiiCleaner\Ooxml;
use HM\MediaPiiCleaner\Limits;

/**
 * `wp hm-media-pii-cleaner ...`
 */
class Command extends \WP_CLI_Command {

	/**
	 * Run every sanitize subcommand over its whole media type in one pass,
	 * with a single summary and report: PDF, GIF, SVG, OOXML, then
	 * JPEG/PNG/WebP last so it verifies what EWWW left behind.
	 *
	 * Video is left out unless asked for: most fast-start videos are flagged
	 * rather than fixed, so a video run is a deliberate call, not part of a
	 * routine backfill. See LIMITATIONS.md.
	 *
	 * ## OPTIONS
	 *
	 * [--include-videos]
	 * : Also process MP4/QuickTime attachments, last.
	 *
	 * [--force]
	 * : Also re-process attachments already marked "sanitized".
	 *
	 * [--post_status=<csv>]
	 * : Only process attachments with these post statuses, for example publish,draft, or any for every status. Default: every status, including trash.
	 *
	 * [--dry-run]
	 * : Report the outcome per file without writing to disk or persisting status.
	 *
	 * [--report=<path>]
	 * : Write one CSV summary covering every media type to this path.
	 *
	 * ## EXAMPLES
	 *
	 *     wp hm-media-pii-cleaner sanitize-all --dry-run --report=/tmp/sanitize-all.csv
	 *
	 * @param array $args       Positional args (unused).
	 * @param array $assoc_args Flags.
	 * @subcommand sanitize-all
	 */
	public function sanitize_all( $args, $assoc_args ) {
		Limits\raise_memory_limit();
		Storage\sweep_temp_files();

		$dry_run    = isset( $assoc_args['dry-run'] );
		$results    = new Results( $assoc_args['report'] ?? '' );
		$assoc_args = [ 'all' => true ] + $assoc_args;

		$types = [
			'PDF'           => [ 'walk_pdfs', 'pdf' ],
			'GIF'           => [ 'walk_gifs', 'gifs' ],
			'SVG'           => [ 'walk_svgs', 'svgs' ],
			'OOXML'         => [ 'walk_ooxml', 'ooxml' ],
			'JPEG/PNG/WebP' => [ 'walk_images', 'images' ],
		];

		if ( isset( $assoc_args['include-videos'] ) ) {
			$types['Video'] = [ 'walk_videos', 'videos' ];
		}

		$enabled = Limits\enabled_mime_types();

		foreach ( $types as $label => [ $method, $type ] ) {
			if ( [] === array_intersect( self::mime_types_for( $type ), $enabled ) ) {
				\WP_CLI::log( sprintf( '== %s (disabled by the hm_media_pii_cleaner_mime_types filter, skipped)', $label ) );
				continue;
			}

			\WP_CLI::log( sprintf( '== %s', $label ) );
			$this->$method( [], $assoc_args, $dry_run, $results );
		}

		summarize( $results, $dry_run, 'No matching attachments found.' );
	}

	/**
	 * Sanitize PDF attachments (Stage 1 + Stage 2 + verification).
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more specific attachment IDs.
	 *
	 * [--all]
	 * : Process every application/pdf attachment currently missing a
	 * "sanitized" status.
	 *
	 * [--force]
	 * : With --all, also re-process attachments already marked "sanitized".
	 *
	 * [--post_status=<csv>]
	 * : With --all, only process attachments with these post statuses, for example publish,draft, or any for every status. Default: every status, including trash.
	 *
	 * [--dry-run]
	 * : Report the outcome per file without writing to disk or persisting status.
	 *
	 * [--report=<path>]
	 * : Write a CSV summary to this path.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @subcommand sanitize-pdfs
	 */
	public function sanitize_pdfs( $args, $assoc_args ) {
		Limits\raise_memory_limit();
		Storage\sweep_temp_files();

		$dry_run = isset( $assoc_args['dry-run'] );
		$results = new Results( $assoc_args['report'] ?? '' );

		$this->walk_pdfs( $args, $assoc_args, $dry_run, $results );

		summarize( $results, $dry_run, 'No matching PDF attachments found.' );
	}

	/**
	 * Re-verify JPEG/PNG/WebP attachments (top up with a GD re-encode where
	 * EWWW's local-binary path can't be confirmed functional).
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more specific attachment IDs.
	 *
	 * [--all]
	 * : Process every JPEG/PNG/WebP attachment currently missing a "sanitized" status.
	 *
	 * [--force]
	 * : With --all, also re-process attachments already marked "sanitized".
	 *
	 * [--post_status=<csv>]
	 * : With --all, only process attachments with these post statuses, for example publish,draft, or any for every status. Default: every status, including trash.
	 *
	 * [--dry-run]
	 * : Report without writing to disk or persisting status.
	 *
	 * [--report=<path>]
	 * : Write a CSV summary to this path.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @subcommand verify-images
	 */
	public function verify_images( $args, $assoc_args ) {
		Limits\raise_memory_limit();
		Storage\sweep_temp_files();

		$dry_run = isset( $assoc_args['dry-run'] );
		$results = new Results( $assoc_args['report'] ?? '' );

		$this->walk_images( $args, $assoc_args, $dry_run, $results );

		summarize( $results, $dry_run, 'No matching image attachments found.' );
	}

	/**
	 * Strip GIF Comment/foreign-Application extensions from GIF attachments.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more specific attachment IDs.
	 *
	 * [--all]
	 * : Process every image/gif attachment currently missing a "sanitized" status.
	 *
	 * [--force]
	 * : With --all, also re-process attachments already marked "sanitized".
	 *
	 * [--post_status=<csv>]
	 * : With --all, only process attachments with these post statuses, for example publish,draft, or any for every status. Default: every status, including trash.
	 *
	 * [--dry-run]
	 * : Report without writing to disk or persisting status.
	 *
	 * [--report=<path>]
	 * : Write a CSV summary to this path.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @subcommand sanitize-gifs
	 */
	public function sanitize_gifs( $args, $assoc_args ) {
		Limits\raise_memory_limit();
		Storage\sweep_temp_files();

		$dry_run = isset( $assoc_args['dry-run'] );
		$results = new Results( $assoc_args['report'] ?? '' );

		$this->walk_gifs( $args, $assoc_args, $dry_run, $results );

		summarize( $results, $dry_run, 'No matching GIF attachments found.' );
	}

	/**
	 * Strip metadata, comments, and editor attributes from SVG attachments while preserving title/desc accessibility content.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more specific attachment IDs.
	 *
	 * [--all]
	 * : Process every image/svg+xml attachment currently missing a "sanitized" status.
	 *
	 * [--force]
	 * : With --all, also re-process attachments already marked "sanitized".
	 *
	 * [--post_status=<csv>]
	 * : With --all, only process attachments with these post statuses, for example publish,draft, or any for every status. Default: every status, including trash.
	 *
	 * [--dry-run]
	 * : Report without writing to disk or persisting status.
	 *
	 * [--report=<path>]
	 * : Write a CSV summary to this path.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @subcommand sanitize-svgs
	 */
	public function sanitize_svgs( $args, $assoc_args ) {
		Limits\raise_memory_limit();
		Storage\sweep_temp_files();

		$dry_run = isset( $assoc_args['dry-run'] );
		$results = new Results( $assoc_args['report'] ?? '' );

		$this->walk_svgs( $args, $assoc_args, $dry_run, $results );

		summarize( $results, $dry_run, 'No matching SVG attachments found.' );
	}

	/**
	 * Strip udta/meta authoring metadata from MP4/QuickTime video attachments.
	 * Fast-start files (moov before mdat) are flagged rather than risked —
	 * see LIMITATIONS.md. Flagged videos are never quarantined or blocked
	 * from resolving their URL — see Video\sanitize_video_attachment().
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more specific attachment IDs.
	 *
	 * [--all]
	 * : Process every video/mp4 or video/quicktime attachment currently missing a "sanitized" status.
	 *
	 * [--force]
	 * : With --all, also re-process attachments already marked "sanitized".
	 *
	 * [--post_status=<csv>]
	 * : With --all, only process attachments with these post statuses, for example publish,draft, or any for every status. Default: every status, including trash.
	 *
	 * [--dry-run]
	 * : Report without writing to disk or persisting status.
	 *
	 * [--report=<path>]
	 * : Write a CSV summary to this path.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @subcommand sanitize-videos
	 */
	public function sanitize_videos( $args, $assoc_args ) {
		Limits\raise_memory_limit();
		Storage\sweep_temp_files();

		$dry_run = isset( $assoc_args['dry-run'] );
		$results = new Results( $assoc_args['report'] ?? '' );

		$this->walk_videos( $args, $assoc_args, $dry_run, $results );

		summarize( $results, $dry_run, 'No matching video attachments found.' );
	}

	/**
	 * Filter docProps/core.xml and docProps/app.xml down to the
	 * allowlist on DOCX/XLSX/PPTX attachments, and empty docProps/custom.xml.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more specific attachment IDs.
	 *
	 * [--all]
	 * : Process every OOXML attachment currently missing a "sanitized" status.
	 *
	 * [--force]
	 * : With --all, also re-process attachments already marked "sanitized".
	 *
	 * [--post_status=<csv>]
	 * : With --all, only process attachments with these post statuses, for example publish,draft, or any for every status. Default: every status, including trash.
	 *
	 * [--dry-run]
	 * : Report without writing to disk or persisting status.
	 *
	 * [--report=<path>]
	 * : Write a CSV summary to this path.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @subcommand sanitize-ooxml
	 */
	public function sanitize_ooxml( $args, $assoc_args ) {
		Limits\raise_memory_limit();
		Storage\sweep_temp_files();

		$dry_run = isset( $assoc_args['dry-run'] );
		$results = new Results( $assoc_args['report'] ?? '' );

		$this->walk_ooxml( $args, $assoc_args, $dry_run, $results );

		summarize( $results, $dry_run, 'No matching OOXML attachments found.' );
	}

	/**
	 * Manually set an attachment's sanitize status (e.g. after an off-host
	 * exiftool remediation).
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID.
	 *
	 * <status>
	 * : One of: sanitized, flagged, failed.
	 *
	 * [--detail=<text>]
	 * : Free-text reason/detail.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @subcommand set-status
	 */
	public function set_status( $args, $assoc_args ) {
		[ $id, $status ] = $args;

		$valid = [ HM_MEDIA_PII_CLEANER_STATUS_SANITIZED, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED, HM_MEDIA_PII_CLEANER_STATUS_FAILED ];
		if ( ! in_array( $status, $valid, true ) ) {
			\WP_CLI::error( 'Status must be one of: ' . implode( ', ', $valid ) );
		}

		Status\set_status( (int) $id, $status, $assoc_args['detail'] ?? '' );
		\WP_CLI::success( "Set attachment #$id status to $status." );
	}

	/**
	 * Read-only report of every covered attachment's sanitize status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<all|pdf|image|video|ooxml>]
	 * : Which MIME group to report on. Default: all.
	 *
	 * [--output=<path>]
	 * : Write a CSV to this path instead of just logging a summary.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @subcommand status-report
	 */
	public function status_report( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'all';
		$mimes  = match ( $format ) {
			'pdf'   => [ HM_MEDIA_PII_CLEANER_PDF_MIME ],
			'image' => HM_MEDIA_PII_CLEANER_IMAGE_MIMES,
			'video' => HM_MEDIA_PII_CLEANER_VIDEO_MIMES,
			'ooxml' => HM_MEDIA_PII_CLEANER_OOXML_MIMES,
			default => [
				...HM_MEDIA_PII_CLEANER_IMAGE_MIMES,
				HM_MEDIA_PII_CLEANER_PDF_MIME,
				...HM_MEDIA_PII_CLEANER_VIDEO_MIMES,
				...HM_MEDIA_PII_CLEANER_OOXML_MIMES,
			],
		};

		$results = new Results( $assoc_args['output'] ?? '' );
		$counts  = [];

		// --force so already-sanitized attachments are reported too.
		walk_attachments(
			[],
			[
				'all'   => true,
				'force' => true,
			],
			$mimes,
			static function ( \WP_Post $attachment ) use ( $results, &$counts ) : void {
				$id     = $attachment->ID;
				$status = Status\get_status( $id ) ?: 'never_processed';
				$detail = Status\get_detail( $id );

				if ( Status\is_interrupted( $id ) ) {
					$status = 'interrupted';
					$detail = Status\interrupted_detail( $id );
				}

				$counts[ $status ] = ( $counts[ $status ] ?? 0 ) + 1;
				$results->add(
					[
						'attachment_id' => $id,
						'mime'          => $attachment->post_mime_type,
						'file'          => get_attached_file( $id ),
						'status'        => $status,
						'detail'        => $detail,
					]
				);
			},
			$results
		);

		$quarantining   = Status\should_quarantine( 0, HM_MEDIA_PII_CLEANER_STATUS_FLAGGED );
		$quarantine_dir = Files\quarantine_base_dir();

		if ( '' === $quarantine_dir ) {
			$quarantine_dir = $quarantining ? 'none. ' . Files\no_quarantine_location_message() : 'none';
		}

		\WP_CLI::log(
			sprintf(
				'Quarantine directory: %s%s',
				$quarantine_dir,
				$quarantining && Files\quarantine_dir_is_default_temp() ? ' (system temporary directory; it may not persist, so set a private, persistent location)' : ''
			)
		);

		foreach ( $counts as $status => $count ) {
			\WP_CLI::log( sprintf( '%-18s %d', $status, $count ) );
		}

		if ( $results->finish() ) {
			\WP_CLI::success( 'Wrote report to ' . $results->path() );
		}
	}

	/**
	 * Put quarantined files back from their quarantine copies and clear the quarantine records.
	 *
	 * Runs as a dry run unless --apply is given. Each copy is checked by SHA-256 hash after it is made. An attachment
	 * with any problem is left as it is. The quarantine copies are kept, and delete-quarantine-copies removes them
	 * later. The status, detail and quarantine records are saved in the _hm_media_pii_cleaner_restore_backup meta
	 * before they are deleted, and the hm_media_pii_cleaner_restored action fires so that a CDN cache can be purged.
	 *
	 * On a multisite network a run covers one site, chosen with the global --url.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more specific attachment IDs.
	 *
	 * [--all]
	 * : Process every attachment with a quarantine record, in every post status.
	 *
	 * [--post_status=<csv>]
	 * : With --all, only process attachments with these post statuses, for example publish,draft, or any for every status. The names need not be registered. Explicit IDs ignore it. Default: every status, including trash.
	 *
	 * [--apply]
	 * : Copy the files and clear the records. Without it, report what would happen.
	 *
	 * [--force]
	 * : Restore even though quarantine is enabled. A later sanitize run could quarantine the attachment again, so set HM_MEDIA_PII_CLEANER_QUARANTINE to false first instead.
	 *
	 * [--acl=<acl>]
	 * : Canned ACL for restored s3:// files, one of private, public-read, authenticated-read, aws-exec-read, bucket-owner-read or bucket-owner-full-control. Default: S3_UPLOADS_OBJECT_ACL, or public-read. A private attachment always gets private.
	 *
	 * [--report=<path>]
	 * : Write a CSV with one row for each attachment to this path.
	 *
	 * ## EXAMPLES
	 *
	 *     wp hm-media-pii-cleaner restore --all --report=/tmp/restore.csv
	 *     wp hm-media-pii-cleaner restore 123 456 --apply
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 */
	public function restore( $args, $assoc_args ) {
		$apply = flag_is_on( $assoc_args, 'apply' );
		$acl   = $assoc_args['acl'] ?? '';

		if ( isset( $assoc_args['acl'] ) && ! in_array( $acl, self::RESTORE_ACLS, true ) ) {
			\WP_CLI::error( '--acl must be one of: ' . implode( ', ', self::RESTORE_ACLS ) );
		}

		$results = new Results( $assoc_args['report'] ?? '' );
		$counts  = [];

		walk_attachments_with_meta(
			$args,
			$assoc_args,
			HM_MEDIA_PII_CLEANER_QUARANTINE_META,
			static function ( \WP_Post $attachment ) use ( $apply, $acl, $assoc_args, $results, &$counts ) : void {
				$id      = $attachment->ID;
				$status  = Status\get_status( $id );
				$outcome = Files\restore_attachment( $id, $apply, $acl, flag_is_on( $assoc_args, 'force' ) );

				self::record_restore_outcome( $results, $counts, $id, $status, $outcome );
			},
			$results
		);

		summarize_counts( $results, $counts, $apply, 'No quarantined attachments found.' );
	}

	/**
	 * Delete the quarantine copies of attachments that restore has put back.
	 *
	 * Runs as a dry run unless --apply is given. Only an attachment with a restore backup and no quarantine record is
	 * handled. A copy is deleted only when the file it came from exists and has the same SHA-256 hash. Any other copy is
	 * kept, and the report says why.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : One or more specific attachment IDs.
	 *
	 * [--all]
	 * : Process every attachment with a restore backup, in every post status.
	 *
	 * [--post_status=<csv>]
	 * : With --all, only process attachments with these post statuses, for example publish,draft, or any for every status. The names need not be registered. Explicit IDs ignore it. Default: every status, including trash.
	 *
	 * [--apply]
	 * : Delete the copies. Without it, report what would happen.
	 *
	 * [--report=<path>]
	 * : Write a CSV with one row for each attachment to this path.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @subcommand delete-quarantine-copies
	 */
	public function delete_quarantine_copies( $args, $assoc_args ) {
		$apply   = flag_is_on( $assoc_args, 'apply' );
		$results = new Results( $assoc_args['report'] ?? '' );
		$counts  = [];

		walk_attachments_with_meta(
			$args,
			$assoc_args,
			HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META,
			static function ( \WP_Post $attachment ) use ( $apply, $results, &$counts ) : void {
				$id      = $attachment->ID;
				$backup  = json_decode( (string) get_post_meta( $id, HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META, true ), true );
				$status  = is_array( $backup ) ? (string) ( $backup['status'] ?? '' ) : '';
				$outcome = Files\delete_quarantine_copies( $id, $apply );

				self::record_restore_outcome( $results, $counts, $id, $status, $outcome );
			},
			$results
		);

		summarize_counts( $results, $counts, $apply, 'No attachments with a restore backup found.' );
	}

	/**
	 * Canned ACLs that `restore --acl` accepts.
	 *
	 * @var string[]
	 */
	private const RESTORE_ACLS = [ 'private', 'public-read', 'authenticated-read', 'aws-exec-read', 'bucket-owner-read', 'bucket-owner-full-control' ];

	/**
	 * Add one attachment's restore or cleanup outcome to the report, the counts and the console.
	 *
	 * @param Results            $results Tally the row is added to.
	 * @param array<string, int> $counts  Attachments for each result code.
	 * @param int                $id      Attachment post ID.
	 * @param string             $status  Sanitize status the attachment had.
	 * @param array              $outcome Result from `Files\restore_attachment()` or `Files\delete_quarantine_copies()`.
	 */
	private static function record_restore_outcome( Results $results, array &$counts, int $id, string $status, array $outcome ) : void {
		$counts[ $outcome['result'] ] = ( $counts[ $outcome['result'] ] ?? 0 ) + 1;
		$results->add(
			[
				'attachment_id' => $id,
				'result'        => $outcome['result'],
				'status'        => $status,
				'detail'        => $outcome['detail'],
				'acl'           => $outcome['acl'],
				'files'         => $outcome['files'],
				'sha256'        => $outcome['sha256'],
				'missing'       => $outcome['missing'],
			],
			true
		);

		$line = sprintf( '#%d: %s — %s%s', $id, $outcome['result'], $outcome['detail'], '' === $outcome['acl'] ? '' : sprintf( ' (ACL %s)', $outcome['acl'] ) );

		if ( in_array( $outcome['result'], [ 'restored', 'would_restore', 'nothing_to_copy', 'deleted', 'would_delete', 'nothing_to_delete' ], true ) ) {
			\WP_CLI::log( $line );
		} else {
			\WP_CLI::warning( $line );
		}
	}

	/**
	 * MIME types handled by one of the per-format commands.
	 *
	 * @param string $type One of pdf, images, gifs, svgs, videos or ooxml.
	 * @return string[]
	 */
	private static function mime_types_for( string $type ) : array {
		return match ( $type ) {
			'pdf'    => [ HM_MEDIA_PII_CLEANER_PDF_MIME ],
			'images' => [ 'image/jpeg', 'image/png', 'image/webp' ],
			'gifs'   => [ 'image/gif' ],
			'svgs'   => [ 'image/svg+xml' ],
			'videos' => HM_MEDIA_PII_CLEANER_VIDEO_MIMES,
			'ooxml'  => HM_MEDIA_PII_CLEANER_OOXML_MIMES,
		};
	}

	/**
	 * Describe a dry run of an attachment whose main file is missing or can't be read.
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $state         `missing` or `unknown`, from Storage\state().
	 * @return string
	 */
	private static function unavailable_dry_run_outcome( int $attachment_id, string $state ) : string {
		if ( 'missing' !== $state ) {
			return 'would flag: Attachment file could not be read.';
		}

		return Status\record_unavailable( $attachment_id, HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL, true )
			? 'would mark unavailable: ' . HM_MEDIA_PII_CLEANER_UNAVAILABLE_DETAIL
			: 'would skip: ' . Status\unchanged_unavailable_detail( $attachment_id );
	}

	/**
	 * Describe a dry run of an attachment whose file is too large to check.
	 *
	 * @param int                        $attachment_id Attachment post ID.
	 * @param Limits\Too_Large_Exception $error         The refusal.
	 * @return string
	 */
	private static function too_large_dry_run_outcome( int $attachment_id, Limits\Too_Large_Exception $error ) : string {
		return Status\record_too_large( $attachment_id, '', true )
			? 'would report as too large: ' . $error->getMessage()
			: 'would skip: ' . $error->getMessage() . ' The attachment is already flagged or quarantined, so its status is left unchanged.';
	}

	/**
	 * Process PDF attachments into a shared tally.
	 *
	 * @param array   $args       Positional args (specific IDs).
	 * @param array   $assoc_args Flags.
	 * @param bool    $dry_run    Whether to leave files and status untouched.
	 * @param Results $results    Tally the rows are added to.
	 */
	private function walk_pdfs( array $args, array $assoc_args, bool $dry_run, Results $results ) : void {
		walk_attachments(
			$args,
			$assoc_args,
			self::mime_types_for( 'pdf' ),
			static function ( \WP_Post $attachment ) use ( $dry_run, $results ) : void {
				$id     = $attachment->ID;
				$result = Pdf\sanitize_attachment( $id, $dry_run );
				$results->add(
					[
						'attachment_id' => $id,
						'file'          => get_attached_file( $id ),
						'ok'            => $result['ok'] ? 'yes' : 'no',
						'reason'        => $result['reason'],
					],
					$result['ok']
				);
				\WP_CLI::log( sprintf( '#%d: %s — %s', $id, $result['ok'] ? 'sanitized' : $result['status'], $result['reason'] ) );
			},
			$results,
			true
		);
	}

	/**
	 * Process JPEG/PNG/WebP attachments into a shared tally.
	 *
	 * @param array   $args       Positional args (specific IDs).
	 * @param array   $assoc_args Flags.
	 * @param bool    $dry_run    Whether to leave files and status untouched.
	 * @param Results $results    Tally the rows are added to.
	 */
	private function walk_images( array $args, array $assoc_args, bool $dry_run, Results $results ) : void {
		walk_attachments(
			$args,
			$assoc_args,
			self::mime_types_for( 'images' ),
			static function ( \WP_Post $attachment ) use ( $dry_run, $results ) : void {
				$id   = $attachment->ID;
				$mime = $attachment->post_mime_type;
				if ( $dry_run ) {
					$result = Images\inspect_chunked_image_attachment( $id, wp_get_attachment_metadata( $id ) ?: [] );
					$status = match ( true ) {
						$result['ok']                      => 'would sanitize',
						! empty( $result['unavailable'] ) => 'would mark unavailable',
						! empty( $result['unchanged'] )   => 'would skip',
						! empty( $result['too_large'] )   => 'would report as too large',
						default                            => 'would flag',
					};
					$ok     = $result['ok'];
					$reason = $result['detail'];
				} else {
					Images\sanitize_stored_image_metadata( $id );
					match ( $mime ) {
						'image/jpeg' => Images\sanitize_jpeg_attachment( $id, wp_get_attachment_metadata( $id ) ?: [] ),
						'image/png'  => Images\sanitize_png_attachment( $id, wp_get_attachment_metadata( $id ) ?: [] ),
						'image/webp' => Images\sanitize_webp_attachment( $id, wp_get_attachment_metadata( $id ) ?: [] ),
						default      => null,
					};
					$status = Status\get_status( $id );
					$ok     = 'sanitized' === $status;
					$reason = $status;
				}
				$results->add(
					[
						'attachment_id' => $id,
						'file'          => get_attached_file( $id ),
						'ok'            => $ok ? 'yes' : 'no',
						'reason'        => $reason,
					],
					$ok
				);
				\WP_CLI::log( sprintf( '#%d (%s): %s — %s', $id, $mime, $status, $reason ) );
			},
			$results,
			true
		);
	}

	/**
	 * Process GIF attachments into a shared tally.
	 *
	 * @param array   $args       Positional args (specific IDs).
	 * @param array   $assoc_args Flags.
	 * @param bool    $dry_run    Whether to leave files and status untouched.
	 * @param Results $results    Tally the rows are added to.
	 */
	private function walk_gifs( array $args, array $assoc_args, bool $dry_run, Results $results ) : void {
		walk_attachments(
			$args,
			$assoc_args,
			self::mime_types_for( 'gifs' ),
			static function ( \WP_Post $attachment ) use ( $dry_run, $results ) : void {
				$id = $attachment->ID;
				if ( $dry_run ) {
					$path  = get_attached_file( $id );
					$state = $path ? Storage\state( $path ) : 'missing';
					if ( 'present' !== $state ) {
						$outcome = self::unavailable_dry_run_outcome( $id, $state );
						$ok      = false;
					} else {
						try {
							$result  = Images\strip_gif_metadata( Limits\read_file( $path, 'image/gif' ) );
							$outcome = 'would strip ' . $result['stripped_blocks'] . ' block(s)';
							$ok      = true;
						} catch ( Limits\Too_Large_Exception $e ) {
							$outcome = self::too_large_dry_run_outcome( $id, $e );
							$ok      = false;
						} catch ( \RuntimeException $e ) {
							$outcome = 'would flag: ' . $e->getMessage();
							$ok      = false;
						}
					}
				} else {
					Images\sanitize_stored_image_metadata( $id );
					Images\sanitize_gif_attachment( $id, wp_get_attachment_metadata( $id ) ?: [] );
					$outcome = Status\get_detail( $id );
					$ok      = Status\is_sanitized( $id );
				}

				$results->add(
					[
						'attachment_id' => $id,
						'file'          => get_attached_file( $id ),
						'ok'            => $ok ? 'yes' : 'no',
						'reason'        => $outcome,
					],
					$ok
				);
				\WP_CLI::log( sprintf( '#%d: %s', $id, $outcome ) );
			},
			$results,
			true
		);
	}

	/**
	 * Process SVG attachments into a shared tally.
	 *
	 * @param array   $args       Positional args (specific IDs).
	 * @param array   $assoc_args Flags.
	 * @param bool    $dry_run    Whether to leave files and status untouched.
	 * @param Results $results    Tally the rows are added to.
	 */
	private function walk_svgs( array $args, array $assoc_args, bool $dry_run, Results $results ) : void {
		walk_attachments(
			$args,
			$assoc_args,
			self::mime_types_for( 'svgs' ),
			static function ( \WP_Post $attachment ) use ( $dry_run, $results ) : void {
				$id = $attachment->ID;
				if ( $dry_run ) {
					$path  = get_attached_file( $id );
					$state = $path ? Storage\state( $path ) : 'missing';
					if ( 'present' !== $state ) {
						$outcome = self::unavailable_dry_run_outcome( $id, $state );
						$ok      = false;
					} else {
						try {
							$svg     = Limits\read_file( $path, 'image/svg+xml' );
							$clean   = Images\strip_svg_metadata( $svg );
							$outcome = $clean !== $svg ? 'would change file' : 'already clean';
							$ok      = true;
						} catch ( Limits\Too_Large_Exception $e ) {
							$outcome = self::too_large_dry_run_outcome( $id, $e );
							$ok      = false;
						} catch ( \RuntimeException $e ) {
							$outcome = 'would flag: ' . $e->getMessage();
							$ok      = false;
						}
					}
				} else {
					Images\sanitize_svg_attachment( $id );
					$outcome = Status\get_detail( $id ) ?: Status\get_status( $id );
					$ok      = Status\is_sanitized( $id );
				}

				$results->add(
					[
						'attachment_id' => $id,
						'file'          => get_attached_file( $id ),
						'ok'            => $ok ? 'yes' : 'no',
						'reason'        => $outcome,
					],
					$ok
				);
				\WP_CLI::log( sprintf( '#%d: %s', $id, $outcome ) );
			},
			$results,
			true
		);
	}

	/**
	 * Process MP4/QuickTime attachments into a shared tally.
	 *
	 * @param array   $args       Positional args (specific IDs).
	 * @param array   $assoc_args Flags.
	 * @param bool    $dry_run    Whether to leave files and status untouched.
	 * @param Results $results    Tally the rows are added to.
	 */
	private function walk_videos( array $args, array $assoc_args, bool $dry_run, Results $results ) : void {
		walk_attachments(
			$args,
			$assoc_args,
			self::mime_types_for( 'videos' ),
			static function ( \WP_Post $attachment ) use ( $dry_run, $results ) : void {
				$id = $attachment->ID;
				if ( $dry_run ) {
					$path  = get_attached_file( $id );
					$state = $path ? Storage\state( $path ) : 'missing';
					if ( 'present' !== $state ) {
						$outcome = self::unavailable_dry_run_outcome( $id, $state );
						$ok      = false;
					} else {
						try {
							$mime    = in_array( $attachment->post_mime_type, HM_MEDIA_PII_CLEANER_VIDEO_MIMES, true ) ? $attachment->post_mime_type : 'video/mp4';
							$result  = Video\strip_video_metadata( Limits\read_file( $path, $mime ) );
							$outcome = 'would strip ' . $result['stripped_boxes'] . ' box(es)';
							$ok      = true;
						} catch ( Limits\Too_Large_Exception $e ) {
							$outcome = self::too_large_dry_run_outcome( $id, $e );
							$ok      = false;
						} catch ( \RuntimeException $e ) {
							$outcome = 'would flag (not quarantined): ' . $e->getMessage();
							$ok      = false;
						}
					}
				} else {
					Video\sanitize_video_attachment( $id, wp_get_attachment_metadata( $id ) ?: [] );
					$outcome = Status\get_detail( $id ) ?: Status\get_status( $id );
					$ok      = Status\is_sanitized( $id );
				}

				$results->add(
					[
						'attachment_id' => $id,
						'file'          => get_attached_file( $id ),
						'ok'            => $ok ? 'yes' : 'no',
						'reason'        => $outcome,
					],
					$ok
				);
				\WP_CLI::log( sprintf( '#%d: %s', $id, $outcome ) );
			},
			$results,
			true
		);
	}

	/**
	 * Process DOCX/XLSX/PPTX attachments into a shared tally.
	 *
	 * @param array   $args       Positional args (specific IDs).
	 * @param array   $assoc_args Flags.
	 * @param bool    $dry_run    Whether to leave files and status untouched.
	 * @param Results $results    Tally the rows are added to.
	 */
	private function walk_ooxml( array $args, array $assoc_args, bool $dry_run, Results $results ) : void {
		walk_attachments(
			$args,
			$assoc_args,
			self::mime_types_for( 'ooxml' ),
			static function ( \WP_Post $attachment ) use ( $dry_run, $results ) : void {
				$id = $attachment->ID;
				if ( $dry_run ) {
					$path  = get_attached_file( $id );
					$state = $path ? Storage\state( $path ) : 'missing';
					if ( 'present' !== $state ) {
						$outcome = self::unavailable_dry_run_outcome( $id, $state );
						$ok      = false;
					} else {
						try {
							$mime    = in_array( $attachment->post_mime_type, HM_MEDIA_PII_CLEANER_OOXML_MIMES, true ) ? $attachment->post_mime_type : HM_MEDIA_PII_CLEANER_OOXML_MIMES[0];
							$result  = Ooxml\strip_ooxml_metadata( Limits\read_file( $path, $mime ) );
							$outcome = 'would strip/filter ' . $result['stripped_parts'] . ' part(s)';
							$ok      = true;
						} catch ( Limits\Too_Large_Exception $e ) {
							$outcome = self::too_large_dry_run_outcome( $id, $e );
							$ok      = false;
						} catch ( \RuntimeException $e ) {
							$outcome = 'would flag: ' . $e->getMessage();
							$ok      = false;
						}
					}
				} else {
					Ooxml\sanitize_ooxml_attachment( $id, wp_get_attachment_metadata( $id ) ?: [] );
					$outcome = Status\get_detail( $id ) ?: Status\get_status( $id );
					$ok      = Status\is_sanitized( $id );
				}

				$results->add(
					[
						'attachment_id' => $id,
						'file'          => get_attached_file( $id ),
						'ok'            => $ok ? 'yes' : 'no',
						'reason'        => $outcome,
					],
					$ok
				);
				\WP_CLI::log( sprintf( '#%d: %s', $id, $outcome ) );
			},
			$results,
			true
		);
	}
}
