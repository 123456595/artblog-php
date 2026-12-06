<?php

declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | 附件下载：图片验证码 -> 一次性短效令牌 -> 流式下载
 |--------------------------------------------------------------------------
 | 附件真实路径存放在 storage/attachments，不在 Web 根目录下，
 | 访客无法通过猜测 URL 直接拿到文件。
 */

final class Attachment
{
    private const CHALLENGE_TTL = 300;   // 验证码 5 分钟
    private const TOKEN_TTL = 120;       // 下载令牌 2 分钟
    private const MAX_CHALLENGE_TRIES = 5;
    private const FAIL_WINDOW = 900;     // 失败限流窗口 15 分钟
    private const MAX_FAILS = 10;
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** 生成一张验证码图片（base64 data URL） */
    public static function challenge(int $attachmentId): array
    {
        $row = Content::attachment($attachmentId);
        if (!$row) {
            Http::error(404, '附件不存在');
        }

        $method = self::method();
        if ($method !== 'captcha') {
            // 扩展点：新增验证方式时在这里接入对应的 challenge 实现
            Http::error(501, '当前附件验证方式尚未完成，请稍后再试');
        }

        $code = self::randomCode(5);
        $id = bin2hex(random_bytes(16));
        $now = time();

        $pdo = db();
        $pdo->prepare('DELETE FROM attachment_challenges WHERE expires_at < ?')
            ->execute([date('Y-m-d H:i:s', $now)]);
        $pdo->prepare('DELETE FROM attachment_tokens WHERE expires_at < ?')
            ->execute([date('Y-m-d H:i:s', $now)]);

        $pdo->prepare(
            'INSERT INTO attachment_challenges
             (id, attachment_id, answer_hash, ip, attempts, expires_at, created_at)
             VALUES (?, ?, ?, ?, 0, ?, ?)'
        )->execute([
            $id,
            $attachmentId,
            self::answerHash($id, $code),
            Http::ip(),
            date('Y-m-d H:i:s', $now + self::CHALLENGE_TTL),
            date('Y-m-d H:i:s', $now),
        ]);

        return [
            'challengeId' => $id,
            'method' => 'captcha',
            'image' => self::captchaImage($code),
            'expiresIn' => self::CHALLENGE_TTL,
            'attachment' => [
                'id' => (int) $row['id'],
                'filename' => $row['filename'],
                'ext' => $row['ext'],
                'size' => (int) $row['size'],
            ],
        ];
    }

    /** 校验验证码，通过后签发一次性下载令牌 */
    public static function verify(int $attachmentId, array $body): array
    {
        if (self::method() !== 'captcha') {
            Http::error(501, '当前附件验证方式尚未完成，请稍后再试');
        }

        $ip = Http::ip();
        if (self::tooManyFailures($ip)) {
            Http::error(429, '验证失败次数过多，请 15 分钟后再试');
        }

        $challengeId = trim((string) ($body['challengeId'] ?? ''));
        $answer = strtoupper(trim((string) ($body['answer'] ?? '')));
        if ($challengeId === '' || $answer === '') {
            Http::error(422, '请输入验证码');
        }

        $pdo = db();
        $stmt = $pdo->prepare(
            'SELECT * FROM attachment_challenges WHERE id = ? AND attachment_id = ?'
        );
        $stmt->execute([$challengeId, $attachmentId]);
        $challenge = $stmt->fetch();

        if (!$challenge) {
            Http::error(422, '验证已过期，请刷新验证码');
        }
        if (strtotime((string) $challenge['expires_at']) < time()) {
            $pdo->prepare('DELETE FROM attachment_challenges WHERE id = ?')->execute([$challengeId]);
            Http::error(422, '验证已过期，请刷新验证码');
        }
        if ((int) $challenge['attempts'] >= self::MAX_CHALLENGE_TRIES) {
            $pdo->prepare('DELETE FROM attachment_challenges WHERE id = ?')->execute([$challengeId]);
            Http::error(429, '尝试次数过多，请刷新验证码');
        }

        $pdo->prepare('UPDATE attachment_challenges SET attempts = attempts + 1 WHERE id = ?')
            ->execute([$challengeId]);

        if (!hash_equals((string) $challenge['answer_hash'], self::answerHash($challengeId, $answer))) {
            self::logAttempt($ip, false);
            Http::error(422, '验证码错误，请重试');
        }

        $pdo->prepare('DELETE FROM attachment_challenges WHERE id = ?')->execute([$challengeId]);
        self::logAttempt($ip, true);

        $token = bin2hex(random_bytes(32));
        $now = time();
        $pdo->prepare(
            'INSERT INTO attachment_tokens
             (token_hash, attachment_id, ip, used, expires_at, created_at)
             VALUES (?, ?, ?, 0, ?, ?)'
        )->execute([
            hash('sha256', $token),
            $attachmentId,
            $ip,
            date('Y-m-d H:i:s', $now + self::TOKEN_TTL),
            date('Y-m-d H:i:s', $now),
        ]);

        $att = Content::attachment($attachmentId);
        return [
            'token' => $token,
            'url' => '/api/attachments/download?token=' . rawurlencode($token),
            'expiresIn' => self::TOKEN_TTL,
            'filename' => $att['filename'] ?? 'attachment',
        ];
    }

    /** 消费一次性令牌并输出文件（不缓存） */
    public static function download(string $token): void
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 128) {
            Http::error(400, '缺少下载令牌');
        }

        $pdo = db();
        $hash = hash('sha256', $token);
        $stmt = $pdo->prepare('SELECT * FROM attachment_tokens WHERE token_hash = ?');
        $stmt->execute([$hash]);
        $row = $stmt->fetch();

        if (!$row) {
            Http::error(403, '下载链接无效或已过期');
        }
        if ((int) $row['used'] === 1) {
            Http::error(410, '下载链接已使用，请重新验证');
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            Http::error(410, '下载链接已过期，请重新验证');
        }

        $update = $pdo->prepare(
            'UPDATE attachment_tokens SET used = 1 WHERE token_hash = ? AND used = 0'
        );
        $update->execute([$hash]);
        if ($update->rowCount() !== 1) {
            Http::error(410, '下载链接已使用，请重新验证');
        }

        $att = Content::attachment((int) $row['attachment_id']);
        if (!$att) {
            Http::error(404, '附件不存在');
        }

        $base = realpath(STORAGE_DIR . DIRECTORY_SEPARATOR . 'attachments');
        $full = realpath(STORAGE_DIR . DIRECTORY_SEPARATOR . (string) $att['stored_path']);
        if ($base === false || $full === false
            || !str_starts_with($full, $base) || !is_file($full)) {
            Http::error(404, '附件文件不存在');
        }

        $filename = (string) $att['filename'];
        $fallback = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?: 'attachment';
        $fallback = str_replace(['"', '\\'], '_', $fallback);

        header('Content-Type: ' . (string) $att['mime']);
        header('Content-Length: ' . (string) filesize($full));
        header(
            'Content-Disposition: attachment; filename="' . $fallback
            . '"; filename*=UTF-8\'\'' . rawurlencode($filename)
        );
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox");
        readfile($full);
        exit;
    }

    /* ---------------- 内部工具 ---------------- */

    private static function method(): string
    {
        $value = (string) (Content::settings()['attachmentVerify'] ?? 'captcha');
        return $value === 'other' ? 'other' : 'captcha';
    }

    private static function randomCode(int $length): string
    {
        $max = strlen(self::CODE_ALPHABET) - 1;
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, $max)];
        }
        return $code;
    }

    private static function answerHash(string $challengeId, string $answer): string
    {
        return hash('sha256', $challengeId . '|' . strtoupper($answer));
    }

    private static function tooManyFailures(string $ip): bool
    {
        $since = date('Y-m-d H:i:s', time() - self::FAIL_WINDOW);
        $stmt = db()->prepare(
            'SELECT COUNT(*) FROM attachment_attempts WHERE ip = ? AND ok = 0 AND created_at >= ?'
        );
        $stmt->execute([$ip, $since]);
        return (int) $stmt->fetchColumn() >= self::MAX_FAILS;
    }

    private static function logAttempt(string $ip, bool $ok): void
    {
        db()->prepare('INSERT INTO attachment_attempts (ip, ok, created_at) VALUES (?, ?, ?)')
            ->execute([$ip, $ok ? 1 : 0, date('Y-m-d H:i:s')]);
    }

    private static function captchaImage(string $code): string
    {
        if (!function_exists('imagecreatetruecolor')) {
            return self::captchaSvg($code);
        }

        $w = 200;
        $h = 72;
        $im = imagecreatetruecolor($w, $h);
        $bg = imagecolorallocate($im, 247, 247, 242);
        imagefilledrectangle($im, 0, 0, $w, $h, $bg);

        // 低对比度干扰线
        for ($i = 0; $i < 5; $i++) {
            $line = imagecolorallocate(
                $im,
                random_int(198, 232),
                random_int(198, 232),
                random_int(198, 232)
            );
            imageline($im, 0, random_int(0, $h), $w, random_int(0, $h), $line);
        }

        $font = self::fontFile();
        $chars = str_split($code);
        $x = 20;
        foreach ($chars as $ch) {
            $color = imagecolorallocate(
                $im,
                random_int(12, 80),
                random_int(12, 80),
                random_int(12, 80)
            );
            if ($font !== null && function_exists('imagettftext')) {
                imagettftext(
                    $im,
                    random_int(24, 30),
                    random_int(-15, 15),
                    $x,
                    random_int(44, 56),
                    $color,
                    $font,
                    $ch
                );
                $x += random_int(30, 36);
            } else {
                imagestring($im, 5, $x, random_int(26, 34), $ch, $color);
                $x += 32;
            }
        }

        // 前景噪点
        for ($i = 0; $i < 150; $i++) {
            $dot = imagecolorallocate(
                $im,
                random_int(120, 220),
                random_int(120, 220),
                random_int(120, 220)
            );
            imagesetpixel($im, random_int(0, $w), random_int(0, $h), $dot);
        }

        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        imagedestroy($im);

        return 'data:image/png;base64,' . base64_encode($png);
    }

    private static function captchaSvg(string $code): string
    {
        $chars = str_split($code);
        $x = 24;
        $text = '';
        foreach ($chars as $ch) {
            $text .= '<text x="' . $x . '" y="50" font-family="monospace" font-size="34" '
                . 'font-weight="700" fill="#1e1e1b" transform="rotate('
                . random_int(-14, 14) . ' ' . $x . ' 40)">' . e($ch) . '</text>';
            $x += 32;
        }
        $lines = '';
        for ($i = 0; $i < 4; $i++) {
            $lines .= '<line x1="0" y1="' . random_int(6, 66) . '" x2="200" y2="'
                . random_int(6, 66) . '" stroke="#c9c9c0" stroke-width="1" />';
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="72" '
            . 'viewBox="0 0 200 72"><rect width="200" height="72" fill="#f7f7f2"/>'
            . $lines . $text . '</svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    private static function fontFile(): ?string
    {
        $candidates = [
            ROOT . '/backend/fonts/captcha.ttf',
            'C:/Windows/Fonts/arialbd.ttf',
            'C:/Windows/Fonts/arial.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/System/Library/Fonts/Supplemental/Arial Bold.ttf',
        ];
        foreach ($candidates as $file) {
            if (is_file($file)) {
                return $file;
            }
        }
        return null;
    }
}
