# Area 7 — Assistant, SMS, search, analytics, contact form and mail

- Reviewed: 2026-12-10, H-1.2, core `main` after 0.6.0 (8889268), against
  [ADR-0094](../../adr/0094-threat-model-and-security-review-map.md) area 7.

## What was checked

- The assistant (`Assistant/Task`, `AssistantHttp`): who may use each task (area 3); `AssistantBudget` limits spending
  per site; `InputSchema`, `JsonAnswer` and `PlainText` treat every answer as text unless it goes through the rich-text
  sanitiser; outgoing requests go through `EndpointGuard`, `HostResolver`, `OutboundHttp` and `OutboundHosts`. Prompt
  injection is H-1.7 and the outbound guard H-1.6, which carry those tests.
- SMS: `SmsWebhookHandler` answers 404 when the provider has no webhooks and 403 without a valid signature, needs no
  session, and changes nothing for a request it has already handled; `SmsOptOuts` honours STOP; `SmsBudgetStatus` and
  the `sms_*` rate limits bound what a site can be made to send; `SmsNumberHash` keeps numbers in reports as keyed
  hashes; `PhoneNumbers` normalises numbers. Cost abuse and premium-rate numbers are H-1.4.
- Search (`SearchHandler`, `SiteSearch`): the query is shortened and stripped of control characters, bound as a
  parameter, members-only pages are found only for people signed in, and paging stops at 100 pages; `RateLimiters`
  (`search`). Speed at scale was checked by H-2.5.
- Analytics (`AnalyticsRecorder`, `SearchListener`, `BotClassifier`, `QueryRedactor`): no cookies; IP address and user
  agent only as a daily keyed visitor key, never stored as they are; a search text that looks like an email address, a
  phone number or a long number is not kept; counting happens after the response.
- Contact form (`ContactFormHandler`, `ContactForm`, `ContactMailer`): `FormTokens` are an HMAC over the site, the form
  and the time, refused when there is no secret; the message goes only to the site's own address, with the visitor's
  address as reply-to, never as sender; `RateLimiters` (`contact_form`).
- Mail (`MailSender`, `TransportMailSender`, `RegistrationMailer`, `InvitationMailer`): every header is set through
  `symfony/mime`, which encodes header values, so a line break typed in a form can't start a new header.

## What was found

- One finding in released code, handled privately; described here once its fixed release is out.
- One finding in the assistant's outbound guard, handled privately with H-1.6.
- Hardening notes for the SMS webhook went with the private report.

## Tests added

- None in this pull request: the private findings' tests go with their fixes; prompt injection (H-1.7), the outbound
  guard (H-1.6) and input fuzzing of search and analytics headers (H-1.5) carry this area's other tests.
