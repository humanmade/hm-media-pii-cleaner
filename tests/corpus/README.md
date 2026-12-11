# PDF corpus

A test bed that runs the PDF sanitizer (`Pdf\sanitize_attachment()`) over many PDF structures and records what happens. It measures the sanitizer, so a change to the PDF code can be judged against earlier behaviour.

## What is here

- `fixtures/generated/` holds small PDFs made by `generate/generate.py`. Each one carries fake personal metadata built from fixed `PIIMARK-...-Q7X` strings, plus an allowed title (`Test bed title`) that must survive. They cover xref variants (including object streams whose members end with `endobj` and in-use entries at offset 0), compressed and per-object XMP, outlines, links, forms, tagged structure, attachments, JavaScript, encryption, a signature, damaged files, page labels and PDF 2.0.
- `fixtures/third-party/verapdf/` holds a few files from the veraPDF corpus. See its `ATTRIBUTION.md`.
- `manifest.json` has one entry per fixture:
  - `features` lists what the file contains.
  - `markers` lists the marker strings in the file. It is empty for third-party files, which are checked through exiftool fields.
  - `text` lists strings that `pdftotext -layout` must find in the output. Generated fixtures have `Test bed page N body text` on each page. For veraPDF files it is the first line of the original's text, and it is empty for files with no extractable text.
  - `expect` records what the sanitizer does today: `outcome` (`sanitized` or `flagged`) and `retains`, which says for each structural feature, and for the title, whether it is still in the output. `broken: true` marks a known defect: the file is sanitized but its text is missing.
  - `expect.leaks` lists exiftool tags that today's sanitizer still leaves in a sanitized output. The test fails if one disappears, so a rewrite has to clear it. No fixture has one today.
  - `password` is the user password of an encrypted fixture, used to read the original.
- `CorpusTest.php`, `Tools.php`, `Structure.php` and `worker.php` are the harness.
- `fetch-external.sh` downloads extra PDFs for a sweep. They are never committed.

## Running

You need `qpdf`, `exiftool` and `pdftotext` (poppler-utils) on your `PATH`.

```
composer test:corpus
```

Each fixture is copied to a temporary directory and sanitized in its own PHP process with a 256 MB memory limit and a 180 second timeout, so a fatal error on a malformed file shows up as a failed row. Quarantine is off, so a flagged file stays where it is.

For a file that is sanitized, the test checks that:

- no marker appears in the file, in `qpdf --qdf --object-streams=disable` output or in zlib-compressed data anywhere in the file (so compressed objects of a superseded revision are covered), in plain, hex-string or UTF-16BE form. A `MSIP_Label_` key counts as a leak too;
- the metadata, read by qpdf and judged without exiftool (`Metadata.php`): the `/Info` dictionary has a value only for the keys the plugin keeps (`Fields\pdf_info_keys()`), and every XMP packet is well-formed and holds a value only for the properties of the plugin's default fields (`Fields\xmp_properties()`) and the PDF/A and PDF/UA identification (pdfaid:part, conformance, amd, rev and pdfuaid:part), judged by namespace URI and local name. The check parses every stream that has `/Type /Metadata`, every stream a `/Metadata` key points at (in any dictionary, typed or not), and every stream whose decoded data holds the XMP or RDF namespace URI, an XMP start tag or a packet instruction, in UTF-8 or in UTF-16 with either byte order, with or without a byte order mark, whatever the prefixes. Each `/Metadata` target must be among the streams parsed. It judges each property of each `rdf:Description`, down to nested values, and attributes of `x:xmpmeta` such as `x:xmptk`. An RDF element that holds a value straight under a description (`rdf:value`, `rdf:Bag`, `rdf:Seq`, `rdf:Alt`) fails, and so does an RDF attribute other than an empty `rdf:about` and `rdf:parseType`. An `xml:lang` must be a well-formed language tag. A comment, a stray instruction or text outside a property fails;
- exiftool, run on the `qpdf --qdf` view of the output as a second opinion, reports no tag in the PDF or XMP groups that holds a value and isn't in `Tools::ALLOWED_TAGS`, with every duplicate tag seen (`-G1:4`). That list has the plugin's default kept fields (title, organisation, copyright, created date, version, language), the PDF/A and PDF/UA identification and document facts such as the PDF version, page count and page size, each with a comment. exiftool must also report no warning and no error at all. `test_allowlist_covers_the_default_fields` keeps the list in step with `inc/fields.php`;
- the output has one revision: one cross-reference section on the chain a reader follows from the last `startxref`, not counting the first-page section of a linearized file;
- the output holds nothing but the current document. Every byte is the header, an object in use, a cross-reference section or whitespace, every object can be reached from the trailer and there are no comments. See "Limits of the leak checks" for how this is read;
- no other file is left beside the output;
- `qpdf --check` passes with no warnings;
- the page count matches the original;
- every string in `text` is in the output. A missing string always fails, like a marker leak, unless `expect.broken` is true. Then the matrix shows the file as BROKEN and the test fails once the output is no longer broken, so you set `broken` back to false;
- the structural features and the title match `expect.retains`.

For a file that is flagged, the test checks that the file is unchanged, that nothing was written beside it and that no quarantine was recorded. In both cases the outcome must match `expect.outcome`. A marker leak in a sanitized file always fails, whatever the manifest says.

The matrix of results is printed to STDERR and written to `tests/corpus/report.md`, which is gitignored.

Without `qpdf`, `exiftool` or `pdftotext` the suite is skipped. Set `HM_PII_REQUIRE_TOOLS=1` to make that a failure, as CI does.

`composer test` does not run this suite.

## Changing what the sanitizer is expected to do

`expect` describes the sanitizer as it is, so a change that alters a result fails the suite until the manifest is updated. Check the new matrix is what you intend, then record it:

```
HM_PII_CORPUS_UPDATE=1 composer test:corpus
```

This rewrites `expect` in `manifest.json` after a full run and skips the self-tests, which check the harness against files that must fail. Review the diff. The run prints a warning for every `expect.leaks` entry it records. Each one is personal data the sanitizer lets through, so review them before committing.

## Regenerating the fixtures

```
uv run --with pikepdf==10.18.3 --with pyhanko==0.38.2 --with pyhanko-certvalidator==0.33.0 python -I tests/corpus/generate/generate.py
```

The script needs `qpdf`. It checks that each file has the structure its name says, and rewrites the `file`, `features` and `markers` of its entries in `manifest.json`, keeping their `expect`. Output is equivalent from run to run but not byte-identical: the signed and encrypted files contain fresh random values, and the signing key is generated in memory and never stored.

The script also writes test-only files to `fixtures/harness/`. They are not in the manifest and the sanitizer never runs on them. The self-tests in `CorpusTest.php` use them to check the harness itself:

- `superseded-revision-leak.pdf` has markers only in compressed objects of a superseded revision. The leak checks must report them, and the extra revision.
- `personal-fields.pdf` has personal XMP fields that match by prefix (CreatorWorkEmail, AuthorsPosition).
- `linearized.pdf`, `linearized-update.pdf`, `stale-linearization-update.pdf` and `startxref-in-page-text.pdf` have a known number of revisions.
- `linearized-update-full-length.pdf` is `linearized-update.pdf` with `/L` set to the new length, and `forged-linearization.pdf` has two revisions behind a first object that claims the file is linearized. qpdf calls both linearized. Both have two revisions.
- `stream-keyword-in-string.pdf` has two revisions and strings that hold the word `stream` and a line end. One string sits before a compressed marker and one before the first cross-reference table.
- `orphaned-objects.pdf`, `unreferenced-object.pdf`, `dead-object-stream-member.pdf` and `comment-in-object.pdf` have one revision and something left outside the current document: an old object no table lists, an object nothing refers to, an old copy of an object in an object stream, and a comment.
- `wrong-stream-length.pdf` has a stream with a wrong `/Length` that qpdf recovers, and nothing left over. `bytes-after-endstream.pdf` is the same with more bytes after the recovered `endstream`.
- `exiftool-short-xref.pdf` (19 byte cross-reference entries), `exiftool-runlength-xmp.pdf` (XMP behind a run-length filter), `exiftool-predictor-xmp.pdf` (XMP with a Sub predictor) and `exiftool-large-xmp.pdf` (more than 100 KB of uncompressed XMP) each hold a marker. The first three make exiftool warn when it reads the file itself. The checks must report all four.
- `metadata-*.pdf` hold XMP for the metadata check to judge on its own: UTF-16 XMP with a byte order mark and XMP with other prefixes, both untyped and linked from a page, `rdf:value`, `rdf:Bag` and a non-empty `rdf:about` under a description, an `xml:lang` that is a marker, a packet that isn't well-formed, a creator in the first of two descriptions, a metadata stream without a subtype, an XMP stream linked from a page and not the catalog, one that is XMP by its data only, a namespace that borrows the `pdfaid` prefix, a catalog `/Metadata` that is no stream, and a clean file with only allowed properties.
- `objstm-dict-string.pdf`, `objstm-dict-id.pdf` and `xref-stream-dict-string.pdf` have a string in the dictionary of an object stream, a string `/ID` in one, and a string in the dictionary of a cross-reference stream. `linearization-hint-not-stream.pdf` is a linearized file whose `/H` points at the catalog.

## Limits of the leak checks

The checks don't search the bytes for PDF keywords such as `stream` or `startxref`, because the same bytes can sit inside a string, a comment or stream data. They follow the structure of the file, and qpdf must agree with what they find.

- Revisions: `Structure::revisions()` starts at the `startxref` at the very end of the file. It reads the cross-reference section that points at, then each section a `/Prev` points at, and counts them. A table and a cross-reference stream both count. The stream a hybrid file names in `/XRefStm` doesn't. A linearized file counts one fewer when it is laid out as one: the last section on the chain sits after the one before it, and that one directly follows a first object that holds `/Linearized`. If the chain can't be followed, or qpdf's trailer disagrees about `/Prev`, there is no count and the test fails.
- Leftovers: `Structure::leftovers()` takes the offset of every object in use from `qpdf --show-xref` and reads the object at each offset with a small PDF parser. The parser knows strings, hex strings, names, numbers, arrays and dictionaries, and takes stream data by its `/Length`. The header, these objects and the cross-reference sections must cover the file from the first byte to the last. Only whitespace may sit between them, and a `startxref` line after each section. So an old copy of an object, an object no table lists, text between objects and an object that starts inside another all fail. A comment fails, and so does an object stream member that isn't the copy in use, and an object that can't be reached from the trailer in `qpdf --json`.
- Structural dictionaries: the parser accepts the dictionaries of object streams, cross-reference streams, the linearization dictionary and the hint stream as they are, so a string value in one (`/PieceInfo (...)`, say) fails, except the file identifier `/ID` in a cross-reference stream. The `/H` entry of the linearization dictionary must point at a stream with an integer `/S`.
- Compressed data: the marker scan tries to inflate at every byte pair that can start a zlib stream, wherever it is in the file.

What the checks don't cover:

- The leftover check shows that the bytes hold only the current document. It doesn't judge what that document says. An object in use can carry personal data under a key that readers ignore, and so can an extra key in the trailer. In a file with markers the raw and QDF scans find it. In a file without markers only the exiftool fields are judged.
- When a stream doesn't end where its `/Length` says, the leftover check takes the data qpdf recovers for that object. The file must hold exactly those bytes there, then `endstream` and `endobj`. A reader that trusts `/Length` sees those bytes outside the stream. `qpdf --check` doesn't pass on such an output, so the test fails anyway, unless it is an extra file whose input was already damaged. Today that is `multiple-filters-length-zero.pdf` from the pdf.js files.
- Some objects hold the file together and nothing refers to them: a cross-reference stream on the chain, an object stream with a member in use, and in a linearized file the linearization dictionary and the hint stream it names. The leftover check accepts these as they are. It also accepts an unreferenced object that is a bare integer, such as a stream length.
- A file laid out like a linearized one counts one revision fewer, even if it was not made by linearizing. The leftover check still reports every object such a file replaces.
- The header may have a second line of up to eight bytes above 0x7F. Whitespace is not inspected.
- The zlib scan decodes Flate only, and stops after 64 MB of output for one stream. Other filters, filter chains that don't start with Flate, predictors, a preset dictionary and encrypted revisions are not decoded, so a marker behind them isn't found.
- An output that needs a password can't be read by these checks, so it fails. One that is encrypted with an empty user password is read as usual.
- The checks parse the output of `qpdf --show-xref` and `qpdf --json=2`. A line they don't know fails the test.
- Channels that hold only digits are not judged: the next-free object numbers and generations of free cross-reference entries, the digits after `startxref` and objects that are bare integers. The parser needs them to be well formed and nothing more.
- The harness reads each output whole, with `memory_limit` raised to 1 GB. A file of about 400 MB or more doesn't fit, so the sanitizer's own limit of 100 MB stays well inside it.
- Properties are judged by name, and only for emptiness by value. Anything allowed, such as a title, may still hold personal data. The contents of the `<?xpacket ...?>` instruction aren't judged.
- The metadata check reads the stream data qpdf decodes (Flate, LZW, ASCII, run-length, predictors), not image or other codecs. XMP in a stream behind one of those isn't found by its data, only by `/Type /Metadata`. A packet over 64 MB fails as too large to check.
- Annotation content (`/Contents`) is visible document text, as page text is, and isn't judged. The author (`/T`) of a markup annotation is judged only where a marker sits in it, by the scans in a file with markers. `annotations.pdf` has markers in the `/T` of a text and a highlight annotation and of a popup, and a widget whose `/T` is a field name.
- The contents of the `<?xpacket ...?>` instruction aren't judged.
- ICC profile text (the description and copyright tags of a profile stream) is binary data inside a stream and isn't judged by name.
- `/PieceInfo` application data isn't judged by name except where a check reaches it. In `/Info`, any key outside the plugin's list fails by name when it has a value. In an object stream, cross-reference stream, linearization or hint stream dictionary, any string value fails. A `/PieceInfo` in the catalog, a page or any other dictionary of the document isn't caught. The leftover check catches an object nothing refers to, not a key inside an object in use.
- exiftool runs on the QDF view because it can't read every encoding of the output itself: it rejects 19 byte cross-reference entries, and it can't decode run-length streams or predictors other than Up. Its tags are only as good as its XMP and Info parsers. A tag in a group other than PDF or XMP, such as an EXIF or IPTC block, isn't judged. An empty value is ignored.
- In `incremental-update.pdf`, revision 1 keeps the Info markers in plain text and compresses only the XMP.
- exiftool reads only the latest revision of the QDF view, which is the current document, so the revision count, the leftover check and the zlib scan cover the earlier ones.

## Adding a fixture

1. For a generated file, add a builder, a structure check and a feature list to `generate/generate.py`, and run it.
2. For a third-party file, copy it into `fixtures/third-party/<source>/`, add an `ATTRIBUTION.md`, and add a manifest entry with its `features` and empty `markers`. Only add files whose licence allows redistribution.
3. Run `HM_PII_CORPUS_UPDATE=1 composer test:corpus` to record `expect`, then review the diff.

`test_manifest_lists_every_fixture` fails if a fixture has no entry, and `test_fixture_matches_its_manifest_entry` fails if the scanners can't find in the original what the entry says is there.

## Extra files

`HM_PII_CORPUS_EXTRA=/some/dir` also sanitizes every PDF under that directory, for example a folder of private samples that must not be committed. These files get only the generic checks: the sanitizer must not crash, a sanitized file must pass the metadata check and show no exiftool tag outside the allowlist (above), have one revision, hold nothing but the current document, leave no other file beside it and keep its page count, and `qpdf --check` must pass on the output when it passes on the input. When the input already fails `qpdf --check`, the output isn't held to it and the report says "input already damaged". The results go to `tests/corpus/report-extra.md`.

```
HM_PII_CORPUS_EXTRA=/some/dir composer test:corpus
```

## External sweep

```
tests/corpus/fetch-external.sh
composer test:corpus-external
```

`fetch-external.sh` downloads files into `tests/corpus/external/`, which is gitignored:

- [py-pdf/sample-files](https://github.com/py-pdf/sample-files) at a pinned commit, licensed CC BY-SA 4.0.
- 30 malformed or unusual files from the [pdf.js](https://github.com/mozilla/pdf.js) test suite (`test/pdfs`) at a pinned commit. Files there carry their own licences, see the pdf.js repository.

These files are downloaded when you run the script and are not redistributed with this repository. The `corpus-external` workflow runs the sweep every week and uploads the report.

## Licences

- Generated fixtures and the harness: GPL-2.0-or-later, like the rest of the plugin.
- veraPDF files: CC BY 4.0, by the veraPDF Consortium. See `fixtures/third-party/verapdf/ATTRIBUTION.md`.
- External sweep files: downloaded, not part of this repository. py-pdf/sample-files is CC BY-SA 4.0.
