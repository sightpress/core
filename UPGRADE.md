# Upgrading SightPress

What to do when you move to a new version, newest first. Always back up each site's database and `config/` first,
then run `bin/sightpress site:migrate` before the web servers take requests again.

## To 0.6.0

### Sign-ins are kept in each site's database

Sessions (who is signed in, form tokens, messages for the next page) used to be files on the web server. They are now
kept in each site's database by default, so a site behind several web servers keeps people signed in whichever server
answers.

- Run `bin/sightpress site:migrate`: it adds the `session` table to every site.
- Everyone is signed out once, when the new version starts: the database doesn't know the old file sessions. They
  sign in again as usual; nothing else is lost.
- To keep the files (one web server only), set `'session' => ['store' => 'files']` in `config/tenant.php`.
- To use Redis instead, install PHP's redis extension, set `SESSION_REDIS_DSN` (for example `redis://redis:6379`) and
  `'session' => ['store' => 'redis']`. `bin/sightpress system:check` says whether the server answers.
- Changing `session.store` later signs everyone out once in the same way.
- `bin/sightpress schedule:run` (once a minute) now also removes ended sessions from the database or the folder.

### Themes may not load anything from another server

`theme:validate` and applying a theme now refuse a theme whose CSS, templates, SVG files or `theme.json` load something
from another server: `@import` or `url()` of a remote file (web fonts, say), remote scripts, stylesheets, images or
frames. The site's Content Security Policy already blocked them. A theme that is in use stays in use, but can't be
applied again until it is fixed.

- Run `bin/sightpress theme:validate` on your own themes. Each message names the file and the line.
- Put the fonts, images and scripts in the theme's `assets/` folder and use those copies.

### The contact form has a signed token instead of a cookie

Showing a page with a contact form no longer starts a session. Nothing to do, unless a theme or a script of your own
draws or sends the contact form: it must send the hidden field `form_token` (not `csrf_name` and `csrf_value`). A contact
form that was open in a browser during the upgrade answers "This form has expired"; reloading the page fixes it. Pages
with a contact form are sent with `Cache-Control: private, no-cache`.

### Consent is kept, and forms say what they are for

`bin/sightpress site:migrate` adds the `consent_record` table and copies the consents to text messages people gave
before, with the text version "before 0.6.0".

- Forms that ask for personal data now have a short notice linked to the Privacy Policy. It is the Privacy page the site
  was made with; choose another on *Settings → Privacy*.
- A theme with a form of its own in place of core's should add `{{ f.notice(form, …) }}` and
  `{{ f.submit(…, f.notice_id(form)) }}`.

### People can delete their account

- `bin/sightpress site:migrate` adds the `erasure_log` table. `bin/sightpress schedule:run` (once a minute) erases accounts
  whose waiting time has ended.
- The waiting time is 7 days. Set `'privacy' => ['erasure_grace_days' => 14]` in `config/tenant.php` for another (0 to 30).
- Recommended: set `PRIVACY_ERASURE_KEY` (at least 32 random characters) in the environment and keep it with the backups'
  keys. Without it the key comes from `APP_SECRET`, and a new `APP_SECRET` makes the list of deleted accounts unreadable
  (`system:check` says so).
- After restoring a backup, run `bin/sightpress site:privacy:reapply-erasures <site>` for every site.

### The Privacy Policy is made from what the site keeps

Nothing changes on existing pages. Until someone checks it, the dashboard says that the Privacy Policy needs a review.

- Set the country on *Settings → Privacy → Who is responsible* (it is first guessed from the time zone).
- *Settings → Privacy → Review the Privacy Policy* shows the new text. Put it in the page's history, compare it and open it
  in the editor, or say that the page is right.
- `bin/sightpress site:privacy:report <site>` prints the record of processing.

### Vonage is no longer a text message provider

Core ships Twilio only; a module can add another provider. A site, or the tenant's `sms.provider`, still set to `vonage`
sends no texts, so phone sign-in codes and two-step confirmation codes sent by text don't arrive.

- Before you upgrade, set up another provider: `bin/sightpress site:sms:set <site> --provider=twilio …` for each site,
  or `sms.provider` in `config/tenant.php` and its key in `SMS_API_KEY`.

### Translations are one file per language and one per region

Interface text is kept in a file per language with every text (`messages.pt.xlf`) and a file per region with only what
differs there (`messages.pt-BR.xlf`). People choose a region, so "Spanish" is now "Spanish of Spain".

- Run `bin/sightpress site:migrate`: people who had chosen Spanish (`es`) move to `es-ES`, with the same texts. Sites
  written in `es` keep their language and their addresses.
- Modules with translations work as they are. To take part in the new layout, rename `acme.en-GB.xlf` to `acme.en.xlf`
  (and `acme.pt-PT.xlf` to `acme.pt.xlf`, and so on), change its `trgLang` to match, and add an empty file for each
  region you support. `vendor/bin/sightpress-translations translations:check` checks them.
- Code that read `messages.en-GB.xlf` or `messages.pt-PT.xlf` from core finds the texts in `messages.en.xlf` and
  `messages.pt.xlf`.
