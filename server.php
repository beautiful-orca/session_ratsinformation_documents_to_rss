<?php
// Sessionnet Duisburg Ratsinformation - RSS Feed Adapter
// Fetches documents and "Beratungen" (consultations) from Sessionnet Duisburg
// Usage: Access this script directly (e.g., /server.php)
// Optional: ?max-entries=20 to limit the number of entries (default: 20)
// Optional: ?no-cache=1 to bypass the cache for this request

const FEED_URL = 'https://sessionnet.owl-it.de/duisburg/bi/do0040.asp';
const FEED_TITLE = 'Ratsinformation Duisburg';
const BASE_URL = 'https://sessionnet.owl-it.de/duisburg/bi/';

// Configurable via URL parameter: ?max-entries=20
$maxEntries = isset($_GET['max-entries']) ? max(1, (int)$_GET['max-entries']) : 20;

// --- Cache configuration ---
define('CACHE_DIR', sys_get_temp_dir() . '/sessionnet_duisburg_cache');
// The main listing page changes more often than detail/Beratungen pages,
// which rarely change once published, so they get different TTLs.
define('CACHE_TTL_LIST', 55 * 60);        // 55 minutes for the main list page
define('CACHE_TTL_DETAIL', 24 * 60 * 60); // 24 hours for detail & Beratungen pages
// ?no-cache=1 bypasses reading the cache for this request (still refreshes it)
$noCache = isset($_GET['no-cache']) && $_GET['no-cache'] == '1';

// --- Concurrency configuration ---
// How many HTTP requests to run in parallel when warming the cache for
// detail / Beratungen pages. Keep this modest to be polite to the upstream server.
define('MAX_CONCURRENT_REQUESTS', 8);

// Whole-feed output cache: the fully-assembled Atom XML, keyed by max-entries.
// On a hit this skips everything — no list fetch, no detail/Beratungen fetches,
// no DOM parsing, no XML assembly. TTL matches the list page's own TTL, since
// the assembled feed can't be fresher than the list page it was built from.
define('CACHE_TTL_FEED', CACHE_TTL_LIST);

// ---------------------------------------------------------------------
// Cache helpers
// ---------------------------------------------------------------------

function ensureCacheDir(): bool {
    if (is_dir(CACHE_DIR)) {
        return is_writable(CACHE_DIR);
    }
    // Race-safe: another request may create it between the check and mkdir.
    if (@mkdir(CACHE_DIR, 0775, true) || is_dir(CACHE_DIR)) {
        return is_writable(CACHE_DIR);
    }
    return false;
}

function cacheFilePath(string $url): string {
    return CACHE_DIR . '/' . sha1($url) . '.cache';
}

/**
 * Read a cached value if present and not expired. Null if missing/expired/corrupt.
 * Treats any failure to read as a cache miss rather than propagating an error —
 * caching is a performance optimization, never a hard dependency.
 */
function cacheGet(string $key, int $ttl): ?string {
    if ($ttl <= 0) {
        return null;
    }
    $path = cacheFilePath($key);
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $mtime = @filemtime($path);
    if ($mtime === false || (time() - $mtime) > $ttl) {
        return null;
    }
    $data = @file_get_contents($path);
    if ($data === false || $data === '') {
        return null;
    }
    return $data;
}

/**
 * Write a value to the cache (atomically). Returns whether the write succeeded;
 * callers treat a failed write as non-fatal (the value simply isn't cached).
 */
function cacheSet(string $key, string $value): bool {
    if (!ensureCacheDir()) {
        return false;
    }
    $path = cacheFilePath($key);
    $tmpPath = $path . '.' . uniqid('', true) . '.tmp';
    $written = @file_put_contents($tmpPath, $value);
    if ($written === false || $written !== strlen($value)) {
        @unlink($tmpPath);
        return false;
    }
    if (!@rename($tmpPath, $path)) {
        @unlink($tmpPath);
        return false;
    }
    return true;
}

/**
 * Opportunistically remove expired cache files (runs on a small % of requests).
 * Best-effort: any filesystem error for an individual file is skipped, not fatal.
 */
function cacheCleanup(int $maxAge): void {
    if (!is_dir(CACHE_DIR) || $maxAge <= 0) {
        return;
    }
    if (mt_rand(1, 100) > 5) {
        return;
    }
    $now = time();
    foreach (glob(CACHE_DIR . '/*.cache') ?: [] as $file) {
        $mtime = @filemtime($file);
        if ($mtime === false || ($now - $mtime) > $maxAge) {
            @unlink($file);
        }
    }
}

// ---------------------------------------------------------------------
// Text / URL helpers
// ---------------------------------------------------------------------

// Precomputed replacement table for fixing common UTF-8-as-Latin1 mojibake.
// strtr() with a map is faster than chained str_replace calls.
// Longer/more specific sequences are listed first; strtr() always matches
// the longest key at each position, so order here doesn't actually matter,
// but each key must be unique.
const MOJIBAKE_MAP = [
    'lÃ¤' => 'lä', 'lÃ¶' => 'lö', 'lÃ¼' => 'lü',
    'LÃ¤' => 'Lä', 'LÃ¶' => 'Lö', 'LÃ¼' => 'Lü',
    'Ã¤' => 'ä', 'Ã¶' => 'ö', 'Ã¼' => 'ü', 'Ã©' => 'é', 'Ã¨' => 'è',
];

function cleanText(string $text): string {
    $text = strtr($text, MOJIBAKE_MAP);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
    return htmlspecialchars($text, ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
}

function cleanHref(string $href): string {
    $href = urldecode($href);
    if (!preg_match('/^https?:\/\//i', $href)) {
        $href = BASE_URL . ltrim($href, '/');
    }
    return $href;
}

// ---------------------------------------------------------------------
// HTTP fetching (single + concurrent, both cache-aware)
// ---------------------------------------------------------------------

/**
 * Build a cURL handle with shared, sane defaults.
 * @throws RuntimeException if curl_init fails (e.g. curl extension misconfigured)
 */
function newCurlHandle(string $url): CurlHandle {
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('curl_init failed for URL: ' . $url);
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_HTTPHEADER => [
            'User-Agent: Mozilla/5.0 (compatible; FreshRSS-Adapter/1.0)',
            'Accept: text/html,application/xhtml+xml',
            'Accept-Language: de,en-US;q=0.7,en;q=0.3',
        ],
        CURLOPT_ENCODING => '', // ask for/accept gzip/deflate automatically
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TCP_KEEPALIVE => 1,
    ]);
    return $ch;
}

/**
 * Normalize fetched HTML to UTF-8. Falls back to a safe default source
 * encoding if detection is inconclusive, rather than passing false into
 * mb_convert_encoding (which would throw a TypeError).
 */
function normalizeFetchedHtml(string $html): string {
    $detected = mb_detect_encoding($html, 'UTF-8, ISO-8859-1', true);
    $sourceEncoding = $detected !== false ? $detected : 'ISO-8859-1';
    $converted = @mb_convert_encoding($html, 'UTF-8', $sourceEncoding);
    return $converted !== false ? $converted : $html;
}

/**
 * Fetch a single URL, transparently using the local cache.
 */
function fetchHtml(string $url, int $ttl = CACHE_TTL_DETAIL, bool $bypassCache = false): string {
    if (!$bypassCache) {
        $cached = cacheGet($url, $ttl);
        if ($cached !== null) {
            return $cached;
        }
    }

    $ch = newCurlHandle($url);
    $html = curl_exec($ch);
    $error = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($error || $httpCode !== 200 || empty($html)) {
        $stale = cacheGet($url, PHP_INT_MAX);
        if ($stale !== null) {
            return $stale;
        }
        $reason = $error ?: ($httpCode !== 200 ? "HTTP error: $httpCode" : 'Empty response');
        throw new RuntimeException($reason . ' for URL: ' . $url);
    }

    $html = normalizeFetchedHtml($html);
    cacheSet($url, $html);

    return $html;
}

/**
 * Fetch many URLs in parallel (bounded concurrency), using the cache for
 * any URL that already has a fresh entry. Only cache misses hit the network,
 * and they do so concurrently rather than one-by-one.
 *
 * Returns [url => html]. URLs that ultimately fail fall back to a stale
 * cache entry if one exists, or are simply omitted from the result.
 */
function fetchHtmlBatch(array $urls, int $ttl, bool $bypassCache = false): array {
    $urls = array_values(array_unique($urls));
    $results = [];
    $toFetch = [];

    foreach ($urls as $url) {
        if (!$bypassCache) {
            $cached = cacheGet($url, $ttl);
            if ($cached !== null) {
                $results[$url] = $cached;
                continue;
            }
        }
        $toFetch[] = $url;
    }

    if (empty($toFetch)) {
        return $results;
    }

    $mh = curl_multi_init();
    if ($mh === false) {
        // Fall back to sequential fetching rather than failing the whole batch.
        foreach ($toFetch as $url) {
            try {
                $results[$url] = fetchHtml($url, $ttl, $bypassCache);
            } catch (RuntimeException $e) {
                // Skip; caller treats a missing URL as "no data available".
            }
        }
        return $results;
    }
    curl_multi_setopt($mh, CURLMOPT_MAXCONNECTS, max(1, MAX_CONCURRENT_REQUESTS));

    $handles = [];      // resource id => ['url' => string]
    $queue = $toFetch;  // remaining URLs to enqueue
    $active = 0;

    // Prime the pool up to the concurrency limit
    $enqueue = function () use (&$queue, &$handles, &$active, $mh) {
        while ($active < MAX_CONCURRENT_REQUESTS && !empty($queue)) {
            $url = array_shift($queue);
            try {
                $ch = newCurlHandle($url);
            } catch (RuntimeException $e) {
                continue; // skip URLs whose handle couldn't be created
            }
            curl_multi_add_handle($mh, $ch);
            $id = (int) $ch;
            $handles[$id] = ['url' => $url];
            $active++;
        }
    };
    $enqueue();

    // Safety valve: bound total iterations so a misbehaving curl_multi
    // implementation (or a stuck handle) can't spin this loop forever.
    $maxIterations = (count($toFetch) + MAX_CONCURRENT_REQUESTS) * 200;
    $iterations = 0;

    $running = null;
    do {
        $iterations++;
        if ($iterations > $maxIterations) {
            break;
        }

        curl_multi_exec($mh, $running);
        if ($running > 0) {
            curl_multi_select($mh, 1.0);