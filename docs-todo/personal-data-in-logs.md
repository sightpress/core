# Personal data in errors and logs (H-1.8)

## What it does

SightPress keeps people's details out of error messages, error pages, command output and the log (ADR-0103):

- **The log** (every channel, every level) masks email addresses, phone numbers, IP addresses, values a database
  quotes in its errors, and the values of known personal fields such as `email`, `phone`, `first_name`, `last_name`,
  `ip` and `password`. Names, addresses and other details typed in the request being answered (or given to the
  command being run) are masked word for word. Exceptions are logged with their class, masked message, file and line,
  never with a trace.
- **Error pages** in production say what happened and the error code, never the technical message. With
  `APP_DEBUG=1` the page shows the technical details unmasked; the log stays masked.
- **The command line** shows a failing command's message and its errors (for example a scheduled job that failed)
  with the same masks, unless `APP_DEBUG=1`.

## What operators see

Masks that say what was there: `[email]`, `[phone]`, `[ip]`, `[name]`, `[value]` (a database value), `[secret]`.
For example:

```
app.ERROR: POST /register failed with 500: Doctrine\DBAL\Exception\UniqueConstraintViolationException:
… Duplicate entry '[value]' for key 'users.UNIQ_…'
```

To find the person behind an error, use the time and the path with the admin panel's audit log. A server written as
an IP address is masked too: use host names in settings, or run the command with `APP_DEBUG=1` on a machine you trust.

## For module authors

Log through the `LoggerInterface` core gives you; the masking is automatic. Never write a name into an exception
message or a log message as free text: put it in the context under a known field (`['first_name' => $name]`).

## Code and tests

- `src/Infrastructure/Logging/` (`PersonalData`, `PersonalDataScrubber`, `PersonalDataProcessor`, `LoggerFactory`),
  `src/Http/Error/ErrorHandlingMiddleware.php`, `src/Cli/Console.php`
- `tests/Integration/Infrastructure/PersonalDataInErrorsTest.php`
