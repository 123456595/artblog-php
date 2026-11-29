<?php
/**
 * 插件公开页面外壳
 * 变量来自 Plugin::servePublic()：
 * $seo(array) $assets(array) $plugin(array) $pluginManifest(array) $page(array)
 * $content(string) $siteName(string)
 */
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= e($seo['title']) ?></title>
  <meta name="description" content="<?= e($seo['description']) ?>" />
  <link rel="canonical" href="<?= e($seo['canonical']) ?>" />
  <meta name="theme-color" content="#FBFBF8" />
  <meta property="og:site_name" content="<?= e($siteName) ?>" />
  <meta property="og:title" content="<?= e($seo['title']) ?>" />
  <meta property="og:description" content="<?= e($seo['description']) ?>" />
  <meta property="og:type" content="<?= e($seo['type']) ?>" />
  <meta property="og:url" content="<?= e($seo['canonical']) ?>" />
<?php if ($seo['image'] !== ''): ?>
  <meta property="og:image" content="<?= e($seo['image']) ?>" />
  <meta name="twitter:card" content="summary_large_image" />
<?php else: ?>
  <meta name="twitter:card" content="summary" />
<?php endif; ?>
  <meta name="twitter:title" content="<?= e($seo['title']) ?>" />
  <meta name="twitter:description" content="<?= e($seo['description']) ?>" />
<?php foreach ($seo['jsonLd'] as $schema): ?>
  <script type="application/ld+json"><?= json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<?php endforeach; ?>
  <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' fill='%23FBFBF8'/%3E%3Ccircle cx='16' cy='16' r='10' fill='none' stroke='%230B0B0B' stroke-width='2'/%3E%3Ccircle cx='16' cy='16' r='3' fill='%232F5BFF'/%3E%3C/svg%3E" />
<?php foreach ($assets['css'] as $css): ?>
  <link rel="stylesheet" href="<?= e($css) ?>" />
<?php endforeach; ?>
  <style>
    .plugin-page { padding-top: var(--nav-h); }
    .plugin-content { padding: 32px 0 72px; font-size: 15px; line-height: 1.8; color: var(--ink); }
    .plugin-content h1, .plugin-content h2, .plugin-content h3 { font-family: var(--font-display); letter-spacing: -0.02em; margin: 1.6em 0 0.6em; }
    .plugin-content h1:first-child, .plugin-content h2:first-child { margin-top: 0; }
    .plugin-content p { margin: 0 0 1em; }
    .plugin-content code { font-family: var(--font-mono); font-size: 0.9em; background: var(--paper-2); padding: 2px 5px; border-radius: var(--radius); }
    .plugin-content pre { background: var(--ink); color: #f4f4ef; padding: 16px; overflow: auto; border-radius: var(--radius); font-family: var(--font-mono); font-size: 12px; }
    .plugin-content table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .plugin-content th, .plugin-content td { border-bottom: 1px solid var(--line); padding: 8px 10px; text-align: left; }
    .plugin-content a { color: var(--accent); }
    .plugin-content img { max-width: 100%; height: auto; }
    .plugin-content .btn { display: inline-flex; align-items: center; }
    .plugin-foot { border-top: 1px solid var(--line); padding: 22px 0 40px; font-family: var(--font-mono); font-size: 9px; letter-spacing: 0.16em; text-transform: uppercase; color: var(--muted-2); }
  </style>
</head>
<body class="plugin-page">
  <header class="hdr">
    <div class="hdr-inner shell">
      <a class="brand" href="/" aria-label="返回首页">
        <span class="brand-mark" style="width:26px;height:26px;display:grid;place-items:center;background:var(--ink);color:#fff;border-radius:2px;font-size:12px">K</span>
        <span class="brand-name">CODE<em>K</em>PY</span>
      </a>
      <nav class="nav" aria-label="主导航">
        <a class="nav-link" href="/">首页</a>
        <a class="nav-link" href="/writing">文章</a>
        <a class="nav-link" href="/works">作品</a>
        <a class="nav-link" href="/about">关于</a>
      </nav>
      <div class="hdr-right">
        <span class="hdr-status">PLUGIN · <?= e($plugin['name']) ?></span>
      </div>
    </div>
  </header>

  <main class="page" id="main">
    <div class="shell">
      <div class="page-head">
        <div class="eyebrow">PLUGIN / <?= e($page['slug']) ?></div>
        <h1><?= e($page['title']) ?></h1>
        <p><?= e($pluginManifest['description'] ?? '') ?></p>
        <div class="head-meta">
          <span><b><?= e($plugin['name']) ?></b></span>
          <span>V<?= e($plugin['version']) ?></span>
          <span><?= e($plugin['slug']) ?></span>
        </div>
      </div>
      <article class="plugin-content">
        <?= $content ?>
      </article>
      <footer class="plugin-foot">
        PLUGIN · <?= e($plugin['name']) ?> · POWERED BY ARTBLOG
      </footer>
    </div>
  </main>
</body>
</html>
