# PDF corpus

A test bed that runs the PDF sanitizer (`Pdf\sanitize_attachment()`) over many PDF structures and records what happens. It measures the sanitizer, so a change to the PDF code can be judged against earlier behaviour.

## What is here

- `fixtures/generated/` holds small PDFs made by `generate/generate.py`. Each one carries fake personal metadata built from fixed `PIIMARK-...-Q7X` strings, plus an allowed title (`Test bed title`) that must survive. They cover xref variants, compressed and per-object XMP, outlines, links, forms, tagged structure, attachments, JavaScript, encryption, a signature, damaged files, page labels and PDF 2.0.
- `fixtures/third-party/verapdf/` holds a few files from the veraPDF corpus. See its `ATTRIBUTION.md`.
- `manifest.json` has one entry per fixture:
  - `features` lists what the file contains.
  - `markers` lists the marker strings in the file. It is empty for third-party files, which are checked through exiftool fields.
  - `text` lists strings that `pdftotext -layout` must find in the output. Generated fixtures have `Test bed page N body text` on each page. For veraPDF files it is the first line of the original's text, and it is empty for files with no extractable text.
  - `expect` records what the sanitizer does today: `outcome` (`sanitized` or `flagged`) and `retains`, which says for each structural feature, and for the title, whether it is still in the output. `broken: true` marks a known defect: the file is sanitized but its text is missing.
  - `password` is the user password of an encrypted fixture, used to read the original.
- `CorpusTest.php`, `Tools.php` and `worker.php` are the harness.
- `fetch-external.sh` downloads extra PDFs for a sweep. They are never committed.

## Running

You need `qpdf`, `exiftool` and `pdftotext` (poppler-utils) on your `PATH`.

```
composer test:corpus
```

Each fixture is copied to a temporary directory and sanitized in its own PHP process with a 256 MB memory limit and a 180 second timeout, so a fatal error on a malformed file shows up as a failed row. Quarantine is off, so a flagged file stays where it is.

For a file that is sanitized, the test checks that:

- no marker appears in the file, in `qpdf --qdf --object-streams=disable` output or in any stream body (Flate streams are inflated, so objects of a superseded revision are covered), in plain, hex-string or UTF-16BE form. A `MSIP_Label_` key counts as a leak too;
- exiftool shows no value for a tag whose name starts with Author, Creator, Producer, Subject, Keywords or MSIP. That covers the personal fields the plugin's verifier rejects, their XMP equivalents (dc:creator, dc:subject, xmp:CreatorTool, pdf:Producer, pdf:Keywords) and others such as CreatorWorkEmail and AuthorsPosition. exiftool reads only the latest revision;
- the output has one revision (one `startxref` outside stream bodies, not counting the first-page section of a linearized file) and nothing else is left beside it;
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

This rewrites `expect` in `manifest.json` after a full run. Review the diff.

## Regenerating the fixtures

```
uv run --with pikepdf==10.18.3 --with pyhanko==0.38.2 --with pyhanko-certvalidator==0.33.0 python -I tests/corpus/generate/generate.py
```

The script needs `qpdf`. It checks that each file has the structure its name says, and rewrites the `file`, `features` and `markers` of its entries in `manifest.json`, keeping their `expect`. Output is equivalent from run to run but not byte-identical: the signed and encrypted files contain fresh random values, and the signing key is generated in memory and never stored.

The script also writes test-only files to `fixtures/harness/`. They are not in the manifest and the sanitizer never runs on them. The self-tests in `CorpusTest.php` use them to check the harness itself:

- `superseded-revision-leak.pdf` has markers only in compressed objects of a superseded revision. The leak checks must report them, and the extra revision.
- `personal-fields.pdf` has personal XMP fields that match by prefix (CreatorWorkEmail, AuthorsPosition).
- `linearized.pdf`, `linearized-update.pdf`, `stale-linearization-update.pdf` and `startxref-in-page-text.pdf` have a known number of revisions.

## Limits of the leak checks

- The stream scan inflates Flate-only streams. Filter chains, predictors and encrypted revisions are not decoded, so a marker behind them isn't found.
- In `incremental-update.pdf`, revision 1 keeps the Info markers in plain text and compresses only the XMP.
- exiftool reads only the latest revision, so the revision count and the stream scan cover the earlier ones.

## Adding a fixture

1. For a generated file, add a builder, a structure check and a feature list to `generate/generate.py`, and run it.
2. For a third-party file, copy it into `fixtures/third-party/<source>/`, add an `ATTRIBUTION.md`, and add a manifest entry with its `features` and empty `markers`. Only add files whose licence allows redistribution.
3. Run `HM_PII_CORPUS_UPDATE=1 composer test:corpus` to record `expect`, then review the diff.

`test_manifest_lists_every_fixture` fails if a fixture has no entry, and `test_fixture_matches_its_manifest_entry` fails if the scanners can't find in the original what the entry says is there.

## Extra files

`HM_PII_CORPUS_EXTRA=/some/dir` also sanitizes every PDF under that directory, for example a folder of private samples that must not be committed. These files get only the generic checks: the sanitizer must not crash, a sanitized file must show no personal field in exiftool (the list above), have one revision, leave no other file beside it and keep its page count, and `qpdf --check` must pass on the output when it passes on the input. When the input already fails `qpdf --check`, the output isn't held to it and the report says "input already damaged". The results go to `tests/corpus/report-extra.md`.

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
