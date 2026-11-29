# ArtBlog 插件开发文档

插件用于临时新增功能页面：一个 ZIP 包可以同时提供**后台页面**和**公开站点页面**。插件由 PHP 主进程 `include` 执行，不做独立进程沙箱，因此安全性建立在「上传时静态审计 + 启用前人工确认 + 每次加载校验文件哈希」三层机制上。

---

## 1. 运行模型

1. 管理员在后台「设置 → 插件系统」上传 ZIP 包。
2. 服务端解压后：
   - 校验 `plugin.json`；
   - 用 PHP tokenizer 扫描所有可能执行 PHP 的文件；
   - 命中禁用清单（命令执行、动态调用、反射、直接文件/数据库操作等）的包**直接拒绝入库**；
   - 通过后计算整包文件哈希，状态记为 `pending`（待审核）。
3. 管理员在设置页看到插件声明的权限，勾选同意后启用。
4. 每次页面加载都会重新审计并比对文件哈希；文件被改动过则**自动停用**，页面返回 404。

插件目录位于 `storage/plugins/<slug>/`，不在 Web 根目录内，不能被直接访问。

---

## 2. 包结构

```
my-plugin.zip
├─ plugin.json          # 必需，放在包根目录
├─ pages/
│  ├─ admin/notes.php   # 后台页面入口
│  └─ public/notes.php  # 公开页面入口
└─ views/
   ├─ note.php          # 可选：PHP 模板
   └─ note.html         # 可选：HTML 模板
```

也支持 ZIP 内只有一个顶层目录（`my-plugin/plugin.json`），服务端会自动剥离该目录。

限制：

- 服务器需要启用 PHP `ZipArchive` 扩展（上传时用于解包）；
- 上传包 ≤ 10MB，解压后 ≤ 30MB，文件数 ≤ 300，单文件 ≤ 5MB；
- 不允许隐藏文件、`.htaccess`、`.user.ini`、`php.ini`、`web.config`；
- 不允许 `.exe / .dll / .so / .bat / .cmd / .ps1 / .sh / .phar` 等可执行文件；
- 页面入口只支持 `.php / .phtml / .html / .htm`。

---

## 3. 清单文件 `plugin.json`

```json
{
  "slug": "study-notes",
  "name": "学习笔记",
  "version": "1.0.0",
  "description": "一个临时的学习笔记看板",
  "author": "CodeKpy",
  "permissions": ["admin.route", "public.route", "db.read"],
  "pages": [
    {
      "type": "admin",
      "slug": "board",
      "title": "笔记看板",
      "entry": "pages/admin/board.php"
    },
    {
      "type": "public",
      "slug": "notes",
      "title": "公开笔记",
      "entry": "pages/public/notes.php",
      "meta": {
        "title": "公开笔记 · CodeKpy",
        "description": "按主题整理的学习笔记。",
        "image": "/uploads/seed/post-cover-01.jpg",
        "type": "website",
        "jsonLd": {
          "@context": "https://schema.org",
          "@type": "CollectionPage",
          "name": "公开笔记"
        }
      }
    }
  ]
}
```

字段说明：

| 字段 | 必需 | 说明 |
| --- | --- | --- |
| `slug` | 是 | 插件唯一标识，2–40 位小写字母、数字、中划线 |
| `name` | 是 | 展示名称 |
| `version` | 是 | 版本号字符串 |
| `description` | 否 | 简介，会出现在后台列表与公开页头部 |
| `author` | 否 | 作者 |
| `permissions` | 否 | 权限声明，见下一节 |
| `pages` | 是 | 至少一个页面 |
| `pages[].type` | 是 | `admin` 或 `public` |
| `pages[].slug` | 是 | 页面标识，1–40 位小写字母、数字、中划线 |
| `pages[].title` | 否 | 页面标题，默认使用 slug |
| `pages[].entry` | 是 | 插件目录内的入口文件相对路径 |
| `pages[].meta` | 否 | 仅公开页使用，注入路由级 SEO |

> `admin` 页面必须在 `permissions` 中声明 `admin.route`；`public` 页面必须声明 `public.route`，否则清单校验不通过。

---

## 4. 权限

| 权限 | 能力 | 对应运行时方法 |
| --- | --- | --- |
| `admin.route` | 注册后台页面 | `/admin/plugins/<slug>/<page>` |
| `public.route` | 注册公开页面 | `/p/<slug>/<page>` |
| `db.read` | 只读查询数据库 | `$plugin->dbSelect()` |
| `db.write` | 写入数据库 | `$plugin->dbExec()` |
| `http.outbound` | 发起外部 HTTP 请求 | `$plugin->httpGet()` / `$plugin->httpPost()` |
| `files.read` | 读取插件包内文件 | `$plugin->read()` / `$plugin->exists()` / `$plugin->listFiles()` |

未声明的权限对应的能力不可用：调用会抛出 `RuntimeException`（403），页面显示错误提示。管理员启用时可以只同意部分权限，未同意的能力同样不可用。

---

## 5. 页面注册与 URL

| 类型 | URL |
| --- | --- |
| 后台页面 | `/admin/plugins/<插件 slug>/<页面 slug>` |
| 公开页面 | `/p/<插件 slug>/<页面 slug>` |

- 后台页面复用后台 CSS 与顶栏外壳，未登录会跳转到 `/admin` 登录。
- 公开页面由 PHP 直接输出，复用站点 CSS，并注入路由级 `title / description / canonical / OG / Twitter / JSON-LD`。
- 公开页面的 `meta` 字段决定 SEO 信息；`meta.jsonLd` 可以是单个对象或对象数组。

---

## 6. 编写页面

入口文件由运行时 `include`，可以直接使用 `$plugin`（`PluginRuntime` 实例）。

```php
<?php
/** @var PluginRuntime $plugin */

$rows = [];
$error = '';

if ($plugin->isPost()) {
    $plugin->requireCsrf(); // 后台页面必须校验
    $title = trim((string) $plugin->param('title', ''));
    if ($title === '') {
        $error = '标题不能为空';
    } else {
        $plugin->dbExec(
            'INSERT INTO notes (title, created_at) VALUES (?, ?)',
            [$title, date('Y-m-d H:i:s')]
        );
    }
}

$rows = $plugin->dbSelect('SELECT * FROM notes ORDER BY id DESC LIMIT 50');
?>
<h2>笔记看板</h2>

<?php if ($error !== ''): ?>
  <div class="notice notice-err"><?= $plugin->e($error) ?></div>
<?php endif; ?>

<form method="post">
  <input type="hidden" name="_csrf" value="<?= $plugin->e($plugin->csrf()) ?>" />
  <input class="input" name="title" placeholder="标题" />
  <button class="btn btn-primary btn-sm" type="submit">添加</button>
</form>

<ul>
<?php foreach ($rows as $row): ?>
  <li><?= $plugin->e($row['title']) ?> · <?= $plugin->e($row['created_at']) ?></li>
<?php endforeach; ?>
</ul>
```

要点：

- 所有从数据库 / 请求参数拿到的值都要用 `$plugin->e()` 转义后再输出；
- 页面输出由运行时用输出缓冲收集，不要在入口文件里 `exit` 或直接设置 HTTP 头；
- 后台页面的 POST 请求必须调用 `$plugin->requireCsrf()`；
- 公开页面不需要 CSRF，但同样要转义输出。

### 6.1 公共方法 API

| 方法 | 说明 |
| --- | --- |
| `$plugin->slug()` | 插件 slug |
| `$plugin->name()` | 插件名称 |
| `$plugin->version()` | 版本 |
| `$plugin->page()` | 当前页面清单信息 |
| `$plugin->isAdmin()` | 是否后台页面 |
| `$plugin->isPost()` | 是否 POST 请求 |
| `$plugin->param($key, $default)` | 读取请求参数（POST 优先于 GET） |
| `$plugin->e($value)` | HTML 转义 |
| `$plugin->can($permission)` | 是否获得某权限 |
| `$plugin->requirePermission($permission)` | 强制校验权限 |
| `$plugin->csrf()` | 后台 CSRF token（公开页返回空串） |
| `$plugin->requireCsrf()` | 后台 POST 校验 CSRF |
| `$plugin->url($pageSlug)` | 生成公开页 URL |
| `$plugin->adminUrl($pageSlug)` | 生成后台页 URL |
| `$plugin->dbSelect($sql, $params)` | 只读查询，仅允许 `SELECT / WITH`，最多 2000 行 |
| `$plugin->dbExec($sql, $params)` | 写入，仅允许 `INSERT / UPDATE / DELETE / REPLACE` |
| `$plugin->httpGet($url, $options)` | 外部 GET，返回 `status / headers / body` |
| `$plugin->httpPost($url, $options)` | 外部 POST |
| `$plugin->read($relative)` | 读取插件包内文件（≤ 2MB） |
| `$plugin->exists($relative)` | 文件是否存在 |
| `$plugin->listFiles($directory)` | 列出插件包内文件 |
| `$plugin->render($template, $data)` | 渲染模板并返回 HTML |
| `$plugin->view($template, $data)` | 渲染模板并直接输出 |

`httpGet / httpPost` 的 `$options` 支持：

```php
[
  'timeout' => 10,                          // 1–20 秒
  'headers' => ['X-Token' => 'abc'],        // 也可以传 ["X-Token: abc"]
  'body' => ['q' => 'php'],                 // POST 时支持数组，自动 http_build_query
]
```

只允许公网 `http/https`，会拒绝 localhost、内网与保留地址；响应上限 2MB，不跟随重定向。

### 6.2 模板

```php
<?= $plugin->render('views/note.php', ['title' => $title]) ?>
```

- `.php / .phtml / .inc` 模板会被 `include`，模板内可访问 `$plugin` 与 `$data`；
- `.html / .htm / .tpl` 模板使用占位符：
  - `{{ title }}`：HTML 转义后输出；
  - `{{{ html }}}`：原样输出（仅用于你完全掌控的内容）。

```html
<article>
  <h2>{{ title }}</h2>
  <div>{{{ content }}}</div>
</article>
```

---

## 7. 会被静态审计拒绝的代码

审计是**整包、按 token** 执行的，以下写法会被直接拒绝（不会入库）：

### 7.1 命令执行 / 代码执行

```php
system('ls');
exec('whoami');
shell_exec($cmd);
passthru($cmd);
popen($cmd, 'r');
proc_open($cmd, [], $pipes);
pcntl_exec('/bin/sh');
eval($code);
assert($code);
create_function('$a', 'return $a;');
`ls -la`;                     // 反引号
```

### 7.2 动态调用与反射逃逸

```php
$fn = 'system';
$fn('ls');                    // 变量函数
call_user_func('system', 'ls');
call_user_func_array($fn, []);
forward_static_call('system', 'ls');
$$name = 1;                   // 变量变量
$obj->$method();              // 可变方法
(expression)();               // 表达式动态调用

new ReflectionClass('Foo');
new ReflectionFunction('system');
$ref->invoke();
$ref->newInstance();
$ref->setAccessible(true);
Closure::fromCallable('system');
$closure->bindTo($obj);
```

### 7.3 直接文件 / 数据库 / 网络访问

```php
file_get_contents('/etc/passwd');
file_put_contents('x', 'y');
fopen('x', 'w');
unlink('x');
mkdir('x');
realpath('x');
scandir('/');
new PDO('sqlite:' . DB_PATH);
new SQLite3('x');
new mysqli('localhost');
curl_init($url);
fsockopen('example.com', 80);
stream_socket_client($addr);
socket_create(AF_INET, SOCK_STREAM, 0);
```

数据与网络能力统一走 `$plugin->dbSelect / dbExec / httpGet / httpPost / read`。

### 7.4 超全局与运行时逃逸

```php
$GLOBALS['x'];
$_SESSION['admin'] = 'x';
$_SERVER['DOCUMENT_ROOT'];
$_ENV['APP_ENV'];
$_COOKIE['ARTBLOG_SESSID'];
$_FILES['upload'];
putenv('X=1');
ini_set('display_errors', '1');
set_include_path('/');
header('Location: /');
setcookie('x', 'y');
session_start();
unserialize($data);
extract($data);
```

### 7.5 include 规则

只允许包含插件目录内的**字符串字面量**路径（相对路径以当前文件所在目录为基准）：

```php
include __DIR__ . '/helper.php';                 // 允许
include 'views/note.php';                        // 允许（相对当前文件）
require dirname(__FILE__) . '/init.php';         // 允许
include __DIR__ . '/../../views/note.php';       // 允许（最终仍在插件目录内）
include $path;                                   // 拒绝：动态 include
include '/etc/passwd';                           // 拒绝：绝对路径
include __DIR__ . '/../../../../etc/passwd';     // 拒绝：越界
```

> 读取模板建议统一使用 `$plugin->render('views/note.php')`，它的相对路径以**插件根目录**为基准。

字符串里出现被禁函数名也会被拒绝，例如 `$name = 'exec';`。

---

## 8. 完整示例

### 8.1 包结构

```
hello-lab.zip
├─ plugin.json
├─ pages/admin/hello.php
├─ pages/public/hello.php
└─ views/hello.html
```

### 8.2 `plugin.json`

```json
{
  "slug": "hello-lab",
  "name": "Hello Lab",
  "version": "1.0.0",
  "description": "一个演示后台与公开页面的最小插件",
  "permissions": ["admin.route", "public.route"],
  "pages": [
    { "type": "admin", "slug": "hello", "title": "Hello 后台", "entry": "pages/admin/hello.php" },
    {
      "type": "public",
      "slug": "hello",
      "title": "Hello 公开页",
      "entry": "pages/public/hello.php",
      "meta": {
        "title": "Hello Lab · CodeKpy",
        "description": "插件系统的公开页面示例。"
      }
    }
  ]
}
```

### 8.3 `pages/admin/hello.php`

```php
<?php
/** @var PluginRuntime $plugin */
$name = (string) $plugin->param('name', '');
?>
<h2>Hello 后台</h2>
<p>插件：<?= $plugin->e($plugin->name()) ?> v<?= $plugin->e($plugin->version()) ?></p>

<form method="post">
  <input class="input" name="name" value="<?= $plugin->e($name) ?>" placeholder="你的名字" />
  <button class="btn btn-primary btn-sm" type="submit">问候</button>
</form>

<?php if ($name !== ''): ?>
  <div class="notice notice-ok">你好，<?= $plugin->e($name) ?>！</div>
<?php endif; ?>
```

### 8.4 `pages/public/hello.php`

```php
<?php
/** @var PluginRuntime $plugin */
$plugin->view('views/hello.html', [
    'title' => 'Hello Lab',
    'time' => date('Y-m-d H:i:s'),
]);
```

### 8.5 `views/hello.html`

```html
<h2>{{ title }}</h2>
<p>当前时间：{{ time }}</p>
<p>这是插件的公开页面，已经接入站点的 SEO 外壳。</p>
```

上传后：
- 后台页：`/admin/plugins/hello-lab/hello`
- 公开页：`/p/hello-lab/hello`

---

## 9. 调试与排错

- 上传被拒绝：错误信息会列出文件名、行号与命中的规则；按提示删除对应写法。
- 启用按钮不可用：先勾选权限确认框；如果启用时重新审计失败，会显示具体违规位置。
- 页面突然 404：检查后台插件状态。文件被修改、目录丢失或审计失败都会自动停用并记录原因。
- 本地开发建议设置 `APP_ENV=local`，页面会显示具体异常信息；生产环境只显示通用错误。

---

## 10. 安全边界（务必阅读）

- 插件代码与主程序同进程运行，**只应安装你信任的插件**；静态审计能拦住常见危险写法，但不能证明代码绝对无害。
- 插件只能从自己的目录 `include`；不要尝试读取应用其它目录。
- 数据库访问请使用公共方法，并在 SQL 中只拼接表名/列名等可信内容，用户输入一律使用参数绑定。
- 公开页面的 HTML 会被原样输出；任何动态内容都必须自行转义。
- 插件不支持直接设置 HTTP 头、Cookie 或 Session，也不支持文件上传与写入。
