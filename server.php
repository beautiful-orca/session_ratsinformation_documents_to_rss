<?php
// Sessionnet Duisburg Ratsinformation - RSS Feed Adapter
// Fetches documents and "Beratungen" (consultations) from Sessionnet Duisburg
// Usage: Access this script directly (e.g., /server.php)
// Optional: ?max-entries=20 to limit the number of entries (default: 20)
// Optional: ?no-cache=1 to bypass the cache for this request

// Nothing PHP emits on its own (deprecation notices, warnings) may reach the
// client: a single stray line in front of the XML makes the feed unparseable.
// Diagnostics go to the log file instead, see logEvent().
ini_set('display_errors', '0');
ob_start();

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

/**
 * Name a cache entry by purpose and input: "page_<sha1>", "feed_<sha1>",
 * "tagesordnung_<sha1>". The prefix keeps the cache directory readable, the
 * hash keeps the file name safe whatever the input contains.
 */
function cacheKey(string $prefix, string $input): string {
    return $prefix . '_' . sha1($input);
}

function cacheFilePath(string $key): string {
    return CACHE_DIR . '/' . $key . '.cache';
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
 * Like cacheGet(), but also reports the entry's mtime, so whoever serves the
 * value can set Last-Modified to exactly the version being sent instead of
 * re-statting the path and possibly picking up a newer write.
 *
 * @return array{value: string, mtime: int}|null
 */
function cacheGetWithAge(string $key, int $ttl): ?array {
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
    return ['value' => $data, 'mtime' => $mtime];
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
// Logging
// ---------------------------------------------------------------------

// Diagnostics go to a file next to the cache, size-rotated so the script can
// run unattended: once the active file reaches LOG_MAX_BYTES it becomes .1, the
// older rotations shift up, and anything past LOG_KEEP is dropped. Only
// problems and feed builds are logged — a cache hit writes nothing.
const LOG_MAX_BYTES = 1048576; // 1 MiB per file
const LOG_KEEP      = 3;       // rotated files kept, newest first: .1 .. .3

function logFilePath(): string {
    return CACHE_DIR . '/logs/adapter.log';
}

function rotateLogFile(): void {
    $file = logFilePath();
    clearstatcache(true, $file);
    if (!is_file($file) || @filesize($file) < LOG_MAX_BYTES) {
        return;
    }
    for ($i = LOG_KEEP - 1; $i >= 1; $i--) {
        if (is_file($file . '.' . $i)) {
            @rename($file . '.' . $i, $file . '.' . ($i + 1));
        }
    }
    @rename($file, $file . '.1');
}

/**
 * Append one diagnostic line. Best-effort only: logging must never throw,
 * print, or otherwise disturb the feed response, so every IO call is
 * suppressed and failures are silently ignored.
 */
function logEvent(string $level, string $message): void {
    $file = logFilePath();
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    rotateLogFile();

    $line = sprintf(
        "[%s] %s %s\n",
        date('c'),
        $level,
        str_replace(["\r", "\n"], ' ', $message)
    );
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/**
 * Throw away whatever PHP wrote into the output buffer (deprecation notices
 * from curl_close() on PHP 8.5+, warnings). Safe to call even when no buffer
 * of ours is active.
 */
function discardBufferedOutput(): void {
    while (ob_get_level() > 0) {
        if (!@ob_end_clean()) {
            break;
        }
    }
}

// ---------------------------------------------------------------------
// Text / URL helpers
// ---------------------------------------------------------------------

// Precomputed replacement table for fixing common UTF-8-as-Latin1 mojibake.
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
        CURLOPT_ENCODING => '',
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TCP_KEEPALIVE => 1,
    ]);
    return $ch;
}

/**
 * Normalize fetched HTML to UTF-8.
 *
 * Deliberately does not use mbstring: the php:cli-alpine image ships without
 * it, and the mb_* calls here aborted every request with "Call to undefined
 * function". Valid UTF-8 (what Sessionnet serves today) passes through
 * untouched; anything else is decoded with iconv using the charset the page
 * declares, falling back to Windows-1252 — the encoding these ASP pages used
 * before they moved to UTF-8.
 */
function normalizeFetchedHtml(string $html): string {
    if (preg_match('//u', $html) === 1) {
        return $html;
    }

    $charset = 'Windows-1252';
    if (preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', $html, $m) === 1) {
        $declared = strtoupper($m[1]);
        // A page that declares UTF-8 but is not valid UTF-8 was encoded badly
        // upstream; 1252 is the better guess than trusting the label.
        if ($declared !== 'UTF-8') {
            $charset = $declared;
        }
    }

    $converted = @iconv($charset, 'UTF-8//TRANSLIT', $html);
    return is_string($converted) && $converted !== '' ? $converted : $html;
}

/**
 * Detect Sessionnet's error page.
 *
 * A missing or expired record is not answered with a bare 404: the server
 * redirects to error.asp and serves that page with HTTP 200 and "Fehlermeldung"
 * inside the normal layout. Left alone, such a page is stored as a detail page
 * and parsed into empty metadata, and on the list page it yields zero rows —
 * an empty feed that still passes XML validation. The status and the final URL
 * are the reliable signals; the marker catches the page should it ever come
 * back from a different location.
 */
function isSessionnetErrorPage(string $html, string $effectiveUrl = ''): bool {
    if ($effectiveUrl !== '' && preg_match('/\/error\.asp(\?|$)/i', $effectiveUrl) === 1) {
        return true;
    }
    return str_contains($html, 'Fehlermeldung');
}

/**
 * Fetch a single URL, transparently using the local cache.
 */
function fetchHtml(string $url, int $ttl = CACHE_TTL_DETAIL, bool $bypassCache = false): string {
    $pageKey = cacheKey('page', $url);

    if (!$bypassCache) {
        $cached = cacheGet($pageKey, $ttl);
        if ($cached !== null) {
            return $cached;
        }
    }

    $ch = newCurlHandle($url);
    $html = curl_exec($ch);
    $error = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);

    // Everything that must not be treated as page content, in the order the
    // evidence becomes available.
    $reason = '';
    if ($error) {
        $reason = $error;
    } elseif ($httpCode !== 200) {
        $reason = "HTTP error: $httpCode";
    } elseif (empty($html)) {
        $reason = 'Empty response';
    } elseif (isSessionnetErrorPage($html, $effectiveUrl)) {
        $reason = "Sessionnet error page (HTTP $httpCode)";
    }

    if ($reason !== '') {
        $stale = cacheGet($pageKey, PHP_INT_MAX);
        logEvent('WARN', sprintf(
            'page unavailable for %s: %s%s',
            $url,
            $reason,
            $stale !== null ? ' (served stale copy)' : ''
        ));
        if ($stale !== null) {
            return $stale;
        }
        throw new RuntimeException($reason . ' for URL: ' . $url);
    }

    $html = normalizeFetchedHtml($html);
    cacheSet($pageKey, $html);
    return $html;
}

/**
 * Fetch many URLs in parallel (bounded concurrency), using the cache for
 * any URL that already has a fresh entry.
 */
function fetchHtmlBatch(array $urls, int $ttl, bool $bypassCache = false): array {
    $urls = array_values(array_unique($urls));
    $results = [];
    $toFetch = [];

    foreach ($urls as $url) {
        if (!$bypassCache) {
            $cached = cacheGet(cacheKey('page', $url), $ttl);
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
        foreach ($toFetch as $url) {
            try {
                $results[$url] = fetchHtml($url, $ttl, $bypassCache);
            } catch (RuntimeException $e) {
                continue;
            }
        }
        return $results;
    }
    curl_multi_setopt($mh, CURLMOPT_MAXCONNECTS, max(1, MAX_CONCURRENT_REQUESTS));

    $handles = [];
    $queue = $toFetch;
    $active = 0;

    $enqueue = function () use (&$queue, &$handles, &$active, $mh) {
        while ($active < MAX_CONCURRENT_REQUESTS && !empty($queue)) {
            $url = array_shift($queue);
            try {
                $ch = newCurlHandle($url);
            } catch (RuntimeException $e) {
                continue;
            }
            curl_multi_add_handle($mh, $ch);
            $id = (int)$ch;
            $handles[$id] = ['url' => $url];
            $active++;
        }
    };
    $enqueue();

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
        }

        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            $id = (int)$ch;
            $url = $handles[$id]['url'] ?? null;

            if ($url !== null) {
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
                $content = curl_multi_getcontent($ch);
                // A transport failure surfaces in the CURLcode of the finished
                // transfer, which curl_error() does not report on a multi handle.
                $result = $info['result'] ?? CURLE_OK;
                $error = $result !== CURLE_OK
                    ? (curl_strerror($result) ?? ('cURL error ' . $result))
                    : '';

                $reason = '';
                if ($error !== '') {
                    $reason = $error;
                } elseif ($httpCode !== 200) {
                    $reason = 'HTTP error: ' . $httpCode;
                } elseif (empty($content)) {
                    $reason = 'Empty response';
                } elseif (isSessionnetErrorPage($content, $effectiveUrl)) {
                    $reason = 'Sessionnet error page (HTTP ' . $httpCode . ')';
                }

                if ($reason === '') {
                    $html = normalizeFetchedHtml($content);
                    cacheSet(cacheKey('page', $url), $html);
                    $results[$url] = $html;
                } else {
                    $stale = cacheGet(cacheKey('page', $url), PHP_INT_MAX);
                    logEvent('WARN', sprintf(
                        'page unavailable for %s: %s%s',
                        $url,
                        $reason,
                        $stale !== null ? ' (served stale copy)' : ''
                    ));
                    if ($stale !== null) {
                        $results[$url] = $stale;
                    }
                }
            }

            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            unset($handles[$id]);
            $active--;
            $enqueue();
        }
    } while (($running > 0 || !empty($queue)) && $iterations <= $maxIterations);

    curl_multi_close($mh);
    return $results;
}

// ---------------------------------------------------------------------
// Parsing
// ---------------------------------------------------------------------

function makeXPath(string $html): DOMXPath {
    $dom = new DOMDocument();
    if (trim($html) !== '') {
        $priorSetting = libxml_use_internal_errors(true);
        $dom->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($priorSetting);
    }
    return new DOMXPath($dom);
}

function parseBeratungenHtml(string $html): array {
    $beratungen = [];
    $xpath = makeXPath($html);

    $cards = $xpath->query('//div[contains(@class, "card") and contains(@class, "card-light")]');
    foreach ($cards as $card) {
        $titleNode = $xpath->query('.//button[contains(@class, "btn-link")]', $card);
        $title = '';
        if ($titleNode->length > 0) {
            $buttonClone = $titleNode->item(0)->cloneNode(true);
            $badges = $xpath->query('.//span[contains(@class, "smc-badges")]', $buttonClone);
            foreach ($badges as $badge) {
                $badge->parentNode->removeChild($badge);
            }
            $title = trim($buttonClone->nodeValue);
        }

        $sessionLinkNode = $xpath->query('.//a[contains(@title, "Details anzeigen")]/@href', $card);
        $sessionUrl = $sessionLinkNode->length > 0 ? cleanHref($sessionLinkNode->item(0)->nodeValue) : '';

        $beratungDocuments = [];
        $docContainers = $xpath->query('.//div[contains(@class, "smc-dg-ds-1")]', $card);
        foreach ($docContainers as $docContainer) {
            $nameLink = $xpath->query('.//div[contains(@class, "smc-el-h")]/a', $docContainer);
            if ($nameLink->length > 0) {
                $docName = trim($nameLink->item(0)->nodeValue);
                $docHref = $nameLink->item(0)->getAttribute('href');
                if (!empty($docName) && !empty($docHref)) {
                    $beratungDocuments[] = [
                        'name' => cleanText($docName),
                        'url' => cleanHref($docHref),
                    ];
                }
            }
        }

        if (!empty($title)) {
            $beratungen[] = [
                'title' => cleanText($title),
                'url' => $sessionUrl,
                'documents' => $beratungDocuments,
            ];
        }
    }

    return $beratungen;
}

function parseDetailHtml(string $html): array {
    $metadata = ['betreff' => '', 'vorlage' => '', 'aktenzeichen' => '', 'art' => ''];
    $xpath = makeXPath($html);

    $fieldMap = [
        'betreff' => 'vobetr',
        'vorlage' => 'voname',
        'aktenzeichen' => 'voakz',
        'art' => 'vovaname',
    ];
    foreach ($fieldMap as $key => $class) {
        $node = $xpath->query("//div[contains(@class,\"$class\") and not(contains(@class,\"_title\"))]");
        if ($node->length > 0) {
            $metadata[$key] = trim($node->item(0)->nodeValue);
        }
    }

    return $metadata;
}

function parseTagesordnungHtml(string $html): array {
    $tops = [];
    $xpath = makeXPath($html);

    $topTitleNodes = $xpath->query('//*[contains(@class, "tobetr")]');
    foreach ($topTitleNodes as $titleNode) {
        $title = trim($titleNode->nodeValue);
        if (empty($title)) continue;

        $topNum = '';
        $parent = $titleNode->parentNode;
        $numNode = $xpath->query('.//*[contains(@class, "tofnum")]', $parent);
        if ($numNode->length > 0) {
            $topNum = trim($numNode->item(0)->nodeValue);
        }

        $vorlageUrl = '';
        $vorlageLinkNode = $xpath->query(
            './/a[contains(@class, "smc_datatype_vo") and contains(@class, "smc_field_voname")]',
            $parent
        );
        if ($vorlageLinkNode->length > 0) {
            $vorlageUrl = cleanHref($vorlageLinkNode->item(0)->getAttribute('href'));
        }

        $niederschriftUrls = [];
        $allLinks = $xpath->query('.//a', $parent);
        foreach ($allLinks as $link) {
            $href = $link->getAttribute('href');
            $text = trim($link->nodeValue);
            if (preg_match('/niederschrift/i', $text . ' ' . $href)) {
                $niederschriftUrls[] = cleanHref($href);
            }
        }

        $tops[] = [
            'title' => cleanText($title),
            'num' => cleanText($topNum),
            'vorlage_url' => $vorlageUrl,
            'niederschrift_urls' => $niederschriftUrls,
        ];
    }

    return $tops;
}

function parseListRows(string $html, int $maxEntries): array {
    $xpath = makeXPath($html);
    $rows = $xpath->query('//tr[contains(@class,"smc-t-r-l")]');

    $items = [];
    $count = 0;
    foreach ($rows as $row) {
        if ($count >= $maxEntries) {
            break;
        }

        try {
            $titleAttr = $xpath->query('descendant::td[contains(@class,"dovorgang")]/a/@title', $row);
            $title = '';
            if ($titleAttr->length > 0) {
                $fullTitle = $titleAttr->item(0)->nodeValue;
                $colonPos = strpos($fullTitle, ': ');
                $title = $colonPos !== false ? substr($fullTitle, $colonPos + 2) : $fullTitle;
            }

            $linkNode = $xpath->query('descendant::td[contains(@class,"dovorgang")]/a/@href', $row);
            $link = $linkNode->length > 0 ? $linkNode->item(0)->nodeValue : '';

            $dateNode = $xpath->query('descendant::ul[contains(@class,"smc-detail-list")]/li[1]', $row);
            $date = $dateNode->length > 0 ? trim($dateNode->item(0)->nodeValue) : '';

            $tagNode = $xpath->query('descendant::td[contains(@class,"doart")]', $row);
            $tag = $tagNode->length > 0 ? trim($tagNode->item(0)->nodeValue) : '';

            $documents = [];
            $docContainers = $xpath->query('descendant::td[contains(@class,"xxdocs")]//div[contains(@class,"smc-dg-ds-1")]', $row);
            foreach ($docContainers as $docContainer) {
                $nameLink = $xpath->query('.//div[contains(@class,"smc-el-h")]/a', $docContainer);
                if ($nameLink->length > 0) {
                    $docName = trim($nameLink->item(0)->nodeValue);
                    $docHref = $nameLink->item(0)->getAttribute('href');
                    $docDateNode = $xpath->query('.//ul[contains(@class,"smc-detail-list")]/li[1]', $docContainer);
                    $docDate = $docDateNode->length > 0 ? trim($docDateNode->item(0)->nodeValue) : $date;

                    if (!empty($docName) && !empty($docHref)) {
                        $documents[] = [
                            'name' => cleanText($docName),
                            'url' => cleanHref($docHref),
                            'date' => $docDate,
                        ];
                    }
                }
            }

            if (!empty($title) && !empty($link)) {
                $items[] = [
                    'title' => cleanText($title),
                    'link' => cleanHref($link),
                    'date' => $date,
                    'tag' => cleanText($tag),
                    'documents' => $documents,
                ];
                $count++;
            }
        } catch (Exception $e) {
            continue;
        }
    }

    return $items;
}

function enrichItemsWithDetails(array $items, bool $bypassCache): array {
    // The Beratungen URL comes from the detail URL (__kvonr), not from the
    // fetched HTML, so both can be resolved in one batch and fill the same
    // connection slots instead of waiting for a second round trip.
    $detailUrls = array_column($items, 'link');
    $kvonrByUrl = [];
    $isSitzungByUrl = [];
    $beratungenUrls = [];

    foreach ($detailUrls as $url) {
        if (preg_match('/__kvonr=(\d+)/', $url, $m)) {
            $kvonrByUrl[$url] = $m[1];
        }
        $isSitzungByUrl[$url] = (strpos($url, '/si') !== false);
        if (!$isSitzungByUrl[$url] && isset($kvonrByUrl[$url])) {
            $beratungenUrls[BASE_URL . 'vo0053.asp?__kvonr=' . $kvonrByUrl[$url]] = $kvonrByUrl[$url];
        }
    }

    $htmlByUrl = fetchHtmlBatch(
        array_merge($detailUrls, array_keys($beratungenUrls)),
        CACHE_TTL_DETAIL,
        $bypassCache
    );

    $detailHtmlByUrl = [];
    $detailMetaByUrl = [];
    foreach ($detailUrls as $url) {
        if (!isset($htmlByUrl[$url])) {
            continue;
        }
        $detailHtmlByUrl[$url] = $htmlByUrl[$url];
        $detailMetaByUrl[$url] = parseDetailHtml($htmlByUrl[$url]);
    }

    $beratungenByKvonr = [];
    foreach ($beratungenUrls as $burl => $kvonr) {
        if (isset($htmlByUrl[$burl])) {
            $beratungenByKvonr[$kvonr] = parseBeratungenHtml($htmlByUrl[$burl]);
        }
    }

    $tagesordnungByUrl = [];
    foreach ($detailHtmlByUrl as $url => $html) {
        if ($isSitzungByUrl[$url]) {
            $cacheKey = cacheKey('tagesordnung', $url);
            if (!$bypassCache) {
                $cached = cacheGet($cacheKey, CACHE_TTL_DETAIL);
                if ($cached !== null) {
                    $decoded = json_decode($cached, true);
                    // An empty agenda is never useful, so it is treated as a
                    // miss and re-parsed rather than served for 24 hours.
                    if (is_array($decoded) && $decoded !== []) {
                        $tagesordnungByUrl[$url] = $decoded;
                        continue;
                    }
                }
            }
            $tagesordnung = parseTagesordnungHtml($html);
            $tagesordnungByUrl[$url] = $tagesordnung;
            if ($tagesordnung !== []) {
                cacheSet($cacheKey, json_encode($tagesordnung));
            } else {
                // Either genuinely empty or the markup moved — caching either
                // for a day would hide the difference, so it stays a miss.
                logEvent('WARN', sprintf('no Tagesordnung extracted from %s', $url));
            }
        }
    }

    foreach ($items as &$item) {
        $url = $item['link'];
        $meta = $detailMetaByUrl[$url] ?? ['betreff' => '', 'vorlage' => '', 'aktenzeichen' => '', 'art' => ''];

        if ($isSitzungByUrl[$url]) {
            $tagesordnung = $tagesordnungByUrl[$url] ?? [];
            $item['content'] = buildItemContent($meta, $item['documents'], [], $tagesordnung);
        } else {
            $kvonr = $kvonrByUrl[$url] ?? null;
            $beratungen = $kvonr ? ($beratungenByKvonr[$kvonr] ?? []) : [];
            $item['content'] = buildItemContent($meta, $item['documents'], $beratungen);
        }
    }
    unset($item);

    return $items;
}

function buildItemContent(array $meta, array $documents, array $beratungen, array $tagesordnung = []): string {
    $parts = [];

    $metadataLines = [];
    if (!empty($meta['betreff'])) $metadataLines[] = '<strong>Betreff:</strong> ' . cleanText($meta['betreff']);
    if (!empty($meta['vorlage'])) $metadataLines[] = '<strong>Vorlage:</strong> ' . cleanText($meta['vorlage']);
    if (!empty($meta['aktenzeichen'])) $metadataLines[] = '<strong>Aktenzeichen:</strong> ' . cleanText($meta['aktenzeichen']);
    if (!empty($meta['art'])) $metadataLines[] = '<strong>Art:</strong> ' . cleanText($meta['art']);
    if (!empty($metadataLines)) {
        $parts[] = '<div class="metadata" style="line-height: 1.2;">' . implode('<br>', $metadataLines) . '</div>' . PHP_EOL;
    }

    if (!empty($documents)) {
        $docLines = ['<div class="documents"><strong>Dokumente:</strong><ul>'];
        foreach ($documents as $doc) {
            $docLines[] = sprintf(
                '  <li><a href="%s">%s</a> <span class="date">(%s)</span></li>',
                htmlspecialchars($doc['url'], ENT_XML1),
                $doc['name'],
                htmlspecialchars($doc['date'] ?? '', ENT_XML1, 'UTF-8')
            );
        }
        $docLines[] = '</ul></div>';
        $parts[] = implode(PHP_EOL, $docLines) . PHP_EOL;
    }

    if (!empty($beratungen)) {
        $bLines = ['<div class="beratungen"><strong>Beratungen:</strong><ul>'];
        foreach ($beratungen as $beratung) {
            $bLines[] = sprintf('  <li><a href="%s">%s</a>', htmlspecialchars($beratung['url'], ENT_XML1), $beratung['title']);
            if (!empty($beratung['documents'])) {
                $bLines[] = '<ul>';
                foreach ($beratung['documents'] as $doc) {
                    $bLines[] = sprintf('    <li><a href="%s">%s</a></li>', htmlspecialchars($doc['url'], ENT_XML1), $doc['name']);
                }
                $bLines[] = '</ul>';
            }
            $bLines[] = '</li>';
        }
        $bLines[] = '</ul></div>';
        $parts[] = implode(PHP_EOL, $bLines) . PHP_EOL;
    }

    if (!empty($tagesordnung)) {
        $tLines = ['<div class="tagesordnung"><strong>Tagesordnung:</strong><ul>'];
        foreach ($tagesordnung as $top) {
            $topTitle = (!empty($top['num']) ? $top['num'] . ' - ' : '') . $top['title'];
            $tLines[] = sprintf('  <li>%s', $topTitle);
            if (!empty($top['vorlage_url'])) {
                $tLines[] = sprintf(' <a href="%s">(Vorlage)</a>', htmlspecialchars($top['vorlage_url'], ENT_XML1));
            }
            foreach ($top['niederschrift_urls'] as $url) {
                $tLines[] = sprintf(' <a href="%s">(Niederschrift)</a>', htmlspecialchars($url, ENT_XML1));
            }
            $tLines[] = '</li>';
        }
        $tLines[] = '</ul></div>';
        $parts[] = implode(PHP_EOL, $tLines) . PHP_EOL;
    }

    return implode('', $parts);
}

function wrapCdata(string $content): string {
    $escaped = str_replace(']]>', ']]]]><![CDATA[>', $content);
    return '<![CDATA[' . $escaped . ']]>';
}

function toAtom(array $items): string {
    $now = date('c');
    $feedUrlXml = htmlspecialchars(FEED_URL, ENT_XML1);
    $feedTitleXml = htmlspecialchars(FEED_TITLE, ENT_XML1);

    $entries = '';
    foreach ($items as $item) {
        $date = $now;
        if (!empty($item['date'])) {
            $cleanDate = preg_replace('/[^\d.]/', '', $item['date']);
            $dateObj = DateTime::createFromFormat('d.m.Y', $cleanDate)
                ?: DateTime::createFromFormat('Y-m-d', $cleanDate)
                ?: DateTime::createFromFormat('d/m/Y', $cleanDate);
            if ($dateObj instanceof DateTime) {
                $errors = DateTime::getLastErrors();
                $hasIssues = $errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
                if (!$hasIssues) {
                    $date = $dateObj->format('c');
                }
            }
        }

        $link = $item['link'] ?? '';
        $title = $item['title'] ?? '';
        $content = $item['content'] ?? '';
        if ($link === '' || $title === '') {
            continue;
        }

        $linkXml = htmlspecialchars($link, ENT_XML1);
        $titleXml = $title;

        $entry = "  <entry>\n"
            . "    <id>{$linkXml}</id>\n"
            . "    <title>{$titleXml}</title>\n"
            . "    <link href=\"{$linkXml}\"/>\n"
            . "    <updated>{$date}</updated>\n";

        if (!empty($item['tag'])) {
            $tagXml = htmlspecialchars($item['tag'], ENT_XML1);
            $entry .= "    <category term=\"{$tagXml}\"/>\n";
        }

        $entry .= "    <content type=\"html\">" . wrapCdata($content) . "</content>\n"
            . "  </entry>\n";

        $entries .= $entry;
    }

    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feed xmlns="http://www.w3.org/2005/Atom">
  <id>{$feedUrlXml}</id>
  <title>{$feedTitleXml}</title>
  <link href="{$feedUrlXml}"/>
  <updated>{$now}</updated>
  <generator uri="https://github.com/FreshRSS/FreshRSS" version="1.0">FreshRSS Adapter</generator>
  {$entries}</feed>
XML;
}

function assertValidFeedXml(string $xml): void {
    if (trim($xml) === '') {
        throw new RuntimeException('Assembled feed is empty.');
    }
    $priorSetting = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $dom = new DOMDocument();
    $ok = $dom->loadXML($xml, LIBXML_NONET);
    $errors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($priorSetting);

    if (!$ok) {
        $firstError = $errors[0]->message ?? 'unknown XML error';
        throw new RuntimeException('Assembled feed is not well-formed XML: ' . trim($firstError));
    }
    if ($dom->documentElement === null || $dom->documentElement->localName !== 'feed') {
        throw new RuntimeException('Assembled feed is missing its root <feed> element.');
    }
}

// ---------------------------------------------------------------------
// Response helpers
// ---------------------------------------------------------------------

/**
 * Send the feed, honoring conditional requests. Anything PHP wrote into the
 * output buffer is discarded first: it would land in front of the XML and make
 * the feed unparseable.
 */
function sendFeed(string $atom, int $mtime): void {
    discardBufferedOutput();

    $etag = '"' . sha1($atom) . '"';
    header('Content-Type: application/atom+xml; charset=utf-8');
    header('Cache-Control: public, max-age=' . CACHE_TTL_FEED);
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');

    $clientEtag = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
    $clientSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? null;
    $notModified = ($clientEtag !== null && trim($clientEtag) === $etag)
        || ($clientSince !== null && strtotime($clientSince) !== false && strtotime($clientSince) >= $mtime);

    if ($notModified) {
        http_response_code(304);
        return;
    }

    echo $atom;
}

/**
 * Answer with a plain-text error. The one place that knows the buffer must be
 * dropped before headers, shared by the shutdown handler and the catch block.
 */
function sendError(int $status, string $message): void {
    discardBufferedOutput();
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
}

// ---------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------

// A fatal error bypasses the try/catch below; log it and still answer with a
// readable message instead of a truncated body.
register_shutdown_function(function () {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        logEvent('ERROR', 'fatal: ' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line']);
        // If the body is already on the wire, appending anything would corrupt a
        // response the client may have received intact; the log line is all we
        // can add at that point.
        if (!headers_sent()) {
            sendError(500, 'Error: ' . $error['message']);
        }
    }
});

try {
    $feedCacheKey = cacheKey('feed', 'max-entries=' . $maxEntries);
    $atom = null;
    $feedMtime = time();

    if (!$noCache) {
        $cachedFeed = cacheGetWithAge($feedCacheKey, CACHE_TTL_FEED);
        if ($cachedFeed !== null) {
            try {
                assertValidFeedXml($cachedFeed['value']);
                $atom = $cachedFeed['value'];
                $feedMtime = $cachedFeed['mtime'];
            } catch (RuntimeException $e) {
                logEvent('WARN', 'discarding cached feed: ' . $e->getMessage());
            }
        }
    }

    if ($atom === null) {
        $listHtml = fetchHtml(FEED_URL, CACHE_TTL_LIST, $noCache);
        $items = parseListRows($listHtml, $maxEntries);

        if ($items === []) {
            // Zero rows means the list page is not what we expect: a marker
            // moved, or an error page came back with HTTP 200. An empty feed
            // looks like a valid feed, so never build or cache one — prefer an
            // old copy, otherwise fail loudly.
            logEvent('WARN', 'no entries parsed from the list page; markup may have changed');
            $staleFeed = cacheGetWithAge($feedCacheKey, PHP_INT_MAX);
            if ($staleFeed === null) {
                throw new RuntimeException('No entries could be parsed from the list page.');
            }
            assertValidFeedXml($staleFeed['value']);
            logEvent('WARN', 'served stale feed instead of an empty one');
            $atom = $staleFeed['value'];
            $feedMtime = $staleFeed['mtime'];
        } else {
            $items = enrichItemsWithDetails($items, $noCache);
            $atom = toAtom($items);
            assertValidFeedXml($atom);
            cacheSet($feedCacheKey, $atom);

            // Advertise the mtime of the file we just wrote, not the moment the
            // request started: a later cache hit serves that same mtime, and a
            // mismatch would make If-Modified-Since never match.
            $feedMtime = @filemtime(cacheFilePath($feedCacheKey)) ?: time();

            // One line per successful rebuild answers "is content flowing?"
            // without having to inspect the feed itself.
            $documentCount = 0;
            foreach ($items as $item) {
                $documentCount += count($item['documents'] ?? []);
            }
            logEvent('INFO', sprintf(
                'feed rebuilt: max-entries=%d entries=%d documents=%d',
                $maxEntries,
                count($items),
                $documentCount
            ));
        }
    }

    cacheCleanup(max(CACHE_TTL_LIST, CACHE_TTL_DETAIL, CACHE_TTL_FEED) * 3);

    sendFeed($atom, $feedMtime);
} catch (Throwable $e) {
    logEvent('ERROR', sprintf(
        'request failed for max-entries=%d: %s: %s',
        $maxEntries,
        get_class($e),
        $e->getMessage()
    ));
    sendError(500, 'Error: ' . $e->getMessage());
}