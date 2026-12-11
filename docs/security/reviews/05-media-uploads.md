# Area 5 — Media and uploads

- Reviewed: 2026-12-10, H-1.2, core `main` after 0.6.0 (8889268), against
  [ADR-0094](../../adr/0094-threat-model-and-security-review-map.md) area 5. Includes the stage-5 code (captions and
  transcripts, chunked and direct uploads) and the responsive images of 0.7.0.

## What was checked

- Classic upload (`MediaUploader`): the type comes from the file's content (`MediaTypes`, an allow-list with no SVG and
  no HTML), not from its name or the browser's `Content-Type`; `FileName` makes the stored name from a slug and keeps
  the original name only as text, without control or format characters; `ImageProcessor` re-encodes pictures;
  `UploadAllowance`, `MediaLimits`, `SiteMediaLimits`, `TenantMediaLimits` and `UploadLimits` apply the size limits, and
  `RequestOverflowMiddleware` answers a body that is too large.
- tus (`TusUploadHandler`, `ChunkedUploads`, `UploadSessions`) and direct-to-cloud (`DirectUploadHandler`,
  `DirectUploads`, `BucketUploads`, `DirectUploadAfterResponse`): sessions are found by id **and** owner; the finished
  file is checked like a classic upload before it becomes a media item; `UploadCleanupJob` removes what is left;
  `RateLimiters` limits parts (`upload_part`).
- Serving (`MediaFileHandler`): unpublished files only for people who may manage media (`MediaAccess`) or with a valid
  signature; private answers are never cached; `X-Content-Type-Options: nosniff`; `Content-Disposition` uses the stored
  name and an encoded original name, `attachment` for documents.
- `ByteRange`: only one range, suffix and open ranges, a range past the end answers 416, very large numbers can't wrap
  around.
- `MediaUrlSigner`: an HMAC over the site, the file's key, the width and the expiry, with the site's id in its key, so a
  signed address works only for that file, size and site, and only until it expires.
- Captions and transcripts (`WebVtt`, `MediaCaptionsHandler`): each file is checked line by line (header, UTF-8, real
  cue timings) and refused when wrong, and served from the site itself.
- Branding (`BrandingFileHandler`, `SvgCleaner`): a logo may be SVG, cleaned of scripts and outside references, and
  served with a policy that runs nothing.
- Media import (`SiteMediaImportCommand`) is operator-only (area 3) and goes through the same checks as an upload.
- `ImageAttributes` (responsive images, new in 0.7.0) escapes every address it writes.

## What was found

- No new finding in this area. Who may change a file's details is part of area 3 (one finding there, handled privately).
- A note on the direct-to-cloud cleanup went to H-1.3.

## Tests added

- None in this pull request: upload fuzzing (classic, tus and direct-to-cloud, with nginx and MinIO) is H-1.3, which
  carries the tests for this area.
