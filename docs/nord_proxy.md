# NordVPN HTTPS proxy

An HTTPS proxy is an HTTP proxy wrapped in TLS. The client opens a TLS session to the proxy, then speaks ordinary HTTP proxy commands inside that session: `CONNECT` for a TCP tunnel, or an absolute-form request (`GET http://host/path`) for plain HTTP. The browser or HTTP client keeps using the HTTP proxy protocol. The hop from the client to Nord is TLS. An HTTPS origin then starts a second TLS session inside the tunnel, to the website, and Nord forwards those bytes. A plain HTTP request inside the same tunnel is readable by the proxy.

This is the service Nord labels `proxy_ssl` / "HTTP Proxy (SSL)" in its server API. It is the transport in Nord's browser extension. It is a per-application proxy. It is a different product from the NordVPN app, from OpenVPN, and from NordLynx.

This is the whole guide, for any client: the credential, the endpoint and its certificate, the wire protocol, how to choose a server, working examples in curl, Python, PHP and Chrome, the failure table, and how to rebuild the tables below. A single browser or a single script on a laptop needs nothing more than the endpoint, the credential and `https://` as the proxy scheme: the ordinary HTTP and SOCKS5 proxy settings work with no special handling.

The part that is not public is the shape that survives volume, in "The one rule" and "The session limiter", together with the network mapping tables. Nord publishes the raw server list, but it publishes nothing that relates a server to the network behind it: which prefixes are announced by which ASN, which of those are registered to a different operator than the one announcing them, and which network pairs a given country actually exits through. That organisation is derived here, from the public data, and it is what makes a server choice verifiable instead of a guess.

Those two things are why this document exists rather than a one-line note: what Nord meters and how to stay inside it, and which network you are really talking to when you pin a host.

## Terms

- **Server / exit**: one Nord host at one address. This is the unit the limiter counts.
- **Announcing ASN**: the BGP origin that advertises the station prefix.
- **Registered operator**: the organisation that holds the address registration for that prefix. It can differ from the announcing ASN.
- **Hostname**: the DNS name in configuration. It can resolve to more than one address over time, so a hostname is not by itself a pinned server.
- **Transport**: SOCKS5 or the HTTPS proxy. The same credential works on both.
- **Path / route**: one ordered configuration entry. A path may name one host or a short failover list.
- **Connection**: one TCP + TLS + proxy-login session. This is what the limiter meters.
- **Request**: one origin HTTP request. Many requests can share one connection.

## The one rule: behave like one phone

A phone running the Nord app or the browser extension holds one server, keeps its connections open, reuses them for every request, and answers the proxy's login challenge on the connections it already has. It does not choose a new server per request, does not open a fresh authenticated session per request, and does not react to a refused login by trying the same login on ten more servers.

The shape is measurable: measured on `uk2561.proxy.nordvpn.com:89` and `stockholm.se.socks.nordhold.net:1080` with curl's own `CURLINFO_NUM_CONNECTS` counter. Six requests to one origin, one process:

| client shape | new connections | requests served |
|---|---|---|
| six separate curl invocations | 6 | 6 |
| one handle, created once and reused for every request | **1** | 6 |

The second row is a phone. A curl handle is a device session: it is minted with one authenticated login and then carries request after request on its warm connection. Creating a handle per request spends a login per request. Holding several handles open at once is several device sessions on one credential — against the account's device cap and its login budget at the same time. So the rule is not "pool the handles": it is **one handle per process, held for the whole workload, and unset, set to null and destroyed completely (close, drop every reference) before its replacement is minted**. Two handles never coexist. Measured on the one-handle shape: 300 sequential requests across four hosts created 4 connections in total — one per origin served, cached by the handle and reused on return.

Build every client that way:

1. **Pin one server.** Choose a server once, verify it (see Choosing a server), write it into configuration, and start every workload on it. Keep a short ordered failover list behind it for genuine failures. Do not re-choose, re-sort, or re-randomize per request or per call.

   The chosen *server* is an address, not a hostname. Nord hostnames are DNS records with short TTLs and can resolve to different addresses over time. Resolve the hostname once, verify the exit through a tunnel, then pin that IPv4 for the whole workload (`CURLOPT_RESOLVE` in PHP; use an equivalent resolver override or a hosts-file entry in other clients). Keep the hostname in an HTTPS proxy URL for SNI and certificate verification; for SOCKS5 the address is enough. Re-resolve only on deliberate rotation.
2. **One login, many requests: one handle.** Create the handle once — one `curl_init()` easy handle in PHP curl, one session object in Python, one agent in other clients — and run every request through it in turn. The handle caches each origin's tunnel and reuses it when the workload returns to that origin, so the credential logs in once per origin tunnel, not once per request. Never create a handle per request, per origin, or per wave, and never hold a second handle beside the first: a handle is a device session, and handles held open at once are devices held open at once. Do not parallelize with `curl_multi` and an easy handle per transfer: that holds several handles open at once — several device sessions — whatever the multiplexing settings say. Where the origin and the library support HTTP/2, request streams ride the one connection the handle already holds; streams are not handles and never justify minting another one. In PHP curl the proven volume shape is sequential transfers on the one easy handle (`curl_reset()` between requests keeps the live connections and the connection cache).

   A handle only lives as long as the process that owns it. A request-per-process runtime such as PHP-FPM or CGI starts each request with no handle and no connection cache; a handle built inside one request is one login per request when the client makes many small calls. See “PHP and stateless web runtimes”. The handle count is one — never sized to the wave, never raised to buy throughput.
3. **One handle serves every origin in turn.** A sequential handle carries all origins: each origin's tunnel is cached by the handle and reused when it returns to that origin (measured: 300 sequential requests across four hosts created 4 connections total, zero failures). Simultaneous origin tunnels are what cost — five origins at once under a multiplexing transport opened five connections and all five succeeded; ten at once returned nine 200s plus one origin 403. On a 10-logins-per-10-minutes account, simultaneous origins are logins the budget cannot afford. Keep the number of origins in flight modest and fixed — the shape that survives a 10-logins-per-10-minutes account is one sequential handle serving origins in turn, each origin's tunnel cached by the handle and reused on return — and never let it be a function of how much work is waiting: every tunnel held open at once is a login against that budget. When the exit sheds or the handle dies, unset it, set it to null and destroy it completely — close it and drop every reference — before minting the replacement on the next exit; two handles never coexist.
4. **No dwell between waves — bursts on one connection are free, new tunnels are what is counted.** The measured 18-wide bursts back to back on one connection ran 0.82 s, 0.75 s, 0.80 s, 0.81 s with no failures, so a paced 0.2 s gap is not what keeps this transport healthy. What keeps it healthy is that the connection is reused and the wave width is bounded in the caller. Start narrow and raise only on measured success. Warning, measured live: 100-wide waves over one warm tunnel got the exit shed (empty 202s on every request) inside tens of minutes while narrow waves sustained the same workload for days — same tunnel, same login count. Two different meters run at once. The login budget counts *new tunnels* — 10 per 10 minutes per credential on the measured NordVPN account — and bursts riding one live connection spend none of it. The origin separately paces *request rate* per exit, so burst width stays a measured, bounded choice in the caller; it is answered per provider by measurement, never by how much the tunnel can carry.
5. **Fail over once, in order.** One attempt per host, one pass per path, no repeats and no backoff. Giving up requires every configured path to have failed once.

   A path that lists two ports or two hosts is two servers. A refused login on the first must not be retried on the second; that is a replay of the same refused credential, not failover.
6. **Treat a refused login as a stop signal, not a routing problem.** See the auth-refusal rule below.
7. **Walk on from a failed path, never on a timer.** The default walk advances its persisted cursor past a failure and continues in order; shed notes are not retained and never suppress the walk. There is no cooldown window and no parked state: a request that cannot be served fails as that request, fast, and the next request continues on the next candidate.

Everything else in this document — ports, certificates, wire protocol, server eligibility — is in service of those seven points. A client that follows the protocol sections and ignores this section will work in a single test and fail under load.

One transport fact shapes all of this: on the HTTPS proxy a TLS session carries exactly one CONNECT tunnel. Writing a second CONNECT on the same session returns `400 Bad Request` and then nothing (`uk2561`). So "connection reuse" on the HTTPS proxy means reusing a *tunnel* for many requests to the same origin. A single sequential handle still serves many origins over time — each origin's tunnel is cached by the handle and reused when the handle returns to that origin — but do not hold several origins' tunnels open at once: every simultaneous tunnel is a login the account meters (10 per 10 minutes). Do not try to multiplex several origins down one CONNECT.

## The session limiter (why the one rule exists)

The proxy runs its own per-credential session accounting. Responses carry `trailer: session_*` headers, and the official extension maps them to named limits: `session_limit_reached`, `session_rate_limit_reached`, and `session_connection_limit_reached`. When one trips, the user-facing error borrows the words "Too many connections or device limit reached … 10 devices …".

Both account limits are real and both bind. The proxy's session accounting meters the service credential — how many authenticated sessions it opens per window (10 logins per 10 minutes on the measured account), how fast, and how many it holds at once — and the account's 10-device cap bounds the total across every device and process sharing the account, the owner's own phone included. A tunnel held open anywhere spends from both. The working shape spends from neither, most of the time: one handle, pounded steadily, destroyed before its replacement is minted.

| Client behaviour | Effect on the limiter |
|---|---|
| Counting only in-flight requests while keeping idle tunnels | Warm sockets remain authenticated sessions; a request cap does not bound open connections |
| One pinned server, reused connections, capped width | Minimal session churn; the working shape |
| Fresh authenticated session per request | Rate and count climb with request volume |
| Spreading one workload across many servers at once | Many distinct server sessions on one credential; reads as credential sharing |
| One hostname that resolves to several addresses | New connections can land on different servers; pin the verified address |
| Retrying a refused login across the failover list | Hammers a throttled credential; prolongs the throttle |
| Same credential used from a second source address | Reads as sharing even when each client is well-behaved |
| Splitting work across several credentials to dodge the limit | More credentials throttled; the workload's shape is unchanged |

Separate the two failure classes. A 407 or SOCKS5 username/password rejection is Nord refusing the credential: the request that hit it fails, no client-side credential rest or breaker is recorded, and the walk continues on the next request. An origin `403`, empty `202`, or `429` is the target blocking or throttling the exit address: it is provider evidence, not a Nord auth failure, and must not send the client looking for another Nord host.

The thresholds on the measured account are concrete: 10 logins per 10 minutes per credential, 10 concurrent devices per account. Design as if every new authenticated session costs budget and every reused connection is free, because that is how the working clients behave. Keep one credential on one source address and one pinned server at a time: the same service credential used from a second host or a second public address can look like credential sharing even when each client is individually well-behaved.

If the client exposes response trailers, read the `session_*` headers on every response. Any `session_limit_reached`, `session_rate_limit_reached`, or `session_connection_limit_reached` is the same fact as a 407: that login was refused because the window is spent. It fails the request that hit it and changes nothing else — no queue, no parked request, no sleep. The window slides on its own; the fix is architectural (one handle, pounded steadily, destroyed before its replacement is minted), never a client-side wait. Do not wait for the user-facing "device limit" wording.

A full download of `https://api.nordvpn.com/v1/servers?limit=0` is 6,887 servers, 6,736 of them advertising `proxy_ssl`.

Nord does not publish the port. The port and the hostname that matches the certificate come from live connections. The country tables are the API classification in the choosing section. Live exits for the hosts in the examples match that classification. Nord's setup pages do not list this port.

## Credentials

Use the Nord **service credentials**, the generated username and password for manual setup.

1. Open the Nord Account dashboard and select NordVPN.
2. Under Advanced Settings, open **Set up NordVPN manually**.
3. Open the **Service credentials** tab.
4. Verify the account email with the code Nord sends.
5. Copy the service username and the service password.

Nord's manual-setup page issues that username and password separately from the Nord Account email and the account password. A wrong password on a standard server returns HTTP 407. Dedicated IP servers return HTTP 407 to these same service credentials. No login opens the proxy on a Dedicated IP server.

Store them in the environment, for example `NORDVPN_PROXY_USERNAME` and `NORDVPN_PROXY_PASSWORD`. Leave them out of shell history, command lines, and logs. A program that reads them should drop them from its own environment afterward, so they do not remain visible in `ps e`.

On a shared host the web SAPI may not receive the shell environment. A configuration file outside the document root is equivalent. If the file must live inside the document root, make it `600` and back it with an authoritative deny rule for the exact name and every backup name; keep all `config.php.bak-*`, `.old`, and `.orig` files outside the web root. Never log the credential, and rotate the service password after any exposure.

Official steps: [How to find your service credentials](https://support.nordvpn.com/hc/en-us/articles/19685514639633-How-to-find-your-service-credentials-for-manual-NordVPN-setup).

## Where to connect

| Piece | Value |
|---|---|
| Host | `{id}.proxy.nordvpn.com` |
| Port | `89` unfiltered. `90` is the CyberSec-filter listener (Threat Protection Lite): same certificate, same login. Mapping from the official extension's source: port = cybersec ? 90 : 89, default on. |
| TLS | TLS 1.3. Cipher observed: `TLS_AES_128_GCM_SHA256`. No ALPN negotiated when `http/1.1` was offered. |
| Certificate | CN `*.proxy.nordvpn.com`. SAN `*.proxy.nordvpn.com`, `proxy.nordvpn.com`. |
| Issuer | Sectigo Public Server Authentication CA DV R36, chaining to a public root (USERTrust). The default trust store verifies it. |
| Auth | HTTP Basic, header `Proxy-Authorization` |
| Username | The service username, sent as-is. There is no `-country-` suffix. The country is whichever server you dialed. |

`{id}` is the Nord hostname label, such as `ng13` or `uk2561`. Take it from the API field `hostname`. Build the proxy host by replacing the suffix `.nordvpn.com` with `.proxy.nordvpn.com`:

```
ng13.nordvpn.com       ->  ng13.proxy.nordvpn.com
uk2561.proxy.nordvpn.com stays uk2561.proxy.nordvpn.com
```

The United Kingdom's ISO code is `GB`. Its hostnames use the prefix `uk` (`uk2561.nordvpn.com`). Every other country uses a prefix equal to the lowercase ISO code. Construct the name from `hostname`. Do not invent it from the country code (Double VPN, Onion, and SOCKS hosts use other names; none of them offers `proxy_ssl`).

The wildcard certificate matches one label under `proxy.nordvpn.com` only. On `ng13`, `uk2561`, `ca2287`, and `gh4`, `{id}.nordvpn.com` and `{id}.proxy.nordvpn.com` have the same A record, and port 89 on the bare name presents the proxy certificate. A client that checks the name then fails with a hostname mismatch (`openssl` verify code 62, curl exit before any HTTP status). SNI and the check name are `{id}.proxy.nordvpn.com`.

### Ports on `ng13`

`ng13.proxy.nordvpn.com` resolves to `187.40.243.89`.

| Port | What happened |
|---|---|
| 89 | TLS verifies. Service credentials, `CONNECT`, HTTP 200. Exit seen by ipinfo: `187.40.243.91`, Lagos, `NG`. |
| 90 | Same certificate, same credentials, HTTP 200. Exit: `187.40.243.95`, Lagos, `NG`. This is the CyberSec-filter listener. |
| 443 | Different certificate: CN `ng13.nordvpn.com`, issuer `O=NordVPN, CN=NordVPN CA12`. That is the certificate on the VPN services of this host, not the public Sectigo certificate of the HTTPS proxy. |
| 80 | TLS handshake ends with EOF. |
| 89, cleartext `CONNECT` | The server closes. There is no HTTP response. |

The DNS address and the exit address are different numbers. `ng13` resolves to `187.40.243.89` while exits are `187.40.243.107`, `187.40.243.91`, and `187.40.243.95`, all Lagos. `uk2561` resolves to `103.214.46.50` while the exit through the proxy is `103.214.46.52`. `ca2287` resolves to `187.13.223.129` while the exit is `187.13.223.140`. Geolocate a request made through the proxy. A records can change; pin the verified address for the workload rather than trusting a name indefinitely.

The API lists two SSL proxy technologies on these servers:

| id | identifier | name |
|---|---|---|
| 21 | `proxy_ssl` | HTTP Proxy (SSL) |
| 23 | `proxy_ssl_cybersec` | HTTP CyberSec Proxy (SSL) |

Both are present on 6,723 of the 6,736 HTTPS proxy servers. Port 89 is the unfiltered listener and the port in the examples below; port 90 is the CyberSec filter (malware and phishing blocking). The official browser extension's source selects `cybersec ? 90 : 89` and ships Threat Protection Lite on, so the extension's default is 90. Both accept the same login and exit in the same city. Use 89 for unfiltered data traffic, 90 for CyberSec-filtered traffic.

Port 89 and port 90 are separate listeners with separate exit addresses. Treat them as two servers, not as one server with a fallback port. Listing both under one path means a failure can mint a second authenticated session on a different exit. For data/API traffic, use 89; put 90 in the failover list only if its filtering is acceptable. Never retry a refused login on the other port.

The technology catalog lists the cleartext names `proxy` (HTTP Proxy, id 9) and `proxy_cybersec` (HTTP CyberSec Proxy, id 19), and 11 servers advertise them (ch517-524, bg95, bg96, de1666) alongside `proxy_ssl`. Those rows are stale metadata, not a usable endpoint: port 80 on `ch517.nordvpn.com` answers nothing (curl exit with no status). Do not build against a cleartext proxy because a server object mentions one. Nord's notice is [NordVPN is removing its HTTP proxies](https://nordvpn.com/blog/removing-http-proxies/) (Malcolm Higgins); the reasons given are abuse of the open proxies, and a preference for the browser extension, which encrypts the hop to Nord. The notice does not mention port 89, the `proxy_ssl` technology, or `{id}.proxy.nordvpn.com`.

## Wire protocol

Open TCP to `{id}.proxy.nordvpn.com:89`, then TLS with the hostname set for verification. Inside that TLS session the bytes are HTTP/1.1. The proxy replies `HTTP/1.1 200 Connection Established` and from then on the TLS application data is a raw byte pipe to the origin.

`CONNECT` for any TCP target, which is what HTTPS needs:

```
CONNECT example.com:443 HTTP/1.1
Host: example.com:443
Proxy-Authorization: Basic BASE64
Proxy-Connection: close

```

`BASE64` is the standard Base64 of the UTF-8 string `username:password`, with no line breaks. The blank line ends the header.

A 200 status means the tunnel is up. Further bytes, in both directions, are copied unchanged. For HTTPS the next bytes are a second TLS handshake, addressed to the origin. That inner handshake is not a second connection to Nord. It is application data on the TLS session you already have with the proxy.

Plain HTTP can be sent as an absolute-form request on the same TLS session, with the same `Proxy-Authorization` header:

```
GET http://example.com/ HTTP/1.1
Host: example.com
Proxy-Authorization: Basic BASE64
Connection: close

```

HTTP 407 means the proxy rejected the login. A wrong password produces that. A Dedicated IP server produces that for these service credentials as well. A virtual-location server returns 200 and then exits in some other country. Ghana and Kenya do that.

Anything that can open TLS and write those bytes can use the proxy. The curl and Python sections below are the same exchange.

## Choosing a server

The public API needs no API key.

Countries, including numeric ids:

```
https://api.nordvpn.com/v1/servers/countries
```

Each row has `id`, `name`, and `code` (ISO 3166-1 alpha-2). Nigeria is id `159`, code `NG`. The United Kingdom is code `GB`.

Nord's recommended servers for that country:

```
https://api.nordvpn.com/v1/servers/recommendations?filters[country_id]=159&filters[servers_technologies][identifier]=proxy_ssl&limit=20
```

Every HTTPS proxy in that country (`limit=0` means no cap; this is a large JSON document):

```
https://api.nordvpn.com/v1/servers?filters[country_id]=159&filters[servers_technologies][identifier]=proxy_ssl&limit=0
```

The whole fleet, about 27 MB:

```
https://api.nordvpn.com/v1/servers?limit=0
```

Technology and group catalogs:

```
https://api.nordvpn.com/v1/technologies
https://api.nordvpn.com/v1/servers/groups
```

### Fields that matter

On each server object:

- `hostname`. Rewrite to `{id}.proxy.nordvpn.com` before connecting.
- `status`. Require `online`.
- `load`. Integer 0–100. Prefer a lower load. Sort the list by `load` before choosing. The recommendations URL is only a shorter list.
- `technologies[]`. Require an entry with `identifier` `proxy_ssl`. The human name is `HTTP Proxy (SSL)`.
- `groups[]`. Require title `Standard VPN servers` (`identifier` `legacy_standard`, group id 11). Reject title `Dedicated IP` (`identifier` `legacy_dedicated_ip`, group id 9).
- `specifications[]`. Reject a server that has `identifier` `virtual_location`. On the Ghana and Kenya servers the object was:

```json
{
  "id": 115,
  "title": "Virtual Location",
  "identifier": "virtual_location",
  "values": [{ "id": 3223, "value": "true" }]
}
```

- `locations[0].country.code`, `.name`, and `.city.name`. This is the country and city Nord prints on the server. Treat it as the exit country when `virtual_location` is absent, then confirm with an exit lookup. The examples show the exits seen on the wire.

A server is eligible when all of the following hold:

1. `proxy_ssl` is in `technologies`.
2. `status` is `online`.
3. A group title is `Standard VPN servers`.
4. No group title is `Dedicated IP`.
5. No specification identifier is `virtual_location`.

Choosing is a one-time act, not a per-request one. Sort eligible hosts by `load`, take the first few as candidates, and test each through a real tunnel: after `CONNECT`, fetch `https://ipinfo.io/json` and read `country`. The first candidate whose exit country is the country you asked for becomes the pinned server — write that host into configuration and start every workload on it. Keep the other verified candidates behind it, in order, as the failover list, and stop there. ipinfo reports `GB` for the United Kingdom, matching the API's `code` and matching the ISO code, including for `ukNNNN` hostnames. ipinfo and ipwho.is can disagree on the operator field because they read different data: ipinfo reads the ASN/ISP, ipwho.is reads the registered organisation. For `187.13.210.157`, ASN data shows AS137409/GSL while ipwho.is shows PacketHub United States. Both are correct; record both the ASN and the registered org when you pin an exit.

The pinned server is the hostname plus the address verified at adoption. Resolve the hostname, verify the exit, and write both into configuration; re-resolve only on deliberate rotation. Verify candidates one at a time and spaced. Testing several candidates in parallel is a fan-out, not selection.

After pinning, do not consult the API, the load figures, or the recommendations endpoint to start work. Re-run this selection only when deliberately rotating: the pinned server is retired, its exit has moved, or real traffic has shed it repeatedly. A small fixed set of live-tested hosts, changed rarely and on purpose, is the goal; a fresh choice per call recreates the credential-sharing shape the session limiter punishes.

## Building a client

Build the transport once and reuse it for the whole workload. The checklist below is the phone shape expressed as configuration; every item exists because its opposite trips the session limiter.

1. **One handle per workload, owned by one process.** Create exactly one handle for the process — one curl easy handle, one HTTP session object, one proxy agent — dialing the one pinned exit, and route every request through it in turn. Destroying and recreating the handle per request or per wave mints a fresh authenticated session every time. A handle lives inside one process: forked workers do not share it — eight forked workers are eight handles and eight device sessions, no matter how well each one is written. Either run the fetch in a single process, fetch in the parent before forking, or front the workers with a local relay that owns the one handle. The handle count is one, never sized to the wave: throughput comes from riding the warm connection, not from holding more handles. When the exit rotates, unset the old handle, set it to null and destroy it completely before minting the replacement — two handles never exist at once.
2. **One path at a time.** Send a bulk call's whole request set out on a single path. If that call fails, retry the whole call on the next path in configured order. Do not spread one call's requests across servers round-robin: that is many simultaneous server sessions on one credential by construction.
3. **Bounded origins, sequential on the one handle, generous timeouts.** Cap the number of distinct origins in flight at a configured constant regardless of queue size, and run requests in turn on the one handle: additional origins cost only their first tunnel, which the handle then caches and reuses on return (measured: 300 sequential requests across four hosts, 4 connections total). Where the origin speaks HTTP/2, the client's request streams ride that same one connection; they never justify a second handle. A wider set of origins does not finish a throttled workload sooner; it trips the limiter and finishes nothing. Pair the width with per-request timeouts that let slow-but-healthy requests finish: 30 seconds minimum for bulk calls, 60 seconds for the default, 20 seconds for the proxy connect. A short timeout is a churn amplifier — it turns slow answers into failures, failures into retries, and retries into fresh authenticated sessions, which is exactly the traffic the limiter counts.
4. **One attempt per host.** No repeats, no backoff loops, no replaying the pending set host-by-host on a refusal. A failure fails that host and moves on; giving up requires every configured path to have failed once.
5. **Evidence after total failure.** Record each path's outcome as consumer evidence if you want it; the library's default walk keeps only its persisted cursor and never suppresses a candidate on a note. A later success clears any consumer mark. The record can live in a small state file shared across processes, so separate invocations share the evidence. Use an atomic read-modify-write lock. A 407/SOCKS refusal is recorded nowhere: it fails that request only - no credential-wide record, no rest window, no fail-fast state.
6. **Probe the pinned path only.** A health check is one cheap request (one `ipinfo.io/json` style lookup) against the pinned server, at low frequency. Probe each unique pinned path once, not once per upstream group; cache the result for 30–60 seconds rather than opening a tunnel on every liveness ping. Stop the check on `proxy_auth`; do not probe the next group with the same refused credential. Never scan the whole server list as a health check: probing twenty servers mints twenty authenticated sessions and manufactures the very throttle the check is trying to measure. Failover candidates are verified once, when they are adopted — not on every cycle. Proxy health is not upstream health: an exit can answer `ipinfo` and still return origin `403`, `202`, or `429` for the target you care about. Probe the target separately when that distinction matters.
7. **Explicit proxy type.** Set the proxy type from the URL scheme (`socks5h`, `socks5`, `https`, `http`) in code. Do not let a library guess from the hostname: a guessed type can silently become a local-DNS cleartext attempt, which fails differently and is hard to diagnose. `socks5h` resolves names at the exit, the way a phone on that exit resolves them.
8. **Credentials in one place.** The transport reads the service username and password from configuration or environment, drops them from its own environment after reading, and never logs them, puts them on a command line, or varies them per request.
9. **Routing is configuration.** Providers, hosts, countries, and credentials live in config entries — an ordered list of named paths — never in transport code. Swapping a server is a config edit; the code that builds proxy options from a path entry does not change.
10. **Measure reuse.** Log the number of new connections and the number of requests. A phone-shaped workload has far more requests than new connections; a run where the two counts track each other is still minting a session per request, even if it appears to work. In PHP, `CURLINFO_NUM_CONNECTS` per transfer gives this directly. The one-handle invariant: any number of sequential requests across any origins on one handle reports new connections equal to the origins served (300 requests across four hosts: 4), never equal to the requests. If new connections track requests, a handle is being created per request and every one is a login against the budget. If several handles are open at once, each one is a device session against the account cap whether or not it is busy — close down to one.

### The auth-refusal rule

HTTP 407 from the HTTPS proxy and a username/password rejection from a SOCKS5 server are the same event: the credential was refused. Treat it as an account-level signal for routing: stop the operation, let the credential rest, and do not walk the failover list. It is not proof that a host is permanently bad. A burst can leave one host accepting while others reject, and a later single-host probe can succeed on a host that rejected during the burst. Do not blacklist a host permanently from one refusal, and do not treat one accepting host during a storm as proof that the credential is healthy.

The wire signatures are:

- `CONNECT tunnel failed, response 407 (curl 56)`
- `User was rejected by the SOCKS5 server (1 1) (curl 97)`
- a plain-HTTP absolute-form response with status `407`

All three are `proxy_auth`, distinct from `dns_unresolved`, `connect_failed`, and an upstream HTTP error.

- A single request stops on its first refusal. There is no usable result to preserve, so the next host or path is not tried.
- In a wave, if every row is a refusal and nothing usable came back, **stop the whole operation**. If some rows are usable, finish those, mark the rest failed, and stop; do not replay the failed rows on the next path.
- Never answer a refusal by rotating servers faster, widening concurrency, or fetching fresh recommendations.
- A refusal means the login window is spent (10 per 10 minutes on the measured account). The library's own rolling mint budget (`Config::DEFAULT_MINT_LIMIT` = 10 fresh sessions per `Config::DEFAULT_MINT_WINDOW_S` = 600 s, persisted in `stateDir/mint-window.json`) makes a spent window wait cooperatively for the oldest slot, or fail with `MintLimitException` at the caller's deadline, instead of opening another session. Probing into a spent window only spends refusals.
- A host that refused during a storm can be re-verified later, one host at a time, after a quiet period. Do not remove it from configuration permanently on the strength of one storm.

Probing is itself a workload. Verify one candidate per attempt, space candidates by minutes, and do not run parallel A/B arms against one credential. A successful single probe authorizes a small ramp, not full volume. After a refusal, stop all probing until the credential has been quiet; a loop of "just one more check" is the same replay the auth rule forbids.

## SOCKS5 (the nordhold hosts)

Nord also serves SOCKS5 on a small fixed set of hosts under `socks.nordhold.net`, port `1080`, with the same service credentials. The known hosts are:

| Host | Exit |
|---|---|
| `stockholm.se.socks.nordhold.net` | Stockholm, Sweden |
| `amsterdam.nl.socks.nordhold.net` | Amsterdam, Netherlands |
| `se.socks.nordhold.net` | Sweden |
| `nl.socks.nordhold.net` | Netherlands |
| `us.socks.nordhold.net` | United States |
| `atlanta.us.socks.nordhold.net` | Atlanta, United States |
| `chicago.us.socks.nordhold.net` | Chicago, United States |
| `dallas.us.socks.nordhold.net` | Dallas, United States |
| `los-angeles.us.socks.nordhold.net` | Los Angeles, United States |
| `new-york.us.socks.nordhold.net` | New York, United States |
| `phoenix.us.socks.nordhold.net` | Phoenix, United States |
| `san-francisco.us.socks.nordhold.net` | San Francisco, United States |

These hostnames are DNS records with short TTLs. A single hostname can resolve to different addresses over time, and the country pools (`nl`, `us`, `se`) are separate from the city pools (`amsterdam`, `stockholm`, and the US city names). A city host is not an alias of the country endpoint. Resolve once, verify the exit, and pin the address for the workload as described in the one-rule section.

Exits observed through the tunnel:

| Host | Exit |
|---|---|
| `nl.socks.nordhold.net` | NL |
| `us.socks.nordhold.net` | US |
| `amsterdam.nl.socks.nordhold.net` | NL, Amsterdam |
| `stockholm.se.socks.nordhold.net` | SE, Stockholm |
| `se.socks.nordhold.net` | SE, Stockholm |

Re-verify the exit after any rotation; the address behind a hostname can change.

Use the `socks5h` scheme so the exit resolves target names. Opening a SOCKS5 connection is a greeting and a credential check; opening an HTTPS-proxy tunnel is a TCP connection, a TLS session, a CONNECT, and a login challenge. Despite the longer handshake on paper, cold-session setup time measured on a live route favors neither consistently: same-region samples showed SOCKS at 0.66 s and HTTPS at 0.53 s to first byte, so the "SOCKS is cheaper to mint" rule does not hold — choose the primary per verified exit (reachability, shed history, latency), not per protocol, and treat HTTPS as a full peer of SOCKS rather than a depth path. The set is small and fixed — pin from it exactly as with HTTPS hosts, keep the remaining hosts as ordered failover, and apply every rule above unchanged: one path at a time, capped width, one attempt per host, walk on after failure, and a SOCKS5 auth rejection fails that request just as a 407 does. Verify each host's exit through the tunnel before trusting it, as with any server in this document.

### The fleet

| | Count |
|---|---:|
| Servers in the API | 6,887 |
| `proxy_ssl` present | 6,736 |
| Of those, `proxy_ssl_cybersec` also present | 6,723 |
| Standard group | 5,199 |
| Dedicated IP group | 1,537 |
| `virtual_location` set | 471 |
| **Eligible** (online, Standard, not Dedicated IP, not virtual) | **4,728** |
| Cleartext `proxy`/`proxy_cybersec` servers | 11 |
| Countries in the country list | 149 |
| Countries with at least one `proxy_ssl` server | 149 |
| Countries with at least one eligible server | 54 |
| Countries whose every HTTPS proxy is virtual | 95 |
| Offline `proxy_ssl` servers | 0 |

The counts move as Nord adds and retires hosts: the same query later returns
a slightly different fleet. The eligibility *rules* are the stable part; the
numbers are a reading. Recompute them with the rebuild procedure at the end
rather than quoting these.


The API counts are a `/v1/servers?limit=0` snapshot. The eligible, Dedicated IP and virtual counts are drawn from the same download and overlap where a server carries two of the flags.

"Exit is in that country" means the catalog lists at least one eligible server there: Standard, online, `proxy_ssl`, and no `virtual_location`. That flag is Nord's marker for a server that is not a virtual location. Live tunnels on the hosts in the examples match this: eligible servers exit in the labeled country, and the two virtual servers do not. The tables are that classification for the resolved fleet. They are not a geolocation of all 4,839 exits.

### Announcing ASN vs registered operator

Nord's station prefix is advertised by an **announcing ASN**; the address block inside it can be registered to a different **operator**. Team Cymru returns the origin ASN. An RIR/ip-api lookup returns the registered organisation.

`187.13.210.0/24` is the example that matters here. The prefix is advertised by **AS137409 GSL Networks Pty LTD**, but the address registration is **PacketHub S.A.** A lookup that reads the ASN (whoer.net) shows GSL. A lookup that reads the registered operator (whatismyipaddress.com) shows PacketHub. Both describe the same exit. The same split appears on Clouvider prefixes registered to PacketHub, Datacamp prefixes registered to PacketHub, and M247 prefixes registered to Clues IPs.

The app and the tables below use the pair `announcing ASN / registered operator` when the two differ, and collapse to one name when they match:

```
GSL                     # AS137409, registered to GSL
GSL / PacketHub         # AS137409, registered to PacketHub
Clouvider / PacketHub   # AS62240, registered to PacketHub
Datacamp / PacketHub    # AS212238, registered to PacketHub
M247 / Clues IPs        # AS9009, registered to Clues IPs
```

The registered-operator lookup covers 690 station prefixes and 88 operator labels. `—` in the tables below means the lookup returned no registered organisation; the label then collapses to the announcing ASN.

### Server networks by announcing ASN

Every eligible server station IP was resolved to its origin AS (Team Cymru, longest match). Each prefix was also resolved to its registered operator (ip-api batch, 690 prefixes). These are station networks; exit IPs were verified to share the station network in the sampled cases. The GSL example is verified in both directions: station `187.13.210.26` is AS137409/GSL, and the exit `187.13.210.157` is AS137409 with registered org PacketHub United States. Scanning per-server exit IPs would need one authenticated tunnel per server and was not run.

| ASN | Announcing network | Registered operator | Eligible servers | Prefixes |
|---|---|---|---:|---:|
| AS9009 | M247 | — | 1 | 1 |
| AS9009 | M247 | Clues IPs | 4 | 2 |
| AS9009 | M247 | M247 | 363 | 82 |
| AS25369 | Hydra | — | 14 | 1 |
| AS25369 | Hydra | Hydra | 359 | 27 |
| AS60068 | Datacamp | Datacamp | 6 | 2 |
| AS62240 | Clouvider | Clouvider | 16 | 1 |
| AS62240 | Clouvider | GLOBE | 23 | 1 |
| AS62240 | Clouvider | PacketHub | 591 | 22 |
| AS136557 | Host Universal | — | 4 | 1 |
| AS136557 | Host Universal | Express Web Studio | 1 | 1 |
| AS136557 | Host Universal | Host Universal | 16 | 2 |
| AS136557 | Host Universal | HostRoyale | 8 | 1 |
| AS136557 | Host Universal | Ransom IT | 11 | 2 |
| AS136787 | PacketHub | PacketHub | 495 | 29 |
| AS137409 | GSL | GSL | 8 | 1 |
| AS137409 | GSL | PacketHub | 243 | 13 |
| AS141039 | PacketHub | PacketHub | 349 | 19 |
| AS147049 | PacketHub | PacketHub | 655 | 32 |
| AS203020 | HostRoyale | HostRoyale | 18 | 2 |
| AS207137 | PacketHub | PacketHub | 324 | 21 |
| AS207990 | HostRoyale | HostRoyale | 4 | 1 |
| AS212238 | Datacamp | Datacamp | 51 | 6 |
| AS212238 | Datacamp | PacketHub | 1,261 | 88 |
| AS262287 | Latitude.sh | Latitude.sh | 6 | 4 |
| AS396356 | Latitude.sh | Latitude.sh | 8 | 1 |

The 26 ASN/operator rows sum to the eligible fleet. The table rows come from the snapshot they were built from, so recompute rather than trusting the sum. The registered-operator split is why some ASNs appear more than once: AS212238 is mostly PacketHub-registered Datacamp space, AS62240 is mostly PacketHub-registered Clouvider space, and AS137409 is mostly PacketHub-registered GSL space.

### Network pairs

Collapsing the same rows by the pair the picker uses gives 17 choices. `PacketHub` combines the four PacketHub ASNs; `Datacamp` combines AS212238 and AS60068; `HostRoyale` combines AS203020 and AS207990; `Latitude.sh` combines AS396356 and AS262287.

| Network pair | ASN(s) | Eligible servers | Prefixes |
|---|---|---:|---:|
| PacketHub | AS136787, AS141039, AS147049, AS207137 | 1,823 | 101 |
| Datacamp / PacketHub | AS212238 | 1,261 | 88 |
| Clouvider / PacketHub | AS62240 | 591 | 22 |
| Hydra | AS25369 | 373 | 28 |
| M247 | AS9009 | 364 | 83 |
| GSL / PacketHub | AS137409 | 243 | 13 |
| Datacamp | AS212238, AS60068 | 57 | 8 |
| Clouvider / GLOBE | AS62240 | 23 | 1 |
| HostRoyale | AS203020, AS207990 | 22 | 3 |
| Host Universal | AS136557 | 20 | 3 |
| Clouvider | AS62240 | 16 | 1 |
| Latitude.sh | AS262287, AS396356 | 14 | 5 |
| Host Universal / Ransom IT | AS136557 | 11 | 2 |
| GSL | AS137409 | 8 | 1 |
| Host Universal / HostRoyale | AS136557 | 8 | 1 |
| M247 / Clues IPs | AS9009 | 4 | 2 |
| Host Universal / Express Web Studio | AS136557 | 1 | 1 |

### Prefix mappings

`Registered operator` is the RIR/ip-api organisation for the prefix. `—` means no registration was returned and the pair collapses to the announcing network. The table is sorted by prefix.

| Prefix | ASN | Announcing network | Registered operator | Network pair | Eligible servers |
|---|---|---|---|---|---:|
| 2.56.190.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 40 |
| 2.56.191.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 10 |
| 2.58.46.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 5.226.136.0/21 | AS25369 | Hydra | Hydra | Hydra | 1 |
| 5.253.115.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 17 |
| 5.253.207.0/24 | AS9009 | M247 | M247 | M247 | 5 |
| 31.13.188.0/24 | AS9009 | M247 | M247 | M247 | 7 |
| 31.13.191.0/24 | AS9009 | M247 | M247 | M247 | 4 |
| 37.19.196.0/23 | AS212238 | Datacamp | Datacamp | Datacamp | 2 |
| 37.120.131.0/24 | AS9009 | M247 | M247 | M247 | 11 |
| 37.120.144.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 37.120.145.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 37.120.148.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 37.120.149.0/24 | AS9009 | M247 | M247 | M247 | 9 |
| 37.120.155.0/24 | AS9009 | M247 | M247 | M247 | 4 |
| 37.120.194.0/24 | AS9009 | M247 | M247 | M247 | 10 |
| 37.120.199.0/24 | AS9009 | M247 | M247 | M247 | 5 |
| 37.120.203.0/24 | AS9009 | M247 | M247 | M247 | 8 |
| 37.120.209.0/24 | AS9009 | M247 | M247 | M247 | 9 |
| 37.120.212.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 37.120.213.0/24 | AS9009 | M247 | M247 | M247 | 5 |
| 37.120.221.0/24 | AS9009 | M247 | M247 | M247 | 4 |
| 45.12.220.0/24 | AS9009 | M247 | M247 | M247 | 17 |
| 45.12.223.0/24 | AS9009 | M247 | M247 | M247 | 8 |
| 45.83.91.0/24 | AS9009 | M247 | M247 | M247 | 15 |
| 45.86.210.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 24 |
| 45.150.172.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 8 |
| 45.150.175.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 24 |
| 45.152.183.0/24 | AS9009 | M247 | M247 | M247 | 8 |
| 45.248.77.0/24 | AS136557 | Host Universal | Host Universal | Host Universal | 8 |
| 45.248.79.0/24 | AS136557 | Host Universal | Host Universal | Host Universal | 8 |
| 62.106.78.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 20 |
| 62.182.99.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 73 |
| 64.238.204.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 20 |
| 79.127.139.0/24 | AS212238 | Datacamp | Datacamp | Datacamp | 1 |
| 81.19.208.0/20 | AS25369 | Hydra | Hydra | Hydra | 2 |
| 82.102.20.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 82.102.22.0/24 | AS9009 | M247 | M247 | M247 | 5 |
| 82.102.27.0/24 | AS9009 | M247 | M247 | M247 | 5 |
| 82.197.75.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 22 |
| 83.229.26.0/24 | AS62240 | Clouvider | GLOBE | Clouvider / GLOBE | 23 |
| 84.17.35.0/24 | AS60068 | Datacamp | Datacamp | Datacamp | 4 |
| 84.39.112.0/24 | AS9009 | M247 | M247 | M247 | 1 |
| 84.233.199.0/24 | AS212238 | Datacamp | Datacamp | Datacamp | 5 |
| 84.247.0.0/24 | AS25369 | Hydra | Hydra | Hydra | 20 |
| 84.247.50.0/24 | AS9009 | M247 | M247 | M247 | 4 |
| 86.104.248.0/24 | AS25369 | Hydra | Hydra | Hydra | 1 |
| 86.104.249.0/24 | AS25369 | Hydra | Hydra | Hydra | 21 |
| 86.105.9.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 86.106.103.0/24 | AS9009 | M247 | M247 | M247 | 5 |
| 86.106.137.0/24 | AS9009 | M247 | Clues IPs | M247 / Clues IPs | 2 |
| 89.33.246.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 89.34.96.0/22 | AS25369 | Hydra | Hydra | Hydra | 11 |
| 89.35.28.0/22 | AS25369 | Hydra | Hydra | Hydra | 20 |
| 89.36.224.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 89.37.173.0/24 | AS25369 | Hydra | Hydra | Hydra | 12 |
| 89.40.71.0/24 | AS9009 | M247 | Clues IPs | M247 / Clues IPs | 2 |
| 89.46.100.0/22 | AS9009 | M247 | M247 | M247 | 2 |
| 89.238.178.0/24 | AS9009 | M247 | M247 | M247 | 1 |
| 89.238.186.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 91.132.136.0/24 | AS9009 | M247 | M247 | M247 | 1 |
| 91.132.138.0/24 | AS9009 | M247 | M247 | M247 | 6 |
| 91.132.139.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 92.119.17.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 19 |
| 93.114.129.0/24 | AS25369 | Hydra | Hydra | Hydra | 2 |
| 95.174.65.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 95.174.66.0/24 | AS9009 | M247 | M247 | M247 | 10 |
| 103.192.80.0/24 | AS136557 | Host Universal | Express Web Studio | Host Universal / Express Web Studio | 1 |
| 103.214.45.0/24 | AS62240 | Clouvider | Clouvider | Clouvider | 16 |
| 103.214.46.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 21 |
| 103.214.47.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 21 |
| 103.219.20.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 24 |
| 109.69.110.0/24 | AS25369 | Hydra | Hydra | Hydra | 10 |
| 109.70.144.0/21 | AS25369 | Hydra | Hydra | Hydra | 35 |
| 109.104.115.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 20 |
| 116.90.74.0/24 | AS137409 | GSL | GSL | GSL | 8 |
| 135.136.7.0/24 | AS9009 | M247 | M247 | M247 | 1 |
| 138.199.10.0/23 | AS212238 | Datacamp | Datacamp | Datacamp | 1 |
| 138.199.52.0/24 | AS212238 | Datacamp | Datacamp | Datacamp | 38 |
| 141.98.103.0/24 | AS9009 | M247 | M247 | M247 | 10 |
| 144.48.37.0/24 | AS136557 | Host Universal | Ransom IT | Host Universal / Ransom IT | 7 |
| 144.48.38.0/24 | AS136557 | Host Universal | Ransom IT | Host Universal / Ransom IT | 4 |
| 144.48.39.0/24 | AS136557 | Host Universal | — | Host Universal | 4 |
| 146.70.17.0/24 | AS9009 | M247 | M247 | M247 | 5 |
| 146.70.21.0/24 | AS9009 | M247 | M247 | M247 | 10 |
| 146.70.22.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 146.70.26.0/24 | AS9009 | M247 | M247 | M247 | 5 |
| 146.70.71.0/24 | AS9009 | M247 | M247 | M247 | 4 |
| 146.70.80.0/24 | AS9009 | M247 | M247 | M247 | 5 |
| 146.70.81.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 146.70.90.0/24 | AS9009 | M247 | M247 | M247 | 4 |
| 146.70.155.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 146.70.238.0/24 | AS9009 | M247 | M247 | M247 | 6 |
| 152.89.204.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 29 |
| 177.54.151.0/24 | AS262287 | Latitude.sh | Latitude.sh | Latitude.sh | 1 |
| 177.54.156.0/24 | AS262287 | Latitude.sh | Latitude.sh | Latitude.sh | 2 |
| 178.239.160.0/20 | AS25369 | Hydra | Hydra | Hydra | 21 |
| 178.239.165.0/24 | AS25369 | Hydra | Hydra | Hydra | 24 |
| 178.239.173.0/24 | AS25369 | Hydra | Hydra | Hydra | 24 |
| 180.149.231.0/24 | AS136557 | Host Universal | HostRoyale | Host Universal / HostRoyale | 8 |
| 185.9.18.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 185.16.204.0/22 | AS25369 | Hydra | Hydra | Hydra | 4 |
| 185.28.252.0/22 | AS25369 | Hydra | Hydra | Hydra | 12 |
| 185.44.76.0/22 | AS25369 | Hydra | Hydra | Hydra | 1 |
| 185.61.156.0/24 | AS25369 | Hydra | Hydra | Hydra | 12 |
| 185.93.182.0/24 | AS9009 | M247 | M247 | M247 | 1 |
| 185.104.187.0/24 | AS9009 | M247 | M247 | M247 | 1 |
| 185.128.9.0/24 | AS203020 | HostRoyale | HostRoyale | HostRoyale | 14 |
| 185.128.26.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 185.137.36.0/22 | AS25369 | Hydra | Hydra | Hydra | 16 |
| 185.156.174.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 185.156.175.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 185.181.102.0/23 | AS9009 | M247 | M247 | M247 | 1 |
| 185.183.106.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 185.189.114.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 185.206.225.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 185.210.218.0/24 | AS9009 | M247 | — | M247 | 1 |
| 185.212.170.0/24 | AS9009 | M247 | M247 | M247 | 1 |
| 185.216.34.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 185.216.35.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 185.223.232.0/22 | AS25369 | Hydra | Hydra | Hydra | 1 |
| 185.236.201.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 185.236.202.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 185.244.212.0/24 | AS9009 | M247 | M247 | M247 | 1 |
| 185.245.84.0/24 | AS9009 | M247 | M247 | M247 | 5 |
| 185.245.85.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 185.247.71.0/24 | AS9009 | M247 | M247 | M247 | 8 |
| 186.247.35.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 23 |
| 186.247.37.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 25 |
| 186.247.38.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 24 |
| 186.247.39.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 14 |
| 186.247.40.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 17 |
| 186.247.41.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 16 |
| 186.247.45.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 8 |
| 186.247.46.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 16 |
| 186.247.47.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 16 |
| 186.247.68.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 8 |
| 186.247.72.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 10 |
| 186.247.76.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 9 |
| 186.247.78.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 186.247.161.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 20 |
| 186.247.163.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 10 |
| 186.247.168.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 10 |
| 186.247.173.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 13 |
| 186.247.174.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 19 |
| 186.247.178.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 10 |
| 186.247.181.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 13 |
| 186.247.182.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 4 |
| 186.247.184.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 9 |
| 186.247.185.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 3 |
| 186.247.191.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 22 |
| 187.13.0.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 10 |
| 187.13.1.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 8 |
| 187.13.3.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 5 |
| 187.13.8.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 24 |
| 187.13.10.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 31 |
| 187.13.11.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.13.12.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 8 |
| 187.13.13.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.13.14.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 17 |
| 187.13.16.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 5 |
| 187.13.19.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 28 |
| 187.13.20.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 7 |
| 187.13.21.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.13.22.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 20 |
| 187.13.23.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 20 |
| 187.13.26.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 10 |
| 187.13.28.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 6 |
| 187.13.30.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 12 |
| 187.13.31.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 32 |
| 187.13.129.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 10 |
| 187.13.132.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 16 |
| 187.13.133.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 19 |
| 187.13.134.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 8 |
| 187.13.135.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 18 |
| 187.13.136.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 14 |
| 187.13.176.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 30 |
| 187.13.177.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 7 |
| 187.13.178.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 21 |
| 187.13.181.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 26 |
| 187.13.184.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 12 |
| 187.13.185.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 4 |
| 187.13.186.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 10 |
| 187.13.189.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 9 |
| 187.13.192.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 20 |
| 187.13.194.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 5 |
| 187.13.197.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 18 |
| 187.13.198.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 14 |
| 187.13.199.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 22 |
| 187.13.203.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 12 |
| 187.13.204.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.13.205.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.13.207.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 13 |
| 187.13.208.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 32 |
| 187.13.209.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 18 |
| 187.13.210.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 24 |
| 187.13.213.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 18 |
| 187.13.214.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 22 |
| 187.13.215.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 24 |
| 187.13.216.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 23 |
| 187.13.222.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.13.223.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.13.240.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 23 |
| 187.13.243.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 19 |
| 187.13.244.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 18 |
| 187.13.252.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 16 |
| 187.14.49.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 18 |
| 187.14.50.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 29 |
| 187.14.51.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 9 |
| 187.14.52.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 11 |
| 187.14.56.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 26 |
| 187.14.57.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 17 |
| 187.14.60.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 16 |
| 187.14.63.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 36 |
| 187.14.81.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 14 |
| 187.14.82.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 10 |
| 187.14.83.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 15 |
| 187.14.84.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 37 |
| 187.14.87.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 19 |
| 187.14.90.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 14 |
| 187.14.91.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 12 |
| 187.14.92.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 13 |
| 187.14.93.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 9 |
| 187.14.101.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 25 |
| 187.14.102.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 7 |
| 187.14.105.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 17 |
| 187.14.106.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 18 |
| 187.14.107.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 18 |
| 187.14.108.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 17 |
| 187.14.109.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.14.113.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 12 |
| 187.14.115.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 22 |
| 187.14.116.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 18 |
| 187.14.122.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 1 |
| 187.14.123.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 9 |
| 187.14.126.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 20 |
| 187.14.224.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 16 |
| 187.14.230.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 23 |
| 187.14.231.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 14 |
| 187.14.232.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 3 |
| 187.14.233.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 2 |
| 187.14.234.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 12 |
| 187.14.235.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 13 |
| 187.14.237.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 32 |
| 187.14.239.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 8 |
| 187.14.241.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.14.249.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 33 |
| 187.14.250.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 2 |
| 187.14.251.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 38 |
| 187.14.252.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.14.253.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 30 |
| 187.14.254.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 7 |
| 187.15.81.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 16 |
| 187.15.82.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 3 |
| 187.15.83.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 5 |
| 187.15.85.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.15.86.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 16 |
| 187.15.88.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 12 |
| 187.15.89.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 44 |
| 187.15.90.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 2 |
| 187.15.91.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 22 |
| 187.15.92.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 20 |
| 187.15.96.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 56 |
| 187.15.98.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 21 |
| 187.15.99.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 11 |
| 187.15.101.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 14 |
| 187.15.102.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 17 |
| 187.15.103.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 17 |
| 187.15.104.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 5 |
| 187.15.105.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 8 |
| 187.15.107.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 26 |
| 187.15.109.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 20 |
| 187.15.110.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 16 |
| 187.15.112.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 15 |
| 187.15.115.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 8 |
| 187.15.118.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 16 |
| 187.15.120.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 25 |
| 187.15.121.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 20 |
| 187.15.122.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 19 |
| 187.15.123.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 10 |
| 187.15.128.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 10 |
| 187.15.130.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 19 |
| 187.15.132.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 11 |
| 187.15.134.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 10 |
| 187.15.135.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 20 |
| 187.15.136.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 32 |
| 187.15.139.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 22 |
| 187.15.140.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 24 |
| 187.15.141.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 18 |
| 187.15.142.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 18 |
| 187.15.143.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 43 |
| 187.15.144.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 7 |
| 187.15.153.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 12 |
| 187.15.154.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 7 |
| 187.15.155.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 32 |
| 187.15.156.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 18 |
| 187.15.160.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 11 |
| 187.15.161.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 11 |
| 187.15.162.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 24 |
| 187.15.168.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 5 |
| 187.15.170.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 11 |
| 187.15.171.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 12 |
| 187.15.174.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 9 |
| 187.15.175.0/24 | AS141039 | PacketHub | PacketHub | PacketHub | 8 |
| 187.40.16.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 12 |
| 187.40.18.0/24 | AS137409 | GSL | PacketHub | GSL / PacketHub | 10 |
| 187.40.35.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.40.36.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.40.40.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 62 |
| 187.40.44.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 10 |
| 187.40.45.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 9 |
| 187.40.49.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 23 |
| 187.40.53.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 13 |
| 187.40.54.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 8 |
| 187.40.55.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 22 |
| 187.40.57.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 1 |
| 187.40.61.0/24 | AS207137 | PacketHub | PacketHub | PacketHub | 21 |
| 187.40.229.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 20 |
| 187.40.231.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 14 |
| 187.40.232.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 16 |
| 187.40.234.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 12 |
| 187.40.235.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 23 |
| 187.40.240.0/24 | AS147049 | PacketHub | PacketHub | PacketHub | 10 |
| 187.40.243.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 2 |
| 187.40.245.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 2 |
| 187.40.246.0/24 | AS212238 | Datacamp | PacketHub | Datacamp / PacketHub | 14 |
| 187.40.251.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 20 |
| 187.40.253.0/24 | AS136787 | PacketHub | PacketHub | PacketHub | 16 |
| 188.212.154.0/24 | AS25369 | Hydra | Hydra | Hydra | 16 |
| 188.240.56.0/24 | AS25369 | Hydra | Hydra | Hydra | 8 |
| 188.241.157.0/24 | AS25369 | Hydra | Hydra | Hydra | 18 |
| 189.1.168.0/24 | AS262287 | Latitude.sh | Latitude.sh | Latitude.sh | 2 |
| 189.1.170.0/24 | AS262287 | Latitude.sh | Latitude.sh | Latitude.sh | 1 |
| 192.145.124.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 193.9.112.0/24 | AS9009 | M247 | M247 | M247 | 6 |
| 193.19.204.0/24 | AS203020 | HostRoyale | HostRoyale | HostRoyale | 4 |
| 193.37.255.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 193.56.252.0/24 | AS9009 | M247 | M247 | M247 | 15 |
| 193.228.206.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 20 |
| 194.35.232.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 44 |
| 194.35.233.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 82 |
| 194.35.235.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 18 |
| 194.88.96.0/22 | AS25369 | Hydra | — | Hydra | 14 |
| 194.127.172.0/23 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 15 |
| 195.12.50.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 195.86.23.0/24 | AS212238 | Datacamp | Datacamp | Datacamp | 4 |
| 195.140.212.0/22 | AS25369 | Hydra | Hydra | Hydra | 5 |
| 195.158.249.0/24 | AS207990 | HostRoyale | HostRoyale | HostRoyale | 4 |
| 195.206.105.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 195.206.107.0/24 | AS9009 | M247 | M247 | M247 | 1 |
| 195.206.170.0/23 | AS25369 | Hydra | Hydra | Hydra | 2 |
| 195.206.180.0/22 | AS25369 | Hydra | Hydra | Hydra | 43 |
| 206.223.232.0/24 | AS396356 | Latitude.sh | Latitude.sh | Latitude.sh | 8 |
| 212.23.215.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 20 |
| 212.102.33.0/24 | AS60068 | Datacamp | Datacamp | Datacamp | 2 |
| 216.183.125.0/24 | AS62240 | Clouvider | PacketHub | Clouvider / PacketHub | 20 |
| 217.64.127.0/24 | AS9009 | M247 | M247 | M247 | 1 |
| 217.138.162.0/24 | AS9009 | M247 | M247 | M247 | 2 |
| 217.138.192.0/24 | AS9009 | M247 | M247 | M247 | 10 |
| 217.138.199.0/24 | AS9009 | M247 | M247 | M247 | 7 |
| 217.138.203.0/24 | AS9009 | M247 | M247 | M247 | 1 |
| 217.138.218.0/24 | AS9009 | M247 | M247 | M247 | 3 |
| 217.146.92.0/24 | AS25369 | Hydra | Hydra | Hydra | 17 |

## Countries where the exit is in that country

54 countries with eligible servers. Counts are eligible servers only. The Dedicated IP column counts servers Nord places in that country, with no `virtual_location` flag, whose group title is `Dedicated IP`. Dedicated IP hosts return HTTP 407 to these service credentials. Dedicated IP servers are omitted from the city counts.

The counts cover the `proxy_ssl` servers that resolved to a station network. A server that does not resolve is not in this table. Recompute both with the rebuild procedure.

Two countries are mixed. Albania has 19 eligible servers and 48 virtual servers, and both sets are labeled Tirana, so the city name does not tell them apart. The United States has 1,458 eligible servers and 170 virtual servers. The virtual US cities are listed under the table. Everywhere else in this table, every `proxy_ssl` server that is not Dedicated IP has no `virtual_location` flag.

| Country | Code | Eligible | Dedicated IP | Cities (eligible servers) |
|---|---|---:|---:|---|
| United States | US | 1,458 | 690 | New York (258), Seattle (156), Los Angeles (113), Chicago (110), Denver (97), Miami (87), Dallas (83), Buffalo (72), San Francisco (67), Phoenix (66), Charlotte (62), Atlanta (56), Boston (37), Kansas City (35), Ashburn (32), Saint Louis (26), Houston (20), Salt Lake City (19), Pittsburgh (18), Nashville (16), Omaha (16), McAllen (12) |
| United Kingdom | GB | 651 | 164 | London (502), Manchester (95), Glasgow (30), Edinburgh (24) |
| Canada | CA | 306 | 94 | Toronto (132), Montreal (100), Vancouver (51), Calgary (23) |
| Germany | DE | 264 | 58 | Frankfurt (165), Berlin (55), Hamburg (44) |
| France | FR | 203 | 52 | Paris (133), Marseille (54), Bordeaux (8), Strasbourg (8) |
| Australia | AU | 168 | 64 | Brisbane (47), Sydney (41), Melbourne (32), Perth (30), Adelaide (18) |
| Japan | JP | 156 | 52 | Tokyo (120), Osaka (36) |
| Italy | IT | 146 | 24 | Milan (87), Rome (52), Palermo (7) |
| Netherlands | NL | 128 | 36 | Amsterdam (128) |
| Sweden | SE | 125 | 19 | Stockholm (125) |
| Switzerland | CH | 108 | 36 | Zurich (108) |
| Spain | ES | 100 | 22 | Madrid (60), Barcelona (40) |
| Norway | NO | 82 | 10 | Oslo (82) |
| Belgium | BE | 60 | 12 | Brussels (60) |
| Denmark | DK | 60 | 10 | Copenhagen (60) |
| Ireland | IE | 59 | 14 | Dublin (59) |
| Singapore | SG | 48 | 24 | Singapore (48) |
| Poland | PL | 46 | 16 | Warsaw (46) |
| Austria | AT | 42 | 12 | Vienna (42) |
| Brazil | BR | 42 | 0 | Sao Paulo (42) |
| Mexico | MX | 40 | 22 | Mexico (40) |
| Taiwan | TW | 39 | 0 | Taipei (39) |
| South Korea | KR | 32 | 28 | Seoul (32) |
| Czech Republic | CZ | 30 | 8 | Prague (30) |
| New Zealand | NZ | 28 | 6 | Auckland (28) |
| Portugal | PT | 28 | 10 | Lisbon (28) |
| Greece | GR | 26 | 6 | Athens (26) |
| Hungary | HU | 25 | 4 | Budapest (25) |
| Romania | RO | 25 | 4 | Bucharest (25) |
| Finland | FI | 21 | 2 | Helsinki (21) |
| Argentina | AR | 20 | 0 | Buenos Aires (20) |
| Colombia | CO | 20 | 0 | Bogota (20) |
| Albania | AL | 19 | 0 | Tirana (19) |
| Lithuania | LT | 17 | 0 | Vilnius (17) |
| Hong Kong | HK | 16 | 16 | Hong Kong (16) |
| Indonesia | ID | 16 | 0 | Jakarta (16) |
| Luxembourg | LU | 16 | 0 | Luxembourg (16) |
| United Arab Emirates | AE | 16 | 0 | Dubai (12), Fujairah (4) |
| Serbia | RS | 15 | 0 | Belgrade (15) |
| Slovakia | SK | 15 | 0 | Bratislava (15) |
| Iceland | IS | 14 | 0 | Reykjavik (14) |
| Turkey | TR | 14 | 10 | Istanbul (14) |
| Bulgaria | BG | 13 | 0 | Sofia (13) |
| Ukraine | UA | 12 | 0 | Kyiv (12) |
| Estonia | EE | 10 | 0 | Tallinn (10) |
| Israel | IL | 10 | 4 | Tel Aviv (10) |
| Latvia | LV | 10 | 0 | Riga (10) |
| Malaysia | MY | 10 | 0 | Kuala Lumpur (10) |
| South Africa | ZA | 8 | 6 | Johannesburg (8) |
| Chile | CL | 5 | 0 | Santiago (5) |
| Croatia | HR | 5 | 0 | Zagreb (5) |
| Cyprus | CY | 4 | 0 | Nicosia (4) |
| Slovenia | SI | 4 | 0 | Ljubljana (4) |
| Nigeria | NG | 2 | 0 | Lagos (2) |
| Peru | PE | 2 | 0 | Lima (2) |

City names are Nord's strings (`Sao Paulo`, `Bogota`, `Mexico`). Hostnames for the United Kingdom look like `uk2432.nordvpn.com` even though the code column is `GB`.

United States virtual locations, 170 servers, excluded from the table above. A hostname in one of these cities carries `virtual_location`: Las Vegas (14), Baltimore (11), Albuquerque (10), Detroit (10), Trenton (10), Columbus (8), Minneapolis (7), Portland (7), Providence (7), Milwaukee (6), New Haven (6), Charleston (5), Indianapolis (5), Wilmington (5), Lewiston (4), Louisville (4), Montgomery (4), Nashua (4), New Orleans (4), Oklahoma City (4), Anchorage (3), Billings (3), Boise (3), Burlington (3), Des Moines (3), Honolulu (3), Huntington (3), Little Rock (3), Wichita (3), Cheyenne (2), Fargo (2), Jackson (2), Sioux Falls (2). Filter on the specification. A virtual server can sit in a city that also has physical servers: Tirana is the only such city (19 eligible + 48 virtual); all US virtual cities are virtual-only.

Albania's other 48 Tirana servers are virtual. Filter the same way.

Nigeria's eligible servers are `ng13` and `ng14`, both Lagos. `ng13.proxy.nordvpn.com:89` is the host in the certificate and exit examples.

### Network pairs by country

The pair list is from the same resolved catalog. A country can be served by more than one operator, and a pair can appear in several countries. This is the mapping the picker uses: choose the pair first, then the country list is filtered by it.

| Country | Code | Network pairs |
|---|---|---|
| Albania | AL | PacketHub |
| Argentina | AR | Datacamp / PacketHub; Latitude.sh |
| Australia | AU | Datacamp / PacketHub; GSL / PacketHub; Host Universal; Host Universal / Express Web Studio; Host Universal / Ransom IT; PacketHub |
| Austria | AT | Datacamp / PacketHub; M247 |
| Belgium | BE | Datacamp / PacketHub; PacketHub |
| Brazil | BR | Datacamp / PacketHub; Latitude.sh |
| Bulgaria | BG | Datacamp / PacketHub; PacketHub |
| Canada | CA | Datacamp / PacketHub; PacketHub |
| Chile | CL | Datacamp / PacketHub |
| Colombia | CO | Datacamp / PacketHub |
| Croatia | HR | Datacamp / PacketHub |
| Cyprus | CY | HostRoyale |
| Czech Republic | CZ | Datacamp / PacketHub; M247 |
| Denmark | DK | Datacamp / PacketHub; M247 |
| Estonia | EE | PacketHub |
| Finland | FI | PacketHub |
| France | FR | Datacamp / PacketHub; Hydra; PacketHub |
| Germany | DE | Clouvider / PacketHub; Datacamp / PacketHub; PacketHub |
| Greece | GR | Datacamp / PacketHub; PacketHub |
| Hong Kong | HK | PacketHub |
| Hungary | HU | Datacamp / PacketHub; M247 |
| Iceland | IS | PacketHub |
| Indonesia | ID | PacketHub |
| Ireland | IE | Datacamp / PacketHub; M247 |
| Israel | IL | Datacamp / PacketHub |
| Italy | IT | Datacamp / PacketHub; GSL / PacketHub; PacketHub |
| Japan | JP | Datacamp / PacketHub; GSL / PacketHub; PacketHub |
| Latvia | LV | PacketHub |
| Lithuania | LT | PacketHub |
| Luxembourg | LU | PacketHub |
| Malaysia | MY | PacketHub |
| Mexico | MX | Datacamp / PacketHub; PacketHub |
| Netherlands | NL | Clouvider / PacketHub; Datacamp / PacketHub; Hydra; PacketHub |
| New Zealand | NZ | Datacamp / PacketHub; GSL; GSL / PacketHub; Host Universal / HostRoyale |
| Nigeria | NG | Datacamp / PacketHub |
| Norway | NO | M247; PacketHub |
| Peru | PE | Datacamp / PacketHub |
| Poland | PL | Datacamp / PacketHub; GSL / PacketHub |
| Portugal | PT | Datacamp / PacketHub; HostRoyale |
| Romania | RO | Datacamp / PacketHub; M247; M247 / Clues IPs |
| Serbia | RS | M247; PacketHub |
| Singapore | SG | Datacamp / PacketHub; GSL / PacketHub; PacketHub |
| Slovakia | SK | Datacamp / PacketHub; M247 |
| Slovenia | SI | HostRoyale |
| South Africa | ZA | Datacamp / PacketHub |
| South Korea | KR | PacketHub |
| Spain | ES | Datacamp; Datacamp / PacketHub; M247; PacketHub |
| Sweden | SE | Datacamp / PacketHub; M247; PacketHub |
| Switzerland | CH | Datacamp / PacketHub; Hydra; M247 |
| Taiwan | TW | PacketHub |
| Turkey | TR | Datacamp / PacketHub |
| Ukraine | UA | Datacamp / PacketHub |
| United Arab Emirates | AE | Datacamp; M247 |
| United Kingdom | GB | Clouvider; Clouvider / PacketHub; Datacamp / PacketHub; Hydra; PacketHub |
| United States | US | Clouvider / GLOBE; Clouvider / PacketHub; Datacamp; Datacamp / PacketHub; GSL / PacketHub; PacketHub |


## Countries where the labeled country is virtual

These 95 countries have one or more `proxy_ssl` servers and zero eligible servers. Every HTTPS proxy Nord lists for them carries `virtual_location`. Ghana and Kenya open a tunnel and exit in another country. The other countries in this table follow that same flag. A country picker that wants the labeled country hides this list.

The rows total 250 virtual servers. The other 218 virtual servers are in the two mixed countries above: United States 170 and Albania 48.

- `gh4.proxy.nordvpn.com`, labeled Accra, Ghana. The tunnel opens. The exit is Saint-Victoret, France.
- `ke3.proxy.nordvpn.com`, labeled Nairobi, Kenya. The tunnel opens. The exit is Frankfurt, Germany.

| Country | Code | Servers | Labeled city |
|---|---|---:|---|
| Afghanistan | AF | 2 | Kabul (2) |
| Algeria | DZ | 4 | Algiers (4) |
| Andorra | AD | 6 | Andorra la Vella (6) |
| Angola | AO | 2 | Luanda (2) |
| Antigua and Barbuda | AG | 2 | Saint John (2) |
| Armenia | AM | 2 | Yerevan (2) |
| Azerbaijan | AZ | 2 | Baku (2) |
| Bahamas | BS | 3 | Nassau (3) |
| Bahrain | BH | 2 | Manama (2) |
| Bangladesh | BD | 2 | Dhaka (2) |
| Barbados | BB | 2 | Bridgetown (2) |
| Belize | BZ | 2 | Belmopan (2) |
| Benin | BJ | 2 | Porto Novo (2) |
| Bermuda | BM | 3 | Hamilton (3) |
| Bhutan | BT | 2 | Thimphu (2) |
| Bolivia | BO | 2 | La Paz (2) |
| Bosnia and Herzegovina | BA | 2 | Sarajevo (2) |
| Botswana | BW | 2 | Gaborone (2) |
| Brunei Darussalam | BN | 2 | Bandar Seri Begawan (2) |
| Burkina Faso | BF | 2 | Ouagadougou (2) |
| Cambodia | KH | 2 | Phnom Penh (2) |
| Cape Verde | CV | 2 | Praia (2) |
| Cayman Islands | KY | 2 | George Town (2) |
| Chad | TD | 2 | NDjamena (2) |
| Comoros | KM | 2 | Moroni (2) |
| Costa Rica | CR | 3 | San Jose (3) |
| Dominican Republic | DO | 2 | Santo Domingo (2) |
| Ecuador | EC | 2 | Quito (2) |
| Egypt | EG | 2 | Cairo (2) |
| El Salvador | SV | 2 | San Salvador (2) |
| Ethiopia | ET | 2 | Addis Ababa (2) |
| Fiji | FJ | 2 | Suva (2) |
| Gambia | GM | 2 | Banjul (2) |
| Georgia | GE | 3 | Tbilisi (3) |
| Ghana | GH | 2 | Accra (2) |
| Greenland | GL | 2 | Nuuk (2) |
| Guam | GU | 2 | Hagatna (2) |
| Guatemala | GT | 2 | Guatemala City (2) |
| Guyana | GY | 1 | Georgetown (1) |
| Honduras | HN | 2 | Tegucigalpa (2) |
| India | IN | 23 | Mumbai (23) |
| Iraq | IQ | 2 | Baghdad (2) |
| Isle of Man | IM | 3 | Douglas (3) |
| Jamaica | JM | 2 | Kingston (2) |
| Jersey | JE | 3 | Saint Helier (3) |
| Jordan | JO | 2 | Amman (2) |
| Kazakhstan | KZ | 2 | Astana (2) |
| Kenya | KE | 2 | Nairobi (2) |
| Kuwait | KW | 2 | Kuwait City (2) |
| Kyrgyzstan | KG | 2 | Bishkek (2) |
| Lao People's Democratic Republic | LA | 2 | Vientiane (2) |
| Lebanon | LB | 2 | Beirut (2) |
| Liberia | LR | 2 | Monrovia (2) |
| Libyan Arab Jamahiriya | LY | 2 | Tripoli (2) |
| Liechtenstein | LI | 2 | Vaduz (2) |
| Madagascar | MG | 2 | Antananarivo (2) |
| Malawi | MW | 2 | Lilongwe (2) |
| Maldives | MV | 2 | Male (2) |
| Malta | MT | 3 | Valletta (3) |
| Mauritania | MR | 2 | Nouakchott (2) |
| Mauritius | MU | 2 | Port Louis (2) |
| Moldova | MD | 2 | Chisinau (2) |
| Monaco | MC | 6 | Monte Carlo (6) |
| Mongolia | MN | 2 | Ulaanbaatar (2) |
| Montenegro | ME | 2 | Podgorica (2) |
| Morocco | MA | 4 | Rabat (4) |
| Mozambique | MZ | 2 | Maputo (2) |
| Myanmar | MM | 2 | Naypyidaw (2) |
| Nepal | NP | 2 | Kathmandu (2) |
| North Macedonia | MK | 2 | Skopje (2) |
| Pakistan | PK | 2 | Karachi (2) |
| Panama | PA | 3 | Panama City (3) |
| Papua New Guinea | PG | 2 | Port Moresby (2) |
| Paraguay | PY | 2 | Asuncion (2) |
| Philippines | PH | 10 | Manila (10) |
| Puerto Rico | PR | 2 | San Juan (2) |
| Qatar | QA | 2 | Doha (2) |
| Saint Lucia | LC | 2 | Castries (2) |
| Senegal | SN | 2 | Dakar (2) |
| Seychelles | SC | 2 | Victoria (2) |
| Sierra Leone | SL | 2 | Freetown (2) |
| Somalia | SO | 2 | Mogadishu (2) |
| Sri Lanka | LK | 2 | Colombo (2) |
| Suriname | SR | 2 | Paramaribo (2) |
| Tajikistan | TJ | 2 | Dushanbe (2) |
| Tanzania | TZ | 2 | Dodoma (2) |
| Thailand | TH | 10 | Bangkok (10) |
| Trinidad and Tobago | TT | 2 | Port of Spain (2) |
| Tunisia | TN | 2 | Tunis (2) |
| Uruguay | UY | 2 | Montevideo (2) |
| Uzbekistan | UZ | 2 | Tashkent (2) |
| Venezuela | VE | 2 | Caracas (2) |
| Vietnam | VN | 6 | Ho Chi Minh City (4), Hanoi (2) |
| Yemen | YE | 2 | Sanaa (2) |
| Zambia | ZM | 2 | Lusaka (2) |

India (23), the Philippines (10), Thailand (10), and Vietnam (6) are entirely virtual. A country missing from both tables is a country Nord does not list.

## Exits with the service credentials

Port 89 (unfiltered) unless the row says otherwise; port 90 on the same host is the CyberSec-filter listener.

| Proxy host | What Nord calls it | Result |
|---|---|---|
| `ng13.proxy.nordvpn.com` | Standard, Lagos | Exit Lagos, `NG`. Addresses: `187.40.243.107`, `187.40.243.91`. Port 90: `187.40.243.95`, Lagos, `NG`. |
| `ca2287.proxy.nordvpn.com` | Standard, Montreal | Exit `187.13.223.140`, Montréal, `CA`. |
| `us13200.proxy.nordvpn.com` | Standard, Buffalo | Exit `187.13.31.175`, Buffalo, `US`. |
| `us14179.proxy.nordvpn.com` | Standard, Miami | Exit `187.13.210.157`, Miami, `US`. Announcing ASN AS137409 GSL; registered operator PacketHub United States. Station `187.13.210.26`. |
| `uk2561.proxy.nordvpn.com` | Standard, London | Exit `103.214.46.52`, London, `GB`. |
| `gh4.proxy.nordvpn.com` | Standard, virtual Accra | HTTP 200, exit Saint-Victoret, `FR`. |
| `ke3.proxy.nordvpn.com` | Standard, virtual Nairobi | HTTP 200, exit Frankfurt, `DE`. |
| `ca1690.proxy.nordvpn.com` | Dedicated IP, Toronto | HTTP 407. |
| `us2943.proxy.nordvpn.com` | Dedicated IP, Dallas | HTTP 407. |
| `us2945.proxy.nordvpn.com` | Dedicated IP, Los Angeles | HTTP 407. |
| `ca2138.proxy.nordvpn.com` with a wrong password | Standard | HTTP 407. |
| `ng13.nordvpn.com:89` (name check on) | Same machine as `ng13.proxy` | TLS hostname mismatch. No HTTP. |

## curl

curl 7.52.0 and later can use an HTTPS proxy. The scheme on `--proxy` is the scheme of the connection **to the proxy**. `https://` here means TLS to Nord, then HTTP proxy commands.

```
curl --proxy "https://ng13.proxy.nordvpn.com:89" \
     --proxy-user "$NORDVPN_PROXY_USERNAME:$NORDVPN_PROXY_PASSWORD" \
     https://ipinfo.io/json
```

`--proxy-user` keeps `:` and `@` in the password out of URL parsing. Put the password in the URL only after percent-encoding it, and prefer the separate option.

`https://ipinfo.io/json` makes curl send `CONNECT ipinfo.io:443` inside the TLS session, then do the origin TLS. An `http://` URL is sent as an absolute-form request inside the same TLS session. `--proxytunnel` forces `CONNECT` for that case too.

Leave certificate verification on. With the `.proxy.nordvpn.com` name, the public Sectigo certificate verifies. `--proxy-insecure` is what you would reach for after connecting to `{id}.nordvpn.com`, and it hides the mismatch instead of using the name on the certificate.

A quick read of the result: `country` is `NG` for `ng13`.

curl is a probe, not a workload client: every invocation opens a fresh authenticated session, so a shell loop over many URLs is exactly the churn shape the session limiter counts. Use curl to verify a pinned server and its exit, then do volume through the one-handle client built under the rules above.

Substitute `:90` only when you want the CyberSec-filtered listener. It is a separate exit address, not a fallback port for the same server; see Where to connect. For data/API traffic, keep `:89`.

For address pinning, use the client's resolver override (PHP `CURLOPT_RESOLVE`, libcurl `CURLOPT_RESOLVE`). Do not disable certificate verification to force an address; keep the hostname for SNI/certificate checks and override only the resolution.

## Python

The standard library opens the tunnel. `ssl.SSLContext.wrap_socket` on the TCP socket is the outer TLS session to Nord. Wrapping that `SSLSocket` in a second `wrap_socket` does **not** create the origin TLS: OpenSSL reads the file descriptor and sees Nord's TLS records. Use a memory BIO for the inner handshake, or hand the tunnel to a program that already speaks the proxy (curl, a browser).

The raw-socket code below shows the bytes on the wire. It is not the shape to build a workload on: it opens a fresh authenticated session per call, which is the churn the session limiter counts. Build workloads on one reused session instead, as in the second example.

Against `ng13.proxy.nordvpn.com:89` the tunnel returns HTTP 200 and a JSON body whose `country` is `NG`.

```python
import base64, socket, ssl

def tunnel(proxy_host, user, password, target, port=443, proxy_port=89, timeout=30):
    """Return (outer_tls, head_bytes) after CONNECT 200. head_bytes belong to the origin."""
    raw = socket.create_connection((proxy_host, proxy_port), timeout=timeout)
    outer = ssl.create_default_context().wrap_socket(raw, server_hostname=proxy_host)
    token = base64.b64encode(f"{user}:{password}".encode()).decode("ascii")
    outer.sendall(
        f"CONNECT {target}:{port} HTTP/1.1\r\n"
        f"Host: {target}:{port}\r\n"
        f"Proxy-Authorization: Basic {token}\r\n"
        f"\r\n".encode("ascii")
    )
    buf = b""
    while b"\r\n\r\n" not in buf:
        chunk = outer.recv(4096)
        if not chunk:
            break
        buf += chunk
    head, _, rest = buf.partition(b"\r\n\r\n")
    status = head.split(b"\r\n", 1)[0]
    if b" 200 " not in status:
        raise RuntimeError(status.decode("iso-8859-1", "replace"))
    return outer, rest

def https_get(proxy_host, user, password, host, path="/"):
    outer, rest = tunnel(proxy_host, user, password, host, 443)
    ctx = ssl.create_default_context()
    incoming, outgoing = ssl.MemoryBIO(), ssl.MemoryBIO()
    if rest:
        incoming.write(rest)
    inner = ctx.wrap_bio(incoming, outgoing, server_hostname=host)

    def spin_handshake():
        while True:
            try:
                inner.do_handshake()
                return
            except ssl.SSLWantReadError:
                data = outgoing.read()
                if data:
                    outer.sendall(data)
                enc = outer.recv(16384)
                if not enc:
                    raise ConnectionError("proxy closed during handshake")
                incoming.write(enc)

    def send(blob: bytes):
        inner.write(blob)
        data = outgoing.read()
        if data:
            outer.sendall(data)

    def recv_all() -> bytes:
        chunks = []
        while True:
            try:
                piece = inner.read(8192)
            except ssl.SSLWantReadError:
                data = outgoing.read()
                if data:
                    outer.sendall(data)
                enc = outer.recv(16384)
                if not enc:
                    break
                incoming.write(enc)
                continue
            if not piece:
                break
            chunks.append(piece)
        return b"".join(chunks)

    spin_handshake()
    send(f"GET {path} HTTP/1.1\r\nHost: {host}\r\nConnection: close\r\n\r\n".encode())
    return recv_all()
```

Libraries that already implement an HTTPS proxy take the proxy URL `https://USER:PASS@ng13.proxy.nordvpn.com:89` and hide the BIO. httpx does. urllib3 1.26 and later does, so a current `requests` install does when both the `http` and `https` proxy values use the `https://` scheme. If a library speaks cleartext HTTP to port 89, the connection dies with no status line. That failure means the library never started TLS.

The workload shape: create one session once, point it at the one pinned server, and pass that session to every request the program makes. The session holds its one connection; the credential logs in once for it, not once per request. For SOCKS5, swap the proxy URL for the `socks5h` form (a SOCKS-capable build of the library is required).

```python
import os
from urllib.parse import quote

import requests
from requests.adapters import HTTPAdapter
from requests.exceptions import ProxyError

PINNED_PROXY = "https://ng13.proxy.nordvpn.com:89"  # the one pinned server
# SOCKS5 primary instead: "socks5h://stockholm.se.socks.nordhold.net:1080"

def build_session() -> requests.Session:
    """One session for the whole workload. Build once, pass around."""
    user = os.environ.pop("NORDVPN_PROXY_USERNAME")
    password = os.environ.pop("NORDVPN_PROXY_PASSWORD")
    session = requests.Session()
    session.headers.update({"Connection": "keep-alive"})
    # Percent-encode the credentials: a password containing @, :, or /
    # would otherwise corrupt the proxy URL's host and password fields.
    proxy_url = PINNED_PROXY.replace(
        "://", f"://{quote(user, safe='')}:{quote(password, safe='')}@", 1)
    session.proxies = {"http": proxy_url, "https": proxy_url}
    # One connection, total. Every new connection is a login against a
    # 3-per-10-minutes budget, so the session holds exactly one and rides
    # it sequentially; rotation closes the session completely before a
    # replacement opens. A wider pool does not fix a throttled credential
    # — it only holds more sessions against the same limiter.
    adapter = HTTPAdapter(pool_connections=1, pool_maxsize=1)
    session.mount("https://", adapter)
    session.mount("http://", adapter)
    return session

def fetch_all(session: requests.Session, urls: list[str]) -> list[bytes]:
    """Every request rides the one session. A refused login means the
    credential was refused: report proxy_auth and stop instead of
    rotating servers. requests surfaces a CONNECT 407 as ProxyError,
    not as a response, so the refusal is caught there."""
    out = []
    for url in urls:
        try:
            resp = session.get(url, timeout=30)
        except ProxyError as exc:
            if "407" in str(exc):
                raise RuntimeError(
                    "proxy_auth: service login refused; stop; the window slides on its own"
                ) from exc
            raise
        if resp.status_code == 407:
            raise RuntimeError(
                "proxy_auth: service login refused; stop; the window slides on its own")
        resp.raise_for_status()
        out.append(resp.content)
    return out
```

Hold exactly one session with exactly one connection and ride it sequentially. Creating a session, client, or tunnel inside a per-request helper recreates the per-request login churn this example exists to avoid. On rotation, close the session completely first — then open its replacement; never two at once. If the transport supports an address override, keep the proxy hostname in the URL for TLS verification and pin the resolved IPv4 underneath it; do not replace an HTTPS proxy hostname with an IP in the URL.

## PHP and stateless web runtimes

PHP's curl extension implements both transports, but the process model matters more than the language. Under PHP-FPM, CGI, or a typical shared host, each HTTP request is handled by a process that starts with no connection cache carried over from one request to the next. A handle built inside that request is real, but it is not shared across requests. Reusing connections only within a request still leaves one authenticated session per request when the client makes many small calls.

One handle is the whole transport. The rules for PHP are just that sentence,
applied:

- **One easy handle per process, pounded steadily.** Create it once
  with `CURLOPT_PROXY`, `CURLOPT_PROXYUSERPWD`, `CURLOPT_PROXYTYPE` and
  `CURLOPT_RESOLVE` set; between requests call `curl_reset()` (clears options,
  keeps live connections, DNS state and the connection cache), set the URL,
  execute. Every origin rides the same handle. Never `curl_init()` /
  `curl_close()` per request, never a handle per origin.
- **Rotation is destroy-then-mint.** On a shed signature or a dead handle,
  unset it, set it to null and close it completely — `curl_close()`, drop
  every reference — BEFORE creating the replacement on the next exit. Two
  handles never exist at once, so the login budget is spent on real events
  only (10 per 10 minutes), and the latest connection is the only one there
  is. Keep walking forwards: note the shed exit, skip it, and mint the next
  candidate until one serves — the reference library does exactly this from
  a persisted cursor over the catalogue; shed notes never suppress the walk.
- **Every request goes straight in.** No queue, no admission wait: a request
  takes the handle, or mints it when none exists. Requests serialize on the
  one handle; request-rate pacing toward the origin lives in the caller
  (bounded waves), never in handle creation.
- **One process owns the handle.** Under PHP-FPM each request starts with an
  empty cache — a handle built there is one login per request. Put the handle
  in a single CLI worker or local relay (below) that outlives requests, and
  never fork workers to multiply handles: eight children are eight handles, eight caches,
  eight budgets. Multiple clients in one process (health, provider, helper)
  share the one handle; a per-client handle multiplies the real count.
- Pin the proxy address with `CURLOPT_RESOLVE`, as described in the one-rule
  section.
- Log `CURLINFO_NUM_CONNECTS` per transfer. Requests should outnumber new
  connections by orders of magnitude; each new connection is a login.
- For polling clients, cache or coalesce identical read-only responses for a
  few seconds. A 1.5-second poll is roughly 40 sessions per minute in a
  per-request handle; a successful-read cache removes that churn without
  rejecting requests.
- Move long or bursty work to the worker, not into a web request: an HTTP
  request that owns the workload couples client retries and request timeouts
  to handle churn, and a front proxy may end the feed before PHP's own limit
  does. That is a reason to run volume work in the worker, not a reason to
  shorten the proxy timeout.

### When the workload outlives one request

Most PHP use is one request, one script, one handle: open the tunnel, fetch,
finish. That is the normal case and the section above covers it.

A workload that keeps arriving between requests (a poller, a queue drain, many
small reads all day) needs a process that outlives them, because a handle cannot
survive a request. Three ordinary ways to get one:

- **A CLI worker that owns the handle** and answers web requests over a local
  socket.
- **A local relay**: a forwarder on `127.0.0.1` that holds the upstream tunnel,
  with the app or browser pointed at it as an ordinary HTTP proxy.
- **A durable queue**: long work is handed to a worker that runs it once,
  instead of being retried by client timeouts inside a request.

The worker is the one worth writing out, because it is the shape that keeps a
single handle (one device session) on a host that gives you no daemon.

#### The worker, concretely

It is one CLI process, started by cron, that binds a socket under your
`state_dir` and serves callers concurrently. Callers never talk to the proxy
directly; they talk to the socket. One process, one pin, one handle — never
one process per caller class. A shed destroys the handle; the next request
mints its replacement on the landing exit.

Start it idempotently, so a scheduler can call it every minute and only the
first call does anything. The library's own entry point already refuses a
second bind on a live socket, and its lock makes the check-and-bind atomic:

```bash
# every minute: start the process if it is not already serving
php /path/to/bin/nord-egress serve --config=/path/to/config.php
```

State (socket, lock, walk/catalogue state files) lives under the configured `state_dir`;
choose a path your account owns and keep it out of any document root.

The serve loop accepts connections, reads one JSON line per request, answers,
closes:

```php
<?php
// sketch of the loop the library's Server runs for you
$srv = stream_socket_server('unix://' . $socket, $errno, $errstr);
if ($srv === false) {
    fwrite(STDERR, "bind failed: $errstr\n");
    exit(1);
}
$ch = curl_init();          // ONE easy handle for the process lifetime
$base = proxy_options();    // the pinned host, credential, CURLOPT_RESOLVE
while (true) {
    $conn = @stream_socket_accept($srv, 5);
    if ($conn === false) {
        continue;          // idle tick
    }
    stream_set_timeout($conn, 5);
    $line = @fgets($conn, 1048576);
    $req = json_decode((string)$line, true);
    if (!is_array($req)) {
        fwrite($conn, json_encode(['code' => 400]) . "\n");
        fclose($conn);
        continue;
    }
    $reply = fetch_through_proxy($ch, $base, (string)$req['url']);
    fwrite($conn, json_encode($reply) . "\n");
    fclose($conn);
}
```

`fetch_through_proxy()` is the single-handle pattern at the end of this
section: `curl_reset($ch)`, set the base options plus the URL, execute. The
handle lives for the process lifetime — with one exception: rotation. On a
shed, the worker closes the handle completely (`curl_close($ch)`, drop the
reference) and only then creates its replacement on the landing exit. Never
two handles at once: the login happens once per connection the handle opens, not once
per web request, and a rotation spends exactly one.

On the web side the client is thin:

```php
<?php
function egress_call(string $url, int $timeoutS = 55): array
{
    $body = json_encode(['url' => $url]) . "\n";
    $sock = stream_socket_client('unix://' . $socket, $errno, $errstr, 2);
    if ($sock === false) {
        return ['code' => 502, 'error' => 'egress worker unavailable'];
    }
    stream_set_timeout($sock, $timeoutS);
    fwrite($sock, $body);
    $reply = fgets($sock, 4194304);
    fclose($sock);
    $out = json_decode((string)$reply, true);
    return is_array($out) ? $out : ['code' => 504, 'error' => 'egress timeout'];
}
```

The timeout on the web side must sit under the front proxy's own cut (55 s
under a ~70 s budget is the working shape), and the worker's per-operation
timeout must sit under that in turn.

#### Deploying it

1. **Start from cron**, every minute, with `--ensure`. The lock makes it
   idempotent; no other scheduler is needed.
2. **Keep the role count small and separate.** Separate the long-running
   batch work from the interactive requests, on separate sockets, so a slow
   batch read never sits in front of an interactive one. Separate roles are
   not separate handles multiplied: one process still holds exactly one handle.
3. **Keep the process long-lived; respawn after exit.** Supervision owns
   restarts: a stopped process's successor binds the socket and mints its
   one handle on first use. There is no handover, no standby handle and no
   overlapping replacement. Callers retry the same request id, so the
   restart is a retry, not an outage.
4. **Never fork the worker to make it concurrent.** A forked child gets its
   own connection cache and its own authenticated sessions. Measured on a shared lsphp host: the serial
   worker answered a ping in ~0 ms and one live read in 0.59 s; a preforked
   variant degraded the ping to a 5 s timeout and the read to 21 s. Do the
   work inside the process on its one handle, not with more
   processes.
5. **Hold the credential outside the web root.** A `600` file outside the
   document root, or the environment if the SAPI passes it. Never log it.

A minimal single-handle pattern:

```php
<?php
$proxyHost = 'stockholm.se.socks.nordhold.net';
$proxyPort = 1080;
$proxyIp = '203.0.113.10'; // resolved once and verified through a tunnel
$user = getenv('NORDVPN_PROXY_USERNAME');
$pass = getenv('NORDVPN_PROXY_PASSWORD');

$ch = curl_init();
$base = [
    CURLOPT_PROXY => "socks5h://{$proxyHost}:{$proxyPort}",
    CURLOPT_PROXYUSERPWD => $user . ':' . $pass,
    CURLOPT_PROXYTYPE => CURLPROXY_SOCKS5_HOSTNAME,
    CURLOPT_RESOLVE => ["{$proxyHost}:{$proxyPort}:{$proxyIp}"],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_MAXCONNECTS => 6, // connection cache on the one handle
];

function fetch($ch, array $base, string $url): string
{
    curl_reset($ch);
    curl_setopt_array($ch, $base + [
        CURLOPT_URL => $url,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 20,
    ]);
    $body = curl_exec($ch);
    if ($body === false) {
        throw new RuntimeException(curl_error($ch) . ' (' . curl_errno($ch) . ')');
    }
    return (string)$body;
}
```

Call `fetch()` for every request and keep `$ch` alive until the workload ends. There is no batch path with more handles: waves are bounded in the caller, and requests run in turn on the one handle, reusing its cached tunnels wave after wave. When the handle sheds or dies, unset it, set it to null and close it completely, dropping every reference before creating its replacement — two handles never exist at once.

## Chrome

Chrome will use this proxy. `--proxy-server` is `scheme://host:port`. The two schemes that matter here are `http` (cleartext to a local forwarder) and `https` (TLS to the proxy). The `https` scheme means an HTTPS proxy, which is this service. The flag has no password field. Putting `user:pass@` in that URL is not how this proxy is authenticated.

The official extension is the model to copy, whichever of the three setups below is used: it installs one proxy setting naming one pinned server, lets Chrome's own network stack own every connection and reuse them all, answers the proxy's 407 challenge with the stored service credentials whenever Chrome asks, and changes server only on a network change, a server-maintenance signal, or an explicit user action — never per tab, per request, or on a single failure. A hundred tabs then cost a handful of reused tunnels, not a hundred logins. Any local plumbing added in front of Chrome must preserve that shape: long-lived browser connections in, reused upstream tunnels out.

Three ways to point Chrome at it follow. The TLS session and the `CONNECT` under them are the exchange in the curl and Python sections.

### 1. Local forwarder, then an ordinary HTTP proxy

Chrome talks cleartext HTTP to `127.0.0.1`. A small local forwarder adds `Proxy-Authorization` and holds the TLS session to Nord. Chrome's proxy flag stays `http://`, because the TLS hop is the forwarder's job. Pointing Chrome at `https://127.0.0.1` would make Chrome try to negotiate TLS with the forwarder.

Any language can host that forwarder. It listens on `127.0.0.1`, reads the service credentials, and drops them from its own environment. Chrome's connections to it are long-lived: the browser opens a connection per origin and reuses it across requests. For each browser connection the forwarder opens one TLS session to the one pinned host, `{id}.proxy.nordvpn.com:89` (port `90` on the same host selects the CyberSec-filtered listener), with that hostname set for verification (`ssl.create_default_context().wrap_socket(..., server_hostname=proxy_host)` in Python). Inside that TLS session it writes the `CONNECT` from the wire-protocol section and, after the upstream 200, splices bytes in both directions for as long as the browser keeps the connection. One browser connection therefore costs one upstream session, and a busy window's many requests ride the connections Chrome already holds. Absolute-form `GET` and `POST` from Chrome go through the same TLS session with the same Basic header. Hop-by-hop headers (`Proxy-Authorization`, `Proxy-Connection`, `Connection`, `Transfer-Encoding`, `Keep-Alive`, `TE`, `Trailer`, `Upgrade`) are dropped on the way through, and the service `Proxy-Authorization` is added. Point the forwarder at the pinned host only; host selection happens once, when the forwarder starts, under the choosing rules above. A forwarder that re-chooses or rotates its upstream per connection recreates the session churn the limiter counts.

When Nord rejects `CONNECT`, answer Chrome with an error of the forwarder's own. HTTP 502 is the usual status. The browser then sees that status, and Nord's 407 stays in the forwarder's log. If the rejection is a login refusal, the forwarder answers that request with 502 and opens nothing new for it; it does not walk a host list looking for a server that accepts the same login, and it remembers nothing - the next request tries a fresh tunnel as usual.

Launch a separate profile. A shared profile would keep the proxy, or lose it, for the user's normal windows.

```
google-chrome-stable \
  --user-data-dir="$HOME/.cache/nord-chrome-ng" \
  --no-first-run \
  --no-default-browser-check \
  --disable-sync \
  --disable-quic \
  --password-store=basic \
  --proxy-server="http://127.0.0.1:PORT" \
  --force-webrtc-ip-handling-policy=disable_non_proxied_udp \
  --host-resolver-rules="MAP * ~NOTFOUND, EXCLUDE 127.0.0.1, EXCLUDE localhost" \
  --lang=en-NG \
  about:blank
```

What each flag is doing:

- `--user-data-dir` isolates cookies, cache, and proxy state from the daily profile.
- `--proxy-server=http://127.0.0.1:PORT` is a normal HTTP proxy with no authentication. The forwarder is the only thing that knows the service password.
- `--disable-quic` turns off HTTP/3. QUIC runs over UDP and does not go through an HTTP proxy, so with QUIC left on, some sites exit from the machine's real address.
- `--force-webrtc-ip-handling-policy=disable_non_proxied_udp` stops WebRTC ICE from publishing the host's public IP. WebRTC UDP does not pass through an HTTP proxy.
- `--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1, EXCLUDE localhost` makes Chrome refuse to resolve DNS itself. The hostname travels in `CONNECT`, and Nord resolves it. `127.0.0.1` and `localhost` stay resolvable so Chrome can reach the forwarder. This also blocks any Chrome feature that wanted a local DNS answer.
- `--lang` is cosmetic and local. It does not move the exit.

Set `TZ` in the environment of that Chrome process when the window should follow the exit country's clock. The proxy does not do that for you.

Start the forwarder first. Stop it when Chrome exits. `PORT` in the command is the port the forwarder bound.

Confirm from inside the window, at `https://ipinfo.io/json`. For `ng13` the `country` field is `NG` and the `city` field is `Lagos`. A second terminal, with no proxy, shows the machine's own address. Those two addresses differ when the path is right.

### 2. Chrome dials the HTTPS proxy itself

```
google-chrome-stable \
  --user-data-dir="$HOME/.cache/nord-chrome-ng" \
  --disable-quic \
  --proxy-server="https://ng13.proxy.nordvpn.com:89" \
  --force-webrtc-ip-handling-policy=disable_non_proxied_udp
```

Leave `--host-resolver-rules` off in this setup. That rule maps every name to "not found" except `127.0.0.1` and `localhost`, which belongs with the local forwarder, whose only TCP peer is Chrome. Here Chrome has to resolve `ng13.proxy.nordvpn.com` itself before it can open TLS to it. Origin hostnames still go out in `CONNECT`, and Nord resolves them.

Chrome opens TLS to `ng13.proxy.nordvpn.com:89`, checks the Sectigo certificate against that name, and sends `CONNECT`. Substitute port `90` for the CyberSec-filtered listener. The proxy answers 407 until the service username and password are supplied. On a desktop launch, Chrome's proxy sign-in dialog is where those credentials are typed, the same pair curl sends as `--proxy-user`.

A scripted launch cannot fill that dialog, and the password stays off the command line. The local forwarder is how an unattended window carries the credentials.

The operating system's proxy dialog is a poor place to type this. On Linux the system "HTTP proxy" and "HTTPS proxy" fields are the proxy used for those URL schemes, and the client speaks cleartext HTTP to that host and port. Port 89 closes on cleartext. The scheme that means "TLS to the proxy" is Chrome's `https://` proxy scheme, or a forwarder.

### 3. An extension, which is how the port was found

The port comes from Nord's browser extension. The official extension's source installs a PAC routing everything to `HTTPS {id}.proxy.nordvpn.com:89|90` and answers each proxy 407 with the service credentials: port 90 when Threat Protection Lite is on (the default), 89 when off. Nord's documentation leaves the port out. The sketch below is the same idea as a minimal DIY Manifest V3 equivalent: `singleProxy.scheme` is `"https"`, the host is `{id}.proxy.nordvpn.com`, and the port is `89` (or `90` for CyberSec-filtered).

`manifest.json`:

```json
{
  "manifest_version": 3,
  "name": "Nord HTTPS proxy",
  "version": "1.0",
  "permissions": ["proxy", "webRequest", "webRequestAuthProvider", "storage"],
  "host_permissions": ["<all_urls>"],
  "background": { "service_worker": "background.js" }
}
```

`background.js`:

```javascript
const HOST = "ng13.proxy.nordvpn.com";
const PORT = 89; // 90 selects the CyberSec-filtered listener

chrome.proxy.settings.set({
  value: {
    mode: "fixed_servers",
    rules: {
      singleProxy: { scheme: "https", host: HOST, port: PORT },
      bypassList: ["localhost", "127.0.0.1"]
    }
  },
  scope: "regular"
});

chrome.webRequest.onAuthRequired.addListener(
  (details, callback) => {
    if (!details.isProxy) {
      callback({});
      return;
    }
    chrome.storage.local.get(["user", "pass"], (cfg) => {
      callback({
        authCredentials: { username: cfg.user, password: cfg.pass }
      });
    });
  },
  { urls: ["<all_urls>"] },
  ["asyncBlocking"]
);
```

`webRequestAuthProvider` is the permission that lets a Manifest V3 service worker answer `onAuthRequired`. Register the listener at top level, as the sketch does, so it exists when the service worker starts. `asyncBlocking` is the extra info Chrome documents for supplying credentials from an asynchronous callback. Restrict the callback to `details.isProxy`, so a normal website login dialog is left to Chrome (`callback({})` takes no action). Write the service username and password into `chrome.storage.local` before browsing. An empty `user` or `pass` is sent as a failed login and Nord answers 407. Load the extension unpacked on a profile that has no other proxy extension.

The same leak flags from the command-line launch still apply if you care about QUIC and WebRTC. An extension that only sets `chrome.proxy` does not disable QUIC.

### What a successful Chrome window looks like

- `https://ipinfo.io/json` shows the server's country. Lagos and `NG` for `ng13`. The country is stable across reloads. The exit address on one server can still move inside the site, as the `ng13` addresses above did.
- A server from another country in the first table reports that country's code.
- A Dedicated IP host does not open the page. Nord returns 407. A forwarder that hides the upstream status shows the browser its own error, often 502.
- A virtual host loads pages and shows a different country. `gh4`, labeled Accra, reported Saint-Victoret, France.

Firefox can use the forwarder from setup 1. In Firefox's manual proxy form, set the HTTP proxy and the SSL proxy to `127.0.0.1` and the forwarder port. Firefox's "SSL proxy" is the proxy it uses when the origin URL is `https://`. That connection to the forwarder is still plain HTTP. Firefox then sends `CONNECT` with the origin hostname, and the forwarder does the TLS session to Nord.

## When it fails

| Symptom | Cause |
|---|---|
| Connection closed, no HTTP status | Cleartext was sent to port 89. The client is using an `http://` proxy scheme. A TLS handshake to port 80 on `ng13` ended with EOF. |
| TLS error, hostname mismatch, curl status `000` | The host was `{id}.nordvpn.com`. The certificate is for `*.proxy.nordvpn.com`. |
| TLS error against a private Nord CA | Port 443. On `ng13` that certificate was `CN=ng13.nordvpn.com`, issuer `CN=NordVPN CA12`. |
| HTTP 407 | The password is not the service password, or the username is not the service username, or the server's groups include `Dedicated IP`. A 407 can also arrive as a normal response to an absolute-form HTTP request; treat the status code as auth regardless of whether curl reports an error. |
| Failures mentioning "too many connections", a device limit, or `session_*` trailers | Both account meters are spent: new tunnels are logins (10 per 10 minutes per credential) and open tunnels count against the 10-device cap. Close down to the one handle, pound it steadily, and destroy it completely before minting its replacement. The window slides on its own; nothing queues and nothing sleeps. Rotating servers without destroying first, widening concurrency, or moving the workload to another credential prolongs the pressure. |
| Works in a single curl, flakes under load | Session churn: fresh authenticated sessions per request, per-call host choosing, a handle rebuilt per wave, forked workers each holding a private handle (forking defeats reuse — one process must own the one handle), a health check scanning many servers, or a short per-request timeout turning slow waves into failures and retries. Pin one server, hold one handle in one process, cap the wave width, give waves generous timeouts, pace the waves, and probe the pinned path only. |
| First calls succeed, later calls return 407 on every host | The credential is throttled, not the hosts. A login refused everywhere is an account-level signal: stop, and let the next request mint when a slot frees — the window slides on its own — then resume on the pinned server. Trying the remaining hosts only replays the refused login. A single host accepting during the burst does not prove the credential is healthy. |
| SOCKS5 server rejects the username/password | The same event as HTTP 407: the credential was refused. Apply the auth-refusal rule — stop the operation instead of walking the SOCKS host list. |
| HTTP 403, 202-empty, or 429 from the origin on every exit | The origin is blocking or throttling the exit address. This is not the proxy credential limiter; rotating the credential does not fix it. Move to a different verified exit or wait. Keep it out of the `proxy_auth` count. |
| One host accepts while several others refuse during a burst | A transient account-level storm, not proof that the remaining hosts are bad and not proof that the accepting host is healthy. Stop all work, rest the credential, then verify one host after a quiet period. |
| The same hostname resolves to different addresses across runs | DNS rotation. Resolve once, verify the exit, and pin the address for the workload with `CURLOPT_RESOLVE` or `--resolve`. |
| Works in a single PHP request, flakes when many requests arrive | A handle per PHP request is a login per request. Use a single CLI worker or local relay that owns the one handle for volume, or batch the work into one process. |
| Many handles open at once, limiter trips anyway | Every held-open handle is a device session. Keep exactly one handle per process for the workload's life; unset it, set it to null and destroy it completely before minting its replacement, and never hold two at once. |
| Long feed returns a gateway 502/504 but PHP has no error | A front proxy or gateway ended the request. Run the volume workload in a CLI worker; do not shorten the proxy timeout to fit the gateway. |
| HTTP 200, pages load, country is somewhere else | `virtual_location` is set. Ghana and Kenya did this. The country table's second list is the set that had no other kind of server. |
| Chrome shows your real IP on some sites only | QUIC is still on, or WebRTC is gathering a host candidate. Add the two Chrome flags. |
| The machine itself looks up the website name | `--host-resolver-rules` is off, or the request never reached the proxy. With the rule on, Chrome cannot resolve those names. HTTPS through the forwarder already sends the hostname in `CONNECT`. |
| `openssl` says Verification OK on `{id}.nordvpn.com:89` | Chain verification passed. Name verification was not asked for. Add `-verify_hostname {id}.nordvpn.com`. It then returns code 62. |
| Library "proxy" parameter has no effect | The URL scheme was `http://` on port 89, or the library does not implement HTTPS proxies and silently connects directly. |

## Rebuilding the mapping tables

Repeat the dump, keep servers whose technologies include `proxy_ssl`, and split them with the eligible-server rules above. Group by `locations[0].country.code` for the country tables, and by station prefix for the ASN and prefix tables. A country belongs in the first table when at least one server is eligible. It belongs in the second when it has `proxy_ssl` servers and zero eligible servers. City counts are eligible servers only.

The tables above are the fleet. When deliberately rotating, choose the replacement from the eligible set (the recommendations API is the short candidate list), verify its exit through a tunnel, and pin the new host in configuration; a retired hostname leaves the configuration at that same deliberate rotation, not before it.

City lists sort by count descending, name ascending on ties; the Dedicated IP column counts online `proxy_ssl` servers in that country carrying the Dedicated IP group and no `virtual_location` flag. Fleet and country counts in this document come from a full `/v1/servers?limit=0` download; re-run this rebuild to refresh them. The ASN table rebuilds the same way: resolve every eligible station with `dig +short <reversed-ip>.origin.asn.cymru.com TXT`, keep the longest-match record on multi-record answers, and collapse prefixes per ASN. The registered-operator column comes from a per-prefix RIR/ip-api lookup; normalize legal suffixes (`Limited`, `Ltd`, `S.A.`, `LLC`, `Pty LTD`) and spellings (`Packethub`, `DataCamp`, `M247 Europe SRL`, `Cdnext`, `Cdn77`) before grouping. The country pair table is the distinct set of network pairs seen in each country's eligible rows.

## Sources

- [NordVPN HTTPS proxy](https://www.reddit.com/r/nordvpn/comments/hvz48h/nordvpn_https_proxy/) (r/nordvpn). The public write-up. Port 443 closes immediately. Support said the HTTPS proxy existed only inside the Firefox and Chrome extensions. The extension's code uses port 89 (incomplete: port 90 when Threat Protection Lite is on; see Chrome §3). The certificate on that port is `*.proxy.nordvpn.com`.
- [Nordvpn and HTTPS Proxies](https://www.reddit.com/r/nordvpn/comments/i6j6mn/nordvpn_and_https_proxies/). Port 89, with a correction from 90. The same thread says both ports work and that one of them is CyberSec, without a reliable mapping. (The mapping is established in this document — see Where to connect.)
- [Removed HTTP Proxies](https://www.reddit.com/r/nordvpn/comments/ln48xw/removed_http_proxies/). Port 89 answers after the cleartext proxies are gone. The older API shape is `https://api.nordvpn.com/server` and `features.proxy_ssl`. The shape to use is `technologies[].identifier == "proxy_ssl"` on `/v1/servers`.
- [what is nordvpn proxy port?](https://www.reddit.com/r/nordvpn/comments/18j094w/what_is_nordvpn_proxy_port/). Ports 90, 89, 80, 8080, 443, and 1191 fail when the client uses an address taken from Nord's server tools page. curl succeeds with the `https` proxy scheme, port 89, and service credentials.
- [NordVPN is removing its HTTP proxies](https://nordvpn.com/blog/removing-http-proxies/). Cleartext HTTP proxies are gone. The replacement Nord describes is the extension. Port 89 is not in the post.
- [What open ports does NordVPN offer?](https://support.nordvpn.com/hc/en-us/articles/19684449567121-What-open-ports-does-NordVPN-offer) Covers OpenVPN, IKEv2, and NordLynx. Port 89 is absent.
- [NordVPN Proxy servers explained](https://support.nordvpn.com/hc/en-us/articles/19685375790865-NordVPN-Proxy-servers-explained). Describes the extension.
- Server API used for every count in this document: `https://api.nordvpn.com/v1/servers`, `https://api.nordvpn.com/v1/servers/countries`, `https://api.nordvpn.com/v1/technologies`.
- Announcing ASN: Team Cymru origin lookup (`dig +short <reversed-ip>.origin.asn.cymru.com TXT`) and `https://www.team-cymru.com/ip-asn-mapping`. Registered operator: `https://ip-api.com/batch`.
