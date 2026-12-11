<?php
/**
 * Helper functions for the `hm-media-pii-cleaner` WP-CLI command, plus its
 * registration with WP-CLI.
 *
 * @package HM\MediaPiiCleaner
 */

namespace HM\MediaPiiCleaner\Cli;

use HM\MediaPiiCleaner\Limits;
use HM\MediaPiiCleaner\Status;
use HM\MediaPiiCleaner\Storage;

/**
 * Register the `wp hm-media-pii-cleaner` command with WP-CLI.
 */
function bootstrap() {
	\WP_CLI::add_command( 'hm-media-pii-cleaner', __NAMESPACE__ . '\\Command' );
}

/**
 * Read the --post_status=<csv> flag into a list of post status names.
 *
 * Names are only sanitized, so a status that is not registered in this request is accepted. Leaving the flag out,
 * or passing exactly `any`, gives an empty list, which means no status filter.
 *
 * @param array $assoc_args Flags.
 * @return string[]
 */
function post_statuses_from_args( array $assoc_args ) : array {
	if ( ! isset( $assoc_args['post_status'] ) || 'any' === $assoc_args['post_status'] ) {
		return [];
	}

	$statuses = is_string( $assoc_args['post_status'] )
		? array_values( array_filter( array_map( 'sanitize_key', explode( ',', $assoc_args['post_status'] ) ) ) )
		: [];
	if ( [] === $statuses ) {
		\WP_CLI::error( '--post_status must list one or more post statuses, such as publish,draft.' );
	}

	return $statuses;
}

/**
 * Walk attachments in bounded batches, advancing by ID rather than offset so
 * concurrent deletions cannot shift unprocessed attachments into earlier pages.
 * Every post status is included, trash too, unless --post_status limits it
 * (a value of exactly `any` is the same as leaving it out):
 * some workflows give attachments statuses other than `inherit`, and the files
 * of a trashed attachment are still reachable.
 *
 * @param array        $args       Positional args (specific IDs).
 * @param array        $assoc_args Flags (--all, --force, --post_status=<csv>).
 * @param string|array $mime_types MIME type(s) to filter by when --all is used.
 * @param callable     $callback   Called with each attachment's WP_Post.
 * @param Results|null $results    Optional tally for invalid explicit IDs.
 * @param bool         $enabled_only Skip MIME types left out by the `hm_media_pii_cleaner_mime_types` filter.
 */
function walk_attachments( array $args, array $assoc_args, $mime_types, callable $callback, ?Results $results = null, bool $enabled_only = false ) : void {
	global $wpdb;

	$command_mimes = (array) $mime_types;
	$mime_types    = $enabled_only ? array_values( array_intersect( $command_mimes, Limits\enabled_mime_types() ) ) : $command_mimes;

	if ( ! empty( $args ) ) {
		foreach ( array_chunk( array_unique( $args ), HM_MEDIA_PII_CLEANER_CLI_BATCH_SIZE ) as $batch ) {
			foreach ( $batch as $requested_id ) {
				$id = filter_var( $requested_id, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
				$attachment = false !== $id ? get_post( $id ) : null;
				$reason = '';
				if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
					$reason = 'Not a valid attachment ID.';
				} elseif ( ! in_array( $attachment->post_mime_type, $command_mimes, true ) ) {
					$reason = 'Attachment MIME type does not match this command: ' . $attachment->post_mime_type;
				} elseif ( ! in_array( $attachment->post_mime_type, $mime_types, true ) ) {
					$reason = 'Attachment MIME type is disabled by the hm_media_pii_cleaner_mime_types filter: ' . $attachment->post_mime_type;
				}
				if ( '' !== $reason ) {
					\WP_CLI::warning( sprintf( '#%s: %s', $requested_id, $reason ) );
					if ( null !== $results ) {
						$results->add( [
							'attachment_id' => $requested_id,
							'file'          => '',
							'ok'            => 'no',
							'reason'        => $reason,
						], false );
					}
					continue;
				}

				Storage\flush_cache();

				try {
					$callback( $attachment );
				} finally {
					clean_attachment_cache( $attachment->ID );
					gc_collect_cycles();
				}
			}
			$wpdb->queries = [];
		}
		return;
	}

	if ( ! isset( $assoc_args['all'] ) ) {
		\WP_CLI::error( 'Specify one or more attachment IDs, or pass --all.' );
	}

	if ( [] === $mime_types ) {
		\WP_CLI::warning( 'Every MIME type for this command is disabled by the hm_media_pii_cleaner_mime_types filter; nothing to process.' );
		return;
	}

	$statuses = post_statuses_from_args( $assoc_args );

	$sql = sprintf(
		"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ( %s ) AND ID > %%d",
		implode( ', ', array_fill( 0, count( $mime_types ), '%s' ) )
	);
	if ( [] !== $statuses ) {
		$sql .= sprintf( ' AND post_status IN ( %s )', implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) );
	}
	$sql .= ' ORDER BY ID ASC LIMIT %d';

	$after_id = 0;

	do {
		$values = [ ...$mime_types, $after_id, ...$statuses, HM_MEDIA_PII_CLEANER_CLI_BATCH_SIZE ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- keyset walk over every post status; $sql only holds placeholders.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, ...$values ) ) );

		if ( [] !== $ids ) {
			_prime_post_caches( $ids, false, false );
			$after_id = end( $ids );
		}

		try {
			foreach ( $ids as $id ) {
				$attachment = get_post( $id );
				if ( ! $attachment ) {
					continue;
				}
				if ( empty( $assoc_args['force'] ) && Status\is_sanitized( $attachment->ID ) ) {
					continue;
				}
				Storage\flush_cache();
				$callback( $attachment );
				gc_collect_cycles();
			}
		} finally {
			// Evict only this batch, leaving the site's shared cache intact.
			foreach ( $ids as $id ) {
				clean_attachment_cache( $id );
			}
			$wpdb->queries = [];
		}
	} while ( count( $ids ) === HM_MEDIA_PII_CLEANER_CLI_BATCH_SIZE );
}

/**
 * Is a flag switched on?
 *
 * WP-CLI passes `--flag` as true, and `--no-flag` and `--flag=false` as something else, so only true counts.
 *
 * @param array  $assoc_args Flags.
 * @param string $name       Flag name.
 * @return bool
 */
function flag_is_on( array $assoc_args, string $name ) : bool {
	return true === ( $assoc_args[ $name ] ?? false );
}

/**
 * Walk the attachments that have a post meta record, in bounded batches that advance by ID.
 *
 * Every post status is included, trash too, registered or not, unless --post_status limits it (a value of
 * exactly `any` is the same as leaving it out). Explicit IDs are passed to the callback whether or not they
 * have the record, and whatever their post status.
 *
 * @param array        $args       Positional args (specific IDs).
 * @param array        $assoc_args Flags (--all, --post_status=<csv>).
 * @param string       $meta_key   Meta key whose attachments are walked.
 * @param callable     $callback   Called with each attachment's WP_Post.
 * @param Results|null $results    Optional tally for invalid explicit IDs.
 */
function walk_attachments_with_meta( array $args, array $assoc_args, string $meta_key, callable $callback, ?Results $results = null ) : void {
	global $wpdb;

	if ( ! empty( $args ) ) {
		foreach ( array_chunk( array_unique( $args ), HM_MEDIA_PII_CLEANER_CLI_BATCH_SIZE ) as $batch ) {
			foreach ( $batch as $requested_id ) {
				$id         = filter_var( $requested_id, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
				$attachment = false !== $id ? get_post( $id ) : null;

				if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
					\WP_CLI::warning( sprintf( '#%s: Not a valid attachment ID.', $requested_id ) );
					$results?->add(
						[
							'attachment_id' => $requested_id,
							'result'        => 'invalid_id',
							'status'        => '',
							'detail'        => 'Not a valid attachment ID.',
							'acl'           => '',
							'files'         => 0,
							'sha256'        => '',
							'missing'       => 0,
						]
					);
					continue;
				}

				Storage\flush_cache();

				try {
					$callback( $attachment );
				} finally {
					clean_attachment_cache( $attachment->ID );
				}
			}
			$wpdb->queries = [];
		}
		return;
	}

	if ( ! flag_is_on( $assoc_args, 'all' ) ) {
		\WP_CLI::error( 'Specify one or more attachment IDs, or pass --all.' );
	}

	$statuses = post_statuses_from_args( $assoc_args );

	$sql = "SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'attachment' AND m.meta_key = %s AND m.meta_value <> ''";
	if ( [] !== $statuses ) {
		$sql .= sprintf( ' AND p.post_status IN ( %s )', implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) );
	}
	$sql .= ' AND p.ID > %d ORDER BY p.ID ASC LIMIT %d';

	$after_id = 0;

	do {
		$values = [ $meta_key, ...$statuses, $after_id, HM_MEDIA_PII_CLEANER_CLI_BATCH_SIZE ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- keyset walk over every post status; $sql only holds placeholders.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, ...$values ) ) );

		if ( [] !== $ids ) {
			_prime_post_caches( $ids, false, false );
			$after_id = end( $ids );
		}

		try {
			foreach ( $ids as $id ) {
				$attachment = get_post( $id );
				if ( ! $attachment ) {
					continue;
				}
				Storage\flush_cache();
				$callback( $attachment );
			}
		} finally {
			foreach ( $ids as $id ) {
				clean_attachment_cache( $id );
			}
			$wpdb->queries = [];
		}
	} while ( count( $ids ) === HM_MEDIA_PII_CLEANER_CLI_BATCH_SIZE );
}

/**
 * Close the report and print the number of attachments for each result.
 *
 * @param Results            $results    Tally of the run.
 * @param array<string, int> $counts     Attachments for each result code.
 * @param bool               $apply      Whether changes were made.
 * @param string             $none_found Warning shown when nothing matched.
 */
function summarize_counts( Results $results, array $counts, bool $apply, string $none_found ) : void {
	$wrote_report = $results->finish();

	if ( 0 === $results->total() ) {
		\WP_CLI::warning( $none_found );
		return;
	}

	ksort( $counts );

	$parts = [];
	foreach ( $counts as $result => $count ) {
		$parts[] = sprintf( '%d %s', $count, $result );
	}

	\WP_CLI::log( '' );
	\WP_CLI::log( sprintf( '%s: %s.', $apply ? 'Applied' : 'Dry run, nothing changed. Use --apply to make the changes', implode( ', ', $parts ) ) );

	if ( $wrote_report ) {
		\WP_CLI::success( 'Wrote report to ' . $results->path() );
	}
}

/**
 * Close the report and print a pass/fail summary.
 *
 * @param Results $results    Tally of the run.
 * @param bool    $dry_run    Whether this was a dry run.
 * @param string  $none_found Warning shown when nothing matched.
 */
function summarize( Results $results, bool $dry_run, string $none_found ) : void {
	$wrote_report = $results->finish();

	if ( 0 === $results->total() ) {
		\WP_CLI::warning( $none_found );
		return;
	}

	\WP_CLI::log( '' );
	\WP_CLI::log( sprintf( '%d/%d %s.', $results->passed(), $results->total(), $dry_run ? 'would be sanitized' : 'sanitized' ) );

	if ( $wrote_report ) {
		\WP_CLI::success( 'Wrote report to ' . $results->path() );
	}
}
