<?php
$token = getenv('IPFLY_TOKEN');
if (!$token) {
    throw new RuntimeException('Set IPFLY_TOKEN');
}
$query = http_build_query([
    'token' => $token, 'bulk' => 'true', 'format' => 'array',
    'fields' => 'ip,country_code2', 'meta' => 'true',
]);
$ch = curl_init('https://ipfly.world/api?' . $query);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode(['ips' => ['8.8.8.8', '2001:4860:4860::8888']]),
]);
$body = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
if ($body === false || $status !== 200) {
    fwrite(STDERR, "IPFly request failed (HTTP $status)\n");
    exit(1);
}
$batch = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
foreach ($batch['results'] as $row) {
    $code = isset($row['error']) ? 'Lookup failed' : ($row['country_code2'] ?? 'Unknown');
    echo $row['ip'], ' ', $code, PHP_EOL;
}
