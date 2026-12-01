# The generated Privacy Policy and the record of processing (GD-5)

**What:** SightPress writes a Privacy Policy from what the site really keeps and who gets it, says when the page no longer
matches, and keeps a record of processing. It isn't legal advice, and it can't know what you do outside the site.

**Who is responsible:** *Settings → Privacy*: the country (it decides the supervisory authority), a data protection officer
and representatives in the UK and the EU, if you need them. The owner's name and contact details are in *Site settings*.

**New sites** get the policy as their Privacy page, in every language of the site.

**When something changes** (a feature or a provider on or off, how long something is kept, a lawful basis, the owner's
details) the dashboard says "The Privacy Policy needs a review" to people with `settings.manage`, with what changed. The page
never changes by itself.

**Reviewing:** *Settings → Privacy → Review the Privacy Policy* (`settings.manage` or `privacy.manage`) shows what changed and
the text of now. *Put the text below in the page's history* adds it as a version nobody else sees; compare it, then *Open
this version in the editor* and save it there. Or *I have checked the page: it is right*. Saving the page doesn't clear the
warning: say that you have checked it.

**Record of processing:** *Settings → Privacy → Record of processing* (`privacy.manage`): tables, a CSV file, and the lawful
basis of each kind of data (a suggestion until you choose). `site:privacy:report <site> [--format=text|csv|json]`.

**For developers:** everything comes from `privacy()` declarations. ADR-0085.

**Code and tests:** `src/Privacy/Policy/`, `src/Page/Contract/ProposedText.php`, `tests/Unit/Privacy/Policy/PolicyTest.php`.
