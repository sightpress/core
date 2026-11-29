# Personal data inventory and outgoing requests (GD-1)

**What:** every feature of SightPress says what personal data it keeps, why, for how long and what happens to it when
someone is erased, and which outside services (processors) it sends data to. *Your data*, *Download your data*,
*Delete your account*, the generated Privacy Policy and the record of processing (GD-3 … GD-5) are built from this.
And the site calls no outside service that isn't declared: a fresh site sends nothing to anyone apart from its email.

**Who:** module developers (they declare their data), operators (they see which hosts a site may call), site owners
(they will read the result in *Settings → Privacy*, GD-2/GD-5). This page isn't legal advice.

**What core keeps** (data set key → what): `site.sessions` sign-in sessions; `user.account` accounts and profiles;
`user.avatar` profile pictures; `user.phone` mobile number and text choices; `rbac.roles` roles;
`auth.remember` "Keep me signed in" devices; `auth.codes` 6-digit codes (hashes only); `auth.throttle` attempt limits
(keyed hashes only, end within a day); `people.invitations` invitations; `audit.log` audit log; `sms.log` texts sent;
`assistant.usage` AI assistant usage (counts, never prompts); `media.uploads` who added files and unfinished uploads;
`page.authors` who wrote pages; `feature.changes` who turned features on or off. Analytics, search and contact form
messages keep none (the inventory says why).

**Processors** (declared only while configured): the mail server (`MAILER_DSN`, when it is someone else's), Amazon S3,
Cloudflare R2 or another S3 service and the CDN (site storage), Twilio (SMS), Anthropic, OpenAI, Mistral or
an OpenAI-compatible service (assistant), IndexNow (only while on, in production).

**Outgoing requests:** every request goes through one client that refuses a host no declared processor (or the
operator's own storage or AI server) uses, before anything is sent, and never follows redirects. The error says
"The request to <host> was refused: no service the site uses declares this address." Tenant-wide, only
`api.cloudflare.com` (for `site:storage:provision`) is allowed. The mailer and the AWS SDK don't use this client.

**For module developers** (module-interface 0.6): `$registrar->privacy()->addProvider(MyData::class)` for each data set
(`describe()` must not use the provider's services), `addCookie()`, `addProcessors(MySource::class)` returning a
`ProcessorDeclaration` only while your feature is set up (its `hosts` are what your module may call), and
`#[PersonalData('my_module.data_set')]` on entity fields that hold personal data.

**Checks:** `composer check` runs `tools/privacy-check.php`: it fails on a `#[PersonalData]` field no provider
describes, an entity column that looks like a person (`user_id`, `*_by`, `email`, `phone`) without the attribute,
and a module whose migrations add such a column without a provider.

**Rate limits:** the limiter cache now keeps a keyed hash (from `APP_SECRET`) of each key, never an email address or
IP address. Existing limits start again from zero after the upgrade.

**Provider facts, checked against the providers' own pages on 2026-11-29** (check again before each feature release; `ZZ`
next to named countries means "and other countries"; on its own, "not known"):

| Provider | Who | Where | Source |
|---|---|---|---|
| Anthropic | Anthropic Ireland, Limited for customers in the UK, EEA and Switzerland; otherwise Anthropic, PBC | stored in the US, processed in the US, Europe, Asia and Australia | anthropic.com/legal/commercial-terms, privacy.claude.com (article 7996890) |
| OpenAI | OpenAI Ireland Ltd. for the EEA and Switzerland; OpenAI OpCo, LLC elsewhere, **including the UK** | US and many other countries | openai.com/policies/services-agreement, /sub-processor-list |
| Mistral AI | a French company, Paris | EEA by default (its own France, Microsoft Sweden and Norway), temporary transfers outside it possible | help.mistral.ai (article 347629), trust.mistral.ai/subprocessors |
| Twilio | Twilio Ireland Limited for the UK, EEA and Switzerland; otherwise Twilio Inc. in most countries | US unless a region is chosen (the site's client doesn't choose one) | twilio.com/en-us/legal/tos, twilio.com/docs/global-infrastructure |
| Amazon S3 | depends on the account's country | the bucket's region | AWS Regions page, all 34 regions |
| Cloudflare R2 | Cloudflare, Inc. | only the `eu` and `us` jurisdictions are guaranteed; location hints aren't | developers.cloudflare.com/r2/reference/data-location |
| IndexNow | shared with every search engine that takes part | no country stated | indexnow.org/faq, /terms (terms of service, with a short privacy section; not a privacy notice) |

The Anthropic, OpenAI, AWS and Cloudflare privacy notices say they don't cover what a customer sends through the service;
the data processing agreement does. The policy (GD-5) should call the link "their privacy notice" and nothing more.

**How transfers are protected** (`safeguards`, from each provider's data processing agreement, checked 2026-11-29).
The mail server, the CDN, OpenAI-compatible services and other S3 services have none: the operator chose them.
IndexNow has none: it gets no personal data.

| Provider | Safeguards | Source | Limits |
|---|---|---|---|
| Anthropic | EU standard contractual clauses (SCCs), UK and Swiss addenda | anthropic.com/legal/data-processing-addendum | part of the commercial terms |
| OpenAI | SCCs or adequacy; SCCs with the UK addendum for the UK | openai.com/policies/data-processing-addendum | no separate Swiss addendum |
| Mistral AI | SCCs or adequacy | legal.mistral.ai/terms/data-processing-addendum, section 8 | names neither the UK nor Switzerland |
| Twilio | Data Privacy Framework (UK extension, Swiss-US), binding corporate rules, SCCs, UK IDTA | twilio.com/en-us/legal/data-protection-addendum, schedule 3 | facts accepted by Pedro on 2026-11-29; schedule 3 could be read only as a summary |
| Amazon S3 | SCCs, UK and Swiss addenda; also certified to the Data Privacy Framework | aws.amazon.com/service-terms 1.14.4, /compliance/eu-us-data-privacy-framework | search extracts of AWS pages; the agreement's PDF wasn't readable |
| Cloudflare R2 | Data Privacy Framework (UK extension, Swiss-US), or SCCs with the UK addendum and Swiss changes | cloudflare.com/cloudflare-customer-dpa, section 6 | the self-serve terms include it only for the personal data their section 6.1 names |

**Vonage is removed** (2026-11-29). Before upgrading, a site that uses it needs another provider: `site:sms:set` (or the
tenant's `sms.provider`). Until then it sends no texts, so phone sign-in and two-step confirmation codes don't arrive.
