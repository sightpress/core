# 0106 — Outbound requests: one guarded client, public addresses only, and egress proxies

- Status: Proposed
- Date: 2026-12-09

## Context

ADR-0040 put the assistant's requests behind an SSRF guard (`EndpointGuard`), and ADR-0075 made every outgoing
request go through `OutboundHttp`, which only checked the host against the site's allow-list. The allow-list says
*which* hosts a site may call, not *where* they are: a declared host (a module's processor, the assistant's
OpenAI-compatible base URL, an SMS provider, IndexNow, a storage provisioner) could still resolve to the server's own
network or the cloud metadata address, be written in a form that hides a private address, or be redirected there.
H-1.6 (ADR-0094, area 7) fuzzes every outbound path and closes those gaps in one place.

## Decision

- **One client.** Every outgoing request goes through `OutboundHttp`, the tenant's and the site's
  `HttpClientInterface`. No code builds its own client or opens its own connection: `OneOutboundClientTest` greps
  `src/` for `HttpClient::create`, `new *HttpClient`, Guzzle, PSR-18 adapters, `curl_*`, sockets, `get_headers()`,
  `SoapClient` and the file functions on a URL, and for the AWS SDK's clients. The only places left are the tenant's
  client itself (`CoreServices`), a code sample in the demo pages, and the AWS SDK for the operator's own storage.
- **Read the address as the client does.** `OutboundAddress` parses with Symfony's own parser (base URI,
  international names, backslashes, control characters), so the host that is checked is the host connected to.
  Only `http://` and `https://` with a host; no user name or password in the URL.
- **Third parties vs the operator's own services.** Hosts named by core's own `OutboundHostSource`s (the operator's
  storage, the assistant service the operator set up) are the operator's own and may be on a private network, but
  never on a "bad port" of the WHATWG Fetch Standard. Every other host (any module's) is a third party's: ports 80
  and 443 only, the name must resolve, and every address must be public. The assistant keeps `EndpointGuard` on top,
  with its `assistant.allow_private_hosts` switch.
- **Resolve once, connect to what was checked.** A third party's name is resolved once (`HostResolver`) and the
  request is pinned to the checked address (`resolve`), so DNS rebinding can't swap it. A host that ends in a number
  is an IPv4 address in another form (decimal, octal, hexadecimal, short) and is read as browsers and curl read it.
- **No redirects, no per-request proxy.** `max_redirects` is always 0; a request or `withOptions()` that names a
  `proxy` is refused.
- **What "public" means** (`PublicAddress`, shared by `OutboundHttp` and `EndpointGuard`). The check works on the
  address's bytes (`inet_pton()`), so every spelling is the same address.
  - IPv4: PHP's global range (`FILTER_FLAG_GLOBAL_RANGE`), and not multicast `224.0.0.0/4`.
  - IPv6 that carries an IPv4 address is checked as that IPv4 address: mapped `::ffff:0:0/96`, compatible `::/96`
    (so `::` and `::1` are refused), translated `::ffff:0:0:0/96`, NAT64 `64:ff9b::/96`. NAT64 of a public IPv4
    address stays allowed, so IPv6-only servers can reach IPv4-only providers.
  - Any other IPv6 address must be in global unicast `2000::/3`, not in documentation `3fff::/20`, and global in
    PHP's table (which refuses 6to4 `2002::/16`, `2001::/23` with Teredo, and `2001:db8::/32`). This refuses
    multicast, site-local `fec0::/10`, unique local, link-local, local-use NAT64 `64:ff9b:1::/48`, SRv6 `5f00::/16`
    and discard `100::/64`.
- **Clear errors.** A refusal is an `OutboundRequestRefused` (a transport error, so callers that handle an
  unreachable service handle it too) whose message names the host and the reason in plain words, never what was sent.

### Egress proxies

When the server's environment sets `https_proxy`/`http_proxy` (or `HTTPS_PROXY`), the HTTP client sends requests
through that proxy. `OutboundHttp` still runs every check above on its own resolution of the name, but the proxy
resolves the name again and connects where it likes: the pin doesn't hold past the proxy, so DNS rebinding works
again, and a proxy on the server's network can reach private addresses.

We don't refuse names when a proxy is set (operators who must use one would lose every third party), and we can't
send to the checked IP through a proxy without breaking TLS name checks. So: **an egress proxy is the operator's
enforcement point.** The operator docs say that a proxy used by SightPress must itself refuse private, loopback,
link-local (the metadata address), shared, unique local and multicast destinations, IPv6 forms that carry such an
IPv4 address, and NAT64 to them; and that the operator's own services (storage, a self-hosted assistant) belong in
`no_proxy`. A `system:check` warning for a set proxy can follow if operators need it.

## Consequences

- A module that declares a host on a private network, or on a port other than 80 and 443, can't reach it: only the
  operator's own services may be there.
- A provider that answers only through redirects won't work (as for the assistant since ADR-0040).
- New code that needs HTTP asks for `HttpClientInterface`; the grep test fails on anything else.
- On a server with an egress proxy, the proxy's own policy decides where requests may go.
