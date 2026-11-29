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

    // One login per window, fleet-wide. This is the whole point of the
    // library: every caller queues here instead of spending its own login.
    'login_limit' => 1,
    'login_window_seconds' => 60,

    // How many warm tunnels this process may hold at once. More tunnels means
    // more logins to warm after a handoff.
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
