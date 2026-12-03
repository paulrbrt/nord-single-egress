<?php

declare(strict_types=1);

/**
 * Example configuration.
 *
 * Copy to config.php (gitignored) and fill the credentials from wherever you
 * keep them — environment variables, a file only your user can read, a secret
 * manager. Never commit real credentials.
 *
 *   cp examples/config.php config.php
 *   chmod 0600 config.php
 */

$paths = [];

// One entry per exit you are allowed to use. NordVPN gives you a host and a
// service credential; the group is only a label for logs.
foreach ([
    ['id' => 'us-miami', 'group' => 'nord', 'host' => 'us-miami.example.vpn', 'port' => 89],
    ['id' => 'uk-london', 'group' => 'nord', 'host' => 'uk-london.example.vpn', 'port' => 89],
] as $row) {
    $paths[] = [
        'id' => $row['id'],
        'group' => $row['group'],
        'host' => $row['host'],
        'port' => $row['port'],
        'username' => getenv('EGRESS_USERNAME') ?: 'service-account',
        'password' => getenv('EGRESS_PASSWORD') ?: 'replace-me',
        'scheme' => 'http',
    ];
}

return [
    // Where the gate state, the socket and the pid live.
    'state_dir' => getenv('EGRESS_STATE_DIR') ?: sys_get_temp_dir() . '/nord-single-egress',

    // THE TWO LIMITS ARE DIFFERENT; CONFIGURE THE ONE YOUR ACCOUNT HAS.
    //
    // Concurrent sessions: the number of tunnels that may be OPEN at once.
    // This is the real limit on a NordVPN account - 12 simultaneous tunnels
    // measured on 2026-12-03 (12 opened in under a second; 16 requests
    // answered 4 refusals; 20 answered 8). 0 disables the gate.
    'max_concurrent_sessions' => 10,
    // How long a lease survives if the holder dies without releasing it.
    'session_lease_seconds' => 900,

    // Login rate: only for a provider that actually rate-limits logins. A
    // NordVPN account does NOT (a full minute of logins was not throttled), so
    // set 0 there: a rate gate on such an account spends the budget on healthy
    // churn and refuses logins the account would have allowed.
    'login_limit' => 0,
    'login_window_seconds' => 60,

    // How many warm tunnels this process may hold at once. Keep it at or below
    // max_concurrent_sessions, and leave 1-2 sessions spare for a rotation.
    'slots' => 8,

    // Move the egress to a fresh process before the host kills this one.
    'handoff_runtime_seconds' => 2700,

    // Never move the exit more often than this.
    'rotation_dwell_seconds' => 300,

    // REQUIRED. The read budget is your decision, not the library's: there is
    // no default, and a request that arrives without one is refused. Raising
    // or lowering it is a one-line change here, never an edit to the library.
    'request_timeout_seconds' => 60.0,

    // Which exit the first tunnel lands on.
    'pin' => 'us-miami',

    'paths' => $paths,
];
