<?php

declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | 插件静态审计：用 tokenizer 解析整包源码，命中禁用清单直接拒绝
 |--------------------------------------------------------------------------
 | 审计只在"上传 / 启用 / 每次加载"时执行，不在插件运行期做沙箱。
 | 因此规则必须是保守的：宁可误杀，也不放过命令执行、动态调用、
 | 反射逃逸与直接文件/数据库访问。
 */

final class PluginAudit
{
    private static ?array $policy = null;

    /** @return array{functions:array,function_prefixes:array,classes:array,methods:array,variables:array} */
    public static function policy(): array
    {
        if (self::$policy !== null) {
            return self::$policy;
        }

        $file = BACKEND_DIR . DIRECTORY_SEPARATOR . 'plugins.config.php';
        $config = is_file($file) ? require $file : [];
        if (!is_array($config)) {
            $config = [];
        }

        foreach (['functions', 'function_prefixes', 'classes', 'methods', 'variables'] as $key) {
            $config[$key] = array_values(array_unique(array_map(
                static fn($v): string => strtolower((string) $v),
                (array) ($config[$key] ?? [])
            )));
        }

        self::$policy = $config;
        return self::$policy;
    }

    /**
     * 扫描整个插件目录
     * @return array{ok:bool,violations:array<int,array{file:string,line:int,rule:string,message:string}>}
     */
    public static function scanPackage(string $root): array
    {
        $root = realpath($root) ?: $root;
        $violations = [];

        foreach (self::files($root) as $abs) {
            $source = @file_get_contents($abs);
            if ($source === false || $source === '') {
                continue;
            }
            // 只有可能执行 PHP 的文件才需要 tokenizer；
            // 注意 include 不依赖扩展名，所以按内容判断而不是按后缀。
            if (strpos($source, '<?') === false) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($abs, strlen($root) + 1));
            foreach (self::scanSource($source, $relative, $root, $abs) as $violation) {
                $violations[] = $violation;
            }
            if (count($violations) > 200) {
                break;
            }
        }

        return ['ok' => $violations === [], 'violations' => $violations];
    }

    /** @return array<int,string> */
    private static function files(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $out = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if ($item->isFile()) {
                $out[] = $item->getPathname();
            }
        }
        sort($out);
        return $out;
    }

    /**
     * @return array<int,array{file:string,line:int,rule:string,message:string}>
     */
    private static function scanSource(string $source, string $relative, string $root, string $absFile): array
    {
        $policy = self::policy();
        $tokens = self::tokens($source);
        $count = count($tokens);
        $violations = [];

        // 短标签在 short_open_tag=On 时会执行，但 tokenizer 可能把它当成 HTML，
        // 因此额外按文本拒绝（XML 声明与 <?php / <?= 除外）。
        if (preg_match('/<\?(?!php|=|xml)/i', $source) === 1) {
            $violations[] = [
                'file' => $relative,
                'line' => 1,
                'rule' => 'short-tag',
                'message' => '禁止使用 PHP 短标签 <?，请使用 <?php 或 <?=',
            ];
        }

        $add = static function (array $token, string $rule, string $message) use (&$violations, $relative): void {
            $violations[] = [
                'file' => $relative,
                'line' => (int) ($token['line'] ?? 0),
                'rule' => $rule,
                'message' => $message,
            ];
        };

        $skipFunctionName = false;
        $skipClassName = false;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $id = $token['id'];
            $text = $token['text'];
            $lower = strtolower($text);
            $prev = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            $prevId = $prev['id'] ?? '';
            $prevText = $prev['text'] ?? '';

            if ($id === T_FUNCTION) {
                $skipFunctionName = true;
                continue;
            }
            if ($id === T_CLASS || $id === T_INTERFACE
                || (defined('T_TRAIT') && $id === T_TRAIT)
                || (defined('T_ENUM') && $id === T_ENUM)) {
                $skipClassName = true;
                continue;
            }
            // 匿名函数 / 匿名类：遇到参数列表或类体时取消"跳过名称"状态，
            // 否则会把闭包内第一个函数调用误当成声明名。
            if (($skipFunctionName || $skipClassName) && ($text === '(' || $text === '{')) {
                $skipFunctionName = false;
                $skipClassName = false;
                continue;
            }
            if ($id === T_EVAL) {
                $add($token, 'eval', '禁止使用 eval');
                continue;
            }
            if ($text === '`') {
                $add($token, 'shell', '禁止使用反引号执行外部命令');
                continue;
            }

            /* 变量函数、变量变量、可变方法 */
            if ($id === T_VARIABLE) {
                if (in_array($lower, $policy['variables'], true)) {
                    $add($token, 'superglobal', '禁止访问超全局变量 ' . $text);
                }
                if ($next !== null && $next['text'] === '(') {
                    $add($token, 'dynamic-call', '禁止通过变量动态调用函数（' . $text . '）');
                }
                continue;
            }
            if ($text === '$' && $next !== null && $next['id'] === T_VARIABLE) {
                $add($token, 'variable-variable', '禁止使用变量变量（$$）');
                continue;
            }
            if (($text === ')' || $text === '}') && $next !== null && $next['text'] === '(') {
                $add($token, 'dynamic-call', '禁止通过表达式动态调用函数');
                continue;
            }

            /* include / require：只允许插件目录内的字符串字面量 */
            if (in_array($id, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
                $result = self::resolveInclude($tokens, $i, $absFile, $root);
                if ($result !== '') {
                    $add($token, 'include', $result);
                }
                continue;
            }

            if (!self::isNameToken($id)) {
                if ($id === T_CONSTANT_ENCAPSED_STRING) {
                    $literal = strtolower(self::unquote($text));
                    if ($literal !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $literal) === 1) {
                        if (in_array($literal, $policy['functions'], true)
                            || self::matchesPrefix($literal, $policy['function_prefixes'])) {
                            $add($token, 'callable-string', '禁止以字符串形式引用被禁函数 ' . $literal);
                        }
                    }
                }
                continue;
            }

            $name = ltrim($text, '\\');
            $lowerName = strtolower($name);
            $short = strtolower((string) substr(strrchr('\\' . $name, '\\'), 1));

            if ($skipFunctionName) {
                $skipFunctionName = false;
                continue;
            }
            if ($skipClassName) {
                $skipClassName = false;
                continue;
            }

            $isStatic = ($next['id'] ?? '') === T_DOUBLE_COLON;

            /* new Foo / Foo::bar */
            if ($prevId === T_NEW || $isStatic) {
                if (in_array($short, $policy['classes'], true) || in_array($lowerName, $policy['classes'], true)) {
                    $add($token, 'class', '禁止使用类 ' . $name);
                }
                if ($isStatic && isset($tokens[$i + 2])) {
                    $method = $tokens[$i + 2];
                    if (self::isNameToken($method['id'])
                        && in_array(strtolower($method['text']), $policy['methods'], true)) {
                        $add($method, 'method', '禁止调用方法 ' . $name . '::' . $method['text']);
                    }
                }
            }

            if ($next === null || $next['text'] !== '(') {
                continue;
            }

            /* 对象/静态方法调用：只拦截反射与闭包逃逸入口 */
            if ($prevText === '->'
                || (defined('T_NULLSAFE_OBJECT_OPERATOR') && $prevId === T_NULLSAFE_OBJECT_OPERATOR)
                || $prevId === T_DOUBLE_COLON) {
                if (in_array($lowerName, $policy['methods'], true)) {
                    $add($token, 'method', '禁止调用方法 ' . $text);
                }
                continue;
            }

            if (in_array($lowerName, $policy['functions'], true)
                || in_array($short, $policy['functions'], true)
                || self::matchesPrefix($lowerName, $policy['function_prefixes'])
                || self::matchesPrefix($short, $policy['function_prefixes'])) {
                $add($token, 'function', '禁止调用函数 ' . $text);
            }
        }

        return $violations;
    }

    /**
     * 把 include 后面的表达式解析成安全路径
     * 允许：'file.php'、__DIR__ . '/file.php'、dirname(__FILE__) . '/file.php'
     * @return string 错误信息，空串表示通过
     */
    private static function resolveInclude(array $tokens, int $index, string $absFile, string $root): string
    {
        $count = count($tokens);
        $j = $index + 1;
        $wrapped = false;
        if (isset($tokens[$j]) && $tokens[$j]['text'] === '(') {
            $wrapped = true;
            $j++;
        }

        $expr = [];
        $depth = 0;
        while ($j < $count) {
            $token = $tokens[$j];
            $text = $token['text'];

            if ($text === ';' && $depth === 0) {
                break;
            }
            if ($wrapped && $text === ')' && $depth === 0) {
                break;
            }
            if ($text === '(' || $text === '[' || $text === '{') {
                $depth++;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            }
            $expr[] = $token;
            $j++;
        }

        $texts = array_map(static fn(array $t): string => $t['text'], $expr);
        $ids = array_map(static fn(array $t) => $t['id'], $expr);
        $literal = null;
        $anchored = false;

        if (count($expr) === 1 && $ids[0] === T_CONSTANT_ENCAPSED_STRING) {
            $literal = $texts[0];
        } elseif (count($expr) === 3
            && $ids[0] === T_DIR
            && $texts[1] === '.'
            && $ids[2] === T_CONSTANT_ENCAPSED_STRING) {
            $literal = $texts[2];
            $anchored = true;
        } elseif (count($expr) === 6
            && strtolower($texts[0]) === 'dirname'
            && $texts[1] === '('
            && ($ids[2] === T_FILE || $ids[2] === T_DIR)
            && $texts[3] === ')'
            && $texts[4] === '.'
            && $ids[5] === T_CONSTANT_ENCAPSED_STRING) {
            $literal = $texts[5];
            $anchored = true;
        }

        if ($literal === null) {
            return '禁止动态 include / require，只能包含插件目录内的字符串字面量路径';
        }

        $path = self::unquote($literal);
        if ($path === '') {
            return 'include 路径不能为空';
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) === 1) {
            return '禁止 include 远程或流包装路径：' . $path;
        }
        if ($anchored && (str_starts_with($path, '/') || str_starts_with($path, '\\'))) {
            // __DIR__ . '/helper.php' 是常见的相对拼接写法，去掉前导分隔符
            $path = ltrim($path, '/\\');
        } elseif (str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[a-z]:/i', $path) === 1) {
            return 'include 只能使用插件目录内的相对路径：' . $path;
        }

        $base = dirname($absFile);
        $target = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        $real = realpath($target);
        $rootReal = realpath($root);
        if ($real === false) {
            return 'include 目标文件不存在：' . $path;
        }
        if ($rootReal === false || !str_starts_with($real, $rootReal . DIRECTORY_SEPARATOR)) {
            return 'include 不能超出插件目录：' . $path;
        }
        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        if (!in_array($ext, ['php', 'phtml', 'php5', 'php7', 'inc', 'html', 'htm', 'tpl', 'txt'], true)) {
            return 'include 目标类型不被允许：' . $path;
        }

        return '';
    }

    /** @return array<int,array{id:int|string,text:string,line:int}> */
    private static function tokens(string $source): array
    {
        $out = [];
        $line = 1;

        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                [$id, $text, $line] = $token;
            } else {
                $id = $token;
                $text = $token;
            }

            if (!in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $out[] = ['id' => $id, 'text' => $text, 'line' => $line];
            }
            $line += substr_count($text, "\n");
        }

        return $out;
    }

    private static function isNameToken($id): bool
    {
        $ids = [T_STRING];
        foreach (['T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE'] as $constant) {
            if (defined($constant)) {
                $ids[] = constant($constant);
            }
        }
        return in_array($id, $ids, true);
    }

    private static function matchesPrefix(string $name, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($name, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function unquote(string $value): string
    {
        $quote = $value[0] ?? '';
        $inner = substr($value, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\\\", "\\'"], ["\\", "'"], $inner);
        }
        return stripcslashes($inner);
    }
}
