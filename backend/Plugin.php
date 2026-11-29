<?php

declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | 插件管理：上传、审核、启用、停用、删除与页面渲染
 |--------------------------------------------------------------------------
 | 包结构：storage/plugins/<slug>/
 | 清单文件：plugin.json（必须位于包根目录）
 | 生命周期：上传 -> pending（待审核） -> enabled（已同意启用） -> disabled
 */

final class Plugin
{
    private const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;
    private const MAX_FILES = 300;
    private const MAX_TOTAL_BYTES = 30 * 1024 * 1024;
    private const MAX_FILE_BYTES = 5 * 1024 * 1024;
    private const MAX_MANIFEST_BYTES = 64 * 1024;
    private const ALLOWED_ENTRY_EXT = ['php', 'phtml', 'php5', 'php7', 'inc', 'html', 'htm'];

    private const BLOCKED_FILE_EXT = [
        'exe', 'dll', 'so', 'dylib', 'bat', 'cmd', 'ps1', 'sh', 'com', 'scr',
        'msi', 'jar', 'phar', 'hta', 'vbs', 'wsf', 'reg',
    ];

    /* ================================================================
     * 权限说明
     * ============================================================== */

    /** @return array<string,string> */
    public static function permissionLabels(): array
    {
        return [
            'admin.route' => '注册后台页面',
            'public.route' => '注册公开站点页面',
            'db.read' => '读取数据库（仅 SELECT）',
            'db.write' => '写入数据库（INSERT / UPDATE / DELETE）',
            'http.outbound' => '发起外部 HTTP 请求',
            'files.read' => '读取插件包内文件',
        ];
    }

    /* ================================================================
     * 管理接口
     * ============================================================== */

    public static function list(): array
    {
        $rows = db()->query('SELECT * FROM plugins ORDER BY id DESC')->fetchAll();
        return ['plugins' => array_map([self::class, 'mapRow'], $rows)];
    }

    public static function detail(int $id): array
    {
        return self::mapRow(self::findById($id));
    }

    /**
     * 接收上传的 ZIP 包：解压 -> 校验清单 -> 静态审计 -> 入库待审核
     */
    public static function upload(array $file): array
    {
        if (!class_exists('ZipArchive')) {
            Http::error(500, '服务器未启用 ZipArchive 扩展，无法解析插件包');
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            Http::error(422, '上传失败，错误码 ' . (int) ($file['error'] ?? -1));
        }
        if ((int) ($file['size'] ?? 0) > self::MAX_UPLOAD_BYTES) {
            Http::error(422, '插件包超过 10MB 上限');
        }
        $name = (string) ($file['name'] ?? 'plugin.zip');
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
            Http::error(422, '插件包必须是 .zip 文件');
        }

        $zip = new ZipArchive();
        if ($zip->open((string) $file['tmp_name']) !== true) {
            Http::error(422, '无法读取 ZIP 包，文件可能已损坏');
        }

        $incoming = PLUGIN_DIR . DIRECTORY_SEPARATOR . '.incoming-' . bin2hex(random_bytes(6));

        try {
            [$prefix] = self::locateManifest($zip);
            self::extract($zip, $prefix, $incoming);

            $manifestPath = $incoming . DIRECTORY_SEPARATOR . 'plugin.json';
            if (!is_file($manifestPath)) {
                throw new InvalidArgumentException('插件包根目录必须包含 plugin.json');
            }
            $raw = (string) file_get_contents($manifestPath);
            if (strlen($raw) > self::MAX_MANIFEST_BYTES) {
                throw new InvalidArgumentException('plugin.json 超过 64KB');
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw new InvalidArgumentException('plugin.json 不是合法的 JSON 对象');
            }

            $manifest = self::validateManifest($decoded, $incoming);

            $existing = db()->prepare('SELECT id FROM plugins WHERE slug = ?');
            $existing->execute([$manifest['slug']]);
            if ($existing->fetchColumn() !== false || is_dir(self::root($manifest['slug']))) {
                throw new InvalidArgumentException('插件标识已被占用：' . $manifest['slug']);
            }

            $audit = PluginAudit::scanPackage($incoming);
            if (!$audit['ok']) {
                self::removeDir($incoming);
                Http::json([
                    'error' => '静态审计未通过，插件未入库',
                    'violations' => $audit['violations'],
                ], 422);
            }

            $hash = self::hashPackage($incoming);

            $final = self::root($manifest['slug']);
            if (!is_dir(PLUGIN_DIR) && !mkdir(PLUGIN_DIR, 0775, true) && !is_dir(PLUGIN_DIR)) {
                throw new RuntimeException('无法创建插件目录');
            }
            if (!rename($incoming, $final)) {
                throw new RuntimeException('无法写入插件目录');
            }

            $now = date('Y-m-d H:i:s');
            db()->prepare(
                'INSERT INTO plugins (slug, name, version, description, author, permissions, approved,
                    manifest, files_hash, status, reason, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $manifest['slug'],
                $manifest['name'],
                $manifest['version'],
                $manifest['description'],
                $manifest['author'],
                json_encode($manifest['permissions'], JSON_UNESCAPED_UNICODE),
                '[]',
                json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $hash,
                'pending',
                null,
                $now,
                $now,
            ]);

            return self::detail((int) db()->lastInsertId());
        } catch (InvalidArgumentException $e) {
            self::removeDir($incoming);
            Http::error(422, $e->getMessage());
        } catch (Throwable $e) {
            self::removeDir($incoming);
            throw $e;
        } finally {
            $zip->close();
        }

        Http::error(500, '插件安装失败');
    }

    /**
     * 启用：重新审计 + 校验文件哈希，然后记录管理员同意的权限
     */
    public static function enable(int $id, array $requestedPermissions = []): array
    {
        $row = self::findById($id);
        $root = self::root((string) $row['slug']);
        if (!is_dir($root)) {
            throw new InvalidArgumentException('插件目录不存在，请重新上传');
        }

        $hash = self::hashPackage($root);
        if (!hash_equals((string) $row['files_hash'], $hash)) {
            self::setStatus($id, 'disabled', '文件哈希与审核时不一致，已拒绝启用');
            throw new InvalidArgumentException('插件文件在上传后被改动，已自动停用，请重新上传');
        }

        $audit = PluginAudit::scanPackage($root);
        if (!$audit['ok']) {
            self::setStatus($id, 'disabled', '静态审计未通过');
            Http::json(['error' => '静态审计未通过，无法启用', 'violations' => $audit['violations']], 422);
        }

        $declared = json_decode((string) $row['permissions'], true);
        $declared = is_array($declared) ? array_values(array_map('strval', $declared)) : [];
        $approved = $requestedPermissions === []
            ? $declared
            : array_values(array_intersect($declared, array_map('strval', $requestedPermissions)));

        self::setStatus($id, 'enabled', null, $approved);
        return self::detail($id);
    }

    public static function disable(int $id): array
    {
        self::findById($id);
        self::setStatus($id, 'disabled', '由管理员停用');
        return self::detail($id);
    }

    public static function delete(int $id): void
    {
        $row = self::findById($id);
        self::removeDir(self::root((string) $row['slug']));
        db()->prepare('DELETE FROM plugins WHERE id = ?')->execute([$id]);
    }

    /* ================================================================
     * 页面路由
     * ============================================================== */

    /** /p/<plugin>/<page> */
    public static function servePublic(string $path): void
    {
        if (preg_match('#^/p/([a-z0-9][a-z0-9-]*)/([a-z0-9][a-z0-9-]*)$#', $path, $match) !== 1) {
            self::notFound('页面不存在');
        }

        $context = self::context($match[1], 'public', $match[2]);
        if ($context === null) {
            self::notFound('页面不存在或插件未启用');
        }

        $manifest = $context['manifest'];
        $page = $context['page'];
        $meta = is_array($page['meta'] ?? null) ? $page['meta'] : [];
        $site = Content::site();
        $siteMeta = $site['meta'];

        $jsonLd = $meta['jsonLd'] ?? [];
        if (!is_array($jsonLd)) {
            $jsonLd = [];
        } elseif ($jsonLd !== [] && array_keys($jsonLd) !== range(0, count($jsonLd) - 1)) {
            $jsonLd = [$jsonLd];
        }

        $image = (string) ($meta['image'] ?? '');
        if ($image !== '' && !str_starts_with($image, 'http://') && !str_starts_with($image, 'https://')) {
            $image = APP_URL . '/' . ltrim($image, '/');
        }

        $title = trim((string) ($meta['title'] ?? ''));
        if ($title === '') {
            $title = $page['title'] . ' · ' . $manifest['name'] . ' · ' . APP_NAME;
        }
        $description = trim((string) ($meta['description'] ?? ''));
        if ($description === '') {
            $description = (string) ($manifest['description'] ?? '') ?: (string) ($siteMeta['intro'] ?? '');
        }

        $seo = [
            'title' => $title,
            'description' => mb_substr($description, 0, 160),
            'canonical' => APP_URL . '/p/' . $context['row']['slug'] . '/' . $page['slug'],
            'image' => $image,
            'type' => (string) ($meta['type'] ?? 'website'),
            'noindex' => false,
            'jsonLd' => $jsonLd,
        ];

        try {
            $content = self::render($context, false);
        } catch (Throwable $e) {
            self::renderError($e, 500);
            return;
        }

        $assets = Seo::assets('site');
        $plugin = $context['row'];
        $pluginManifest = $manifest;
        $siteName = (string) ($siteMeta['name'] ?? APP_NAME);

        require BACKEND_DIR . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'plugin-public.php';
        exit;
    }

    /** /admin/plugins/<plugin>/<page> */
    public static function serveAdmin(string $path): void
    {
        Auth::start();
        if (!Auth::check()) {
            header('Location: /admin', true, 302);
            exit;
        }

        if (preg_match('#^/admin/plugins/([a-z0-9][a-z0-9-]*)/([a-z0-9][a-z0-9-]*)$#', $path, $match) !== 1) {
            self::notFound('页面不存在');
        }

        $context = self::context($match[1], 'admin', $match[2]);
        if ($context === null) {
            self::notFound('页面不存在或插件未启用');
        }

        $status = 200;
        try {
            $content = self::render($context, true);
        } catch (Throwable $e) {
            $status = (int) $e->getCode();
            if ($status < 400 || $status > 599) {
                $status = 500;
            }
            $message = $e->getMessage();
            if (APP_ENV !== 'local' && $status === 500) {
                $message = '插件页面执行失败';
            }
            $content = '<div class="notice notice-err">' . e($message) . '</div>';
        }

        http_response_code($status);
        $assets = Seo::assets('admin');
        $plugin = $context['row'];
        $page = $context['page'];

        require BACKEND_DIR . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'plugin-admin.php';
        exit;
    }

    /* ================================================================
     * 内部：加载与渲染
     * ============================================================== */

    private static function context(string $slug, string $type, string $pageSlug): ?array
    {
        $row = self::findBySlug($slug);
        if (!$row || $row['status'] !== 'enabled') {
            return null;
        }

        $root = self::root($slug);
        if (!is_dir($root)) {
            self::setStatus((int) $row['id'], 'disabled', '插件目录丢失');
            return null;
        }

        $hash = self::hashPackage($root);
        if (!hash_equals((string) $row['files_hash'], $hash)) {
            self::setStatus((int) $row['id'], 'disabled', '检测到插件文件被改动，已自动停用');
            return null;
        }

        $audit = PluginAudit::scanPackage($root);
        if (!$audit['ok']) {
            self::setStatus((int) $row['id'], 'disabled', '加载时静态审计未通过，已自动停用');
            return null;
        }

        $manifest = json_decode((string) $row['manifest'], true);
        $manifest = is_array($manifest) ? $manifest : [];
        $approved = json_decode((string) $row['approved'], true);
        $approved = is_array($approved) ? array_values(array_map('strval', $approved)) : [];

        $needed = $type === 'admin' ? 'admin.route' : 'public.route';
        if (!in_array($needed, $approved, true)) {
            return null;
        }

        $page = null;
        foreach ((array) ($manifest['pages'] ?? []) as $candidate) {
            if (($candidate['type'] ?? '') === $type && ($candidate['slug'] ?? '') === $pageSlug) {
                $page = $candidate;
                break;
            }
        }
        if ($page === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'row' => $row,
            'root' => $root,
            'manifest' => $manifest,
            'approved' => $approved,
            'page' => $page,
        ];
    }

    private static function render(array $context, bool $isAdmin): string
    {
        $root = realpath($context['root']);
        if ($root === false) {
            throw new RuntimeException('插件目录不存在');
        }

        $entry = str_replace('\\', '/', (string) $context['page']['entry']);
        $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entry);
        $real = realpath($target);
        if ($real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('插件入口文件不存在');
        }

        $runtime = new PluginRuntime(
            $context['row'],
            $context['manifest'],
            $context['approved'],
            $root,
            $context['page'],
            $isAdmin
        );

        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        if (in_array($ext, ['html', 'htm', 'tpl'], true)) {
            $html = (string) file_get_contents($real);
            if ($html === false) {
                throw new RuntimeException('无法读取插件页面');
            }
            return $html;
        }

        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__entry, PluginRuntime $plugin): void {
                include $__entry;
            })($real, $runtime);
            return (string) ob_get_clean();
        } catch (Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
    }

    private static function renderError(Throwable $e, int $status): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        $message = APP_ENV === 'local' ? get_class($e) . '：' . $e->getMessage() : '插件页面执行失败';
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>插件错误 · '
            . e(APP_NAME) . '</title><style>body{font-family:system-ui,sans-serif;padding:48px;'
            . 'background:#fbfbf8;color:#0b0b0b}code{color:#2f5bff}</style></head><body>'
            . '<h1>插件页面执行失败</h1><p>' . e((string) $message) . '</p>'
            . '<p><a href="/">返回首页</a></p></body></html>';
        exit;
    }

    private static function notFound(string $message): void
    {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>404 · '
            . e(APP_NAME) . '</title><style>body{font-family:system-ui,sans-serif;padding:48px;'
            . 'background:#fbfbf8;color:#0b0b0b}p.ix{font-family:monospace;color:#2f5bff;'
            . 'letter-spacing:.2em;font-size:11px}</style></head><body><p class="ix">404 / PLUGIN</p>'
            . '<h1>' . e($message) . '</h1><p><a href="/">返回首页</a></p></body></html>';
        exit;
    }

    /* ================================================================
     * 内部：ZIP 解包
     * ============================================================== */

    /**
     * 找到 plugin.json 并返回需要剥离的顶层目录前缀
     * @return array{0:string}
     */
    private static function locateManifest(ZipArchive $zip): array
    {
        $subDirs = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = self::zipName($zip->getNameIndex($i));
            if ($name === 'plugin.json') {
                return [''];
            }
            if (preg_match('#^([^/]+)/plugin\.json$#', $name, $m) === 1) {
                $subDirs[$m[1]] = true;
            }
        }

        if (count($subDirs) === 1) {
            return [array_key_first($subDirs) . '/'];
        }
        throw new InvalidArgumentException(
            count($subDirs) === 0
                ? '插件包根目录必须包含 plugin.json'
                : '插件包存在多个同名清单，无法判断根目录'
        );
    }

    private static function extract(ZipArchive $zip, string $prefix, string $destination): void
    {
        if (!mkdir($destination, 0775, true) && !is_dir($destination)) {
            throw new RuntimeException('无法创建临时插件目录');
        }

        $count = 0;
        $total = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = self::zipName($zip->getNameIndex($i));
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            if (str_starts_with($name, '__MACOSX/') || basename($name) === '.DS_Store' || basename($name) === 'Thumbs.db') {
                continue;
            }
            if ($prefix !== '') {
                if (!str_starts_with($name, $prefix)) {
                    continue;
                }
                $relative = substr($name, strlen($prefix));
            } else {
                $relative = $name;
            }
            if ($relative === '') {
                continue;
            }
            if (preg_match('/^[a-z]:/i', $relative) === 1 || str_contains($relative, ':')) {
                throw new InvalidArgumentException('插件包包含非法路径：' . $relative);
            }

            foreach (explode('/', $relative) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.')) {
                    throw new InvalidArgumentException('插件包包含非法路径：' . $relative);
                }
            }

            $base = basename($relative);
            if (in_array(strtolower($base), ['.htaccess', '.user.ini', 'php.ini', 'web.config'], true)) {
                throw new InvalidArgumentException('插件包包含不允许的文件：' . $relative);
            }
            $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
            if (in_array($ext, self::BLOCKED_FILE_EXT, true)) {
                throw new InvalidArgumentException('插件包包含不允许的文件类型：' . $relative);
            }

            $count++;
            if ($count > self::MAX_FILES) {
                throw new InvalidArgumentException('插件包文件数超过 ' . self::MAX_FILES . ' 个');
            }

            $stat = $zip->statIndex($i);
            if (is_array($stat) && (int) ($stat['size'] ?? 0) > self::MAX_FILE_BYTES) {
                throw new InvalidArgumentException('单个文件超过 5MB：' . $relative);
            }

            $data = $zip->getFromIndex($i);
            if ($data === false) {
                continue;
            }
            if (strlen($data) > self::MAX_FILE_BYTES) {
                throw new InvalidArgumentException('单个文件超过 5MB：' . $relative);
            }
            $total += strlen($data);
            if ($total > self::MAX_TOTAL_BYTES) {
                throw new InvalidArgumentException('插件包解压后超过 30MB');
            }

            $target = $destination . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $dir = dirname($target);
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException('无法创建插件子目录');
            }
            if (file_put_contents($target, $data) === false) {
                throw new RuntimeException('写入插件文件失败：' . $relative);
            }
        }

        if ($count === 0) {
            throw new InvalidArgumentException('插件包是空的');
        }
    }

    private static function zipName($name): string
    {
        if (!is_string($name)) {
            return '';
        }
        return str_replace('\\', '/', trim($name));
    }

    /* ================================================================
     * 内部：清单校验
     * ============================================================== */

    private static function validateManifest(array $manifest, string $root): array
    {
        $slug = trim((string) ($manifest['slug'] ?? ''));
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $slug) !== 1) {
            throw new InvalidArgumentException('manifest.slug 只能使用 2-40 位小写字母、数字和中划线');
        }
        $name = trim((string) ($manifest['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('manifest.name 不能为空');
        }
        $version = trim((string) ($manifest['version'] ?? ''));
        if ($version === '') {
            throw new InvalidArgumentException('manifest.version 不能为空');
        }
        $description = trim((string) ($manifest['description'] ?? ''));
        $author = trim((string) ($manifest['author'] ?? ''));

        $allowed = array_keys(self::permissionLabels());
        $permissions = array_values(array_unique(array_map(
            static fn($p): string => trim((string) $p),
            (array) ($manifest['permissions'] ?? [])
        )));
        foreach ($permissions as $permission) {
            if (!in_array($permission, $allowed, true)) {
                throw new InvalidArgumentException('未知权限：' . $permission);
            }
        }

        $pages = $manifest['pages'] ?? [];
        if (!is_array($pages) || $pages === []) {
            throw new InvalidArgumentException('manifest.pages 至少需要一个页面');
        }

        $normalizedPages = [];
        $seen = [];
        foreach ($pages as $page) {
            if (!is_array($page)) {
                throw new InvalidArgumentException('manifest.pages 的每一项必须是对象');
            }
            $type = (string) ($page['type'] ?? '');
            if (!in_array($type, ['admin', 'public'], true)) {
                throw new InvalidArgumentException('页面 type 只能是 admin 或 public');
            }
            $pageSlug = trim((string) ($page['slug'] ?? ''));
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $pageSlug) !== 1) {
                throw new InvalidArgumentException('页面 slug 非法：' . $pageSlug);
            }
            $key = $type . ':' . $pageSlug;
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('同一类型下页面 slug 重复：' . $pageSlug);
            }
            $seen[$key] = true;

            if ($type === 'admin' && !in_array('admin.route', $permissions, true)) {
                throw new InvalidArgumentException('admin 页面必须声明 admin.route 权限');
            }
            if ($type === 'public' && !in_array('public.route', $permissions, true)) {
                throw new InvalidArgumentException('public 页面必须声明 public.route 权限');
            }

            $entry = str_replace('\\', '/', trim((string) ($page['entry'] ?? '')));
            if ($entry === '' || str_starts_with($entry, '/') || preg_match('#(^|/)\.\.(/|$)#', $entry) === 1) {
                throw new InvalidArgumentException('页面 entry 必须是插件目录内的相对路径');
            }
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (!in_array($ext, self::ALLOWED_ENTRY_EXT, true)) {
                throw new InvalidArgumentException('页面入口只支持 PHP / HTML：' . $entry);
            }
            if (!is_file($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entry))) {
                throw new InvalidArgumentException('页面入口文件不存在：' . $entry);
            }

            $normalized = [
                'type' => $type,
                'slug' => $pageSlug,
                'title' => trim((string) ($page['title'] ?? $pageSlug)) ?: $pageSlug,
                'entry' => $entry,
            ];
            if ($type === 'public' && isset($page['meta']) && is_array($page['meta'])) {
                $meta = [];
                foreach (['title', 'description', 'image', 'type'] as $field) {
                    if (isset($page['meta'][$field]) && is_scalar($page['meta'][$field])) {
                        $meta[$field] = (string) $page['meta'][$field];
                    }
                }
                if (isset($page['meta']['jsonLd']) && is_array($page['meta']['jsonLd'])) {
                    $meta['jsonLd'] = $page['meta']['jsonLd'];
                }
                $normalized['meta'] = $meta;
            }
            $normalizedPages[] = $normalized;
        }

        return [
            'slug' => $slug,
            'name' => mb_substr($name, 0, 80),
            'version' => mb_substr($version, 0, 40),
            'description' => mb_substr($description, 0, 500),
            'author' => mb_substr($author, 0, 120),
            'permissions' => $permissions,
            'pages' => $normalizedPages,
        ];
    }

    /* ================================================================
     * 内部：数据库与文件
     * ============================================================== */

    private static function root(string $slug): string
    {
        return PLUGIN_DIR . DIRECTORY_SEPARATOR . $slug;
    }

    private static function findById(int $id): array
    {
        $stmt = db()->prepare('SELECT * FROM plugins WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Http::error(404, '插件不存在');
        }
        return $row;
    }

    private static function findBySlug(string $slug): ?array
    {
        $stmt = db()->prepare('SELECT * FROM plugins WHERE slug = ?');
        $stmt->execute([$slug]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private static function setStatus(int $id, string $status, ?string $reason, array $approved = []): void
    {
        db()->prepare(
            'UPDATE plugins SET status = ?, reason = ?, approved = ?, updated_at = ? WHERE id = ?'
        )->execute([
            $status,
            $reason,
            json_encode(array_values($approved), JSON_UNESCAPED_UNICODE),
            date('Y-m-d H:i:s'),
            $id,
        ]);
    }

    private static function mapRow(array $row): array
    {
        $manifest = json_decode((string) $row['manifest'], true);
        $manifest = is_array($manifest) ? $manifest : [];

        $pages = [];
        foreach ((array) ($manifest['pages'] ?? []) as $page) {
            $pages[] = [
                'type' => (string) ($page['type'] ?? ''),
                'slug' => (string) ($page['slug'] ?? ''),
                'title' => (string) ($page['title'] ?? ''),
                'url' => ($page['type'] ?? '') === 'admin'
                    ? '/admin/plugins/' . $row['slug'] . '/' . $page['slug']
                    : '/p/' . $row['slug'] . '/' . $page['slug'],
            ];
        }

        return [
            'id' => (int) $row['id'],
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'version' => (string) $row['version'],
            'description' => $row['description'],
            'author' => $row['author'],
            'permissions' => json_decode((string) $row['permissions'], true) ?: [],
            'approved' => json_decode((string) $row['approved'], true) ?: [],
            'status' => (string) $row['status'],
            'reason' => $row['reason'],
            'pages' => $pages,
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
        ];
    }

    private static function hashPackage(string $root): string
    {
        $root = realpath($root) ?: $root;
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if (!$item->isFile()) {
                continue;
            }
            $path = $item->getPathname();
            $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
            $files[$relative] = (string) hash_file('sha256', $path);
        }
        ksort($files);

        $context = hash_init('sha256');
        foreach ($files as $relative => $hash) {
            hash_update($context, $relative . "\0" . $hash . "\n");
        }
        return hash_final($context);
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            if (is_file($dir)) {
                @unlink($dir);
            }
            return;
        }
        $root = realpath($dir);
        if ($root === false) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($root);
    }
}
