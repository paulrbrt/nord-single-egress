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

    // THE TWO ACCOUNT LIMITS, BOTH REAL ON NORDVPN.
    //
    // Concurrent sessions: the number of tunnels that may be OPEN at once
    // (10 devices per account, shared with your own devices). The Manager
    // holds one handle ever, so this binds across processes. 0 disables it.
    'max_concurrent_sessions' => 10,
    // How long a lease survives if the holder dies without releasing it.
    'session_lease_seconds' => 900,

    // Login rate per credential: 3 logins per 10 minutes on NordVPN. Only
    // minting the one handle spends a login, and the old handle is destroyed
    // before a new one mints, so this is a fail-fast backstop, never a queue.
    // Set 0 only when your provider provably does not rate-limit logins.
    'login_limit' => 3,
    'login_window_seconds' => 600,

    // Move the egress to a fresh process before the host kills this one.
    // 0 = never recycle on a timer (the one handle is handed over, destroyed,
    // and re-minted by the successor inside the same login rate).
    'handoff_runtime_seconds' => 0,

    // Never move the exit more often than this.
    'rotation_dwell_seconds' => 300,

    // The read budget baseline (60 s). Your decision, overridable here, per
    // request, or per transport; raising or lowering it is a one-line change
    // here, never an edit to the library.
    'request_timeout_seconds' => 60.0,

    // Which exit the first tunnel lands on.
    'pin' => 'us-miami',

    'paths' => $paths,
];
