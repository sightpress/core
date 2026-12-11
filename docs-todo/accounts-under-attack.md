# Accounts under attack: shared rate limits and trusted proxies (H-1.4)

## What it does

SightPress counts sign-in attempts, codes typed, codes and text messages asked for, and forms sent, and refuses more
than a few in a short time. From `0.7.0` the counts are shared by every app server, and they are kept per account and
per internet address, so neither a botnet with many addresses nor one address trying many accounts gets far. Behind a
load balancer or CDN, SightPress sees each visitor's own address once you list the proxy. ADR-0102.

## Who uses it

- **Visitors and members** see "You have tried too many times. Wait N minutes" after too many tries. A code stops
  working after five wrong tries, even with the right digits after that; they ask for a new one.
- **Site admins** with *Manage text messages* get an email when the site reaches its daily limit of text messages,
  and *Text messages* shows today's count.
- **Operators** set `trusted_proxies`, `sms.daily_cap`, and where counts live (`cache.store`).

## Config reference (`config/tenant.php`)

```php
// The load balancers or CDNs in front of SightPress, by address or range. Only from these are the forwarding
// headers (Forwarded, X-Forwarded-For, -Proto, -Host) believed. Empty by default.
'trusted_proxies' => ['10.0.0.0/8', '2001:db8::/32'],

// Where caches and rate limits live: files (one server), database (each site's database) or redis.
// By default the same as session.store.
'cache' => ['store' => 'database'],

'sms' => [
    // Message parts a site may send each day (UTC); then nothing more until midnight and the site's admins are told.
    // 0 = no daily cap. A site can have its own with `site:sms:set <site> --daily-cap=500`, given with every other
    // option again (the provider, account, sender, region and budget), because the command sets the whole provider.
    'daily_cap' => 200,
],
```

- Without `APP_SECRET`, each server makes its own random key for the counts, so they aren't shared: set `APP_SECRET`
  (shared sign-ins need it anyway).
- **Upgrade note:** if a proxy in front of SightPress ends HTTPS and SightPress used to believe its
  `X-Forwarded-Proto`, list the proxy in `trusted_proxies`, or links and cookies are made for `http://`.
- `bin/sightpress system:check` prints "Rate limits: …" and "Proxies: …", and warns when requests came with
  forwarding headers from a private address that isn't listed.

## The limits

| What | Limit |
|---|---|
| Sign-in tries for one account from one address | 5 in 15 minutes (a right password starts again) |
| Sign-in tries for one account from any address | 10 in 15 minutes |
| Sign-in tries from one address for any account | 30 in 15 minutes |
| Tries of one code | 5, then the code is dead |
| Codes typed from one address | 10 in 15 minutes |
| Codes typed for one email address or number from anywhere | 10 an hour |
| Codes sent to one address | 5 an hour, one a minute |
| Text messages | per number, address, account and site each hour (`sms.limits`), a daily cap and a monthly budget |

An IPv6 address counts by its `/64` network.

## Non-dev how-to

Nothing to do for most sites. If people at one office say they are refused when signing in all at once, check
`system:check` for a proxy warning. If a site's admins get "Text messages stopped for today", look at *Text messages*
in the admin: many codes to numbers nobody knows means someone is abusing a form; the limit protects your bill.
