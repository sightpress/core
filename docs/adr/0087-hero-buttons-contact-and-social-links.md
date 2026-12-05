# 0087 — Hero, buttons in a row, contact details and social links

- Status: Accepted
- Date: 2026-12-01

## Context

BL-5 adds the blocks a home or contact page opens or closes with. Two of them show what the site settings hold, one
can be the page's title, and one uses brands' colours, which core can't choose.

## Decision

- **One `<h1>`.** A `hero` may be the page's title (`heading_is_page_title`). Saving refuses that anywhere but in the
  first block of the page, also inside columns. The page is then drawn with `title_in_content` (theme-interface 0.4)
  and the layout leaves out its own title and lead; Markdown does the same. If a layout shows its title anyway, the
  page is drawn again with the hero's heading as an `<h2>`, so there is never a second `<h1>`. The SEO title stays the
  page's title.
- **Text on a picture.** `hero` in `image_background` always draws the scrim. `ThemeValidator` checks the theme's
  `on-scrim` text on its `scrim` at its opacity over a white and a black picture, the worst two, in every colour mode.
  Without tokens of its own a theme gets white on black at 0.75. The layout is data, not a look, because the accessible
  name of the picture depends on it. In forced colours the picture and the scrim are hidden.
- **Buttons** are shared (`ButtonList`): a list when there is more than one. Two primary buttons stop publishing.
- **`contact_details` and `social_links`** read the site settings when they are drawn, so a change shows everywhere.
  They are services of each site. A change of the profile marks the search index out of date. Opening hours are in the
  block: the settings have none.
- **Icons.** Core ships 26 brand icons from Bootstrap Icons (MIT, licence kept) and a plain one, registered like a
  module's. `resources/icons/social/brands.php` names each colour's source and the day it was checked; a test refuses
  an icon without them.
- **Brand colours stay readable.** Colours are SVG attributes, not inline styles, so the CSP holds and any stylesheet
  rule is stronger. `BlockColours` (theme contract) says on which block backgrounds a colour is below 3:1; those become
  classes, and core's CSS lets the icon take the text colour there, per colour scheme. Module icons work the same.
  Badges draw a white or black glyph, whichever has 4.5:1, on the brand's colour. Publish checks tell the editor.

## Consequences

- The module `block` now needs `theme`.
- The preview page's temporary opening band is gone; its `hero` block replaces it.
