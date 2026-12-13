# Upgrading SightPress

What to do when you move to a new version, newest first. Always back up each site's database and `config/` first,
then run `bin/sightpress site:migrate` before the web servers take requests again.

## To 0.7.1

Run `bin/sightpress site:migrate --all` again, even if 0.7.0 already did: it now also gives each site the permissions
a release adds. On a site upgraded to 0.7.0, admins couldn't open *Site settings → Performance* because the admin role
never got `cache.manage`. Permissions an admin took away from a role stay away.

## To 0.7.0

Run `bin/sightpress site:migrate --all` after `composer update`: it adds the page cache and rate-limit tables and
rebuilds the search indexes. Upgrade from 0.6.2 or later, or at least know that 0.6.1 and 0.6.2 were security fixes
([GHSA-5728-ghf2-mrqx](https://github.com/sightpress/core/security/advisories/GHSA-5728-ghf2-mrqx),
[GHSA-qh5q-h46x-4pvf](https://github.com/sightpress/core/security/advisories/GHSA-qh5q-h46x-4pvf)); 0.7.0 has both.

### Public pages come from a page cache

Anonymous visitors get public pages from a cache that is purged the moment anything they show changes, so nothing has
to be cleared by hand (`site:cache:clear` and *Site settings → Performance* can still do it). A new optional section
`cache` in `config/tenant.php` sets it: `enabled` (default `true`), `store` (follows `session.store`; with more than
one web server use `database` or `redis`), `ttl` (default 3600 seconds) and `shared_max_age` (what a CDN may keep,
default 0). Leave it out to keep the defaults.

- **Modules:** a module's routes are not cached until the route opts in with `cacheable: true` (module-interface
  0.7). Modules written for 0.6 keep working and are rendered on every request, as before.
- Signed-in people never get a cached page.

### Page editors are on

Besides the block view, a page can be written as one document in Markdown, HTML or text only. The three editors are
on after the update; an admin turns them off under *Site settings → Page editors*. Every page keeps its blocks.

### Composer may refuse a vulnerable package

The skeleton requires `roave/security-advisories` (`dev-latest`) as a development dependency, so `composer update`
refuses to install a package version with a known advisory. Wait for a fixed release or update the package that needs
it; `composer audit` lists the advisories.

### Rate limits are shared by every web server, and proxies must be listed

Rate limits (sign-in tries, codes, forms, text messages) were counted in files on each web server. They now follow
`cache.store`, which follows `session.store`: each site's database by default (a new `rate_limit` table), Redis, or
files on one server. Two web servers no longer double a limit.

- Run `bin/sightpress site:migrate`: it adds the `rate_limit` table to every site. Counts start again once.
- Set `APP_SECRET` (shared sign-ins need it already): without it each server keys its counts differently.
- **Behind a load balancer, reverse proxy or CDN**, list it in `config/tenant.php`:
  `'trusted_proxies' => ['10.0.0.0/8']` (addresses or ranges). Only from those are `Forwarded` and `X-Forwarded-For`,
  `-Proto` and `-Host` believed. Without it every visitor seems to come from the proxy (they share one limit), and a
  proxy that ends HTTPS makes SightPress build `http://` addresses and cookies. `bin/sightpress system:check` warns
  when requests came through a proxy that isn't listed.
- Text messages have a daily cap per site (`sms.daily_cap`, 200 message parts by default; 0 = none;
  a site's own with `site:sms:set`, given every option again, because it sets the whole provider each time). When a site reaches it, nothing more is sent until midnight UTC and the people
  who manage text messages get an email.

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

### Personal data is deleted after the time the site keeps it

`bin/sightpress schedule:run` now deletes, once a day, personal data older than each site keeps it: audit log entries
(24 months), accounts never confirmed (7 days), invitations (30 days), used and expired 6-digit codes (1 day), the
record of text messages sent (90 days) and of the AI assistant's use (13 months). Site admins choose other times on
*Settings → Privacy*.

- Nothing is deleted that is younger than these times, so the first run only removes what was already older.
- To change the defaults and the limits for every site, set `'privacy' => ['retention' => […]]` in
  `config/tenant.php`. A wrong value stops SightPress at start with a message.
- `bin/sightpress site:privacy:purge <site>` does it at once and prints the counts.

### Dates and numbers follow the reader's language

Dates, times, month and weekday names and numbers are written the way the language of the page (on the public site) or
the person's admin language (in the admin, their emails and text messages) writes them. Money always shows its own
currency's format. Nothing to set.

- Themes can use the new Twig filters `format_date`, `format_time`, `format_datetime`, `format_number`, `format_money`
  and the functions `month_name()` and `weekday_name()`; `user_date` and `user_datetime` still work.

### A site in one language shows nothing about languages

A site with one language no longer shows a language switcher, `hreflang` links, or translation screens in the admin.
Its stored translations of a removed language are kept, hidden, and come back when the language is added again.
Addresses of a removed language (`/pt-pt/…`) now redirect (301) to the same page in the site's language while the
translation is kept, instead of answering "not found".

- Themes: show the language switcher only when `languages` isn't empty (`site.multilingual` says the same).
  `theme:validate` checks it.

### Thirteen new kinds of block, and details in text

Quote, List, Callout, Accordion, Questions and answers, Divider, Space, Hero, Buttons in a row, Contact details, Links to
social networks, Code and Table, and details such as `{{ site.phone }}` in text. Nothing to do: existing pages don't
change. The demo content (`site:create --with-demo-content`) shows them all on `/every-block`.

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
