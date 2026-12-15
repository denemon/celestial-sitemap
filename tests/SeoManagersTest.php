<?php

declare(strict_types=1);

require_once __DIR__ . '/TestCase.php';

use CelestialSitemap\Core\Options;
use CelestialSitemap\Schema\SchemaManager;
use CelestialSitemap\SEO\CanonicalManager;
use CelestialSitemap\SEO\HeadManager;
use CelestialSitemap\SEO\RobotsManager;

final class SeoManagersTest extends CelestialSitemap_TestCase
{
    public function test_resolve_uses_the_posts_page_permalink_for_static_blog_indexes(): void
    {
        update_option('page_for_posts', 42);
        $GLOBALS['cel_test_conditionals']['is_home'] = true;
        $GLOBALS['cel_test_posts'][42] = (object) [
            'ID'        => 42,
            'post_type' => 'page',
            'permalink' => 'https://example.org/news/',
        ];

        $manager = new CanonicalManager(new Options());

        $this->assertSame('https://example.org/news/', $manager->resolve());
    }

    public function test_build_ogp_uses_website_type_for_non_post_singular_pages(): void
    {
        $post = (object) [
            'ID'         => 77,
            'post_type'  => 'page',
            'post_status'=> 'publish',
            'post_title' => 'Landing Page',
            'permalink'  => 'https://example.org/landing/',
        ];

        $GLOBALS['cel_test_conditionals']['is_singular'] = true;
        $GLOBALS['cel_test_posts'][77] = $post;
        $GLOBALS['cel_test_current_post'] = $post;
        $GLOBALS['cel_test_current_post_id'] = 77;
        $GLOBALS['cel_test_document_title'] = 'Landing Page';
        $GLOBALS['cel_test_post_meta'][77]['_cel_canonical'] = 'https://example.org/landing/';
        $GLOBALS['cel_test_post_meta'][77]['_cel_description'] = 'Landing description';

        $options   = new Options();
        $head      = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));
        $ogp       = $this->invokePrivateMethod($head, 'buildOgp');

        $this->assertSame('website', $ogp['og:type']);
        $this->assertSame('https://example.org/landing/', $ogp['og:url']);
        $this->assertArrayNotHasKey('article:published_time', $ogp);
        $this->assertArrayNotHasKey('article:modified_time', $ogp);
    }

    public function test_robots_txt_points_to_the_standard_sitemap_alias(): void
    {
        $manager = new RobotsManager(new Options());

        $output = $manager->filterRobotsTxt("User-agent: *\nDisallow:\n", '1');

        $this->assertStringContainsString('Sitemap: https://example.org/sitemap.xml', $output);
        $this->assertStringNotContainsString('Sitemap: https://example.org/cel-sitemap.xml', $output);
    }

    public function test_build_verification_tags_emits_configured_providers_on_front_page(): void
    {
        $options = new Options();
        $options->set('cel_verify_google', 'google-code-123');
        $options->set('cel_verify_bing', 'bing-code-456');
        $options->set('cel_verify_pinterest', 'pin-code-789');
        // 空値のプロバイダは出力されないこと。
        $options->set('cel_verify_yandex', '');

        $head = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));

        $GLOBALS['cel_test_conditionals']['is_front_page'] = true;

        $html = (string) $this->invokePrivateMethod($head, 'buildVerificationTags');

        $this->assertStringContainsString('<meta name="google-site-verification" content="google-code-123"', $html);
        $this->assertStringContainsString('<meta name="msvalidate.01" content="bing-code-456"', $html);
        $this->assertStringContainsString('<meta name="p:domain_verify" content="pin-code-789"', $html);
        $this->assertStringNotContainsString('yandex-verification', $html);
        $this->assertStringNotContainsString('baidu-site-verification', $html);
    }

    public function test_build_verification_tags_skips_non_front_page(): void
    {
        $options = new Options();
        $options->set('cel_verify_google', 'google-code-123');

        $head = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));

        // デフォルトで is_front_page/is_home は false。
        $html = (string) $this->invokePrivateMethod($head, 'buildVerificationTags');

        $this->assertSame('', $html);
    }

    public function test_build_feed_link_emits_rss_alternate_on_front_page_when_feed_links_suppressed(): void
    {
        $options = new Options();
        $head    = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));

        $GLOBALS['cel_test_conditionals']['is_front_page'] = true;
        $GLOBALS['cel_test_bloginfo']['name']        = 'Celestial News';
        $GLOBALS['cel_test_bloginfo']['rss2_url']    = 'https://example.org/feed/';
        // feed_links が外されている場合にのみ自前で補填する。
        $GLOBALS['cel_wp_actions']['wp_head'] = [];

        $html = (string) $this->invokePrivateMethod($head, 'buildFeedLink');

        $this->assertStringContainsString('<link rel="alternate"', $html);
        $this->assertStringContainsString('type="application/rss+xml"', $html);
        $this->assertStringContainsString('href="https://example.org/feed/"', $html);
        $this->assertStringContainsString('Celestial News', $html);
    }

    public function test_build_feed_link_is_noop_when_core_feed_links_are_active(): void
    {
        $options = new Options();
        $head    = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));

        $GLOBALS['cel_test_conditionals']['is_front_page'] = true;
        $GLOBALS['cel_test_bloginfo']['rss2_url']          = 'https://example.org/feed/';
        // WordPress コアの feed_links が登録されている状態を再現する。
        $GLOBALS['cel_wp_actions']['wp_head'] = [
            2 => [[ 'feed_links' ]],
        ];

        $html = (string) $this->invokePrivateMethod($head, 'buildFeedLink');

        // コアに任せて二重出力しない。
        $this->assertSame('', $html);
    }

    public function test_build_feed_link_escapes_feed_url_and_title_attribute(): void
    {
        $options = new Options();
        $head    = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));

        $GLOBALS['cel_test_conditionals']['is_front_page'] = true;
        $GLOBALS['cel_test_bloginfo']['name']     = '"><script>alert(1)</script>';
        $GLOBALS['cel_test_bloginfo']['rss2_url'] = 'https://example.org/feed/';
        $GLOBALS['cel_wp_actions']['wp_head']     = [];

        $html = (string) $this->invokePrivateMethod($head, 'buildFeedLink');

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_build_verification_tags_escapes_attribute_value(): void
    {
        $options = new Options();
        // XSS を試みる細工された値。
        $options->set('cel_verify_google', '"><script>alert(1)</script>');

        $head = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));

        $GLOBALS['cel_test_conditionals']['is_front_page'] = true;

        $html = (string) $this->invokePrivateMethod($head, 'buildVerificationTags');

        // 記号 < / > / " が属性値内でエスケープされ、タグ境界を破れない。
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('"><', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('google-site-verification', $html);
    }

    public function test_schema_does_not_leak_content_or_word_count_for_password_protected_posts(): void
    {
        $post = (object) [
            'ID'                => 88,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_password'     => 'secret-pass',
            'post_title'        => 'Members Only Post',
            'post_excerpt'      => 'Secret excerpt text',
            'post_content'      => 'Top secret member content that must never appear in JSON-LD.',
            'post_author'       => 1,
            'post_date_gmt'     => '2026-04-01 00:00:00',
            'post_modified_gmt' => '2026-04-01 00:00:00',
            'permalink'         => 'https://example.org/members-only/',
        ];

        $GLOBALS['cel_test_conditionals']['is_singular'] = true;
        $GLOBALS['cel_test_posts'][88] = $post;
        $GLOBALS['cel_test_current_post'] = $post;
        $GLOBALS['cel_test_current_post_id'] = 88;

        $options = new Options();
        $options->set('cel_schema_org', 1);
        $options->set('cel_breadcrumbs', 0);

        $schema = new SchemaManager($options);
        $html   = $schema->getSchemaHtml();

        $this->assertStringContainsString('"@type":"Article"', $html);
        $this->assertStringNotContainsString('Top secret member content', $html);
        $this->assertStringNotContainsString('Secret excerpt text', $html);
        $this->assertStringNotContainsString('"wordCount"', $html);
        $this->assertStringNotContainsString('"description"', $html);

        // CPT WebPage schema must also suppress auto-generated description.
        $cpt = (object) [
            'ID'                => 89,
            'post_type'         => 'course',
            'post_status'       => 'publish',
            'post_password'     => 'course-pass',
            'post_title'        => 'Paid Course',
            'post_excerpt'      => 'Paid course secret summary',
            'post_content'      => 'Paid course secret lesson body',
            'post_author'       => 1,
            'post_date_gmt'     => '2026-04-01 00:00:00',
            'post_modified_gmt' => '2026-04-01 00:00:00',
            'permalink'         => 'https://example.org/course/paid/',
        ];

        $GLOBALS['cel_test_posts'][89] = $cpt;
        $GLOBALS['cel_test_current_post'] = $cpt;
        $GLOBALS['cel_test_current_post_id'] = 89;

        $cptHtml = $schema->getSchemaHtml();

        $this->assertStringContainsString('"@type":"WebPage"', $cptHtml);
        $this->assertStringNotContainsString('Paid course secret', $cptHtml);
        $this->assertStringNotContainsString('"description"', $cptHtml);
    }

    public function test_schema_emits_description_and_word_count_for_public_posts(): void
    {
        $post = (object) [
            'ID'                => 90,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_password'     => '',
            'post_title'        => 'Public Article',
            'post_excerpt'      => '',
            'post_content'      => 'Public article content with visible words.',
            'post_author'       => 1,
            'post_date_gmt'     => '2026-04-01 00:00:00',
            'post_modified_gmt' => '2026-04-01 00:00:00',
            'permalink'         => 'https://example.org/public-article/',
        ];

        $GLOBALS['cel_test_conditionals']['is_singular'] = true;
        $GLOBALS['cel_test_posts'][90] = $post;
        $GLOBALS['cel_test_current_post'] = $post;
        $GLOBALS['cel_test_current_post_id'] = 90;

        $options = new Options();
        $options->set('cel_schema_org', 1);
        $options->set('cel_breadcrumbs', 0);

        $schema = new SchemaManager($options);
        $html   = $schema->getSchemaHtml();

        $this->assertStringContainsString('"description":"Public article content with visible words."', $html);
        $this->assertStringContainsString('"wordCount":6', $html);
    }

    public function test_filter_separator_does_not_pad_extra_spaces(): void
    {
        $options = new Options();
        $options->set('cel_title_separator', ' | ');

        $head = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));

        $this->assertSame('|', $head->filterSeparator('-'));
    }

    public function test_static_posts_page_does_not_inherit_homepage_title_desc_verification_or_feed(): void
    {
        update_option('show_on_front', 'page');
        update_option('page_for_posts', 42);

        $options = new Options();
        $options->set('cel_homepage_title', 'Homepage Custom Title');
        $options->set('cel_homepage_desc', 'Homepage Custom Desc');
        $options->set('cel_verify_google', 'google-code-123');

        $GLOBALS['cel_test_conditionals']['is_home'] = true;
        $GLOBALS['cel_test_conditionals']['is_front_page'] = false;
        $GLOBALS['cel_test_bloginfo']['rss2_url'] = 'https://example.org/feed/';
        $GLOBALS['cel_wp_actions']['wp_head'] = [];
        $GLOBALS['cel_test_post_meta'][42]['_cel_title'] = 'Blog Index Title';
        $GLOBALS['cel_test_post_meta'][42]['_cel_description'] = 'Blog Index Desc';

        $head = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));

        $parts = $head->filterTitleParts(['title' => 'Default Blog', 'site' => 'Site']);
        $this->assertSame('Blog Index Title', $parts['title']);

        $desc = (string) $this->invokePrivateMethod($head, 'resolveDescription');
        $this->assertSame('Blog Index Desc', $desc);

        $this->assertSame('', $this->invokePrivateMethod($head, 'buildVerificationTags'));
        $this->assertSame('', $this->invokePrivateMethod($head, 'buildFeedLink'));
    }

    public function test_term_and_author_descriptions_strip_html_tags(): void
    {
        $options = new Options();
        $head    = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));

        $GLOBALS['cel_test_conditionals']['is_category'] = true;
        $GLOBALS['cel_test_queried_object'] = new \WP_Term([
            'term_id'     => 10,
            'name'        => 'News',
            'description' => '<p>Latest <strong>breaking</strong> news.</p>',
        ]);

        $termDesc = (string) $this->invokePrivateMethod($head, 'resolveDescription');
        $this->assertSame('Latest breaking news.', $termDesc);

        $head2 = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));
        $GLOBALS['cel_test_conditionals'] = ['is_author' => true];
        $GLOBALS['cel_test_queried_object'] = new \WP_User(['ID' => 7, 'display_name' => 'Jane']);
        $GLOBALS['cel_test_author_meta'][7]['description'] = '<p>Author <em>bio</em> text.</p>';

        $authorDesc = (string) $this->invokePrivateMethod($head2, 'resolveDescription');
        $this->assertSame('Author bio text.', $authorDesc);
    }

    public function test_build_ogp_skips_404_and_search_and_sets_large_card_with_default_image(): void
    {
        $options = new Options();
        $options->set('cel_ogp_default_image', 'https://example.org/default-og.jpg');

        // 404 must not emit OGP.
        $GLOBALS['wp_query']->set_404();
        $head404 = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));
        $this->assertSame([], $this->invokePrivateMethod($head404, 'buildOgp'));

        // Search results must not emit OGP.
        $GLOBALS['wp_query'] = new CelestialSitemapFakeWpQuery();
        $GLOBALS['cel_test_conditionals']['is_search'] = true;
        $headSearch = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));
        $this->assertSame([], $this->invokePrivateMethod($headSearch, 'buildOgp'));

        // Front page with default image should emit summary_large_image and twitter:image.
        $GLOBALS['cel_test_conditionals'] = ['is_front_page' => true];
        $GLOBALS['cel_test_document_title'] = 'Example Home';
        $headFront = new HeadManager($options, new CanonicalManager($options), new SchemaManager($options));
        $ogp = $this->invokePrivateMethod($headFront, 'buildOgp');
        $this->assertSame('summary_large_image', $ogp['twitter:card']);
        $this->assertSame('https://example.org/default-og.jpg', $ogp['twitter:image']);
    }

    public function test_robots_manager_strips_preview_directives_when_blog_public_is_zero(): void
    {
        update_option('blog_public', '0');

        $manager = new RobotsManager(new Options());
        $robots  = $manager->filterRobots([
            'noindex'           => true,
            'max-image-preview' => 'large',
            'max-snippet'       => '-1',
            'max-video-preview' => '-1',
        ]);

        $this->assertTrue($robots['noindex']);
        $this->assertArrayNotHasKey('max-image-preview', $robots);
        $this->assertArrayNotHasKey('max-snippet', $robots);
        $this->assertArrayNotHasKey('max-video-preview', $robots);
    }

    public function test_schema_reuses_canonical_manager_without_double_filtering_and_builds_term_ancestor_breadcrumbs(): void
    {
        $options   = new Options();
        $canonical = new CanonicalManager($options);
        $schema    = new SchemaManager($options, $canonical);

        $parentTerm = new \WP_Term(['term_id' => 1, 'name' => 'Parent', 'taxonomy' => 'category']);
        $childTerm  = new \WP_Term(['term_id' => 2, 'name' => 'Child', 'taxonomy' => 'category']);
        $GLOBALS['cel_test_terms']['category'] = [$parentTerm, $childTerm];
        $GLOBALS['cel_test_term_ancestors']['category'][2] = [1];
        $GLOBALS['cel_test_conditionals']['is_category'] = true;
        $GLOBALS['cel_test_queried_object'] = $childTerm;

        $filterCalls = 0;
        add_filter('cel_canonical_url', static function (string $url) use (&$filterCalls): string {
            $filterCalls++;
            return $url;
        });

        $canonical->resolve();
        $html = $schema->getSchemaHtml();

        $this->assertSame(1, $filterCalls, 'cel_canonical_url filter must run only once per request.');
        $this->assertStringContainsString('"name":"Parent"', $html);
        $this->assertStringContainsString('"name":"Child"', $html);
    }

    public function test_canonical_manager_supports_date_archives_and_static_front_page_pagination(): void
    {
        $options = new Options();

        $GLOBALS['cel_test_conditionals'] = ['is_date' => true];
        $GLOBALS['cel_test_query_vars']   = ['year' => 2026, 'monthnum' => 4, 'day' => 0];
        $dateCanonical = new CanonicalManager($options);
        $this->assertSame('https://example.org/2026/04/', $dateCanonical->resolve());

        $GLOBALS['cel_test_conditionals'] = ['is_front_page' => true];
        $GLOBALS['cel_test_query_vars']   = ['page' => 2];
        $frontCanonical = new CanonicalManager($options);
        $this->assertSame('https://example.org/page/2/', $frontCanonical->resolve());
    }
}
