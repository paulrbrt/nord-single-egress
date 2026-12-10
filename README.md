# nord-single-egress

**One egress process for a single-device VPN account.** Every worker asks it
for a request over a local socket; none of them opens its own tunnel. That is
how a NordVPN-style account — one login per window, a hard cap on concurrent
sessions — serves an entire fleet without getting throttled, penalised, or
billed for extra devices.

PHP 8.1+, `ext-curl`, no runtime dependencies. Composer-installable, and the
test suite runs offline.

```
composer require paulrbrt/nord-single-egress
```

## What this library is not

It is **standalone and application-agnostic**. It knows nothing about the
program that uses it: no domain names, no provider APIs, no business rules, no
knowledge of what a request is *for*. Its whole vocabulary is origins, exits,
tunnels, leases and logins.

That is deliberate. An application that needs something this library does not
model — retry policy, per-provider pacing, cache fallbacks, request shaping —
adapts that **outside** the library (a thin adapter in the consuming
application). A patch here for one application's special case is a bug report
against the design: it turns a reusable egress engine into a fragment of that
application.

Its only ties are the PHP standard library and `ext-curl`/`ext-json`; the
offline tests stand in for a VPN provider with a fake transport.

## The problem this solves

A single-device VPN account gives you one credential and usually two limits:

- **a session cap** — how many tunnels may be OPEN at once. This is the real
  limit on a NordVPN account: **12 simultaneous tunnels measured** (12 opened
  in under a second; 16 requests answered 4 refusals; 20 answered 8), and
- **a login rate** — how many logins per window, on providers that enforce one.
  **A NordVPN account measured on 2026-12-03 does NOT**: a full minute of logins
  at any pace was not throttled. Do not configure a rate gate for an account
  that has none: it spends the budget on healthy churn (reconnects, rotations,
  restarts) and then refuses logins the account would have allowed.

The old text here said "about one login per 60 seconds", and that was wrong for
this provider and cost a fleet real logins. The two limits are modelled
separately on purpose:

- **a session cap** (a small number of concurrent tunnels; opening more is
  treated as account sharing).

The naive shape — each worker opens its own tunnel when it needs one — spends
a login per worker, re-logs after every recycle, and walks straight into the
cap. People then buy more devices, more accounts, or more proxies to get around
a limit that is really an architecture problem.

The shape that works is the one a phone uses: **one process holds the tunnels;
everything else is a client of it.** Logins are metered in one place, warm
tunnels are reused, and a restart hands over instead of starting cold.

## What you get

| Piece | What it does |
|---|---|
| `SessionGate` | **The concurrent-session limit**: a lease per OPEN tunnel, released when it closes, reaped when a process dies. Use this when the account is limited by simultaneous tunnels (it usually is). |
| `LoginGate` | Cross-process **rate** gate: at most `login_limit` logins per `login_window_seconds`, enforced with `flock` + a state file. Only for providers that actually rate-limit logins (`login_limit: 0` disables it). |
| `Manager` | Owns the warm tunnels. Reuses a warm tunnel for its origin, bounds the set to `slots` with LRU eviction, rotates on pressure, and performs a declared handoff. |
| `CurlTransport` | The real network transport: one reusable curl handle per tunnel, keep-alive, proxy credential, HTTP/2. |
| `Server` / `Client` | A unix-socket JSON-line protocol. A worker can be restarted freely — it never held a tunnel. |
| `bin/nord-egress` | `serve`, `request`, `stats`, `handoff`, `rotate`. |

## Quick start

```bash
cp examples/config.php config.php     # then put real credentials in it
chmod 0600 config.php

bin/nord-egress serve --config=config.php          # the one process
bin/nord-egress request --config=config.php \
    --url=https://api.example.com/v1/status --json
bin/nord-egress stats --config=config.php
```

From a worker:

```php
use NordSingleEgress\Client;
use NordSingleEgress\Config;

$config = Config::fromFile('/etc/myapp/egress.php');
$client = new Client($config->socketPath);

$response = $client->request('https://api.example.com', 'GET', 'https://api.example.com/v1/status');
echo $response->status, ' ', $response->body;
```

Nothing in that snippet opens a connection to the VPN, so nothing in it can
spend a login.

## The server list maintains itself

A hand-written exit list rots, and an operator cannot tell a dead host from a
busy one. `ServerCatalog` derives the list from the provider's API instead:
one cached fetch per TTL, ETag + gzip (kilobytes, not tens of megabytes), the
last good snapshot served when the API fails, single-flight so a fleet of
processes fetches once.

`RotationLedger` decides what to do with it: each exit has a state, the evidence
that moved it, and a score. It rotates only on proof (a sustained shed window,
repeated transport deaths), never on a credential refusal, and it meters the
fleet's logins and distinct servers per hour, because the provider meters
authenticated sessions per credential. An exit held out on evidence returns
only on evidence (a successful probe or a run of good reads) - nothing in this
library rests, cools or penalises on a timer.

## A refused login (407) fails that request, nothing else

A 407 is recorded nowhere and remembered for nothing: no rest window, no
credential penalty, no parked fleet. The request that hit it fails (or rides a
warm tunnel that already stands), and the next request opens what it needs as
usual. Measured on NordVPN, a 407 follows the EXIT more often than the
credential (one client, one second, one exit serving while another refused),
and the account's real limit is concurrent tunnels, not logins - so the shape
that keeps 407 rare is architectural, not punitive: one process holds the
tunnels, the concurrent-session gate caps how many stand open, and the exit
set stays small enough that every member is known to serve.

## The rules it encodes

1. **A login is spent only when a tunnel is actually needed.** There is no
   timer that logs in: the concurrent-session gate hands out a LEASE per open
   tunnel and gives it back when the tunnel closes, so churn (reconnects,
   rotations, recycles) costs no session at all. On an account with a login
   RATE, `LoginGate` is the other half and is spent *before* the open — a failed
   open still costs what the provider saw.
2. **Reuse beats re-open.** A request to an origin with a warm tunnel rides it.
   Fresh tunnels are for new origins and for rotations only.
3. **A bound, not a pile.** `slots` caps the warm set and
   `max_concurrent_sessions` caps the OPEN tunnels (a lease per open tunnel). At
   the cap the least-recently-used tunnel is closed before a new one opens, so
   the account's session limit is respected in the normal path and a stale or
   corrupt gate fails closed rather than admitting an extra tunnel.
4. **Rotation is rare and measured.** It happens on pressure (two straight
   transport deaths, or an empty-answer wave you report) and never more often
   than `rotation_dwell_seconds`. The consumer chooses the shape:
   `rotation_mode: 'single'` (default) closes every tunnel on rotate;
   `'standby'` keeps one pre-opened alternate tunnel per origin on a
   different exit, so a rotation swaps to it with no new login and closes
   only the pressured exit. Standby needs at least two exit paths and
   session-cap headroom for serving + standby tunnels.
5. **A handoff is declared, not discovered.** `handoff()` closes every tunnel,
   releases its lease and returns the warm-up cost. On a concurrency-gated
   account the successor pays one connection round trip per tunnel (~1 s for
   the measured 12, `Handoff::parallel`) instead of one login window; on a
   rate-gated one it is `warm_origins × login window`. A recycle is a planned,
   priced event.

## Observability

`stats()` (or `nord-egress stats`) answers the questions that matter in
production:

```json
{
  "warm": [{"origin": "https://api.example.com", "exit": "nord=us-miami", "age_s": 412.7, "strikes": 0}],
  "warm_count": 1,
  "slots": 8,
  "rotations": 2,
  "gate_wait_s": 0.0,
  "sessions": {"limit": 10, "live": 2, "free": 8, "leases": []}
}
```

`handoff()` returns the successor's bill before you pay it:

```json
{"warm_origins": 3, "warmup_budget_s": 180, "warm": [...]}
```

## What this library deliberately does not decide

It moves bytes through one exit. It has no opinion about your application:

- **No budgets by default.** `request_timeout_seconds` is required, and a request
  with no timeout is refused rather than silently given one. Tuning a timeout is
  a configuration change in your project, never an edit to egress code — which
  is the point of keeping the two separate.
- **No retry policy beyond the tunnel.** A first transport failure is retried on
  the same warm tunnel; a second means the tunnel is gone, so it rotates and
  tries once more. What counts as an application failure is yours.
- **No provider knowledge.** It does not know which API you call, what a payload
  means, or how your app signs it. Any provider-specific adapter belongs in your
  code, on top of `Manager`.
- **No queue of requests.** Callers are admitted by `slots` and the login gate;
  there is no work queue inside the process, and nothing is buffered on your
  behalf.

## Runs anywhere PHP runs

This does not target shared hosting specifically. It runs on a dedicated
server, a container, a VPS, or a cheap shared plan: wherever PHP 8.1+ with
`ext-curl` runs and a long-lived foreground process is allowed.

- **No required extensions beyond `curl` and `json`.** Optional, guarded
  enhancements use `posix` (lease-owner liveness) and `pcntl` (signal
  handling in the CLI entry point) only when present; without them the
  library still runs, with lease-liveness falling back to TTL expiry.
- **One process owns the tunnels.** `serve` is foreground; supervise it with
  systemd, a supervisor, a container init, or a cron relaunch — your choice.
- **Cron-safe relaunch.** `serve` refuses to start when a live server already
  answers on the socket, so a `* * * * *` entry cannot unlink a working socket
  out from under live traffic. Use `--runtime=NN` to bound each run below the
  host's process cap:

  ```cron
  * * * * * /usr/bin/php /path/bin/nord-egress serve --runtime=55 --config=/path/config.php
  ```
- **State lives in your app directory.** The socket, the gate lock and its state
  file all live under `state_dir`; nothing needs a system path.
- Small footprint: the process holds one tunnel table and a handful of
  descriptors, so it fits a cheap shared plan alongside the website.

## Testing

```bash
composer test          # or: php tests/run.php
```

The suite uses an in-memory transport and a temporary state directory: no
network, no VPN, no credentials. It covers the gate's spacing, tunnel reuse,
slot eviction, rotation dwell, the retry ladder, and a real client/server
roundtrip over a unix socket.

## When not to use this

- **Multiple accounts.** This library meters ONE credential. If you legitimately
  have several, run one process per account and give each its own `state_dir`.
- **Per-request IP rotation.** That is the opposite shape: you want a new login
  per request, and this library is built to minimise logins.
- **A host where no long-lived process may run at all.** `serve` is a
  foreground daemon; without permission to hold one, use direct per-request
  tunnels in your own code instead.

## Notes on providers

`docs/` carries the provider notes this design was measured against, including
`nord_proxy.md` (endpoints, credential handling, what the limits actually are).
The library itself is provider-agnostic: any HTTP/SOCKS proxy with a username
and password works, because `ExitPath` is just host, port and credential.

## License

MIT.
