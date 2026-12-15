<?php

declare(strict_types=1);

require_once __DIR__ . '/TestCase.php';

use CelestialSitemap\Admin\AdminController;
use CelestialSitemap\Core\Activator;
use CelestialSitemap\Core\Deactivator;
use CelestialSitemap\Core\NotFoundLogger;
use CelestialSitemap\Core\Options;
use CelestialSitemap\Indexing\IndexNowPinger;
use CelestialSitemap\Plugin;
use CelestialSitemap\Schema\SchemaManager;
use CelestialSitemap\SEO\CanonicalManager;
use CelestialSitemap\SEO\HeadManager;
use CelestialSitemap\SEO\RobotsManager;
use CelestialSitemap\Sitemap\SitemapRouter;

final class PluginIntegrationTest extends CelestialSitemap_TestCase
{
    public function test_full_plugin_boot_runs_upgrade_migration_and_registers_all_subsystems(): void
    {
        update_option('cel_version', '3.7.1');
        delete_option('cel_flush_rewrite_rules');
        delete_option('cel_sitemap_news_enabled');
        delete_option('cel_discovery_footer_links');

        $GLOBALS['cel_test_is_admin'] = true;

        Plugin::instance()->boot();

        // Upgrading from 3.7.1 to CEL_VERSION (3.7.2) runs Migrator and seeds defaults.
        $this->assertSame(CEL_VERSION, get_option('cel_version'));
        $this->assertSame(1, (int) get_option('cel_flush_rewrite_rules'));
        $this->assertSame(0, (int) get_option('cel_sitemap_news_enabled'));
        $this->assertSame(0, (int) get_option('cel_discovery_footer_links'));

        // Core runtime and admin hooks are registered without errors.
        $this->assertNotFalse(has_action('init'));
        $this->assertNotFalse(has_action('wp_loaded'));
        $this->assertNotFalse(has_action('template_redirect'));
        $this->assertNotFalse(has_action('wp_head'));
        $this->assertNotFalse(has_action('wp_footer'));
        $this->assertNotFalse(has_action('save_post'));
        $this->assertNotFalse(has_action('transition_post_status'));
        $this->assertNotFalse(has_action('shutdown'));
        $this->assertNotFalse(has_action('admin_menu'));
        $this->assertNotFalse(has_action('admin_enqueue_scripts'));
        $this->assertNotFalse(has_action('admin_notices'));
        $this->assertNotFalse(has_action('wp_ajax_cel_save_settings'));
        $this->assertArrayHasKey('wp_sitemaps_enabled', $GLOBALS['cel_wp_filters']);
        $this->assertArrayHasKey('wp_robots', $GLOBALS['cel_wp_filters']);
        $this->assertArrayHasKey('robots_txt', $GLOBALS['cel_wp_filters']);
    }

    public function test_frontend_head_robots_and_schema_end_to_end_flow(): void
    {
        $options   = new Options();
        $canonical = new CanonicalManager($options);
        $schema    = new SchemaManager($options, $canonical);
        $head      = new HeadManager($options, $canonical, $schema);
        $robots    = new RobotsManager($options);

        $post = new \WP_Post([
            'ID'                => 501,
            'post_type'         => 'post',
            'post_status'       => 'publish',
            'post_title'        => 'Integration Guide',
            'post_content'      => 'Full end to end content check.',
            'post_author'       => 1,
            'post_date_gmt'     => '2026-04-01 00:00:00',
            'post_modified_gmt' => '2026-04-01 00:00:00',
            'permalink'         => 'https://example.org/integration-guide/',
        ]);

        $GLOBALS['cel_test_conditionals']['is_singular'] = true;
        $GLOBALS['cel_test_posts'][501]                  = $post;
        $GLOBALS['cel_test_current_post']                = $post;
        $GLOBALS['cel_test_current_post_id']             = 501;
        $GLOBALS['cel_test_document_title']              = 'Integration Guide | Example';
        // Multi-line custom description must be normalized to a single line in <meta>.
        update_post_meta(501, '_cel_description', "Line one\nLine two");

        $canonicalFilterCalls = 0;
        add_filter('cel_canonical_url', static function (string $url) use (&$canonicalFilterCalls): string {
            $canonicalFilterCalls++;
            return $url;
        });

        $head->collect();

        ob_start();
        $head->outputHead();
        $html = (string) ob_get_clean();

        $this->assertSame(1, $canonicalFilterCalls);
        $this->assertStringContainsString('<meta name="description" content="Line one Line two" />', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://example.org/integration-guide/" />', $html);
        $this->assertStringContainsString('<meta property="og:type" content="article" />', $html);
        $this->assertStringContainsString('"@type":"Article"', $html);

        $robotsArray = $robots->filterRobots($head->filterRobotsDirectives([]));
        $this->assertSame('large', $robotsArray['max-image-preview']);
        $this->assertSame('-1', $robotsArray['max-snippet']);
    }

    public function test_strict_types_hook_boundaries_tolerate_non_standard_inputs(): void
    {
        $options    = new Options();
        $canonical  = new CanonicalManager($options);
        $schema     = new SchemaManager($options, $canonical);
        $head       = new HeadManager($options, $canonical, $schema);
        $robots     = new RobotsManager($options);
        $controller = new AdminController($options);
        $sitemap    = new SitemapRouter($options);

        // robots_txt with int/bool $public
        $this->assertStringContainsString('Sitemap: https://example.org/sitemap.xml', $robots->filterRobotsTxt("User-agent: *\n", 1));
        $this->assertStringContainsString('Sitemap: https://example.org/sitemap.xml', $robots->filterRobotsTxt("User-agent: *\n", true));
        $this->assertSame("User-agent: *\n", $robots->filterRobotsTxt("User-agent: *\n", 0));

        // admin_enqueue_scripts with null $hook
        $controller->enqueueAssets(null);
        $this->assertSame([], $GLOBALS['cel_wp_enqueued_scripts']);

        // pre_get_document_title / document_title_separator with non-string inputs
        $this->assertSame('', $head->filterTitle(false));
        $this->assertSame('|', $head->filterSeparator(null));

        // save_post with string post ID and null post object
        $controller->saveMetaBox('123', null);
        $sitemap->invalidateOnSave('123', null);
        $this->addToAssertionCount(1);
    }

    public function test_indexnow_uri_fallback_head_request_and_notfound_2048_cap(): void
    {
        $options = new Options();
        $options->set('cel_indexnow_key', 'abc123def456ghi789jkl012mno345pq');
        $pinger = new IndexNowPinger($options);

        // URI fallback detects /cel-indexnow-key.txt even without rewrite query var.
        $_SERVER['REQUEST_URI']    = '/cel-indexnow-key.txt';
        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        $this->assertTrue($this->invokePrivateMethod($pinger, 'isKeyFileRequest'));

        // HEAD response emits HTTP 200 with empty body.
        ob_start();
        $pinger->serveKeyFile();
        $headBody = (string) ob_get_clean();
        $this->assertSame(200, $GLOBALS['cel_last_status_header']);
        $this->assertSame('', $headBody);

        // NotFoundLogger truncates URL and referrer to DB VARCHAR(2048) cap.
        $_SERVER['REQUEST_METHOD']  = 'GET';
        $_SERVER['REQUEST_URI']     = '/' . str_repeat('a', 2500);
        $_SERVER['HTTP_REFERER']    = 'https://external.example/' . str_repeat('b', 2500);
        $_SERVER['HTTP_USER_AGENT'] = str_repeat('u', 600);
        $GLOBALS['wp_query']->set_404();

        (new NotFoundLogger())->log404();
        $rows = NotFoundLogger::getAll();
        $this->assertCount(1, $rows);
        $this->assertSame(2048, mb_strlen((string) $rows[0]->url));
        $this->assertSame(2048, mb_strlen((string) $rows[0]->referrer));
        $this->assertSame(512, mb_strlen((string) $rows[0]->user_agent));
    }

    public function test_full_lifecycle_from_activation_through_deactivation_to_uninstall(): void
    {
        if (! defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'celestial-sitemap/celestial-sitemap.php');
        }

        Activator::activate();
        $this->assertTrue($this->tableExists('cel_redirects'));
        $this->assertTrue($this->tableExists('cel_404_log'));
        $this->assertNotFalse(wp_next_scheduled('cel_cleanup_404_log'));

        $options = new Options();
        $options->set('cel_homepage_title', 'Lifecycle Test');
        set_transient('cel_sm_v1_idx', '<sitemapindex/>', HOUR_IN_SECONDS);
        update_user_meta(1, '_cel_dismissed_conflicts', 'hash-1');

        // Deactivation clears transients & cron while preserving user settings and tables.
        Deactivator::deactivate(false);
        $this->assertFalse(get_transient('cel_sm_v1_idx'));
        $this->assertFalse(wp_next_scheduled('cel_cleanup_404_log'));
        $this->assertSame('Lifecycle Test', get_option('cel_homepage_title'));
        $this->assertTrue($this->tableExists('cel_redirects'));

        // Uninstall removes options, user meta, and custom tables completely.
        require CEL_DIR . 'uninstall.php';
        $this->assertFalse(get_option('cel_homepage_title', false));
        $this->assertSame('', get_user_meta(1, '_cel_dismissed_conflicts', true));
        $this->assertFalse($this->tableExists('cel_redirects'));
        $this->assertFalse($this->tableExists('cel_404_log'));
    }
}
