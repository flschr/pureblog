<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/functions.php';

try {
    echo json_encode(
        ['synchronized' => social_sync()],
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Pure Blog Plus social synchronization failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
