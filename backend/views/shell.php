<?php
/**
 * HTML 外壳：注入 SEO meta 与 Vite 资产
 * 变量来自 index.php：$seo(array), $entry('site'|'admin'), $assets(array)
 */
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= e($seo['title']) ?></title>
  <meta name="description" content="<?= e($seo['description']) ?>" />
  <link rel="canonical" href="<?= e($seo['canonical']) ?>" />
<?php if ($seo['noindex']): ?>
  <meta name="robots" content="noindex, nofollow" />
<?php endif; ?>
  <meta name="theme-color" content="#FBFBF8" />
  <meta property="og:site_name" content="<?= e(APP_NAME) ?>" />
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
  <link rel="alternate" type="application/rss+xml" title="<?= e(APP_NAME) ?> RSS" href="/rss.xml" />
<?php foreach ($assets['css'] as $css): ?>
  <link rel="stylesheet" href="<?= e($css) ?>" />
<?php endforeach; ?>
<?php if ($entry === 'site'): ?>
  <style id="boot-loader-style">
    /* 首屏 / 路由切换加载页：内联在外壳中，JS 未挂载时也能看到 */
    #boot-loader {
      position: fixed;
      inset: 0;
      z-index: 9999;
      display: grid;
      place-items: center;
      overflow: hidden;
      background: #fbfbf8;
      color: #0b0b0b;
      font-family: 'IBM Plex Mono', ui-monospace, 'Cascadia Code', Consolas, monospace;
      opacity: 1;
      visibility: visible;
      transition: none;
    }
    #boot-loader.is-done {
      opacity: 0;
      visibility: hidden;
      pointer-events: none;
      transition: opacity 0.42s cubic-bezier(0.2, 0.7, 0.2, 1),
        visibility 0s linear 0.42s;
    }
    #boot-loader .boot-grid {
      position: absolute;
      inset: -12%;
      background-image:
        linear-gradient(to right, rgba(11, 11, 11, 0.07) 1px, transparent 1px),
        linear-gradient(to bottom, rgba(11, 11, 11, 0.07) 1px, transparent 1px),
        linear-gradient(to right, rgba(11, 11, 11, 0.13) 1px, transparent 1px),
        linear-gradient(to bottom, rgba(11, 11, 11, 0.13) 1px, transparent 1px);
      background-size: 28px 28px, 28px 28px, 140px 140px, 140px 140px;
      -webkit-mask-image: radial-gradient(ellipse at 50% 50%, transparent 8%, #000 66%);
      mask-image: radial-gradient(ellipse at 50% 50%, transparent 8%, #000 66%);
      animation: boot-drift 34s ease-in-out infinite;
    }
    #boot-loader .boot-ring {
      position: absolute;
      width: min(640px, 126vw);
      aspect-ratio: 1 / 1;
      border: 1px solid rgba(11, 11, 11, 0.12);
      border-radius: 50%;
      animation: boot-spin 96s linear infinite;
    }
    #boot-loader .boot-ring::before {
      content: '';
      position: absolute;
      inset: 14%;
      border: 1px dashed rgba(11, 11, 11, 0.16);
      border-radius: 50%;
    }
    #boot-loader .boot-ring::after {
      content: '';
      position: absolute;
      top: 50%;
      left: -3px;
      width: 5px;
      height: 5px;
      border-radius: 50%;
      background: #2f5bff;
      box-shadow: 0 0 0 4px rgba(47, 91, 255, 0.12);
    }
    #boot-loader .boot-ruler {
      position: absolute;
      opacity: 0.5;
      pointer-events: none;
    }
    #boot-loader .boot-ruler--top,
    #boot-loader .boot-ruler--bottom {
      left: 0;
      right: 0;
      height: 6px;
      background-image:
        repeating-linear-gradient(to right, rgba(11, 11, 11, 0.5) 0 1px, transparent 1px 18px),
        repeating-linear-gradient(to right, rgba(11, 11, 11, 0.72) 0 1px, transparent 1px 90px);
      -webkit-mask-image: linear-gradient(
        to right,
        transparent,
        #000 12%,
        #000 88%,
        transparent
      );
      mask-image: linear-gradient(to right, transparent, #000 12%, #000 88%, transparent);
    }
    #boot-loader .boot-ruler--top {
      top: 28px;
    }
    #boot-loader .boot-ruler--bottom {
      bottom: 28px;
    }
    #boot-loader .boot-ruler--left,
    #boot-loader .boot-ruler--right {
      top: 0;
      bottom: 0;
      width: 6px;
      background-image:
        repeating-linear-gradient(to bottom, rgba(11, 11, 11, 0.5) 0 1px, transparent 1px 18px),
        repeating-linear-gradient(to bottom, rgba(11, 11, 11, 0.72) 0 1px, transparent 1px 90px);
      -webkit-mask-image: linear-gradient(
        to bottom,
        transparent,
        #000 12%,
        #000 88%,
        transparent
      );
      mask-image: linear-gradient(to bottom, transparent, #000 12%, #000 88%, transparent);
    }
    #boot-loader .boot-ruler--left {
      left: 28px;
    }
    #boot-loader .boot-ruler--right {
      right: 28px;
    }
    #boot-loader .boot-frame {
      position: absolute;
      inset: 24px;
      border: 1px solid rgba(11, 11, 11, 0.14);
    }
    #boot-loader .boot-corner {
      position: absolute;
      width: 22px;
      height: 22px;
      border: 1px solid rgba(11, 11, 11, 0.55);
    }
    #boot-loader .boot-corner--tl {
      top: -1px;
      left: -1px;
      border-right: 0;
      border-bottom: 0;
    }
    #boot-loader .boot-corner--tr {
      top: -1px;
      right: -1px;
      border-left: 0;
      border-bottom: 0;
    }
    #boot-loader .boot-corner--bl {
      bottom: -1px;
      left: -1px;
      border-right: 0;
      border-top: 0;
    }
    #boot-loader .boot-corner--br {
      bottom: -1px;
      right: -1px;
      border-left: 0;
      border-top: 0;
    }
    #boot-loader .boot-panel {
      position: relative;
      z-index: 2;
      width: min(440px, calc(100vw - 80px));
      animation: boot-rise 0.7s cubic-bezier(0.2, 0.7, 0.2, 1) both;
    }
    #boot-loader .boot-kicker {
      display: flex;
      align-items: center;
      gap: 8px;
      font-size: 10px;
      letter-spacing: 0.22em;
      text-transform: uppercase;
      color: #6e6e66;
    }
    #boot-loader .boot-dot {
      width: 5px;
      height: 5px;
      border-radius: 50%;
      background: #2f5bff;
      animation: boot-pulse 1.8s ease-in-out infinite;
    }
    #boot-loader .boot-site {
      margin-top: 18px;
      overflow: hidden;
      font-family: 'Archivo Variable', 'PingFang SC', 'Microsoft YaHei', sans-serif;
      font-size: clamp(30px, 6vw, 46px);
      font-weight: 800;
      line-height: 1;
      letter-spacing: -0.02em;
      text-transform: uppercase;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
    #boot-loader .boot-status {
      display: flex;
      align-items: baseline;
      gap: 10px;
      margin-top: 18px;
      font-size: 11px;
      letter-spacing: 0.26em;
      text-transform: uppercase;
      color: #0b0b0b;
    }
    #boot-loader .boot-status .boot-cn {
      font-family: 'PingFang SC', 'Microsoft YaHei', sans-serif;
      font-size: 10px;
      letter-spacing: 0.18em;
      color: #6e6e66;
    }
    #boot-loader .boot-dots {
      color: #2f5bff;
      animation: boot-blink 1.4s steps(2, end) infinite;
    }
    #boot-loader .boot-meter {
      position: relative;
      height: 2px;
      margin-top: 16px;
      overflow: hidden;
      background: rgba(11, 11, 11, 0.12);
    }
    #boot-loader .boot-meter-fill {
      position: absolute;
      top: 0;
      left: 0;
      width: 34%;
      height: 100%;
      background: linear-gradient(90deg, rgba(11, 11, 11, 0.2), #0b0b0b 58%, #2f5bff);
      transform: translateX(-110%);
      animation: boot-meter 1.9s cubic-bezier(0.45, 0, 0.55, 1) infinite;
    }
    #boot-loader .boot-meta {
      display: flex;
      justify-content: space-between;
      gap: 16px;
      margin-top: 12px;
      font-size: 9px;
      letter-spacing: 0.18em;
      text-transform: uppercase;
      color: #9b9b92;
    }
    #boot-loader .boot-foot {
      position: absolute;
      left: 0;
      right: 0;
      bottom: 34px;
      display: flex;
      justify-content: space-between;
      gap: 16px;
      padding: 0 clamp(28px, 5vw, 60px);
      font-size: 9px;
      letter-spacing: 0.2em;
      text-transform: uppercase;
      color: #9b9b92;
    }
    @keyframes boot-drift {
      0%,
      100% {
        transform: translate3d(0, 0, 0);
      }
      50% {
        transform: translate3d(-14px, -18px, 0);
      }
    }
    @keyframes boot-spin {
      to {
        transform: rotate(360deg);
      }
    }
    @keyframes boot-pulse {
      0%,
      100% {
        opacity: 0.35;
        transform: scale(0.8);
      }
      50% {
        opacity: 1;
        transform: scale(1);
      }
    }
    @keyframes boot-blink {
      0%,
      100% {
        opacity: 0.2;
      }
      50% {
        opacity: 1;
      }
    }
    @keyframes boot-meter {
      0% {
        transform: translateX(-110%);
      }
      62%,
      100% {
        transform: translateX(320%);
      }
    }
    @keyframes boot-rise {
      from {
        opacity: 0;
        transform: translateY(10px);
      }
      to {
        opacity: 1;
        transform: none;
      }
    }
    @media (max-width: 820px) {
      #boot-loader .boot-ruler--left,
      #boot-loader .boot-ruler--right,
      #boot-loader .boot-foot span:nth-child(2) {
        display: none;
      }
      #boot-loader .boot-ring {
        width: 150vw;
      }
      #boot-loader .boot-panel {
        width: calc(100vw - 56px);
      }
      #boot-loader .boot-frame {
        inset: 16px;
      }
    }
    @media (prefers-reduced-motion: reduce) {
      #boot-loader,
      #boot-loader.is-done {
        transition: none;
      }
      #boot-loader *,
      #boot-loader *::before,
      #boot-loader *::after {
        animation: none !important;
      }
      #boot-loader .boot-meter-fill {
        width: 100%;
        transform: none;
      }
    }
  </style>
<?php endif; ?>
</head>
<body data-entry="<?= e($entry) ?>">
<?php if ($entry === 'site'): ?>
  <div id="boot-loader" role="status" aria-live="polite" aria-busy="true">
    <div class="boot-grid" aria-hidden="true"></div>
    <div class="boot-ring" aria-hidden="true"></div>
    <span class="boot-ruler boot-ruler--top" aria-hidden="true"></span>
    <span class="boot-ruler boot-ruler--bottom" aria-hidden="true"></span>
    <span class="boot-ruler boot-ruler--left" aria-hidden="true"></span>
    <span class="boot-ruler boot-ruler--right" aria-hidden="true"></span>
    <div class="boot-frame" aria-hidden="true">
      <span class="boot-corner boot-corner--tl"></span>
      <span class="boot-corner boot-corner--tr"></span>
      <span class="boot-corner boot-corner--bl"></span>
      <span class="boot-corner boot-corner--br"></span>
    </div>
    <div class="boot-panel">
      <span class="boot-kicker"><i class="boot-dot"></i> 站点载入 / INITIALIZING</span>
      <div class="boot-site" id="boot-site-name">站点 / SITE</div>
      <div class="boot-status">
        <span>LOADING</span>
        <span class="boot-dots" aria-hidden="true">···</span>
        <span class="boot-cn">正在载入</span>
      </div>
      <div class="boot-meter" aria-hidden="true"><i class="boot-meter-fill"></i></div>
      <div class="boot-meta">
        <span>BLUEPRINT VIEW</span>
        <span id="boot-route">ROUTE / —</span>
      </div>
    </div>
    <div class="boot-foot" aria-hidden="true">
      <span>PERSONAL ARCHIVE</span>
      <span>GRID 08 / SCALE 1:1</span>
      <span>EST. 2026</span>
    </div>
  </div>
  <noscript><style>#boot-loader { display: none !important; }</style></noscript>
<?php endif; ?>
  <div id="root"><?= $fallback ?? '' ?></div>
<?php if ($assets['js'] !== null): ?>
  <script type="module" src="<?= e($assets['js']) ?>"></script>
<?php else: ?>
  <p style="font-family:monospace;padding:40px">前端资产未构建。请先运行 <code>npm run build</code>。</p>
<?php endif; ?>
</body>
</html>
