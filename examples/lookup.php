<?php
require __DIR__ . '/../vendor/autoload.php';

use IPFly\IPFlyClient;
use IPFly\IPFlyException;

try {
    $client = new IPFlyClient((string) getenv('IPFLY_TOKEN'));
    $data = $client->lookup($argv[1] ?? '8.8.8.8');
    $currency = $data['currency']['code'] ?? null;
    echo in_array($currency, ['USD', 'CAD', 'EUR', 'INR'], true)
        ? $currency : 'Choose currency';
    echo PHP_EOL;
} catch (IPFlyException $error) {
    fwrite(STDERR, 'Lookup failed: ' . ($error->getStatus() ?? $error->getErrorCode()) . PHP_EOL);
    exit(1);
}
