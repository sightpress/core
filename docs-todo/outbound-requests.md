# Outbound requests and the SSRF guard (H-1.6, for the H-1.10 security docs)

## What it does

Every request SightPress sends to another server (AI services, SMS providers, IndexNow, storage set-up, anything a
module asks for) goes through one guarded client. It only calls hosts a feature the site uses has declared, and a
third party only on a public address, on port 80 or 443, without following redirects. A refused request says which
host and why, in plain words.

## Who uses it

- **Operators**: nothing to set up. Read "Egress proxies" below if the server sends its traffic through a proxy.
- **Site admins**: an OpenAI-compatible assistant on the organisation's own network needs the tenant setting
  `assistant.allow_private_hosts` (unchanged, ADR-0040).
- **Module authors**: ask for `Symfony\Contracts\HttpClient\HttpClientInterface`; never build a client. Declare every
  host in a processor (ADR-0075). A module's hosts are always a third party's: public addresses, ports 80 and 443.

## Egress proxies (operators)

If the server's environment sets `https_proxy`/`http_proxy`, requests go through that proxy and the proxy chooses
where they connect, so SightPress's check of the address can't hold past it. The proxy must enforce the same rule:

- refuse private (`10/8`, `172.16/12`, `192.168/16`), loopback, link-local (`169.254.0.0/16`, the cloud metadata
  address `169.254.169.254`, and `fd00:ec2::254`), shared (`100.64/10`), unique local (`fc00::/7`), site-local and
  multicast destinations;
- refuse IPv6 addresses that carry one of those IPv4 addresses (`::ffff:…`, NAT64 `64:ff9b::…`) and local-use NAT64
  `64:ff9b:1::/48`;
- resolve each name once per connection and refuse after resolving, not before;
- put the operator's own services (storage, a self-hosted assistant) in `no_proxy`.

A Squid example (`acl to_localnet dst …` + `http_access deny to_localnet`) would help.

## Notes for the docs page

- Plain language, no exploit detail; list the error messages people may see ("The request to … was refused: …").
- Link ADR-0106 for developers.

## Code and tests

- `src/Infrastructure/Http/OutboundHttp.php`, `OutboundAddress.php`, `PublicAddress.php`, `SystemHostResolver.php`,
  `OutboundRequestRefused.php`; `src/Assistant/Http/EndpointGuard.php`
- `tests/Unit/Infrastructure/Http/OutboundRequestGuardTest.php`, `PublicAddressTest.php`, `OneOutboundClientTest.php`
