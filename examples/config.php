<?php

declare(strict_types=1);

/**
 * Example configuration.
 *
 * Catalogue mode: one handle ever. The Manager walks catalogue
 * candidates from a persisted cursor, shed exits are noted in a small
 * expiring cache, and the old handle is destroyed before a new one mints
 * (destroy-before-mint).
 *
 * Copy to config.php (gitignored) and fill the credentials from wherever you
 * keep them — environment variables, a file only your user can read, a secret
 * manager. Never commit real credentials.
 *
 *   cp examples/config.php config.php
 *   chmod 0600 config.php
 */

return [
    // Credential carried by every catalogue-built exit.
    'catalogue_username' => getenv('EGRESS_USERNAME') ?: 'replace-me',
    'catalogue_password' => getenv('EGRESS_PASSWORD') ?: 'replace-me',

    // Where the state and the socket live.
    'state_dir' => getenv('EGRESS_STATE_DIR') ?: sys_get_temp_dir() . '/nord-single-egress',

    // Never move the exit more often than this.
    'rotation_dwell_seconds' => 300,

    // The read budget baseline (60 s). Your decision, overridable here, per
    // request, or per transport; raising or lowering it is a one-line change
    // here, never an edit to the library.
    'request_timeout_seconds' => 60.0,
];
