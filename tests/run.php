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
use NordSingleEgress\Manager;
use NordSingleEgress\MintLimitException;
use NordSingleEgress\Protocol;
use NordSingleEgress\Response;
use NordSingleEgress\RotationLedger;
use NordSingleEgress\ServerCatalog;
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
$catCfg = new Config([], tmp_dir(), tmp_dir() . '/egress.sock', 10.0, 300, null, 'user', 'pass');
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
check('the dwell default', $baseline->rotationDwellSeconds === 0);
$ctorBaseline = new Config([path('a1')], tmp_dir(), tmp_dir() . '/s.sock');
check('the Config constructor dwell default is 0', $ctorBaseline->rotationDwellSeconds === 0);
$defaultManager = new Manager(
    Config::fromArray([
        'state_dir' => tmp_dir(),
        'paths' => [['id' => 'a1', 'host' => '127.0.0.1', 'port' => 8080, 'username' => 'u', 'password' => 'p']],
    ]),
    static fn (): FakeTransport => new FakeTransport(),
);
$defaultManager->request('origin-a', 'GET', 'https://example.test/defaults');
check('a manager built on library defaults holds exactly one warm handle',
    ($defaultManager->stats()['warm_count'] ?? -1) === 1,
    json_encode($defaultManager->stats()['warm'] ?? null));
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

echo "manager: reuse, one handle, rotation\n";
$stateDir = tmp_dir();
$transports = [];
$factory = static function () use (&$transports): FakeTransport {
    $t = new FakeTransport();
    $transports[] = $t;
    return $t;
};
$manager = new Manager(
    config([path('a1'), path('a2')], $stateDir, ['dwell' => 300]),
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
check('the warm handle serves both origins after rotation', $manager->warmOrigins() !== []);

echo "manager: one handle ever, destroy before mint\n";
FakeTransport::reset();
$stateDir = tmp_dir();
$ohTransports = [];
$ohManager = new Manager(
    config([path('a1'), path('a2'), path('a3')], $stateDir, ['dwell' => 0, 'pin' => 'a1']),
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
$ohManager->drain();
check('drain after a completed destroy is a no-op', $ohManager->stats()['warm_count'] === 0);
$ohManager->request('origin-a', 'GET', 'https://example.test/o4');
check('the replacement mints only after the destroy', count($ohTransports) === 2
    && $ohTransports[0]->isOpen() === false && $ohTransports[1]->isOpen() === true);
check('the destroy precedes the mint and never two are open',
    (FakeTransport::$events[1][0] ?? '') === 'close'
    && (FakeTransport::$events[1][2] ?? -1) === 0
    && (FakeTransport::$events[2][0] ?? '') === 'open'
    && FakeTransport::$maxLive === 1,
    json_encode(FakeTransport::$events));
$ohManager->rotate('teardown');
check('teardown destroys the last handle', $ohTransports[1]->isOpen() === false);

// Rotations keep minting while the rolling mint window has slots
// (default 10 fresh sessions per 600 s). (Predecessor-closed-before-open
// ordering is pinned by the events check above.)
$stateDir = tmp_dir();
$umTransports = [];
$umManager = new Manager(
    config([path('a1'), path('a2')], $stateDir, ['dwell' => 0]),
    static function () use (&$umTransports): FakeTransport {
        $t = new FakeTransport();
        $umTransports[] = $t;
        return $t;
    },
);
for ($i = 1; $i <= 4; $i++) {
    $umManager->request('origin-a', 'GET', 'https://example.test/u' . $i);
    $umManager->rotate('test');
}
$umManager->request('origin-a', 'GET', 'https://example.test/u5');
check('mints continue across rotations inside the budget',
    count($umTransports) === 5
    && $umTransports[0]->isOpen() === false
    && $umTransports[3]->isOpen() === false
    && $umTransports[4]->isOpen() === true,
    'mints=' . count($umTransports));
$umManager->rotate('teardown');

echo "manager: the walk rotates forwards, notes shed exits, resumes\n";
FakeTransport::reset();
$stateDir = tmp_dir();
$walkClock = 10_000.0;
$walkTransports = [];
$failNextOpen = false;
$catalogue = [path('w1'), path('w2'), path('w3'), path('w4')];
$walkConfig = new Config([], $stateDir, $stateDir . '/egress.sock', 10.0, 0, null, 'user', 'pass');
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
    $walkFactory,
    $walkNow,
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
    $walkFactory,
    $walkNow,
    $catalogueProvider,
);
$walkManager2->request('origin-a', 'GET', 'https://example.test/walk4');
check('the resumed walk retries noted exits immediately (no note suppression)', end($walkTransports)->exit?->id === 'w1',
    'last=' . (end($walkTransports)->exit?->id ?? ''));
$walkClock = 10_000.0 + Manager::WALK_NOTE_TTL_S + 1;
$walkManager2->rotate('test');
$walkManager2->request('origin-a', 'GET', 'https://example.test/walk5');
check('the walk continues forwards past the last served exit',
    end($walkTransports)->exit?->id === 'w2',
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
    new Config([], $stateDir, $stateDir . '/egress.sock', 10.0, 0, null, 'user', 'pass'),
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
unset($selManager);

$stateDir = tmp_dir();
$pickExits = [];
$pickFactory = static function () use (&$pickExits): FakeTransport {
    $t = new FakeTransport();
    $pickExits[] = $t;
    return $t;
};
$pickManager = new class(
    config([path('a1'), path('a2'), path('a3')], $stateDir, ['dwell' => 0, 'pin' => 'a1']),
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
unset($pickManager);

echo "manager: transport failure\n";
$stateDir = tmp_dir();
$transports = [];
$manager = new Manager(
    config([path('a1')], $stateDir, ['dwell' => 0]),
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
// Two straight deaths record pressure on the failed exit (two-exit manager,
// so the recovery mint lands elsewhere and does not clear it).
$pressureDeathDir = tmp_dir();
$pressureDeathTransports = [];
$managerPressureDeath = new Manager(
    config([path('a1'), path('a2')], $pressureDeathDir, ['dwell' => 0, 'pin' => 'a1']),
    static function () use (&$pressureDeathTransports): FakeTransport {
        $t = new FakeTransport();
        $pressureDeathTransports[] = $t;
        return $t;
    },
);
$managerPressureDeath->request('origin-a', 'GET', 'https://example.test/warm');
$pressureDeathTransports[0]->failures = 2;
$managerPressureDeath->request('origin-a', 'GET', 'https://example.test/recovered');
check('two straight deaths record pressure on the failed exit',
    ($managerPressureDeath->stats()['pressure']['a1']['pressure'] ?? 0) >= 1,
    json_encode($managerPressureDeath->stats()['pressure']));

// The walk budget is the whole candidate pass under a deadline, not a
// fixed eight: ten refused mints do not end a request with budget left.
$budgetDir = tmp_dir();
$budgetTransports = [];
$budgetCatalogue = [];
for ($i = 1; $i <= 12; $i++) {
    $budgetCatalogue[] = path('b' . $i);
}
$budgetManager = new Manager(
    new Config([], $budgetDir, $budgetDir . '/egress.sock', 10.0, 0, null, 'user', 'pass', 50, 600.0),
    static function () use (&$budgetTransports): FakeTransport {
        $t = new FakeTransport();
        if (count($budgetTransports) < 10) {
            $t->openFailures = 1;
        }
        $budgetTransports[] = $t;
        return $t;
    },
    null,
    static fn (): array => $budgetCatalogue,
);
$budgetResponse = $budgetManager->request(
    'origin-a', 'GET', 'https://example.test/budget', [], null, 10.0, [],
    microtime(true) + 30.0,
);
check('ten refused mints do not end a request with deadline budget left',
    $budgetResponse->status === 200 && count($budgetTransports) === 11,
    'transports=' . count($budgetTransports));

// No mint into a slice too small to connect in: with a 1s deadline left a
// dead exit is tried on its first mint only, never re-minted per attempt.
$floorDir = tmp_dir();
$floorTransports = [];
$floorManager = new Manager(
    config([path('a1')], $floorDir, ['dwell' => 0]),
    static function () use (&$floorTransports): FakeTransport {
        $t = new FakeTransport();
        $t->failures = 99;
        $floorTransports[] = $t;
        return $t;
    },
);
$floorThrew = false;
try {
    $floorManager->request('origin-a', 'GET', 'https://example.test/floor', [], null, 10.0, [], microtime(true) + 1.0);
} catch (\NordSingleEgress\TransportException) {
    $floorThrew = true;
}
check('a sub-slice deadline mints once, never churns logins',
    $floorThrew && count($floorTransports) === 1,
    'transports=' . count($floorTransports));

// Post-407 cooldown: a CONNECT refusal spaces the next mint instead of
// storming logins (measured live: 9x 407 in ~70s exhausted the walk).
$coolDir = tmp_dir();
$coolTransports = [];
$coolManager = new class(
    config([path('a1'), path('a2')], $coolDir, ['dwell' => 0]),
    static function () use (&$coolTransports): FakeTransport {
        $t = new FakeTransport();
        if (count($coolTransports) === 0) {
            $t->failures = 1;
            $t->failureMessage = 'transport failure (7): CONNECT tunnel failed, response 407';
        }
        $coolTransports[] = $t;
        return $t;
    },
) extends Manager {
    protected function authCooldownSeconds(): float
    {
        return 0.3;
    }
};
$coolT0 = microtime(true);
$coolResp = $coolManager->request('origin-a', 'GET', 'https://example.test/cool');
$coolElapsed = microtime(true) - $coolT0;
check('a 407 mint waits out the cooldown, then serves on one re-mint',
    $coolResp->status === 200 && count($coolTransports) === 2 && $coolElapsed >= 0.25,
    'transports=' . count($coolTransports) . ' elapsed=' . round($coolElapsed, 2));

// Cross-request cooldown: a new caller whose first attempt needs a mint
// also waits while a 407 cooldown is armed (concurrent callers each
// starting attempt 1 stormed refusals before).
$xcDir = tmp_dir();
$xcTransports = [];
$xcManager = new class(
    config([path('a1')], $xcDir, ['dwell' => 0]),
    static function () use (&$xcTransports): FakeTransport {
        $t = new FakeTransport();
        if (count($xcTransports) === 0) {
            $t->failures = 99;
            $t->failureMessage = 'transport failure (7): CONNECT tunnel failed, response 407';
        }
        $xcTransports[] = $t;
        return $t;
    },
) extends Manager {
    protected function authCooldownSeconds(): float
    {
        return 0.3;
    }
};
$xcThrew = false;
try {
    $xcManager->request('origin-a', 'GET', 'https://example.test/x1', [], null, 2.0, [], microtime(true) + 0.001);
} catch (TransportException) {
    $xcThrew = true;
}
$xcT0 = microtime(true);
$xcResp = $xcManager->request('origin-a', 'GET', 'https://example.test/x2');
$xcElapsed = microtime(true) - $xcT0;
check('a new caller waits the armed 407 cooldown before its first mint',
    $xcThrew && $xcResp->status === 200 && $xcElapsed >= 0.25,
    'threw=' . var_export($xcThrew, true) . ' elapsed=' . round($xcElapsed, 2)
    . ' transports=' . count($xcTransports));

// When the exit itself is dead, every attempt fails and the caller sees the
// transport error (three attempts, then the truth).
$deadDir = tmp_dir();
$managerDead = new Manager(
    config([path('a1')], $deadDir, ['dwell' => 0]),
    static function (): FakeTransport {
        $t = new FakeTransport();
        $t->failures = 99;
        return $t;
    },
);
$death = false;
$deathMessage = '';
try {
    $managerDead->request('origin-a', 'GET', 'https://example.test/dead');
} catch (TransportException $e) {
    $death = true;
    $deathMessage = $e->getMessage();
}
check('exhausted attempts surface the transport error', $death);
check('the failure message names the exit that failed',
    str_contains($deathMessage, '[exit=a1]'), $deathMessage);

echo "manager: exit pressure, no timers\n";
$stateDir = tmp_dir();
$pressureClock = 5_000.0;
$pressureTransports = [];
$manager = new Manager(
    config([path('a1'), path('a2')], $stateDir, ['dwell' => 30, 'pin' => 'a1']),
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

// A pressured exit is passed over while an unpressured one remains, even
// when the walk cursor lands on it again.
$skipDir = tmp_dir();
$skipTransports = [];
$skipManager = new Manager(
    config([path('a1'), path('a2'), path('a3')], $skipDir, ['dwell' => 0, 'pin' => 'a1']),
    static function () use (&$skipTransports): FakeTransport {
        $t = new FakeTransport();
        $skipTransports[] = $t;
        return $t;
    },
);
$skipManager->request('o1', 'GET', 'https://example.test/s1');
$skipManager->reportPressure('o1', 'empty');
$skipManager->request('o2', 'GET', 'https://example.test/s2');
$skipManager->rotate('test');
$skipManager->request('o3', 'GET', 'https://example.test/s3');
$skipManager->rotate('test');
$skipManager->request('o4', 'GET', 'https://example.test/s4');
check('a pressured exit is skipped for an unpressured one',
    end($skipTransports)->exit?->id === 'a2',
    'last=' . (end($skipTransports)->exit?->id ?? ''));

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
$curlSrc = (string)file_get_contents(__DIR__ . '/../src/CurlTransport.php');
check('the curl multi keeps per-origin tunnels instead of forcing one connection',
    !str_contains($curlSrc, 'CURLMOPT_MAX_TOTAL_CONNECTIONS'));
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
$yields = 0;
$transport->setYieldCallback(static function () use (&$yields): void {
    $yields++;
});
captured_request($listener, $transport, 'GET', 'http://origin.test/slow', null);
check('the poll loop yields while a transfer waits', $yields > 0, (string)$yields);
$transport->setYieldCallback(null);

// Deferred close: two fibers in flight on the one multi; a sibling
// rotation (close) must not abort either transfer. The multi closes only
// after the last in-flight request finishes.
$transport->setYieldCallback(static function (): void {
    \Fiber::suspend();
});
$respA = null;
$respB = null;
$fiberA = new \Fiber(static function () use ($transport, &$respA): void {
    $respA = $transport->request('GET', 'http://origin.test/deferred-a', [], null, 2.0);
});
$fiberB = new \Fiber(static function () use ($transport, &$respB): void {
    $respB = $transport->request('GET', 'http://origin.test/deferred-b', [], null, 2.0);
});
$fiberA->start();
$fiberB->start();
check('deferred close: both fibers are in flight on the one multi',
    $transport->inFlightRequests() === 2, (string)$transport->inFlightRequests());
$transport->close();
check('deferred close: close waits for in-flight transfers',
    $transport->isClosing() && $transport->isOpen() && CurlTransport::liveHandles() === 1);
stream_set_blocking($listener, false);
$guard = 0;
while ((!$fiberA->isTerminated() || !$fiberB->isTerminated()) && $guard++ < 300) {
    $conn = @stream_socket_accept($listener, 0.0);
    if ($conn !== false) {
        stream_set_timeout($conn, 0, 200000);
        $raw = '';
        while (!str_contains($raw, "\r\n\r\n")
            && ($chunk = fread($conn, 8192)) !== false && $chunk !== '') {
            $raw .= $chunk;
        }
        fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
        fclose($conn);
    }
    if (!$fiberA->isTerminated()) {
        $fiberA->resume();
    }
    if (!$fiberB->isTerminated()) {
        $fiberB->resume();
    }
}
stream_set_blocking($listener, true);
check('deferred close: co-tenant transfers complete untouched',
    $fiberA->isTerminated() && $fiberB->isTerminated()
    && ($respA?->body ?? '') === 'ok' && ($respB?->body ?? '') === 'ok',
    'guard=' . $guard);
check('deferred close: the multi closes after the last transfer drains',
    !$transport->isOpen() && CurlTransport::liveHandles() === 0
    && $transport->inFlightRequests() === 0);
$transport->setYieldCallback(null);
$transport->close();
fclose($listener);


echo "transport: one tunnel ever, released before mint\n";
$multiProp = new ReflectionProperty(CurlTransport::class, 'multi');
$multiProp->setAccessible(true);
$single = new CurlTransport(1.0, 1.0);
$single->open(new ExitPath('h1', 'test', '127.0.0.1', 8080, 'u', 'p'));
$firstMulti = $multiProp->getValue($single);
$firstWeak = WeakReference::create($firstMulti);
unset($firstMulti);
check('transport: exactly one live tunnel after open',
    CurlTransport::liveHandles() === 1 && $firstWeak->get() instanceof CurlMultiHandle);
$second = new CurlTransport(1.0, 1.0);
$blockedSecond = false;
try {
    $second->open(new ExitPath('h2', 'test', '127.0.0.1', 8080, 'u', 'p'));
} catch (TransportException $e) {
    $blockedSecond = str_contains($e->getMessage(), 'single-connection');
}
check('transport: a second live tunnel is refused',
    $blockedSecond && CurlTransport::liveHandles() === 1);
$single->close();
gc_collect_cycles();
check('transport: close unsets and nulls the multi and releases it',
    $multiProp->getValue($single) === null
    && $firstWeak->get() === null
    && CurlTransport::liveHandles() === 0);
$second->open(new ExitPath('h2', 'test', '127.0.0.1', 8080, 'u', 'p'));
check('transport: a replacement mints only after the old tunnel is gone',
    $multiProp->getValue($second) instanceof CurlMultiHandle
    && $firstWeak->get() === null
    && CurlTransport::liveHandles() === 1);
$catalogBlocked = new ServerCatalog('http://127.0.0.1:1/servers', '', 3600, [], null, 1.0);
$catalogBlockedRows = $catalogBlocked->servers();
check('transport: a catalog fetch takes the same single-handle slot',
    $catalogBlockedRows['rows'] === []
    && ($catalogBlockedRows['stale'] ?? false) === true
    && CurlTransport::liveHandles() === 1);
$second->close();
check('transport: close returns the live count to zero',
    CurlTransport::liveHandles() === 0);

echo "server: one owner per socket\n";
$stateDir = tmp_dir();
$cfg = config([path('a1')], $stateDir);
$manager = new Manager($cfg, static fn (): FakeTransport => new FakeTransport());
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
        $manager = new Manager($cfg, static fn (): FakeTransport => new FakeTransport());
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

            // A stopped server releases the socket so a successor can bind:
            // kill-and-respawn is the restart model, no handover op.
            if (function_exists('posix_kill')) {
                @posix_kill($pid, SIGTERM);
            }
            $released = false;
            for ($i = 0; $i < 100; $i++) {
                if (!Server::isServed($socketPath, 0.2)) {
                    $released = true;
                    break;
                }
                usleep(20_000);
            }
            check('a stopped server releases the socket for a successor', $released);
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
    config([path('n1')], $nstate),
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
    config([path('n2')], $nstate),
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

echo "state files: corrupt state fails closed, never reads as empty\n";
$corruptDir = tmp_dir();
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

echo "manager: rolling mint budget\n";
check('the default mint limit is 10 fresh sessions',
    Config::DEFAULT_MINT_LIMIT === 10);
check('the default mint window is 600 s',
    Config::DEFAULT_MINT_WINDOW_S === 600.0);
$parsedMint = Config::fromArray([
    'state_dir' => tmp_dir(),
    'paths' => [['id' => 'a1', 'host' => '127.0.0.1', 'port' => 8080, 'username' => 'u', 'password' => 'p']],
    'mint_limit' => 3,
    'mint_window_seconds' => 45.0,
]);
check('fromArray carries the mint budget',
    $parsedMint->mintLimit === 3 && $parsedMint->mintWindowSeconds === 45.0);
$badLimit = false;
try {
    new Config([path('a1')], tmp_dir(), tmp_dir() . '/s.sock', 10.0, 0, null, null, null, 0);
} catch (\InvalidArgumentException) {
    $badLimit = true;
}
check('a mint limit below one is rejected', $badLimit);
$badWindow = false;
try {
    new Config([path('a1')], tmp_dir(), tmp_dir() . '/s.sock', 10.0, 0, null, null, null, 1, 0.0);
} catch (\InvalidArgumentException) {
    $badWindow = true;
}
check('a non-positive mint window is rejected', $badWindow);

$mintDir = tmp_dir();
$mintClock = 50_000.0;
$mintTransports = [];
$mintFactory = static function () use (&$mintTransports): FakeTransport {
    $t = new FakeTransport();
    $mintTransports[] = $t;
    return $t;
};
$mintNow = static function () use (&$mintClock): float {
    return $mintClock;
};
$mintManager = new Manager(
    new Config([path('a1'), path('a2')], $mintDir, $mintDir . '/egress.sock', 10.0, 0, null, null, null, 3, 60.0),
    $mintFactory,
    $mintNow
);
for ($i = 1; $i <= 3; $i++) {
    $mintManager->request('origin-a', 'GET', 'https://example.test/mint' . $i);
    $mintManager->rotate('test');
}
check('three fresh mints inside the window are allowed',
    count($mintTransports) === 3);
$blocked = null;
try {
    $mintManager->request(
        'origin-a', 'GET', 'https://example.test/mint4', [], null, 5.0, [],
        $mintClock + 5.0
    );
} catch (MintLimitException $e) {
    $blocked = $e;
}
check('a fresh mint past the rolling limit is refused with MintLimitException',
    $blocked instanceof MintLimitException && count($mintTransports) === 3,
    $blocked instanceof MintLimitException ? $blocked->getMessage() : 'no exception');
check('the refusal carries limit, window and retry time',
    $blocked instanceof MintLimitException
    && $blocked->mintLimit === 3
    && $blocked->mintWindowSeconds === 60.0
    && $blocked->retryAfterSeconds > 0.0);
$mintStats = $mintManager->stats();
check('stats report the rolling mint window',
    $mintStats['mint_limit'] === 3
    && $mintStats['mint_window_seconds'] === 60.0
    && $mintStats['mints_in_window'] === 3
    && $mintStats['next_mint_at'] === $mintClock + 60.0,
    json_encode([
        $mintStats['mints_in_window'],
        $mintStats['next_mint_at'],
        $mintStats['last_mint_at'],
    ]));
check('the window is persisted to the state dir',
    is_file($mintDir . '/mint-window.json')
    && count((array)(
        json_decode((string)file_get_contents($mintDir . '/mint-window.json'), true)['mints'] ?? []
    )) === 3);

// A fresh Manager on the same state dir sees the persisted window: a
// restart cannot forget how many sessions were just spent.
$mintTransports = [];
$mintManager2 = new Manager(
    new Config([path('a1'), path('a2')], $mintDir, $mintDir . '/egress.sock', 10.0, 0, null, null, null, 3, 60.0),
    $mintFactory,
    $mintNow
);
$blockedAfterRestart = null;
try {
    $mintManager2->request(
        'origin-a', 'GET', 'https://example.test/mint5', [], null, 5.0, [],
        $mintClock + 5.0
    );
} catch (MintLimitException $e) {
    $blockedAfterRestart = $e;
}
check('the persisted window survives a restart',
    $blockedAfterRestart instanceof MintLimitException
    && count($mintTransports) === 0,
    $blockedAfterRestart instanceof MintLimitException
        ? $blockedAfterRestart->getMessage() : 'no exception');

// Once the oldest mint leaves the window the next fresh mint is allowed.
$mintClock += 60.01;
$mintManager2->request(
    'origin-a', 'GET', 'https://example.test/mint6', [], null, 5.0, [],
    $mintClock + 5.0
);
check('a slot frees when the oldest mint leaves the window',
    count($mintTransports) === 1
    && $mintManager2->stats()['mints_in_window'] === 1);

// A caller with enough deadline waits for the next slot instead of failing.
$waitDir = tmp_dir();
$waitClock = 70_000.0;
$waitTransports = [];
$waitNow = static function () use (&$waitClock): float {
    return $waitClock;
};
$waitAdvancer = static function (float $until) use (&$waitClock): void {
    $waitClock = $until;
};
$waitManager = new class(
    new Config([path('a1')], $waitDir, $waitDir . '/egress.sock', 10.0, 0, null, null, null, 1, 30.0),
    static function () use (&$waitTransports): FakeTransport {
        $t = new FakeTransport();
        $waitTransports[] = $t;
        return $t;
    },
    $waitNow,
    null,
    $waitAdvancer
) extends Manager {
    private \Closure $advancer;

    public function __construct(
        Config $config,
        callable $factory,
        \Closure $now,
        ?callable $catalogueProvider,
        \Closure $advancer
    ) {
        $this->advancer = $advancer;
        parent::__construct($config, $factory, $now, $catalogueProvider);
    }

    protected function waitMintWindow(float $until, ?float $deadlineEpoch = null): void
    {
        ($this->advancer)($until);
    }
};
$waitManager->request('origin-a', 'GET', 'https://example.test/wait1');
$waitManager->rotate('test');
$waitT0 = $waitClock;
$waitResp = $waitManager->request(
    'origin-a', 'GET', 'https://example.test/wait2', [], null, 5.0, [],
    $waitT0 + 100.0
);
check('a caller with enough deadline waits for the next slot and mints',
    $waitResp->status === 200
    && count($waitTransports) === 2
    && $waitClock >= $waitT0 + 30.0,
    'transports=' . count($waitTransports) . ' clock=' . ($waitClock - $waitT0));

// A failed fresh mint still spends its slot (the reservation is persisted
// before open): a restart cannot forget the attempt.
$failMintDir = tmp_dir();
$failMintClock = 80_000.0;
$failMintTransports = [];
$failMintManager = new Manager(
    new Config([path('a1')], $failMintDir, $failMintDir . '/egress.sock', 10.0, 0, null, null, null, 1, 60.0),
    static function () use (&$failMintTransports): FakeTransport {
        $t = new FakeTransport();
        if (count($failMintTransports) === 0) {
            $t->openFailures = 1;
        }
        $failMintTransports[] = $t;
        return $t;
    },
    static function () use (&$failMintClock): float {
        return $failMintClock;
    }
);
$failMinted = false;
try {
    $failMintManager->request(
        'origin-a', 'GET', 'https://example.test/failmint', [], null, 5.0, [],
        $failMintClock + 5.0
    );
} catch (\Throwable) {
    $failMinted = true;
}
$failMintBlocked = false;
try {
    $failMintManager->request(
        'origin-a', 'GET', 'https://example.test/failmint2', [], null, 5.0, [],
        $failMintClock + 5.0
    );
} catch (MintLimitException) {
    $failMintBlocked = true;
}
check('a failed fresh mint still spends its window slot',
    $failMinted && $failMintBlocked && count($failMintTransports) === 1,
    'transports=' . count($failMintTransports));

// A corrupt mint window fails closed: no transport is minted.
$corruptMintDir = tmp_dir();
file_put_contents($corruptMintDir . '/mint-window.json', '{not json');
$corruptMintTransports = [];
$corruptMintManager = new Manager(
    new Config([path('a1')], $corruptMintDir, $corruptMintDir . '/egress.sock', 10.0, 0),
    static function () use (&$corruptMintTransports): FakeTransport {
        $t = new FakeTransport();
        $corruptMintTransports[] = $t;
        return $t;
    }
);
$corruptMintMsg = '';
try {
    $corruptMintManager->request('origin-a', 'GET', 'https://example.test/corruptmint');
} catch (EgressException $e) {
    $corruptMintMsg = $e->getMessage();
}
check('a corrupt mint window fails closed without minting',
    str_contains($corruptMintMsg, 'mint window')
    && $corruptMintTransports === [],
    $corruptMintMsg);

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
