<?php

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Page cache
// ---------------------------------------------------------------------------

function cache_should_bypass(array $config): bool
{
    if (empty($config['cache']['enabled'])) {
        return true;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return true;
    }
    if (isset($_GET['q']) || isset($_GET['partial'])) {
        return true;
    }
    $hasSession = !empty($_COOKIE[session_name()]);
    $hasRememberMe = !empty($_COOKIE[get_remember_me_cookie_name()]);

    if ($hasSession || $hasRememberMe) {
        start_admin_session();
        maybe_restore_admin_from_cookie();
        if (is_admin_logged_in()) {
            return true;
        }
    }
    return false;
}

function cache_page_request_key(string $requestPath, array $query): ?string
{
    if ($query === []) {
        return $requestPath;
    }
    if (count($query) !== 1 || !array_key_exists('page', $query) || is_array($query['page'])) {
        return null;
    }
    $page = filter_var($query['page'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 2, 'max_range' => 1000],
    ]);
    return $page === false ? null : $requestPath . '?page=' . $page;
}

function cache_policy(string $bucket): array
{
    return match ($bucket) {
        'page' => [
            'ttl' => 86400,
            'max_files' => 2048,
            'max_bytes' => 256 * 1024 * 1024,
            'max_entry_bytes' => 16 * 1024 * 1024,
        ],
        'og' => [
            'ttl' => 7 * 86400,
            'max_files' => 1024,
            'max_bytes' => 512 * 1024 * 1024,
            'max_entry_bytes' => 16 * 1024 * 1024,
        ],
        default => throw new InvalidArgumentException('Unknown cache bucket.'),
    };
}

function cache_validate_policy(array $policy): array
{
    foreach (['ttl', 'max_files', 'max_bytes', 'max_entry_bytes'] as $name) {
        if (!isset($policy[$name]) || !is_int($policy[$name]) || $policy[$name] < 1) {
            throw new InvalidArgumentException('Invalid cache policy.');
        }
    }
    if ($policy['max_entry_bytes'] > $policy['max_bytes']) {
        throw new InvalidArgumentException('Invalid cache entry capacity.');
    }
    return $policy;
}

function cache_file_is_fresh(string $path, int $ttl): bool
{
    if (!is_file($path) || !is_readable($path)) {
        return false;
    }
    $modified = @filemtime($path);
    if ($modified === false || (time() - $modified) > $ttl) {
        @unlink($path);
        return false;
    }
    return true;
}

function cache_prune_directory(string $directory, array $policy, string $preservePath = ''): void
{
    $policy = cache_validate_policy($policy);
    if (!is_dir($directory)) {
        return;
    }
    $now = time();
    $entries = [];
    $totalBytes = 0;
    foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
        if (!$entry->isFile()) {
            continue;
        }
        if (str_starts_with($entry->getFilename(), '.')) {
            if (str_ends_with($entry->getFilename(), '.tmp') && ($now - $entry->getMTime()) > 300) {
                @unlink($entry->getPathname());
            }
            continue;
        }
        $path = $entry->getPathname();
        $modified = $entry->getMTime();
        if (($now - $modified) > $policy['ttl'] && $path !== $preservePath) {
            @unlink($path);
            continue;
        }
        $size = max(0, $entry->getSize());
        $entries[] = ['path' => $path, 'modified' => $modified, 'size' => $size];
        $totalBytes += $size;
    }
    usort($entries, static function (array $left, array $right): int {
        return [$left['modified'], $left['path']] <=> [$right['modified'], $right['path']];
    });
    $remainingFiles = count($entries);
    foreach ($entries as $entry) {
        if ($remainingFiles <= $policy['max_files'] && $totalBytes <= $policy['max_bytes']) {
            break;
        }
        if ($entry['path'] === $preservePath) {
            continue;
        }
        if (@unlink($entry['path'])) {
            $remainingFiles--;
            $totalBytes -= $entry['size'];
        }
    }
}

function cache_store_file(string $path, string $content, array $policy): bool
{
    $policy = cache_validate_policy($policy);
    if (strlen($content) > $policy['max_entry_bytes']) {
        return false;
    }
    $directory = dirname($path);
    if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
        return false;
    }
    try {
        $temporary = $directory . '/.' . basename($path) . '.' . bin2hex(random_bytes(8)) . '.tmp';
    } catch (Throwable) {
        return false;
    }
    if (@file_put_contents($temporary, $content, LOCK_EX) !== strlen($content)) {
        @unlink($temporary);
        return false;
    }
    @chmod($temporary, 0644);
    $lock = @fopen($directory . '/.capacity.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        if (is_resource($lock)) fclose($lock);
        @unlink($temporary);
        return false;
    }
    $stored = @rename($temporary, $path);
    if ($stored) {
        @touch($path);
        cache_prune_directory($directory, $policy, $path);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    if (!$stored) {
        @unlink($temporary);
    }
    return $stored;
}

function get_cache_file_path(string $key, string $ext = 'html'): string
{
    return PUREBLOG_CACHE_PATH . '/' . md5($key) . '.' . $ext;
}

function cache_read(string $key, int $ttl = 0, string $ext = 'html'): ?string
{
    $path = get_cache_file_path($key, $ext);
    $effectiveTtl = $ttl > 0 ? $ttl : cache_policy('page')['ttl'];
    if (!cache_file_is_fresh($path, $effectiveTtl)) {
        return null;
    }
    $content = file_get_contents($path);
    return $content !== false ? $content : null;
}

function cache_write(string $key, string $content, string $ext = 'html'): void
{
    $timestamp = gmdate('Y-m-d H:i:s') . ' UTC';
    if ($ext === 'xml') {
        $content = str_replace('</rss>', '<!-- Cached at ' . $timestamp . " -->\n</rss>", $content);
    } else {
        $content .= "\n<!-- Cached at " . $timestamp . ' -->';
    }
    cache_store_file(get_cache_file_path($key, $ext), $content, cache_policy('page'));
}

function cache_clear(): void
{
    if (!is_dir(PUREBLOG_CACHE_PATH)) {
        return;
    }
    $files = glob(PUREBLOG_CACHE_PATH . '/*') ?: [];
    foreach ($files as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    $ogDir = PUREBLOG_CACHE_PATH . '/og';
    if (is_dir($ogDir)) {
        $ogFiles = glob($ogDir . '/*') ?: [];
        foreach ($ogFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}

// ---------------------------------------------------------------------------
// Version helpers
// ---------------------------------------------------------------------------

function detect_current_pureblog_version(): string
{
    $versionFile = PUREBLOG_BASE_PATH . '/VERSION';
    if (is_file($versionFile)) {
        $raw = @file_get_contents($versionFile);
        if (is_string($raw)) {
            $fromFile = trim($raw);
            if ($fromFile !== '') {
                return $fromFile;
            }
        }
    }

    if (defined('PUREBLOG_VERSION') && is_string(PUREBLOG_VERSION) && PUREBLOG_VERSION !== '' && strtolower(PUREBLOG_VERSION) !== 'unknown') {
        return PUREBLOG_VERSION;
    }

    return 'unknown';
}

