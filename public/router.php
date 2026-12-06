<?php

declare(strict_types=1);

/*
 | php -S 内置服务器路由：
 |   php -d extension=pdo_sqlite -d extension=sqlite3 -S 127.0.0.1:8080 -t public public/router.php
 */

$path = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

/**
 * 图片强缓存：哈希文件名长缓存 + immutable；其余图片 7 天，并带 ETag / Last-Modified。
 * 内置服务器默认不透传自定义头，所以这里手动输出。
 */
function router_serve_image(string $file, string $path): void
{
    $mtime = (int) (filemtime($file) ?: time());
    $size = (int) (filesize($file) ?: 0);
    $etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';
    $hashed = (bool) preg_match('#/[0-9a-f]{16}(?:_\d+w|_p)?\.(jpe?g|png|gif|webp|avif)$#i', $path);

    header('Cache-Control: ' . ($hashed
        ? 'public, max-age=31536000, immutable'
        : 'public, max-age=604800'));
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('X-Content-Type-Options: nosniff');

    $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    $ifModified = trim((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
    $normalize = static fn(string $value): string => trim(preg_replace('/^W\//', '', trim($value)), '"');
    $matched = false;
    foreach (explode(',', $ifNoneMatch) as $candidate) {
        if ($candidate !== '' && $normalize($candidate) === $normalize($etag)) {
            $matched = true;
            break;
        }
    }
    if (
        $matched
        || ($ifNoneMatch === '' && $ifModified !== '' && (strtotime($ifModified) ?: 0) >= $mtime)
    ) {
        http_response_code(304);
        return;
    }

    $types = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif',
    ];
    $ext = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . $size);
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
        readfile($file);
    }
}

/* 已存在的静态文件直接透传（assets / uploads / favicon 等） */
if ($path !== '/' && is_file(__DIR__ . $path)) {
    if (preg_match('#^/uploads/.+\.(jpe?g|png|gif|webp|avif)$#i', $path)) {
        router_serve_image(__DIR__ . $path, $path);
        return true;
    }
    return false;
}

if (preg_match('#^/api(/|$)#', $path)) {
    require __DIR__ . '/api.php';
    return true;
}
if ($path === '/sitemap.xml') {
    require __DIR__ . '/sitemap.php';
    return true;
}
if ($path === '/rss.xml') {
    require __DIR__ . '/rss.php';
    return true;
}

require __DIR__ . '/index.php';
return true;
