<?php
/**
 * 插件后台页面外壳
 * 变量来自 Plugin::serveAdmin()：
 * $assets(array) $plugin(array) $page(array) $content(string)
 */
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= e($page['title']) ?> · <?= e($plugin['name']) ?> · <?= e(APP_NAME) ?></title>
  <meta name="robots" content="noindex, nofollow" />
  <meta name="theme-color" content="#FBFBF8" />
  <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' fill='%23FBFBF8'/%3E%3Ccircle cx='16' cy='16' r='10' fill='none' stroke='%230B0B0B' stroke-width='2'/%3E%3Ccircle cx='16' cy='16' r='3' fill='%232F5BFF'/%3E%3C/svg%3E" />
<?php foreach ($assets['css'] as $css): ?>
  <link rel="stylesheet" href="<?= e($css) ?>" />
<?php endforeach; ?>
</head>
<body class="admin-body">
  <div class="admin-shell" style="grid-template-columns:1fr">
    <div class="admin-main">
      <header class="admin-topbar">
        <div class="admin-topbar-title">
          <b>PLUGIN</b><?= e($plugin['name']) ?> · <?= e($page['title']) ?>
        </div>
        <div class="admin-topbar-actions">
          <a class="btn btn-ghost btn-sm" href="/admin#/settings">返回设置</a>
          <a class="btn btn-ghost btn-sm" href="/" target="_blank" rel="noreferrer">查看站点</a>
        </div>
      </header>
      <main class="admin-content" id="admin-main">
        <div class="panel">
          <div class="panel-head">
            <div class="panel-title">
              <b><?= e($plugin['slug']) ?></b><?= e($page['slug']) ?>
            </div>
            <span class="badge">V<?= e($plugin['version']) ?></span>
          </div>
          <div class="panel-body">
            <?= $content ?>
          </div>
        </div>
      </main>
      <footer class="admin-foot">
        <span>ARTBLOG PLUGIN RUNTIME</span>
        <span><?= e($plugin['slug']) ?></span>
      </footer>
    </div>
  </div>
</body>
</html>
