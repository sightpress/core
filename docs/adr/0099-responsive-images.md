# 0099 — Responsive images

- Status: Proposed
- Date: 2026-12-07

## Context

Pictures are most of a page's weight and its most common Largest Contentful Paint (LCP). Before `0.7.0` the image,
gallery and hero blocks already listed every smaller copy in `srcset` and wrote `width` and `height`, but every
picture outside a hero was lazy-loaded, so a picture near the top of a page (the LCP) waited for layout before it
was fetched, and every hero loaded at once with `fetchpriority="high"`, also one far down a page. The `sizes` values
were guesses (`60rem` for a column that is 50rem wide in the default theme). Themes wrote their own `<img>` tags by
hand, and the admin's media library thumbnails had no size. `blocks.md` §1.1 asks for the hero picture to be eager,
high priority and never lazy, because it opens the page. H-2.6 asks for every picture a block or theme renders to
get `srcset` and `sizes`, `width` and `height`, lazy loading below the first block and high priority for the page's
main picture, with no Lighthouse warning about image size, offscreen images or a lazy LCP, and a layout shift (CLS)
under 0.1 on every page type.

## Decision

### Copies and formats

- **Widths stay as they are.** M-1 already makes copies 320, 640, 960, 1280 and 1920 pixels wide (each one narrower
  than the original), more than the three the plan asks for at least, so no width is added and no existing file
  needs new copies.
- **No `<picture>` with WebP or AVIF yet.** The pipeline makes copies in the uploaded format only (a WebP upload gets
  WebP copies). A `<picture>` element is only worth writing once there are copies in a second format, which needs a
  WebP copy of every JPEG and PNG, its storage, purge and migration (M-1, M-6) and a `system:check` line that says
  whether the image library can write WebP. That is left for later, AVIF after it; Lighthouse's "modern formats"
  advice is not part of this task's checks.

### When a picture loads

`SiteBlockContext` learns where on the page a picture is: `DefaultBlockRenderer` renders each of the page's own
blocks through `SiteBlockContext::rendering()`, which keeps the block's position and width choice (blocks inside
columns keep those of their columns block). `imageLoading()` then gives an `ImageLoading`:

| Picture | Loading | Attributes |
| --- | --- | --- |
| The page's first picture, in one of its first four blocks | `Priority` | `loading="eager" fetchpriority="high"` |
| A hero's picture in the first four blocks, after the main one | `Eager` | `loading="eager" decoding="async"` |
| Any other picture, also a hero's further down | `Lazy` | `loading="lazy" decoding="async"` |
| Outside the page renderer (a block rendered on its own) | hero `Priority`, else `Lazy` | |

- **The first four blocks, not the first block.** A page often opens with a heading, a paragraph and another heading
  before its first picture (the demo page with every kind of block does), and that picture is then the LCP on a
  desktop screen. With "first block only" Lighthouse reported it as a lazy-loaded LCP. Four is a fixed guess at what
  fits on the first screen; there is no layout on the server to measure.
- **Only one picture gets `fetchpriority="high"`**, the first one: a gallery in the first block doesn't ask for all
  its pictures first.
- **A hero further down is lazy.** `blocks.md` §1.1 says "never lazy" because a hero opens a page; on the demo page
  two heroes sit far below the first screen, and loading them at once is what Lighthouse's offscreen-images check
  warns about. A hero near the top keeps the rule.
- A picture that can't be shown (a draft, a missing file) doesn't use up the main place.

### How wide a picture is shown (`sizes`)

`ImageBlock::sizes()` gives upper bounds from the block's width choice, tuned to the default theme (text column
50rem, page up to 72rem):

| Block width | Picture | `sizes` |
| --- | --- | --- |
| default or `content` | whole block | `(max-width: 52rem) 100vw, 50rem` |
| `wide` | whole block | `(max-width: 74rem) 100vw, 72rem` |
| `full` | whole block | `100vw` |
| default or `content` | beside a hero's text | `(max-width: 40rem) 100vw, (max-width: 52rem) 50vw, 20rem` |
| `wide` | beside a hero's text | `(max-width: 40rem) 100vw, (max-width: 74rem) 50vw, 36rem` |
| `full` | beside a hero's text | `(max-width: 40rem) 100vw, 50vw` |
| any | gallery picture | `(max-width: 40rem) 100vw, 16rem` |

A hero's picture beside its text in the text column is shown at most about 24rem wide; between the 320 and the
640-pixel copy, browsers take the larger, which Lighthouse reported as oversized. Its `sizes` says 20rem, so the
320-pixel copy is taken: at most a fifth smaller than shown (Lighthouse's "appropriate resolution" check allows a
quarter) and less than half the bytes. Pictures inside columns use their columns block's width, an upper bound.

### One way to write an `<img>`: `image_attributes()`

`Template\ImageAttributes::html()` writes the attributes in one order: `src`, `srcset` and `sizes` (only with
copies), `width` and `height` (only both, both positive), `alt` (when given) and the loading attributes. The image,
gallery and hero blocks use it, and so do themes through a **core** Twig function (no `theme-interface` change, so
no theme-interface release this stage):

```twig
<img class="logo" {{ image_attributes(branding_logo, {loading: 'eager'}) }}>
```

`image` is a mapping with `url` (or `src`) and optionally `width`, `height`, `srcset` and `alt`; the options are
`loading` (`lazy` by default, `eager`, `priority`), `sizes` (default `100vw`) and `alt`. A picture without an address
or a wrong option is an error, so a theme author sees it in the preview. `theme-default` and `theme-template` write
the uploaded logo with it (`eager`, never `priority`: the logo is small and the page's main picture comes first).
The admin uses it for avatars (people list lazy, the person's heading eager) and the media library, whose
thumbnails now have a size (CSS keeps their 4:3 box with `height: auto`).

### The header doesn't move

Lighthouse measured a layout shift of 0.10 to 0.13 on desktop on every page with a submenu: the default theme's
script closes submenus after the page has drawn. Both themes now close them in CSS while scripting is on
(`@media (scripting: enabled)`) and keep the room for the button the script adds, until the script has run; without
scripting every level stays open as before. The fix is in the themes and released before core's checks rely on it.

### Checks

- Unit: `PictureLoadingGoldenTest`, a golden table of block × position (image, hero beside and behind its text,
  gallery, image in columns; first block, fourth, fifth, after another picture; default, wide and full width) → the
  `sizes` and loading attributes, plus `ImageAttributesTest` and the Twig function in `TemplatingTest`.
- Playwright (`tests/A11y/images.spec.ts`, demo copy `images`): on eight page types, in Lighthouse's mobile and desktop
  settings, Lighthouse 13 finds no lazy or unprioritised LCP picture (`lcp-discovery-insight`), no picture larger
  than shown (`image-delivery-insight`) or too small (`image-size-responsive`), none without a size and a CLS under
  0.1. Lighthouse 13 dropped its offscreen-images audit, so the spec checks the same rule itself: no picture that
  isn't lazy may lie mostly (75 %) below the first screen plus 200 px. The full Lighthouse budgets are H-2.7.

## Consequences

- The page's main picture is fetched first and early; pictures further down cost nothing until the reader scrolls.
- Themes have one documented way to write a picture; a theme that uses `image_attributes()` needs core `0.7` or
  later (the theme's release follows core's).
- Themes with a much wider or narrower text column than 50rem get `sizes` that are only upper bounds.
- "The first four blocks" can be wrong both ways: a long first paragraph pushes the picture off the first screen
  (it then loads at once although it needn't), and a page whose LCP picture is the fifth block gets it lazily.
- WebP and AVIF copies, and a `<link rel="preload">` for the main picture, are left for later; fonts, scripts and
  asset headers are H-2.8.
