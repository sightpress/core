# Upload fuzz tests (H-1.3)

What it does: every change to core sends the three ways of uploading a file (the form, tus for large files, and
direct to the bucket) the files and requests an attacker would: wrong offsets and sizes, forged and replayed signed
addresses, forged ETags, files whose type lies, polyglots, files that unpack to something huge, and file names with
folders or hidden characters. Each answer must be a plain refusal or a harmless stored file, never a server error,
nothing written outside the upload folder or the site's storage, and nothing another person can open.

Who uses it: core developers (CI). Operators and editors don't set anything up.

Developers:

- Run them: `composer test:integration -- --group fuzz`. The direct-to-cloud cases need MinIO
  (`SIGHTPRESS_TEST_S3_ENDPOINT`, `SIGHTPRESS_TEST_S3_KEY`, `SIGHTPRESS_TEST_S3_SECRET`) and are skipped without it.
- A failing random case names its seed: run it again with `SIGHTPRESS_FUZZ_SEED=<seed>` and `--filter`. Set
  `SIGHTPRESS_FUZZ_ITERATIONS` for more random cases.
- The longer run: the *Upload fuzz* workflow, weekly and by hand (seed and number of cases as inputs); its seed is in
  the job summary.
- A new upload path or rule adds its hostile cases, and any new check goes into `UploadFuzzSite`.

Code and tests: `tests/Integration/Media/Fuzz/`, `tests/Support/UploadFuzzSite.php`, `tests/Support/Fuzz.php`,
`.github/workflows/fuzz.yml`, ADR-0104.
