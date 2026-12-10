# 0103 — No personal data in errors and logs

- Status: Proposed
- Date: 2026-12-08

## Context

Error messages travel further than the screen they were meant for: into the log file or `php://stderr`, into the
output of `schedule:run` that cron or the scheduler's container keeps, into a support ticket. The threat model
(ADR-0094, area 9) asked for personal data in every error path to be checked (H-1.8). Before this decision, an
exception's message went to the log as it was: a MySQL or PostgreSQL unique constraint quotes the email address it
refused, an HTTP client error quotes the whole address it called (query string included), a mail server quotes the
recipient, and a failing command or scheduled job printed its exception's message on the terminal.

## Decision

- **One processor on every logger.** `LoggerFactory` builds every channel with `PersonalDataProcessor`, which runs
  before the message's `{placeholders}` are filled in. It masks, in the message, the context and the extra values:
  email addresses (also written `%40`), phone numbers (international, or 10 or 11 digits starting with 0), IPv4 and
  IPv6 addresses, the values database servers quote (`Duplicate entry '…'`, `Key (email)=(…)`,
  `invalid input syntax …: "…"`), and the value of any known personal field whatever it holds (`email`, `phone`,
  `first_name`, `last_name`, `full_name`, `display_name`, `ip`, `password` …, `PersonalData::FIELDS`). Each mask says
  what was there: `[email]`, `[phone]`, `[ip]`, `[name]`, `[value]`, `[secret]`.
- **Exceptions are logged without a trace.** An exception in the context becomes its class, masked message, code,
  file and line, and the same for the exceptions that caused it. A trace can hold the arguments of every call.
- **What came with the request is masked word for word.** A name can't be recognised by a pattern, so
  `ErrorHandlingMiddleware` tells the tenant's one `PersonalDataScrubber` the client's IP address and what the query
  and form hold in known personal fields (and `name`); every log line written while the request is answered masks
  those values too. A command does the same with its options and arguments of known personal fields.
- **Exceptions people read keep two messages.** `TranslatableText` exceptions (and `WorkflowException`,
  `SmsRefused`) keep the `Message` with its values for the screen (`text()`), and give `getMessage()`, which logs and
  the command line use, with known personal fields and patterns masked.
- **Error pages.** In production an error page never shows an exception's message (unchanged). In debug mode the
  page's *Technical details* show everything, unmasked: debug mode is for a developer's own machine. The log is
  masked in both modes.
- **Command line.** The console (`Console`) logs a command that fails with an exception or a PHP error (not a
  mistake in how it was typed), and shows the message masked unless the tenant runs in debug mode. Errors a command
  writes (`CommandOutput::error()`, which `schedule:run` uses for failing jobs) are masked the same way. Normal output
  (`line()`) is unchanged: a command that creates an account may say whose account it created.
- **Rule for code.** Never put a person's name in an exception message or a log message as free text: put it in the
  context under a known field (`['first_name' => …]`), where it is masked.

## Consequences

- Operators see `[email]` where an address was. To find the account, they use the time, the path and the admin
  panel's audit log. A server written as an IP address (a Redis host in `system:check`, a refused outbound host) is
  masked too; use host names, or run the command with `APP_DEBUG=1` on a machine you trust.
- Masking is eager: a version written like `1.2.3.4` or a ten-digit number starting with 0 is masked as well.
- `tests/Integration/Infrastructure/PersonalDataInErrorsTest.php` sends a canary email address, phone number, name
  and IP address through every error path, in production and debug mode. New error paths should be added there.
