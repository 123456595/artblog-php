<?php

declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | 插件静态审计策略
 |--------------------------------------------------------------------------
 | 插件以主进程 include 方式运行，PHP 运行期无法用 ini_set 关闭函数，
 | 因此这里维护"上传/加载时直接拒绝"的名单。新增条目后无需改审计器代码。
 |
 | functions         精确匹配的函数名（不区分大小写）
 | function_prefixes 前缀匹配（如 curl_ 命中所有 curl_*）
 | classes           禁止的类名（取命名空间最后一段比较）
 | methods           禁止调用的方法名（拦截反射/闭包逃逸入口）
 | variables         禁止访问的超全局变量
 */

return [
    'functions' => [
        /* 命令执行 / 进程 */
        'system', 'exec', 'shell_exec', 'passthru', 'popen', 'proc_open',
        'pcntl_exec', 'pcntl_fork', 'pcntl_signal',
        /* 代码执行 / 动态调用 */
        'eval', 'assert', 'create_function',
        'call_user_func', 'call_user_func_array',
        'forward_static_call', 'forward_static_call_array',
        /* 网络 */
        'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_socket_server',
        /* 文件系统（统一走插件文件 API） */
        'file_get_contents', 'file_put_contents', 'file', 'readfile', 'fopen',
        'fwrite', 'fputs', 'fread', 'fgets', 'fgetc', 'fgetcsv', 'flock',
        'fclose', 'tmpfile', 'tempnam', 'rename', 'copy', 'unlink', 'mkdir',
        'rmdir', 'touch', 'chmod', 'chown', 'chgrp', 'symlink', 'link',
        'scandir', 'glob', 'opendir', 'realpath', 'stat', 'lstat', 'filesize',
        'file_exists', 'is_file', 'is_dir', 'move_uploaded_file',
        'parse_ini_file', 'highlight_file', 'show_source', 'phpinfo',
        'getenv', 'putenv', 'dl', 'ini_set', 'ini_alter', 'set_include_path',
        'set_time_limit', 'error_log', 'syslog', 'openlog',
        'header', 'setcookie', 'setrawcookie', 'http_response_code',
        'session_start', 'session_destroy', 'session_regenerate_id',
        'session_set_save_handler',
        'unserialize', 'extract',
        'db',
    ],
    'function_prefixes' => [
        'curl_', 'socket_', 'mysqli_', 'sqlite_', 'pcntl_', 'posix_', 'proc_',
        'apache_', 'fastcgi_', 'stream_socket_', 'ftp_', 'ssh2_', 'imap_',
        'ldap_',
    ],
    'classes' => [
        'PDO', 'PDOStatement', 'mysqli', 'SQLite3', 'SQLite3Stmt',
        'ReflectionClass', 'ReflectionFunction', 'ReflectionMethod',
        'ReflectionProperty', 'ReflectionObject', 'ReflectionExtension',
        'ReflectionParameter', 'ReflectionType', 'ReflectionNamedType',
        'ReflectionUnionType', 'ReflectionIntersectionType',
        'ReflectionAttribute', 'ReflectionFunctionAbstract',
        'Closure', 'Database', 'Content', 'Auth', 'Http', 'Plugin',
        'PluginAudit', 'PluginRuntime', 'Upload', 'Markdown', 'Seo', 'Feed',
        'ZipArchive', 'Phar', 'PharData',
    ],
    'methods' => [
        'invoke', 'invokeArgs', 'newInstance', 'newInstanceArgs',
        'newInstanceWithoutConstructor', 'setAccessible',
        'setStaticPropertyValue', 'getStaticPropertyValue',
        'bind', 'bindTo', 'fromCallable', 'call',
    ],
    'variables' => [
        '$GLOBALS', '$_SESSION', '$_SERVER', '$_ENV', '$_COOKIE', '$_FILES',
    ],
];
