# HM Media PII Cleaner: scope and limitations

Publicly downloadable files often carry hidden metadata (author names, usernames, software
versions, file paths, GPS, camera details). This plugin removes it at upload time and gives
WP-CLI tooling to remediate files that already exist.

## Allowlist: what survives sanitization

By default everything is removed except: document/file title, organisation name, copyright
notice, publication/created date, document version, and language. Developers can remove, add
or remap fields with the `hm_media_pii_cleaner_allowed_fields` filter (see the README); the
defaults live in `inc/fields.php`. The default fields are kept only where a safe, reliable
mapping to a real file-format field exists:

- **PDF**: the `/Info` dictionary is written again with only the allowed keys, by default `/Title` and `/CreationDate`, copied from the source. If no allowed key has a value, the dictionary is left out. Every XMP stream in the file, not only the catalog's, is replaced by its filtered form, and one that keeps nothing is removed. The PDF/A and PDF/UA identification properties are always kept. See [PDF: object-preserving rewrite](#pdf-object-preserving-rewrite).
- **JPEG/WebP**: plain XMP is filtered through the same allowlist. Before binary EXIF is
  removed, its standard title, copyright, and created-date values are converted into a fresh
  filtered XMP packet. JPEG applies the same conversion to allowlisted IPTC values.
- **PNG**: `tEXt`/`zTXt`/`iTXt` chunks are kept when their keyword is exactly `Title`,
  `Copyright`, or `Creation Time` (the PNG spec's standard keywords for those concepts). XMP
  carried by `XML:com.adobe.xmp` iTXt is decoded, allowlist-filtered, and rewritten in the
  recommended uncompressed iTXt form. Allowlisted binary `eXIf` values are converted to XMP
  before the original chunk is removed. Every other text keyword, `tIME` (modification date),
  and unknown/private ancillary chunk is dropped. Only critical image chunks and an explicit
  rendering/color/animation ancillary allowlist survive.
- **SVG**: the `<metadata>` element's RDF content is filtered the same way instead of being
  removed outright. Unnamespaced RDFa/editor/data attributes are also removed outside that
  element. `<title>`/`<desc>` are preserved because they are accessibility content.
- **GIF**: Comment, non-NETSCAPE Application, and unknown extension blocks are removed.
  Graphic Control and Plain Text extensions remain because they affect animation/visible
  content. GIF has no structured allowlisted metadata mapping, so nothing is guessed.

**Organisation name and document version are preserved only through their standard XMP
mappings:** Dublin Core `dc:publisher` and XMP Media Management `xmpMM:VersionID`. Formats
without those structured fields do not guess from Author/Credit/Creator, since those fields
routinely hold personal usernames, exactly the PII this plugin removes.

**Binary EXIF/IPTC segments are never rewritten.** JPEG, PNG, and WebP read their standard
allowlisted values and convert them into a fresh filtered XMP packet before dropping the
original TIFF/IPTC bytes. This preserves allowlisted semantics without the corruption risk of
a hand-written binary metadata writer; camera/software/author/GPS values never enter the
replacement XMP.

**Orientation-dependent images are flagged, not rewritten.** An EXIF orientation other than
the normal value `1` requires rotating or mirroring the pixels before removing EXIF. The
byte-level sanitizer does not re-encode pixels, so these files follow the quarantine policy:
with quarantine on they are moved with their original bytes intact (subject to the deletion
fallback if quarantine storage fails), and with it off they stay in place with their URL. Normalize them off-host before re-uploading. This check also applies to TIFF EXIF in
PNG/WebP.

**WordPress metadata and image-edit backups are covered too.** The stored `image_meta` is
limited to title, copyright, created timestamp, and the orientation instruction needed by the
image editor. Credit, camera, keywords and other disallowed fields are removed before metadata
writes and during image CLI backfills. Files retained in `_wp_attachment_backup_sizes` are
included in both sanitization and quarantine, alongside current sizes and `original_image`.

## What this covers

- **Images** (JPEG, PNG, WebP, GIF, SVG) in the Media Library, including all generated
  sub-sizes (thumbnail/medium/large/scaled).
- **PDFs** uploaded to the Media Library, including every JPEG preview and preview sub-size
  WordPress generates for the PDF.
- **Video** (MP4, QuickTime `.mov`): `udta`/`meta` authoring metadata (encoder tool, camera
  make/model, GPS, free-text titles/comments) is stripped wholesale, not field-filtered. See
  "Video" below for why, and for the fast-start layout limitation.
- **OOXML documents** (`.docx`/`.xlsx`/`.pptx`): `docProps/core.xml`/`app.xml` filtered to
  the allowlist, `docProps/custom.xml` emptied. See "OOXML" below.

The `hm_media_pii_cleaner_mime_types` filter narrows this list (see the README). A type left
out is skipped on upload, when attachment metadata is saved, and by the CLI commands, and
its attachments are never touched or given a status.

## Host requirements

- **No shell access or custom binaries needed.** The sanitizers never call
  `shell_exec`/`exec`/`proc_open`/`system`/`popen`. They use byte-level chunk/segment
  rewriting in plain PHP, `DOMDocument`/`DOMXPath` for XMP/SVG, and `setasign/fpdi`'s
  tokenizer (a pure-PHP Composer library) for PDF. This makes the plugin usable on managed hosts that
  disable process execution, where exiftool/qpdf/ghostscript are not an option.
- **Imagick and GD are not required.** Nothing is decoded and re-encoded.
- XMP and SVG parsing never expands XML entities, never resolves external resources, and
  rejects DTD-bearing documents. Allowlisted XMP properties are rebuilt from text-only scalar
  values or standard RDF `Alt`/`Bag`/`Seq` containers; source DOM subtrees are never cloned,
  and a property with any unexpected child or attribute is dropped in full.

## EWWW Image Optimizer

EWWW's "Remove Metadata" setting (`ewww_image_optimizer_metadata_remove`) is a blanket strip
that would erase allowlisted XMP before it could be retained, so this plugin forces it **off**
for both site and network option reads and shows an admin notice explaining why. Supported
images are sanitized at priority 7, EWWW optimizes at priorities 8/15 without stripping
metadata, and an idempotent priority-20 pass verifies/sanitizes the result again. EWWW still
owns image compression; this plugin owns metadata policy. The priority-7 pass is registered
only where EWWW is active (the `EWWW_IMAGE_OPTIMIZER_VERSION` constant is defined). Without
EWWW, each image is processed once, at priority 20.

JPEG, PNG, and WebP stripping is never delegated to EWWW, whether through its local binaries,
its Cloud API, or Imagick. EWWW cannot implement the field-level allowlist, and its real
coverage (IPTC/XMP as well as EXIF) depends on its configuration and available binaries.

## PDF: object-preserving rewrite

A PDF is read with a small reader built on FPDI's tokenizer and value classes, then written again as one new revision. The reader follows classic cross-reference tables, cross-reference streams, hybrid files and `/Prev` chains, with the newest revision winning, and reads objects inside object streams, where each member may be followed by `endobj`. It treats an object recorded as in use at offset 0 in a table as a missing object, as qpdf does, even when the `/XRefStm` stream of a hybrid file has an entry for it, so a reference to it is written as `null`. It parses an object only when asked and leaves stream bodies in the file until they are copied. The writer starts at the catalog and the allowed `/Info` and copies only the objects it reaches, renumbered from 1. Streams keep their stored bytes and filters. Streams that have no filter are compressed with Flate, except images and XMP. Objects that aren't streams go into compressed object streams under a cross-reference stream. A file older than PDF 1.5 or declaring PDF/A-1 is written with a classic table and no object streams, so its version is never raised.

A policy decides what is changed on the way: it filters XMP, strips JPEG images, removes `/PieceInfo`, `/AA`, `/AF` and `/EF` entries, JavaScript, embedded files, rich media, screen and movie annotations, `/XFA`, markup annotation authors and dates, article thread info, and unallowed `/Info` keys. It leaves structure, links, bookmarks, form fields, page labels, output intents and viewer preferences alone.

Before anything is written, the output is read back and checked: it isn't encrypted, has one revision and the same page count as the source, has only allowed `/Info` keys, every XMP stream equals its own filtered form, and none of the removed keys, actions or annotation types can be reached. A page tree that loops fails the check. If a check fails, the file is flagged and the original is not touched.

Limits to know about:

- **Signed PDFs are refused.** Any rewrite invalidates a digital signature, so a file with a signature field or a `/ByteRange` is flagged for manual review.
- **Encrypted PDFs are refused.** The objects can't be copied without the password, because renumbering them breaks their keys.
- **Dynamic XFA forms are refused.** A file whose catalog has `/NeedsRendering true`, or whose form has XFA data and no form fields, keeps its content only in the XFA data. Removing that data would leave an empty page, so the file is flagged for manual review. The file itself is not changed. Browsers show these forms differently: Firefox's built-in viewer tries to draw the XFA form and it can look partly broken, while Chrome, Edge and Safari show the "Please wait" page that the form includes for viewers without XFA support. Neither comes from the plugin.
- **Damaged files are refused, not repaired.** A file with a missing or wrong cross-reference table, an offset that doesn't point at its object, a stream whose `/Length` doesn't match the file, a loop in `/Prev` or an object stream that can't be decoded is flagged with the reason. There is no recovery scan.
- **Structural streams must use Flate.** Cross-reference streams and object streams are decoded with FlateDecode and the PNG predictors only. Other filters on them flag the file. Other streams are copied as stored and need no decoding.
- **Unreadable XMP is dropped.** An XMP stream that can't be decoded or isn't valid XML is removed, not copied.
- **No linearization.** The output isn't linearized, so a file that was set up for fast web view loses that. It still opens normally.
- **PDF/A and PDF/UA conformance isn't validated again.** The identification is kept, but removing properties can make a file stop meeting the standard.
- **Memory.** The output is built in memory, so peak memory is about the size of the output plus twice the largest stream, plus about 400 to 600 bytes for every object in the cross-reference table of a file with tens of thousands of objects or more. Image-heavy files peak at 1.2 to 2.2 times their size. The plugin budgets three file sizes and `HM_MEDIA_PII_CLEANER_PDF_BYTES_PER_OBJECT` (700 bytes) for each object, and refuses a file as too large when that is more than the memory left. A 4.3 MiB file with 300,000 objects is refused at 128M and cleaned at 256M (peak 173 MiB). Cleaning a JPEG image copies it up to four times, one image at a time, so the plugin also needs the file size plus four times the largest JPEG image (the DCTDecode stream) within the memory left, and refuses the file as too large otherwise. The verifier reads each image in chunks and keeps nothing of it. The cross-reference data is read before the object count is known, so a file with millions of objects can still run out of memory while it is opened.
- **Only JPEG images are cleaned inside a PDF.** An image stream whose only filter is `DCTDecode` has its EXIF, XMP and IPTC segments removed with the same byte-level stripper the plugin uses for JPEG uploads, without re-encoding. Other image formats inside a PDF, such as JPEG 2000 (`JPXDecode`) or a JPEG behind another filter, are copied as stored and aren't parsed for metadata. A JPEG that can't be walked is left as it is and the file is flagged.
- **Not removed:** annotation subjects and rich text (they are visible text), and content inside page streams.

## JPEG: byte-level stripping

JPEG metadata (EXIF, XMP, IPTC, free-text comments, and private APP payloads) is stripped
directly. APP segments fail closed: only positively identified JFIF/JFXX structure, ICC color
profiles, Adobe color-transform data, and rebuilt allowlisted XMP survive; every other APP
payload and COM comment is dropped. The complete marker stream is walked, including markers
between progressive scans and before EOI; byte-stuffed scan bytes and restart markers are
recognized and copied without modification.

## PNG/WebP: byte-level chunk stripping, not re-encoding

A GD decode/re-encode round trip is deliberately avoided. `imagesavealpha()` without a
preceding `imagealphablending(false)` is a known cause of alpha-channel corruption on
transparent PNGs; re-encoding WebP at a fixed quality is a lossy step that degrades a
lossless-source WebP; and `imagepalettetotruecolor()` needlessly inflates indexed PNGs.

PNG and WebP are chunk-structured formats (PNG: length-prefixed chunks; WebP: a RIFF
container), so metadata-carrying chunks (`tEXt`/`zTXt`/`iTXt`/`eXIf`/`tIME` for PNG,
`EXIF`/`XMP ` for WebP) can be filtered, converted, or dropped by rewriting the chunk stream
directly. Unknown/private ancillary chunks are also dropped at PNG top level and at WebP top
level/inside `ANMF`; known pixel, alpha, color-profile, animation, and rendering chunks remain
byte-for-byte untouched. Lossless by construction.

## Video

MP4 and QuickTime `.mov` are a tree of length-prefixed "boxes"; authoring metadata (encoder
tool, camera make/model, GPS, free-text titles) lives in `udta`/`meta` boxes inside `moov`.
Sample video/audio bytes live in one or more `mdat` boxes, and every sample-location table
(`stco`/`co64`, inside `moov`) records **absolute file offsets** into `mdat`, so any edit that
shifts a byte's position before the end of the last `mdat` box would silently invalidate those
offsets and corrupt playback.

- **No field-level allowlist for video.** Real-world files mix at least two competing
  metadata conventions inside a single `udta` tree (QuickTime "classic" atoms like a
  per-track `udta/name`, and iTunes-style `meta`/`hdlr`/`ilst`/`©too` atoms) with no single
  reliable field mapping to the allowlist. Rather than guess, `udta`/`meta` is dropped
  wholesale, the same reasoning applied to GIF.
- **Only content positioned after the last `mdat` box's end is ever rewritten.** Nothing
  before that point moves, so no `stco`/`co64` offset is invalidated. This is the default
  layout (`moov` last) for common encoders such as HandBrake.
- **"Fast-start" files (`moov` before `mdat`) are flagged, not fixed.** This layout lets
  playback start before the whole file downloads and is common for web video. Safely editing
  `udta`/`meta` here would require patching every `stco`/`co64` entry by the exact byte delta
  removed, which this plugin does not implement. Expect a meaningful share of web video to be
  flagged for this reason.
- **Flagged video is never quarantined or blocked from resolving its URL**, a deliberate
  exception to how every other covered format handles a flagged status. Video is often
  referenced as a hardcoded `<video src="...">` literal in saved block content (for example a
  Cover block background) rather than resolved through `wp_get_attachment_url()`.
  Quarantining such a file would 404 the page with no graceful fallback, and the URL filter
  would never see the literal-URL case anyway. Flagged video status is recorded for admin
  visibility only (`status-report --format=video`, admin notice).
- **Fragmented MP4** (`moof`/`mfra` boxes, used for adaptive-bitrate streaming) is rejected
  outright. It has additional per-fragment `tfra`/`trun` offset tables this plugin does not
  reason about.
- **WebM is not covered.** It is Matroska/EBML, a container format unrelated to
  MP4/QuickTime's ISOBMFF, and would need a separate parser.

## OOXML (.docx/.xlsx/.pptx): field mapping

An OOXML file is a ZIP archive; the metadata equivalent of a PDF's `/Info` dict lives in two
small package parts, identical across Word/Excel/PowerPoint: `docProps/core.xml` (Dublin Core
+ OPC "Core Properties") and `docProps/app.xml` ("Extended Properties"). A third part,
`docProps/custom.xml`, holds arbitrary author-defined key/value pairs with nothing allowlisted
among them, so it is emptied outright.

- `dc:title` (title), `dc:rights` (copyright notice), `dc:language` (language), and
  `dcterms:created` (publication/created date) are kept from `core.xml`.
- `dc:creator` and `cp:lastModifiedBy` usually hold usernames and are dropped, the same as
  every other format's Author/Creator field.
- `cp:revision` (an auto-incrementing Office edit counter) and `dcterms:modified` are
  deliberately **not** treated as "document version"/"publication date". `xmpMM:VersionID`,
  used for the same allowlist field everywhere else, is a genuine authorial version marker;
  `cp:revision` is closer to internal edit telemetry.
- `app.xml`'s `Company` field maps to organisation name, OOXML's one direct mapping for that
  allowlist field. `Application`/`AppVersion` (software-version disclosure) and everything
  else in `app.xml` is dropped.
- A ZIP container has no absolute byte-offset structure to preserve. PHP's `ZipArchive`
  rewrites the central directory when a part's content is replaced, so each part is simply
  replaced outright.
- **Legacy binary Office formats** (`.doc`/`.xls`/`.ppt`, Compound File Binary Format) are a
  different, non-ZIP container and are not covered.

## Resource-exhaustion guardrails

The format parsers run synchronously during attachment processing, and some still need one or
more complete in-memory copies of the file. Before every such read the plugin applies two
limits: a configurable per-format ceiling and a lower runtime ceiling derived from the PHP
worker's remaining memory. The runtime calculation reserves 16 MiB for WordPress/error
handling and budgets for the number of simultaneous file copies the parser can create. The
lower limit always wins.

The runtime ceiling is the memory limit, less the memory in use and the reserve, divided by the number of copies of the file the format needs: 4 for images and OOXML, 5 for video and 3 for PDF. A PDF must also fit its objects: its object count times `HM_MEDIA_PII_CLEANER_PDF_BYTES_PER_OBJECT` (700 bytes by default), plus three file sizes, must be within the memory left, and the file size plus four times its largest JPEG image must be as well. The PDF budget is worked out once, before the file is read, and the rewritten output is checked against that same budget, so a PDF that is accepted is not refused after the rewrite. The plugin calls `wp_raise_memory_limit( 'hm_media_pii_cleaner' )` before it processes anything (see the README), and the ceilings follow the raised limit. WP-CLI runs with the memory limit of PHP's command-line configuration, so run a backlog of big files with `php -d memory_limit=1G`.

Default hard ceilings are 50 MiB for images, 100 MiB for PDF, 512 MiB for MP4/QuickTime, and
50 MiB for OOXML. Override them in `wp-config.php`:

- `HM_MEDIA_PII_CLEANER_MAX_IMAGE_BYTES`
- `HM_MEDIA_PII_CLEANER_MAX_PDF_BYTES`
- `HM_MEDIA_PII_CLEANER_MAX_VIDEO_BYTES`
- `HM_MEDIA_PII_CLEANER_MAX_OOXML_BYTES`
- `HM_MEDIA_PII_CLEANER_MEMORY_RESERVE_BYTES`
- `HM_MEDIA_PII_CLEANER_PDF_BYTES_PER_OBJECT`

OOXML gets additional ZIP-bomb defenses before any property XML is decompressed: 10,000
entries maximum, 64 MiB per expanded entry, 256 MiB total expanded content, 1 MiB per
`docProps` XML part, and a maximum 200:1 expansion ratio. Encrypted, path-traversing, and
duplicate/case-ambiguous entry names are rejected. These defaults can be changed with the
corresponding `HM_MEDIA_PII_CLEANER_MAX_OOXML_*` constants (see `inc/constants.php`).

The upload prefilter rejects a covered upload only when it is over the configured maximum for its type. An upload that only exceeds the memory the worker has now is accepted, because the limit can be higher when processing runs. Each sanitizer checks again immediately before processing, using a capped stream read. The second check is authoritative because MIME classification and available worker memory can change between the upload and attachment generation. A file that crosses the later limit gets the status `too_large`: it is not flagged, not quarantined, and keeps its URL. Failures that point at the file, such as a parse error, a short read or a file that grows while it is read, still flag it. The OOXML ZIP budgets are structural checks and flag as well.

These controls bound the synchronous design; they do not make the parsers streaming. Sites
that must accept files above the effective worker limit need an isolated background worker
with a larger memory budget rather than a higher hard ceiling in a web request.

## Status, quarantine and the render guard

- **Fail closed on anything that can't be proven safe.** Parse errors, non-idempotent strips,
  dimension/page-count mismatches, and generated sub-sizes that exist but can't be read all
  flag the whole attachment rather than marking it sanitized.
- **`unavailable` means there was nothing to process.** The status is recorded when an
  attachment's main file is missing, for example when the row points at a file hosted
  elsewhere or the path doesn't resolve. The detail reads "Attachment file not found; not
  processed." The attachment is never quarantined, and `wp_get_attachment_url()` keeps
  returning its URL. A separate, informational admin notice counts these attachments. Both
  admin notices look at attachments of every post status. The Media Library column shows "File
  not available", and `status-report` counts it under `unavailable`. Bulk commands retry it on
  the next run, so it clears once the file is back.
- **`too_large` means the file was not checked, not that it is unsafe.** The status is recorded when a size, memory or PDF object-count ceiling in `Limits` refuses a file at run time, in every format, and for a file over the configured maximum. The detail names the memory limit and the command to run with a higher `memory_limit` (or says to raise the maximum). The attachment is never quarantined, `wp_get_attachment_url()` keeps returning its URL, and a file the plugin never looked at is not marked sanitized, so bulk commands try it again. The Media Library column shows "Too large to check", and the admin notice and `status-report` count it on their own. A flagged, failed or quarantined attachment keeps its status, as with `unavailable`. A sanitized attachment that a later run can't check is changed to `too_large`.
- **`in_progress` shows that a run started and has not finished.** Each sanitizer records it once it knows the main file is there, and the final status replaces it, so a run that dies (out of memory, time limit) leaves it behind. The detail holds the start time. It is not a verdict: the render guard treats it like no status, so the URL stays, and bulk commands process the attachment again. A flagged, failed or quarantined attachment is never changed to `in_progress`, and dry runs don't write it. After ten minutes the Media Library column says "Interrupted", `status-report` counts the attachment as `interrupted` with the command to run for it, and an admin notice names up to five. Under ten minutes it shows as "Processing" and counts as `in_progress`.
- **Flagged, failed and quarantined attachments are never marked `unavailable`.** Quarantine
  moves an attachment's files away, so a later run finds its main file missing. An attachment
  that is flagged or failed, or has a quarantine record, keeps its status, detail and
  quarantine record, so the render guard keeps blocking it. The CLI reports it with its
  existing status and leaves it alone, and a dry run says "would skip" for it. The one
  exception is a flagged or failed attachment with no quarantine record, such as one whose
  quarantine stopped part-way after moving its main file. Each later run tries the
  quarantine again for the files still in place (not for video) and adds the outcome to the
  detail. The status is saved before the quarantine starts, so an attachment stays flagged
  even if the request dies during the move.
- **A PDF that can't be copied for checking is `failed`, not `unavailable`.** A PDF on remote storage is copied to the temporary directory to be read, and its cleaned output is checked through a PHP stream that spills to the system temporary directory once it is over 8 MiB. When the free space is short, the download fails, or the output can't be held, the status is `failed` with a detail that says so. The render guard hides a failed attachment while quarantine is on. This failed status is recorded without quarantine, because moving the file would stop the next run from finding it, so the file stays in place and the next bulk run tries it again. An attachment that is already flagged keeps its status and detail, and only the outcome of the run reports the copy failure. A failed attachment that a later run finds too large to check keeps `failed` and gets the too-large detail.
- **A file whose state can't be confirmed is flagged, not `unavailable`.** For an `s3://` object handled through the S3 client, "missing" is a 404 from S3 (`NoSuchKey` or `NotFound`), and anything else, such as a 403 or a 5xx, is unknown. PHP's own `file_exists()` and `is_readable()` return false for every one of those failures, so the plugin asks S3 directly with a `headObject` request. A file on a file system path that exists but can't be read, for example because of permissions, is `present`. The sanitizers can't read it, so they flag the attachment, and quarantine renames it, which needs no read access.
- **Missing generated sizes are skipped.** A generated size file (a thumbnail, a scaled copy,
  a retained `original_image`, or a PDF preview image) that doesn't exist is left out, and the
  detail notes "N generated size file(s) not found; skipped." A size that exists but can't be
  read, or fails sanitizing, still flags the attachment.
- **With quarantine on, flagged or failed attachments are quarantined.** Every attachment file, including a large upload's retained `original_image` and all generated sizes, is moved to the quarantine directory. `wp_get_attachment_url()` also returns no URL for that attachment. Define `HM_MEDIA_PII_CLEANER_QUARANTINE_DIR`, or return a path from the `hm_media_pii_cleaner_quarantine_dir` filter, to point at a host-managed private, persistent location; otherwise the default is a directory in the system temporary directory (see the next items). The filter takes precedence over the constant. Each present file is renamed into the quarantine when both paths are local. Any other file is copied to the quarantine and checked, and only then is the public file deleted. A file that is already missing, because an earlier run moved it, is skipped. If the state of any file can't be confirmed, or a copy fails, or a delete isn't confirmed, the move stops: nothing further is copied or deleted, no record is written, and the next run tries again. Restore a quarantined original only after off-host remediation and re-verification. The quarantine record is stored in post meta, and is written only once every public file is confirmed gone. It holds the quarantine directory, `deleted` when the files were removed because no quarantine storage could be created, or `none` when no attachment files were found. Any value counts as quarantined, so `wp_get_attachment_url()` returns no URL. Only when the quarantine directory can't be created, or there is no default directory, are the public files deleted without a copy, and only the stat-backed files that are present, because a copy that fails for another reason never leads to a deletion. A quarantine directory that exists but fails a safety check never leads to a deletion: the files stay in place, no record is written, and the next run tries again. A local quarantine directory that can't be created because the disk is full or a quota is used up never leads to a deletion either: the files stay in place, no record is written, and the next run tries again. A client-backed `s3://` object is never deleted without a copy: the files stay in place, no record is written, and the detail tells you to set the quarantine location to a private `s3://` location or disable quarantine. The detail never names the quarantine directory. The render guard keeps the URL hidden meanwhile.
- **Quarantine only moves files.** A path that exists but isn't a file, such as a directory a broken attachment row points at, isn't the attachment's to move or delete. Quarantine and the delete fallback skip it and note "N path(s) that are not files were left in place." in the detail. On a file system path, a file is whatever `is_file()` accepts. An object in the bucket is always a file.
- **Quarantine is off unless enabled.** Define `HM_MEDIA_PII_CLEANER_QUARANTINE` as `true`, or return `true` from the `hm_media_pii_cleaner_quarantine` filter, to take flagged and failed files offline. With it off, the flag is recorded with the detail "Not quarantined (quarantine disabled).", the files stay where they are, and `wp_get_attachment_url()` keeps returning the URL, because hiding links to a file that stays public would only break pages. An attachment that was already quarantined keeps its record, its URL stays hidden, and its detail says "Attachment files are already quarantined." The Media Library column, the admin notice and `status-report` still list the attachment as needing review. With quarantine on, the URL is blocked for every flagged or failed attachment, including one whose quarantine was deferred ("will be retried") or whose fallback delete failed, so the URL stays hidden until the files are dealt with. With quarantine off, a flagged attachment whose move was never recorded has its URL exposed. That leaves flagged files publicly reachable, so review them promptly. `hm_media_pii_cleaner_quarantine` callbacks also run whenever an attachment URL is rendered, so keep them cheap and free of side effects. See the README.
- **With no quarantine location configured, quarantined copies are in the system temporary directory of one server.** The default is a directory in `get_temp_dir()`, which follows `WP_TEMP_DIR`. It is never inside the WordPress install (`ABSPATH`), `WP_CONTENT_DIR` or the uploads directory: when `get_temp_dir()` is, or PHP can't write to it (or to its nearest parent that exists, when it doesn't exist yet), PHP's `sys_get_temp_dir()` is tried the same way, and when neither can be used there is no default. The plugin knows only three served directories: the WordPress install (`ABSPATH`), `WP_CONTENT_DIR` and the uploads directory. A site with a separate document root, such as Bedrock's `web/` directory, can have a temporary directory that is served without being inside any of them, so configure the quarantine location on such a site. With no default and quarantine on, the admin notice for administrators and `status-report` say that no private quarantine location is available, so flagged files that can't be copied are deleted, and files on S3 are left in place with their URL hidden. The directory is named `hm-media-pii-cleaner-quarantine-` followed by 16 random hexadecimal characters, made once with `random_bytes()` and kept in a network option, so the name differs between installs and can't be guessed. That directory can be cleared on a restart or a deploy. It may not be on the server that runs the next CLI command, so a later run, or a person looking for the files, may not find them. For a file on remote storage, the quarantined original is then effectively lost, because the public object was deleted after the copy was checked. Set a private, persistent location with `HM_MEDIA_PII_CLEANER_QUARANTINE_DIR` or the `hm_media_pii_cleaner_quarantine_dir` filter, for example a private `s3://` prefix beside uploads or a directory on a shared private volume. See the README.
- **A local quarantine directory is checked before files go into it, with stricter rules for the default location.** For the default location, the directory and its parent must not be symbolic links, must belong to the user PHP runs as, where `posix_geteuid()` exists, and must end up with mode `0700`, which the plugin sets with `chmod()`, because other users can create directories in a shared temporary directory. For a configured location, the base directory can be a symbolic link, such as a shared directory that a deployment tool links to, but the directories the plugin creates in it (`<attachment id>`, or `sites`, `sites/<blog id>` and `sites/<blog id>/<attachment id>` on multisite) can't be. Neither directory has to belong to a particular user, so WP-CLI can run as a different user from the web server when that user can write to the location. When other users can access a directory, the plugin tries `chmod()` to remove only their access (`fileperms() & 0770`, which keeps the owner and group bits), and the directory passes when other users can't access it afterwards (`fileperms() & 0007` is 0), so a directory shared with a group, such as one with mode `0770`, passes as it is. Only the owner or root can change a directory's mode. A directory that can't be created, and a missing default, count as a directory that can't be created. A local file is then deleted without a copy, and an `s3://` object stays in place with its URL hidden. A full disk or an exhausted quota is not a directory that can't be created: the files stay in place, no record is written, and the next run tries again, so a file is never deleted without a copy for that reason. A directory that exists but fails a check is not a missing directory, and neither is a parent that stops the directory being created. That includes a nearest existing parent that this process can't write to (`wp_is_writable()`), for example a CLI user against a base the web user owns, so the files stay in place and the next run tries again. A regular file at the base or at any directory the plugin creates in it also fails a check, because it is not a directory. Every file stays where it is, no record is written, the detail names the check that failed without a path, and the next run tries again. A configured `s3://` location needs none of these checks.
- **Never put the quarantine directory under uploads or any publicly served path.** The copies contain the metadata that was being removed. Bucket policies and web servers ignore private ACLs and `.htaccess` files in common setups, so a copy under a public path can be fetched. An `s3://` copy is sent with the `private` ACL, which is no protection in a bucket whose policy makes every object public.
- **Only `status-report` prints the quarantine directory.** While quarantine is on, it says when the directory is the temporary default or when there is no usable default. The admin notice for flagged files adds one sentence for users with `manage_options` while quarantine is on and the temporary default is in use, and doesn't print the path. The Media Library column, the stored detail and the CSV report never contain the path. The quarantine record in post meta holds it, and the plugin doesn't register that meta for REST.
- **Never-processed attachments are treated as safe to expose (fail-open).** Every attachment
  that existed before activation has no status on day one, and treating "not yet scanned" the
  same as "flagged" would break every existing download link the moment the plugin is
  activated. Only an explicit `flagged`/`failed` verdict blocks exposure; `unavailable`, `too_large` and `in_progress` do not. Use the bulk CLI
  commands below to clear the backlog.
- **Other plugins and themes can check an attachment before exposing a link** with
  `HM\MediaPiiCleaner\RenderGuard\is_attachment_sanitized( $attachment_id )`. Wrap the call
  in `function_exists()` so the consumer does not hard-depend on this plugin being active.

## Remote storage (S3 Uploads)

Attachment paths can be stream-wrapper URLs such as `s3://bucket/uploads/file.pdf`. The plugin keeps every existence check, write, delete and private copy of attachment files in one place, with two backends chosen per path:

- **Client-backed:** an `s3://` path while S3 Uploads is active and not in local mode (`S3_UPLOADS_USE_LOCAL`). S3 Uploads' stream wrapper reports every error as "missing" when asked for a file's stat, and its `unlink()` swallows failures, so the plugin uses the S3 client S3 Uploads is configured with and never trusts the wrapper's answers.
- **Stat-backed:** every other path, including local paths, `file://`, `s3://` in S3 Uploads' local mode and any other stream wrapper. The plugin trusts `file_exists()` and `unlink()`: a file that exists is present, whether or not it can be read, and one that doesn't is missing. A stat-backed path is never unknown.

S3 Uploads support is the storage handler the plugin ships (`S3_Uploads_Handler`). Other remote storage needs a handler of its own, added with the `hm_media_pii_cleaner_storage_handlers` filter (see the [README](README.md#storage-handlers)).

S3 support needs [S3 Uploads](https://github.com/humanmade/S3-Uploads) 3.0 or later. Any other `s3://` path is refused: one that isn't in S3 Uploads' local mode and has no `\S3_Uploads\Plugin` class behind it, which covers S3 Uploads 2.x (global `S3_Uploads` class) and the AWS SDK's own `s3://` wrapper. Their stat and delete answers can't be trusted, so the path's state is `unknown`, and the plugin never writes, deletes, copies or moves it. A PDF or SVG sanitizer that reaches such a file flags the attachment with the detail "s3:// storage is not supported without humanmade/s3-uploads 3.0 or later; file not processed.", and quarantine reports that it will be retried.

Every path is `present`, `missing` or `unknown`, and only `missing` lets the plugin treat a file as gone. Only a client-backed path or a refused `s3://` path can be `unknown`.

- **A client-backed file's size comes from S3.** S3 Uploads' stream wrapper reports any key without a file extension as a directory of 0 bytes, without asking S3, so `filesize()` can't be trusted. For a client-backed path, the size limit check and the short-read check use the `ContentLength` of a `headObject` request. If S3 doesn't answer that request, the file can't be processed and the attachment is flagged. The answer for a path is kept while an attachment is processed, so its state, size and headers cost one request. A write, delete or copy drops the answer for its path, the checks after them always send a new request, and an answer that is an error is not kept. Everything kept is dropped when an upload run or a CLI attachment starts, because EWWW or another process can change a file in between.
- **S3 Uploads objects are replaced with one PUT.** S3 Uploads' stream wrapper writes an empty object when a file is opened for writing, and then sends the body, so a write through it leaves the object empty for a moment, loses the original if the second request fails, and gives the object the wrapper's default ACL. For a client-backed path, the plugin sends a single `putObject` request with the new body instead. The request goes through the `s3_uploads_putObject_params` filter, as the wrapper's own requests do. Afterwards the plugin reads the object back through the client and checks its size and SHA-256. It also clears the wrapper's stat cache for the path.
- **The object keeps its grants and headers.** Before the PUT, the plugin reads the object's headers and ACL and sends them again. It copies `ContentType`, `CacheControl`, `ContentDisposition`, `ContentEncoding`, `ContentLanguage`, `Expires`, `Metadata`, `StorageClass`, `ServerSideEncryption`, `SSEKMSKeyId` and `WebsiteRedirectLocation`, when the object has them. It sends the grants as they are, as `GrantFullControl`, `GrantRead`, `GrantReadACP` and `GrantWriteACP` lists of canonical user IDs, group URIs and email addresses, so a grant to another AWS account is kept. It doesn't collapse them to a canned ACL. `WRITE` grants are left out, as they aren't valid on an object.
- **Buckets with ACLs disabled get no ACL.** S3 still answers the ACL read for such a bucket, with the owner's full-control grant, so that grant is the default. The bucket rejects a PUT that carries it with `AccessControlListNotSupported`, and the plugin sends the PUT again without any ACL parameters, so the bucket's settings decide who can read the object. An ACL read that fails with `AccessControlListNotSupported` or `NotImplemented`, or with HTTP status 501, gets the same treatment. Any other failure reading the ACL or the headers, such as a 403 or a 5xx, means nothing is written. The file is flagged, as for any write that fails.
- **Sites can change the ACL.** The `hm_media_pii_cleaner_s3_acl_params` filter receives the ACL parameters (`Grant*` keys, or `array( 'ACL' => 'private' )` for a quarantined copy) and the `s3://` path. The array it returns replaces them, and an empty array sends no ACL. S3 rejects a request that has both an ACL and grants, so the plugin removes every `Grant*` key whenever `ACL` is set after this filter and `s3_uploads_putObject_params` have run. For a quarantined copy, `s3_uploads_putObject_params` can't change the ACL: the plugin puts the ACL parameters from `hm_media_pii_cleaner_s3_acl_params` back after it runs, so a callback can't make the copy public. See the README.
- **A deletion counts only once S3 confirms it.** For a client-backed path, the plugin deletes the object through the client, then sends a `headObject` request and counts the file as gone only on a 404. If the object is still there, or S3 answers with any other error, the deletion is not confirmed. A move into quarantine then stops and no quarantine record is written, a fallback removal or a PDF preview removal reports failure, and the render guard keeps the attachment's URL hidden. For a stat-backed path, the file must no longer exist after `wp_delete_file()`. The JPEG residual-metadata check also asks S3: a missing file is skipped, and a file whose state can't be confirmed flags the attachment.
- **A versioned bucket keeps the originals.** On a bucket with versioning, replacing an object keeps the pre-rewrite file as a noncurrent version, and deleting an object leaves its earlier versions in place. The plugin doesn't remove noncurrent versions. To remove the originals completely, add a lifecycle rule that expires noncurrent versions, or delete them by hand.
- **Grant `s3:ListBucket` on the bucket.** Without it, S3 answers 403 instead of 404 for a key that doesn't exist. The plugin then can't tell a missing file from an error, so a missing generated size is `unknown` and flags the attachment, and a delete is never confirmed, because the lookup after it gets a 403 instead of a 404.
- **Quarantined copies on `s3://` are private.** Moving a file into a client-backed quarantine location is a copy, not a rename. A file in any other storage, including a local file, is read through its own handler as a stream and sent with one `putObject` request, with its size as the `ContentLength` and the `private` ACL (also filterable), so a quarantined file is never public. The plugin first reads exactly that many bytes from the stream into a temporary stream while taking their SHA-256, and a stream with fewer or more bytes writes nothing. After the PUT, it reads the object back with a `headObject` and a `getObject` request and deletes the object when its size or SHA-256 differs. Files in an `s3://` quarantine keep their file names under `<quarantine dir>/<attachment id>/` (`<quarantine dir>/sites/<blog id>/<attachment id>/` on multisite) and replace an object of the same name already there. An object in another bucket is copied on the server with one `copyObject` request that keeps its headers and metadata and sets the same ACL, and the copy is checked by comparing the destination's size with the source's size from before the copy. Neither downloads the object. A single `copyObject` request is limited to 5 GB, and a larger object fails the copy and is retried. A client-backed source is never read through the stream wrapper. Its size comes from a `headObject` request and its body from a `getObject` request, handed to the destination's handler as a PHP stream. A local quarantine location is filled in chunks through a temporary file with mode `0600`, which must be exactly that size and match the SHA-256 of the bytes streamed before it is renamed into place, so the object is never held in memory. Any other stream destination is written directly and checked the same way. A short or failed read writes nothing. A local source is copied to a local quarantine location as a stream, with the same checks.
- **Stat-backed stream paths get a direct write.** A stream path that is stat-backed, including `s3://` when S3 Uploads runs in local mode, is written straight to the destination with `file_put_contents()` and read back through the wrapper. Stream wrappers can't take the exclusive lock the local write uses, and a temporary object next to the destination would be publicly listed, so how atomic the write is depends on the wrapper.
- **Local files are written to a temporary file and renamed into place.**
- **The `hm_media_pii_cleaner_files_replaced` action** receives the attachment ID, the paths that were rewritten and the status, for example to purge a CDN cache. See the README.

## What this deliberately does not cover

- **Plain `.zip` files.** A raw ZIP archive has no established metadata convention to filter,
  and the plugin cannot know what is inside a given archive without assuming its contents.
  Audit the contents of any public ZIPs directly.
- **Files not registered as Media Library attachments.** Anything written straight to the
  uploads directory by another plugin (logs, generated snapshots, exports) is outside the
  attachment-based scope. Raw file exposure of that kind needs a web-server rule or a
  different storage location.
- **Product-specific exposure paths** such as WooCommerce downloadable files. The underlying
  attachments still pass through the dispatcher (it hooks the generic
  `wp_generate_attachment_metadata` filter), but there is no product-specific guard; use the
  render guard above if you need one.
- **Media replacement plugins** (e.g. "Enable Media Replace") are untested. A replaced file
  that goes through `wp_generate_attachment_metadata` will be re-sanitized like any other
  upload.

## Remediating existing files

After activating the plugin (or deploying changes to its sanitizers), review existing
attachments with a dry run first. `--force` revisits attachments already marked sanitized.
Dry runs do not update stored metadata or files. Explicit IDs with the wrong MIME type are
reported and skipped.

The `--all` walk covers attachments of every post status, including `trash`. Some
editorial-workflow plugins give attachments `publish`, `draft` or custom statuses, and the
files of a trashed attachment are still publicly reachable. Pass
`--post_status=<csv>`, for example `--post_status=publish,draft`, to limit a run to specific
statuses. `--post_status=any`, exactly, is the same as leaving the option out. `status-report` also lists every status.

Per format:

```
wp hm-media-pii-cleaner sanitize-pdfs --all --dry-run --report=/tmp/pdf-report.csv   # audit first
wp hm-media-pii-cleaner sanitize-pdfs --all                                          # then apply
wp ewwwio optimize media 0 --force --reset --noprompt                                # only if EWWW is active
wp hm-media-pii-cleaner sanitize-gifs --all --report=/tmp/gif-report.csv
wp hm-media-pii-cleaner sanitize-svgs --all --report=/tmp/svg-report.csv
wp hm-media-pii-cleaner sanitize-ooxml --all --report=/tmp/ooxml-report.csv
wp hm-media-pii-cleaner verify-images --all --report=/tmp/image-report.csv
wp hm-media-pii-cleaner status-report --output=/tmp/final-status.csv
```

Or in one pass, with a single summary and report. `sanitize-all` walks PDF, GIF, SVG, OOXML,
then JPEG/PNG/WebP last, so if EWWW is active it still needs to run first on its own:

```
wp ewwwio optimize media 0 --force --reset --noprompt
wp hm-media-pii-cleaner sanitize-all --dry-run --report=/tmp/sanitize-all-report.csv   # audit first
wp hm-media-pii-cleaner sanitize-all --report=/tmp/sanitize-all-report.csv             # then apply
wp hm-media-pii-cleaner status-report --output=/tmp/final-status.csv
```

**Video is deliberately not in either list**, and `sanitize-all` skips it unless
`--include-videos` is passed. `sanitize-videos --all` is safe to run (it never quarantines or
blocks a flagged file), but since fast-start files are flagged rather than fixed and that
verdict is not enforced, run it as a deliberate step:

```
wp hm-media-pii-cleaner sanitize-videos --all --dry-run --report=/tmp/video-report.csv   # audit first
wp hm-media-pii-cleaner sanitize-videos --all                                            # then apply
```

If a file comes back flagged, remediate it off-host (for example `exiftool -All=`, then
verify with `exiftool` again and confirm visual fidelity). Replace the file at its exact
existing path rather than uploading a new attachment, so the attachment ID and URL are
preserved, and purge any CDN cache for that path before re-verifying. Then record the
outcome:

```
wp hm-media-pii-cleaner set-status <id> sanitized --detail="manually remediated off-host"
```

## Verification approach

Production verification stays pure PHP: the PDF check that reads the rewritten file back (see [PDF: object-preserving rewrite](#pdf-object-preserving-rewrite)), `find_residual_jpeg_metadata()`'s `exif_read_data()`/`iptcparse()` spot-check, and `wp hm-media-pii-cleaner status-report`. `exiftool` and `qpdf` are useful as local development aids for spot-checking changes to the sanitizers, but they are never part of the runtime path.

The PDF check follows the active field rules. A property allowed through the filter (for example `dc:creator` or `/Author`) is expected in the output and does not flag the file, because the check compares each XMP stream with the filter's own output.

The unit suite uses hand-crafted fixtures with known metadata for each format: allowlisted
values (Title, Copyright, Language) alongside disallowed ones (creator usernames,
`xmp:CreatorTool`, `Software`). Per format it confirms allowlisted values survive, disallowed
values are gone, dimensions/page counts are unchanged, and the output re-parses as a
structurally valid file. XMP in WebP is only legal in the Extended File Format, so WebP
fixtures carry a proper VP8X chunk.

## Security notes

The XMP filter parses metadata with `DOMDocument`, which is new attack surface compared to
treating metadata as opaque byte ranges. Covered by tests and review:

- **XXE (local file disclosure)**: a packet with `<!ENTITY xxe SYSTEM "file:///...">`
  referenced from an allowlisted element fails to parse; external entities are never resolved.
- **SSRF via external entity**: a packet with an `http://` external entity makes no network
  call, and the unresolved entity reference is dropped.
- **Billion-laughs entity expansion**: nested-entity packets fail to parse without a
  memory/time blowup.
- **Empty input**: `DOMDocument::loadXML('')` throws an uncaught `\ValueError` on PHP 8 rather
  than returning a parse failure. This is reachable with a JPEG whose XMP `APP1` segment is
  empty or a 0-byte SVG. Every `loadXML()` call site (`filter_xmp_packet()`,
  `strip_svg_metadata()`, `get_svg_dimensions()`) and the related `saveXML()`-returns-`false`
  path fail via `\RuntimeException` instead. Keep this in mind for any new `DOMDocument` code.

This is not a full security audit. The binary chunk/segment parsers (PNG/WebP/JPEG/GIF) have
been exercised against a large corpus of real files, but have not been adversarially reviewed
for crafted-input attacks.
