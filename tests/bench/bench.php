<?php
/**
 * Benchmark runner: measures what the sanitizers cost in time and memory.
 *
 * Each case runs in its own PHP process (worker.php) at each memory limit, on
 * a fresh copy of its input, so a fatal error or a timeout ends one row and
 * nothing else.
 *
 * Usage: php tests/bench/bench.php [options]
 *   --limits=128M,256M      memory limits to run at
 *   --cases=<regex>         only generated cases whose name matches
 *   --skip-fixtures         leave out the files in tests/corpus/fixtures
 *   --samples=A=<dir>,B=<dir>
 *                           directories of private PDFs, read-only. Only aggregates are
 *                           reported: no file names, paths or metadata values.
 *   --timeout=<seconds>     kill a worker after this long (default 300)
 *   --dir=<dir>             where inputs and run copies go (default tests/bench/tmp)
 *   --out=<file>            write the raw rows as JSON
 *   --markdown=<file>       write the tables as Markdown
 *
 * @package HM\MediaPiiCleaner
 */

require __DIR__ . '/cases.php';

const HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE = 'too_large';

const HM_BENCH_MIB = 1048576;

$options = getopt( '', [ 'limits:', 'cases:', 'skip-fixtures', 'samples:', 'timeout:', 'dir:', 'out:', 'markdown:' ] );
$root    = dirname( __DIR__, 2 );
$dir     = rtrim( $options['dir'] ?? __DIR__ . '/tmp', '/' );
$limits  = explode( ',', $options['limits'] ?? '128M,256M' );
$timeout = (int) ( $options['timeout'] ?? 300 );
$filter  = $options['cases'] ?? '';

@mkdir( $dir . '/inputs', 0777, true );
@mkdir( $dir . '/run', 0777, true );

/**
 * Run the worker once on a copy of an input.
 *
 * @return array The worker's JSON line plus `kind` (ok, out-of-memory, fatal, timeout, no-output) and `wall`.
 */
function hm_bench_run( string $input, string $mime, string $limit, string $mode, int $timeout, string $work_dir ) : array {
	$copy = $work_dir . '/' . bin2hex( random_bytes( 6 ) ) . '.' . pathinfo( $input, PATHINFO_EXTENSION );
	copy( $input, $copy );

	$command = [
		PHP_BINARY,
		'-d', 'memory_limit=' . $limit,
		'-d', 'display_errors=stderr',
		'-d', 'log_errors=0',
		'-d', 'error_reporting=-1',
		__DIR__ . '/worker.php',
		$copy,
		$mime,
		$mode,
	];

	$started = microtime( true );
	$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
	stream_set_blocking( $pipes[1], false );
	stream_set_blocking( $pipes[2], false );

	$stdout    = '';
	$stderr    = '';
	$timed_out = false;

	while ( true ) {
		$status = proc_get_status( $process );
		$stdout .= (string) stream_get_contents( $pipes[1] );
		$stderr .= (string) stream_get_contents( $pipes[2] );

		if ( ! $status['running'] ) {
			break;
		}

		if ( microtime( true ) - $started > $timeout ) {
			proc_terminate( $process, 9 );
			$timed_out = true;
			break;
		}

		usleep( 20000 );
	}

	$stdout .= (string) stream_get_contents( $pipes[1] );
	$stderr .= (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$exit = proc_close( $process );
	$wall = round( microtime( true ) - $started, 3 );
	@unlink( $copy );

	$lines  = array_filter( array_map( 'trim', explode( "\n", $stdout ) ) );
	$result = json_decode( (string) end( $lines ), true );
	$result = is_array( $result ) ? $result : [];

	if ( $timed_out ) {
		$kind = 'timeout';
	} elseif ( str_contains( $stderr, 'Allowed memory size' ) ) {
		$kind = 'out-of-memory';
	} elseif ( [] === $result ) {
		$kind = 'no-output';
	} elseif ( ! empty( $result['fatal'] ) ) {
		$kind = $result['fatal'];
	} elseif ( preg_match( '/Fatal error/', $stderr ) ) {
		$kind = 'fatal';
	} else {
		$kind = 'ok';
	}

	$result['kind']      = $kind;
	$result['wall']      = $wall;
	$result['exit']      = $exit;
	$result['stderr_oom'] = str_contains( $stderr, 'Allowed memory size' );

	return $result;
}

/**
 * A short outcome label and, for flagged files, a reason class.
 */
function hm_bench_outcome( array $row ) : array {
	if ( 'ok' !== $row['kind'] ) {
		return [ strtoupper( $row['kind'] ), '' ];
	}

	$status = (string) ( $row['status'] ?? '' );
	$detail = (string) ( $row['detail'] ?? '' );

	if ( '' === $status ) {
		return [ 'none', (string) ( $row['crash'] ?? '' ) ];
	}

	if ( 'sanitized' === $status ) {
		return [ 'sanitized', '' ];
	}

	if ( HM_MEDIA_PII_CLEANER_STATUS_TOO_LARGE === $status ) {
		return [
			'too_large',
			match ( true ) {
				str_contains( $detail, 'PDF has a JPEG image' ) => 'image size',
				str_contains( $detail, 'PDF has ' ) => 'object count',
				str_contains( $detail, 'configured maximum' ) => 'configured maximum',
				default => 'memory',
			},
			$detail,
		];
	}

	$class = match ( true ) {
		str_contains( $detail, 'safe processing limit' ) => 'refused by size ceiling',
		str_contains( $detail, 'Encrypted PDF' ) => 'encrypted',
		str_contains( $detail, 'Signed PDF' ) => 'signed',
		str_contains( $detail, 'Dynamic XFA' ) => 'dynamic XFA',
		str_contains( $detail, "Couldn't read the PDF structure" ) => 'unreadable structure',
		str_contains( $detail, 'PDF rewrite failed' ) => 'rewrite failed',
		str_contains( $detail, 'Page count mismatch' ) => 'page count mismatch',
		str_contains( $detail, 'read back' ) => 'verification: read-back failed',
		str_contains( $detail, 'verif' ) || str_contains( $detail, 'Verification' ) => 'verification failed',
		str_contains( $detail, 'preview' ) => 'preview images',
		default => 'other',
	};

	return [ $status, $class, $detail ];
}

function hm_bench_mb( $bytes, int $decimals = 1 ) : string {
	return ( null === $bytes || $bytes < 0 ) ? '-' : number_format( $bytes / HM_BENCH_MIB, $decimals );
}

function hm_bench_percentile( array $values, float $p ) : float {
	if ( [] === $values ) {
		return 0.0;
	}

	sort( $values );

	return $values[ (int) min( count( $values ) - 1, max( 0, ceil( $p * count( $values ) ) - 1 ) ) ];
}

// -------------------------------------------------------------------------
// Inputs.
// -------------------------------------------------------------------------

$cases   = [];
$skipped = [];

foreach ( hm_bench_generated_cases() as $name => $case ) {
	if ( '' !== $filter && ! preg_match( '/' . $filter . '/', $name ) ) {
		continue;
	}

	$file = "$dir/inputs/$name.{$case['ext']}";

	if ( ! is_file( $file ) ) {
		fwrite( STDERR, "generating $name\n" );
		$command = sprintf( '%s -d memory_limit=-1 %s %s %s 2>&1', escapeshellarg( PHP_BINARY ), escapeshellarg( __DIR__ . '/generate.php' ), escapeshellarg( $name ), escapeshellarg( $file ) );
		exec( $command, $lines, $status );

		if ( 0 !== $status ) {
			$skipped[ $name ] = 3 === $status ? 'a tool is missing: ' . trim( implode( ' ', $lines ) ) : 'generation failed: ' . trim( implode( ' ', array_slice( $lines, -2 ) ) );
			@unlink( $file );
			continue;
		}
	}

	$cases[] = [
		'name'  => $name,
		'group' => $case['group'],
		'mime'  => $case['mime'],
		'file'  => $file,
	];
}

$fixtures = [];

if ( ! isset( $options['skip-fixtures'] ) ) {
	$base = $root . '/tests/corpus/fixtures';
	$iter = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) );

	foreach ( $iter as $file ) {
		if ( 'pdf' === strtolower( $file->getExtension() ) ) {
			$fixtures[] = [
				'name'  => substr( $file->getPathname(), strlen( $base ) + 1 ),
				'group' => 'fixture',
				'mime'  => HM_BENCH_PDF,
				'file'  => $file->getPathname(),
			];
		}
	}

	usort( $fixtures, static fn( $a, $b ) => strcmp( $a['name'], $b['name'] ) );
}

$sample_sets = [];

foreach ( array_filter( explode( ',', $options['samples'] ?? '' ) ) as $spec ) {
	[ $label, $path ] = explode( '=', $spec, 2 ) + [ '', '' ];
	$files            = [];

	if ( is_dir( $path ) ) {
		$iter = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ) );

		foreach ( $iter as $file ) {
			if ( 'pdf' === strtolower( $file->getExtension() ) ) {
				$files[] = $file->getPathname();
			}
		}
	}

	sort( $files );
	$sample_sets[ $label ] = $files;
}

// -------------------------------------------------------------------------
// Runs.
// -------------------------------------------------------------------------

$rows = [];

foreach ( array_merge( $cases, $fixtures ) as $case ) {
	$modes = match ( $case['group'] ) {
		'image'         => [ 'upload', 'upload-ewww', 'cli' ],
		'ooxml', 'video' => [ 'upload', 'cli' ],
		default         => [ 'upload' ],
	};

	foreach ( $modes as $mode ) {
		foreach ( $limits as $limit ) {
			fwrite( STDERR, sprintf( "%s %s %s\n", $case['name'], $mode, $limit ) );
			$row           = hm_bench_run( $case['file'], $case['mime'], $limit, $mode, $timeout, $dir . '/run' );
			$row['case']   = $case['name'];
			$row['group']  = $case['group'];
			$row['mime']   = $case['mime'];
			$row['mode']   = $mode;
			$row['limit']  = $limit;
			$row['input_bytes'] = $row['input_bytes'] ?? filesize( $case['file'] );
			$rows[]        = $row;
		}
	}
}

// Private samples: copies go to a scratch directory outside the repository, and only aggregates leave this process.
$sample_rows = [];

if ( [] !== $sample_sets ) {
	$scratch = sys_get_temp_dir() . '/hm-pii-bench-' . bin2hex( random_bytes( 4 ) );
	mkdir( $scratch, 0700 );

	foreach ( $sample_sets as $label => $files ) {
		foreach ( $files as $index => $file ) {
			if ( 0 === $index % 25 ) {
				fwrite( STDERR, sprintf( "samples %s: %d of %d\n", $label, $index, count( $files ) ) );
			}

			foreach ( $limits as $limit ) {
				$row           = hm_bench_run( $file, HM_BENCH_PDF, $limit, 'upload', $timeout, $scratch );
				$row['set']    = $label;
				$row['index']  = $index;
				$row['limit']  = $limit;
				$row['input_bytes'] = filesize( $file );
				$row['reason'] = hm_bench_outcome( $row )[1];
				unset( $row['detail'], $row['fatal_message'], $row['fatal_at'], $row['crash'] );
				$sample_rows[] = $row;
			}
		}
	}

	rmdir( $scratch );
}

if ( isset( $options['out'] ) ) {
	file_put_contents( $options['out'], json_encode( [ 'rows' => $rows, 'samples' => $sample_rows, 'skipped' => $skipped ], JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE ) );
}

// -------------------------------------------------------------------------
// Markdown.
// -------------------------------------------------------------------------

/**
 * Cell for one run: outcome, seconds, peak MiB.
 */
function hm_bench_cell( ?array $row ) : string {
	if ( null === $row ) {
		return '-';
	}

	[ $label, $class ] = hm_bench_outcome( $row );
	$text              = '' === $class || 'sanitized' === $label ? $label : "$label ($class)";

	return sprintf( '%s, %ss, %s MiB', $text, number_format( $row['seconds'] ?? $row['wall'], 2 ), hm_bench_mb( $row['peak_bytes'] ?? null ) );
}

function hm_bench_table( array $rows, array $limits, string $mode, array $groups ) : string {
	$by_case = [];

	foreach ( $rows as $row ) {
		if ( $row['mode'] === $mode && in_array( $row['group'], $groups, true ) ) {
			$by_case[ $row['case'] ][ $row['limit'] ] = $row;
		}
	}

	$md  = '| Case | Input MiB | Output MiB | ' . implode( ' | ', array_map( static fn( $l ) => "$l: outcome, time, peak", $limits ) ) . " |\n";
	$md .= '|---|---:|---:|' . str_repeat( '---|', count( $limits ) ) . "\n";

	foreach ( $by_case as $case => $by_limit ) {
		$first = reset( $by_limit );
		$out   = $first['output_bytes'] ?? -1;
		$cells = array_map( static fn( $l ) => hm_bench_cell( $by_limit[ $l ] ?? null ), $limits );
		$md   .= sprintf( "| %s | %s | %s | %s |\n", $case, hm_bench_mb( $first['input_bytes'], 2 ), hm_bench_mb( $out, 2 ), implode( ' | ', $cells ) );
	}

	return $md;
}

$md  = "### Upload path, generated cases\n\n" . hm_bench_table( $rows, $limits, 'upload', [ 'image', 'ooxml', 'video', 'pdf' ] ) . "\n";
$md .= "### Upload path with EWWW active, image cases\n\n" . hm_bench_table( $rows, $limits, 'upload-ewww', [ 'image' ] ) . "\n";
$md .= "### CLI path, generated non-PDF cases\n\n" . hm_bench_table( $rows, $limits, 'cli', [ 'image', 'ooxml', 'video' ] ) . "\n";
$md .= "### Corpus fixtures (PDF)\n\n" . hm_bench_table( $rows, $limits, 'upload', [ 'fixture' ] ) . "\n";

if ( [] !== $sample_rows ) {
	$md .= "### Private samples (aggregates only)\n\n";

	foreach ( $sample_sets as $label => $files ) {
		foreach ( $limits as $limit ) {
			$set = array_values( array_filter( $sample_rows, static fn( $r ) => $r['set'] === $label && $r['limit'] === $limit ) );

			if ( [] === $set ) {
				continue;
			}

			$sizes  = array_map( static fn( $r ) => $r['input_bytes'] / HM_BENCH_MIB, $set );
			$times  = array_map( static fn( $r ) => $r['seconds'] ?? $r['wall'], $set );
			$peaks  = array_map( static fn( $r ) => ( $r['peak_bytes'] ?? 0 ) / HM_BENCH_MIB, $set );
			$counts = [];

			foreach ( $set as $r ) {
				[ $o, $c ] = hm_bench_outcome( $r + [ 'detail' => '' ] );
				$key       = 'ok' === $r['kind'] ? ( $o . ( '' !== $r['reason'] ? " ($r[reason])" : '' ) ) : strtoupper( $r['kind'] );
				$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
			}

			ksort( $counts );
			$md .= sprintf(
				"- Set %s at %s: %d files, input p50/p90/max %.2f/%.2f/%.2f MiB, time p50/p90/max %.2f/%.2f/%.2f s, peak p50/p90/max %.1f/%.1f/%.1f MiB. Outcomes: %s.\n",
				$label,
				$limit,
				count( $set ),
				hm_bench_percentile( $sizes, 0.5 ),
				hm_bench_percentile( $sizes, 0.9 ),
				max( $sizes ),
				hm_bench_percentile( $times, 0.5 ),
				hm_bench_percentile( $times, 0.9 ),
				max( $times ),
				hm_bench_percentile( $peaks, 0.5 ),
				hm_bench_percentile( $peaks, 0.9 ),
				max( $peaks ),
				implode( ', ', array_map( static fn( $k, $v ) => "$k $v", array_keys( $counts ), $counts ) )
			);
		}
	}

	$md .= "\n";
}

if ( [] !== $skipped ) {
	$md .= "### Skipped cases\n\n";

	foreach ( $skipped as $name => $reason ) {
		$md .= "- $name: $reason\n";
	}
}

if ( isset( $options['markdown'] ) ) {
	file_put_contents( $options['markdown'], $md );
}

echo $md;
