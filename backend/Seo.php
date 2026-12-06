<?php

declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | SEO：按路由生成 meta / OG / JSON-LD；读取 Vite manifest
 |--------------------------------------------------------------------------
 */

final class Seo
{
    /**
     * @return array{title:string, description:string, canonical:string,
     *               image:string, type:string, noindex:bool, jsonLd:array}
     */
    public static function forPath(string $path): array
    {
        $site = Content::site();
        $meta = $site['meta'];

        $title = $meta['name'] . ' · 探索 AI 的学生';
        $description = $meta['intro'] !== '' ? $meta['intro'] : 'CodeKpy 的个人博客';
        $image = APP_URL . '/uploads/seed/post-cover-01.jpg';
        $type = 'website';
        $jsonLd = [];

        $seg = array_values(array_filter(explode('/', $path), static fn($s) => $s !== ''));
        $first = $seg[0] ?? '';

        switch ($first) {
            case '':
                $title = $meta['name'] . ' · ' . $meta['role'];
                $jsonLd[] = [
                    '@context' => 'https://schema.org',
                    '@type' => 'WebSite',
                    'name' => $meta['name'],
                    'url' => APP_URL,
                    'description' => $description,
                ];
                $jsonLd[] = [
                    '@context' => 'https://schema.org',
                    '@type' => 'Person',
                    'name' => $meta['name'],
                    'url' => APP_URL,
                    'image' => $meta['avatar'],
                    'description' => $meta['intro'],
                    'sameAs' => array_column($meta['socials'], 'url'),
                ];
                break;

            case 'writing':
                $slug = $seg[1] ?? '';
                $row = db()->prepare(
                    "SELECT title, subtitle, excerpt, cover, published_at, updated_at, seo_title, seo_desc
                     FROM posts WHERE slug = ? AND status = 'published'"
                );
                $row->execute([$slug]);
                $post = $row->fetch();
                if ($post) {
                    $title = ($post['seo_title'] ?: $post['title']) . ' · ' . $meta['name'];
                    $description = (string) ($post['seo_desc'] ?: $post['excerpt'] ?: $description);
                    if (!empty($post['cover'])) {
                        $image = str_starts_with($post['cover'], 'http')
                            ? $post['cover']
                            : APP_URL . $post['cover'];
                    }
                    $type = 'article';
                    $jsonLd[] = [
                        '@context' => 'https://schema.org',
                        '@type' => 'BlogPosting',
                        'headline' => $post['title'],
                        'description' => $description,
                        'image' => $image,
                        'datePublished' => $post['published_at'],
                        'dateModified' => $post['updated_at'] ?? $post['published_at'],
                        'author' => ['@type' => 'Person', 'name' => $meta['name'], 'url' => APP_URL],
                        'mainEntityOfPage' => APP_URL . $path,
                    ];
                    $jsonLd[] = [
                        '@context' => 'https://schema.org',
                        '@type' => 'BreadcrumbList',
                        'itemListElement' => [
                            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => APP_URL],
                            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Writing', 'item' => APP_URL . '/archive'],
                            ['@type' => 'ListItem', 'position' => 3, 'name' => $post['title'], 'item' => APP_URL . $path],
                        ],
                    ];
                } else {
                    $title = '文章未找到 · ' . $meta['name'];
                }
                break;

            case 'work':
                $slug = $seg[1] ?? '';
                $stmt = db()->prepare(
                    "SELECT title, subtitle, cover FROM works WHERE slug = ? AND status = 'published'"
                );
                $stmt->execute([$slug]);
                $work = $stmt->fetch();
                if ($work) {
                    $title = $work['title'] . ' · Works · ' . $meta['name'];
                    $description = (string) ($work['subtitle'] ?: $description);
                    if (!empty($work['cover'])) {
                        $image = str_starts_with($work['cover'], 'http')
                            ? $work['cover']
                            : APP_URL . $work['cover'];
                    }
                    $jsonLd[] = [
                        '@context' => 'https://schema.org',
                        '@type' => 'CreativeWork',
                        'name' => $work['title'],
                        'description' => $description,
                        'url' => APP_URL . $path,
                        'creator' => ['@type' => 'Person', 'name' => $meta['name']],
                    ];
                }
                break;

            case 'works':
                $title = '作品 · ' . $meta['name'];
                $description = 'CodeKpy 的项目与作品索引。';
                break;

            case 'archive':
                $title = '归档 · ' . $meta['name'];
                $description = '全部文章的时间轴归档。';
                break;

            case 'tags':
                $title = '标签 · ' . $meta['name'];
                $description = '按标签浏览全部文章。';
                break;

            case 'tag':
                $slug = $seg[1] ?? '';
                $stmt = db()->prepare('SELECT name FROM tags WHERE slug = ?');
                $stmt->execute([$slug]);
                $tagName = $stmt->fetchColumn();
                $title = ($tagName ? '#' . $tagName : '标签') . ' · ' . $meta['name'];
                $description = $tagName ? '标签「' . $tagName . '」下的全部文章。' : $description;
                break;

            case 'about':
                $title = '关于 · ' . $meta['name'];
                $description = $meta['intro'] !== '' ? $meta['intro'] : $description;
                break;
        }

        return [
            'title' => $title,
            'description' => mb_substr($description, 0, 160),
            'canonical' => APP_URL . ($path === '/' ? '/' : $path),
            'image' => $image,
            'type' => $type,
            'noindex' => false,
            'jsonLd' => $jsonLd,
        ];
    }

    /**
     * 服务端渲染兜底正文：不执行 JS 的抓取器也能在初始 HTML 中读到内容。
     * 返回的片段会被注入 SPA 的 #root，React 挂载后会正常覆盖。
     */
    public static function fallback(string $path): string
    {
        $seg = array_values(array_filter(explode('/', $path), static fn($s) => $s !== ''));
        $first = $seg[0] ?? '';
        $slug = $seg[1] ?? '';

        if ($first === 'writing' && $slug !== '') {
            return self::postFallback($slug);
        }
        if ($first === 'work' && $slug !== '') {
            return self::workFallback($slug);
        }
        if ($first === 'archive') {
            return self::archiveFallback();
        }
        return '';
    }

    private static function postFallback(string $slug): string
    {
        $stmt = db()->prepare(
            "SELECT id, title, subtitle, cover, content_md, published_at
             FROM posts WHERE slug = ? AND status = 'published'"
        );
        $stmt->execute([$slug]);
        $post = $stmt->fetch();
        if (!$post) {
            return '';
        }

        $tagStmt = db()->prepare(
            'SELECT t.slug, t.name FROM tags t
             JOIN post_tags pt ON pt.tag_id = t.id
             WHERE pt.post_id = ? ORDER BY t.name ASC'
        );
        $tagStmt->execute([(int) $post['id']]);
        $tags = $tagStmt->fetchAll();

        $attStmt = db()->prepare(
            'SELECT filename, ext, size FROM post_attachments WHERE post_id = ? ORDER BY id ASC'
        );
        $attStmt->execute([(int) $post['id']]);
        $attachments = $attStmt->fetchAll();

        $render = Markdown::render((string) $post['content_md']);
        $name = Content::settings()['name'] ?? APP_NAME;
        $date = self::dateText($post['published_at']);

        $metaTags = '';
        foreach (array_slice($tags, 0, 3) as $tag) {
            $metaTags .= '<span class="sep">|</span><a href="/tag/' . e($tag['slug']) . '">#'
                . e($tag['name']) . '</a>';
        }

        $footTags = '';
        foreach ($tags as $tag) {
            $footTags .= '<a class="tag" href="/tag/' . e($tag['slug']) . '">' . e($tag['name']) . '</a>';
        }

        $firstTag = $tags[0] ?? null;
        $crumbTag = $firstTag
            ? '<a href="/tag/' . e($firstTag['slug']) . '">' . e($firstTag['name']) . '</a>'
            : '<span>ENTRY</span>';

        $cover = '';
        if (!empty($post['cover'])) {
            $cover = '<div class="article-cover"><img src="' . e($post['cover']) . '" alt="'
                . e($post['title']) . '" /></div>';
        }
        $subtitle = !empty($post['subtitle'])
            ? '<p class="article-subtitle">' . e($post['subtitle']) . '</p>'
            : '';

        $attachmentsBlock = '';
        if ($attachments !== []) {
            $items = '';
            foreach ($attachments as $att) {
                $items .= '<li><span class="att-type">' . e(strtoupper((string) $att['ext']))
                    . '</span><span class="att-name">' . e((string) $att['filename'])
                    . '</span><span class="att-size">' . e(self::fileSize((int) $att['size']))
                    . '</span></li>';
            }
            $attachmentsBlock = '<section class="article-attachments"><div class="att-head mono">'
                . 'ATTACHMENTS / 附件 · ' . count($attachments) . ' FILES</div>'
                . '<ul class="attachment-list">' . $items . '</ul></section>';
        }

        return '<div class="page" id="main">'
            . '<div class="shell"><div class="article-wrap"><header class="article-head">'
            . '<div class="article-crumb mono"><a href="/writing">WRITING</a><span>/</span>'
            . $crumbTag
            . '<span>/</span><span>' . e($date) . '</span></div>'
            . '<h1 class="article-title">' . e($post['title']) . '</h1>'
            . $subtitle
            . '<div class="article-meta mono"><span>BY ' . e($name) . '</span><span class="sep">|</span>'
            . '<time datetime="' . e((string) $post['published_at']) . '">' . e($date) . '</time>'
            . '<span class="sep">|</span><span>READ ' . $render['readingTime'] . ' MIN</span>'
            . $metaTags . '</div>'
            . $cover
            . '</header>'
            . '<div class="article-layout" style="grid-template-columns:minmax(0,1fr)">'
            . '<main class="article-main"><div class="md">' . $render['html'] . '</div>'
            . $attachmentsBlock
            . '<div class="article-foot"><div class="article-tags">' . $footTags . '</div></div>'
            . '</main></div></div></div></div>';
    }

    private static function workFallback(string $slug): string
    {
        $stmt = db()->prepare(
            "SELECT title, subtitle, cover, description_md, link, link_label, year, stack
             FROM works WHERE slug = ? AND status = 'published'"
        );
        $stmt->execute([$slug]);
        $work = $stmt->fetch();
        if (!$work) {
            return '';
        }

        $desc = '';
        if (!empty($work['description_md'])) {
            $desc = '<div class="md">' . Markdown::html((string) $work['description_md']) . '</div>';
        }
        $cover = !empty($work['cover'])
            ? '<div class="cover"><img src="' . e($work['cover']) . '" alt="' . e($work['title']) . '" /></div>'
            : '';
        $subtitle = !empty($work['subtitle'])
            ? '<p class="article-subtitle">' . e($work['subtitle']) . '</p>'
            : '';
        $stack = [];
        if (!empty($work['stack'])) {
            $stack = array_values(array_filter(array_map('trim', explode(',', (string) $work['stack']))));
        }
        $link = !empty($work['link'])
            ? '<a class="btn btn-primary" href="' . e($work['link']) . '" rel="noreferrer noopener">'
                . e($work['link_label'] ?: '访问项目') . '</a>'
            : '';

        return '<div class="page" id="main"><div class="shell"><div class="work-hero">'
            . '<div class="article-crumb mono"><a href="/works">WORKS</a><span>/</span><span>'
            . e($work['year'] ?: '2026') . '</span><span>/</span><span>'
            . e(mb_strtoupper($slug)) . '</span></div>'
            . '<h1 class="article-title">' . e($work['title']) . '</h1>'
            . $subtitle
            . $cover
            . '<div class="work-facts"><span>YEAR<b>' . e($work['year'] ?: '2026') . '</b></span>'
            . '<span>STACK<b>' . e($stack ? implode(' · ', $stack) : '—') . '</b></span>'
            . '<span>STATUS<b>BUILT / 已上线</b></span>' . $link . '</div>'
            . '<div class="article-layout" style="grid-template-columns:minmax(0,1fr)">'
            . '<div class="article-main">' . ($desc !== '' ? $desc : '<div class="mono">暂无项目说明 / NO DESCRIPTION</div>')
            . '</div></div></div></div></div>';
    }

    private static function archiveFallback(): string
    {
        $name = Content::settings()['name'] ?? APP_NAME;
        $data = Content::archive();

        $blocks = '';
        foreach ($data['years'] as $year) {
            $rows = '';
            foreach ($year['posts'] as $post) {
                $tags = '';
                foreach ($post['tags'] as $tag) {
                    $tags .= '<a href="/tag/' . e($tag['slug']) . '">#' . e($tag['name']) . ' </a>';
                }
                $rows .= '<div class="archive-row"><span class="date">'
                    . e(self::monthDay($post['publishedAt'])) . '</span>'
                    . '<a class="title" href="/writing/' . e($post['slug']) . '">' . e($post['title']) . '</a>'
                    . '<span class="tags">' . $tags . '</span></div>';
            }
            $blocks .= '<section class="year-block"><div class="year-label">' . e((string) $year['year'])
                . '<span class="mono">' . str_pad((string) count($year['posts']), 2, '0', STR_PAD_LEFT)
                . ' ENTRIES</span></div><div class="archive-rows">' . $rows . '</div></section>';
        }

        return '<div class="page" id="main"><div class="shell"><div class="page-head">'
            . '<span class="eyebrow">02 / ARCHIVE · 归档</span>'
            . '<h1>Archive <span class="cn">按年份翻旧账。</span></h1>'
            . '<p>所有发布过的文字，按时间排列。适合从旧到新，也适合随机跳读。</p>'
            . '<div class="head-meta"><span><b>' . count($data['years']) . '</b> YEARS</span>'
            . '<span>' . e($name) . '</span></div></div>'
            . $blocks . '</div></div>';
    }

    private static function fileSize(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return round($bytes / 1024 / 1024, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }

    private static function dateText(?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        $ts = strtotime($value);
        return $ts === false ? $value : date('Y.m.d', $ts);
    }

    private static function monthDay(?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        $ts = strtotime($value);
        return $ts === false ? $value : date('m / d', $ts);
    }

    /** 后台外壳 meta（禁止索引） */
    public static function adminMeta(): array
    {
        return [
            'title' => '后台 · ' . APP_NAME,
            'description' => 'ArtBlog 管理后台',
            'canonical' => APP_URL . '/admin',
            'image' => '',
            'type' => 'website',
            'noindex' => true,
            'jsonLd' => [],
        ];
    }

    /**
     * 从 Vite manifest 读取入口资产
     * @return array{js:?string, css:array<int,string>}
     */
    public static function assets(string $entry): array
    {
        $manifestPath = PUBLIC_DIR . '/assets/manifest.json';
        if (!is_file($manifestPath)) {
            return ['js' => null, 'css' => []];
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (!is_array($manifest)) {
            return ['js' => null, 'css' => []];
        }
        $key = 'src/' . $entry . '/main.tsx';
        if (!isset($manifest[$key]['file'])) {
            return ['js' => null, 'css' => []];
        }

        // Vite 会把公共样式（tokens/base/article）抽到共享 chunk，
        // 必须沿 imports 递归收集，否则入口 CSS 里的 var() 全部失效。
        $css = [];
        $seen = [];
        $walk = static function (string $k) use (&$walk, &$seen, &$css, $manifest): void {
            if (isset($seen[$k])) {
                return;
            }
            $seen[$k] = true;
            $item = $manifest[$k] ?? null;
            if (!is_array($item)) {
                return;
            }
            foreach ((array) ($item['imports'] ?? []) as $dep) {
                $walk((string) $dep);
            }
            foreach ((array) ($item['css'] ?? []) as $file) {
                $css[] = '/assets/' . $file;
            }
        };
        $walk($key);

        return [
            'js' => '/assets/' . $manifest[$key]['file'],
            'css' => array_values(array_unique($css)),
        ];
    }
}
