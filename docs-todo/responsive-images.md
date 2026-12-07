# Responsive images (H-2.6)

## What it does

Every picture SightPress shows on a site is the right size for the screen and never makes the page jump. The browser
gets each picture's smaller copies (320 to 1920 pixels wide) and picks the smallest one that is sharp enough; every
picture has its width and height, so its place is kept while it loads. The page's main picture (its first picture,
if it is near the top) loads first; pictures further down only load when the reader scrolls near them. Nobody has to
set anything.

Who it is for: everyone who reads a site (faster pages, less data on a phone, no jumping text for people who use
zoom or a screen magnifier); theme authors (one Twig function for their own pictures).

## For theme authors

- `image_attributes(image, options)` writes the attributes of an `<img>`:

  ```twig
  <img class="logo" {{ image_attributes(branding_logo, {loading: 'eager'}) }}>
  ```

  - `image`: a mapping with `url` (or `src`) and optionally `width`, `height`, `srcset`, `alt`;
  - `loading`: `lazy` (default) for pictures further down, `eager` for a logo or a picture near the top, `priority`
    only for the page's main picture (one per page);
  - `sizes`: how wide the picture is shown, when it has a `srcset` (default `100vw`);
  - `alt`: replaces the picture's own alt text (`''` for decoration).

  A picture without an address, or a wrong option, is an error, so it shows up in `composer preview`.
- Content blocks already write their own pictures this way; a theme only writes the pictures of its templates
  (the logo in the default theme). Needs SightPress core 0.7 or later.
- `sizes` of the blocks assume a text column about 50rem wide and a page up to 72rem (the default theme). A theme
  with very different widths still works: the values are upper bounds.
- Don't close or open things with a script after the page has drawn without keeping their room (the default theme
  closes its submenus in CSS while scripting is on, `@media (scripting: enabled)`): that is a layout shift.

## What blocks do

| Picture | Loads |
| --- | --- |
| The page's first picture, in one of its first four blocks | at once and first (`fetchpriority="high"`) |
| A hero's picture in the first four blocks | at once |
| Every other picture, also a hero's further down | when the reader scrolls near it |

## For developers

- `src/Template/ImageAttributes.php`, `src/Template/ImageLoading.php`, the Twig function in
  `src/Template/TemplateExtension.php`; `SiteBlockContext::rendering()`, `imageLoading()` and `blockWidth()`;
  `ImageBlock::img()` and `ImageBlock::sizes()`. ADR-0099.
- Tests: `tests/Unit/Block/PictureLoadingGoldenTest.php` (golden table), `tests/Unit/Template/ImageAttributesTest.php`,
  `tests/A11y/images.spec.ts` (Lighthouse on the demo site, mobile and desktop).
- Not yet: WebP/AVIF copies with `<picture>`, a `<link rel="preload">` for the main picture.

## Still to write in the docs

- Theme authors' guide (H-2.10): `image_attributes()` with the table above, `sizes` for custom layouts.
- Reference: the Twig functions page gets `image_attributes()`.
- How-to (non-developers, `keep-your-site-fast.md`): put the main picture near the top; one large picture first is
  better than a gallery first.
