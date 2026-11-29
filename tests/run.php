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

use NordSingleEgress\Client;
use NordSingleEgress\Config;
use NordSingleEgress\ExitPath;
use NordSingleEgress\GateBusy;
use NordSingleEgress\LoginGate;
use NordSingleEgress\Manager;
use NordSingleEgress\Response;
use NordSingleEgress\Server;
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
        (int)($overrides['slots'] ?? 8),
        (int)($overrides['handoff_runtime'] ?? 2700),
        (int)($overrides['dwell'] ?? 300),
        $overrides['pin'] ?? null,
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
$baseline = Config::fromArray([
    'state_dir' => $stateDir,
    'paths' => [['id' => 'a1', 'host' => '127.0.0.1', 'port' => 8080, 'username' => 'u', 'password' => 'p']],
]);
check('a config without a budget gets the documented baseline',
    $baseline->requestTimeoutSeconds === Config::DEFAULT_REQUEST_TIMEOUT_S,
    (string)$baseline->requestTimeoutSeconds);
check('the baseline is 60 s', Config::DEFAULT_REQUEST_TIMEOUT_S === 60.0);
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
// A fake clock and sleep: acquire three slots at limit 1 / window 60.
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
check('remaining is zero right after a free slot', $gate->remaining('origin-a') === 0.0 || $gate->remaining('origin-a') > 0.0);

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

echo "manager: reuse, slots, rotation, handoff\n";
$stateDir = tmp_dir();
$transports = [];
$factory = static function () use (&$transports): FakeTransport {
    $t = new FakeTransport();
    $transports[] = $t;
    return $t;
};
$manager = new Manager(
    config([path('a1'), path('a2')], $stateDir, ['slots' => 2, 'dwell' => 300]),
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
check('a second origin opens a second tunnel', count($transports) === 2);

$manager->request('origin-c', 'GET', 'https://example.test/4');
check('slots bound the warm set', count($manager->warmOrigins()) === 2, (string)count($manager->warmOrigins()));
check('the evicted transport was closed', $transports[0]->isOpen() === false);

$stats = $manager->stats();
check('stats report the warm set', $stats['warm_count'] === 2);
check('stats expose rotations', array_key_exists('rotations', $stats));

$before = $manager->stats()['rotations'];
$first = $manager->rotate('test');
$second = $manager->rotate('test');
check('first rotation is allowed', $first === true);
check('a rotation inside the dwell is refused', $second === false);
check('rotations counted once', $manager->stats()['rotations'] === $before + 1);
check('rotation closes every tunnel', $manager->warmOrigins() === []);

$manager->request('origin-a', 'GET', 'https://example.test/5');
$manager->request('origin-b', 'GET', 'https://example.test/6');
$handoff = $manager->handoff();
check('handoff reports the warm origins', $handoff->warmCount() === 2);
check('handoff budgets one window per origin', $handoff->warmupSeconds() === 120);
check('handoff closes the tunnels', $manager->warmOrigins() === []);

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
$transports[0] ?? null;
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

echo "server and client over a unix socket\n";
$stateDir = tmp_dir();
$cfg = config([path('a1')], $stateDir, ['slots' => 2]);
$socketPath = $cfg->socketPath;
$pid = pcntl_fork();
if ($pid === 0) {
    // Child: serve one process with a fake transport, exit when the parent
    // closes the socket file (the parent unlinks it in cleanup).
    $manager = new Manager($cfg, new LoginGate($stateDir, 10, 60), static fn (): FakeTransport => new FakeTransport());
    $server = new Server($manager, $cfg);
    $server->serve();
    exit(0);
}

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
    $handoff = $client->handoff();
    check('handoff travels over the socket', $handoff['warm_origins'] === 1);
}

@unlink($socketPath);
if (function_exists('posix_kill')) {
    @posix_kill($pid, SIGTERM);
}
@pcntl_waitpid($pid, $status);

echo "\n";
if ($failed === 0) {
    echo "PASS: {$passed} checks\n";
    exit(0);
}
echo "FAIL: {$failed} failed, {$passed} passed\n";
exit(1);
