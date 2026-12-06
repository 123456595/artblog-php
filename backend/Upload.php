<?php

declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | 上传：三重校验（扩展名 / MIME / getimagesize）+ 哈希落盘 + WebP 缩略图
 |--------------------------------------------------------------------------
 */

final class Upload
{
    private const MAX_BYTES = 8 * 1024 * 1024; // 8MB
    private const ALLOWED_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    private const ALLOWED_MIME = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    private const THUMB_WIDTH = 480;
    private const PREVIEW_MAX = 280;
    private const PREVIEW_QUALITY = 50;
    private const PREVIEW_BYTES = 512 * 1024;

    /* 附件：docx / xlsx / pdf */
    private const ATT_MAX_BYTES = 20 * 1024 * 1024; // 20MB
    private const ATT_MIME = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pdf' => 'application/pdf',
    ];

    public static function handle(array $file, ?array $preview = null): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            Http::error(422, '上传失败，错误码 ' . (int) ($file['error'] ?? -1));
        }
        if (($file['size'] ?? 0) > self::MAX_BYTES) {
            Http::error(422, '文件超过 8MB 上限');
        }

        $tmp = (string) $file['tmp_name'];
        $origName = (string) ($file['name'] ?? 'image');

        // 1) 扩展名
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXT, true)) {
            Http::error(422, '不支持的文件类型');
        }

        // 2) MIME（finfo）
        $mime = '';
        if (class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = (string) $finfo->file($tmp);
        }
        if ($mime !== '' && !in_array($mime, self::ALLOWED_MIME, true)) {
            Http::error(422, '文件内容与类型不符');
        }

        // 3) 真的是图片
        $info = @getimagesize($tmp);
        if ($info === false) {
            Http::error(422, '文件不是有效图片');
        }
        [$width, $height] = $info;

        // 前端同时上传的极小缩略图（WebP，长边 <= 400，512KB 内）
        $previewTmp = null;
        if (is_array($preview)) {
            $previewError = (int) ($preview['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($previewError !== UPLOAD_ERR_NO_FILE && $previewError !== UPLOAD_ERR_OK) {
                Http::error(422, '缩略图上传失败，错误码 ' . $previewError);
            }
            if ($previewError === UPLOAD_ERR_OK) {
                if ((int) ($preview['size'] ?? 0) > self::PREVIEW_BYTES) {
                    Http::error(422, '缩略图体积过大');
                }
                $previewTmp = (string) $preview['tmp_name'];
                $previewInfo = @getimagesize($previewTmp);
                if ($previewInfo === false) {
                    Http::error(422, '缩略图不是有效图片');
                }
                if (max($previewInfo[0], $previewInfo[1]) > 400) {
                    Http::error(422, '缩略图尺寸过大');
                }
                if (class_exists('finfo')) {
                    $previewMime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($previewTmp);
                    if ($previewMime !== '' && $previewMime !== 'image/webp') {
                        Http::error(422, '缩略图必须是 WebP');
                    }
                }
            }
        }

        // 落盘：/uploads/YYYY/mm/hash.webp（统一 WebP，原图不落盘）
        $sub = date('Y') . DIRECTORY_SEPARATOR . date('m');
        $dir = UPLOAD_DIR . DIRECTORY_SEPARATOR . $sub;
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            Http::error(500, '无法创建上传目录');
        }
        $hash = bin2hex(random_bytes(8));
        $filename = $hash . '.webp';
        $dest = $dir . DIRECTORY_SEPARATOR . $filename;

        if ($ext === 'webp') {
            if (!move_uploaded_file($tmp, $dest)) {
                // php -S 下部分场景 move_uploaded_file 不可用，回退 copy
                if (!@copy($tmp, $dest)) {
                    Http::error(500, '保存文件失败');
                }
                @unlink($tmp);
            }
        } elseif (!self::toWebp($tmp, $ext, $dest)) {
            Http::error(422, '图片转换为 WebP 失败，请换一张图片或浏览器重试');
        }
        @chmod($dest, 0664);

        $urlBase = '/uploads/' . date('Y') . '/' . date('m') . '/';
        $path = $urlBase . $filename;

        // 极小预览图：优先使用前端上传的文件，缺省时服务端兜底生成
        $previewPath = null;
        if ($previewTmp !== null) {
            $previewName = $hash . '_p.webp';
            $previewDest = $dir . DIRECTORY_SEPARATOR . $previewName;
            if (!move_uploaded_file($previewTmp, $previewDest) && !@copy($previewTmp, $previewDest)) {
                @unlink($dest);
                Http::error(500, '保存缩略图失败');
            }
            @unlink($previewTmp);
            @chmod($previewDest, 0664);
            $previewPath = $urlBase . $previewName;
        } else {
            $previewPath = self::makeThumb($dest, 'webp', self::PREVIEW_MAX, self::PREVIEW_QUALITY, '_p');
        }

        // 媒体库 480px 缩略图（失败不阻塞）
        $thumb = self::makeThumb($dest, 'webp', self::THUMB_WIDTH);

        $row = [
            'path' => $path,
            'preview' => $previewPath,
            'filename' => $origName,
            'width' => $width,
            'height' => $height,
            'size' => (int) filesize($dest),
            'mime' => 'image/webp',
        ];
        $id = Content::addMedia($row);

        return [
            'id' => $id,
            'path' => $path,
            'preview' => $previewPath,
            'thumb' => $thumb,
            'filename' => $origName,
            'width' => $width,
            'height' => $height,
            'size' => $row['size'],
            'mime' => $row['mime'],
        ];
    }

    /**
     * 附件上传：扩展名 / MIME / 文件签名三重校验，落盘到 storage/attachments（不在 Web 根下）
     */
    public static function handleAttachment(array $file, int $postId): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            Http::error(422, '上传失败，错误码 ' . (int) ($file['error'] ?? -1));
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0) {
            Http::error(422, '文件为空');
        }
        if ($size > self::ATT_MAX_BYTES) {
            Http::error(422, '附件超过 20MB 上限');
        }

        $tmp = (string) $file['tmp_name'];
        if (!is_uploaded_file($tmp) && !is_file($tmp)) {
            Http::error(422, '附件读取失败');
        }

        $origName = basename(str_replace('\\', '/', (string) ($file['name'] ?? 'attachment')));
        $origName = preg_replace('/[\x00-\x1F\x7F]/u', '', $origName) ?: 'attachment';
        if (mb_strlen($origName) > 180) {
            $origName = mb_substr($origName, 0, 180);
        }
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!isset(self::ATT_MIME[$ext])) {
            Http::error(422, '只支持 docx、xlsx、pdf 附件');
        }

        // MIME 兜底：部分环境对 Office 文档返回 application/zip / octet-stream
        $mime = '';
        if (class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = (string) $finfo->file($tmp);
        }
        $accept = [$ext === 'pdf' ? 'application/pdf' : self::ATT_MIME[$ext]];
        $zipish = ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'];
        if ($mime !== '' && !in_array($mime, $accept, true) && !in_array($mime, $zipish, true)) {
            Http::error(422, '文件内容与类型不符');
        }

        if ($ext === 'pdf') {
            $head = (string) file_get_contents($tmp, false, null, 0, 5);
            if ($head !== '%PDF-') {
                Http::error(422, '文件不是有效的 PDF');
            }
        } else {
            $head = (string) file_get_contents($tmp, false, null, 0, 4);
            if ($head !== "PK\x03\x04") {
                Http::error(422, '文件不是有效的 Office 文档');
            }
            if (class_exists('ZipArchive')) {
                $zip = new ZipArchive();
                if ($zip->open($tmp) === true) {
                    $need = $ext === 'docx' ? 'word/document.xml' : 'xl/workbook.xml';
                    $ok = $zip->locateName($need) !== false;
                    $zip->close();
                    if (!$ok) {
                        Http::error(422, '文件结构不符合 ' . $ext . ' 格式');
                    }
                }
            }
        }

        $sub = 'attachments/' . date('Y') . '/' . date('m');
        $dir = STORAGE_DIR . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sub);
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            Http::error(500, '无法创建附件目录');
        }
        $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
        $dest = $dir . DIRECTORY_SEPARATOR . $storedName;
        if (!move_uploaded_file($tmp, $dest)) {
            if (!@copy($tmp, $dest)) {
                Http::error(500, '附件保存失败');
            }
            @unlink($tmp);
        }
        @chmod($dest, 0664);

        $storedPath = $sub . '/' . $storedName;
        $row = [
            'filename' => $origName,
            'stored_path' => $storedPath,
            'mime' => self::ATT_MIME[$ext],
            'ext' => $ext,
            'size' => $size > 0 ? $size : (int) filesize($dest),
        ];
        $id = Content::addAttachment($postId, $row);

        return [
            'id' => $id,
            'filename' => $row['filename'],
            'ext' => $row['ext'],
            'mime' => $row['mime'],
            'size' => $row['size'],
            'sizeText' => $row['size'] >= 1024 * 1024
                ? round($row['size'] / 1024 / 1024, 2) . ' MB'
                : round($row['size'] / 1024, 1) . ' KB',
        ];
    }

    /** 服务端兜底转码：非 WebP 图片直接编码为 WebP，不保留原文件 */
    private static function toWebp(string $src, string $ext, string $dest): bool
    {
        if (!extension_loaded('gd') || !function_exists('imagewebp')) {
            return false;
        }
        $reader = [
            'jpg' => 'imagecreatefromjpeg',
            'jpeg' => 'imagecreatefromjpeg',
            'png' => 'imagecreatefrompng',
            'gif' => 'imagecreatefromgif',
        ][$ext] ?? null;
        if ($reader === null || !function_exists($reader)) {
            return false;
        }
        $img = @$reader($src);
        if (!$img) {
            return false;
        }
        if (function_exists('imagepalettetotruecolor') && !imageistruecolor($img)) {
            @imagepalettetotruecolor($img);
        }
        $ok = @imagewebp($img, $dest, 84);
        imagedestroy($img);
        return $ok;
    }

    private static function makeThumb(
        string $src,
        string $ext,
        int $maxWidth,
        int $quality = 82,
        string $suffix = '_480w'
    ): ?string {
        if (!extension_loaded('gd') || $ext === 'gif') {
            return null;
        }
        // 部分主机的 GD 未编译 WebP 支持，缺少函数时直接跳过缩略图
        $reader = [
            'jpg' => 'imagecreatefromjpeg',
            'jpeg' => 'imagecreatefromjpeg',
            'png' => 'imagecreatefrompng',
            'webp' => 'imagecreatefromwebp',
        ][$ext] ?? null;
        if (
            $reader === null
            || !function_exists($reader)
            || !function_exists('imagecreatetruecolor')
            || !function_exists('imagewebp')
        ) {
            return null;
        }
        $img = @$reader($src);
        if (!$img) {
            return null;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w <= $maxWidth) {
            imagedestroy($img);
            return null; // 原图已经够小
        }
        $tw = $maxWidth;
        $th = (int) max(1, round($h * ($maxWidth / $w)));
        $thumb = imagecreatetruecolor($tw, $th);
        if (!$thumb) {
            imagedestroy($img);
            return null;
        }
        imagecopyresampled($thumb, $img, 0, 0, 0, 0, $tw, $th, $w, $h);
        $dest = preg_replace('/\.[a-z]+$/i', '', $src) . $suffix . '.webp';
        $ok = imagewebp($thumb, $dest, $quality);
        imagedestroy($img);
        imagedestroy($thumb);
        if (!$ok) {
            return null;
        }
        $rel = str_replace(realpath(PUBLIC_DIR), '', realpath($dest) ?: '');
        return str_replace(DIRECTORY_SEPARATOR, '/', $rel) ?: null;
    }
}
