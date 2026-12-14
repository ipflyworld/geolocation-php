<?php
declare(strict_types=1);

// Only serve local requests from the test runner.
if (PHP_SAPI !== 'cli-server' || ($_GET['token'] ?? '') !== 'fixture+key') {
    http_response_code(401);
    echo '{"error":"Invalid test credential"}';
    return;
}
header('Content-Type: application/json');
$ip = $_GET['ip'] ?? 'self';
if ($ip === '192.0.2.9') {
    http_response_code(429);
    echo '{"error":{"message":"Rate limit","code":"RATE_LIMIT"}}';
} elseif ($ip === '192.0.2.7') {
    echo 'invalid json';
} elseif ($ip === '192.0.2.8') {
    http_response_code(503);
    echo '{"error":"Unavailable"}';
} else {
    echo json_encode(['ip' => $ip, 'country_name' => 'Example', 'include' => $_GET['include'] ?? null]);
}
