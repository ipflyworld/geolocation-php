<?php

/**
 * IPFly SDK for PHP
 * =================
 *
 * A dependency-free PHP client for the IPFly IP Geolocation API
 * (https://ipfly.world).
 *
 * Features
 * --------
 * - Zero third-party dependencies (uses cURL when available, falls back
 *   to streams via file_get_contents() otherwise)
 * - TTL + LRU response caching: in-process memory, a shared JSON file,
 *   or APCu (shared across web requests on the same server/worker)
 * - Automatic retry with exponential backoff + jitter (network errors
 *   and 5xx responses only; 4xx is never retried)
 * - Real parallel batch lookups via curl_multi (falls back to
 *   sequential requests if the cURL extension isn't loaded)
 * - Client-side rate limiting (token bucket) for long-running scripts
 *   and batch jobs
 * - A typed IPFlyException carrying ->getStatus() and ->getErrorCode()
 *
 * Security note
 * -------------
 * This SDK is meant to run server-side (a script, a web backend, a
 * worker, a CLI job). Never ship a raw API token to a browser or a
 * mobile client -- proxy the request through your own backend, or
 * restrict the token's allowed origins/IPs in your IPFly dashboard.
 *
 * Requirements: PHP 7.4+. The `curl` extension is optional but
 * recommended (enables real parallel batch lookups); without it the
 * SDK falls back to PHP's built-in streams.
 *
 * (c) IPFly SDK contributors -- MIT License
 */

declare(strict_types=1);

namespace IPFly;

const VERSION = '1.0.0';
const DEFAULT_BASE_URL = 'https://ipfly.world/api';
const DEFAULT_CACHE_TTL = 300; // seconds
const DEFAULT_CACHE_MAX_SIZE = 500;

/**
 * Raised for any failed IPFly lookup.
 */
class IPFlyException extends \RuntimeException
{
    private ?int $status;
    private string $errorCode;
    /** @var mixed */
    private $cause;

    /**
     * @param mixed $cause The underlying exception or decoded response body, when available.
     */
    public function __construct(string $message, ?int $status = null, string $errorCode = 'UNKNOWN', $cause = null)
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->cause = $cause;
    }

    public function getStatus(): ?int
    {
        return $this->status;
    }

    /** Machine-readable error code -- see the README's error table. */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /** @return mixed */
    public function getCause()
    {
        return $this->cause;
    }
}

/**
 * One entry of an {@see IPFlyClient::batchLookup()} result list.
 */
final class BatchResult
{
    public string $ip;
    public bool $ok;
    /** @var array<string,mixed>|null */
    public ?array $data;
    public ?IPFlyException $error;

    public function __construct(string $ip, bool $ok, ?array $data = null, ?IPFlyException $error = null)
    {
        $this->ip = $ip;
        $this->ok = $ok;
        $this->data = $data;
        $this->error = $error;
    }
}

/**
 * Validate an IPv4 or IPv6 address string without making a request.
 */
function is_valid_ip(string $ip): bool
{
    return $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false;
}

function _jittered_backoff(int $attempt, float $baseDelay): float
{
    $exp = $baseDelay * (2 ** $attempt);
    $jitter = (mt_rand() / mt_getrandmax()) * $baseDelay;
    return min($exp + $jitter, 30.0); // cap at 30s
}

function _cache_key(?string $ip, ?string $include): string
{
    return ($ip ?: '__self__') . '|' . ($include ?: '');
}

// -----------------------------------------------------------------------
// Cache backends
// -----------------------------------------------------------------------

interface CacheStore
{
    /** @return array{value: array<string,mixed>, stored_at: float}|null */
    public function get(string $key): ?array;

    /** @param array{value: array<string,mixed>, stored_at: float} $entry */
    public function set(string $key, array $entry): void;

    public function delete(string $key): void;

    /** @return string[] */
    public function keys(): array;

    public function size(): int;

    public function clear(): void;
}

final class MemoryStore implements CacheStore
{
    /** @var array<string, array{value: array<string,mixed>, stored_at: float}> */
    private array $data = [];

    public function get(string $key): ?array
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, array $entry): void
    {
        unset($this->data[$key]); // re-insert at the end (LRU touch)
        $this->data[$key] = $entry;
    }

    public function delete(string $key): void
    {
        unset($this->data[$key]);
    }

    public function keys(): array
    {
        return array_keys($this->data);
    }

    public function size(): int
    {
        return count($this->data);
    }

    public function clear(): void
    {
        $this->data = [];
    }
}

/**
 * JSON-file-backed cache for persistence across PHP-FPM/CLI processes.
 * Rewrites the whole file on every set() -- fine for low/medium traffic;
 * for high-throughput web servers prefer the APCu store.
 */
final class FileStore implements CacheStore
{
    private string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
        if (!file_exists($this->path)) {
            $this->write([]);
        }
    }

    private function read(): array
    {
        $raw = @file_get_contents($this->path);
        if ($raw === false || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private function write(array $data): void
    {
        $tmp = $this->path . '.tmp.' . getmypid();
        file_put_contents($tmp, json_encode($data));
        rename($tmp, $this->path);
    }

    public function get(string $key): ?array
    {
        $data = $this->read();
        return $data[$key] ?? null;
    }

    public function set(string $key, array $entry): void
    {
        $data = $this->read();
        unset($data[$key]);
        $data[$key] = $entry;
        $this->write($data);
    }

    public function delete(string $key): void
    {
        $data = $this->read();
        unset($data[$key]);
        $this->write($data);
    }

    public function keys(): array
    {
        return array_keys($this->read());
    }

    public function size(): int
    {
        return count($this->read());
    }

    public function clear(): void
    {
        $this->write([]);
    }
}

/**
 * APCu-backed cache -- shared across PHP-FPM worker processes on the same
 * server, without hitting disk. Requires the apcu extension; the client
 * falls back to MemoryStore automatically if it isn't loaded.
 */
final class ApcuStore implements CacheStore
{
    private string $prefix;
    /** @var string[] tracked keys, since APCu has no native "list by prefix" guarantee without apc_cache_info() */
    private const INDEX_KEY_SUFFIX = '__index';

    public function __construct(string $prefix = 'ipfly:')
    {
        $this->prefix = $prefix;
    }

    private function indexKey(): string
    {
        return $this->prefix . self::INDEX_KEY_SUFFIX;
    }

    private function index(): array
    {
        $idx = apcu_fetch($this->indexKey());
        return is_array($idx) ? $idx : [];
    }

    private function saveIndex(array $idx): void
    {
        apcu_store($this->indexKey(), array_values(array_unique($idx)));
    }

    public function get(string $key): ?array
    {
        $value = apcu_fetch($this->prefix . $key, $success);
        return $success ? $value : null;
    }

    public function set(string $key, array $entry): void
    {
        apcu_store($this->prefix . $key, $entry);
        $idx = $this->index();
        $idx[] = $key;
        $this->saveIndex($idx);
    }

    public function delete(string $key): void
    {
        apcu_delete($this->prefix . $key);
        $this->saveIndex(array_values(array_diff($this->index(), [$key])));
    }

    public function keys(): array
    {
        return array_values(array_filter($this->index(), fn ($k) => apcu_exists($this->prefix . $k)));
    }

    public function size(): int
    {
        return count($this->keys());
    }

    public function clear(): void
    {
        foreach ($this->keys() as $k) {
            apcu_delete($this->prefix . $k);
        }
        $this->saveIndex([]);
    }
}

/**
 * TTL + size-bounded LRU cache on top of a pluggable store.
 */
final class CacheManager
{
    private bool $enabled;
    private float $ttl;
    private int $maxSize;
    private CacheStore $store;

    public function __construct(array $options = [])
    {
        $this->enabled = $options['enabled'] ?? true;
        $this->ttl = (float) ($options['ttl'] ?? DEFAULT_CACHE_TTL);
        $this->maxSize = (int) ($options['max_size'] ?? DEFAULT_CACHE_MAX_SIZE);

        $storage = $options['storage'] ?? 'memory';
        if ($storage === 'file') {
            $this->store = new FileStore($options['path'] ?? sys_get_temp_dir() . '/ipfly_cache.json');
        } elseif ($storage === 'apcu' && function_exists('apcu_store')) {
            $this->store = new ApcuStore($options['prefix'] ?? 'ipfly:');
        } else {
            $this->store = new MemoryStore();
        }
    }

    public function get(string $key): ?array
    {
        if (!$this->enabled) {
            return null;
        }
        $entry = $this->store->get($key);
        if ($entry === null) {
            return null;
        }
        if (microtime(true) - $entry['stored_at'] > $this->ttl) {
            $this->store->delete($key);
            return null;
        }
        return $entry['value'];
    }

    public function set(string $key, array $value): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->evictIfNeeded();
        $this->store->set($key, ['value' => $value, 'stored_at' => microtime(true)]);
    }

    private function evictIfNeeded(): void
    {
        if ($this->store->size() < $this->maxSize) {
            return;
        }
        $keys = $this->store->keys();
        $toEvict = array_slice($keys, 0, max(1, count($keys) - $this->maxSize + 1));
        foreach ($toEvict as $k) {
            $this->store->delete($k);
        }
    }

    public function clear(): void
    {
        $this->store->clear();
    }

    public function stats(): array
    {
        return [
            'enabled' => $this->enabled,
            'size' => $this->store->size(),
            'ttl' => $this->ttl,
            'max_size' => $this->maxSize,
        ];
    }
}

// -----------------------------------------------------------------------
// Rate limiter (token bucket)
// -----------------------------------------------------------------------

final class RateLimiter
{
    private ?float $capacity;
    private float $tokens;
    private float $lastRefill;

    public function __construct(float $maxPerSecond = 0)
    {
        $this->capacity = $maxPerSecond > 0 ? $maxPerSecond : null;
        $this->tokens = $this->capacity ?? 0;
        $this->lastRefill = microtime(true);
    }

    public function acquire(): void
    {
        if ($this->capacity === null) {
            return;
        }
        while (true) {
            $now = microtime(true);
            $elapsed = $now - $this->lastRefill;
            $this->tokens = min($this->capacity, $this->tokens + $elapsed * $this->capacity);
            $this->lastRefill = $now;
            if ($this->tokens >= 1) {
                $this->tokens -= 1;
                return;
            }
            usleep(50000); // 50ms
        }
    }
}

// -----------------------------------------------------------------------
// Main client
// -----------------------------------------------------------------------

final class IPFlyClient
{
    private string $token;
    private string $baseUrl;
    private ?string $include;
    private float $timeout;
    private int $retries;
    private float $retryDelay;
    private int $concurrency;
    private bool $debug;

    private CacheManager $cache;
    private RateLimiter $limiter;

    /** @var callable|null */
    private $onRequest;
    /** @var callable|null */
    private $onResponse;
    /** @var callable|null */
    private $onError;
    /** @var callable|null */
    private $onCacheHit;

    /**
     * @param string $token Your IPFly API token (required).
     * @param array{
     *   base_url?: string, include?: string, timeout?: float, retries?: int,
     *   retry_delay?: float, rate_limit?: float, concurrency?: int,
     *   cache?: array{enabled?: bool, ttl?: float, max_size?: int, storage?: string, path?: string, prefix?: string},
     *   debug?: bool, on_request?: callable, on_response?: callable,
     *   on_error?: callable, on_cache_hit?: callable
     * } $options
     */
    public function __construct(string $token, array $options = [])
    {
        if ($token === '') {
            throw new IPFlyException(
                'IPFly: a token is required to create a client.',
                null,
                'MISSING_TOKEN'
            );
        }

        $this->token = $token;
        $this->baseUrl = $options['base_url'] ?? DEFAULT_BASE_URL;
        $this->include = $options['include'] ?? null;
        $this->timeout = (float) ($options['timeout'] ?? 8.0);
        $this->retries = (int) ($options['retries'] ?? 2);
        $this->retryDelay = (float) ($options['retry_delay'] ?? 0.3);
        $this->concurrency = (int) ($options['concurrency'] ?? 6);
        $this->debug = (bool) ($options['debug'] ?? false);

        $this->cache = new CacheManager($options['cache'] ?? []);
        $this->limiter = new RateLimiter((float) ($options['rate_limit'] ?? 0));

        $this->onRequest = $options['on_request'] ?? null;
        $this->onResponse = $options['on_response'] ?? null;
        $this->onError = $options['on_error'] ?? null;
        $this->onCacheHit = $options['on_cache_hit'] ?? null;
    }

    private function log(string ...$parts): void
    {
        if ($this->debug) {
            error_log('[IPFly] ' . implode(' ', $parts));
        }
    }

    /**
     * Look up a single IP. Pass null (or omit) to geolocate the caller.
     *
     * @param array{include?: string, skip_cache?: bool, timeout?: float} $options
     * @return array<string,mixed>
     * @throws IPFlyException
     */
    public function lookup(?string $ip = null, array $options = []): array
    {
        if ($ip !== null && !is_valid_ip($ip)) {
            throw new IPFlyException(
                sprintf('IPFly: "%s" is not a valid IPv4/IPv6 address.', $ip),
                null,
                'INVALID_IP'
            );
        }

        $include = $options['include'] ?? $this->include;
        $key = _cache_key($ip, $include);

        if (empty($options['skip_cache'])) {
            $cached = $this->cache->get($key);
            if ($cached !== null) {
                $this->log('cache hit', $key);
                if ($this->onCacheHit) {
                    ($this->onCacheHit)($ip, $cached);
                }
                return $cached;
            }
        }

        $this->limiter->acquire();
        try {
            $data = $this->requestWithRetry($ip, $include, $options['timeout'] ?? null, 0);
        } catch (IPFlyException $err) {
            if ($this->onError) {
                ($this->onError)($ip, $err);
            }
            throw $err;
        }

        $this->cache->set($key, $data);
        if ($this->onResponse) {
            ($this->onResponse)($ip, $data, false);
        }
        return $data;
    }

    /** Shorthand for lookup(null, $options) -- geolocate the caller's own IP. */
    public function lookupSelf(array $options = []): array
    {
        return $this->lookup(null, $options);
    }

    /**
     * Look up many IPs. Uses curl_multi for real parallelism when the cURL
     * extension is loaded (bounded by $concurrency); falls back to
     * sequential requests otherwise. Never throws for an individual
     * failure -- each item is a {@see BatchResult}.
     *
     * @param string[] $ips
     * @return BatchResult[]
     */
    public function batchLookup(array $ips, ?int $concurrency = null, array $options = []): array
    {
        if (empty($ips)) {
            return [];
        }
        $poolSize = max(1, min($concurrency ?? $this->concurrency, count($ips)));

        if (!function_exists('curl_multi_init')) {
            return $this->batchLookupSequential($ips, $options);
        }
        return $this->batchLookupParallel($ips, $poolSize, $options);
    }

    private function batchLookupSequential(array $ips, array $options): array
    {
        $results = [];
        foreach ($ips as $ip) {
            try {
                $results[] = new BatchResult($ip, true, $this->lookup($ip, $options));
            } catch (IPFlyException $err) {
                $results[] = new BatchResult($ip, false, null, $err);
            }
        }
        return $results;
    }

    private function batchLookupParallel(array $ips, int $poolSize, array $options): array
    {
        $results = array_fill(0, count($ips), null);
        $pending = [];
        foreach ($ips as $i => $ip) {
            $pending[] = [$i, $ip];
        }

        $uncached = [];
        $include = $options['include'] ?? $this->include;
        foreach ($pending as [$i, $ip]) {
            if (!is_valid_ip($ip)) {
                $results[$i] = new BatchResult(
                    $ip,
                    false,
                    null,
                    new IPFlyException(sprintf('IPFly: "%s" is not a valid IPv4/IPv6 address.', $ip), null, 'INVALID_IP')
                );
                continue;
            }
            if (empty($options['skip_cache'])) {
                $cached = $this->cache->get(_cache_key($ip, $include));
                if ($cached !== null) {
                    if ($this->onCacheHit) {
                        ($this->onCacheHit)($ip, $cached);
                    }
                    $results[$i] = new BatchResult($ip, true, $cached);
                    continue;
                }
            }
            $uncached[] = [$i, $ip];
        }

        $mh = curl_multi_init();
        $handles = [];
        $queue = $uncached;

        // seed the pool
        for ($n = 0; $n < $poolSize && !empty($queue); $n++) {
            [$i, $ip] = array_shift($queue);
            $this->limiter->acquire();
            $url = $this->buildUrl($ip, $include);
            $this->notifyRequest($ip, $url);
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, (int) ($this->timeout * 1000));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
            curl_multi_add_handle($mh, $ch);
            $handles[is_object($ch) ? spl_object_id($ch) : (int) $ch] = ['index' => $i, 'ip' => $ip, 'handle' => $ch, 'attempt' => 0];
        }

        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }

            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                $id = is_object($ch) ? spl_object_id($ch) : (int) $ch;
                $meta = $handles[$id];
                unset($handles[$id]);
                $raw = curl_multi_getcontent($ch);
                $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlErrno = curl_errno($ch);
                $curlErr = curl_error($ch);
                curl_multi_remove_handle($mh, $ch);

                try {
                    $data = $this->parseResponse($raw, $httpStatus, $curlErrno, $curlErr);
                    $key = _cache_key($meta['ip'], $include);
                    $this->cache->set($key, $data);
                    if ($this->onResponse) {
                        ($this->onResponse)($meta['ip'], $data, false);
                    }
                    $results[$meta['index']] = new BatchResult($meta['ip'], true, $data);
                } catch (IPFlyException $err) {
                    $retriable = $err->getErrorCode() === 'NETWORK_ERROR'
                        || $err->getErrorCode() === 'TIMEOUT'
                        || ($err->getStatus() !== null && $err->getStatus() >= 500);
                    if ($retriable && $meta['attempt'] < $this->retries) {
                        usleep((int) (_jittered_backoff($meta['attempt'], $this->retryDelay) * 1_000_000));
                        $this->limiter->acquire();
                        $url = $this->buildUrl($meta['ip'], $include);
                        $this->notifyRequest($meta['ip'], $url);
                        $retryCh = curl_init($url);
                        curl_setopt($retryCh, CURLOPT_RETURNTRANSFER, true);
                        curl_setopt($retryCh, CURLOPT_TIMEOUT_MS, (int) ($this->timeout * 1000));
                        curl_setopt($retryCh, CURLOPT_HTTPHEADER, ['Accept: application/json']);
                        curl_multi_add_handle($mh, $retryCh);
                        $handles[is_object($retryCh) ? spl_object_id($retryCh) : (int) $retryCh] = [
                            'index' => $meta['index'],
                            'ip' => $meta['ip'],
                            'handle' => $retryCh,
                            'attempt' => $meta['attempt'] + 1,
                        ];
                        $running = true; // keep the loop alive for the retry
                    } else {
                        if ($this->onError) {
                            ($this->onError)($meta['ip'], $err);
                        }
                        $results[$meta['index']] = new BatchResult($meta['ip'], false, null, $err);
                    }
                }

                // top up the pool from the queue
                while (count($handles) < $poolSize && !empty($queue)) {
                    [$i, $ip] = array_shift($queue);
                    $this->limiter->acquire();
                    $url = $this->buildUrl($ip, $include);
                    $this->notifyRequest($ip, $url);
                    $newCh = curl_init($url);
                    curl_setopt($newCh, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($newCh, CURLOPT_TIMEOUT_MS, (int) ($this->timeout * 1000));
                    curl_setopt($newCh, CURLOPT_HTTPHEADER, ['Accept: application/json']);
                    curl_multi_add_handle($mh, $newCh);
                    $handles[is_object($newCh) ? spl_object_id($newCh) : (int) $newCh] = ['index' => $i, 'ip' => $ip, 'handle' => $newCh, 'attempt' => 0];
                    $running = true;
                }
            }
        } while ($running > 0 || !empty($handles));


        return $results;
    }

    public function clearCache(): void
    {
        $this->cache->clear();
    }

    public function cacheStats(): array
    {
        return $this->cache->stats();
    }

    private function notifyRequest(?string $ip, string $url): void
    {
        $safeUrl = str_replace('token=' . urlencode($this->token), 'token=***', $url);
        $this->log('request', $safeUrl);
        if ($this->onRequest) {
            ($this->onRequest)($ip, $safeUrl);
        }
    }

    private function buildUrl(?string $ip, ?string $include): string
    {
        $params = ['token' => $this->token];
        if ($ip) {
            $params['ip'] = $ip;
        }
        if ($include) {
            $params['include'] = $include;
        }
        return $this->baseUrl . '?' . http_build_query($params);
    }

    private function requestWithRetry(?string $ip, ?string $include, ?float $timeout, int $attempt): array
    {
        try {
            return $this->doRequest($ip, $include, $timeout);
        } catch (IPFlyException $err) {
            $retriable = $err->getErrorCode() === 'NETWORK_ERROR'
                || $err->getErrorCode() === 'TIMEOUT'
                || ($err->getStatus() !== null && $err->getStatus() >= 500);
            if ($retriable && $attempt < $this->retries) {
                $delay = _jittered_backoff($attempt, $this->retryDelay);
                $this->log('retrying', (string) $ip, 'attempt', (string) ($attempt + 1), sprintf('after %.2fs', $delay));
                usleep((int) ($delay * 1_000_000));
                return $this->requestWithRetry($ip, $include, $timeout, $attempt + 1);
            }
            throw $err;
        }
    }

    private function doRequest(?string $ip, ?string $include, ?float $timeout): array
    {
        $url = $this->buildUrl($ip, $include);
        $this->notifyRequest($ip, $url);

        $effectiveTimeout = $timeout ?? $this->timeout;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, (int) ($effectiveTimeout * 1000));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
            $raw = curl_exec($ch);
            $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            return $this->parseResponse($raw, $httpStatus, $errno, $error);
        }

        // Fallback: streams
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $effectiveTimeout,
                'header' => "Accept: application/json\r\n",
                'ignore_errors' => true, // so 4xx/5xx bodies are still readable
            ],
        ]);
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            $err = error_get_last();
            $msg = $err['message'] ?? 'unknown error';
            if (stripos($msg, 'timed out') !== false) {
                throw new IPFlyException('IPFly: request timed out.', null, 'TIMEOUT');
            }
            throw new IPFlyException('IPFly: network error.', null, 'NETWORK_ERROR');
        }
        $httpStatus = 200;
        $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
        if (isset($headers[0]) && preg_match('#HTTP/\S+\s+(\d+)#', $headers[0], $m)) {
            $httpStatus = (int) $m[1];
        }
        return $this->parseResponse($raw, $httpStatus, 0, '');
    }

    /**
     * @param string|false $raw
     */
    private function parseResponse($raw, int $httpStatus, int $curlErrno, string $curlError): array
    {
        if ($curlErrno !== 0) {
            // 28 == CURLE_OPERATION_TIMEDOUT. Compared by number, not by constant
            // name, since PHP/curl builds vary on whether the older
            // CURLE_OPERATION_TIMEOUTED alias is still defined.
            if ($curlErrno === 28) {
                throw new IPFlyException('IPFly: request timed out.', null, 'TIMEOUT', $curlError);
            }
            throw new IPFlyException("IPFly: network error -- {$curlError}", null, 'NETWORK_ERROR', $curlError);
        }
        if ($raw === false || $raw === null || $raw === '') {
            throw new IPFlyException('IPFly: empty response from server.', $httpStatus ?: null, 'BAD_RESPONSE');
        }

        $body = json_decode($raw, true);
        if (!is_array($body)) {
            throw new IPFlyException('IPFly: response was not valid JSON.', $httpStatus, 'BAD_RESPONSE', $raw);
        }

        if ($httpStatus >= 400) {
            $errField = $body['error'] ?? null;
            $message = null;
            $code = null;
            if (is_string($errField)) {
                $message = $errField;
            } elseif (is_array($errField)) {
                $message = $errField['message'] ?? null;
                $code = $errField['code'] ?? null;
            }
            $message = $message ?? ($body['message'] ?? "IPFly request failed with status {$httpStatus}");
            $code = $code ?? ($body['code'] ?? 'HTTP_ERROR');
            throw new IPFlyException($message, $httpStatus, $code, $body);
        }

        return $body;
    }
}
