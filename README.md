# IPFly PHP SDK · IP geolocation API

Use [IPFly](https://ipfly.world/) to look up a country, city, time zone or currency from an IPv4 or IPv6 address in PHP. Compare the suggested currency with the ones your shop supports. Offer an explicit choice when the code is unavailable, and preserve the customer's saved preference.

**PHP 7.4 and 8.x · Composer · Optional cURL**

[SDK guide](https://ipfly.world/sdk/php) · [Packagist](https://packagist.org/packages/ipfly/ipfly) · [PHP source](ipfly_sdk.php) · [API reference](https://ipfly.world/documentation) · [All five SDKs](https://github.com/ipflyworld/geolocation-api#choose-your-integration)

[Quick example](#suggest-a-currency-at-checkout) · [Batch and bulk](#batch-and-bulk-lookups) · [API methods](#api) · [Errors](#error-handling)

## Install

```bash
composer require ipfly/ipfly
```

Save as `lookup.php` beside `vendor/`. Alternatively, copy [ipfly_sdk.php](ipfly_sdk.php) into your project and load it with `require_once __DIR__ . '/ipfly_sdk.php';` in place of Composer's autoloader.

[Create a key](https://ipfly.world/billing/) and set `IPFLY_TOKEN` in the server environment. Never put the key in a browser bundle, mobile app or committed file. The API uses a query parameter for authentication. Keep request URLs, callback arguments and raw exceptions out of logs.

## Suggest a currency at checkout

```php
<?php
require __DIR__ . '/vendor/autoload.php';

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
```

Replace `8.8.8.8` with a public IPv4 address or try `2001:4860:4860::8888` for IPv6. Without an IP, the API looks up the caller's outbound address. For visitor geolocation, pass the IP your application obtains through its trusted proxy configuration.

> [!TIP]
> **SaaS integration**
>
> In Laravel, keep the key in server configuration. Use the trusted request IP, make the currency a suggestion and ask for the actual billing country. A network location is an estimate and cannot establish a tax address.

## Batch and bulk lookups

| Task | Approach |
| --- | --- |
| Reuse the SDK cache and handle results in input order | `$client->batchLookup($ips, 4)` runs individual lookups with bounded concurrency. |
| Enrich up to 100 distinct IPs per HTTP request | [Bulk example](examples/bulk.php) sends JSON to `POST /api?bulk=true` and handles errors per row. |
| Add network risk signals | `$client->lookup($ip, ['include' => 'security'])` requests optional data on eligible plans. Check for a missing `security` object before reading VPN or proxy flags. |

### Run from a clone

From a clone, run `composer install` and `composer test`. The SDK can use PHP streams for sequential lookups. Install `ext-curl` to run the bulk example or use parallel SDK requests.

```bash
php examples/lookup.php
php examples/bulk.php
```

[Single IP example](examples/lookup.php) · [Bulk POST example](examples/bulk.php) · [Configuration](#configuration-reference) · [Error handling](#error-handling)

Both examples use your IPFly quota. A batch of 20 successful addresses uses 20 lookups even if a filter returns only five rows. Check `successful` and `matched` separately. Pause on HTTP 429 and review your usage before resuming.

### Customize the REST response

The [bulk example](examples/bulk.php) uses `fields=ip,country_code2`, `format=array` and `meta=true`. Edit its **HTTP query** to try the following options. The SDK's client methods have their own documented option sets.

| Goal | REST query parameters |
| --- | --- |
| Get a local time zone and currency | `fields=time_zone.name,currency.code` |
| Omit a hostname and keep empty coordinate keys | `exclude=hostname&mask=latitude,longitude` |
| Export a flat report | `fields=ip,city,currency.code&flat=true&compact=true` |
| Keep US rows in a batch | `fields=ip,country_code2&match=country_code2:US` |

With `flat=true`, read `currency.code` as one literal key. Without it, read `code` inside `currency`. Field selection depends on the plan. Treat IP location as approximate and let users override inferred defaults.

[Bulk API](https://ipfly.world/documentation#bulk) · [IP to location fields](https://ipfly.world/documentation#response-filtering) · [ASN and company data](https://ipfly.world/documentation#field-groups) · [Status codes](https://ipfly.world/documentation#errors)

## Configuration reference

The second constructor argument is an options array: `new IPFlyClient($token, [...])`.

| Option | Type | Default | Description |
|---|---|---|---|
| `base_url` | `string` | `https://ipfly.world/api` | Override to point at your own backend proxy. |
| `include` | `string` | `null` | Default `include` value sent with every request (e.g. `"security"`). Overridable per call. |
| `timeout` | `float` | `8.0` | Per-request timeout in seconds. |
| `retries` | `int` | `2` | Retry attempts for network errors and `5xx` responses. `4xx` is never retried. |
| `retry_delay` | `float` | `0.3` | Base delay (seconds) for exponential backoff; jitter is added automatically. |
| `rate_limit` | `float` | `0` (unlimited) | Max requests/second this client will issue. |
| `concurrency` | `int` | `6` | Default max parallel cURL handles for `batchLookup()`. |
| `cache` | `array` | see below | Response cache settings (see next table). |
| `debug` | `bool` | `false` | Write internal lifecycle events to the PHP error log with the token redacted. |
| `on_request` | `callable` | `null` | `function(?string $ip, string $url): void` — called before each request with the token masked in the URL. |
| `on_response` | `callable` | `null` | `function(?string $ip, array $data, bool $fromCache): void` — fired after a successful lookup. |
| `on_error` | `callable` | `null` | `function(?string $ip, IPFlyException $error): void` — fired when a lookup ultimately fails. |
| `on_cache_hit` | `callable` | `null` | `function(?string $ip, array $data): void` — fired when a cached response is served instead of a network call. |

### `cache` array keys

| Key | Type | Default | Description |
|---|---|---|---|
| `enabled` | `bool` | `true` | Set `false` to disable caching entirely. |
| `ttl` | `float` | `300` | How long a cached response stays valid, in **seconds**. |
| `max_size` | `int` | `500` | Max cached entries before least-recently-used entries are evicted. |
| `storage` | `'memory' \| 'file' \| 'apcu'` | `'memory'` | See below. |
| `path` | `string` | system temp dir | File path used when `storage => 'file'`. |
| `prefix` | `string` | `'ipfly:'` | Key prefix used when `storage => 'apcu'`. |

**Which storage should I pick?**
- `'memory'` — cache lives only for the current request/process. Fine for CLI scripts and short jobs; useless for a typical PHP-FPM web app where each request is a fresh process.
- `'file'` — a shared JSON file on disk, persisted across requests and processes. Simple and portable; rewrites the whole file on every write, so it's best at low/medium traffic.
- `'apcu'` — shared in-memory cache across PHP-FPM workers on the same machine, no disk I/O. The best choice for a typical web app, if the `apcu` extension is installed.

```php
$client = new IPFlyClient((string) getenv('IPFLY_TOKEN'), [
    'cache' => ['storage' => 'apcu', 'ttl' => 3600],
]);
```

---

## API

### `lookup(?string $ip = null, array $options = []): array`
Look up a single IP. Pass `null` (or omit) to geolocate the caller.

```php
$client->lookup('1.1.1.1', [
    'include' => 'security', // overrides the client-level `include` for this call only
    'skip_cache' => true,     // force a fresh network request, bypassing the cache
    'timeout' => 3.0,          // override the client's default timeout for this call
]);
```
Returns the parsed JSON response as an associative array (see [Response shape](#response-shape)). Throws `IPFlyException` on failure.

### `lookupSelf(array $options = []): array`
Shorthand for `lookup(null, $options)` — geolocates the caller's own IP.

### `batchLookup(array $ips, ?int $concurrency = null, array $options = []): BatchResult[]`
Looks up an array of IPs. When the `curl` extension is loaded, this runs genuinely in parallel via `curl_multi`, bounded by `$concurrency` (or the client's default); otherwise it falls back to a sequential loop automatically. This call **never throws** for an individual IP failure — it returns a list of `BatchResult` in the same order as `$ips`:

```php
use IPFly\BatchResult;

$results = $client->batchLookup(['8.8.8.8', '1.1.1.1', 'not-an-ip']);
foreach ($results as $r) {
    if ($r->ok) {
        echo "{$r->ip} -> {$r->data['city']}\n";
    } else {
        echo "{$r->ip} failed: {$r->error->getErrorCode()}\n";
    }
}
```

`BatchResult` is a small value object: `public string $ip`, `public bool $ok`, `public ?array $data`, `public ?IPFlyException $error`.

### `clearCache(): void`
Empties the response cache immediately.

### `cacheStats(): array`
Returns `['enabled' => ..., 'size' => ..., 'ttl' => ..., 'max_size' => ...]` — useful for logging or a health-check endpoint.

### `IPFly\is_valid_ip(string $ip): bool`
Namespaced function — validates an IPv4 or IPv6 string without making a request.

```php
use function IPFly\is_valid_ip;

is_valid_ip('8.8.8.8');               // true
is_valid_ip('2001:4860:4860::8888');  // true
is_valid_ip('not-an-ip');             // false
```

---

## Response shape

Successful lookups return the same JSON structure the IPFly API returns, unchanged, as a PHP associative array — see the [IPFly API docs](https://ipfly.world/documentation) for the full field reference. ASN and company data depend on your plan. Security requires an eligible key and `include=security`.

```php
$example = [
    'ip' => '8.8.8.8',
    'hostname' => 'dns.google',
    'country_name' => 'United States',
    'city' => 'Mountain View',
    'latitude' => '37.4056',
    'longitude' => '-122.0775',
    'time_zone' => ['name' => 'America/Los_Angeles', /* ... */],
    'asn' => ['asn' => 'AS15169', 'name' => 'Google LLC', /* ... */],
    'security' => ['is_vpn' => false, 'is_tor' => false, /* ... */],
];
```

---

## Error handling

All failures throw `IPFly\IPFlyException`, a `RuntimeException` subclass with:

| Method | Description |
|---|---|
| `getMessage()` | Human-readable description. |
| `getStatus()` | HTTP status code, if the request reached the server (`null` for network/timeout errors). |
| `getErrorCode()` | Machine-readable code — see table below. |
| `getCause()` | The underlying error info or decoded response body, when available. |

| Code | Meaning |
|---|---|
| `MISSING_TOKEN` | No token was supplied when creating the client. |
| `INVALID_IP` | The IP string failed local validation before any request was sent. |
| `TIMEOUT` | The request exceeded `timeout`. |
| `NETWORK_ERROR` | The request failed before a response was received (offline, DNS, connection refused, etc). |
| `HTTP_ERROR` / server-provided code | The API responded with a non-2xx status. Check `getStatus()` (403 indicates an access problem, 429 indicates a usage limit). |
| `BAD_RESPONSE` | The server responded but the body wasn't valid JSON, or the response was empty. |

```php
use IPFly\IPFlyClient;
use IPFly\IPFlyException;

$client = new IPFlyClient((string) getenv('IPFLY_TOKEN'));

try {
    $client->lookup('8.8.8.8');
} catch (IPFlyException $err) {
    if ($err->getErrorCode() === 'TIMEOUT') {
        // retry later, log, fall back to a default
    } elseif ($err->getStatus() === 403) {
        // check token and access restrictions — surface a config error, don't retry
    }
    error_log($err->getErrorCode());
}
```

---

## Performance notes

- **Caching** avoids re-querying the same IP within the TTL window. Use `'apcu'` storage for a typical PHP-FPM web app so the cache is actually shared across requests, not reset every time (unlike `'memory'`, which only lives for one process/request).
- **Parallel batching**: `batchLookup()` uses `curl_multi` so N IPs don't cost N × round-trip-time — they're bounded by `concurrency` concurrent connections instead. Failed requests are retried individually within the same batch, respecting the retry/backoff settings.
- **Rate limiting** is a courtesy limiter on the client side — it smooths bursts (e.g. a bulk-enrichment script) so you don't blow through your plan's requests/second in a tight loop.
- **Retries** only apply to transient failures (network errors, timeouts, `5xx`). A 4xx response fails fast since retrying won't fix a bad token or a private IP.

---

## Running the tests

Run `composer install` and `composer test` from a source checkout. The suite starts a temporary HTTP fixture on loopback and uses a fake token. It consumes no IPFly quota.

## Examples

For public routes, configure trusted proxies, rate limits and access controls before deployment. Keep cache files outside the web root. Return only the fields needed by your UI.

### Enriching a CSV of visitor IPs

```php
<?php
require_once __DIR__ . '/vendor/autoload.php';

use IPFly\IPFlyClient;

$client = new IPFlyClient(getenv('IPFLY_TOKEN'), [
    'cache' => ['storage' => 'file', 'path' => __DIR__ . '/geo_cache.json'],
]);

$ips = [];
if (($handle = fopen('visitors.csv', 'r')) !== false) {
    $header = fgetcsv($handle, 0, ',', '"', '');
    if ($header === false) throw new RuntimeException('Empty file');
    $ipCol = array_search('ip', $header, true);
    if ($ipCol === false) throw new RuntimeException('Missing ip column');
    while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
        if (isset($row[$ipCol])) $ips[] = $row[$ipCol];
    }
    fclose($handle);
}

foreach ($client->batchLookup($ips, 8) as $result) {
    if ($result->ok) {
        echo "{$result->ip} -> {$result->data['country_name']}\n";
    } else {
        echo "{$result->ip} -> error: {$result->error->getErrorCode()}\n";
    }
}
```

### A minimal proxy endpoint (keep the token server-side)

```php
<?php
// public/api/geo.php
require_once __DIR__ . '/../../vendor/autoload.php';

use IPFly\IPFlyClient;
use IPFly\IPFlyException;

$client = new IPFlyClient(getenv('IPFLY_TOKEN'));
$ip = $_SERVER['REMOTE_ADDR'];

header('Content-Type: application/json');

try {
    echo json_encode(['country' => $client->lookup($ip)['country_code2'] ?? null]);
} catch (IPFlyException $err) {
    http_response_code($err->getStatus() ?: 502);
    echo json_encode(['error' => $err->getErrorCode()]);
}
```

### Laravel controller

```php
<?php

namespace App\Http\Controllers;

use IPFly\IPFlyClient;
use IPFly\IPFlyException;
use Illuminate\Http\Request;

class GeoController extends Controller
{
    public function __invoke(Request $request)
    {
        static $client = null;
        $client ??= new IPFlyClient(config('services.ipfly.token'), [
            'cache' => ['storage' => 'apcu'],
        ]);

        try {
            return response()->json(
                ['country' => $client->lookup($request->ip())['country_code2'] ?? null]
            );
        } catch (IPFlyException $err) {
            return response()->json(
                ['error' => $err->getErrorCode()],
                $err->getStatus() ?: 502
            );
        }
    }
}
```

Your frontend (browser JS, mobile app, etc.) calls your own `/api/geo` route — the IPFly token stays in this process and is never sent to the client.

---

## License

[MIT](LICENSE)
