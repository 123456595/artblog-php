<?php

declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | 插件运行时：提供受权限约束的公共 API
 |--------------------------------------------------------------------------
 | 插件页面由主进程 include 执行，能拿到 $plugin（本类实例）。
 | 一切数据、文件、网络能力都必须走这里的方法，权限在调用时校验。
 */

final class PluginRuntime
{
    private const MAX_READ_BYTES = 2 * 1024 * 1024;
    private const MAX_HTTP_BYTES = 2 * 1024 * 1024;
    private const MAX_ROWS = 2000;
    private const MAX_FILES = 500;

    private array $row;
    private array $manifest;
    private array $approved;
    private string $root;
    private array $page;
    private bool $isAdmin;

    public function __construct(
        array $row,
        array $manifest,
        array $approved,
        string $root,
        array $page,
        bool $isAdmin
    ) {
        $this->row = $row;
        $this->manifest = $manifest;
        $this->approved = array_values(array_map('strval', $approved));
        $this->root = rtrim($root, DIRECTORY_SEPARATOR);
        $this->page = $page;
        $this->isAdmin = $isAdmin;
    }

    /* ================================================================
     * 元信息
     * ============================================================== */

    public function slug(): string
    {
        return (string) ($this->row['slug'] ?? '');
    }

    public function name(): string
    {
        return (string) ($this->row['name'] ?? '');
    }

    public function version(): string
    {
        return (string) ($this->row['version'] ?? '');
    }

    public function page(): array
    {
        return $this->page;
    }

    public function isAdmin(): bool
    {
        return $this->isAdmin;
    }

    public function isPost(): bool
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    }

    /** @return array<int,string> */
    public function permissions(): array
    {
        return $this->approved;
    }

    public function can(string $permission): bool
    {
        return in_array($permission, $this->approved, true);
    }

    public function requirePermission(string $permission): void
    {
        if (!$this->can($permission)) {
            throw new RuntimeException('插件未获得权限：' . $permission, 403);
        }
    }

    public function url(string $pageSlug): string
    {
        return '/p/' . $this->slug() . '/' . $pageSlug;
    }

    public function adminUrl(string $pageSlug): string
    {
        return '/admin/plugins/' . $this->slug() . '/' . $pageSlug;
    }

    /* ================================================================
     * 请求 / 输出
     * ============================================================== */

    /** 读取请求参数（POST 优先于 GET），不做转义 */
    public function param(string $key, $default = null)
    {
        if (array_key_exists($key, $_POST)) {
            return $_POST[$key];
        }
        if (array_key_exists($key, $_GET)) {
            return $_GET[$key];
        }
        return $default;
    }

    public function e($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value) || is_object($value)) {
            return '';
        }
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** 后台页面的 CSRF token；公开页面返回空串 */
    public function csrf(): string
    {
        return $this->isAdmin ? Auth::csrf() : '';
    }

    /** 后台 POST 必须调用；校验失败抛异常（由外壳输出 403） */
    public function requireCsrf(): void
    {
        if (!$this->isAdmin) {
            return;
        }
        if (!$this->isPost()) {
            throw new RuntimeException('CSRF 校验失败', 403);
        }
        $token = (string) ($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($token === '' || !hash_equals(Auth::csrf(), $token)) {
            throw new RuntimeException('CSRF 校验失败', 403);
        }
    }

    /**
     * 渲染插件目录内的模板
     * - .php/.phtml/.inc：include 执行，可访问 $plugin 与 $data
     * - .html/.htm/.tpl：替换 {{ key }}（转义）与 {{{ key }}}（原样）
     */
    public function render(string $template, array $data = []): string
    {
        $file = $this->resolve($template, true);
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        if (in_array($ext, ['html', 'htm', 'tpl'], true)) {
            $html = (string) file_get_contents($file);
            return $this->applyPlaceholders($html, $data);
        }

        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__template, PluginRuntime $plugin, array $data): void {
                include $__template;
            })($file, $this, $data);
            return (string) ob_get_clean();
        } catch (Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
    }

    public function view(string $template, array $data = []): void
    {
        echo $this->render($template, $data);
    }

    /* ================================================================
     * 数据库（权限：db.read / db.write）
     * ============================================================== */

    public function dbSelect(string $sql, array $params = []): array
    {
        $this->requirePermission('db.read');
        $sql = trim($sql);
        if (preg_match('/^(select|with)\b/i', $sql) !== 1) {
            throw new RuntimeException('dbSelect 只允许 SELECT / WITH 查询', 400);
        }
        $this->assertSingleStatement($sql);
        if (preg_match('/\b(load_extension|writefile|readfile)\s*\(/i', $sql) === 1) {
            throw new RuntimeException('SQL 中包含被禁函数', 403);
        }

        $stmt = db()->prepare($sql);
        $stmt->execute($this->normalizeParams($params));

        $rows = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = $row;
            if (count($rows) > self::MAX_ROWS) {
                throw new RuntimeException('查询结果超过 ' . self::MAX_ROWS . ' 行，请增加过滤条件', 400);
            }
        }
        return $rows;
    }

    public function dbExec(string $sql, array $params = []): int
    {
        $this->requirePermission('db.write');
        $sql = trim($sql);
        if (preg_match('/^(insert|update|delete|replace)\b/i', $sql) !== 1) {
            throw new RuntimeException('dbExec 只允许 INSERT / UPDATE / DELETE / REPLACE', 400);
        }
        $this->assertSingleStatement($sql);

        $stmt = db()->prepare($sql);
        $stmt->execute($this->normalizeParams($params));
        return $stmt->rowCount();
    }

    /* ================================================================
     * 外部网络（权限：http.outbound）
     * ============================================================== */

    /**
     * @return array{status:int,headers:array<int,string>,body:string}
     */
    public function httpGet(string $url, array $options = []): array
    {
        return $this->http('GET', $url, $options);
    }

    /**
     * @return array{status:int,headers:array<int,string>,body:string}
     */
    public function httpPost(string $url, array $options = []): array
    {
        return $this->http('POST', $url, $options);
    }

    /* ================================================================
     * 插件包内文件（权限：files.read）
     * ============================================================== */

    public function read(string $relative): string
    {
        $this->requirePermission('files.read');
        $file = $this->resolve($relative, true);
        if (!is_file($file)) {
            throw new RuntimeException('文件不存在：' . $relative, 404);
        }
        if (filesize($file) > self::MAX_READ_BYTES) {
            throw new RuntimeException('文件超过 2MB 读取上限', 400);
        }
        $content = file_get_contents($file);
        return $content === false ? '' : $content;
    }

    public function exists(string $relative): bool
    {
        $this->requirePermission('files.read');
        try {
            $this->resolve($relative, true);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @return array<int,string> 相对插件根目录的路径 */
    public function listFiles(string $directory = ''): array
    {
        $this->requirePermission('files.read');
        $base = $directory === '' ? realpath($this->root) : $this->resolve($directory, false);
        if ($base === false || !is_dir($base)) {
            return [];
        }

        $root = realpath($this->root) ?: $this->root;
        $out = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if (!$item->isFile()) {
                continue;
            }
            $path = $item->getPathname();
            if (!str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $out[] = str_replace('\\', '/', substr($path, strlen($root) + 1));
            if (count($out) >= self::MAX_FILES) {
                break;
            }
        }
        sort($out);
        return $out;
    }

    /* ================================================================
     * 内部实现
     * ============================================================== */

    private function applyPlaceholders(string $html, array $data): string
    {
        $lookup = static function (array $data, string $key) {
            $cursor = $data;
            foreach (explode('.', $key) as $part) {
                if (!is_array($cursor) || !array_key_exists($part, $cursor)) {
                    return null;
                }
                $cursor = $cursor[$part];
            }
            return $cursor;
        };

        $html = (string) preg_replace_callback(
            '/\{\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}\}/',
            static function (array $m) use ($lookup, $data): string {
                $value = $lookup($data, $m[1]);
                return is_scalar($value) ? (string) $value : '';
            },
            $html
        );

        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/',
            static function (array $m) use ($lookup, $data): string {
                $value = $lookup($data, $m[1]);
                return htmlspecialchars((string) (is_scalar($value) ? $value : ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            },
            $html
        );
    }

    /**
     * 解析插件目录内的相对路径，拒绝 ../、绝对路径和符号链接逃逸
     * @param bool $mustExist 为 true 时目标必须存在
     */
    private function resolve(string $relative, bool $mustExist): string
    {
        $relative = str_replace('\\', '/', trim($relative));
        if ($relative === '' || str_contains($relative, "\0")) {
            throw new RuntimeException('非法文件路径', 400);
        }
        if (str_starts_with($relative, '/') || preg_match('/^[a-z]:/i', $relative) === 1) {
            throw new RuntimeException('只允许插件目录内的相对路径', 403);
        }
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '..' || $segment === '.') {
                throw new RuntimeException('路径不能包含 .. 或 .', 403);
            }
        }

        $root = realpath($this->root);
        if ($root === false) {
            throw new RuntimeException('插件目录不存在', 500);
        }
        $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $real = realpath($target);

        if ($real === false) {
            if ($mustExist) {
                throw new RuntimeException('文件不存在：' . $relative, 404);
            }
            return $target;
        }
        if ($real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('文件超出插件目录', 403);
        }
        return $real;
    }

    private function assertSingleStatement(string $sql): void
    {
        $scrubbed = (string) preg_replace(
            "/'(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\"/s",
            "''",
            $sql
        );
        if (str_contains(rtrim($scrubbed, "; \t\n\r"), ';')) {
            throw new RuntimeException('一次只能执行一条 SQL 语句', 400);
        }
    }

    private function normalizeParams(array $params): array
    {
        $out = [];
        foreach ($params as $key => $value) {
            if ($value === null || is_int($value) || is_float($value) || is_string($value) || is_bool($value)) {
                $out[$key] = is_bool($value) ? (int) $value : $value;
                continue;
            }
            throw new RuntimeException('SQL 参数只支持标量或 null');
        }
        return $out;
    }

    /**
     * @return array{status:int,headers:array<int,string>,body:string}
     */
    private function http(string $method, string $url, array $options): array
    {
        $this->requirePermission('http.outbound');
        $parts = $this->assertPublicUrl($url);

        $timeout = (int) ($options['timeout'] ?? 10);
        $timeout = max(1, min(20, $timeout));

        $headers = [];
        foreach ((array) ($options['headers'] ?? []) as $key => $value) {
            if (is_int($key)) {
                $line = (string) $value;
            } else {
                $line = $key . ': ' . $value;
            }
            if (str_contains($line, "\r") || str_contains($line, "\n")) {
                throw new RuntimeException('HTTP 头不允许包含换行符', 400);
            }
            $headers[] = $line;
        }

        $body = $options['body'] ?? '';
        if (is_array($body)) {
            $body = http_build_query($body);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $body = (string) $body;

        if (function_exists('curl_init')) {
            return $this->httpWithCurl($method, $url, $headers, $body, $timeout);
        }
        return $this->httpWithStream($method, $url, $headers, $body, $timeout);
    }

    private function httpWithCurl(string $method, string $url, array $headers, string $body, int $timeout): array
    {
        $responseHeaders = [];
        $responseBody = '';
        $tooLarge = false;

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('无法初始化 HTTP 请求', 500);
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $trimmed = trim($line);
                if ($trimmed !== '') {
                    $responseHeaders[] = $trimmed;
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$responseBody, &$tooLarge): int {
                if (strlen($responseBody) + strlen($chunk) > self::MAX_HTTP_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $responseBody .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body;
        } else {
            $opts[CURLOPT_HTTPGET] = true;
        }

        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($tooLarge) {
            throw new RuntimeException('响应超过 2MB 上限', 400);
        }
        if ($ok === false) {
            throw new RuntimeException('HTTP 请求失败：' . $error, 502);
        }

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody];
    }

    private function httpWithStream(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $timeout
    ): array {
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $method === 'POST' ? $body : '',
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $fp = @fopen($url, 'rb', false, $context);
        if ($fp === false) {
            throw new RuntimeException('HTTP 请求失败', 502);
        }

        // fopen 会在当前作用域写入 $http_response_header
        $responseHeaders = isset($http_response_header) ? $http_response_header : [];
        $responseBody = stream_get_contents($fp, self::MAX_HTTP_BYTES + 1);
        fclose($fp);

        if ($responseBody === false) {
            throw new RuntimeException('读取响应失败', 502);
        }
        if (strlen($responseBody) > self::MAX_HTTP_BYTES) {
            throw new RuntimeException('响应超过 2MB 上限', 400);
        }

        $status = 0;
        foreach ((array) $responseHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return [
            'status' => $status,
            'headers' => array_values(array_map('strval', (array) $responseHeaders)),
            'body' => $responseBody,
        ];
    }

    /**
     * 只允许公网 http/https，阻断 localhost / 内网 / 保留地址
     * @return array 解析后的 URL 片段
     */
    private function assertPublicUrl(string $url): array
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new RuntimeException('URL 格式不正确', 400);
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('只允许 http / https 请求', 403);
        }

        $host = (string) $parts['host'];
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        $lower = strtolower($host);
        foreach (['localhost', '.localhost', '.local', '.internal', '.lan'] as $needle) {
            if ($lower === $needle || str_ends_with($lower, $needle)) {
                throw new RuntimeException('禁止访问内网地址', 403);
            }
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips[] = $host;
        } else {
            $resolved = gethostbynamel($host);
            $ips = is_array($resolved) ? $resolved : [];
        }
        if ($ips === []) {
            throw new RuntimeException('无法解析目标域名', 400);
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new RuntimeException('禁止访问内网或保留地址', 403);
            }
        }

        return $parts;
    }
}
