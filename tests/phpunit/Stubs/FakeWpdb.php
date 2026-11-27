<?php
/**
 * Minimal $wpdb stand-in for the CLI attachment walker: prepares placeholders
 * and answers the walker's keyset query from an in-memory list of rows.
 */

namespace HM\MediaPiiCleaner\Tests\Stubs;

class FakeWpdb {

	public string $posts = 'wp_posts';

	public array $queries = [];

	/**
	 * Every SQL string passed to get_col().
	 *
	 * @var string[]
	 */
	public array $sql = [];

	/**
	 * Rows keyed by ID: [ 'ID' => int, 'post_status' => string, 'post_mime_type' => string ].
	 *
	 * @var array<int, array>
	 */
	public array $rows = [];

	public function prepare( string $sql, ...$args ) : string {
		$index = 0;
		return preg_replace_callback(
			'/%[sd]/',
			static function ( array $match ) use ( &$index, $args ) : string {
				$value = $args[ $index++ ];
				return '%d' === $match[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
			},
			$sql
		);
	}

	public function get_col( string $sql ) : array {
		$this->sql[] = $sql;

		preg_match( '/post_mime_type IN \( ([^)]*) \)/', $sql, $mimes );
		preg_match( '/ID > (\d+)/', $sql, $after );
		preg_match( '/post_status IN \( ([^)]*) \)/', $sql, $statuses );
		preg_match( '/LIMIT (\d+)/', $sql, $limit );

		$mime_list   = $this->quoted_values( $mimes[1] ?? '' );
		$status_list = isset( $statuses[1] ) ? $this->quoted_values( $statuses[1] ) : null;

		$ids = [];
		foreach ( $this->rows as $row ) {
			if (
				$row['ID'] > (int) $after[1]
				&& in_array( $row['post_mime_type'], $mime_list, true )
				&& ( null === $status_list || in_array( $row['post_status'], $status_list, true ) )
			) {
				$ids[] = $row['ID'];
			}
		}
		sort( $ids );

		return array_slice( $ids, 0, (int) $limit[1] );
	}

	private function quoted_values( string $list ) : array {
		preg_match_all( "/'((?:[^'\\\\]|\\\\.)*)'/", $list, $matches );
		return array_map( 'stripslashes', $matches[1] );
	}
}
