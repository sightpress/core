# Quotes, lists, callouts, accordions, questions and answers, dividers and spaces (BL-3)

## What it does

| Block | What it shows | Accessibility |
| --- | --- | --- |
| **Quote** | Someone's words, who said them, their role and a link to the source. Looks: plain, large, card. | Read as a quotation with its caption. A vague source name ("read more") gets a warning. |
| **List** | A bulleted or numbered list (from any number), or a checklist. | A real list, so screen readers say how many items it has. Each item of a checklist says "Done" or "To do". Empty items are refused. |
| **Callout** | A box with information, a tip, a warning or something that went well. | A word and an icon say which; the colour never does on its own. It doesn't interrupt a screen reader. |
| **Accordion** | Parts that open and close under their titles. | Work with the keyboard and without JavaScript; find-in-page opens them. The Markdown version prints everything. |
| **Questions and answers** | Like an accordion, for questions. | Also given to search engines (schema.org `FAQPage`, one per page). |
| **Divider** | A line between two parts of the page. | Read as a separator. |
| **Space** | Empty space: small, medium or large, in the theme's sizes. | Only decoration: nothing is read out. |

## For developers

- Block types `quote`, `list`, `callout`, `accordion`, `faq`, `divider` and `spacer` (block module). See ADR-0086.
- Block schemas may name the values of an `enum` for the editor with `enumLabels`
  (`['enum' => ['info', 'tip'], 'enumLabels' => ['info' => 'Info', 'tip' => 'Tip']]`).
- `SightPress\Core\Block\RichText\BlockRichText`: a block's rich text as Markdown or plain text.
- Default CSS is in `resources/assets/css/blocks.css`: `.block-quote`, `.block-list--checklist`, `.block-callout--<kind>`,
  `.block-accordion__item`, `.block-divider`, `.block-spacer--<size>`.

## Still to write in the docs

- Reference: the fields of each block. How-to (non-developers): which block to use for what.
