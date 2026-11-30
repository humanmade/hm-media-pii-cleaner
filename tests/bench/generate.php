<?php
/**
 * Builds one benchmark input file.
 *
 * Usage: php -d memory_limit=-1 tests/bench/generate.php <case> <output path>
 *
 * Needs GD, ZipArchive and exiftool for the image cases, and ffmpeg for the
 * GIF and MP4 cases. Exits 3 when a tool is missing, which the runner reports
 * as a skipped case.
 *
 * @package HM\MediaPiiCleaner
 */

mt_srand( 20260101 );

$case = $argv[1] ?? '';
$out  = $argv[2] ?? '';

if ( '' === $case || '' === $out ) {
	fwrite( STDERR, "Usage: generate.php <case> <output path>\n" );
	exit( 2 );
}

function bench_need( string $tool ) : void {
	exec( 'command -v ' . escapeshellarg( $tool ) . ' >/dev/null 2>&1', $unused, $status );

	if ( 0 !== $status ) {
		fwrite( STDERR, "missing tool: $tool\n" );
		exit( 3 );
	}
}

function bench_run( string $command ) : void {
	exec( $command . ' 2>&1', $lines, $status );

	if ( 0 !== $status ) {
		fwrite( STDERR, "command failed: $command\n" . implode( "\n", array_slice( $lines, -5 ) ) . "\n" );
		exit( 4 );
	}
}

/**
 * Words for text-like content.
 */
function bench_words( int $count ) : string {
	static $vocabulary = null;
	$vocabulary ??= array_map(
		static fn( int $i ) : string => substr( md5( "w$i" ), 0, 3 + $i % 7 ),
		range( 1, 2000 )
	);
	$words = [];

	for ( $i = 0; $i < $count; $i++ ) {
		$words[] = $vocabulary[ mt_rand( 0, 1999 ) ];
	}

	return implode( ' ', $words );
}

/**
 * A photo-like image: smooth blobs, a little fine noise.
 *
 * @param int $divisor  Size of the smooth blobs, in pixels.
 * @param int $noise    Percent of fine noise blended over the top, 0 for none.
 */
function bench_image( int $width, int $height, int $divisor = 24, int $noise = 10 ) : GdImage {
	$small = imagecreatetruecolor( intdiv( $width, $divisor ) + 2, intdiv( $height, $divisor ) + 2 );

	for ( $y = 0, $h = imagesy( $small ); $y < $h; $y++ ) {
		for ( $x = 0, $w = imagesx( $small ); $x < $w; $x++ ) {
			imagesetpixel( $small, $x, $y, ( mt_rand( 40, 220 ) << 16 ) | ( mt_rand( 40, 220 ) << 8 ) | mt_rand( 40, 220 ) );
		}
	}

	$image = imagecreatetruecolor( $width, $height );
	imagecopyresampled( $image, $small, 0, 0, 0, 0, $width, $height, imagesx( $small ), imagesy( $small ) );
	unset( $small );

	if ( $noise > 0 ) {
		$bmp  = pack( 'a2VvvV', 'BM', 54 + 512 * 512 * 3, 0, 0, 54 ) . pack( 'VVVvvVVVVVV', 40, 512, 512, 1, 24, 0, 512 * 512 * 3, 2835, 2835, 0, 0 ) . random_bytes( 512 * 512 * 3 );
		$tile = imagecreatefromstring( $bmp );
		$over = imagecreatetruecolor( $width, $height );
		imagesettile( $over, $tile );
		imagefilledrectangle( $over, 0, 0, $width - 1, $height - 1, IMG_COLOR_TILED );
		imagecopymerge( $image, $over, 0, 0, 0, 0, $width, $height, $noise );
		unset( $tile, $over );
	}

	return $image;
}

/**
 * Add the metadata a camera or editor leaves behind.
 */
function bench_tag_image( string $path ) : void {
	bench_need( 'exiftool' );
	bench_run(
		'exiftool -q -overwrite_original -Make=BenchCam -Model=BenchModel-1 -Software=BenchEditor -Artist=Bench-Person -Copyright=Bench-Owner'
		. ' -DateTimeOriginal="2024:05:06 07:08:09" -GPSLatitude=51.5 -GPSLatitudeRef=N -GPSLongitude=0.12 -GPSLongitudeRef=W -SerialNumber=SN123456'
		. ' -XMP-dc:Creator=Bench-Person -XMP-dc:Title=BenchTitle -XMP-xmp:CreatorTool=BenchEditor -XMP-photoshop:City=Benchville'
		. ' -IPTC:By-line=Bench-Person -IPTC:City=Benchville ' . escapeshellarg( $path )
	);
}

function bench_jpeg_file( int $megapixels, string $path, int $quality = 88 ) : void {
	$width  = (int) round( sqrt( $megapixels * 1000000 * 4 / 3 ) );
	$height = (int) round( $width * 3 / 4 );
	$image  = bench_image( $width, $height );
	imagejpeg( $image, $path, $quality );
	unset( $image );
	bench_tag_image( $path );
}

function bench_zip( string $path, array $entries, array $stored = [] ) : void {
	@unlink( $path );
	$zip = new ZipArchive();
	$zip->open( $path, ZipArchive::CREATE );

	foreach ( $entries as $name => $body ) {
		if ( is_array( $body ) ) {
			$zip->addFile( $body['file'], $name );
		} else {
			$zip->addFromString( $name, $body );
		}

		if ( in_array( $name, $stored, true ) || str_ends_with( $name, '.jpg' ) ) {
			$zip->setCompressionName( $name, ZipArchive::CM_STORE );
		}
	}

	$zip->close();
}

function bench_ooxml_props() : array {
	$xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\r\n";

	return [
		'docProps/core.xml'   => $xml . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>Bench title</dc:title><dc:creator>Bench Person</dc:creator><cp:lastModifiedBy>Bench Person</cp:lastModifiedBy><dcterms:created xsi:type="dcterms:W3CDTF">2024-05-06T07:08:09Z</dcterms:created></cp:coreProperties>',
		'docProps/app.xml'    => $xml . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Bench Office</Application><Company>Bench Company</Company><Manager>Bench Manager</Manager></Properties>',
		'docProps/custom.xml' => $xml . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/custom-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"><property fmtid="{D5CDD505-2E9C-101B-9397-08002B2CF9AE}" pid="2" name="Owner"><vt:lpwstr>Bench Person</vt:lpwstr></property></Properties>',
	];
}

/**
 * JPEG parts for the 20 MB OOXML cases, each its own entry.
 */
function bench_media( int $target_bytes, string $dir_prefix, string $tmp ) : array {
	$jpeg  = $tmp . '.media.jpg';
	$image = $target_bytes < 5 * 1024 * 1024 ? bench_image( 1000, 750, 24, 10 ) : bench_image( 2400, 1800, 24, 6 );
	imagejpeg( $image, $jpeg, 90 );
	unset( $image );
	$size  = filesize( $jpeg );
	$parts = [];

	for ( $i = 1; $i * $size <= $target_bytes; $i++ ) {
		$parts[ $dir_prefix . "image$i.jpg" ] = [ 'file' => $jpeg ];
	}

	return $parts;
}

function bench_docx( string $path, int $target_bytes, bool $with_media ) : void {
	$tmp     = $path . '.tmp';
	$entries = [
		'[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="jpg" ContentType="image/jpeg"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
		'_rels/.rels'         => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
	] + bench_ooxml_props();

	$paragraphs = '';
	$rounds     = $with_media ? 200 : (int) ( $target_bytes / 120 );

	for ( $i = 0; $i < $rounds; $i++ ) {
		$paragraphs .= '<w:p><w:r><w:t>' . bench_words( 18 ) . '</w:t></w:r></w:p>';
	}

	$entries['word/document.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $paragraphs . '</w:body></w:document>';

	if ( $with_media ) {
		$entries += bench_media( $target_bytes, 'word/media/', $tmp );
	}

	bench_zip( $path, $entries );
	@unlink( $tmp . '.media.jpg' );
}

function bench_xlsx( string $path, int $target_bytes ) : void {
	$tmp     = $path . '.sheets';
	@mkdir( $tmp );
	$entries = [
		'[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>',
		'_rels/.rels'         => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
		'xl/workbook.xml'     => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets><sheet name="Sheet1" sheetId="1"/></sheets></workbook>',
	] + bench_ooxml_props();

	// Random numbers deflate to about 40%, so the sheet XML is about 2.5 times the file.
	$sheet_bytes = (int) ( $target_bytes * 3.3 );
	$part        = 0;
	$written     = 0;
	$handle      = null;
	$row         = 1;

	while ( $written < $sheet_bytes ) {
		if ( null === $handle ) {
			$part++;
			$file   = "$tmp/sheet$part.xml";
			$handle = fopen( $file, 'wb' );
			fwrite( $handle, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' );
			$entries[ "xl/worksheets/sheet$part.xml" ] = [ 'file' => $file ];
			$part_bytes                                = 0;
		}

		$cells = '';

		for ( $c = 0; $c < 12; $c++ ) {
			$cells .= '<c r="' . chr( 65 + $c ) . $row . '"><v>' . mt_rand() / mt_rand( 1, 9999 ) . '</v></c>';
		}

		$line         = "<row r=\"$row\">$cells</row>";
		$part_bytes  += strlen( $line );
		$written     += strlen( $line );
		$row++;
		fwrite( $handle, $line );

		if ( $part_bytes > 50 * 1024 * 1024 ) {
			fwrite( $handle, '</sheetData></worksheet>' );
			fclose( $handle );
			$handle = null;
		}
	}

	if ( null !== $handle ) {
		fwrite( $handle, '</sheetData></worksheet>' );
		fclose( $handle );
	}

	bench_zip( $path, $entries );

	foreach ( glob( "$tmp/*" ) as $file ) {
		unlink( $file );
	}

	rmdir( $tmp );
}

function bench_pptx( string $path, int $target_bytes, bool $with_media ) : void {
	$tmp     = $path . '.tmp';
	$entries = [
		'[Content_Types].xml'      => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="jpg" ContentType="image/jpeg"/><Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/></Types>',
		'_rels/.rels'              => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="ppt/presentation.xml"/></Relationships>',
		'ppt/presentation.xml'     => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"/>',
	] + bench_ooxml_props();

	for ( $i = 1; $i <= 20; $i++ ) {
		$entries[ "ppt/slides/slide$i.xml" ] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:cSld><p:spTree>' . str_repeat( '<p:sp><p:txBody><a:p xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:r><a:t>' . bench_words( 12 ) . '</a:t></a:r></a:p></p:txBody></p:sp>', $with_media ? 20 : 400 ) . '</p:spTree></p:cSld></p:sld>';
	}

	if ( $with_media ) {
		$entries += bench_media( $target_bytes, 'ppt/media/', $tmp );
	}

	bench_zip( $path, $entries );
	@unlink( $tmp . '.media.jpg' );
}

function bench_svg( string $path, int $target_bytes ) : void {
	$svg = '<?xml version="1.0" encoding="UTF-8" standalone="no"?>' . "\n"
		. '<!-- Created with BenchEditor by Bench Person -->' . "\n"
		. '<svg xmlns="http://www.w3.org/2000/svg" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:cc="http://creativecommons.org/ns#" xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" xmlns:sodipodi="http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd" width="1200" height="800" viewBox="0 0 1200 800" inkscape:version="1.3" sodipodi:docname="/home/bench/drawing.svg">'
		. '<title>Bench title</title><metadata><rdf:RDF><cc:Work rdf:about=""><dc:creator><cc:Agent><dc:title>Bench Person</dc:title></cc:Agent></dc:creator></cc:Work></rdf:RDF></metadata>';

	while ( strlen( $svg ) < $target_bytes ) {
		$svg .= '<path d="M' . mt_rand( 0, 1200 ) . ',' . mt_rand( 0, 800 ) . ' C' . mt_rand( 0, 1200 ) . ',' . mt_rand( 0, 800 ) . ' ' . mt_rand( 0, 1200 ) . ',' . mt_rand( 0, 800 ) . ' ' . mt_rand( 0, 1200 ) . ',' . mt_rand( 0, 800 ) . '" fill="none" stroke="#' . dechex( mt_rand( 0x100000, 0xffffff ) ) . '" stroke-width="' . mt_rand( 1, 5 ) . '" inkscape:label="' . bench_words( 2 ) . '"/>' . "\n";
	}

	file_put_contents( $path, $svg . '</svg>' . "\n" );
}

// ---------------------------------------------------------------------------
// PDF builders. Object 1 is always the catalog.
// ---------------------------------------------------------------------------

function pdf_stream( string $entries, string $data ) : string {
	return '<< ' . $entries . ' /Length ' . strlen( $data ) . " >>\nstream\n" . $data . "\nendstream";
}

function pdf_flate_stream( string $data, string $entries = '' ) : string {
	return pdf_stream( $entries . ' /Filter /FlateDecode', gzcompress( $data, 6 ) );
}

/**
 * A file with a classic cross-reference table.
 *
 * @param array<int, string> $objects Bodies by number, numbered from 1 without gaps.
 */
function pdf_classic( array $objects, string $trailer ) : string {
	ksort( $objects );
	$out     = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
	$offsets = [];

	foreach ( $objects as $number => $body ) {
		$offsets[ $number ] = strlen( $out );
		$out               .= "$number 0 obj\n$body\nendobj\n";
	}

	$start = strlen( $out );
	$out  .= "xref\n0 " . ( count( $objects ) + 1 ) . "\n0000000000 65535 f \n";

	foreach ( $offsets as $offset ) {
		$out .= sprintf( "%010d 00000 n \n", $offset );
	}

	return $out . 'trailer << /Size ' . ( count( $objects ) + 1 ) . " /Root 1 0 R $trailer >>\nstartxref\n$start\n%%EOF\n";
}

/**
 * A file with a cross-reference stream and its small objects in object streams.
 *
 * @param array<int, string> $top    Stream objects and others kept outside object streams.
 * @param array<int, string> $packed Non-stream objects to pack.
 */
function pdf_modern( array $top, array $packed, string $trailer, int $per_stream = 100 ) : string {
	$next    = max( array_merge( array_keys( $top ), array_keys( $packed ) ) ) + 1;
	$out     = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
	$entries = [ 0 => [ 0, 0, 65535 ] ];

	ksort( $top );
	ksort( $packed );

	foreach ( $top as $number => $body ) {
		$entries[ $number ] = [ 1, strlen( $out ), 0 ];
		$out               .= "$number 0 obj\n$body\nendobj\n";
	}

	foreach ( array_chunk( $packed, $per_stream, true ) as $chunk ) {
		$stream_number = $next++;
		$header        = '';
		$body          = '';
		$index         = 0;

		foreach ( $chunk as $number => $object ) {
			$header            .= $number . ' ' . strlen( $body ) . ' ';
			$body              .= $object . "\n";
			$entries[ $number ] = [ 2, $stream_number, $index++ ];
		}

		$data                         = gzcompress( $header . $body, 6 );
		$entries[ $stream_number ]    = [ 1, strlen( $out ), 0 ];
		$out                         .= "$stream_number 0 obj\n<< /Type /ObjStm /N $index /First " . strlen( $header ) . ' /Filter /FlateDecode /Length ' . strlen( $data ) . " >>\nstream\n$data\nendstream\nendobj\n";
	}

	$xref_number             = $next;
	$xref_offset             = strlen( $out );
	$entries[ $xref_number ] = [ 1, $xref_offset, 0 ];
	ksort( $entries );
	$rows = '';

	foreach ( $entries as $entry ) {
		$rows .= pack( 'CNn', $entry[0], $entry[1], $entry[2] );
	}

	$data = gzcompress( $rows, 6 );
	$size = $xref_number + 1;
	$out .= "$xref_number 0 obj\n<< /Type /XRef /Size $size /W [1 4 2] /Root 1 0 R $trailer /Filter /FlateDecode /Length " . strlen( $data ) . " >>\nstream\n$data\nendstream\nendobj\n";

	return $out . "startxref\n$xref_offset\n%%EOF\n";
}

function pdf_info() : string {
	return '<< /Title (Bench report) /Author (Bench Person) /Creator (Bench Word) /Producer (Bench PDF Writer) /CreationDate (D:20240506070809Z) /ModDate (D:20240506070809Z) >>';
}

function pdf_xmp() : string {
	$packet = '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:pdf="http://ns.adobe.com/pdf/1.3/"><dc:creator><rdf:Seq><rdf:li>Bench Person</rdf:li></rdf:Seq></dc:creator><dc:title><rdf:Alt><rdf:li xml:lang="x-default">Bench report</rdf:li></rdf:Alt></dc:title><xmp:CreatorTool>Bench Word</xmp:CreatorTool><pdf:Producer>Bench PDF Writer</pdf:Producer></rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';

	return pdf_stream( '/Type /Metadata /Subtype /XML', $packet );
}

function pdf_text_content( int $lines ) : string {
	$content = "BT /F1 11 Tf 14 TL 56 780 Td\n";

	for ( $i = 0; $i < $lines; $i++ ) {
		$content .= '(' . bench_words( 12 ) . ") Tj T*\n";
	}

	return $content . "ET\n";
}

/**
 * Word-like export: text pages sharing two embedded fonts.
 */
function bench_pdf_text( string $path, int $pages ) : void {
	$objects = [
		1 => '<< /Type /Catalog /Pages 2 0 R /Metadata 3 0 R /Lang (en-GB) >>',
		3 => pdf_xmp(),
		4 => pdf_info(),
		5 => '<< /Type /Font /Subtype /TrueType /BaseFont /BenchSans /FirstChar 32 /LastChar 126 /FontDescriptor 7 0 R /Encoding /WinAnsiEncoding >>',
		6 => pdf_flate_stream( random_bytes( 150000 ), '/Length1 150000' ),
		7 => '<< /Type /FontDescriptor /FontName /BenchSans /Flags 32 /FontBBox [0 0 1000 1000] /ItalicAngle 0 /Ascent 900 /Descent -200 /CapHeight 700 /StemV 80 /FontFile2 6 0 R >>',
	];
	$kids    = [];

	for ( $page = 0; $page < $pages; $page++ ) {
		$page_number    = 8 + $page * 2;
		$objects[ $page_number ]     = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents " . ( $page_number + 1 ) . ' 0 R >>';
		$objects[ $page_number + 1 ] = pdf_flate_stream( pdf_text_content( 50 ) );
		$kids[]                      = "$page_number 0 R";
	}

	$objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . "] /Count $pages >>";
	file_put_contents( $path, pdf_classic( $objects, '/Info 4 0 R' ) );
}

/**
 * Pages that are one real JPEG each, until the file reaches the target size.
 */
function bench_pdf_images( string $path, int $target_bytes ) : void {
	$jpeg_path = $path . '.page.jpg';
	$image     = bench_image( 3000, 2000, 24, 5 );
	imagejpeg( $image, $jpeg_path, 90 );
	unset( $image );
	bench_tag_image( $jpeg_path );
	$jpeg  = file_get_contents( $jpeg_path );
	unlink( $jpeg_path );
	$pages = max( 1, (int) round( $target_bytes / strlen( $jpeg ) ) );

	$objects = [
		1 => '<< /Type /Catalog /Pages 2 0 R /Metadata 3 0 R >>',
		3 => pdf_xmp(),
		4 => pdf_info(),
	];
	$kids    = [];

	for ( $page = 0; $page < $pages; $page++ ) {
		$base                = 5 + $page * 3;
		$objects[ $base ]     = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 400] /Resources << /XObject << /Im0 ' . ( $base + 1 ) . ' 0 R >> >> /Contents ' . ( $base + 2 ) . ' 0 R >>';
		$objects[ $base + 1 ] = pdf_stream( '/Type /XObject /Subtype /Image /Width 3000 /Height 2000 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode', $jpeg );
		$objects[ $base + 2 ] = pdf_flate_stream( "q 600 0 0 400 0 0 cm /Im0 Do Q\n" );
		$kids[]               = "$base 0 R";
	}

	$objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . "] /Count $pages >>";
	file_put_contents( $path, pdf_classic( $objects, '/Info 4 0 R' ) );
}

/**
 * One page that is one JPEG of the target size, so the image is nearly all of the file.
 *
 * The picture is a tile of random pixels at high quality, which a JPEG cannot compress much,
 * resized until the file is within 3 percent of the target.
 */
function bench_pdf_one_jpeg( string $path, int $target_bytes ) : void {
	$width     = 4000;
	$height    = 3000;
	$jpeg_path = $path . '.page.jpg';
	$jpeg      = '';
	$bmp       = pack( 'a2VvvV', 'BM', 54 + 512 * 512 * 3, 0, 0, 54 ) . pack( 'VVVvvVVVVVV', 40, 512, 512, 1, 24, 0, 512 * 512 * 3, 2835, 2835, 0, 0 ) . random_bytes( 512 * 512 * 3 );

	for ( $attempt = 0; $attempt < 6; $attempt++ ) {
		$image = imagecreatetruecolor( $width, $height );
		$tile  = imagecreatefromstring( $bmp );
		imagesettile( $image, $tile );
		imagefilledrectangle( $image, 0, 0, $width - 1, $height - 1, IMG_COLOR_TILED );
		ob_start();
		imagejpeg( $image, null, 95 );
		$jpeg = (string) ob_get_clean();
		unset( $image, $tile );
		$ratio = $target_bytes / strlen( $jpeg );

		if ( abs( $ratio - 1 ) < 0.03 ) {
			break;
		}

		$width  = (int) ( $width * sqrt( $ratio ) );
		$height = (int) ( $height * sqrt( $ratio ) );
	}

	file_put_contents( $jpeg_path, $jpeg );
	bench_tag_image( $jpeg_path );
	$jpeg = (string) file_get_contents( $jpeg_path );
	unlink( $jpeg_path );

	$objects = [
		1 => '<< /Type /Catalog /Pages 2 0 R /Metadata 3 0 R >>',
		2 => '<< /Type /Pages /Kids [5 0 R] /Count 1 >>',
		3 => pdf_xmp(),
		4 => pdf_info(),
		5 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 400] /Resources << /XObject << /Im0 6 0 R >> >> /Contents 7 0 R >>',
		6 => pdf_stream( "/Type /XObject /Subtype /Image /Width $width /Height $height /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode", $jpeg ),
		7 => pdf_flate_stream( "q 600 0 0 400 0 0 cm /Im0 Do Q\n" ),
	];

	file_put_contents( $path, pdf_classic( $objects, '/Info 4 0 R' ) );
}

/**
 * A tagged report: per page a content stream, paragraphs, links and their
 * structure elements, in object streams.
 */
function bench_pdf_tagged( string $path, int $pages ) : void {
	$top    = [];
	$packed = [
		1 => '<< /Type /Catalog /Pages 2 0 R /Metadata 3 0 R /Lang (en-GB) /MarkInfo << /Marked true >> /StructTreeRoot 6 0 R >>',
		4 => pdf_info(),
		5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
	];
	$top[3] = pdf_xmp();
	$next   = 100;
	$kids   = [];
	$sects  = [];
	$nums   = '';

	for ( $page = 0; $page < $pages; $page++ ) {
		$page_obj    = $next++;
		$content_obj = $next++;
		$sect        = $next++;
		$paragraphs  = [];
		$annots      = [];
		$parent_rows = [];
		$content     = '';

		for ( $i = 0; $i < 8; $i++ ) {
			$p                        = $next++;
			$paragraphs[]             = "$p 0 R";
			$parent_rows[]            = "$p 0 R";
			$packed[ $p ]             = "<< /Type /StructElem /S /P /P $sect 0 R /Pg $page_obj 0 R /K $i >>";
			$content                 .= "/P << /MCID $i >> BDC BT /F1 10 Tf 56 " . ( 780 - $i * 40 ) . " Td (" . bench_words( 14 ) . ") Tj ET EMC\n";
		}

		for ( $i = 0; $i < 3; $i++ ) {
			$annot                = $next++;
			$link_elem            = $next++;
			$annots[]             = "$annot 0 R";
			$paragraphs[]         = "$link_elem 0 R";
			$packed[ $annot ]     = "<< /Type /Annot /Subtype /Link /Rect [56 " . ( 100 + $i * 20 ) . " 200 " . ( 110 + $i * 20 ) . "] /Border [0 0 0] /A << /S /URI /URI (https://example.com/$page/$i) >> /StructParent " . ( 1000000 + $page * 3 + $i ) . ' >>';
			$packed[ $link_elem ] = "<< /Type /StructElem /S /Link /P $sect 0 R /Pg $page_obj 0 R /K << /Type /OBJR /Obj $annot 0 R /Pg $page_obj 0 R >> >>";
		}

		$packed[ $page_obj ] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents $content_obj 0 R /StructParents $page /Tabs /S /Annots [" . implode( ' ', $annots ) . '] >>';
		$top[ $content_obj ] = pdf_flate_stream( $content );
		$packed[ $sect ]     = "<< /Type /StructElem /S /Sect /P 7 0 R /Pg $page_obj 0 R /K [" . implode( ' ', $paragraphs ) . '] >>';
		$kids[]              = "$page_obj 0 R";
		$sects[]             = "$sect 0 R";
		$nums               .= "$page [" . implode( ' ', $parent_rows ) . '] ';
	}

	$packed[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . "] /Count $pages >>";
	$packed[6] = '<< /Type /StructTreeRoot /K 7 0 R /ParentTree << /Nums [' . $nums . '] >> >>';
	$packed[7] = '<< /Type /StructElem /S /Document /P 6 0 R /K [' . implode( ' ', $sects ) . '] >>';

	// Numbers 8 to 99 stay empty, so fill them to keep the table dense.
	for ( $filler = 8; $filler < 100; $filler++ ) {
		$packed[ $filler ] = 'null';
	}

	file_put_contents( $path, pdf_modern( $top, $packed, '/Info 4 0 R' ) );
}

/**
 * One page and 300,000 small objects, all reachable from the catalog through a
 * two-level tree, in object streams.
 */
function bench_pdf_many_objects( string $path, int $count ) : void {
	$packed = [
		1 => '<< /Type /Catalog /Pages 2 0 R /BenchData 6 0 R >>',
		2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
		3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 5 0 R /Resources << /Font << /F1 7 0 R >> >> >>',
		4 => pdf_info(),
		7 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
	];
	$top    = [ 5 => pdf_flate_stream( "BT /F1 12 Tf 20 100 Td (Hello) Tj ET\n" ) ];

	// Numbers 8 to 999 are the tree nodes, 1000 and up the leaves.
	$leaf   = 1000;
	$groups = [];

	for ( $node = 8; $leaf < 1000 + $count; $node++ ) {
		$refs = [];

		for ( $i = 0; $i < 1000 && $leaf < 1000 + $count; $i++, $leaf++ ) {
			$packed[ $leaf ] = "<< /K $leaf /V (item $leaf) >>";
			$refs[]          = "$leaf 0 R";
		}

		$packed[ $node ] = '<< /Kids [' . implode( ' ', $refs ) . '] >>';
		$groups[]        = "$node 0 R";

		if ( $node >= 999 ) {
			fwrite( STDERR, "too many groups for the numbering\n" );
			exit( 5 );
		}
	}

	$packed[6] = '<< /Groups [' . implode( ' ', $groups ) . '] >>';

	for ( $filler = $node; $filler < 1000; $filler++ ) {
		$packed[ $filler ] = 'null';
	}

	file_put_contents( $path, pdf_modern( $top, $packed, '/Info 4 0 R' ) );
}

// ---------------------------------------------------------------------------

switch ( $case ) {
	case 'jpeg-2mp':
		bench_jpeg_file( 2, $out );
		break;
	case 'jpeg-12mp':
		bench_jpeg_file( 12, $out );
		break;
	case 'jpeg-24mp':
		bench_jpeg_file( 24, $out );
		break;

	case 'png-4mp':
	case 'png-20mp':
	case 'png-12mp-photo':
		$pixels = [ 'png-4mp' => 4, 'png-20mp' => 20, 'png-12mp-photo' => 12 ][ $case ];
		$width  = (int) round( sqrt( $pixels * 1000000 * 4 / 3 ) );
		$image  = 'png-12mp-photo' === $case ? bench_image( $width, (int) round( $width * 3 / 4 ), 24, 10 ) : bench_image( $width, (int) round( $width * 3 / 4 ), 12, 0 );
		imagepng( $image, $out, 6 );
		unset( $image );
		bench_tag_image( $out );
		bench_run( 'exiftool -q -overwrite_original -PNG:Author=Bench-Person -PNG:Description=BenchDescription -PNG:Software=BenchEditor -PNG:Comment=BenchComment ' . escapeshellarg( $out ) );
		break;

	case 'webp-12mp':
		$width = (int) round( sqrt( 12 * 1000000 * 4 / 3 ) );
		$image = bench_image( $width, (int) round( $width * 3 / 4 ) );
		imagewebp( $image, $out, 85 );
		unset( $image );
		bench_tag_image( $out );
		break;

	case 'gif-animated-50':
		bench_need( 'ffmpeg' );
		bench_need( 'exiftool' );
		bench_run( 'ffmpeg -y -loglevel error -f lavfi -i testsrc2=size=1024x768:rate=10 -vf noise=alls=12:allf=t -frames:v 50 -loop 0 ' . escapeshellarg( $out ) );
		bench_run( 'exiftool -q -overwrite_original -Comment=BenchComment -XMP-dc:Creator=Bench-Person ' . escapeshellarg( $out ) );
		break;

	case 'svg-1mb':
		bench_svg( $out, 1024 * 1024 );
		break;

	case 'docx-1mb':
		bench_docx( $out, 1024 * 1024, true );
		break;
	case 'docx-20mb':
		bench_docx( $out, 20 * 1024 * 1024, true );
		break;
	case 'xlsx-1mb':
		bench_xlsx( $out, 1024 * 1024 );
		break;
	case 'xlsx-20mb':
		bench_xlsx( $out, 20 * 1024 * 1024 );
		break;
	case 'pptx-1mb':
		bench_pptx( $out, 1024 * 1024, true );
		break;
	case 'pptx-20mb':
		bench_pptx( $out, 20 * 1024 * 1024, true );
		break;

	case 'mp4-10mb':
	case 'mp4-100mb':
		bench_need( 'ffmpeg' );
		$seconds = 'mp4-10mb' === $case ? 10 : 100;
		bench_run(
			'ffmpeg -y -loglevel error -f lavfi -i testsrc2=size=1280x720:rate=30 -f lavfi -i sine=frequency=440:sample_rate=44100'
			. " -vf noise=alls=20:allf=t -t $seconds -c:v libx264 -preset ultrafast -b:v 8M -maxrate 8M -bufsize 16M -c:a aac -b:a 64k"
			. ' -metadata title=BenchTitle -metadata artist=Bench-Person -metadata comment=BenchComment -metadata location=+51.5000-000.1200/'
			. ' -movflags +use_metadata_tags ' . escapeshellarg( $out )
		);
		break;

	case 'pdf-text-10p':
		bench_pdf_text( $out, 10 );
		break;
	case 'pdf-text-100p':
		bench_pdf_text( $out, 100 );
		break;
	case 'pdf-text-500p':
		bench_pdf_text( $out, 500 );
		break;
	case 'pdf-images-10mb':
		bench_pdf_images( $out, 10 * 1024 * 1024 );
		break;
	case 'pdf-images-35mb':
		bench_pdf_images( $out, 35 * 1024 * 1024 );
		break;
	case 'pdf-images-20mb':
		bench_pdf_images( $out, 20 * 1024 * 1024 );
		break;
	case 'pdf-images-60mb':
		bench_pdf_images( $out, 60 * 1024 * 1024 );
		break;
	case 'pdf-tagged-1000p':
		bench_pdf_tagged( $out, 1000 );
		break;
	case 'pdf-onejpeg-20mb':
	case 'pdf-onejpeg-34mb':
	case 'pdf-onejpeg-60mb':
	case 'pdf-onejpeg-75mb':
		bench_pdf_one_jpeg( $out, (int) substr( $case, 12, -2 ) * 1024 * 1024 );
		break;
	case 'pdf-300k-objects':
		bench_pdf_many_objects( $out, 300000 );
		break;

	default:
		fwrite( STDERR, "Unknown case: $case\n" );
		exit( 2 );
}
