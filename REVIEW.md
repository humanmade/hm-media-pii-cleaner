# Review

## What failure looks like here
- A file with PII stays publicly reachable while its status says `sanitized`, or a flagged file's status is lost so the render guard stops blocking it.
- An original upload is destroyed or truncated by a failed rewrite (local temp+rename, or a stream-wrapper write such as `s3://`).
- Object-storage permissions change as a side effect: a private object becomes public, or a public one breaks.

## Always check
- Fail closed: every path that can't prove a file clean ends in `flagged`/`failed`, never in `sanitized` or a status the render guard lets through.
- Every code path that writes a file ends in `Status\set_status()`; dry runs never write, set status or fire hooks.
- Quarantine enabled but not recorded (remote state unknown, delete failed) must still hide the URL; only an opted-out site may expose a flagged file.
- Re-runs: bulk `--all` reprocesses everything not `sanitized`, so check what a second run does to already flagged/quarantined attachments.
- Stream paths (`s3://`): `file_exists`/`is_readable` return false on any remote error, not only "missing"; S3 Uploads' wrapper PUTs an empty object on write-open.
- S3 Uploads writes go through `Storage\put_s3_object()` (one PUT, existing ACL kept) and existence checks through `Storage\state()`, never wrapper `is_file`/`file_exists`. Also check what `Storage\state()` returns for S3 Uploads local mode (`S3_UPLOADS_USE_LOCAL`) and other stream wrappers, where a stat is reliable but the path isn't "local".
- S3 PUT params: `x-amz-acl` and `x-amz-grant-*` can't be combined; check anything that can add one after the other is set (e.g. `s3_uploads_putObject_params`).
- Third-party behaviour (S3 Uploads, AWS SDK, EWWW, WP core) is checked against upstream source, not assumed.
- `composer test` and `composer lint` pass at the reviewed commit.

## Paths that need a person
- `inc/storage.php`, `inc/storage/class-handler.php`, `inc/storage/class-s3-uploads-handler.php` (S3 writes, ACLs, existence checks, confirmed deletes, private copies, handler selection)
- `inc/files.php` (quarantine, deletion)
- `inc/render-guard.php`, `inc/status.php` (exposure decisions)
- `.github/workflows/` (tests, release and Playground publishing)

## Skip
- `vendor/`, `composer.lock`, `build/`

## Nits
Cap 3. Docs (README.md, LIMITATIONS.md) describe current behaviour only and name no clients or client sites (public repo).

## Learned
- 2026-11-30 Stream PUTs with an explicit `ContentLength` (`S3_Uploads_Handler::write_private_from()`): what happens when the body is longer depends on the HTTP stack. The locked Guzzle 8 rejects it before sending (`RequestFraming`). Guzzle 7, which the SDK still allows, sends only `CURLOPT_INFILESIZE` bytes for a body of 1 MB or more, so the stored object is truncated (read from Guzzle 7.10's `CurlFactory::applyBody()`, not run). Recent SDKs send a CRC32 of the whole stream by default. The SDK and S3 Uploads are `require-dev`, so the lock file says nothing about a deployed site. Judge a copy check by what the plugin itself verifies, not by what transport happens to catch. `Storage\copy_private()` picks the same-handler path by instance identity, so a filter that builds a new handler on each call always takes the cross-handler path.
- 2026-11-30 Quarantine location (`Files\quarantine_base_dir()`, default `get_temp_dir()` then `sys_get_temp_dir()`, never inside a served directory, named `hm-media-pii-cleaner-quarantine-` plus a random suffix kept in a network option): on any change check where `get_temp_dir()` can point (`WP_TEMP_DIR`, its `WP_CONTENT_DIR` fallback), who else can own or pre-create the base in a shared temp dir (`Handler::prepare_directory()` ignores chmod failures on stream paths and core `wp_mkdir_p()` accepts an existing directory), and that the path reaches only `status-report`, never stored detail, the media column, REST or a non-admin notice. `prepare_directory()` returns `ok`, `uncreatable` or `unsafe:<reason>`: only `uncreatable` may lead to a delete without a copy, and a failed link, owner or mode check must never do, including when `wp_mkdir_p()` failed because of the parent. The owner check applies to the default temp location only.
- 2026-11-27 Recurring class: a wrapper or stat answer trusted where it can be wrong. After any storage change re-check backend selection (`Storage\handler_for()`; `S3_Uploads_Handler::unsupported_reason()` needs class `S3_Uploads\Plugin`, so any other `s3://` path outside local mode stays refused; `Storage\copy_private()` and `move_private()` give two paths with one handler to that handler and otherwise read with the source's `open_read()` and write with the destination's `write_private_from()`), directories (`file_exists()` is true for one, `is_file()` isn't), and sanitizer reads (`Limits\read_file()` still reads `s3://` bodies through the wrapper; its size comes from `Storage\size()`).
- 2026-11-27 Trace quarantine retries through a sanitizer and a second run, not by calling `Files\quarantine_attachment()` directly: the main file is moved first, so the retry happens in `Status\resume_quarantine()`, reached from `record_unavailable()`. Check it stays off for dry runs, video and opted-out sites.
- 2026-11-27 S3 Uploads 3.x stats any extension-less `s3://` path as an existing 0-byte directory with no S3 call, so wrapper `filesize()`/`is_file()`/`is_dir()`/`file_exists()` are wrong for an object whose key has no extension. A check on a client-backed object must take its facts from the S3 client (`Storage\state()`, `Storage\size()`): grep for any new `filesize()`/`is_file()` on an attachment path, and for WordPress helpers handed an `s3://` path. Core's `wp_unique_filename()` loops on `file_exists()` and never returns for such a name, which is why `S3_Uploads_Handler::prepare_directory()` and `unique_destination()` skip `wp_mkdir_p()`, `chmod()` and `wp_unique_filename()` for an S3 Uploads quarantine directory. A custom handler that inherits the base `copy_private()` reads its paths through the wrapper (`copy()`, `filesize()`), so it fails closed on an extension-less `s3://` key it claimed, and `Storage\copy_private()` calls it only for two paths that it handles itself. An S3 Uploads source reaches a custom handler through `S3_Uploads_Handler::open_read()`, sized by `headObject`. Tests replace both core functions with stand-ins, so only a stand-in that loops as core does can show a regression. The unit stub copies the extension rule; `composer test:integration` runs the real wrapper against Moto and is skipped locally unless `HM_PII_REQUIRE_S3=1`.
- 2026-11-27 Checked upstream, don't re-report: S3 Uploads' generated IAM policy has `s3:GetObjectAcl`, `s3:PutObjectAcl` and `s3:ListBucket`; its local-mode wrapper supports locking and rename; EWWW reads and writes S3 Uploads files with `copy()` through the wrapper, which clears the wrapper's stat cache.
- 2026-11-27 `is_attachment_sanitized()` stays strict (flagged = false) on purpose; only the `wp_get_attachment_url` filter relaxes for quarantine-disabled sites. Don't report that divergence.
