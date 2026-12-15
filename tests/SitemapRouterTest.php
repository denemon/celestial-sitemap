<?php

declare(strict_types=1);

require_once __DIR__ . '/TestCase.php';

use CelestialSitemap\Core\Options;
use CelestialSitemap\Sitemap\SitemapRouter;

final class SitemapRouterTest extends CelestialSitemap_TestCase
{
    private Options $options;
    private SitemapRouter $router;

    protected function set_up(): void
    {
        parent::set_up();

        $this->options = new Options();
        $this->options->set('cel_sitemap_post_types', []);
        $this->options->set('cel_sitemap_taxonomies', ['category']);

        $this->router = new SitemapRouter($this->options);
    }

    public function test_build_index_lists_all_taxonomy_pages_when_term_count_exceeds_max_urls(): void
    {
        $this->seedTaxonomy('category', 5001);

        $xml = $this->invokePrivateMethod($this->router, 'buildIndex');

        $this->assertStringContainsString('https://example.org/cel-sitemap-category-1.xml', $xml);
        $this->assertStringContainsString('https://example.org/cel-sitemap-category-2.xml', $xml);
        $this->assertStringContainsString('https://example.org/cel-sitemap-category-3.xml', $xml);
        $this->assertStringNotContainsString('https://example.org/cel-sitemap-category.xml', $xml);
    }

    public function test_pregenerate_sitemaps_warms_every_taxonomy_page(): void
    {
        $this->seedTaxonomy('category', 5001);

        $this->router->pregenerateSitemaps();

        $page1 = get_transient('cel_sm_v1_category_p1');
        $page2 = get_transient('cel_sm_v1_category_p2');
        $page3 = get_transient('cel_sm_v1_category_p3');

        $this->assertIsString($page1);
        $this->assertIsString($page2);
        $this->assertIsString($page3);

        $this->assertStringContainsString('https://example.org/term-1/', $page1);
        $this->assertStringContainsString('https://example.org/term-2501/', $page2);
        $this->assertStringContainsString('https://example.org/term-5001/', $page3);
    }

    public function test_build_index_omits_filtered_empty_taxonomy_pages(): void
    {
        $this->seedTaxonomy('category', 2501);
        $GLOBALS['cel_test_term_meta'][2501]['_cel_noindex'] = '1';

        $xml = $this->invokePrivateMethod($this->router, 'buildIndex');

        $this->assertStringContainsString('https://example.org/cel-sitemap-category.xml', $xml);
        $this->assertStringNotContainsString('https://example.org/cel-sitemap-category-2.xml', $xml);
    }

    public function test_pregenerate_sitemaps_skips_filtered_empty_taxonomy_pages(): void
    {
        $this->seedTaxonomy('category', 2501);
        $GLOBALS['cel_test_term_meta'][2501]['_cel_noindex'] = '1';

        $this->router->pregenerateSitemaps();

        $this->assertIsString(get_transient('cel_sm_v1_category_p1'));
        $this->assertFalse(get_transient('cel_sm_v1_category_p2'));
    }

    public function test_get_news_urls_returns_empty_when_news_window_is_empty(): void
    {
        $oldDate = gmdate('Y-m-d H:i:s', time() - (72 * HOUR_IN_SECONDS));

        $GLOBALS['cel_test_posts'][101] = (object) [
            'ID'             => 101,
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'post_date_gmt'  => $oldDate,
            'post_title'     => 'Old News',
            'permalink'      => 'https://example.org/old-news/',
        ];

        // Google News sitemaps only accept articles from the last 48 hours.
        $urls = $this->invokePrivateMethod($this->router, 'getNewsUrls');

        $this->assertSame([], $urls);
    }

    public function test_get_news_urls_prefers_same_site_canonical_url(): void
    {
        $recentDate = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);

        $GLOBALS['cel_test_posts'][101] = (object) [
            'ID'            => 101,
            'post_type'     => 'post',
            'post_status'   => 'publish',
            'post_date_gmt' => $recentDate,
            'post_title'    => 'Fresh News',
            'permalink'     => 'https://example.org/fresh-news/',
        ];
        $GLOBALS['cel_test_post_meta'][101]['_cel_canonical'] = 'https://example.org/canonical-news/';

        $urls = $this->invokePrivateMethod($this->router, 'getNewsUrls');

        $this->assertCount(1, $urls);
        $this->assertSame('https://example.org/canonical-news/', $urls[0]['loc']);
    }

    public function test_get_news_urls_returns_empty_when_no_published_posts_exist(): void
    {
        $urls = $this->invokePrivateMethod($this->router, 'getNewsUrls');

        $this->assertSame([], $urls);
    }

    public function test_build_post_sitemap_prefers_same_site_canonical_and_skips_external_canonical_urls(): void
    {
        $this->options->set('cel_sitemap_post_types', ['post']);
        $GLOBALS['cel_test_registered_post_types'] = ['post'];

        $modified = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);

        $GLOBALS['cel_test_posts'][101] = (object) [
            'ID'                => 101,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_modified_gmt' => $modified,
            'post_title'        => 'Canonical Post',
            'permalink'         => 'https://example.org/original-post/',
        ];
        $GLOBALS['cel_test_post_meta'][101]['_cel_canonical'] = 'https://example.org/canonical-post/';

        $GLOBALS['cel_test_posts'][102] = (object) [
            'ID'                => 102,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_modified_gmt' => $modified,
            'post_title'        => 'External Canonical Post',
            'permalink'         => 'https://example.org/external-source/',
        ];
        $GLOBALS['cel_test_post_meta'][102]['_cel_canonical'] = 'https://external.example.net/shared-post/';

        $xml = $this->invokePrivateMethod($this->router, 'buildSitemap', ['post', 1]);

        $this->assertStringContainsString('https://example.org/canonical-post/', $xml);
        $this->assertStringNotContainsString('https://example.org/original-post/', $xml);
        $this->assertStringNotContainsString('https://example.org/external-source/', $xml);
        $this->assertStringNotContainsString('https://external.example.net/shared-post/', $xml);
    }

    public function test_resolve_sitemap_response_returns_404_for_unknown_types(): void
    {
        $response = $this->invokePrivateMethod($this->router, 'resolveSitemapResponse', ['unknown-type', 1]);

        $this->assertSame(404, $response['status']);
        $this->assertStringContainsString('<urlset', $response['xml']);
    }

    public function test_resolve_sitemap_response_returns_404_for_out_of_range_taxonomy_pages(): void
    {
        $this->seedTaxonomy('category', 1);

        $response = $this->invokePrivateMethod($this->router, 'resolveSitemapResponse', ['category', 2]);

        $this->assertSame(404, $response['status']);
        $this->assertStringContainsString('<urlset', $response['xml']);
    }

    public function test_resolve_sitemap_response_rejects_unconfigured_or_non_public_types(): void
    {
        $this->options->set('cel_sitemap_post_types', ['post', 'internal_secret']);
        $this->options->set('cel_sitemap_taxonomies', ['category', 'private_tax']);

        $GLOBALS['cel_test_registered_post_types'] = ['post', 'page', 'internal_secret', 'nav_menu_item'];
        $GLOBALS['cel_test_post_type_objects']['internal_secret'] = (object) [
            'name'   => 'internal_secret',
            'public' => false,
            'labels' => (object) ['name' => 'Internal Secret'],
        ];
        $GLOBALS['cel_test_post_type_objects']['nav_menu_item'] = (object) [
            'name'   => 'nav_menu_item',
            'public' => false,
            'labels' => (object) ['name' => 'Menu Items'],
        ];

        $this->seedTaxonomy('category', 1);
        $this->seedTaxonomy('post_tag', 1);
        $this->seedTaxonomy('private_tax', 1);
        $GLOBALS['cel_test_taxonomies']['private_tax'] = (object) [
            'name'   => 'private_tax',
            'public' => false,
            'labels' => (object) ['name' => 'Private Tax'],
        ];

        $modified = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);
        $GLOBALS['cel_test_posts'][201] = (object) [
            'ID'                => 201,
            'post_type'         => 'page',
            'post_status'       => 'publish',
            'post_modified_gmt' => $modified,
            'post_title'        => 'Disabled Page',
            'permalink'         => 'https://example.org/disabled-page/',
        ];
        $GLOBALS['cel_test_posts'][202] = (object) [
            'ID'                => 202,
            'post_type'         => 'internal_secret',
            'post_status'       => 'publish',
            'post_modified_gmt' => $modified,
            'post_title'        => 'Internal Secret',
            'permalink'         => 'https://example.org/internal-secret/',
        ];
        $GLOBALS['cel_test_posts'][203] = (object) [
            'ID'                => 203,
            'post_type'         => 'nav_menu_item',
            'post_status'       => 'publish',
            'post_modified_gmt' => $modified,
            'post_title'        => 'Nav Item',
            'permalink'         => 'https://example.org/nav-item/',
        ];

        // Excluded public post type must return 404.
        $pageRes = $this->invokePrivateMethod($this->router, 'resolveSitemapResponse', ['page', 1]);
        $this->assertSame(404, $pageRes['status']);

        // Non-public CPTs must return 404 even if present in options.
        $secretRes = $this->invokePrivateMethod($this->router, 'resolveSitemapResponse', ['internal_secret', 1]);
        $this->assertSame(404, $secretRes['status']);

        $navRes = $this->invokePrivateMethod($this->router, 'resolveSitemapResponse', ['nav_menu_item', 1]);
        $this->assertSame(404, $navRes['status']);

        // Excluded public taxonomy and non-public taxonomy must return 404.
        $tagRes = $this->invokePrivateMethod($this->router, 'resolveSitemapResponse', ['post_tag', 1]);
        $this->assertSame(404, $tagRes['status']);

        $privTaxRes = $this->invokePrivateMethod($this->router, 'resolveSitemapResponse', ['private_tax', 1]);
        $this->assertSame(404, $privTaxRes['status']);

        // Allowed public taxonomy still returns 200.
        $catRes = $this->invokePrivateMethod($this->router, 'resolveSitemapResponse', ['category', 1]);
        $this->assertSame(200, $catRes['status']);
    }

    public function test_password_protected_posts_are_excluded_from_all_sitemaps_and_hub(): void
    {
        $this->options->set('cel_sitemap_post_types', ['post']);
        $GLOBALS['cel_test_registered_post_types'] = ['post'];

        $recent = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);

        $GLOBALS['cel_test_posts'][301] = (object) [
            'ID'                => 301,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_password'     => '',
            'post_date_gmt'     => $recent,
            'post_modified_gmt' => $recent,
            'post_title'        => 'Public Post',
            'post_content'      => 'Watch https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'permalink'         => 'https://example.org/public-post/',
        ];
        $GLOBALS['cel_test_post_meta'][301]['_thumbnail_id'] = 901;
        $GLOBALS['cel_test_post_meta'][901]['_attachment_url'] = 'https://example.org/uploads/public.jpg';

        $GLOBALS['cel_test_posts'][302] = (object) [
            'ID'                => 302,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_password'     => 'top-secret',
            'post_date_gmt'     => $recent,
            'post_modified_gmt' => $recent,
            'post_title'        => 'Protected Post',
            'post_content'      => 'Confidential body with https://www.youtube.com/watch?v=abc123XYZ00',
            'permalink'         => 'https://example.org/protected-post/',
        ];
        $GLOBALS['cel_test_post_meta'][302]['_thumbnail_id'] = 902;
        $GLOBALS['cel_test_post_meta'][902]['_attachment_url'] = 'https://example.org/uploads/secret.jpg';

        $postXml = $this->invokePrivateMethod($this->router, 'buildSitemap', ['post', 1]);
        $this->assertStringContainsString('https://example.org/public-post/', $postXml);
        $this->assertStringNotContainsString('https://example.org/protected-post/', $postXml);

        $newsXml = $this->invokePrivateMethod($this->router, 'buildNewsSitemap');
        $this->assertStringContainsString('https://example.org/public-post/', $newsXml);
        $this->assertStringNotContainsString('https://example.org/protected-post/', $newsXml);

        $recentXml = $this->invokePrivateMethod($this->router, 'buildRecentSitemap');
        $this->assertStringContainsString('https://example.org/public-post/', $recentXml);
        $this->assertStringNotContainsString('https://example.org/protected-post/', $recentXml);

        $videoXml = $this->invokePrivateMethod($this->router, 'buildVideoSitemap', [1]);
        $this->assertStringContainsString('dQw4w9WgXcQ', $videoXml);
        $this->assertStringNotContainsString('abc123XYZ00', $videoXml);
        $this->assertStringNotContainsString('Confidential body', $videoXml);

        $imageXml = $this->invokePrivateMethod($this->router, 'buildImageSitemap', [1]);
        $this->assertStringContainsString('https://example.org/uploads/public.jpg', $imageXml);
        $this->assertStringNotContainsString('https://example.org/uploads/secret.jpg', $imageXml);

        $hubHtml = $this->invokePrivateMethod($this->router, 'buildHtmlHub');
        $this->assertStringContainsString('https://example.org/public-post/', $hubHtml);
        $this->assertStringNotContainsString('https://example.org/protected-post/', $hubHtml);
    }

    public function test_detect_from_uri_supports_standard_aliases_and_html_hub(): void
    {
        $_SERVER['REQUEST_URI'] = '/sitemap.xml';
        $this->assertSame(['index', 1, false], $this->invokePrivateMethod($this->router, 'detectFromUri'));

        $_SERVER['REQUEST_URI'] = '/sitemap-recent.xml';
        $this->assertSame(['recent', 1, false], $this->invokePrivateMethod($this->router, 'detectFromUri'));

        $_SERVER['REQUEST_URI'] = '/cel-sitemap-hub/';
        $this->assertSame(['hub', 1, false], $this->invokePrivateMethod($this->router, 'detectFromUri'));
    }

    public function test_build_recent_sitemap_only_lists_recent_indexable_urls(): void
    {
        $this->options->set('cel_sitemap_post_types', ['post', 'page']);

        $recent = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
        $old    = gmdate('Y-m-d H:i:s', time() - (30 * DAY_IN_SECONDS));

        $GLOBALS['cel_test_posts'][101] = (object) [
            'ID'                => 101,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_modified_gmt' => $recent,
            'post_title'        => 'Fresh Post',
            'permalink'         => 'https://example.org/fresh-post/',
        ];
        $GLOBALS['cel_test_posts'][102] = (object) [
            'ID'                => 102,
            'post_type'         => 'page',
            'post_status'       => 'publish',
            'post_modified_gmt' => $recent,
            'post_title'        => 'Fresh Page',
            'permalink'         => 'https://example.org/fresh-page/',
        ];
        $GLOBALS['cel_test_posts'][103] = (object) [
            'ID'                => 103,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_modified_gmt' => $old,
            'post_title'        => 'Old Post',
            'permalink'         => 'https://example.org/old-post/',
        ];
        $GLOBALS['cel_test_posts'][104] = (object) [
            'ID'                => 104,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_modified_gmt' => $recent,
            'post_title'        => 'Noindex Post',
            'permalink'         => 'https://example.org/noindex-post/',
        ];
        $GLOBALS['cel_test_post_meta'][104]['_cel_noindex'] = '1';

        $xml = $this->invokePrivateMethod($this->router, 'buildRecentSitemap');

        $this->assertStringContainsString('https://example.org/fresh-post/', $xml);
        $this->assertStringContainsString('https://example.org/fresh-page/', $xml);
        $this->assertStringNotContainsString('https://example.org/old-post/', $xml);
        $this->assertStringNotContainsString('https://example.org/noindex-post/', $xml);
    }

    public function test_build_index_lists_recent_sitemap_when_recent_entries_exist(): void
    {
        $this->options->set('cel_sitemap_post_types', ['post']);

        $GLOBALS['cel_test_posts'][101] = (object) [
            'ID'                => 101,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_modified_gmt' => gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS),
            'post_title'        => 'Fresh Post',
            'permalink'         => 'https://example.org/fresh-post/',
        ];

        $xml = $this->invokePrivateMethod($this->router, 'buildIndex');

        $this->assertStringContainsString('https://example.org/sitemap-recent.xml', $xml);
    }

    public function test_build_html_hub_uses_canonical_recent_and_taxonomy_links(): void
    {
        $this->options->set('cel_sitemap_post_types', ['post']);
        $this->seedTaxonomy('category', 2);

        $GLOBALS['cel_test_taxonomies']['category'] = (object) [
            'name'   => 'category',
            'labels' => (object) ['name' => 'Categories'],
        ];

        $GLOBALS['cel_test_posts'][101] = (object) [
            'ID'                => 101,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_modified_gmt' => gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS),
            'post_title'        => 'Fresh Post',
            'permalink'         => 'https://example.org/fresh-post/',
        ];
        $GLOBALS['cel_test_post_meta'][101]['_cel_canonical'] = 'https://example.org/canonical-post/';
        $GLOBALS['cel_test_term_meta'][1]['_cel_canonical'] = 'https://example.org/canonical-category/';
        $GLOBALS['cel_test_term_meta'][2]['_cel_canonical'] = 'https://external.example.net/shared-category/';

        $html = $this->invokePrivateMethod($this->router, 'buildHtmlHub');

        $this->assertStringContainsString('https://example.org/sitemap.xml', $html);
        $this->assertStringContainsString('https://example.org/sitemap-recent.xml', $html);
        $this->assertStringContainsString('https://example.org/canonical-post/', $html);
        $this->assertStringContainsString('https://example.org/canonical-category/', $html);
        $this->assertStringNotContainsString('https://example.org/fresh-post/', $html);
        $this->assertStringNotContainsString('https://example.org/term-1/', $html);
        $this->assertStringNotContainsString('https://example.org/term-2/', $html);
        $this->assertStringNotContainsString('https://external.example.net/shared-category/', $html);
        $this->assertStringContainsString('Categories', $html);
    }

    public function test_format_lastmod_emits_site_timezone_offset_for_given_timestamp(): void
    {
        $GLOBALS['cel_test_timezone'] = 'Asia/Tokyo';

        // 2026-04-01 09:00:00 JST = 2026-04-01 00:00:00 UTC
        $timestamp = \gmmktime(0, 0, 0, 4, 1, 2026);

        $lastmod = $this->invokePrivateMethod($this->router, 'formatLastmod', [$timestamp]);

        $this->assertIsString($lastmod);
        $this->assertSame('2026-04-01T09:00:00+09:00', $lastmod);
    }

    public function test_format_lastmod_is_omitted_when_timestamp_is_null(): void
    {
        $GLOBALS['cel_test_timezone'] = 'Asia/Tokyo';

        $lastmod = $this->invokePrivateMethod($this->router, 'formatLastmod', [null]);

        $this->assertSame('', $lastmod);
    }

    public function test_build_index_uses_site_timezone_for_lastmod_values(): void
    {
        $GLOBALS['cel_test_timezone'] = 'Asia/Tokyo';
        $this->options->set('cel_sitemap_post_types', ['post']);

        $GLOBALS['cel_test_posts'][101] = (object) [
            'ID'                => 101,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_modified_gmt' => \gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS),
            'post_title'        => 'Fresh Post',
            'permalink'         => 'https://example.org/fresh-post/',
        ];

        $xml = $this->invokePrivateMethod($this->router, 'buildIndex');

        // サイトのタイムゾーン（JST）のオフセットが lastmod に含まれること。
        $this->assertMatchesRegularExpression('/<lastmod>[^<]+\+09:00<\/lastmod>/', $xml);
        // 旧実装のような Z サフィックス（UTC）は出力しない。
        $this->assertStringNotContainsString('Z</lastmod>', $xml);
    }

    public function test_render_discovery_links_is_disabled_by_default_and_limited_to_hub_pages_when_enabled(): void
    {
        $GLOBALS['cel_test_conditionals']['is_front_page'] = true;

        // Disabled by default so themes are not modified unexpectedly.
        ob_start();
        $this->router->renderDiscoveryLinks();
        $defaultOutput = (string) ob_get_clean();
        $this->assertSame('', $defaultOutput);

        // When enabled in settings, links appear only on hub/archive pages.
        $this->options->set('cel_discovery_footer_links', 1);

        ob_start();
        $this->router->renderDiscoveryLinks();
        $hubOutput = (string) ob_get_clean();

        $this->assertStringContainsString('https://example.org/cel-sitemap-hub/', $hubOutput);
        $this->assertStringContainsString('https://example.org/sitemap.xml', $hubOutput);

        $GLOBALS['cel_test_conditionals'] = [];

        ob_start();
        $this->router->renderDiscoveryLinks();
        $plainOutput = (string) ob_get_clean();

        $this->assertSame('', $plainOutput);
    }

    public function test_build_index_does_not_synchronously_build_segment_caches_and_respects_news_toggle(): void
    {
        $this->seedTaxonomy('category', 3);

        $xml = $this->invokePrivateMethod($this->router, 'buildIndex');

        $this->assertStringContainsString('https://example.org/cel-sitemap-category.xml', $xml);
        // News sitemap is disabled by default.
        $this->assertStringNotContainsString('https://example.org/cel-sitemap-news.xml', $xml);
        // Segment XML must NOT be synchronously built/cached when rendering the index.
        $this->assertFalse(get_transient('cel_sm_v1_category_p1'));

        // News endpoint returns 404 while disabled, 200 when enabled.
        $disabledNews = $this->invokePrivateMethod($this->router, 'resolveSitemapResponse', ['news', 1]);
        $this->assertSame(404, $disabledNews['status']);

        $this->options->set('cel_sitemap_news_enabled', 1);
        $xmlWithNews = $this->invokePrivateMethod($this->router, 'buildIndex');
        $this->assertStringContainsString('https://example.org/cel-sitemap-news.xml', $xmlWithNews);

        $enabledNews = $this->invokePrivateMethod($this->router, 'resolveSitemapResponse', ['news', 1]);
        $this->assertSame(200, $enabledNews['status']);
        $this->assertStringContainsString('<?xml-stylesheet type="text/xsl"', $enabledNews['xml']);
    }

    public function test_invalidate_all_purges_stale_transients_and_coalesces_hook_invalidations(): void
    {
        set_transient('cel_sm_v1_idx', '<sitemapindex/>', HOUR_IN_SECONDS);
        set_transient('cel_sm_v1_hub', '<html>hub</html>', HOUR_IN_SECONDS);

        $this->router->invalidateOnce();
        $this->router->invalidateOnce(); // second call in same request must be coalesced

        // Version incremented exactly once (1 -> 2) and stale transients deleted.
        $this->assertSame(2, (int) get_option('cel_sitemap_cache_version'));
        $this->assertFalse(get_transient('cel_sm_v1_idx'));
        $this->assertFalse(get_transient('cel_sm_v1_hub'));
    }

    public function test_html_hub_is_cached_and_flushed_and_dedupes_canonical_and_supports_numeric_suffix_slugs(): void
    {
        $this->options->set('cel_sitemap_post_types', ['post', 'product-2024']);
        $GLOBALS['cel_test_registered_post_types'] = ['post', 'product-2024'];

        // Numeric-suffix CPT slug must route to page 1 of that CPT, not page 2024 of `product`.
        $_SERVER['REQUEST_URI'] = '/cel-sitemap-product-2024.xml';
        $this->assertSame(['product-2024', 1, false], $this->invokePrivateMethod($this->router, 'detectFromUri'));

        // Two posts pointing to the same canonical URL must be deduplicated in sitemap output.
        $recent = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);
        $GLOBALS['cel_test_posts'][401] = (object) [
            'ID'                => 401,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_password'     => '',
            'post_date_gmt'     => $recent,
            'post_modified_gmt' => $recent,
            'post_title'        => 'Primary',
            'post_content'      => 'Live video https://www.youtube.com/live/LiveId12345',
            'permalink'         => 'https://example.org/shared/',
        ];
        $GLOBALS['cel_test_posts'][402] = (object) [
            'ID'                => 402,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_password'     => '',
            'post_date_gmt'     => $recent,
            'post_modified_gmt' => $recent,
            'post_title'        => 'Duplicate Canonical',
            'post_content'      => '',
            'permalink'         => 'https://example.org/duplicate/',
        ];
        $GLOBALS['cel_test_post_meta'][402]['_cel_canonical'] = 'https://example.org/shared/';

        $postXml = $this->invokePrivateMethod($this->router, 'buildSitemap', ['post', 1]);
        $this->assertSame(1, substr_count($postXml, '<loc>https://example.org/shared/</loc>'));

        // Video sitemap picks up youtube.com/live/ and emits XSL stylesheet declaration.
        $videoXml = $this->invokePrivateMethod($this->router, 'buildVideoSitemap', [1]);
        $this->assertStringContainsString('<?xml-stylesheet type="text/xsl"', $videoXml);
        $this->assertStringContainsString('LiveId12345', $videoXml);

        // Pre-generation caches the HTML hub as both transient and .html file, and invalidateAll clears both.
        $this->router->pregenerateSitemaps();
        $this->assertIsString(get_transient('cel_sm_v1_hub'));
        $hubFile = WP_CONTENT_DIR . '/cache/cel-sitemaps/1/cel_sm_v1_hub.html';
        $this->assertTrue(is_file($hubFile));

        $this->router->invalidateAll();
        $this->assertFalse(is_file($hubFile));
        $this->assertFalse(get_transient('cel_sm_v1_hub'));

        // Chinese locale formatting for Google News.
        $this->assertSame('zh-cn', $this->invokePrivateMethod($this->router, 'formatNewsLanguage', ['zh_CN']));
        $this->assertSame('zh-tw', $this->invokePrivateMethod($this->router, 'formatNewsLanguage', ['zh_TW']));
        $this->assertSame('ja', $this->invokePrivateMethod($this->router, 'formatNewsLanguage', ['ja']));
    }

    private function seedTaxonomy(string $taxonomy, int $count): void
    {
        $GLOBALS['cel_test_term_counts'][$taxonomy] = $count;
        $GLOBALS['cel_test_terms'][$taxonomy] = [];

        for ($i = 1; $i <= $count; $i++) {
            $GLOBALS['cel_test_terms'][$taxonomy][] = (object) [
                'term_id' => $i,
                'name'    => "Term {$i}",
            ];
        }
    }
}
