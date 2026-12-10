# 0104 — Upload fuzz tests

- Status: Proposed
- Date: 2026-12-09

## Context

Area 5 of the security review map (ADR-0094) lists three ways a file reaches the library: the classic form
(`MediaUploader`), tus for large files through the server (`ChunkedUploads`, ADR-0054) and direct-to-cloud, where the
browser sends parts straight to the bucket with signed addresses (`DirectUploads`, `BucketUploads`, ADR-0055). Each
has unit tests for its rules and integration tests for its happy path, but nothing sent them what an attacker would:
offsets and lengths that make no sense, header injection, forged or replayed signed addresses, forged ETags,
polyglots, files that unpack to something huge, and file names with folders, NUL and direction marks. H-1.3 asks for
those as integration tests with fixed cases and a seeded random generator, run on every pull request and for longer
once a week.

## Decision

### What every case checks

The tests send requests through the whole kernel to a real site (`tests/Support/UploadFuzzSite.php`): two
contributors who upload (one owns the upload, the other tries to use it), a member and a visitor who isn't signed
in. After each hostile request the helper checks the acceptance rules:

1. **No server error**: never a 5xx, and nothing at `ERROR` or above in the log.
2. **A refusal a person can read**: the page the answer names (`X-Media-Location` or the JSON `location`), or the error
   page itself, holds a sentence that starts with a capital letter, ends with punctuation and has no developer words
   (`exception`, `null`, `SQLSTATE`, a file and line …). Bare protocol answers (a `HEAD`, a tus header or JSON no
   browser sends, `{"error":"bad request"}`) are allowed without one, because the upload script never shows them: it
   sends the file through the form instead or says it is trying again, both in plain words.
3. **Nothing written outside the upload temp path or the site's storage**: every file in the project that is new or
   changed is under `var/uploads/<site>/`, `sites/<site>/` or the app's own caches, logs, sessions and database, and
   the system's temporary folder holds nothing new. For direct uploads, every object in the bucket is under the site's
   prefix.
4. **No stored file someone else can reach**: no new file is published; the member and the visitor get 404 for each
   one; the owner gets it with `nosniff`, a `sandbox` CSP and a type that never runs in a browser (no HTML, SVG, XML
   or script); in the bucket, no object can be read or listed without a signature.

Case-specific checks come on top: a refused tus part leaves the part file exactly as long as the session says; the
stored name of an accepted file always ends with its real type's extension and its original name has no control or
direction characters and is at most 255 characters; a stored picture holds no `<script`, `<?php`, `<html` or ZIP
signature (it was drawn again).

### The cases

- **tus** (`TusUploadFuzzTest`): wrong, negative and non-numeric `Upload-Offset`; oversized, negative and non-numeric
  `Upload-Length`; `Upload-Metadata` with CRLF and header injection, NUL, right-to-left override, folders, invalid
  UTF-8, 300 KB values, a thousand pairs and values that aren't base64; a part past the declared length; a lying
  `Content-Length`; bad checksums; two parts at the same time (a locked part file) and two for the same offset; another
  person's upload id through tus and the direct address; an upload that ended, was refused or was cancelled, patched
  again.
- **Direct** (`DirectUploadFuzzTest`, MinIO): a signed address used for another part number, another upload, another
  key, a key outside the site, the published folder, a longer lifetime, a wrong signature, or another method; an
  expired address; an address replayed while the upload is open (it replaces that part only, and the old ETag no
  longer completes) and after it ended or was cancelled; `complete` with forged, swapped and missing ETags and with
  parts missing, too large or too short; a part far over the announced size (S3 can't sign a size, so it is never
  joined); hostile `start` and `urls` bodies; another person's upload id; content whose real type isn't allowed
  (deleted from the bucket, reason shown).
- **Classic** (`ClassicUploadFuzzTest`): double extensions (`.php.jpg`, `.jpg.php`), `.htaccess` and `.user.ini`;
  polyglots (JPEG + HTML, HTML in a JPEG comment, PNG + PHP, GIF + ZIP, PDF with HTML, HTML with a PDF header later);
  SVG with script, an outside picture or an outside entity, and SVG named `.png` or `.txt`; types that lie (HTML as
  `.jpg`, `.txt`, `.csv`, a program as `.pdf`, a picture as `.pdf`); damaged pictures; captions with HTML;
  decompression bombs: PNG headers that claim 30000 × 30000 or 1 × 100 000 000 pixels, a 20 MB ZIP of zeros, a ZIP
  in a ZIP, a ZIP with a path out, a 20 MB Word file; file names with folders, NUL, right-to-left override and mark,
  byte order mark, line breaks, invalid UTF-8, device names, HTML and 5,000 characters; every PHP upload error code;
  no file and an empty file; someone without media rights.

Nothing SightPress stores is ever unpacked: ZIP and Office files are kept as they are and served as downloads, so a
ZIP bomb only costs its own size. Pictures are the only files decoded, and they are measured before they are drawn.

### The random cases and the seed

`tests/Support/Fuzz.php` gives each run one seed, random unless `SIGHTPRESS_FUZZ_SEED` names one, and each random case
its own generator (`Mt19937`, seeded from the run's seed and the case number). The data provider puts the seed in the
data set's name (`random case 7 (SIGHTPRESS_FUZZ_SEED=…)`), so PHPUnit prints it with any failure, and the same case
runs again alone with that seed and `--filter`. `SIGHTPRESS_FUZZ_ITERATIONS` sets how many random cases each test
makes (8 for tus, 6 direct, 12 classic by default). The generator builds hostile file names (folders, NUL, line
breaks, direction marks, double extensions, invalid UTF-8, very long), header values (negative, huge, hexadecimal,
exponent, fractions, padded, CRLF) and contents (good files, pages, SVG, PDF and MP4 starts, random bytes, PNG
headers that claim any size), then mixes requests by the owner and by someone else.

### When they run

The tests are in the `integration` suite and the `fuzz` group, so they run in CI and the DB matrix on every pull
request (about two minutes). `.github/workflows/fuzz.yml` runs the group weekly (Sunday 04:41 UTC) and on demand with
300 random cases per test against MinIO; it picks a seed (or takes one as an input) and writes it, with the command
that repeats the run, to the job summary.

### Through nginx and MinIO

The kernel tests don't see what nginx does to headers and bodies. The tus and direct cases were also sent once through
the skeleton's compose (nginx, PHP-FPM with the `.env` limits, MinIO with a network alias), from a client on the same
network, with real parallel `PATCH`es and the same checks; how, and what it found, is recorded in the pull request.
nginx ends a header at a line break, so a CRLF in `Upload-Metadata` becomes a second header and never reaches PHP
inside the value; a bare CR or NUL is refused with 400 before PHP. That is why the kernel tests drop line breaks from
header values too.

## Consequences

- A new upload path, or a new rule on an existing one, adds its hostile cases to these tests, and any new check goes
  into `UploadFuzzSite` so every case gets it.
- The weekly run's failures name a seed: fix the cause, then add the case that failed as a fixed case.
- Real AWS S3 and Cloudflare R2 are not run here (only MinIO); the signed-address cases still have to run once against
  a real bucket at each provider, by hand.
- MinIO answers a bucket's CORS preflight for any origin, unlike a real bucket, so the direct tests don't check CORS.
