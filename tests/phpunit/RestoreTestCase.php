<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use HM\MediaPiiCleaner\Storage\Handler;
use HM\MediaPiiCleaner\Tests\Stubs\S3Mock;

require_once __DIR__ . '/Stubs/S3Mock.php';

/**
 * A handler for paths that contain `hmpc-corrupt`, whose copies always come out zeroed.
 */
class CorruptingHandler extends Handler {

	public function supports( string $path ) : bool {
		return str_contains( $path, 'hmpc-corrupt' );
	}

	public function restore_file( string $source, string $destination, ?array $acl_params = null ) : bool {
		return false !== file_put_contents( $destination, str_repeat( "\0", (int) filesize( $source ) ) );
	}
}

/**
 * Shared set-up for the restore command tests: one attachment with a quarantine directory on the local
 * disk, post meta kept in memory, and the WordPress functions the restore code calls.
 */
abstract class RestoreTestCase extends TestCase {

	use S3Mock;

	protected const ID = 55;

	protected const MAIN = 'main bytes!';

	protected const THUMB = 'thumb';

	protected string $scratch = '';

	/**
	 * Post meta by attachment ID and key.
	 *
	 * @var array<int, array<string, string>>
	 */
	protected array $meta = [];

	/**
	 * Main file path by attachment ID.
	 *
	 * @var array<int, string>
	 */
	protected array $attached = [];

	/**
	 * Attachment metadata by attachment ID.
	 *
	 * @var array<int, array>
	 */
	protected array $attachment_metadata = [];

	/**
	 * When true, `update_post_meta()` stores nothing.
	 */
	protected bool $meta_saves_fail = false;

	/**
	 * What the `hm_media_pii_cleaner_quarantine` filter answers.
	 */
	protected bool $quarantine_on = false;

	/**
	 * IDs passed to `clean_post_cache()`.
	 *
	 * @var int[]
	 */
	protected array $cleaned = [];

	protected function setUp() : void {
		parent::setUp();
		$this->set_up_s3();
		\S3_Uploads\Plugin::$private_attachments = [];
		$this->scratch                           = sys_get_temp_dir() . '/hmpc-restore-cmd-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->scratch . '/uploads', 0755, true );

		Functions\when( 'get_post_meta' )->alias( fn( int $id, string $key = '' ) : string => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, string $value ) : bool {
				if ( ! $this->meta_saves_fail ) {
					$this->meta[ $id ][ $key ] = stripslashes( $value );
				}

				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( int $id, string $key ) : bool {
				unset( $this->meta[ $id ][ $key ] );

				return true;
			}
		);
		Functions\when( 'get_attached_file' )->alias( fn( int $id ) : string|false => $this->attached[ $id ] ?? false );
		Functions\when( 'wp_get_attachment_metadata' )->alias( fn( int $id ) : array => $this->attachment_metadata[ $id ] ?? [] );
		Functions\when( 'wp_basename' )->alias( 'basename' );
		Functions\when( 'sanitize_file_name' )->alias( static fn( string $name ) : string => str_replace( ' ', '-', $name ) );
		Functions\when( 'wp_slash' )->alias( 'addslashes' );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $directory ) : bool => is_dir( $directory ) || mkdir( $directory, 0755, true ) );
		Functions\when( 'wp_check_filetype' )->justReturn( [ 'type' => 'image/jpeg' ] );
		Functions\when( 'clean_post_cache' )->alias(
			function ( int $id ) : void {
				$this->cleaned[] = $id;
			}
		);
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturnUsing( fn() : bool => $this->quarantine_on );
	}

	protected function tearDown() : void {
		try {
			$this->assert_s3_queue_used();
		} finally {
			$this->tear_down_s3();
			$this->remove_tree( $this->scratch );
			parent::tearDown();
		}
	}

	protected function remove_tree( string $directory ) : void {
		foreach ( glob( $directory . '/{,.}*', GLOB_BRACE ) ?: [] as $entry ) {
			if ( in_array( basename( $entry ), [ '.', '..' ], true ) ) {
				continue;
			}

			is_dir( $entry ) ? $this->remove_tree( $entry ) : unlink( $entry );
		}

		@rmdir( $directory );
	}

	/**
	 * Say whether a run of the sanitizers would quarantine a flagged attachment.
	 */
	protected function quarantine_enabled( bool $enabled ) : void {
		$this->quarantine_on = $enabled;
	}

	protected function put( string $path, string $body ) : string {
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0755, true );
		}

		file_put_contents( $path, $body );

		return $path;
	}

	protected function uploads( string $name ) : string {
		return $this->scratch . '/uploads/' . $name;
	}

	protected function quarantine( string $name, int $id = self::ID ) : string {
		return $this->scratch . '/q/' . $id . '/' . $name;
	}

	/**
	 * Set up a quarantined attachment: a main file and one size, whose originals are gone and whose copies are in quarantine.
	 *
	 * @param string $directory Directory the files are in, with its trailing slash left off.
	 */
	protected function quarantined_attachment( int $id = self::ID, ?string $directory = null ) : void {
		$directory                       = $directory ?? $this->scratch . '/uploads';
		$this->attached[ $id ]           = $directory . '/photo.jpg';
		$this->attachment_metadata[ $id ] = [
			'file'     => 'photo.jpg',
			'filesize' => strlen( self::MAIN ),
			'sizes'    => [
				'thumbnail' => [
					'file'     => 'photo-150x150.jpg',
					'filesize' => strlen( self::THUMB ),
				],
			],
		];
		$this->meta[ $id ]               = [
			HM_MEDIA_PII_CLEANER_STATUS_META     => 'flagged',
			HM_MEDIA_PII_CLEANER_DETAIL_META     => 'Flagged: tag "x" in C:\\path',
			HM_MEDIA_PII_CLEANER_QUARANTINE_META => $this->scratch . '/q/' . $id,
		];

		$this->put( $this->quarantine( 'photo.jpg', $id ), self::MAIN );
		$this->put( $this->quarantine( 'photo-150x150-1.jpg', $id ), self::THUMB );
	}

	/**
	 * The restore backup saved for an attachment.
	 */
	protected function backup( int $id = self::ID ) : ?array {
		$backup = $this->meta[ $id ][ HM_MEDIA_PII_CLEANER_RESTORE_BACKUP_META ] ?? null;

		return null === $backup ? null : json_decode( $backup, true );
	}
}
