<?php

declare(strict_types=1);

// PHP's development server does not use Espo's .htaccess rewrites.
if (PHP_SAPI !== 'cli-server' || getenv('ELI_PRIVATE_FIXTURE') !== '1' ||
    ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(403);
    return;
}

header('Cache-Control: no-store');
$site = getcwd();
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/' || $path === '/index.php') {
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    chdir($site . '/public');
    require 'index.php';
    return;
}

if ($path === '/oauth-callback.php' && getenv('ELI_GOOGLE_LOCAL_TEST') === '1') {
    $_SERVER['SCRIPT_NAME'] = '/oauth-callback.php';
    chdir($site . '/public');
    require 'oauth-callback.php';
    return;
}

if (str_starts_with($path, '/api/v1/')) {
    $_SERVER['SCRIPT_NAME'] = '/api/v1/index.php';
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    chdir($site . '/public/api/v1');
    require 'index.php';
    return;
}

if (preg_match('~^/client/(?:[\w.-]+/)*[\w.-]+\.(?:css|js|map|tpl|woff2?|ttf|png|jpg|gif|svg|ico|webmanifest)$~D', $path) &&
    !str_contains($path, '..') && is_file($site . $path)) {
    if (str_ends_with($path, '.webmanifest')) {
        header('Content-Type: application/manifest+json');
        readfile($site . $path);
        return;
    }
    return false;
}

http_response_code(404);
