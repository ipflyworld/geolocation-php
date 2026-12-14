<?php
declare(strict_types=1);

use IPFly\IPFlyClient;
use IPFly\IPFlyException;
use function IPFly\is_valid_ip;

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}

function expectFailure(callable $call, string $code, ?int $status = null): void
{
    try {
        $call();
    } catch (IPFlyException $e) {
        check($e->getErrorCode() === $code && $e->getStatus() === $status, $code);
        return;
    }
    throw new RuntimeException("Expected $code");
}

check(is_valid_ip('192.0.2.1') && is_valid_ip('2001:db8::1') && !is_valid_ip('invalid'), 'Composer autoload and IP validation');
expectFailure(fn() => new IPFlyClient(''), 'MISSING_TOKEN');

$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$process = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/fixture.php'], [
    1 => ['file', 'php://temp', 'w'],
    2 => ['file', 'php://temp', 'w'],
], $pipes, __DIR__);
if (!is_resource($process)) {
    throw new RuntimeException('Unable to start the PHP test server');
}

try {
    for ($i = 0; $i < 100; $i++) {
        $ready = @stream_socket_client('tcp://' . $address, $errno, $errstr, 0.1);
        if ($ready) {
            fclose($ready);
            break;
        }
        usleep(50000);
    }
    check($i < 100 && proc_get_status($process)['running'], 'Test server');
    $requests = 0;
    $client = new IPFlyClient('fixture+key', [
        'base_url' => 'http://' . $address,
        'retry_delay' => 0,
        'retries' => 1,
        'on_request' => function ($ip, $url) use (&$requests) {
            $requests++;
            check(strpos(urldecode($url), 'fixture+key') === false, 'Request hook hides token');
        },
    ]);
    expectFailure(fn() => $client->lookup('invalid'), 'INVALID_IP');
    check($requests === 0, 'No request for invalid input');
    $first = $client->lookup('192.0.2.1');
    check($first['country_name'] === 'Example' && $client->lookup('192.0.2.1') === $first && $requests === 1, 'Lookup and cache hit');
    check($client->lookup('192.0.2.1', ['include' => 'security'])['include'] === 'security', 'Separate include cache');
    check($client->lookupSelf()['ip'] === 'self', 'Caller lookup');
    $before = $requests;
    expectFailure(fn() => $client->lookup('192.0.2.9'), 'RATE_LIMIT', 429);
    check($requests === $before + 1, 'No retry on 429');
    expectFailure(fn() => $client->lookup('192.0.2.8'), 'HTTP_ERROR', 503);
    check($requests === $before + 3, 'Retry on 503');
    expectFailure(fn() => $client->lookup('192.0.2.7'), 'BAD_RESPONSE', 200);
    check($client->batchLookup([]) === [], 'Empty batch');
    $ips = ['2001:db8::2', 'invalid', '192.0.2.1', '192.0.2.9', '192.0.2.2', '192.0.2.8'];
    $batch = $client->batchLookup($ips, 2);
    check(array_column($batch, 'ip') === $ips, 'Batch order');
    check($batch[0]->data['ip'] === $ips[0] && $batch[2]->data === $first && $batch[4]->data['ip'] === $ips[4], 'IPv6, cached and queued lookups');
    check($batch[1]->error->getErrorCode() === 'INVALID_IP' && $batch[3]->error->getStatus() === 429 && $batch[5]->error->getStatus() === 503, 'Individual batch errors');
} finally {
    proc_terminate($process);
    proc_close($process);
}
