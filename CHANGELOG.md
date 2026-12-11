# Changelog

All notable changes to this project. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.10.0] - 2026-12-11

### Added

- **Server selection is the consumer's policy.** `Manager` is no longer
  final, and the choices it used to bake in are protected hooks:
  `candidatePaths()` (the exits new tunnels may use, in preference
  order), `excludedServerIds()` (exits the consumer excludes from its
  own evidence, e.g. chronic shedders), `pickExit()` (which candidate a
  new tunnel uses) and `pickStandby()` (which candidate a standby uses).
  The defaults reproduce the historical behaviour exactly (least-used,
  then least-pressured, walking from the pin plus the rotation cursor;
  first unpressured non-serving exit for standbys), so existing
  consumers are unaffected. A consumer that has learned better bands
  overrides the hooks in a subclass; the library itself never chooses
  servers beyond those defaults.

## [0.9.0] - 2026-12-10

### Added

- **`rotation_mode: 'standby'`** (consumer choice, default `'single'`).
  In standby mode the manager keeps one pre-opened alternate tunnel per
  origin on a different exit, so `rotate()` swaps to it with no new
  login and closes only the pressured exit's tunnels. Origins without
  alternates fall back to close-and-reopen. Single mode is unchanged.

## [0.8.0] - 2026-12-08

### Removed (breaking)

- **`AuthPenalty` is gone.** A refused login (407) rested the exit, and a
  cluster of refusals rested the whole credential behind adaptive windows.
  That manufactured multi-minute outages out of one-request failures: the
  penalty, not the provider, was the outage. A 407 now fails the request
  that hit it and is recorded nowhere - no rest, no window, no parked fleet.
- **`RotationLedger` cooldowns are gone.** The `cooldown_until` row field,
  the `COOLDOWN_S` constant and the constructor's cooldown parameter are
  removed, and the `COOLING` state is renamed `HELD`: an exit held out on
  evidence (sheds, transport deaths) returns only on evidence (a rehab
  probe or a run of good reads), never on a timer.
- **`Manager` cooling windows are gone.** Pressure reports no longer set a
  `cooling_until` timestamp; new tunnels prefer unpressured exits by score,
  and a successful open clears an exit's pressure. `stats()` pressure rows
  carry only the count.

### Changed

- The shape that keeps 407 rare is stated plainly: one process holds the
  tunnels, the concurrent-session gate caps how many stand open, and the
  exit set stays small and known-good. README and provider docs rewritten
  to match; no timer-based refusal handling remains anywhere.

### Tests

139 offline checks: the AuthPenalty suite is deleted with the class, the
ledger holds/returns on evidence pins replace the cooldown pins, and the
manager pins cover pressure-without-timers and clear-on-open.

## [0.7.0] - 2026-12-08

### Added

- **`RotationLedger::claimAny()` / `claimCount()`: per-exit window claims.**
  The caller hands the ledger its candidate exits in preference order and a
  per-exit ceiling for a rolling window; the ledger returns the first
  candidate still under its ceiling (or the least-used one when every
  candidate is at its ceiling), records the use before the caller spends the
  exit, and persists it atomically under the ledger lock. This is the
  rotation-before-evidence counter consumers previously re-implemented
  locally.

### Fixed

- **Corrupt state fails closed.** `AuthPenalty`, `LoginGate`,
  `RotationLedger` and `ServerCatalog` now throw `EgressException` on an
  unreadable, empty or malformed state file instead of reading it as empty.
  A torn write must never silently un-rest a refused credential, forget
  login stamps, drop rotation evidence, or empty the catalog.
- **`RotationLedger` mutations are locked transactions.** `record()`,
  `markVerified()`, `markServing()`, `noteLogin()`, `noteRotation()` and
  `setPinned()` now reload under a file lock, mutate, and persist atomically,
  so two processes cannot decide from stale snapshots and overwrite each
  other. Persistence writes are checked byte-for-byte, `chmod 0600`, and
  throw on failure instead of silently returning.
- **`SessionGate` validates its state directory at construction.** A gate
  whose directory cannot be created or written fails loudly when built
  instead of on first use; `Manager`'s required-gate construction therefore
  fails fast too, instead of silently degrading to an unbounded tunnel owner.
- **`Config` refuses a blank-or-whitespace `loginGateKey`.** A key of
  spaces only was accepted before and produced a state file no other
  process could find by name.
- **State files written by `LoginGate`, `AuthPenalty`, `RotationLedger` and
  `ServerCatalog` are `chmod 0600`** on the temp file before the atomic
  rename, so the visible file is never world-readable.

### Changed

- **Docs scrubbed to the standalone contract.** `docs/nord_proxy.md` carries
  no consumer vocabulary and no paths into other projects; the worker example
  uses this library's own `serve` entry point and a caller-owned `state_dir`.
  The hosting stance is stated accurately: the library runs anywhere PHP runs
  (shared hosting included, not shared hosting only), requires only `curl`
  and `json`, and uses `posix`/`pcntl` opportunistically behind guards.

### Tests

155 offline checks (was 139): config boundary refusals, corrupt-state
fail-closed reads for all four state files, per-exit window claims with
ceiling/least-used/persistence/expiry behaviour, and a required session gate
that cannot be built failing `Manager` construction.

## [0.6.0] - 2026-12-05

### Added

- **`AuthPenalty`: what a refused proxy login actually means.** A 407 follows the
  EXIT far more often than the account - measured from one client in one second:
  one exit answered a normal request while another answered 407. Treating every
  refusal as account-wide parked the whole fleet behind one exit's problem, and
  the parked fleet looked exactly like a provider outage while nothing left the
  machine. The class keeps the two decisions apart: one refused exit rests for
  `exitRestSeconds` while every other exit keeps serving, and only a CLUSTER of
  distinct exits refusing inside a short window rests the credential, with an
  adaptive window (base, doubled per fresh episode, capped). State is one locked
  JSON file shared by independent processes; the clock is injectable for tests.

### Tests

139 offline checks (was 125): exit rest vs credential rest, the cluster rule,
repeat refusals from one exit never forming a cluster, the escalation ladder and
its cap, spread-out refusals not counting, and a success clearing the exit rest.

## [0.5.0] - 2026-12-04

### Added

- **`ServerCatalog`: the server list is fetched, not maintained.** One cached
  fetch per TTL (default an hour) from the provider's API with an ETag and
  gzip, so the whole list costs kilobytes instead of tens of megabytes
  (measured: 31 KB and 0.7 s filtered, against 23 MB unfiltered). A failed
  fetch serves the last good snapshot and marks it stale - the egress layer
  never loses its list to an API hiccup - and a 304 keeps the cached rows.
  Single-flight via flock, atomic write, injectable transport for offline
  tests.
- **`RotationLedger`: the rotation state machine with its anti-thrash rules.**
  Per exit: state (candidate/verifying/warm/serving/cooling/retired), shed
  window, transport strikes, cooldown, verification evidence and a decaying
  score. It encodes what measurement proved: five sheds inside two minutes
  cool an exit; three consecutive transport failures do too; a credential
  refusal (407) never rotates or cools anything; an exit returns only on a
  successful probe, never on a timer; the fleet may open at most five logins
  per minute (three seconds apart) and rotate at most six times an hour
  across at most ten distinct servers. State is persisted and shared across
  processes so two workers cannot rotate twice.

### Tests

125 offline checks (was 103): catalog parsing, filtering, caching, 304 and
stale-on-failure; ledger shed/transport/auth semantics, login budget,
persistence and replacement choice.

## [0.4.1] - 2026-12-03

### Fixed (regressions and over-claims found by the post-release audit)

- **Cap admission no longer stalls a single-threaded server.** `Manager`'s
  internal `SessionGate` is created fail-fast (`waitSeconds: 0`): it makes one
  evict-and-retry, never a multi-second block. A 5 s wait used to freeze the
  whole serving loop whenever a new origin arrived at the cap.
- **The liveness probe can no longer fail OPEN.** `pidAlive()` is three-state:
  a lease is reaped only on PROOF of death (`posix_kill` false + `ESRCH`, or a
  missing `/proc/<pid>` when `/proc` is readable). Without posix, with
  `open_basedir`, or on any inconclusive probe an owner is treated as ALIVE, so
  a live lease is never silently freed (which disabled the cap).
- **A partially-opened tunnel is closed, not just unleased** when `open()`
  throws: releasing first could free the slot while the provider session stayed
  open.
- **`release()` checks ownership**: a same-host lease can only be returned by
  the pid that took it (a token is a capability, not a bearer pass).
- **`handoff()` tells the truth**: a concurrency-gated successor's warm-up is
  ~1 s serial (measured 12 tunnels in <1 s), not 0, and not "parallel".
- **Config coherence**: `sessionLeaseSeconds >= 3`, `sessionLeaseSeconds >
  requestTimeoutSeconds`, and `slots <= maxConcurrentSessions` when the gate is
  on.
- Stale `.tmp` state files left by a killed writer are swept on the write path.

### Tests

103 checks, including a real multi-process race (3 forks against a cap of 2)
in place of the old same-process "two processes" check.

### Deprecated

0.4.0 shipped the cap-stall and the fail-open liveness probe above; use 0.4.1.

## [0.4.0] - 2026-12-03

### Added

- **`SessionGate`: the concurrent-session limit, modelled correctly.** A lease
  per OPEN tunnel, released when the tunnel closes and reaped when a process
  dies without releasing it (`lease_seconds`). This is the limit most accounts
  actually have; a VPN account measured on 2026-12-03 allowed **12 simultaneous
  tunnels and no per-minute login rate** (12 logins in under a second; 16
  requests answered 4 refusals; 20 answered 8).
- `Config::$maxConcurrentSessions` (0 = off) and `Config::$sessionLeaseSeconds`,
  plus the `max_concurrent_sessions` / `session_lease_seconds` config keys.
- `Manager` takes a session lease per tunnel and releases it on eviction,
  rotation, handoff and destruction; it refreshes the lease while a tunnel is
  used. `stats()['sessions']` reports the live lease count.

### Changed

- **`login_limit: 0` disables the rate gate** instead of being rejected. Both
  limits now exist explicitly: the rate gate for providers that rate-limit
  logins, the session gate for providers that cap open tunnels.
- `Handoff` reports the two shapes honestly: a concurrency-gated successor
  opens its tunnels in parallel (`warmup_seconds` = 0), a rate-gated one pays
  one login window per warm origin.
- README and `examples/config.php` now state the measured limits instead of the
  old "about one login per 60 seconds" claim, which was wrong for NordVPN.

## [0.3.0] - 2026-11-30

- Rotation actually moves the exit; audit fixes across the library.

## [0.2.0] - 2026-11-29

### Added

- **Shared-hosting operation.** `serve` refuses to start when a live server
  already answers on the socket, so a cron entry can supervise it without
  unlinking a working socket; `--runtime=NN` bounds a run below the host's
  process cap. No `pcntl`/`posix`/sockets extension is required.
- README: "Runs on shared hosting" (cron pattern, one process, state in the app
  directory) and "What this library deliberately does not decide".

### Changed

- **Defaults are documented baselines, not policy.** `Config` exposes
  `DEFAULT_REQUEST_TIMEOUT_S` (60 s) and `CurlTransport` keeps 15 s connect and
  60 s read baselines, all overridable per config, request or transport. A
  project changes its own configuration to change a budget, never this library.

## [0.1.0] - 2026-11-29

First release. The API is young: treat the public surface as unstable until
`1.0.0`, and pin the version in production.

### Added

- `LoginGate` — cross-process login rationing: at most `login_limit` logins per
  `login_window_seconds`, enforced with a file lock and a state file. The slot
  is taken **before** the tunnel opens, so a failed open still counts.
- `Manager` — the single owner of warm tunnels: reuse per origin, a slot-bounded
  LRU set, pressure rotation inside a dwell, and a declared handoff that reports
  the successor's warm-up cost.
- `Transport` interface with `CurlTransport` (one keep-alive handle per tunnel,
  proxy credentials, HTTP/2) and an in-memory transport for tests.
- `Server` / `Client` / `Protocol` — JSON-line protocol over a unix socket, so a
  worker can be restarted freely without spending a login.
- `bin/nord-egress` with `serve`, `request`, `stats`, `handoff` and `rotate`.
- Offline test suite (35 checks): gate spacing, tunnel reuse, slot eviction,
  rotation dwell, the retry ladder, and a real client/server roundtrip.

[0.1.0]: https://github.com/paulrbrt/nord-single-egress/releases/tag/v0.1.0
