<?php

declare(strict_types=1);

namespace CelestialSitemap\Sitemap;

use CelestialSitemap\Core\Options;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * XML Sitemap & HTML Sitemap Hub system with two-tier caching.
 *
 * Architecture:
 *  - Registers rewrite rules at `init:1`.
 *  - Serves sitemaps early at `init:99` via URI detection (pre-empts competing plugins).
 *  - Flushes rewrite rules at `wp_loaded` (after all plugins register their rules).
 *  - Lightweight `/sitemap.xml` index built from count/existence queries only (no synchronous full build).
 *  - Strict type allowlisting: only configured, registered, public post types and taxonomies are served.
 *  - Excludes password-protected posts, `_cel_noindex = 1` entries, external canonicals, and duplicate URLs.
 *  - Two-tier caching: atomic file cache (temp file + rename) + transient fallback.
 *  - Auto-invalidates via version counter + stale DB transient purge (coalesced once per request)
 *    and schedules debounced background pre-generation via cron.
 *  - 2,500 URLs per sitemap file (conservative; spec allows 50,000).
 *  - ETag + 304 Not Modified (404 XML responses use `no-cache, no-store, must-revalidate`).
 *  - Endpoints: `/sitemap.xml` (`/cel-sitemap.xml`), `/sitemap-recent.xml`, `/cel-sitemap-{type}.xml`,
 *    opt-in `/cel-sitemap-news.xml`, `/cel-sitemap-image.xml`, `/cel-sitemap-video.xml`,
 *    cached `/cel-sitemap-hub/` (`noindex, follow`), and `/cel-sitemap.xsl`.
 *  - Optional footer discovery links (disabled by default; controlled via option & filter).
 *
 * Cache layout:
 *   wp-content/cache/cel-sitemaps/{blog_id}/cel_sm_v{N}_idx.xml
 *   wp-content/cache/cel-sitemaps/{blog_id}/cel_sm_v{N}_post_p1.xml
 *   wp-content/cache/cel-sitemaps/{blog_id}/cel_sm_v{N}_category_p1.xml
 *   wp-content/cache/cel-sitemaps/{blog_id}/cel_sm_v{N}_hub.html
 *
 * On single-site, {blog_id} is always 1.
 *
 * Filters:
 *  - `cel_sitemap_post_urls`       — post type URL array (receives post type)
 *  - `cel_sitemap_taxonomy_urls`   — taxonomy URL array (receives taxonomy)
 *  - `cel_sitemap_news_urls`       — news sitemap URL array
 *  - `cel_sitemap_video_urls`      — video sitemap URL array
 *  - `cel_sitemap_image_urls`      — image sitemap URL array
 *  - `cel_discovery_footer_links`  — enable/disable footer discovery links on hub pages
 */
final class SitemapRouter
{
    private const MAX_URLS = 2500;

    private const CACHE_VERSION_KEY = 'cel_sitemap_cache_version';

    /**
     * Debounce delay for background pre-generation (seconds).
     */
    private const PREGENERATE_DELAY = 30;

    /**
     * Google News sitemap: max 1,000 URLs, articles within the last 48 hours.
     */
    private const NEWS_MAX_URLS      = 1000;
    private const NEWS_MAX_AGE_HOURS = 48;
    private const RECENT_MAX_URLS    = 500;
    private const RECENT_MAX_AGE_DAYS = 14;
    private const HUB_RECENT_LIMIT   = 200;
    private const HUB_TERM_LIMIT     = 100;

    private int $cacheTtl;

    private Options $opts;

    /** Whether automatic hook invalidation has already run during this request. */
    private bool $invalidatedThisRequest = false;

    public function __construct(Options $opts)
    {
        $this->opts     = $opts;
        $this->cacheTtl = defined('HOUR_IN_SECONDS') ? HOUR_IN_SECONDS : 3600;
    }

    public function register(): void
    {
        \add_action('init', [$this, 'addRewriteRules'], 1);
        \add_filter('query_vars', [$this, 'addQueryVars']);

        // Serve cel-sitemap URLs at init:99 — after post types are registered
        // (init:10) but before other sitemap plugins can intercept the request
        // at wp_loaded / parse_request / template_redirect. This allows
        // coexistence with plugins like Google XML Sitemaps.
        \add_action('init', [$this, 'maybeServeEarly'], 99);

        // Flush rewrite rules at wp_loaded — AFTER all plugins have registered
        // their rewrite rules during init. Flushing earlier (e.g., at init:1)
        // would persist an incomplete rule set, breaking other plugins' URLs.
        \add_action('wp_loaded', [$this, 'maybeFlushRewriteRules']);

        // Cache invalidation + background pre-generation (deduped per request)
        \add_action('save_post', [$this, 'invalidateOnSave'], 10, 2);
        \add_action('transition_post_status', [$this, 'invalidateOnTransition'], 10, 3);
        \add_action('delete_post', [$this, 'invalidateOnce']);
        \add_action('created_term', [$this, 'invalidateOnce']);
        \add_action('edited_term', [$this, 'invalidateOnce']);
        \add_action('delete_term', [$this, 'invalidateOnce']);
        \add_action('added_term_meta', [$this, 'invalidateOnTermMeta'], 10, 3);
        \add_action('updated_term_meta', [$this, 'invalidateOnTermMeta'], 10, 3);
        \add_action('deleted_term_meta', [$this, 'invalidateOnTermMeta'], 10, 3);
        \add_action('added_post_meta', [$this, 'invalidateOnTermMeta'], 10, 3);
        \add_action('updated_post_meta', [$this, 'invalidateOnTermMeta'], 10, 3);
        \add_action('deleted_post_meta', [$this, 'invalidateOnTermMeta'], 10, 3);

        // Cron callback for background pre-generation
        \add_action('cel_pregenerate_sitemaps', [$this, 'pregenerateSitemaps']);

        // Add lightweight discovery links only on strong hub pages.
        \add_action('wp_footer', [$this, 'renderDiscoveryLinks'], 100);
    }

    // ── Rewrite rules ────────────────────────────────────────────────

    public function addRewriteRules(): void
    {
        \add_rewrite_rule('^sitemap\.xml/?$', 'index.php?cel_sitemap=index', 'top');
        \add_rewrite_rule('^sitemap-recent\.xml/?$', 'index.php?cel_sitemap=recent', 'top');
        \add_rewrite_rule('^cel-sitemap\.xml/?$', 'index.php?cel_sitemap=index', 'top');
        \add_rewrite_rule(
            '^cel-sitemap-([a-z0-9_-]+?)-(\d+)\.xml/?$',
            'index.php?cel_sitemap=$matches[1]&cel_sitemap_page=$matches[2]',
            'top'
        );
        \add_rewrite_rule(
            '^cel-sitemap-([a-z0-9_-]+?)\.xml/?$',
            'index.php?cel_sitemap=$matches[1]',
            'top'
        );
        \add_rewrite_rule('^cel-sitemap-hub/?$', 'index.php?cel_sitemap=hub', 'top');
        \add_rewrite_rule('^cel-sitemap\.xsl/?$', 'index.php?cel_xsl=1', 'top');
    }

    /**
     * Flush rewrite rules when needed — runs at wp_loaded so ALL plugins
     * have registered their rewrite rules during init first.
     *
     * Two triggers:
     *  1. Flag-based: cel_flush_rewrite_rules option set by Migrator after
     *     a plugin version update. Fires once, then clears the flag.
     *  2. Self-healing: sitemap rules missing from the persisted rewrite_rules
     *     option (manual deploy, failed activation, corrupted option).
     */
    public function maybeFlushRewriteRules(): void
    {
        // 1. Flag-based flush (one-shot after plugin update)
        if (\get_option('cel_flush_rewrite_rules')) {
            \delete_option('cel_flush_rewrite_rules');
            \flush_rewrite_rules(false);
            return;
        }

        // 2. Self-healing: check if our rules are persisted.
        //    Guarded by a transient to prevent flush loops when object cache
        //    returns stale rewrite_rules data (flush would fire every request).
        if (\get_transient('cel_self_heal_done')) {
            return;
        }

        $rules = \get_option('rewrite_rules');
        if (\is_array($rules) && ! \in_array('index.php?cel_sitemap=index', $rules, true)) {
            \flush_rewrite_rules(false);
            \set_transient('cel_self_heal_done', 1, HOUR_IN_SECONDS);
        }
    }

    public function addQueryVars(array $vars): array
    {
        $vars[] = 'cel_sitemap';
        $vars[] = 'cel_sitemap_page';
        $vars[] = 'cel_xsl';
        return $vars;
    }

    // ── Request handler ──────────────────────────────────────────────

    /**
     * Early intercept at init:99 — serves cel-sitemap URLs before other
     * sitemap plugins (Google XML Sitemaps, etc.) can intercept the request.
     *
     * At init:99 all standard post types and custom post types (registered
     * at init:10) are available, so buildIndex/buildSitemap work correctly.
     */
    public function maybeServeEarly(): void
    {
        if (
            \is_admin()
            || (\function_exists('wp_doing_ajax') && \wp_doing_ajax())
            || (\function_exists('wp_doing_cron') && \wp_doing_cron())
            || (\defined('WP_CLI') && \WP_CLI)
        ) {
            return;
        }

        $method = \strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return;
        }

        [$type, $page, $isXsl] = $this->detectFromUri();

        if ($type === '' && ! $isXsl) {
            return;
        }

        if ($isXsl) {
            $this->serveXsl();
            exit;
        }

        if ($type === 'hub') {
            $this->serveHtmlHub();
            exit;
        }

        $this->serveSitemap($type, $page);
    }

    /**
     * Generate and send the sitemap XML for the given type and page.
     * Sends appropriate headers and exits. Does not return.
     */
    private function serveSitemap(string $type, int $page): void
    {
        $response = $this->resolveSitemapResponse($type, $page);
        $this->sendXml($response['xml'], $response['status']);
        exit;
    }

    /**
     * @return array{status: int, xml: string}
     */
    private function resolveSitemapResponse(string $type, int $page): array
    {
        $xml = $this->resolveSitemapXml($type, $page);
        if ($xml === '') {
            return [
                'status' => 404,
                'xml'    => $this->buildEmptySitemapXml(),
            ];
        }

        return [
            'status' => 200,
            'xml'    => $xml,
        ];
    }

    private function resolveSitemapXml(string $type, int $page): string
    {
        if (! $this->isValidSitemapRequest($type, $page)) {
            return '';
        }

        if ($type === 'index') {
            return $this->getCachedOrGenerate('idx', fn() => $this->buildIndex());
        }

        if ($type === 'recent') {
            return $this->getCachedOrGenerate('recent', fn() => $this->buildRecentSitemap());
        }

        if ($type === 'news') {
            return $this->getCachedOrGenerate('news', fn() => $this->buildNewsSitemap());
        }

        if ($type === 'video') {
            return $this->getCachedOrGenerate("video_p{$page}", fn() => $this->buildVideoSitemap($page));
        }

        if ($type === 'image') {
            return $this->getCachedOrGenerate("image_p{$page}", fn() => $this->buildImageSitemap($page));
        }

        return $this->getCachedOrGenerate("{$type}_p{$page}", fn() => $this->buildSitemap($type, $page));
    }

    private function isValidSitemapRequest(string $type, int $page): bool
    {
        if ($page < 1) {
            return false;
        }

        if ($type === 'index') {
            return $page === 1;
        }

        if ($type === 'news') {
            return $page === 1 && $this->opts->sitemapNewsEnabled();
        }

        if ($type === 'recent') {
            return $page === 1;
        }

        if ($type === 'video') {
            return $this->hasSitemapPage($this->countVideoPosts(), $page);
        }

        if ($type === 'image') {
            return $this->hasSitemapPage($this->countImagePosts(), $page);
        }

        if ($this->isAllowedPostType($type)) {
            return $this->hasSitemapPage($this->countPostType($type), $page);
        }

        if ($this->isAllowedTaxonomy($type)) {
            return $this->hasSitemapPage($this->countTaxonomy($type), $page);
        }

        return false;
    }

    private function isAllowedPostType(string $type): bool
    {
        if (! \in_array($type, $this->opts->sitemapPostTypes(), true)) {
            return false;
        }

        if (! \post_type_exists($type)) {
            return false;
        }

        return $this->isPublicPostType($type);
    }

    private function isAllowedTaxonomy(string $type): bool
    {
        if (! \in_array($type, $this->opts->sitemapTaxonomies(), true)) {
            return false;
        }

        if (! \taxonomy_exists($type)) {
            return false;
        }

        return $this->isPublicTaxonomy($type);
    }

    private function isPublicPostType(string $type): bool
    {
        if (\function_exists('get_post_type_object')) {
            $obj = \get_post_type_object($type);
            if (\is_object($obj) && isset($obj->public) && ! $obj->public) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return string[]
     */
    private function allowedSitemapPostTypes(): array
    {
        return \array_values(\array_filter(
            $this->opts->sitemapPostTypes(),
            fn(string $pt): bool => $this->isPublicPostType($pt)
        ));
    }

    /**
     * @return string[]
     */
    private function allowedSitemapTaxonomies(): array
    {
        return \array_values(\array_filter(
            $this->opts->sitemapTaxonomies(),
            fn(string $tax): bool => $this->isPublicTaxonomy($tax)
        ));
    }

    private function isPublicTaxonomy(string $type): bool
    {
        if (\function_exists('get_taxonomy')) {
            $obj = \get_taxonomy($type);
            if (\is_object($obj) && isset($obj->public) && ! $obj->public) {
                return false;
            }
        }

        return true;
    }

    private function hasSitemapPage(int $count, int $page): bool
    {
        if ($count <= 0) {
            return false;
        }

        return $page <= (int) \ceil($count / self::MAX_URLS);
    }

    private function buildEmptySitemapXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></urlset>';
    }

    // ── URI-based fallback detection ───────────────────────────────

    /**
     * Parse REQUEST_URI to detect sitemap requests when rewrite rules fail.
     *
     * @return array{0: string, 1: int, 2: bool} [type, page, isXsl]
     */
    private function detectFromUri(): array
    {
        $path = \wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($path === null || $path === false) {
            return ['', 1, false];
        }
        $path = \rawurldecode((string) $path);

        // These endpoints exist only at the site's home path (top-level rewrite
        // rules). Do not hijack arbitrary paths such as /foo/sitemap.xml or a
        // sitemap owned by another plugin in a subdirectory.
        $homePath = (string) \wp_parse_url(\home_url('/'), PHP_URL_PATH);
        $homePath = \rtrim($homePath, '/');
        if ($homePath !== '') {
            if (! \str_starts_with($path, $homePath . '/')) {
                return ['', 1, false];
            }
            $path = \substr($path, \strlen($homePath));
        }

        $candidate = \trim($path, '/');
        if ($candidate === '' || \str_contains($candidate, '/')) {
            return ['', 1, false];
        }

        if ($candidate === 'cel-sitemap.xml' || $candidate === 'sitemap.xml') {
            return ['index', 1, false];
        }

        if ($candidate === 'sitemap-recent.xml') {
            return ['recent', 1, false];
        }

        if ($candidate === 'cel-sitemap.xsl') {
            return ['', 1, true];
        }

        if ($candidate === 'cel-sitemap-hub') {
            return ['hub', 1, false];
        }

        if (\preg_match('/^cel-sitemap-([a-z0-9_-]+?)-(\d+)\.xml$/', $candidate, $m)) {
            // Support post types or taxonomies whose slug ends with -{digits} (e.g. product-2024).
            $fullSlug = $m[1] . '-' . $m[2];
            if ($this->isAllowedPostType($fullSlug) || $this->isAllowedTaxonomy($fullSlug)) {
                return [$fullSlug, 1, false];
            }
            return [$m[1], \max(1, (int) $m[2]), false];
        }

        if (\preg_match('/^cel-sitemap-([a-z0-9_-]+?)\.xml$/', $candidate, $m)) {
            return [$m[1], 1, false];
        }

        return ['', 1, false];
    }

    // ── Two-tier cache: file → transient → generate ─────────────────

    /**
     * Try file cache, then transient, then generate and cache both.
     *
     * @param string   $suffix  Cache key suffix (e.g., "idx", "post_p1")
     * @param callable $builder Returns XML string
     */
    private function getCachedOrGenerate(string $suffix, callable $builder, string $ext = 'xml'): string
    {
        $cacheKey = $this->cacheKey($suffix);

        // Tier 1: File cache (zero DB queries)
        $cachedContent = $this->readFileCache($cacheKey, $ext);
        if ($cachedContent !== null) {
            return $cachedContent;
        }

        // Tier 2: Transient (1 DB query, useful when file system is read-only)
        $cached = \get_transient($cacheKey);
        if (\is_string($cached) && $cached !== '') {
            // Backfill file cache
            $this->writeFileCache($cacheKey, $cached, $ext);
            return $cached;
        }

        // Tier 3: Generate
        $content = $builder();
        if ($content === '') {
            return '';
        }

        // Store in both tiers
        \set_transient($cacheKey, $content, $this->cacheTtl);
        $this->writeFileCache($cacheKey, $content, $ext);

        return $content;
    }

    // ── Cache version ───────────────────────────────────────────────

    private function getCacheVersion(): int
    {
        return (int) \get_option(self::CACHE_VERSION_KEY, 1);
    }

    private function cacheKey(string $suffix): string
    {
        $ver = $this->getCacheVersion();
        return "cel_sm_v{$ver}_{$suffix}";
    }

    // ── File cache ──────────────────────────────────────────────────

    /**
     * Return the per-site cache directory path.
     *
     * On multisite, each site gets its own subdirectory to prevent
     * cross-site cache collisions.
     */
    private function getCacheDir(): string
    {
        $blogId = \get_current_blog_id();
        return WP_CONTENT_DIR . '/cache/cel-sitemaps/' . $blogId . '/';
    }

    private function readFileCache(string $key, string $ext = 'xml'): ?string
    {
        $file = $this->getCacheDir() . $key . '.' . $ext;
        if (\is_readable($file) && \filemtime($file) > \time() - $this->cacheTtl) {
            $content = \file_get_contents($file);
            return $content !== false ? $content : null;
        }
        return null;
    }

    private function writeFileCache(string $key, string $content, string $ext = 'xml'): void
    {
        $dir = $this->getCacheDir();
        if (! \wp_mkdir_p($dir)) {
            return; // Read-only filesystem; transient cache is the fallback
        }

        // Add index.php to prevent directory listing
        $indexFile = $dir . 'index.php';
        if (! \file_exists($indexFile)) {
            \file_put_contents($indexFile, "<?php\n// Silence is golden.\n");
        }

        $targetFile = $dir . $key . '.' . $ext;
        $tmpFile    = $dir . $key . '.' . \getmypid() . '.' . \uniqid('', true) . '.tmp';

        // Atomic write via temp file + rename so concurrent readers never observe
        // a half-written sitemap. Fall back to locked write on filesystems where
        // rename-over-existing is unsupported.
        if (\file_put_contents($tmpFile, $content, LOCK_EX) !== false) {
            if (! @\rename($tmpFile, $targetFile)) {
                \file_put_contents($targetFile, $content, LOCK_EX);
                @\unlink($tmpFile);
            }
        }
    }

    private function flushFileCache(): void
    {
        $dir = $this->getCacheDir();
        if (! \is_dir($dir)) {
            return;
        }

        foreach (['*.xml', '*.html'] as $pattern) {
            $files = \glob($dir . $pattern);
            if (! \is_array($files)) {
                continue;
            }
            foreach ($files as $file) {
                if (\is_file($file)) {
                    \unlink($file);
                }
            }
        }
    }

    // ── Index builder ───────────────────────────────────────────────

    /**
     * Build the sitemap index using lightweight counts/existence checks only.
     * Individual segment XMLs are built on demand or by background pre-generation
     * so /sitemap.xml never times out on large sites.
     */
    private function buildIndex(): string
    {
        $entries       = [];
        $latestPostMod = null;
        $getLatestMod  = function () use (&$latestPostMod): string {
            if ($latestPostMod === null) {
                $latestPostMod = $this->lastModifiedAcrossPostTypes();
            }
            return $latestPostMod;
        };

        if ($this->hasRecentPosts(self::RECENT_MAX_AGE_DAYS)) {
            $entries[] = [
                'loc'     => \home_url('/sitemap-recent.xml'),
                'lastmod' => $getLatestMod(),
            ];
        }

        foreach ($this->allowedSitemapPostTypes() as $pt) {
            $count = $this->countPostType($pt);
            if ($count === 0) {
                continue;
            }
            $chunks  = (int) \ceil($count / self::MAX_URLS);
            $lastmod = $this->lastModifiedPostType($pt);
            for ($i = 1; $i <= $chunks; $i++) {
                $slug      = $chunks > 1 ? "{$pt}-{$i}" : $pt;
                $entries[] = [
                    'loc'     => \home_url("/cel-sitemap-{$slug}.xml"),
                    'lastmod' => $lastmod,
                ];
            }
        }

        foreach ($this->allowedSitemapTaxonomies() as $tax) {
            $count = $this->countTaxonomy($tax);
            if ($count === 0) {
                continue;
            }
            $chunks = (int) \ceil($count / self::MAX_URLS);
            for ($i = 1; $i <= $chunks; $i++) {
                $slug      = $chunks > 1 ? "{$tax}-{$i}" : $tax;
                $entries[] = [
                    'loc'     => \home_url("/cel-sitemap-{$slug}.xml"),
                    'lastmod' => '',
                ];
            }
        }

        // News sitemap — only included when explicitly enabled in settings.
        if ($this->opts->sitemapNewsEnabled()) {
            $entries[] = [
                'loc'     => \home_url('/cel-sitemap-news.xml'),
                'lastmod' => '',
            ];
        }

        // Image sitemap (posts with featured images)
        $imageCount = $this->countImagePosts();
        if ($imageCount > 0) {
            $chunks  = (int) \ceil($imageCount / self::MAX_URLS);
            $lastmod = $getLatestMod();
            for ($i = 1; $i <= $chunks; $i++) {
                $slug      = $chunks > 1 ? "image-{$i}" : 'image';
                $entries[] = [
                    'loc'     => \home_url("/cel-sitemap-{$slug}.xml"),
                    'lastmod' => $lastmod,
                ];
            }
        }

        // Video sitemap (posts containing YouTube embeds)
        $videoCount = $this->countVideoPosts();
        if ($videoCount > 0) {
            $chunks  = (int) \ceil($videoCount / self::MAX_URLS);
            $lastmod = $getLatestMod();
            for ($i = 1; $i <= $chunks; $i++) {
                $slug      = $chunks > 1 ? "video-{$i}" : 'video';
                $entries[] = [
                    'loc'     => \home_url("/cel-sitemap-{$slug}.xml"),
                    'lastmod' => $lastmod,
                ];
            }
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<?xml-stylesheet type="text/xsl" href="' . \esc_url(\home_url('/cel-sitemap.xsl')) . '"?>' . "\n";
        $xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($entries as $e) {
            $loc = \esc_url($e['loc'] ?? '');
            if ($loc === '') {
                continue;
            }
            $xml .= "  <sitemap>\n";
            $xml .= '    <loc>' . $loc . "</loc>\n";
            $lastmod = (string) ($e['lastmod'] ?? '');
            if ($lastmod !== '') {
                $xml .= '    <lastmod>' . $this->escXml($lastmod) . "</lastmod>\n";
            }
            $xml .= "  </sitemap>\n";
        }

        $xml .= '</sitemapindex>';
        return $xml;
    }

    // ── Per-type sitemap builder ────────────────────────────────────

    private function buildSitemap(string $type, int $page): string
    {
        $offset = ($page - 1) * self::MAX_URLS;

        if ($this->isAllowedPostType($type)) {
            $urls = $this->getPostTypeUrls($type, self::MAX_URLS, $offset);
        } elseif ($this->isAllowedTaxonomy($type)) {
            $urls = $this->getTaxonomyUrls($type, self::MAX_URLS, $offset);
        } else {
            return '';
        }

        if (empty($urls)) {
            return '';
        }

        $hasImages = false;
        foreach ($urls as $u) {
            if (\is_array($u) && ! empty($u['images'])) {
                $hasImages = true;
                break;
            }
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<?xml-stylesheet type="text/xsl" href="' . \esc_url(\home_url('/cel-sitemap.xsl')) . '"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
        if ($hasImages) {
            $xml .= ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"';
        }
        $xml .= '>' . "\n";

        foreach ($urls as $u) {
            if (! \is_array($u) || empty($u['loc'])) {
                continue;
            }

            $loc = \esc_url($u['loc']);
            if ($loc === '') {
                continue;
            }

            $xml .= "  <url>\n";
            $xml .= '    <loc>' . $loc . "</loc>\n";
            if (! empty($u['lastmod'])) {
                $xml .= '    <lastmod>' . $this->escXml($u['lastmod']) . "</lastmod>\n";
            }

            if (! empty($u['images']) && \is_array($u['images'])) {
                foreach (\array_slice($u['images'], 0, 5) as $img) {
                    if (! \is_array($img) || empty($img['url'])) {
                        continue;
                    }
                    $imgLoc = \esc_url($img['url']);
                    if ($imgLoc === '') {
                        continue;
                    }
                    $xml .= "    <image:image>\n";
                    $xml .= '      <image:loc>' . $imgLoc . "</image:loc>\n";
                    if (! empty($img['title'])) {
                        $xml .= '      <image:title>' . $this->escXml($img['title']) . "</image:title>\n";
                    }
                    $xml .= "    </image:image>\n";
                }
            }

            $xml .= "  </url>\n";
        }

        $xml .= '</urlset>';
        return $xml;
    }

    /**
     * Build a focused sitemap for recently updated content.
     *
     * This gives crawlers a smaller, higher-signal feed of URLs whose
     * discovery or freshness matters most right now.
     */
    private function buildRecentSitemap(): string
    {
        $urls = $this->getRecentEntries(self::RECENT_MAX_URLS, self::RECENT_MAX_AGE_DAYS);
        if (empty($urls)) {
            return '';
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<?xml-stylesheet type="text/xsl" href="' . \esc_url(\home_url('/cel-sitemap.xsl')) . '"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($urls as $u) {
            $loc = \esc_url($u['loc'] ?? '');
            if ($loc === '') {
                continue;
            }

            $xml .= "  <url>\n";
            $xml .= '    <loc>' . $loc . "</loc>\n";
            if (! empty($u['lastmod'])) {
                $xml .= '    <lastmod>' . $this->escXml($u['lastmod']) . "</lastmod>\n";
            }
            $xml .= "  </url>\n";
        }

        $xml .= '</urlset>';
        return $xml;
    }

    // ── Google News sitemap builder ─────────────────────────────────

    /**
     * Build a Google News sitemap.
     *
     * Spec: https://developers.google.com/search/docs/crawling-indexing/sitemaps/news-sitemap
     * - Only articles published within the last 48 hours.
     * - Max 1,000 URLs.
     * - Required: news:publication (name + language), news:publication_date, news:title.
     */
    private function buildNewsSitemap(): string
    {
        $urls = $this->getNewsUrls();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<?xml-stylesheet type="text/xsl" href="' . \esc_url(\home_url('/cel-sitemap.xsl')) . '"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';

        // Only declare news/image namespaces when entries exist.
        // An empty <urlset> with xmlns:news declared but no <news:news> tags
        // causes Google Search Console to report "XML tag not specified".
        if ($urls) {
            $xml .= ' xmlns:news="http://www.google.com/schemas/sitemap-news/0.9"';
            $xml .= ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"';
        }
        $xml .= '>' . "\n";

        $siteName = \get_bloginfo('name');
        $language = $this->formatNewsLanguage((string) \get_locale());

        foreach ($urls as $u) {
            $loc = \esc_url($u['loc'] ?? '');
            if ($loc === '') {
                continue;
            }

            $xml .= "  <url>\n";
            $xml .= '    <loc>' . $loc . "</loc>\n";
            $xml .= "    <news:news>\n";
            $xml .= "      <news:publication>\n";
            $xml .= '        <news:name>' . $this->escXml($siteName) . "</news:name>\n";
            $xml .= '        <news:language>' . $this->escXml($language) . "</news:language>\n";
            $xml .= "      </news:publication>\n";
            $xml .= '      <news:publication_date>' . $this->escXml($u['publication_date']) . "</news:publication_date>\n";
            $xml .= '      <news:title>' . $this->escXml($u['title']) . "</news:title>\n";
            $xml .= "    </news:news>\n";

            if (! empty($u['images']) && \is_array($u['images'])) {
                foreach (\array_slice($u['images'], 0, 1) as $img) {
                    if (! \is_array($img) || empty($img['url'])) {
                        continue;
                    }
                    $imgLoc = \esc_url($img['url']);
                    if ($imgLoc === '') {
                        continue;
                    }
                    $xml .= "    <image:image>\n";
                    $xml .= '      <image:loc>' . $imgLoc . "</image:loc>\n";
                    if (! empty($img['title'])) {
                        $xml .= '      <image:title>' . $this->escXml($img['title']) . "</image:title>\n";
                    }
                    $xml .= "    </image:image>\n";
                }
            }

            $xml .= "  </url>\n";
        }

        $xml .= '</urlset>';
        return $xml;
    }

    // ── Video sitemap builder ───────────────────────────────────────

    /**
     * Build a Video sitemap for posts containing YouTube embeds.
     *
     * Spec: https://developers.google.com/search/docs/appearance/video
     * Required per entry: video:thumbnail_loc, video:title, video:description,
     * and one of video:content_loc or video:player_loc.
     */
    private function buildVideoSitemap(int $page): string
    {
        $urls = $this->getVideoUrls(self::MAX_URLS, ($page - 1) * self::MAX_URLS);
        if (empty($urls)) {
            return '';
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<?xml-stylesheet type="text/xsl" href="' . \esc_url(\home_url('/cel-sitemap.xsl')) . '"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
        $xml .= ' xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">' . "\n";

        foreach ($urls as $u) {
            $loc = \esc_url($u['loc'] ?? '');
            if ($loc === '' || empty($u['videos'])) {
                continue;
            }

            $xml .= "  <url>\n";
            $xml .= '    <loc>' . $loc . "</loc>\n";

            foreach ($u['videos'] as $video) {
                $playerLoc    = \esc_url($video['player_loc'] ?? '');
                $thumbnailLoc = \esc_url($video['thumbnail_loc'] ?? '');
                if ($playerLoc === '' || $thumbnailLoc === '') {
                    continue;
                }
                $xml .= "    <video:video>\n";
                $xml .= '      <video:thumbnail_loc>' . $thumbnailLoc . "</video:thumbnail_loc>\n";
                $xml .= '      <video:title>' . $this->escXml($video['title']) . "</video:title>\n";
                $xml .= '      <video:description>' . $this->escXml($video['description']) . "</video:description>\n";
                $xml .= '      <video:player_loc>' . $playerLoc . "</video:player_loc>\n";
                if (! empty($video['publication_date'])) {
                    $xml .= '      <video:publication_date>' . $this->escXml($video['publication_date']) . "</video:publication_date>\n";
                }
                $xml .= "    </video:video>\n";
            }

            $xml .= "  </url>\n";
        }

        $xml .= '</urlset>';
        return $xml;
    }

    // ── Image sitemap builder ──────────────────────────────────────

    /**
     * Build a dedicated Image sitemap.
     *
     * Lists all posts with featured images across configured post types.
     * Each <url> contains the page URL and its <image:image> entries.
     */
    private function buildImageSitemap(int $page): string
    {
        $urls = $this->getImageUrls(self::MAX_URLS, ($page - 1) * self::MAX_URLS);
        if (empty($urls)) {
            return '';
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<?xml-stylesheet type="text/xsl" href="' . \esc_url(\home_url('/cel-sitemap.xsl')) . '"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
        $xml .= ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

        foreach ($urls as $u) {
            $loc = \esc_url($u['loc'] ?? '');
            if ($loc === '' || empty($u['images'])) {
                continue;
            }

            $xml .= "  <url>\n";
            $xml .= '    <loc>' . $loc . "</loc>\n";

            foreach ($u['images'] as $img) {
                if (! \is_array($img) || empty($img['url'])) {
                    continue;
                }
                $imgLoc = \esc_url($img['url']);
                if ($imgLoc === '') {
                    continue;
                }
                $xml .= "    <image:image>\n";
                $xml .= '      <image:loc>' . $imgLoc . "</image:loc>\n";
                if (! empty($img['title'])) {
                    $xml .= '      <image:title>' . $this->escXml($img['title']) . "</image:title>\n";
                }
                $xml .= "    </image:image>\n";
            }

            $xml .= "  </url>\n";
        }

        $xml .= '</urlset>';
        return $xml;
    }

    // ── Data fetchers ────────────────────────────────────────────────

    /**
     * @return array<int, array{loc: string, lastmod: string, images: array}>
     */
    private function getPostTypeUrls(string $postType, int $limit, int $offset): array
    {
        global $wpdb;

        $ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} noidx
               ON p.ID = noidx.post_id
              AND noidx.meta_key = '_cel_noindex'
              AND noidx.meta_value = '1'
             WHERE p.post_type = %s AND p.post_status = 'publish'
               AND p.post_password = ''
               AND noidx.post_id IS NULL
             ORDER BY p.post_modified_gmt DESC
             LIMIT %d OFFSET %d",
            $postType,
            $limit,
            $offset
        ));

        if (empty($ids)) {
            return [];
        }

        $intIds = \array_map('intval', $ids);

        if (! empty($intIds)) {
            if (\function_exists('_prime_post_caches')) {
                \_prime_post_caches($intIds, false, false);
            }
            \update_postmeta_cache($intIds);
        }

        $thumbnailMap = $this->batchLoadThumbnails($intIds);

        $urls     = [];
        $seenLocs = [];
        foreach ($intIds as $id) {
            if (\get_post_meta($id, '_cel_noindex', true) === '1') {
                continue;
            }

            $post = \get_post($id);
            if (! $post || ! empty($post->post_password)) {
                continue;
            }

            $loc = $this->resolveSitemapPostUrl($post);
            if ($loc === '' || isset($seenLocs[$loc])) {
                continue;
            }
            $seenLocs[$loc] = true;

            $timestamp = \strtotime($post->post_modified_gmt);
            $lastmod   = $this->formatLastmod($timestamp === false ? null : $timestamp);

            $images = [];
            if (isset($thumbnailMap[$id])) {
                $images[] = $thumbnailMap[$id];
            }

            $urls[] = [
                'loc'     => $loc,
                'lastmod' => $lastmod,
                'images'  => $images,
            ];
        }

        return (array) \apply_filters('cel_sitemap_post_urls', $urls, $postType);
    }

    /**
     * @param int[] $postIds
     * @return array<int, array{url: string, title: string}>
     */
    private function batchLoadThumbnails(array $postIds): array
    {
        if (empty($postIds)) {
            return [];
        }

        $thumbIds = [];
        $postToThumb = [];
        foreach ($postIds as $postId) {
            $thumbId = (int) \get_post_meta($postId, '_thumbnail_id', true);
            if ($thumbId > 0) {
                $thumbIds[]            = $thumbId;
                $postToThumb[$postId]  = $thumbId;
            }
        }

        if (empty($thumbIds)) {
            return [];
        }

        $thumbIds = \array_unique($thumbIds);

        if (\function_exists('_prime_post_caches')) {
            \_prime_post_caches($thumbIds, false, false);
        }
        \update_postmeta_cache($thumbIds);

        // Resolve each unique thumbnail URL once, then map back to posts.
        $resolvedUrls = [];
        foreach ($thumbIds as $thumbId) {
            $thumbUrl = \wp_get_attachment_url($thumbId);
            if ($thumbUrl && \filter_var($thumbUrl, FILTER_VALIDATE_URL)) {
                $resolvedUrls[$thumbId] = [
                    'url'   => $thumbUrl,
                    'title' => \get_the_title($thumbId),
                ];
            }
        }

        $map = [];
        foreach ($postToThumb as $postId => $thumbId) {
            if (! isset($resolvedUrls[$thumbId])) {
                continue;
            }
            $entry = $resolvedUrls[$thumbId];
            $map[$postId] = [
                'url'   => $entry['url'],
                'title' => $entry['title'] !== '' ? $entry['title'] : \get_the_title($postId),
            ];
        }

        return $map;
    }

    /**
     * @return array<int, array{loc: string, lastmod: string, images: array}>
     */
    private function getTaxonomyUrls(string $taxonomy, int $limit, int $offset): array
    {
        $terms = \get_terms($this->taxonomyQueryArgs($taxonomy, $limit, $offset));

        if (\is_wp_error($terms) || ! \is_array($terms)) {
            return [];
        }

        $urls     = [];
        $seenLocs = [];
        foreach ($terms as $term) {
            if (\get_term_meta($term->term_id, '_cel_noindex', true) === '1') {
                continue;
            }

            $loc = $this->resolveSitemapTermUrl($term);
            if ($loc === '' || isset($seenLocs[$loc])) {
                continue;
            }
            $seenLocs[$loc] = true;

            $urls[] = [
                'loc'     => $loc,
                'lastmod' => '',
                'images'  => [],
            ];
        }

        return (array) \apply_filters('cel_sitemap_taxonomy_urls', $urls, $taxonomy);
    }

    // ── News data fetcher ──────────────────────────────────────────

    /**
     * @return array<int, array{loc: string, publication_date: string, title: string, images: array}>
     */
    private function getNewsUrls(): array
    {
        global $wpdb;

        $cutoff = \gmdate('Y-m-d H:i:s', \time() - self::NEWS_MAX_AGE_HOURS * 3600);

        $ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = 'post' AND post_status = 'publish'
             AND post_password = ''
             AND post_date_gmt >= %s
             ORDER BY post_date_gmt DESC
             LIMIT %d",
            $cutoff,
            self::NEWS_MAX_URLS
        ));

        // Google News sitemaps only accept articles published within the
        // last 48 hours; do not fall back to stale articles when empty.
        if (empty($ids)) {
            return [];
        }

        $intIds = \array_map('intval', $ids);

        if (\function_exists('_prime_post_caches')) {
            \_prime_post_caches($intIds, false, false);
        }
        \update_postmeta_cache($intIds);

        $thumbnailMap = $this->batchLoadThumbnails($intIds);

        $urls     = [];
        $seenLocs = [];
        foreach ($intIds as $id) {
            if (\get_post_meta($id, '_cel_noindex', true) === '1') {
                continue;
            }

            $post = \get_post($id);
            if (! $post || ! empty($post->post_password)) {
                continue;
            }

            $loc = $this->resolveSitemapPostUrl($post);
            if ($loc === '' || isset($seenLocs[$loc])) {
                continue;
            }
            $seenLocs[$loc] = true;

            $pubTimestamp = \strtotime($post->post_date_gmt);
            $pubDate      = $this->formatLastmod($pubTimestamp === false ? null : $pubTimestamp);

            $images = [];
            if (isset($thumbnailMap[$id])) {
                $images[] = $thumbnailMap[$id];
            }

            $urls[] = [
                'loc'              => $loc,
                'publication_date' => $pubDate,
                'title'            => \get_the_title($post),
                'images'           => $images,
            ];
        }

        return (array) \apply_filters('cel_sitemap_news_urls', $urls);
    }

    // ── Video data fetcher ─────────────────────────────────────────

    /**
     * @return array<int, array{loc: string, videos: array}>
     */
    private function getVideoUrls(int $limit, int $offset): array
    {
        global $wpdb;

        $postTypes = $this->allowedSitemapPostTypes();
        if (empty($postTypes)) {
            return [];
        }

        $placeholders = \implode(',', \array_fill(0, \count($postTypes), '%s'));
        $args         = $postTypes;
        $args[]       = $limit;
        $args[]       = $offset;

        // Find posts containing YouTube embeds via indexed post_type/post_status
        // then filter by content pattern. The LIKE is applied after index narrowing.
        $ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             LEFT JOIN {$wpdb->postmeta} noidx
               ON {$wpdb->posts}.ID = noidx.post_id
              AND noidx.meta_key = '_cel_noindex'
              AND noidx.meta_value = '1'
             WHERE post_type IN ({$placeholders}) AND post_status = 'publish'
             AND post_password = ''
             AND noidx.post_id IS NULL
             AND (
                 post_content LIKE '%%youtube.com/watch%%'
                 OR post_content LIKE '%%youtube.com/embed/%%'
                 OR post_content LIKE '%%youtube.com/shorts/%%'
                 OR post_content LIKE '%%youtube.com/live/%%'
                 OR post_content LIKE '%%youtube.com/v/%%'
                 OR post_content LIKE '%%youtube-nocookie.com/%%'
                 OR post_content LIKE '%%youtu.be/%%'
             )
             ORDER BY post_modified_gmt DESC
             LIMIT %d OFFSET %d",
            ...$args
        ));

        if (empty($ids)) {
            return [];
        }

        $intIds = \array_map('intval', $ids);

        if (\function_exists('_prime_post_caches')) {
            \_prime_post_caches($intIds, false, false);
        }
        \update_postmeta_cache($intIds);

        $urls     = [];
        $seenLocs = [];
        foreach ($intIds as $id) {
            if (\get_post_meta($id, '_cel_noindex', true) === '1') {
                continue;
            }

            $post = \get_post($id);
            if (! $post || ! empty($post->post_password)) {
                continue;
            }

            $loc = $this->resolveSitemapPostUrl($post);
            if ($loc === '' || isset($seenLocs[$loc])) {
                continue;
            }
            $seenLocs[$loc] = true;

            $videoIds = $this->extractYouTubeIds($post->post_content);
            if (empty($videoIds)) {
                continue;
            }

            $pubTimestamp = \strtotime($post->post_date_gmt);
            $pubDate      = $this->formatLastmod($pubTimestamp === false ? null : $pubTimestamp);

            $excerpt = \get_post_meta($id, '_cel_description', true);
            if (! $excerpt || $excerpt === '') {
                $excerpt = \has_excerpt($post)
                    ? \get_the_excerpt($post)
                    : \wp_trim_words(\wp_strip_all_tags($post->post_content), 30);
            }
            if ($excerpt === '') {
                $excerpt = \get_the_title($post);
            }

            $videos = [];
            foreach (\array_slice($videoIds, 0, 5) as $ytId) {
                $videos[] = [
                    'thumbnail_loc'    => "https://img.youtube.com/vi/{$ytId}/hqdefault.jpg",
                    'title'            => \get_the_title($post),
                    'description'      => $excerpt,
                    'player_loc'       => "https://www.youtube.com/embed/{$ytId}",
                    'publication_date' => $pubDate,
                ];
            }

            $urls[] = [
                'loc'    => $loc,
                'videos' => $videos,
            ];
        }

        return (array) \apply_filters('cel_sitemap_video_urls', $urls);
    }

    /**
     * Extract YouTube video IDs from post content.
     *
     * Matches:
     *  - https://www.youtube.com/watch?v=VIDEO_ID
     *  - https://youtu.be/VIDEO_ID
     *  - https://www.youtube.com/embed/VIDEO_ID (and youtube-nocookie.com)
     *  - https://www.youtube.com/shorts/VIDEO_ID
     *  - https://www.youtube.com/live/VIDEO_ID
     *  - https://www.youtube.com/v/VIDEO_ID
     *
     * @return string[] Unique YouTube video IDs.
     */
    private function extractYouTubeIds(string $content): array
    {
        $ids = [];

        if (\preg_match_all(
            '~(?:(?:https?:)?//)?(?:www\.|m\.)?(?:youtube(?:-nocookie)?\.com|youtu\.be)/[^\s"\'<>]+~i',
            $content,
            $urlMatches
        )) {
            foreach ($urlMatches[0] as $rawUrl) {
                $url = \html_entity_decode($rawUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if (\preg_match('~youtu\.be/([a-zA-Z0-9_-]{11})~i', $url, $m)) {
                    $ids[] = $m[1];
                    continue;
                }

                if (\preg_match(
                    '~youtube(?:-nocookie)?\.com/(?:embed|shorts|live|v)/([a-zA-Z0-9_-]{11})~i',
                    $url,
                    $m
                )) {
                    $ids[] = $m[1];
                    continue;
                }

                if (\preg_match('~youtube(?:-nocookie)?\.com/watch\?~i', $url)) {
                    $query = \wp_parse_url($url, PHP_URL_QUERY);
                    if (\is_string($query) && $query !== '') {
                        \parse_str($query, $params);
                        $videoId = isset($params['v']) && \is_string($params['v']) ? $params['v'] : '';
                        if (\preg_match('/^[a-zA-Z0-9_-]{11}$/', $videoId)) {
                            $ids[] = $videoId;
                        }
                    }
                }
            }
        }

        return \array_values(\array_unique($ids));
    }

    // ── Image data fetcher ─────────────────────────────────────────

    /**
     * @return array<int, array{loc: string, images: array}>
     */
    private function getImageUrls(int $limit, int $offset): array
    {
        global $wpdb;

        $postTypes = $this->allowedSitemapPostTypes();
        if (empty($postTypes)) {
            return [];
        }

        $placeholders = \implode(',', \array_fill(0, \count($postTypes), '%s'));
        $args         = $postTypes;
        $args[]       = $limit;
        $args[]       = $offset;

        // Find published posts that have a _thumbnail_id meta (featured image)
        $ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_thumbnail_id'
             LEFT JOIN {$wpdb->postmeta} noidx
               ON p.ID = noidx.post_id
              AND noidx.meta_key = '_cel_noindex'
              AND noidx.meta_value = '1'
             WHERE p.post_type IN ({$placeholders}) AND p.post_status = 'publish'
             AND p.post_password = ''
             AND pm.meta_value > 0
             AND noidx.post_id IS NULL
             ORDER BY p.post_modified_gmt DESC
             LIMIT %d OFFSET %d",
            ...$args
        ));

        if (empty($ids)) {
            return [];
        }

        $intIds = \array_map('intval', $ids);

        if (\function_exists('_prime_post_caches')) {
            \_prime_post_caches($intIds, false, false);
        }
        \update_postmeta_cache($intIds);

        $thumbnailMap = $this->batchLoadThumbnails($intIds);

        $urls     = [];
        $seenLocs = [];
        foreach ($intIds as $id) {
            if (\get_post_meta($id, '_cel_noindex', true) === '1') {
                continue;
            }

            if (! isset($thumbnailMap[$id])) {
                continue;
            }

            $post = \get_post($id);
            if (! $post || ! empty($post->post_password)) {
                continue;
            }

            $loc = $this->resolveSitemapPostUrl($post);
            if ($loc === '' || isset($seenLocs[$loc])) {
                continue;
            }
            $seenLocs[$loc] = true;

            $urls[] = [
                'loc'    => $loc,
                'images' => [$thumbnailMap[$id]],
            ];
        }

        return (array) \apply_filters('cel_sitemap_image_urls', $urls);
    }

    private function countImagePosts(): int
    {
        global $wpdb;

        $postTypes = $this->allowedSitemapPostTypes();
        if (empty($postTypes)) {
            return 0;
        }

        $placeholders = \implode(',', \array_fill(0, \count($postTypes), '%s'));

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_thumbnail_id'
             LEFT JOIN {$wpdb->postmeta} noidx
               ON p.ID = noidx.post_id
              AND noidx.meta_key = '_cel_noindex'
              AND noidx.meta_value = '1'
             WHERE p.post_type IN ({$placeholders}) AND p.post_status = 'publish'
             AND p.post_password = ''
             AND pm.meta_value > 0
             AND noidx.post_id IS NULL",
            ...$postTypes
        ));
    }

    /**
     * @return array<int, array{loc: string, lastmod: string, title: string}>
     */
    private function getRecentEntries(int $limit, int $maxAgeDays): array
    {
        global $wpdb;

        $postTypes = $this->allowedSitemapPostTypes();
        if (empty($postTypes)) {
            return [];
        }

        $placeholders = \implode(',', \array_fill(0, \count($postTypes), '%s'));
        $cutoff       = \gmdate('Y-m-d H:i:s', \time() - ($maxAgeDays * DAY_IN_SECONDS));
        $args         = $postTypes;
        $args[]       = $cutoff;
        $args[]       = $limit;

        $ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} noidx
               ON p.ID = noidx.post_id
              AND noidx.meta_key = '_cel_noindex'
              AND noidx.meta_value = '1'
             WHERE p.post_type IN ({$placeholders}) AND p.post_status = 'publish'
               AND p.post_password = ''
               AND noidx.post_id IS NULL
               AND p.post_modified_gmt >= %s
             ORDER BY p.post_modified_gmt DESC
             LIMIT %d",
            ...$args
        ));

        if (empty($ids)) {
            return [];
        }

        $intIds = \array_map('intval', $ids);

        if (\function_exists('_prime_post_caches')) {
            \_prime_post_caches($intIds, false, false);
        }
        \update_postmeta_cache($intIds);

        $entries  = [];
        $seenLocs = [];
        foreach ($intIds as $id) {
            if (\get_post_meta($id, '_cel_noindex', true) === '1') {
                continue;
            }

            $post = \get_post($id);
            if (! $post || ! empty($post->post_password)) {
                continue;
            }

            $loc = $this->resolveSitemapPostUrl($post);
            if ($loc === '' || isset($seenLocs[$loc])) {
                continue;
            }
            $seenLocs[$loc] = true;

            $timestamp = \strtotime($post->post_modified_gmt ?? '');
            $entries[] = [
                'loc'     => $loc,
                'lastmod' => $this->formatLastmod($timestamp === false ? null : $timestamp),
                'title'   => \get_the_title($post),
            ];
        }

        return $entries;
    }

    // ── Helpers ──────────────────────────────────────────────────────

    /**
     * Render crawlable discovery links only on strong hub pages.
     */
    public function renderDiscoveryLinks(): void
    {
        if (\is_admin()) {
            return;
        }

        if (! (bool) \apply_filters('cel_discovery_footer_links', $this->opts->discoveryFooterLinks())) {
            return;
        }

        if (
            ! \is_front_page()
            && ! \is_home()
            && ! \is_category()
            && ! \is_tag()
            && ! \is_tax()
            && ! \is_post_type_archive()
        ) {
            return;
        }

        echo '<nav class="cel-discovery-links" aria-label="' . \esc_attr(\__('Sitemap links', 'celestial-sitemap')) . '">';
        echo '<a href="' . \esc_url(\home_url('/cel-sitemap-hub/')) . '">' . \esc_html__('HTML Sitemap', 'celestial-sitemap') . '</a>';
        echo ' <span aria-hidden="true">&middot;</span> ';
        echo '<a href="' . \esc_url(\home_url('/sitemap.xml')) . '">' . \esc_html__('XML Sitemap', 'celestial-sitemap') . '</a>';
        echo "</nav>\n";
    }

    private function serveHtmlHub(): void
    {
        $html = $this->getCachedOrGenerate('hub', fn() => $this->buildHtmlHub(), 'html');

        $this->cleanOutputBuffer();
        \status_header(200);
        \header('Content-Type: text/html; charset=UTF-8');
        \header('Cache-Control: public, max-age=900');
        \header('X-Robots-Tag: noindex, follow');
        \header('X-Content-Type-Options: nosniff');

        $etag = '"' . \md5($html) . '"';
        \header('ETag: ' . $etag);

        if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && \trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
            \status_header(304);
            return;
        }

        if (\strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
            return;
        }

        echo $html;
    }

    private function buildHtmlHub(): string
    {
        $lang        = \substr(\get_locale(), 0, 2);
        $recent      = $this->getRecentEntries(self::HUB_RECENT_LIMIT, self::RECENT_MAX_AGE_DAYS);
        $taxonomyMap = $this->getHubTaxonomySections();
        $title       = \__('Sitemap Hub', 'celestial-sitemap');
        $xmlLinks    = [
            \__('Primary XML Sitemap', 'celestial-sitemap') => \home_url('/sitemap.xml'),
        ];

        if ($recent !== []) {
            $xmlLinks[\__('Recent Updates Sitemap', 'celestial-sitemap')] = \home_url('/sitemap-recent.xml');
        }

        $html = '<!DOCTYPE html>' . "\n";
        $html .= '<html lang="' . \esc_attr($lang !== '' ? $lang : 'en') . '">' . "\n";
        $html .= "<head>\n";
        $html .= '  <meta charset="UTF-8" />' . "\n";
        $html .= '  <meta name="viewport" content="width=device-width, initial-scale=1" />' . "\n";
        $html .= '  <meta name="robots" content="noindex,follow" />' . "\n";
        $html .= '  <title>' . \esc_html($title) . "</title>\n";
        $html .= "  <style>\n";
        $html .= "    body{font-family:Georgia,serif;line-height:1.6;margin:0;color:#1f2933;background:#f8fafc;}\n";
        $html .= "    main{max-width:960px;margin:0 auto;padding:2rem 1.25rem 3rem;}\n";
        $html .= "    h1,h2{line-height:1.2;color:#102a43;}\n";
        $html .= "    section{background:#fff;border:1px solid #d9e2ec;border-radius:14px;padding:1.25rem 1.5rem;margin:1rem 0;}\n";
        $html .= "    ul{padding-left:1.25rem;}\n";
        $html .= "    li+li{margin-top:.4rem;}\n";
        $html .= "    a{color:#0b6e4f;}\n";
        $html .= "    p{margin:.5rem 0 0;}\n";
        $html .= "  </style>\n";
        $html .= "</head>\n<body>\n<main>\n";
        $html .= '  <h1>' . \esc_html($title) . "</h1>\n";
        $html .= '  <p>' . \esc_html(\__('This page helps crawlers reach your most important discovery paths without competing for indexation itself.', 'celestial-sitemap')) . "</p>\n";
        $html .= $this->buildHtmlHubSection(\__('XML Sitemaps', 'celestial-sitemap'), $xmlLinks);

        if ($recent !== []) {
            $recentLinks = [];
            foreach ($recent as $entry) {
                $label = $entry['title'] !== '' ? $entry['title'] : $entry['loc'];
                if (isset($recentLinks[$label])) {
                    $label .= ' (' . $entry['loc'] . ')';
                }
                $recentLinks[$label] = $entry['loc'];
            }
            $html .= $this->buildHtmlHubSection(\__('Recently Updated Content', 'celestial-sitemap'), $recentLinks);
        }

        foreach ($taxonomyMap as $label => $links) {
            $html .= $this->buildHtmlHubSection($label, $links);
        }

        $html .= "</main>\n</body>\n</html>";

        return $html;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function getHubTaxonomySections(): array
    {
        $sections = [];

        foreach ($this->allowedSitemapTaxonomies() as $taxonomy) {
            $terms = \get_terms($this->taxonomyQueryArgs($taxonomy, self::HUB_TERM_LIMIT, 0));
            if (\is_wp_error($terms) || ! \is_array($terms) || $terms === []) {
                continue;
            }

            $links = [];
            foreach ($terms as $term) {
                $link = $this->resolveSitemapTermUrl($term);
                if ($link === '') {
                    continue;
                }
                $label = (string) $term->name;
                if (isset($links[$label])) {
                    // Keep duplicate term names addressable instead of overwriting.
                    $label .= ' (' . (int) ($term->term_id ?? 0) . ')';
                }
                $links[$label] = $link;
            }

            if ($links === []) {
                continue;
            }

            $taxonomyObject = \get_taxonomy($taxonomy);
            $label = $taxonomyObject && isset($taxonomyObject->labels->name)
                ? (string) $taxonomyObject->labels->name
                : $taxonomy;

            $sections[$label] = $links;
        }

        return $sections;
    }

    /**
     * @param array<string, string> $links
     */
    private function buildHtmlHubSection(string $title, array $links): string
    {
        if ($links === []) {
            return '';
        }

        $html = "  <section>\n";
        $html .= '    <h2>' . \esc_html($title) . "</h2>\n";
        $html .= "    <ul>\n";

        foreach ($links as $label => $url) {
            $escapedUrl = \esc_url($url);
            if ($escapedUrl === '') {
                continue;
            }

            $html .= '      <li><a href="' . $escapedUrl . '">' . \esc_html($label) . "</a></li>\n";
        }

        $html .= "    </ul>\n";
        $html .= "  </section>\n";

        return $html;
    }

    private function resolveSitemapPostUrl(object $post): string
    {
        $postId    = (int) ($post->ID ?? 0);
        $canonical = $postId > 0 ? (string) \get_post_meta($postId, '_cel_canonical', true) : '';

        if ($canonical !== '') {
            return $this->normalizeDiscoveryUrl($canonical);
        }

        $permalink = \get_permalink($post);
        if (! $permalink) {
            return '';
        }

        return $this->normalizeDiscoveryUrl((string) $permalink);
    }

    private function resolveSitemapTermUrl(object $term): string
    {
        $termId    = (int) ($term->term_id ?? 0);
        $canonical = $termId > 0 ? (string) \get_term_meta($termId, '_cel_canonical', true) : '';

        if ($canonical !== '') {
            return $this->normalizeDiscoveryUrl($canonical);
        }

        $link = \get_term_link($term);
        if (\is_wp_error($link)) {
            return '';
        }

        return $this->normalizeDiscoveryUrl((string) $link);
    }

    private function normalizeDiscoveryUrl(string $url): string
    {
        $url = \trim($url);
        if ($url === '') {
            return '';
        }

        // Reject protocol-relative URLs (//host/path): they cannot be safely
        // prefixed with home_url() without corrupting the host.
        if (\str_starts_with($url, '//')) {
            return '';
        }

        if (\str_starts_with($url, '/')) {
            $url = (string) \home_url($url);
        }

        $url   = \explode('#', $url, 2)[0];
        $parts = \wp_parse_url($url);
        $home  = \wp_parse_url(\home_url('/'));

        if (! \is_array($parts) || ! \is_array($home)) {
            return '';
        }

        $scheme     = \strtolower((string) ($parts['scheme'] ?? ''));
        $homeScheme = \strtolower((string) ($home['scheme'] ?? ''));
        $host       = (string) ($parts['host'] ?? '');
        $homeHost   = (string) ($home['host'] ?? '');

        if ($scheme === '' || $host === '' || $homeHost === '') {
            return '';
        }
        if ($scheme !== 'http' && $scheme !== 'https') {
            return '';
        }
        if ($homeScheme !== '' && $scheme !== $homeScheme) {
            return '';
        }
        if (\strcasecmp($host, $homeHost) !== 0) {
            return '';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }

        $port     = $parts['port'] ?? null;
        $homePort = $home['port'] ?? null;
        $effectivePort     = $port ?? ($scheme === 'https' ? 443 : 80);
        $effectiveHomePort = $homePort ?? ($homeScheme === 'https' ? 443 : 80);
        if ($effectivePort !== $effectiveHomePort) {
            return '';
        }

        return $url;
    }

    private function countPostType(string $pt): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} noidx
               ON p.ID = noidx.post_id
              AND noidx.meta_key = '_cel_noindex'
              AND noidx.meta_value = '1'
             WHERE p.post_type = %s AND p.post_status = 'publish'
               AND p.post_password = ''
               AND noidx.post_id IS NULL",
            $pt
        ));
    }

    private function countTaxonomy(string $tax): int
    {
        $result = \get_terms($this->taxonomyQueryArgs($tax, 0, 0, 'ids'));
        return \is_wp_error($result) || ! \is_array($result) ? 0 : \count($result);
    }

    private function countVideoPosts(): int
    {
        global $wpdb;

        $postTypes = $this->allowedSitemapPostTypes();
        if (empty($postTypes)) {
            return 0;
        }

        $placeholders = \implode(',', \array_fill(0, \count($postTypes), '%s'));

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts}
             LEFT JOIN {$wpdb->postmeta} noidx
               ON {$wpdb->posts}.ID = noidx.post_id
              AND noidx.meta_key = '_cel_noindex'
              AND noidx.meta_value = '1'
             WHERE post_type IN ({$placeholders}) AND post_status = 'publish'
             AND post_password = ''
             AND noidx.post_id IS NULL
             AND (
                 post_content LIKE '%%youtube.com/watch%%'
                 OR post_content LIKE '%%youtube.com/embed/%%'
                 OR post_content LIKE '%%youtube.com/shorts/%%'
                 OR post_content LIKE '%%youtube.com/live/%%'
                 OR post_content LIKE '%%youtube.com/v/%%'
                 OR post_content LIKE '%%youtube-nocookie.com/%%'
                 OR post_content LIKE '%%youtu.be/%%'
             )",
            ...$postTypes
        ));
    }

    private function hasRecentPosts(int $maxAgeDays): bool
    {
        global $wpdb;

        $postTypes = $this->allowedSitemapPostTypes();
        if (empty($postTypes)) {
            return false;
        }

        $placeholders = \implode(',', \array_fill(0, \count($postTypes), '%s'));
        $cutoff       = \gmdate('Y-m-d H:i:s', \time() - ($maxAgeDays * DAY_IN_SECONDS));
        $args         = $postTypes;
        $args[]       = $cutoff;
        $args[]       = 1;

        $ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} noidx
               ON p.ID = noidx.post_id
              AND noidx.meta_key = '_cel_noindex'
              AND noidx.meta_value = '1'
             WHERE p.post_type IN ({$placeholders}) AND p.post_status = 'publish'
               AND p.post_password = ''
               AND noidx.post_id IS NULL
               AND p.post_modified_gmt >= %s
             ORDER BY p.post_modified_gmt DESC
             LIMIT %d",
            ...$args
        ));

        return $ids !== [];
    }

    /**
     * Format WordPress locale into a Google News sitemap language code.
     * Google News expects ISO 639-1 except zh-cn / zh-tw for Chinese.
     */
    private function formatNewsLanguage(string $locale): string
    {
        $normalized = \strtolower(\str_replace('-', '_', \trim($locale)));
        if ($normalized === 'zh_cn' || $normalized === 'zh_sg') {
            return 'zh-cn';
        }
        if ($normalized === 'zh_tw' || $normalized === 'zh_hk' || $normalized === 'zh_mo') {
            return 'zh-tw';
        }

        $lang = \substr($normalized, 0, 2);
        return $lang !== '' ? $lang : 'en';
    }

    private function lastModifiedAcrossPostTypes(): string
    {
        global $wpdb;

        $postTypes = $this->allowedSitemapPostTypes();
        if (empty($postTypes)) {
            return '';
        }

        $placeholders = \implode(',', \array_fill(0, \count($postTypes), '%s'));
        $ts = $wpdb->get_var($wpdb->prepare(
            "SELECT p.post_modified_gmt FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} noidx
               ON p.ID = noidx.post_id
              AND noidx.meta_key = '_cel_noindex'
              AND noidx.meta_value = '1'
             WHERE p.post_type IN ({$placeholders}) AND p.post_status = 'publish'
               AND p.post_password = ''
               AND noidx.post_id IS NULL
             ORDER BY p.post_modified_gmt DESC LIMIT 1",
            ...$postTypes
        ));
        $timestamp = $ts ? \strtotime((string) $ts) : false;
        return $this->formatLastmod($timestamp === false ? null : $timestamp);
    }

    private function lastModifiedPostType(string $pt): string
    {
        global $wpdb;
        $ts = $wpdb->get_var($wpdb->prepare(
            "SELECT p.post_modified_gmt FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} noidx
               ON p.ID = noidx.post_id
              AND noidx.meta_key = '_cel_noindex'
              AND noidx.meta_value = '1'
             WHERE p.post_type = %s AND p.post_status = 'publish'
               AND p.post_password = ''
               AND noidx.post_id IS NULL
             ORDER BY p.post_modified_gmt DESC LIMIT 1",
            $pt
        ));
        $timestamp = $ts ? \strtotime($ts) : false;
        return $this->formatLastmod($timestamp === false ? null : $timestamp);
    }

    private function formatLastmod(?int $timestamp): string
    {
        // Unknown timestamps should be omitted rather than reported as "now".
        return $timestamp === null ? '' : \wp_date('c', $timestamp);
    }

    /**
     * @return array<string, mixed>
     */
    private function taxonomyQueryArgs(string $taxonomy, int $number = 0, int $offset = 0, string $fields = 'all'): array
    {
        return [
            'taxonomy'   => $taxonomy,
            'hide_empty' => true,
            'number'     => $number,
            'offset'     => $offset,
            'fields'     => $fields,
            'meta_query' => [
                'relation' => 'OR',
                [
                    'key'     => '_cel_noindex',
                    'compare' => 'NOT EXISTS',
                ],
                [
                    'key'     => '_cel_noindex',
                    'value'   => '1',
                    'compare' => '!=',
                ],
            ],
        ];
    }

    // ── Cache invalidation + pre-generation ─────────────────────────

    public function invalidateOnSave(int|string $postId, mixed $post = null): void
    {
        $postId = (int) $postId;
        if ($postId <= 0 || ! \is_object($post)) {
            return;
        }
        if (\wp_is_post_revision($postId) || \wp_is_post_autosave($postId)) {
            return;
        }
        if (! \in_array((string) ($post->post_status ?? ''), ['publish', 'trash'], true)) {
            return;
        }
        $this->invalidateOnce();
    }

    /**
     * Invalidate when a post enters or leaves the published state, including
     * scheduled posts published via wp_publish_post() where save_post may not
     * fire with the final status.
     */
    public function invalidateOnTransition(string $newStatus, string $oldStatus, mixed $post): void
    {
        if (! \is_object($post) || ! isset($post->ID)) {
            return;
        }

        $postId = (int) $post->ID;
        if (\wp_is_post_revision($postId) || \wp_is_post_autosave($postId)) {
            return;
        }
        if ($newStatus === $oldStatus) {
            return;
        }
        if ($newStatus !== 'publish' && $oldStatus !== 'publish') {
            return;
        }

        $this->invalidateOnce();
    }

    /**
     * Invalidate when the SEO meta that affects sitemap output changes.
     *
     * Shared by term-meta and post-meta hooks (same 3-argument signature).
     *
     * @param mixed $metaId   Meta ID (or array of IDs on delete).
     * @param mixed $objectId Object ID (unused; hook signature compatibility).
     * @param mixed $metaKey  Meta key.
     */
    public function invalidateOnTermMeta(mixed $metaId, mixed $objectId, mixed $metaKey): void
    {
        $key = (string) $metaKey;
        if ($key !== '_cel_noindex' && $key !== '_cel_canonical') {
            return;
        }

        $this->invalidateOnce();
    }

    /**
     * Coalesce repeated hook-triggered invalidations within the same PHP request.
     */
    public function invalidateOnce(): void
    {
        if ($this->invalidatedThisRequest) {
            return;
        }

        $this->invalidatedThisRequest = true;
        $this->invalidateAll();
    }

    /**
     * Invalidate all sitemap caches and schedule background pre-generation.
     *
     * 1. Increments version counter (invalidates object-cache transient keys).
     * 2. Purges stale DB sitemap transients to prevent wp_options bloat.
     * 3. Flushes file cache (.xml and .html).
     * 4. Schedules a debounced cron event for background pre-generation.
     */
    public function invalidateAll(): void
    {
        $current = (int) \get_option(self::CACHE_VERSION_KEY, 1);
        \update_option(self::CACHE_VERSION_KEY, $current + 1, true);

        global $wpdb;
        if (\is_object($wpdb) && isset($wpdb->options)) {
            $wpdb->query(
                "DELETE FROM {$wpdb->options}
                 WHERE option_name LIKE '\\_transient\\_cel\\_sm\\_v%'
                    OR option_name LIKE '\\_transient\\_timeout\\_cel\\_sm\\_v%'"
            );
        }

        $this->flushFileCache();

        // Schedule background pre-generation (debounced)
        if (! \wp_next_scheduled('cel_pregenerate_sitemaps')) {
            \wp_schedule_single_event(\time() + self::PREGENERATE_DELAY, 'cel_pregenerate_sitemaps');
        }
    }

    /**
     * Pre-generate all sitemaps in the background (cron callback).
     * Builds and caches every sitemap segment so frontend requests are instant.
     */
    public function pregenerateSitemaps(): void
    {
        // Generate index
        $this->getCachedOrGenerate('idx', fn() => $this->buildIndex());

        // Generate each post type sitemap
        foreach ($this->allowedSitemapPostTypes() as $pt) {
            $count = $this->countPostType($pt);
            if ($count === 0) {
                continue;
            }
            $chunks = (int) \ceil($count / self::MAX_URLS);
            for ($i = 1; $i <= $chunks; $i++) {
                $this->getCachedOrGenerate("{$pt}_p{$i}", fn() => $this->buildSitemap($pt, $i));
            }
        }

        // Generate each taxonomy sitemap
        foreach ($this->allowedSitemapTaxonomies() as $tax) {
            $count = $this->countTaxonomy($tax);
            if ($count === 0) {
                continue;
            }
            $chunks = (int) \ceil($count / self::MAX_URLS);
            for ($i = 1; $i <= $chunks; $i++) {
                $this->getCachedOrGenerate("{$tax}_p{$i}", fn() => $this->buildSitemap($tax, $i));
            }
        }

        // Generate the focused recent-updates sitemap when it has entries.
        $this->getCachedOrGenerate('recent', fn() => $this->buildRecentSitemap());

        // Generate news sitemap only when explicitly enabled
        if ($this->opts->sitemapNewsEnabled()) {
            $this->getCachedOrGenerate('news', fn() => $this->buildNewsSitemap());
        }

        // Warm HTML sitemap hub cache
        $this->getCachedOrGenerate('hub', fn() => $this->buildHtmlHub(), 'html');

        // Generate image sitemap
        $imageCount = $this->countImagePosts();
        if ($imageCount > 0) {
            $chunks = (int) \ceil($imageCount / self::MAX_URLS);
            for ($i = 1; $i <= $chunks; $i++) {
                $this->getCachedOrGenerate("image_p{$i}", fn() => $this->buildImageSitemap($i));
            }
        }

        // Generate video sitemap
        $videoCount = $this->countVideoPosts();
        if ($videoCount > 0) {
            $chunks = (int) \ceil($videoCount / self::MAX_URLS);
            for ($i = 1; $i <= $chunks; $i++) {
                $this->getCachedOrGenerate("video_p{$i}", fn() => $this->buildVideoSitemap($i));
            }
        }
    }

    // ── XSL ──────────────────────────────────────────────────────────

    private function serveXsl(): void
    {
        $this->cleanOutputBuffer();
        \status_header(200);
        \header('Content-Type: text/xsl; charset=UTF-8');
        \header('Cache-Control: public, max-age=86400');
        \header('X-Robots-Tag: noindex');
        require CEL_DIR . 'templates/sitemap-xsl.php';
    }

    // ── XML escaping ────────────────────────────────────────────────

    /**
     * Escape a string for safe XML output.
     *
     * Uses esc_xml() (WP 5.5+) which strips illegal XML 1.0 characters
     * (control chars \x00-\x08, \x0B, \x0C, \x0E-\x1F). Falls back to
     * manual stripping + esc_html() on older installs.
     */
    private function escXml(string $value): string
    {
        if (\function_exists('esc_xml')) {
            return \esc_xml($value);
        }

        // Strip characters illegal in XML 1.0
        $value = \preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';
        return \esc_html($value);
    }

    // ── XML output ───────────────────────────────────────────────────

    private function sendXml(string $xml, int $status = 200): void
    {
        $this->cleanOutputBuffer();

        \status_header($status);
        \header('Content-Type: application/xml; charset=UTF-8');
        if ($status === 200) {
            \header('Cache-Control: public, max-age=3600');
        } else {
            \header('Cache-Control: no-cache, no-store, must-revalidate');
        }
        \header('X-Robots-Tag: noindex');
        \header('X-Content-Type-Options: nosniff');

        if ($status === 200) {
            $etag = '"' . \md5($xml) . '"';
            \header('ETag: ' . $etag);

            if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && \trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
                \status_header(304);
                return;
            }
        }

        if (\strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
            return;
        }

        echo $xml;
    }

    /**
     * Discard any output generated before the sitemap handler.
     *
     * Stray output from plugins, themes, or PHP notices would corrupt
     * the XML response and cause browsers to render it as invisible HTML.
     */
    private function cleanOutputBuffer(): void
    {
        if (\headers_sent()) {
            return;
        }

        // Guard against handlers that refuse/are unable to end a buffer.
        $attempts = \ob_get_level();
        while ($attempts > 0 && \ob_get_level() > 0) {
            if (! @\ob_end_clean()) {
                break;
            }
            $attempts--;
        }
    }
}
