# Hero, buttons in a row, contact details and social links (BL-5)

## What it does

| Block | What it shows | Accessibility |
| --- | --- | --- |
| **Hero** | A large heading, a short lead, up to two buttons, and a picture beside the text or behind it. | Its heading can be the title of the page (only in the first block), and is then the page's only level 1 heading. A picture behind the text is always darkened enough; editors can't turn that off. A picture beside the text needs alt text. No moving backgrounds. |
| **Buttons in a row** | Two or three buttons. | A list. Only one can be primary. Vague texts ("read more") get a warning. |
| **Contact details** | The name, address, phone number and email address from the site settings, and opening hours. | Links to call and to write. Change the settings once, and every page follows. |
| **Links to social networks** | The profiles in the site settings, with icons: in the text colour, in brand colours or as badges. | Text always names each link, shown or only for screen readers. A brand colour that is hard to see takes the text colour. |

## For developers

- Block types `hero`, `button_group`, `contact_details` and `social_links` (block module). See ADR-0087.
- Themes: `title_in_content` in page layouts, and optionally `scrim`, `on-scrim` and `hero.scrim-opacity` in
  `theme.json`. `theme:validate` checks the text on the scrim over any picture.
- Modules add icons with `addIcon()`; a link's host picks its icon. Colours are checked against the theme.
- `resources/icons/social/brands.php`: check every colour once a year, and change its `checked` date.

## Still to write in the docs

- Reference: the fields of each block. How-to (non-developers): make a home page that opens with a hero; show your
  contact details and social networks.
