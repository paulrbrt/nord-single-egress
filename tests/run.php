#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Offline test suite. No network, no VPN, no composer install.
 *
 *   php tests/run.php
 *
 * Exits 0 when every check passes, 1 otherwise.
 */

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'NordSingleEgress\\Tests\\')) {
        $file = $root . '/tests/' . str_replace('\\', '/', substr($class, strlen('NordSingleEgress\\Tests\\'))) . '.php';
        if (is_file($file)) {
            require $file;
        }
        return;
    }
    if (str_starts_with($class, 'NordSingleEgress\\')) {
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen('NordSingleEgress\\'))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use NordSingleEgress\AlreadyServed;
use NordSingleEgress\Client;
use NordSingleEgress\Config;
use NordSingleEgress\ConnectionLost;
use NordSingleEgress\CurlTransport;
use NordSingleEgress\EgressException;
use NordSingleEgress\ExitPath;
use NordSingleEgress\GateBusy;
use NordSingleEgress\LoginGate;
use NordSingleEgress\Manager;
use NordSingleEgress\Protocol;
use NordSingleEgress\Response;
use NordSingleEgress\RotationLedger;
use NordSingleEgress\ServerCatalog;
use NordSingleEgress\Server;
use NordSingleEgress\SessionGate;
use NordSingleEgress\Tests\FakeTransport;
use NordSingleEgress\TransportException;

$failed = 0;
$passed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $failed, $passed;
    if ($ok) {
        $passed++;
        echo "  ok   {$label}\n";
        return;
    }
    $failed++;
    echo "  FAIL {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n";
}

/** @return array<string, mixed>|null */
function decode_reply(string|false $line): ?array
{
    if ($line === false) {
        return null;
    }
    try {
        return Protocol::decodeReply($line);
    } catch (\Throwable) {
        return null;
    }
}

function tmp_dir(): string
{
    $dir = sys_get_temp_dir() . '/nse-test-' . bin2hex(random_bytes(4));
    mkdir($dir, 0770, true);
    return $dir;
}

/** @param list<ExitPath> $paths */
function config(array $paths, string $stateDir, array $overrides = []): Config
{
    return new Config(
        $paths,
        $stateDir,
        $stateDir . '/egress.sock',
        (float)($overrides['timeout'] ?? 10.0),
        (int)($overrides['login_limit'] ?? 1),
        (int)($overrides['login_window'] ?? 60),
        (int)($overrides['handoff_runtime'] ?? 0),
        (int)($overrides['dwell'] ?? 300),
        $overrides['pin'] ?? null,
        (string)($overrides['login_gate_key'] ?? 'credential'),
        (int)($overrides['max_concurrent_sessions'] ?? 0),
        (int)($overrides['session_lease_seconds'] ?? 900),
    );
}

function path(string $id): ExitPath
{
    return new ExitPath($id, 'test', '127.0.0.1', 8080, 'user', 'pass');
}

echo "config\n";
$stateDir = tmp_dir();
$cfg = Config::fromArray([
    'state_dir' => $stateDir,
    'paths' => [['id' => 'a1', 'host' => '127.0.0.1', 'port' => 8080, 'username' => 'u', 'password' => 'p']],
    'request_timeout_seconds' => 20.0,
    'pin' => 'a1',
]);
check('fromArray builds the config', $cfg->paths[0]->id === 'a1');
check('preferredPath honours the pin', $cfg->preferredPath()->id === 'a1');
check('label never carries the credential', !str_contains($cfg->paths[0]->label(), 'p'));
try {
    new Config([], $stateDir, $stateDir . '/x.sock', 10.0);
    check('empty paths rejected', false);
} catch (\InvalidArgumentException) {
    check('empty paths rejected', true);
}
$catCfg = new Config([], tmp_dir(), tmp_dir() . '/egress.sock', 10.0, 3, 600, 0, 300, null, 'credential', 10, 900, 'user', 'pass');
check('empty paths with catalogue credentials build',
    $catCfg->paths === [] && $catCfg->catalogueUsername === 'user');
$baseline = Config::fromArray([
    'state_dir' => $stateDir,
    'paths' => [['id' => 'a1', 'host' => '127.0.0.1', 'port' => 8080, 'username' => 'u', 'password' => 'p']],
]);
check('a config without a budget gets the documented baseline',
    $baseline->requestTimeoutSeconds === Config::DEFAULT_REQUEST_TIMEOUT_S,
    (string)$baseline->requestTimeoutSeconds);
check('the baseline is 60 s', Config::DEFAULT_REQUEST_TIMEOUT_S === 60.0);
check('the login rate default is the account contract (3 per 600 s)',
    $baseline->loginLimit === 3 && $baseline->loginWindowSeconds === 600);
check('the session cap default is the account device cap (10)',
    $baseline->maxConcurrentSessions === 10);
check('no timer recycle by default', $baseline->handoffRuntimeSeconds === 0);
check('the dwell and lease defaults',
    $baseline->rotationDwellSeconds === 300 && $baseline->sessionLeaseSeconds === 900);
$defaultManager = new Manager(
    Config::fromArray([
        'state_dir' => tmp_dir(),
        'paths' => [['id' => 'a1', 'host' => '127.0.0.1', 'port' => 8080, 'username' => 'u', 'password' => 'p']],
    ]),
    new LoginGate(tmp_dir(), 3, 600, 0),
    static fn (): FakeTransport => new FakeTransport(),
);
$defaultManager->request('origin-a', 'GET', 'https://example.test/defaults');
check('a manager built on library defaults holds exactly one lease',
    ($defaultManager->stats()['sessions']['live'] ?? -1) === 1,
    json_encode($defaultManager->stats()['sessions'] ?? null));
$explicit = Config::fromArray([
    'state_dir' => $stateDir,
    'paths' => [['id' => 'a1', 'host' => '127.0.0.1', 'port' => 8080, 'username' => 'u', 'password' => 'p']],
    'request_timeout_seconds' => 12.5,
]);
check('an explicit budget wins over the baseline', $explicit->requestTimeoutSeconds === 12.5);
$ctor = new ReflectionMethod(\NordSingleEgress\CurlTransport::class, '__construct');
$defaults = array_map(
    static fn (\ReflectionParameter $p): bool => $p->isDefaultValueAvailable(),
    $ctor->getParameters(),
);
check('the transport carries a connect/read baseline', $defaults[0] === true && $defaults[1] === true);

echo "login gate\n";
// A fake clock and sleep: acquire three logins at limit 1 / window 60.
$clock = 1_000.0;
$gate = new LoginGate(
    $stateDir,
    limit: 1,
    windowSeconds: 60,
    waitSeconds: 600,
    now: static function () use (&$clock): float {
        return $clock;
    },
    sleep: static function (float $s) use (&$clock): void {
        $clock += $s;
    },
);
$w1 = $gate->acquire('origin-a');
$w2 = $gate->acquire('origin-a');
$w3 = $gate->acquire('origin-a');
check('first login is free', $w1 === 0.0, (string)$w1);
check('second waits a window', abs($w2 - 60.0) < 0.01, (string)$w2);
check('third waits two windows', abs($w3 - 60.0) < 0.01, (string)$w3);
check('remaining reports the wait for the next slot', $gate->remaining('origin-a') === 60.0,
    (string)$gate->remaining('origin-a'));

$busyClock = 2_000.0;
$busy = new LoginGate(
    $stateDir,
    limit: 1,
    windowSeconds: 3600,
    waitSeconds: 5,
    now: static function () use (&$busyClock): float {
        return $busyClock;
    },
    sleep: static function (float $s) use (&$busyClock): void {
        $busyClock += $s;
    },
);
$busy->acquire('origin-b');
$busyBlocked = false;
try {
    $busy->acquire('origin-b');
} catch (GateBusy) {
    $busyBlocked = true;
}
check('gate refuses inside the wait budget', $busyBlocked);

echo "login gate: contended lock across processes\n";
// A lock held by a stuck process must not block every worker forever: the wait
// is bounded and reported as GateBusy, the error callers already handle. The
// holder is a child process that releases the lock after a second, so the old
// unbounded behaviour waits and succeeds (a failed check) instead of hanging.
if (!function_exists('pcntl_fork')) {
    echo "  skip: pcntl is not available, so the cross-process lock check is skipped\n";
} else {
    $lockDir = tmp_dir();
    $lockFile = $lockDir . '/login-gate-contended.lock';
    $marker = $lockDir . '/held';
    $pid = pcntl_fork();
    if ($pid === 0) {
        $fp = @fopen($lockFile, 'c');
        if ($fp !== false && @flock($fp, LOCK_EX)) {
            touch($marker);
            usleep(1_000_000);
        }
        exit(0);
    }
    if ($pid === -1) {
        echo "  skip: fork failed\n";
    } else {
        for ($i = 0; $i < 200 && !file_exists($marker); $i++) {
            usleep(5_000);
        }
        $lockClock = 3_000.0;
        $contended = new LoginGate(
            $lockDir,
            limit: 1,
            windowSeconds: 60,
            waitSeconds: 1,
            now: static function () use (&$lockClock): float {
                return $lockClock;
            },
            sleep: static function (float $s) use (&$lockClock): void {
                $lockClock += $s;
            },
        );
        $bounded = false;
        try {
            $contended->acquire('contended');
        } catch (GateBusy) {
            $bounded = true;
        }
        check('a lock held by another process is reported as GateBusy at the deadline', $bounded);
        @pcntl_waitpid($pid, $status);
    }
}

echo "session gate: concurrent leases, not a login rate\n";
// The real limit is how many tunnels are OPEN at once (measured: 12 on a
// NordVPN account), not how often the account logs in. A rate gate spends the
// budget on healthy churn and then refuses logins the account would allow.
$sclock = 5_000.0;
$sgate = new SessionGate(
    $stateDir,
    limit: 2,
    leaseSeconds: 60,
    waitSeconds: 0,
    now: static function () use (&$sclock): float {
        return $sclock;
    },
    sleep: static function (float $s) use (&$sclock): void {
        $sclock += $s;
    },
);
$l1 = $sgate->acquire('cred');
$l2 = $sgate->acquire('cred');
check('two concurrent leases fit a limit of two', $l1 !== '' && $l2 !== '' && $l1 !== $l2);
$blocked = false;
try {
    $sgate->acquire('cred');
} catch (GateBusy) {
    $blocked = true;
}
check('a third lease is refused while two are live', $blocked);
$status = $sgate->status('cred');
check('status counts live leases', $status['live'] === 2 && $status['free'] === 0, json_encode($status));
$sgate->release($l1, 'cred');
$l3 = $sgate->acquire('cred');
check('releasing a lease frees a slot immediately', $l3 !== '');
check('no rate: the third login is not delayed by a window',
    $sgate->status('cred')['live'] === 2);
$sclock += 61.0; // every lease expires
$l4 = $sgate->acquire('cred');
$l5 = $sgate->acquire('cred');
check('expired leases are reaped, not held forever', $l4 !== '' && $l5 !== '' && $l4 !== $l5);
$sgate->release('bogus-token', 'cred');
check('releasing an unknown lease is harmless', $sgate->status('cred')['live'] === 2);
check('a lease can be refreshed', $sgate->touch($l4, 'cred') === true);
$sgate->release($l4, 'cred');
$sgate->release($l5, 'cred');
check('release brings the fleet back to zero', $sgate->status('cred')['live'] === 0);

echo "session gate: the cap holds in one process and across processes\n";
$sgateB = new SessionGate($stateDir, limit: 3, leaseSeconds: 60, waitSeconds: 0);
$tokens = [];
for ($i = 0; $i < 3; $i++) {
    $tokens[] = $sgateB->acquire('shared');
}
$busyB = false;
try {
    $sgateB->acquire('shared');
} catch (GateBusy) {
    $busyB = true;
}
check('a fourth lease across the same state dir is refused', $busyB);
foreach ($tokens as $t) {
    $sgateB->release($t, 'shared');
}
check('shared state returns to zero', $sgateB->status('shared')['live'] === 0);
if (function_exists('pcntl_fork')) {
    // REAL multi-process proof: 3 children race one cap of 2, winners hold.
    $raceKey = 'race-' . bin2hex(random_bytes(3));
    $raceStart = $stateDir . '/race-go';
    $raceDir = $stateDir;
    $winners = 0;
    $pids = [];
    for ($i = 0; $i < 3; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            while (!file_exists($raceStart)) {
                usleep(5_000);
            }
            $gate = new SessionGate($raceDir, limit: 2, leaseSeconds: 60, waitSeconds: 0);
            try {
                $tok = $gate->acquire($raceKey);
                $hold = $raceDir . '/race-holder-' . getmypid();
                file_put_contents($hold, '1');
                usleep(400_000);
                $gate->release($tok, $raceKey);
            } catch (GateBusy) {
                exit(3);
            }
            exit(0);
        }
        if ($pid > 0) {
            $pids[] = $pid;
        }
    }
    usleep(60_000);
    if (is_dir($raceDir)) {
        touch($raceStart);
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
        if (pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0) {
            $winners++;
        }
    }
    @unlink($raceStart);
    check('three racing processes admit exactly the cap (2)', $winners === 2, (string)$winners);
}

echo "manager: reuse, one handle, rotation, handoff\n";
$stateDir = tmp_dir();
$transports = [];
$factory = static function () use (&$transports): FakeTransport {
    $t = new FakeTransport();
    $transports[] = $t;
    return $t;
};
$manager = new Manager(
    config([path('a1'), path('a2')], $stateDir, ['dwell' => 300]),
    new LoginGate($stateDir, 10, 60),
    $factory,
);

$r1 = $manager->request('origin-a', 'GET', 'https://example.test/1');
$r2 = $manager->request('origin-a', 'GET', 'https://example.test/2');
check('same origin reuses one tunnel', count($transports) === 1 && $transports[0]->openedCount() === 1);
check('both requests were served', $r1->status === 200 && $r2->status === 200);
check('two requests, one tunnel', count($transports[0]->requests) === 2);
check('warm origins lists the origin', $manager->warmOrigins() === ['origin-a']);

$manager->request('origin-b', 'GET', 'https://example.test/3');
check('a second origin rides the same handle', count($transports) === 1);

$manager->request('origin-c', 'GET', 'https://example.test/4');
check('every origin rides the one handle', count($transports) === 1
    && $manager->warmOrigins() === ['origin-a', 'origin-b', 'origin-c'],
    json_encode($manager->warmOrigins()));
check('the handle stays open across origins', $transports[0]->isOpen() === true);

for ($i = 1; $i <= 5; $i++) {
    for ($j = 1; $j <= 4; $j++) {
        $manager->request('origin-' . $i, 'GET', 'https://example.test/loop-' . $i . '-' . $j);
    }
}
check('five more origins × four requests still ride the one handle',
    count($transports) === 1 && $transports[0]->openedCount() === 1
    && count($transports[0]->requests) === 24,
    'requests=' . count($transports[0]->requests));

$stats = $manager->stats();
check('stats report the one warm handle', $stats['warm_count'] === 1);
check('stats expose rotations', array_key_exists('rotations', $stats));

$before = $manager->stats()['rotations'];
$first = $manager->rotate('test');
$second = $manager->rotate('test');
check('first rotation is allowed', $first === true);
check('a rotation inside the dwell is refused', $second === false);
check('rotations counted once', $manager->stats()['rotations'] === $before + 1);
check('rotation destroys the handle', $manager->warmOrigins() === []
    && $transports[0]->isOpen() === false);

$manager->request('origin-a', 'GET', 'https://example.test/5');
$manager->request('origin-b', 'GET', 'https://example.test/6');
$handoff = $manager->handoff();
check('handoff reports the one warm handle', $handoff->warmCount() === 1);
check('handoff budgets one paced batch', $handoff->warmupSeconds() === 60);
check('handoff destroys the handle', $manager->warmOrigins() === []
    && $transports[1]->isOpen() === false);

echo "manager: one handle ever, destroy before mint\n";
FakeTransport::reset();
$stateDir = tmp_dir();
$ohTransports = [];
$ohManager = new Manager(
    config([path('a1'), path('a2'), path('a3')], $stateDir, ['dwell' => 0, 'pin' => 'a1']),
    new LoginGate($stateDir, 10, 60),
    static function () use (&$ohTransports): FakeTransport {
        $t = new FakeTransport();
        $ohTransports[] = $t;
        return $t;
    },
);
$ohManager->request('origin-a', 'GET', 'https://example.test/o1');
$ohManager->request('origin-b', 'GET', 'https://example.test/o2');
$ohManager->request('origin-c', 'GET', 'https://example.test/o3');
check('every origin rides the one handle', count($ohTransports) === 1);
check('exactly one handle is open',
    count(array_filter($ohTransports, static fn (FakeTransport $t): bool => $t->isOpen())) === 1);
$ohManager->reportPressure('origin-a', 'empty');
check('pressure destroys the handle completely', $ohTransports[0]->isOpen() === false);
$ohManager->request('origin-a', 'GET', 'https://example.test/o4');
check('the replacement mints only after the destroy', count($ohTransports) === 2
    && $ohTransports[0]->isOpen() === false && $ohTransports[1]->isOpen() === true);
check('the destroy precedes the mint and never two are open',
    (FakeTransport::$events[1][0] ?? '') === 'close'
    && (FakeTransport::$events[1][2] ?? -1) === 0
    && (FakeTransport::$events[2][0] ?? '') === 'open'
    && FakeTransport::$maxLive === 1,
    json_encode(FakeTransport::$events));
$ohManager->handoff();
check('handoff destroys the last handle', $ohTransports[1]->isOpen() === false);

// The account login rate caps mints inside one window across rotation:
// with 3 per 600 s, the fourth mint is refused fail-fast, never queued.
$stateDir = tmp_dir();
$mbTransports = [];
$mbSleeps = 0.0;
$mbManager = new Manager(
    config([path('a1'), path('a2')], $stateDir, ['login_limit' => 3, 'login_window' => 600, 'dwell' => 0]),
    new LoginGate($stateDir, 3, 600, 0, null, static function (float $s) use (&$mbSleeps): void {
        $mbSleeps += $s;
    }),
    static function () use (&$mbTransports): FakeTransport {
        $t = new FakeTransport();
        $mbTransports[] = $t;
        return $t;
    },
);
for ($i = 1; $i <= 3; $i++) {
    $mbManager->request('origin-a', 'GET', 'https://example.test/m' . $i);
    $mbManager->rotate('test');
}
$mintBlocked = false;
try {
    $mbManager->request('origin-a', 'GET', 'https://example.test/m4');
} catch (\NordSingleEgress\GateBusy) {
    $mintBlocked = true;
}
check('mints inside one window stop at the limit, fail-fast, never slept',
    $mintBlocked && count($mbTransports) === 3 && $mbSleeps === 0.0,
    'mints=' . count($mbTransports) . ' sleeps=' . $mbSleeps);

// A successor on the same state shares the window: it mints one handle
// after the handoff, spends inside the same login window, and stops there.
$stateDir = tmp_dir();
$succGate = new LoginGate($stateDir, 3, 600, 0);
$succConfig = static fn (): Config => config(
    [path('a1'), path('a2')], $stateDir,
    ['login_limit' => 3, 'login_window' => 600, 'dwell' => 0],
);
$firstFactoryTransports = [];
$first = new Manager(
    $succConfig(),
    $succGate,
    static function () use (&$firstFactoryTransports): FakeTransport {
        $t = new FakeTransport();
        $firstFactoryTransports[] = $t;
        return $t;
    },
);
$first->request('origin-a', 'GET', 'https://example.test/h1');
$succHandoff = $first->handoff();
check('handoff declares one warm handle at the paced cost',
    $succHandoff->warmCount() === 1 && $succHandoff->warmupSeconds() === 600
    && $firstFactoryTransports[0]->isOpen() === false);
$succTransports = [];
$second = new Manager(
    $succConfig(),
    $succGate,
    static function () use (&$succTransports): FakeTransport {
        $t = new FakeTransport();
        $succTransports[] = $t;
        return $t;
    },
);
$second->request('origin-a', 'GET', 'https://example.test/h2');
$second->rotate('test');
$second->request('origin-a', 'GET', 'https://example.test/h3');
$second->rotate('test');
$succBlocked = false;
try {
    $second->request('origin-a', 'GET', 'https://example.test/h4');
} catch (\NordSingleEgress\GateBusy) {
    $succBlocked = true;
}
check('the successor spends inside the same window and stops at the limit',
    $succBlocked && count($succTransports) === 2,
    'successor mints=' . count($succTransports));

echo "manager: the walk rotates forwards, notes shed exits, resumes\n";
FakeTransport::reset();
$stateDir = tmp_dir();
$walkClock = 10_000.0;
$walkTransports = [];
$failNextOpen = false;
$catalogue = [path('w1'), path('w2'), path('w3'), path('w4')];
$walkConfig = new Config([], $stateDir, $stateDir . '/egress.sock', 10.0, 0, 60, 0, 0, null, 'credential', 0, 900, 'user', 'pass');
$walkNow = static function () use (&$walkClock): float {
    return $walkClock;
};
$walkFactory = static function () use (&$walkTransports, &$failNextOpen): FakeTransport {
    $t = new FakeTransport();
    if ($failNextOpen) {
        $t->openFailures = 1;
        $failNextOpen = false;
    }
    $walkTransports[] = $t;
    return $t;
};
$catalogueProvider = static fn (): array => $catalogue;
$walkManager = new Manager(
    $walkConfig,
    new LoginGate($stateDir, 10, 60),
    $walkFactory,
    $walkNow,
    null,
    $catalogueProvider,
);
$walkManager->request('origin-a', 'GET', 'https://example.test/walk1');
check('the walk starts at the first candidate', end($walkTransports)->exit?->id === 'w1');
$walkManager->reportPressure('origin-a', 'empty');
$walkManager->request('origin-a', 'GET', 'https://example.test/walk2');
check('the walk advances past the noted exit', end($walkTransports)->exit?->id === 'w2');
$walkManager->rotate('test');
$failNextOpen = true;
$walkManager->request('origin-a', 'GET', 'https://example.test/walk3');
check('a refused mint is destroyed, noted, and the walk continues',
    end($walkTransports)->exit?->id === 'w4'
    && $walkTransports[2]->isOpen() === false
    && FakeTransport::$maxLive === 1,
    'last=' . (end($walkTransports)->exit?->id ?? ''));
$walkManager2 = new Manager(
    $walkConfig,
    new LoginGate($stateDir, 10, 60),
    $walkFactory,
    $walkNow,
    null,
    $catalogueProvider,
);
$walkManager2->request('origin-a', 'GET', 'https://example.test/walk4');
check('the resumed walk passes over noted exits', end($walkTransports)->exit?->id === 'w2',
    'last=' . (end($walkTransports)->exit?->id ?? ''));
$walkClock = 10_000.0 + Manager::WALK_NOTE_TTL_S + 1;
$walkManager2->rotate('test');
$walkManager2->request('origin-a', 'GET', 'https://example.test/walk5');
check('expired notes clear automatically and the exit serves again',
    end($walkTransports)->exit?->id === 'w3',
    'last=' . (end($walkTransports)->exit?->id ?? ''));

// Dedicated IP and virtual-location catalogue rows never enter the walk:
// the shared credential is refused there (407) by design.
$stateDir = tmp_dir();
file_put_contents($stateDir . '/egress-catalog.json', (string)json_encode([
    'rows' => [
        'aa1.nordvpn.com' => ['status' => 'online', 'load' => 0, 'dedicated' => true, 'virtual' => false],
        'bb1.nordvpn.com' => ['status' => 'online', 'load' => 1, 'dedicated' => false, 'virtual' => true],
        'cc1.nordvpn.com' => ['status' => 'online', 'load' => 9, 'dedicated' => false, 'virtual' => false],
    ],
    'fetched_at' => time(),
    'digest' => 'seeded',
    'etag' => null,
]));
$dedTransports = [];
$dedManager = new Manager(
    new Config([], $stateDir, $stateDir . '/egress.sock', 10.0, 0, 60, 0, 0, null, 'credential', 0, 900, 'user', 'pass'),
    new LoginGate($stateDir, 10, 60),
    static function () use (&$dedTransports): FakeTransport {
        $t = new FakeTransport();
        $dedTransports[] = $t;
        return $t;
    },
);
$dedManager->request('origin-a', 'GET', 'https://example.test/ded');
check('dedicated and virtual catalogue rows are excluded from the walk',
    end($dedTransports)->exit?->id === 'cc1',
    'last=' . (end($dedTransports)->exit?->id ?? ''));

echo "manager: rotation moves the exit\n";
$stateDir = tmp_dir();
$exits = [];
$manager = new Manager(
    config([path('a1'), path('a2')], $stateDir, ['dwell' => 0, 'pin' => 'a1']),
    new LoginGate($stateDir, 10, 60),
    static function () use (&$exits): FakeTransport {
        $t = new FakeTransport();
        $exits[] = $t;
        return $t;
    },
);
$manager->request('origin-a', 'GET', 'https://example.test/before');
check('the first tunnel rides the pinned path', end($exits)->exit?->id === 'a1');
check('rotate reports the move', $manager->rotate('regression') === true);
$manager->request('origin-a', 'GET', 'https://example.test/after');
check('after rotate the next exit differs from the pinned path', end($exits)->exit?->id === 'a2');

echo "manager: selection policy is the consumer's (overridable hooks)\n";
$stateDir = tmp_dir();
$selExits = [];
$selFactory = static function () use (&$selExits): FakeTransport {
    $t = new FakeTransport();
    $selExits[] = $t;
    return $t;
};
$selManager = new class(
    config([path('a1'), path('a2'), path('a3')], $stateDir, ['dwell' => 0, 'pin' => 'a1']),
    new LoginGate($stateDir, 10, 60),
    $selFactory,
) extends Manager {
    protected function excludedServerIds(): array
    {
        return ['a1'];
    }
};
$selManager->request('origin-a', 'GET', 'https://example.test/sel1');
check('consumer exclusion beats the pin (first tunnel avoids a1)',
    end($selExits)->exit?->id === 'a2', (string)(end($selExits)->exit?->id ?? ''));
$selManager->handoff();

$stateDir = tmp_dir();
$pickExits = [];
$pickFactory = static function () use (&$pickExits): FakeTransport {
    $t = new FakeTransport();
    $pickExits[] = $t;
    return $t;
};
$pickManager = new class(
    config([path('a1'), path('a2'), path('a3')], $stateDir, ['dwell' => 0, 'pin' => 'a1']),
    new LoginGate($stateDir, 10, 60),
    $pickFactory,
) extends Manager {
    protected function pickExit(array $candidates, array $usageById, array $pressureById): ?ExitPath
    {
        return $candidates[count($candidates) - 1] ?? null;
    }
};
$pickManager->request('origin-a', 'GET', 'https://example.test/sel2');
check('consumer pickExit override chooses the exit',
    end($pickExits)->exit?->id === 'a3', (string)(end($pickExits)->exit?->id ?? ''));
$pickManager->handoff();

echo "manager: one credential, one login window\n";
$stateDir = tmp_dir();
$gateClock = 1_000.0;
$credentialGate = new LoginGate(
    $stateDir,
    limit: 1,
    windowSeconds: 60,
    waitSeconds: 600,
    now: static function () use (&$gateClock): float {
        return $gateClock;
    },
    sleep: static function (float $s) use (&$gateClock): void {
        $gateClock += $s;
    },
);
$manager = new Manager(
    config([path('a1'), path('a2')], $stateDir),
    $credentialGate,
    static fn (): FakeTransport => new FakeTransport(),
);
$manager->request('origin-a', 'GET', 'https://example.test/1');
check('the first origin spends the credential window',
    $manager->stats()['gate_wait_s'] === 60.0,
    (string)$manager->stats()['gate_wait_s']);
$beforeSecond = $gateClock;
$manager->request('origin-b', 'GET', 'https://example.test/2');
check('a second origin rides the handle — no second login, no wait',
    $gateClock === $beforeSecond,
    (string)($gateClock - $beforeSecond));
$gateConfig = config([path('a1')], tmp_dir());
check('the gate is metered per credential by default', $gateConfig->loginGateKey === 'credential');
check('the gate key is configurable', Config::fromArray([
    'state_dir' => tmp_dir(),
    'paths' => [['id' => 'a1', 'host' => '127.0.0.1', 'port' => 8080]],
    'login_gate_key' => 'tenant-1',
])->loginGateKey === 'tenant-1');

echo "manager: a cap held by another holder refuses typed\n";
// One handle per process: the cap is a fleet-wide count of live handles.
// This manager rides its single handle under the cap; a cap consumed by
// another process refuses a fresh mint, typed, never queued.
$cstate = tmp_dir();
$cTransports = [];
$cFactory = static function () use (&$cTransports): FakeTransport {
    $t = new FakeTransport();
    $cTransports[] = $t;
    return $t;
};
$cconfig = config([path('e1'), path('e2'), path('e3')], $cstate, [
    'login_limit' => 0,           // this caller asserts no provider rate limit
    'max_concurrent_sessions' => 2,
    'session_lease_seconds' => 60,
]);
$rateGate = new LoginGate($cstate, limit: 1, windowSeconds: 60, waitSeconds: 1);
$cm = new Manager($cconfig, $rateGate, $cFactory);
$c1 = $cm->request('https://a.example/x', 'GET', 'https://a.example/x');
$c2 = $cm->request('https://b.example/x', 'GET', 'https://b.example/x');
check('two origins ride one handle under a cap of two',
    $c1->status === 200 && $c2->status === 200 && count($cTransports) === 1);
// A third origin needs no second lease: the same handle
// serves it, so the fleet count stays at one.
$c3 = $cm->request('https://c.example/x', 'GET', 'https://c.example/x');
check('a third origin is served by the same handle',
    $c3->status === 200 && count($cTransports) === 1);
$stats = $cm->stats();
check('exactly one warm handle', $stats['warm_count'] === 1, (string)$stats['warm_count']);
check('stats report the live sessions', ($stats['sessions']['live'] ?? -1) === 1, json_encode($stats['sessions'] ?? null));

// A cap consumed by ANOTHER process cannot be freed from here: the refusal must
// be typed, not swallowed. (Two leases taken outside this manager.)
$cm->rotate('test'); // give this manager's leases back first
$externGate = new SessionGate($cstate, limit: 2, leaseSeconds: 60, waitSeconds: 0);
$extA = $externGate->acquire('credential');
$extB = $externGate->acquire('credential');
$fastConfig = config([path('e1'), path('e2')], $cstate, [
    'login_limit' => 0,
    'max_concurrent_sessions' => 2,
    'session_lease_seconds' => 60,
]);
$freshManager = new Manager(
    $fastConfig,
    new LoginGate($cstate, 1, 60, 1),
    static fn (): Transport => new FakeTransport(),
    null,
    new SessionGate($cstate, 2, 60, 0),
);
$capBlocked = false;
try {
    $freshManager->request('https://d.example/x', 'GET', 'https://d.example/x');
} catch (GateBusy) {
    $capBlocked = true;
}
check('a cap held by another process is a typed refusal', $capBlocked);
$externGate->release($extA, 'credential');
$externGate->release($extB, 'credential');
$cm->rotate('test');
check('rotation releases every lease', ($cm->stats()['sessions']['live'] ?? -1) === 0);
$c3 = $cm->request('https://c.example/x', 'GET', 'https://c.example/x');
check('a caller asserting no rate limit mints after rotation without gate refusal', $c3->status === 200);

echo "manager: transport failure\n";
$stateDir = tmp_dir();
$transports = [];
$manager = new Manager(
    config([path('a1')], $stateDir, ['dwell' => 0]),
    new LoginGate($stateDir, 10, 60),
    static function () use (&$transports): FakeTransport {
        $t = new FakeTransport();
        $transports[] = $t;
        return $t;
    },
);
// One failure is retried on the SAME tunnel; the caller still gets the answer.
// (Reset after construction: reassigning $manager above destructed the prior
// section's manager, whose close must not pollute this section's counters.)
FakeTransport::reset();
$manager->request('origin-a', 'GET', 'https://example.test/warm');
$transports[0]->failures = 1;
$response = $manager->request('origin-a', 'GET', 'https://example.test/retry');
check('a single transport failure is retried on the same tunnel', $response->status === 200);
check('the retry did not open a new tunnel', count($transports) === 1);

// Two straight deaths drop the tunnel and rotate (dwell 0 allows it), and the
// third attempt rides the fresh tunnel.
$transports[0]->failures = 2;
$recovered = $manager->request('origin-a', 'GET', 'https://example.test/recovered');
check('a dead tunnel is replaced and the call recovers', $recovered->status === 200);
check('the dead tunnel was replaced', count($transports) === 2, (string)count($transports));
check('a death never leaves two handles open', FakeTransport::$maxLive === 1,
    (string)FakeTransport::$maxLive);

// When the exit itself is dead, every attempt fails and the caller sees the
// transport error (three attempts, then the truth).
$deadDir = tmp_dir();
$managerDead = new Manager(
    config([path('a1')], $deadDir, ['dwell' => 0]),
    new LoginGate($deadDir, 10, 60),
    static function (): FakeTransport {
        $t = new FakeTransport();
        $t->failures = 99;
        return $t;
    },
);
$death = false;
try {
    $managerDead->request('origin-a', 'GET', 'https://example.test/dead');
} catch (TransportException) {
    $death = true;
}
check('exhausted attempts surface the transport error', $death);

echo "manager: a lost lease destroys the handle before re-minting\n";
$stateDir = tmp_dir();
$leaseClock = 1_000.0;
$lcTransports = [];
$lcManager = new Manager(
    config([path('a1'), path('a2')], $stateDir, ['login_limit' => 0, 'dwell' => 0]),
    new LoginGate($stateDir, 10, 60),
    static function () use (&$lcTransports): FakeTransport {
        $t = new FakeTransport();
        $lcTransports[] = $t;
        return $t;
    },
    null,
    new SessionGate($stateDir, 10, 60, 0, static function () use (&$leaseClock): float {
        return $leaseClock;
    }),
);
$lcManager->request('origin-a', 'GET', 'https://example.test/l1');
check('the minted handle holds a lease', count($lcTransports) === 1 && $lcTransports[0]->isOpen());
$leaseClock = 2_000.0;
check('heartbeat drops the handle whose lease expired',
    $lcManager->heartbeat() === 1 && $lcTransports[0]->isOpen() === false);
$lcManager->request('origin-a', 'GET', 'https://example.test/l2');
check('exactly one replacement mints after lease loss',
    count($lcTransports) === 2 && $lcTransports[1]->isOpen() === true);

echo "manager: exit pressure, no timers\n";
$stateDir = tmp_dir();
$pressureClock = 5_000.0;
$pressureTransports = [];
$manager = new Manager(
    config([path('a1'), path('a2')], $stateDir, ['dwell' => 30, 'pin' => 'a1']),
    new LoginGate($stateDir, 10, 60),
    static function () use (&$pressureTransports): FakeTransport {
        $t = new FakeTransport();
        $pressureTransports[] = $t;
        return $t;
    },
    static function () use (&$pressureClock): float {
        return $pressureClock;
    },
);
$manager->request('o1', 'GET', 'https://example.test/1');
check('the first tunnel rides the pin', end($pressureTransports)->exit?->id === 'a1');
check('a pressure report moves the exit', $manager->reportPressure('o1') === true);
$stats = $manager->stats();
check('pressure is recorded per exit', ($stats['pressure']['a1']['pressure'] ?? 0) === 1);
check('pressure carries no timer fields',
    !isset($stats['pressure']['a1']['cooling_until'])
    && !isset($stats['pressure']['a1']['cooling_s']));

$manager->request('o2', 'GET', 'https://example.test/2');
check('a pressured exit is passed over by the next tunnel', end($pressureTransports)->exit?->id === 'a2');
check('a second report inside the dwell does not rotate', $manager->reportPressure('o2') === false);
$stats = $manager->stats();
check('a refused report still pressures its exit', ($stats['pressure']['a2']['pressure'] ?? 0) === 1);
check('a report inside the dwell is refused, never queued', $manager->reportPressure('nobody') === false);

$pressureClock = 5_031.0;
$beforeMint = count($pressureTransports);
$manager->request('o3', 'GET', 'https://example.test/3');
check('after the dwell a request still rides the one live handle',
    count($pressureTransports) === $beforeMint && end($pressureTransports)->exit?->id === 'a2');
check('a fresh report rotates again', $manager->reportPressure('o3') === true);
$manager->request('o4', 'GET', 'https://example.test/4');
check('the less-pressured exit wins the mint', end($pressureTransports)->exit?->id === 'a1');
check('a successful open clears the exit pressure',
    ($manager->stats()['pressure']['a1']['pressure'] ?? null) === 0);

echo "protocol: long lines\n";
$longStream = fopen('php://temp', 'r+');
fwrite($longStream, str_repeat('x', 100_000) . "\n");
rewind($longStream);
$longLine = Protocol::readLine($longStream);
check('a long line is read whole, not truncated',
    strlen($longLine) === 100_001 && str_ends_with($longLine, "\n"),
    (string)strlen($longLine));
fclose($longStream);

$overStream = fopen('php://temp', 'r+');
fwrite($overStream, str_repeat('x', Protocol::MAX_LINE_BYTES + 1));
rewind($overStream);
$overMessage = '';
try {
    Protocol::readLine($overStream);
} catch (EgressException $e) {
    $overMessage = $e->getMessage();
}
check('an oversized line is a named error, not a silent cut',
    str_contains($overMessage, 'exceeds'), $overMessage);
fclose($overStream);

$halfStream = fopen('php://temp', 'r+');
fwrite($halfStream, '{"id":"half"');
rewind($halfStream);
$halfLost = false;
try {
    Protocol::readLine($halfStream);
} catch (ConnectionLost) {
    $halfLost = true;
}
check('a stream that ends mid-line is ConnectionLost', $halfLost);
fclose($halfStream);

echo "curl transport: scheme, body, pinning\n";
$proxyType = null;
try {
    $proxyType = new ReflectionMethod(CurlTransport::class, 'proxyType');
    $proxyType->setAccessible(true);
} catch (ReflectionException) {
    // Missing mapping method: the checks below fail instead of aborting.
}
check('socks5h keeps DNS at the exit',
    $proxyType !== null && $proxyType->invoke(null, 'socks5h') === CURLPROXY_SOCKS5_HOSTNAME);
check('socks5 resolves locally',
    $proxyType !== null && $proxyType->invoke(null, 'socks5') === CURLPROXY_SOCKS5);
check('http stays an HTTP proxy',
    $proxyType !== null && $proxyType->invoke(null, 'http') === CURLPROXY_HTTP);

/**
 * One request through a local listener that never answers: curl times out,
 * but the request bytes are already in the kernel buffer, so the test can
 * read exactly what would have gone on the wire. Offline, no fork.
 *
 * @param resource $listener
 */
function captured_request($listener, CurlTransport $transport, string $method, string $url, ?string $body): string
{
    try {
        $transport->request($method, $url, [], $body, 0.3);
    } catch (TransportException) {
        // expected: nothing answers the request
    }
    $conn = @stream_socket_accept($listener, 1.0);
    if ($conn === false) {
        return '';
    }
    stream_set_timeout($conn, 0, 300_000);
    $raw = '';
    while (($chunk = fread($conn, 8192)) !== false && $chunk !== '') {
        $raw .= $chunk;
    }
    fclose($conn);
    return $raw;
}

$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$listenerName = $listener !== false ? stream_socket_get_name($listener, false) : '';
[$listenerHost, $listenerPort] = explode(':', (string)$listenerName);
$transport = new CurlTransport(1.0, 1.0);
$transport->open(new ExitPath('local', 'test', '127.0.0.1', (int)$listenerPort, 'user', 'pass', 'http'));

$first = captured_request($listener, $transport, 'POST', 'http://origin.test/first', 'stale-body');
check('the first request carries its body', str_contains($first, 'stale-body'), $first);
$second = captured_request($listener, $transport, 'GET', 'http://origin.test/second', null);
check('a later GET does not carry the old body', !str_contains($second, 'stale-body'), $second);
check('a body-less request sends no Content-Length', stripos($second, 'Content-Length') === false, $second);

// Pin a hostname that cannot resolve to the verified address of the listener:
// the request only arrives if CURLOPT_RESOLVE is applied to the proxy host.
$transport->open(new ExitPath('pinned', 'test', 'pinned.invalid', (int)$listenerPort, 'user', 'pass', 'http', '127.0.0.1'));
$pinned = captured_request($listener, $transport, 'GET', 'http://origin.test/pinned', null);
check('the verified address pins the exit host',
    str_contains($pinned, 'GET http://origin.test/pinned'), $pinned);
$transport->close();
fclose($listener);


echo "server: one owner per socket\n";
$stateDir = tmp_dir();
$cfg = config([path('a1')], $stateDir);
$manager = new Manager($cfg, new LoginGate($stateDir, 10, 60), static fn (): FakeTransport => new FakeTransport());
$owner = new Server($manager, $cfg);
$owner->bind();
$second = new Server($manager, $cfg);
$refused = false;
try {
    $second->bind();
} catch (AlreadyServed) {
    $refused = true;
}
check('a second bind is refused instead of unlinking the live socket', $refused);
check('the first server still owns the path after the refused bind', Server::isServed($cfg->socketPath));
unset($owner, $second);
$successor = new Server($manager, $cfg);
$successor->bind();
check('the socket lock is released with its server', Server::isServed($cfg->socketPath));
unset($successor);

echo "server and client over a unix socket\n";
// The suite itself may use pcntl to run a server next to its client, but the
// library never does (shared hosting forbids it): when the extension is absent
// these checks are skipped, not fatal.
if (!function_exists('pcntl_fork')) {
    echo "  skip: pcntl is not available, so the socket checks are skipped\n";
} else {
    $stateDir = tmp_dir();
    $cfg = config([path('a1')], $stateDir);
    $socketPath = $cfg->socketPath;
    $pid = pcntl_fork();
    if ($pid === 0) {
        // Child: serve one process with a fake transport, exit when the parent
        // closes the socket file (the parent unlinks it in cleanup).
        $manager = new Manager($cfg, new LoginGate($stateDir, 10, 60), static fn (): FakeTransport => new FakeTransport());
        // A short read timeout so the half-line check below is quick.
        $server = new Server($manager, $cfg, 0.3);
        $server->serve();
        exit(0);
    }
    if ($pid === -1) {
        echo "  skip: fork failed\n";
    } else {
        // Parent: wait for the socket, then talk to it.
        $ready = false;
        for ($i = 0; $i < 100; $i++) {
            if (file_exists($socketPath)) {
                $ready = true;
                break;
            }
            usleep(20_000);
        }
        check('server bound its socket', $ready, $socketPath);
        check('a live server is detected (cron must not unlink it)',
            Server::isServed($socketPath), $socketPath);
        check('a path with no server reads as not served',
            !Server::isServed($socketPath . '.nope'), 'stale path');

        if ($ready) {
            $client = new Client($socketPath, 5.0);
            $response = $client->request('origin-a', 'POST', 'https://example.test/api', ['X-Test' => 'yes'], '{"hello":1}');
            check('client gets a response through the server', $response->status === 200);
            check('client receives the body', str_starts_with($response->body, '{"n":'));
            $stats = $client->stats();
            check('stats travel over the socket', $stats['warm_count'] === 1);

            // Two workers at once: the client above keeps its socket open for
            // its whole life, and so does $a below. Neither may lock the other
            // (or $b) out of the one server process.
            $a = @stream_socket_client('unix://' . $socketPath, $errno, $errstr, 2.0);
            $b = @stream_socket_client('unix://' . $socketPath, $errno, $errstr, 2.0);
            if (is_resource($a) && is_resource($b)) {
                $idA = Protocol::newId();
                $idB = Protocol::newId();
                fwrite($a, Protocol::encodeRequest($idA, 'stats', []));
                fwrite($b, Protocol::encodeRequest($idB, 'stats', []));
                stream_set_timeout($b, 2);
                $replyB = decode_reply(fgets($b));
                check('a worker that holds its socket does not lock another out',
                    $replyB !== null && $replyB['id'] === $idB, 'second worker got no reply');
                stream_set_timeout($a, 2);
                $replyA = decode_reply(fgets($a));
                check('the first worker is still served on its open socket',
                    $replyA !== null && $replyA['id'] === $idA, 'first worker got no reply');
                fclose($a);
                fclose($b);
            } else {
                check('two workers can hold sockets at once', false, 'could not open raw sockets');
            }

            // A peer that starts a line and stops must be dropped by the read
            // timeout, not hold a buffer (or the loop) forever. Last, because
            // on the old behaviour this is the connection that hangs.
            $partial = @stream_socket_client('unix://' . $socketPath, $errno, $errstr, 2.0);
            if (is_resource($partial)) {
                fwrite($partial, '{"id":"partial"');
                stream_set_timeout($partial, 3);
                $data = fread($partial, 1024);
                check('a half-written line is dropped after the read timeout',
                    $data === '' && feof($partial), 'the server kept the silent peer');
                fclose($partial);
            } else {
                check('a half-written line is dropped after the read timeout', false, 'could not open a raw socket');
            }

            // A handoff closes every tunnel, so the server must also STOP: it
            // writes the reply, then exits its loop and releases the socket so
            // a successor can bind. Keeping the socket would serve the lane
            // cold and block the successor with AlreadyServed.
            $handoff = $client->handoff();
            check('handoff travels over the socket', $handoff['warm_origins'] === 1);
            $released = false;
            for ($i = 0; $i < 100; $i++) {
                if (!Server::isServed($socketPath, 0.2)) {
                    $released = true;
                    break;
                }
                usleep(20_000);
            }
            check('a handoff releases the socket for a successor', $released);
        }

        @unlink($socketPath);
        if (function_exists('posix_kill')) {
            @posix_kill($pid, SIGTERM);
        }
        @pcntl_waitpid($pid, $status);
    }

    echo "client: a wedged server cannot hang a worker\n";
$hangDir = tmp_dir();
$hangSocket = $hangDir . '/egress.sock';
$pid = pcntl_fork();
if ($pid === 0) {
    // Child: accept, never answer.
    $srv = @stream_socket_server('unix://' . $hangSocket, $errno, $errstr);
    if ($srv !== false) {
        $peer = @stream_socket_accept($srv, 5.0);
        if ($peer !== false) {
            sleep(5);
            fclose($peer);
        }
    }
    exit(0);
}
if ($pid === -1) {
    echo "  skip: fork failed\n";
} else {
    for ($i = 0; $i < 100; $i++) {
        if (file_exists($hangSocket)) { break; }
        usleep(20_000);
    }
    $hungClient = new Client($hangSocket, 1.0);
    $started = microtime(true);
    $timedOut = false;
    try {
        $hungClient->stats();
    } catch (ConnectionLost) {
        $timedOut = true;
    }
    $elapsed = microtime(true) - $started;
    check('a server that never answers times out instead of hanging',
        $timedOut && $elapsed < 4.0, sprintf('%.2fs', $elapsed));
    @posix_kill($pid, SIGTERM);
    @pcntl_waitpid($pid, $status);
    @unlink($hangSocket);
}

echo "manager: a non-idempotent request is never replayed\n";
$nstate = tmp_dir();
$nTransports = [];
$nFactory = static function () use (&$nTransports): FakeTransport {
    $t = new FakeTransport();
    $t->failures = 9; // every request dies at the transport
    $nTransports[] = $t;
    return $t;
};
$nManager = new Manager(
    config([path('n1')], $nstate, ['login_limit' => 0]),
    new LoginGate($nstate, 1, 60),
    $nFactory,
);
$postFailed = false;
try {
    $nManager->request('origin-post', 'POST', 'https://example.test/order', [], '{}');
} catch (TransportException) {
    $postFailed = true;
}
check('a failed POST is reported, not replayed', $postFailed);
$nManager2 = new Manager(
    config([path('n2')], $nstate, ['login_limit' => 0]),
    new LoginGate($nstate, 1, 60),
    static function () use (&$nTransports): FakeTransport {
        $t = new FakeTransport();
        $t->failures = 1;
        $nTransports[] = $t;
        return $t;
    },
);
$get = $nManager2->request('origin-get', 'GET', 'https://example.test/x');
check('an idempotent GET still retries a transport blip', $get->status === 200);

echo "client: reconnect after a dropped connection\n";
    $retryDir = tmp_dir();
    $retrySocket = $retryDir . '/egress.sock';
    $pid = pcntl_fork();
    if ($pid === 0) {
        // Child: a server that restarts between two calls. The first
        // connection is accepted and closed with no answer; the second is
        // answered normally.
        $srv = @stream_socket_server('unix://' . $retrySocket, $errno, $errstr);
        if ($srv !== false) {
            $first = @stream_socket_accept($srv, 5.0);
            if ($first !== false) {
                fgets($first);
                fclose($first);
            }
            $second = @stream_socket_accept($srv, 5.0);
            if ($second !== false) {
                $line = fgets($second);
                $request = json_decode((string)$line, true);
                fwrite($second, json_encode([
                    'id' => is_array($request) ? ($request['id'] ?? '') : '',
                    'ok' => true,
                    'result' => ['status' => 200, 'headers' => [], 'body' => 'after-restart', 'seconds' => 0.0],
                ], JSON_THROW_ON_ERROR) . "\n");
                fclose($second);
            }
            fclose($srv);
        }
        exit(0);
    }
    if ($pid === -1) {
        echo "  skip: fork failed\n";
    } else {
        for ($i = 0; $i < 100 && !file_exists($retrySocket); $i++) {
            usleep(20_000);
        }
        $retryStats = null;
        try {
            $retryStats = (new Client($retrySocket, 2.0))->stats();
        } catch (\Throwable $e) {
            $retryStats = 'error: ' . $e->getMessage();
        }
        check('a read-only op is retried on a fresh socket after a lost reply',
            is_array($retryStats) && ($retryStats['status'] ?? null) === 200,
            is_array($retryStats) ? 'answered' : (string)$retryStats);
        @unlink($retrySocket);
        if (function_exists('posix_kill')) {
            @posix_kill($pid, SIGTERM);
        }
        @pcntl_waitpid($pid, $status);
    }
}

echo "client: a request that lost its reply is NOT replayed\n";
$dupeDir = tmp_dir();
$dupeSocket = $dupeDir . '/egress.sock';
$executionsFile = $dupeDir . '/executions';
$pid = pcntl_fork();
if ($pid === 0) {
    // Child: accept one connection, count the request as EXECUTED, then close
    // without answering. A replay would connect again and be counted twice.
    $srv = @stream_socket_server('unix://' . $dupeSocket, $errno, $errstr);
    if ($srv !== false) {
        $a = @stream_socket_accept($srv, 5.0);
        if ($a !== false) {
            fgets($a);
            file_put_contents($executionsFile, "x", FILE_APPEND);
            fclose($a);
        }
        $b = @stream_socket_accept($srv, 2.0);
        if ($b !== false) {
            fgets($b);
            file_put_contents($executionsFile, "x", FILE_APPEND);
            fclose($b);
        }
        fclose($srv);
    }
    exit(0);
}
if ($pid === -1) {
    echo "  skip: fork failed\n";
} else {
    for ($i = 0; $i < 100 && !file_exists($dupeSocket); $i++) {
        usleep(20_000);
    }
    $lost = false;
    try {
        (new Client($dupeSocket, 2.0))->request('origin-a', 'POST', 'https://example.test/order', [], '{}');
    } catch (ConnectionLost $e) {
        $lost = true;
    }
    @posix_kill($pid, SIGTERM);
    @pcntl_waitpid($pid, $status);
    $executions = is_file($executionsFile) ? substr_count((string)file_get_contents($executionsFile), 'x') : 0;
    check('a lost reply on a request is surfaced, not replayed', $lost && $executions === 1,
        'lost=' . ($lost ? '1' : '0') . ' executions=' . $executions);
    @unlink($dupeSocket);
    @unlink($executionsFile);
}

echo "catalog: provider list fetched, filtered, cached and never lost\n";
$cdir = tmp_dir();
$calls = [];
$fakeFetch = static function (string $url, ?string $etag, int $timeout) use (&$calls): array {
    $calls[] = [$url, $etag];
    return [200, (string)json_encode([
        ['hostname' => 'uk2044.nordvpn.com', 'status' => 'online', 'load' => 20,
         'groups' => [['title' => 'Dedicated IP']], 'specifications' => []],
        ['hostname' => 'uk2110.nordvpn.com', 'status' => 'online', 'load' => 35],
        ['hostname' => 'us8348.nordvpn.com', 'status' => 'offline', 'load' => 0],
        ['hostname' => '', 'status' => 'online'],
    ]), '"abc123"'];
};
$catalog = new ServerCatalog(
    'https://api.example.test/servers',
    $cdir . '/catalog.json',
    3600,
    ['filters[servers_technologies][identifier]' => 'proxy_ssl', 'fields[hostname]' => 'hostname'],
    $fakeFetch
);
$first = $catalog->servers();
check('catalog: parses the provider rows', count($first['rows']) === 3, (string)count($first['rows']));
check('catalog: keeps the status it was given',
    $first['rows']['us8348.nordvpn.com']['status'] === 'offline');
check('catalog: drops rows with no hostname', !isset($first['rows']['']));
check('catalog: a Dedicated IP group is flagged ineligible',
    ($first['rows']['uk2044.nordvpn.com']['dedicated'] ?? null) === true
    && ($first['rows']['uk2110.nordvpn.com']['dedicated'] ?? null) === false);
check('catalog: sends the filter and the field selection',
    str_contains($calls[0][0], 'proxy_ssl') && str_contains($calls[0][0], 'fields%5Bhostname%5D'));
check('catalog: writes a digest of the list', $first['digest'] !== '');
$second = $catalog->servers();
check('catalog: a fresh cache costs no fetch', count($calls) === 1, (string)count($calls));

$failing = new ServerCatalog(
    'https://api.example.test/servers',
    $cdir . '/catalog.json',
    1,
    [],
    static fn(string $url, ?string $etag, int $t): array => [503, '', '']
);
sleep(1);
$kept = $failing->servers();
check('catalog: a failed fetch keeps the last good list', count($kept['rows']) === 3);
check('catalog: a failed fetch is marked stale', $kept['stale'] === true);

$retag = new ServerCatalog(
    'https://api.example.test/servers',
    $cdir . '/catalog-304.json',
    1,
    [],
    static fn(string $url, ?string $etag, int $t): array => $etag === 'v1' ? [304, '', 'v1'] : [200, (string)json_encode([['hostname' => 'uk1.nordvpn.com', 'status' => 'online']]), 'v1']
);
$retag->servers();
sleep(1);
$again = $retag->servers();
check('catalog: an unchanged list is accepted with a 304', count($again['rows']) >= 1);

echo "rotation ledger: evidence rotates, refusal does not\n";
$ldir = tmp_dir();
$rclock = 1_000_000.0;
$ledger = new RotationLedger(
    $ldir . '/rotation.json',
    5, 300, 600, 6, 10,
    static function () use (&$rclock): float { return $rclock; }
);
$ledger->markVerified('e1', true);
$ledger->markServing('e1', true);
check('ledger: a verified exit is serving', $ledger->stateOf('e1') === RotationLedger::SERVING);
check('ledger: it is usable', $ledger->usable('e1'));

// four sheds are not enough, the fifth holds it
for ($i = 0; $i < 4; $i++) {
    $ledger->record('e1', RotationLedger::SHED);
}
check('ledger: four sheds keep it serving', $ledger->stateOf('e1') === RotationLedger::SERVING);
$ledger->record('e1', RotationLedger::SHED);
check('ledger: the fifth shed holds it', $ledger->stateOf('e1') === RotationLedger::HELD);
check('ledger: a held exit is not usable', !$ledger->usable('e1'));

// a credential refusal changes nothing about the exit
$before = $ledger->stateOf('e1');
$ledger->record('e1', RotationLedger::AUTH);
check('ledger: a 407 never rotates or holds an exit', $ledger->stateOf('e1') === $before);

// time passing is not evidence: a held exit returns only on a probe
$rclock += 601.0;
check('ledger: after time passes it is still not usable without a probe', !$ledger->usable('e1'));
$ledger->markVerified('e1', true);
check('ledger: a successful probe makes it warm', $ledger->usable('e1'));

// transport strikes
$ledger->markVerified('e2', true);
$ledger->markServing('e2');
for ($i = 0; $i < 2; $i++) {
    $ledger->record('e2', RotationLedger::TRANSPORT);
}
check('ledger: two transport failures keep it', $ledger->stateOf('e2') === RotationLedger::SERVING);
$ledger->record('e2', RotationLedger::TRANSPORT);
check('ledger: the third holds it', $ledger->stateOf('e2') === RotationLedger::HELD);

// login budget
$fresh = new RotationLedger(
    $ldir . '/budget.json',
    5, 300, 600, 6, 10,
    static function () use (&$rclock): float { return $rclock; }
);
$allowed = 0;
for ($i = 0; $i < 8; $i++) {
    if ($fresh->mayLogin()) {
        $fresh->noteLogin();
        $allowed++;
    }
    $rclock += 3.1;
}
check('ledger: the login budget caps a burst at five per minute', $allowed === 5, (string)$allowed);

// persistence: a new object sees the old state
$reloaded = new RotationLedger(
    $ldir . '/rotation.json',
    5, 300, 600, 6, 10,
    static function () use (&$rclock): float { return $rclock; }
);
check('ledger: state survives a restart', $reloaded->stateOf('e1') === RotationLedger::WARM);

// replacement choice never picks a serving exit
$ledger->markVerified('e3', true);
$pick = $ledger->chooseReplacement(['e1', 'e3'], ['e1']);
check('ledger: the replacement is not already serving', $pick === 'e3', (string)$pick);

echo "config: invalid gate keys and leases are refused at the boundary\n";
try {
    Config::fromArray([
        'state_dir' => tmp_dir(),
        'paths' => [['id' => 'a1', 'host' => '127.0.0.1', 'port' => 8080,
                     'username' => 'u', 'password' => 'p']],
        'login_gate_key' => '  ',
    ]);
    check('config: a blank login gate key is refused', false);
} catch (\InvalidArgumentException) {
    check('config: a blank login gate key is refused', true);
}
try {
    new Config([path('a1')], tmp_dir(), tmp_dir() . '/egress.sock', 10.0, 3, 600, 0, 300, null, 'credential', 2, 2);
    check('config: a lease shorter than the heartbeat floor is refused', false);
} catch (\InvalidArgumentException) {
    check('config: a lease shorter than the heartbeat floor is refused', true);
}
try {
    new Config([path('a1')], tmp_dir(), tmp_dir() . '/egress.sock', 10.0, 3, 600, 0, 300, null, 'credential', 10, 5);
    check('config: a lease not exceeding the request timeout is refused', false);
} catch (\InvalidArgumentException) {
    check('config: a lease not exceeding the request timeout is refused', true);
}

echo "state files: corrupt state fails closed, never reads as empty\n";
$corruptDir = tmp_dir();
file_put_contents($corruptDir . '/login-gate-credential.json', '{not json');
$corruptLogin = new LoginGate($corruptDir, 1, 60, 1);
try {
    $corruptLogin->acquire('credential');
    check('login gate: corrupt state fails closed', false);
} catch (EgressException) {
    check('login gate: corrupt state fails closed', true);
}

$corruptLedger = new RotationLedger($corruptDir . '/rotation.json');
$corruptLedger->record('e1', RotationLedger::SHED);
file_put_contents($corruptDir . '/rotation.json', '{not json');
try {
    $reloaded = new RotationLedger($corruptDir . '/rotation.json');
    check('rotation ledger: corrupt state fails closed', false);
} catch (EgressException) {
    check('rotation ledger: corrupt state fails closed', true);
}

$corruptCatalog = new ServerCatalog(
    'https://api.example.test/servers',
    $corruptDir . '/catalog.json',
    3600,
    [],
    static fn(string $url, ?string $etag, int $t): array => [200, '[]', ''],
);
file_put_contents($corruptDir . '/catalog.json', '{not json');
try {
    $corruptCatalog->servers();
    check('catalog: corrupt cache fails closed', false);
} catch (EgressException) {
    check('catalog: corrupt cache fails closed', true);
}

echo "rotation ledger: per-exit window claims\n";
$claimDir = tmp_dir();
$claimClock = 2_000_000_000.0;
$claims = new RotationLedger(
    $claimDir . '/claims.json',
    5, 300, 600, 6, 10,
    static function () use (&$claimClock): float { return $claimClock; }
);
check('claims: the first candidate under its ceiling wins',
    $claims->claimAny(['e1', 'e2'], 2, 600) === 'e1');
check('claims: still under the ceiling keeps the same exit',
    $claims->claimAny(['e1', 'e2'], 2, 600) === 'e1');
check('claims: at the ceiling the next candidate wins',
    $claims->claimAny(['e1', 'e2'], 2, 600) === 'e2');
check('claims: counts are recorded per exit',
    $claims->claimCount('e1', 600) === 2 && $claims->claimCount('e2', 600) === 1);
$reloadedClaims = new RotationLedger(
    $claimDir . '/claims.json',
    5, 300, 600, 6, 10,
    static function () use (&$claimClock): float { return $claimClock; }
);
check('claims: state survives a restart',
    $reloadedClaims->claimCount('e1', 600) === 2);
check('claims: an empty candidate list claims nothing',
    $reloadedClaims->claimAny([], 2, 600) === null);
$claimClock += 601.0;
check('claims: stamps outside the window no longer count',
    $reloadedClaims->claimCount('e1', 600) === 0);

echo "manager: a required session gate that cannot be built fails construction\n";
$brokenBase = tmp_dir();
file_put_contents($brokenBase . '/blocked', 'x'); // a file where a directory is needed
$brokenDir = $brokenBase . '/blocked/state';
try {
    new Manager(
        config([path('a1')], $brokenDir, ['login_limit' => 0, 'max_concurrent_sessions' => 2, 'session_lease_seconds' => 60]),
        new LoginGate($brokenDir, 1, 60),
        static fn (): FakeTransport => new FakeTransport(),
    );
    check('manager: an unbuildable required session gate fails loudly', false);
} catch (EgressException) {
    check('manager: an unbuildable required session gate fails loudly', true);
}

echo "source: no consumer vocabulary in the shipped classes\n";
$vocabHits = [];
foreach (glob(__DIR__ . '/../src/*.php') as $srcFile) {
    if (preg_match('/\b(betting|sportybet|sofascore|flashscore|sopascore|unifiedbook|work_as_client|ubm_data)\b/i', (string)file_get_contents($srcFile))) {
        $vocabHits[] = basename($srcFile);
    }
}
check('source: shipped classes carry no consumer vocabulary', $vocabHits === [], implode(',', $vocabHits));

echo "\n";
if ($failed === 0) {
    echo "PASS: {$passed} checks\n";
    exit(0);
}
echo "FAIL: {$failed} failed, {$passed} passed\n";
exit(1);
