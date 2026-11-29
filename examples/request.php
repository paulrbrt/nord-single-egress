<?php

declare(strict_types=1);

/**
 * Talk to the egress process from a worker.
 *
 * Start the server first (in your service manager, not from this script):
 *
 *   bin/nord-egress serve --config=config.php
 *
 * Then every worker does what this file does: ask for a request. None of them
 * opens a tunnel, so none of them costs a login.
 */

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'NordSingleEgress\\')) {
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen('NordSingleEgress\\'))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use NordSingleEgress\Client;
use NordSingleEgress\Config;

$config = Config::fromFile($root . '/config.php');
$client = new Client($config->socketPath);

$response = $client->request(
    'https://api.example.com',
    'GET',
    'https://api.example.com/v1/status',
    ['Accept' => 'application/json'],
);

printf("status %d in %.2fs\n%s\n", $response->status, $response->seconds, substr($response->body, 0, 200));
print_r($client->stats());
