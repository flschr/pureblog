<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/functions.php';

function cache_security_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = sys_get_temp_dir() . '/pureblog-cache-security-' . bin2hex(random_bytes(8));
$policy = ['ttl' => 60, 'max_files' => 2, 'max_bytes' => 8, 'max_entry_bytes' => 4];

try {
    cache_security_assert(cache_page_request_key('/blog/', []) === '/blog/', 'A queryless public path did not receive its canonical key.');
    cache_security_assert(cache_page_request_key('/blog/', ['page' => '2']) === '/blog/?page=2', 'A valid page query did not receive its canonical key.');
    cache_security_assert(cache_page_request_key('/blog/', ['page' => '02']) === null, 'A non-canonical page value entered the public cache.');
    cache_security_assert(cache_page_request_key('/blog/', ['utm_source' => 'attacker']) === null, 'An unknown query parameter entered the public cache.');
    cache_security_assert(cache_page_request_key('/blog/', ['page' => '1001']) === null, 'An unbounded page number entered the public cache.');
    cache_security_assert(cache_page_request_key('/blog/', ['page' => ['2']]) === null, 'An array page parameter entered the public cache.');

    cache_security_assert(cache_store_file($root . '/one.cache', '1111', $policy), 'The first bounded cache entry was not stored.');
    touch($root . '/one.cache', time() - 3);
    cache_security_assert(cache_store_file($root . '/two.cache', '2222', $policy), 'The second bounded cache entry was not stored.');
    touch($root . '/two.cache', time() - 2);
    cache_security_assert(cache_store_file($root . '/three.cache', '3333', $policy), 'The newest bounded cache entry was not stored.');
    cache_security_assert(!is_file($root . '/one.cache'), 'The oldest cache entry survived the file and byte quotas.');
    cache_security_assert(is_file($root . '/two.cache') && is_file($root . '/three.cache'), 'Capacity pruning removed a newer cache entry.');
    cache_security_assert(!cache_store_file($root . '/oversized.cache', '12345', $policy), 'An oversized individual cache entry was stored.');
    cache_security_assert(!is_file($root . '/oversized.cache'), 'An oversized cache write left a published file.');
    cache_security_assert(glob($root . '/.*.tmp') === [], 'Atomic cache storage left a temporary file behind.');

    file_put_contents($root . '/stale.cache', 'old');
    touch($root . '/stale.cache', time() - 120);
    cache_security_assert(!cache_file_is_fresh($root . '/stale.cache', 60), 'An expired cache entry was served.');
    cache_security_assert(!is_file($root . '/stale.cache'), 'An expired cache entry was not removed.');

    echo "PASS: canonical public cache keys, atomic writes, TTL, and file/byte capacity limits\n";
} finally {
    if (is_dir($root)) {
        foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
            $entry->isFile() ? unlink($entry->getPathname()) : null;
        }
        rmdir($root);
    }
}
