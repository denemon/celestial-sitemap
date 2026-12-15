<?php

declare(strict_types=1);

require_once __DIR__ . '/TestCase.php';

final class UninstallTest extends CelestialSitemap_TestCase
{
    public function test_uninstall_removes_all_plugin_data_and_preserves_unrelated_data_on_single_site(): void
    {
        if (! defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'celestial-sitemap/celestial-sitemap.php');
        }

        // Seed plugin data alongside unrelated WordPress/third-party data.
        update_option('cel_homepage_title', 'Custom Title');
        update_option('unrelated_option', 'keep-me');
        update_option('rewrite_rules', ['^sitemap\.xml/?$' => 'index.php?cel_sitemap=index']);
        set_transient('cel_sm_v1_idx', '<sitemapindex/>', HOUR_IN_SECONDS);
        set_transient('cel_404_rate_count', 5, MINUTE_IN_SECONDS);

        update_post_meta(10, '_cel_title', 'SEO Title');
        update_post_meta(10, '_other_plugin_meta', 'keep-post-meta');
        update_term_meta(20, '_cel_noindex', '1');
        update_term_meta(20, '_other_term_meta', 'keep-term-meta');
        update_user_meta(1, '_cel_dismissed_conflicts', 'abc123');
        update_user_meta(1, '_other_user_meta', 'keep-user-meta');

        wp_schedule_single_event(time() + 60, 'cel_cleanup_404_log');
        wp_schedule_single_event(time() + 120, 'cel_pregenerate_sitemaps');

        $cacheDir = WP_CONTENT_DIR . '/cache/cel-sitemaps/1';
        wp_mkdir_p($cacheDir);
        file_put_contents($cacheDir . '/cel_sm_v1_idx.xml', '<sitemapindex/>');
        file_put_contents($cacheDir . '/cel_sm_v1_hub.html', '<html></html>');
        file_put_contents($cacheDir . '/index.php', "<?php\n");

        require CEL_DIR . 'uninstall.php';

        // Plugin options, transients, and rewrite rules removed; unrelated option preserved.
        $this->assertFalse(get_option('cel_homepage_title', false));
        $this->assertSame('keep-me', get_option('unrelated_option'));
        $this->assertFalse(get_option('rewrite_rules', false));
        $this->assertFalse(get_transient('cel_sm_v1_idx'));
        $this->assertFalse(get_transient('cel_404_rate_count'));

        // Plugin post/term/user meta removed; unrelated meta preserved.
        $this->assertSame('', get_post_meta(10, '_cel_title', true));
        $this->assertSame('keep-post-meta', get_post_meta(10, '_other_plugin_meta', true));
        $this->assertSame('', get_term_meta(20, '_cel_noindex', true));
        $this->assertSame('keep-term-meta', get_term_meta(20, '_other_term_meta', true));
        $this->assertSame('', get_user_meta(1, '_cel_dismissed_conflicts', true));
        $this->assertSame('keep-user-meta', get_user_meta(1, '_other_user_meta', true));

        // Custom tables dropped and cron events cleared.
        $this->assertFalse($this->tableExists('cel_redirects'));
        $this->assertFalse($this->tableExists('cel_404_log'));
        $this->assertFalse(wp_next_scheduled('cel_cleanup_404_log'));
        $this->assertFalse(wp_next_scheduled('cel_pregenerate_sitemaps'));

        // Site cache dir and empty parent cache dir removed, object cache flushed.
        $this->assertFalse(is_dir($cacheDir));
        $this->assertFalse(is_dir(WP_CONTENT_DIR . '/cache/cel-sitemaps'));
        $this->assertGreaterThanOrEqual(1, (int) $GLOBALS['cel_test_cache_flushed']);
    }

    public function test_uninstall_cleans_all_sites_on_multisite(): void
    {
        if (! defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'celestial-sitemap/celestial-sitemap.php');
        }

        $GLOBALS['cel_test_multisite']       = true;
        $GLOBALS['cel_test_site_ids']        = [1, 2];
        $GLOBALS['cel_test_current_blog_id'] = 1;

        $site1Dir = WP_CONTENT_DIR . '/cache/cel-sitemaps/1';
        $site2Dir = WP_CONTENT_DIR . '/cache/cel-sitemaps/2';
        wp_mkdir_p($site1Dir);
        wp_mkdir_p($site2Dir);
        file_put_contents($site1Dir . '/cel_sm_v1_idx.xml', '<xml />');
        file_put_contents($site2Dir . '/cel_sm_v1_idx.xml', '<xml />');
        update_user_meta(1, '_cel_dismissed_conflicts', 'xyz789');

        require CEL_DIR . 'uninstall.php';

        $this->assertSame([1, 2], $GLOBALS['cel_test_switched_blogs']);
        $this->assertFalse(is_dir($site1Dir));
        $this->assertFalse(is_dir($site2Dir));
        $this->assertFalse(is_dir(WP_CONTENT_DIR . '/cache/cel-sitemaps'));
        $this->assertSame('', get_user_meta(1, '_cel_dismissed_conflicts', true));
        $this->assertGreaterThanOrEqual(1, (int) $GLOBALS['cel_test_cache_flushed']);
    }
}
