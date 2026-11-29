# Changelog

All notable changes to this project. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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
