# Details in text: placeholders (BL-6)

## What it does

Write `{{ site.phone }}` in a text, and it shows the site's phone number wherever it is. Change the setting once, and
every page follows.

| Detail | What it shows |
| --- | --- |
| `{{ site.name }}`, `{{ site.legal_name }}`, `{{ site.description }}`, `{{ site.email }}`, `{{ site.phone }}`, `{{ site.address }}`, `{{ site.url }}` | What the site settings say. |
| `{{ year }}` | The year it is. |
| `{{ page.title }}`, `{{ page.updated }}` | The page's title, and the day it last changed. |
| `{{ user.first_name }}`, `{{ user.display_name }}` | The name of the person reading, only on pages for members only. |

- **Insert detail** is a button after each text field. Enter or the down arrow opens its menu, arrow keys and letters
  move, Escape closes it. What each detail says now is shown under the field. The whole list is on the page too.
- **Fallback:** `{{ site.phone | "call us" }}` shows *call us* while there is no phone number.
- **In links:** `mailto:{{ site.email }}`, `tel:{{ site.phone }}`.
- A name that doesn't exist is refused when you save. Publishing warns about details that will show nothing.
- **Names of readers stay private.** Pages for everyone show the fallback. They are never in the Markdown version,
  search engines, the site's search, or anything kept by a browser or a proxy.
- Code is never changed, also inside the Text block.

## For developers

- See ADR-0089, and ADR-0078 for modules (`$registrar->placeholders()->add()`).
- `SightPress\Core\Block\Contract\TextDetails` fills in texts outside blocks; `PlaceholderPage` is the page they are
  filled in for. Give it a `viewerId` only for HTML that nobody else can get.

## Still to write in the docs

- How-to (non-developers): keep details up to date everywhere. In the docs the syntax goes in a code block, with a note.
