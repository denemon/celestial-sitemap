<?php

declare(strict_types=1);

require_once __DIR__ . '/TestCase.php';

use CelestialSitemap\Admin\AdminController;
use CelestialSitemap\Core\Options;
use CelestialSitemap\Redirect\RedirectManager;

final class AdminControllerTest extends CelestialSitemap_TestCase
{
    public function test_enqueue_assets_loads_scripts_on_submenu_pages(): void
    {
        $controller = new AdminController(new Options());
        $controller->registerMenu();

        // WordPress builds submenu hooks from sanitize_title($menu_title), not the parent slug.
        $controller->enqueueAssets('celestial-sitemap_page_cel-redirects');

        $this->assertArrayHasKey('cel-admin', $GLOBALS['cel_wp_enqueued_styles']);
        $this->assertArrayHasKey('cel-admin', $GLOBALS['cel_wp_enqueued_scripts']);
        $this->assertArrayHasKey('cel-admin', $GLOBALS['cel_wp_localized_scripts']);

        $this->assertSame(
            'http://example.org/wp-content/plugins/celestial-sitemap/assets/js/admin.js',
            $GLOBALS['cel_wp_enqueued_scripts']['cel-admin']['src']
        );
        $this->assertSame(
            'https://example.org/wp-admin/admin-ajax.php',
            $GLOBALS['cel_wp_localized_scripts']['cel-admin']['data']['ajaxUrl']
        );
    }

    public function test_enqueue_assets_supports_translated_menu_titles_and_ignores_unrelated_pages(): void
    {
        $GLOBALS['cel_test_translations']['celestial-sitemap']['Celestial Sitemap'] = 'SEO管理';

        $controller = new AdminController(new Options());
        $controller->registerMenu();

        $controller->enqueueAssets('plugins.php');
        $this->assertArrayNotHasKey('cel-admin', $GLOBALS['cel_wp_enqueued_scripts']);
        $this->assertArrayNotHasKey('cel-admin', $GLOBALS['cel_wp_enqueued_styles']);

        $translatedHook = sanitize_title('SEO管理') . '_page_cel-robots-txt';
        $controller->enqueueAssets($translatedHook);

        $this->assertArrayHasKey('cel-admin', $GLOBALS['cel_wp_enqueued_styles']);
        $this->assertArrayHasKey('cel-admin', $GLOBALS['cel_wp_enqueued_scripts']);
    }

    public function test_ajax_delete_redirect_and_404_return_message_payload(): void
    {
        $controller = new AdminController(new Options());

        RedirectManager::add('/old-item', 'https://example.org/new-item/', 301, 'exact');
        $redirectId = (int) RedirectManager::getAll()[0]->id;

        $_POST = [
            '_ajax_nonce' => 'nonce-cel_admin_nonce',
            'id'          => (string) $redirectId,
        ];

        try {
            $controller->ajaxDeleteRedirect();
            $this->fail('Expected AJAX response to terminate execution.');
        } catch (CelestialSitemapAjaxExit) {
        }

        $redirectResponse = $GLOBALS['cel_last_json_response'];
        $this->assertTrue($redirectResponse['success']);
        $this->assertIsArray($redirectResponse['data']);
        $this->assertSame('Redirect deleted.', $redirectResponse['data']['message']);

        global $wpdb;
        $wpdb->insert(
            $wpdb->prefix . 'cel_404_log',
            [
                'url'        => '/missing-page',
                'referrer'   => '',
                'user_agent' => 'TestAgent',
                'hit_count'  => 1,
                'first_seen' => gmdate('Y-m-d H:i:s'),
                'last_seen'  => gmdate('Y-m-d H:i:s'),
            ],
            ['%s', '%s', '%s', '%d', '%s', '%s']
        );
        $entryId = (int) \CelestialSitemap\Core\NotFoundLogger::getAll()[0]->id;

        $_POST = [
            '_ajax_nonce' => 'nonce-cel_admin_nonce',
            'id'          => (string) $entryId,
        ];

        try {
            $controller->ajaxDelete404();
            $this->fail('Expected AJAX response to terminate execution.');
        } catch (CelestialSitemapAjaxExit) {
        }

        $notFoundResponse = $GLOBALS['cel_last_json_response'];
        $this->assertTrue($notFoundResponse['success']);
        $this->assertIsArray($notFoundResponse['data']);
        $this->assertSame('404 entry deleted.', $notFoundResponse['data']['message']);
    }

    public function test_ajax_save_settings_persists_sanitized_verification_codes(): void
    {
        $controller = new AdminController(new Options());

        $_POST = [
            '_ajax_nonce'         => 'nonce-cel_admin_nonce',
            'cel_verify_google'   => '  google-code-123  ',
            // タグ混入は除去される。
            'cel_verify_bing'     => 'bing<script>bad</script>-code',
            'cel_verify_yandex'   => '',
            'cel_verify_pinterest'=> 'pin-code-789',
        ];

        try {
            $controller->ajaxSaveSettings();
            $this->fail('Expected AJAX response to terminate execution.');
        } catch (CelestialSitemapAjaxExit) {
        }

        $this->assertTrue($GLOBALS['cel_last_json_response']['success']);

        // 前後空白除去とタグ除去が効いていること。
        $this->assertSame('google-code-123', get_option('cel_verify_google'));
        $this->assertStringNotContainsString('<script>', (string) get_option('cel_verify_bing'));
        // 空値の保存（既定へリセット相当）。
        $this->assertSame('', get_option('cel_verify_yandex'));
        $this->assertSame('pin-code-789', get_option('cel_verify_pinterest'));
    }

    public function test_ajax_add_redirect_respects_the_selected_match_type(): void
    {
        $controller = new AdminController(new Options());

        $_POST = [
            '_ajax_nonce' => 'nonce-cel_admin_nonce',
            'source'      => '/docs',
            'target'      => 'https://example.org/manual/',
            'status_code' => '301',
            'match_type'  => 'prefix',
        ];

        try {
            $controller->ajaxAddRedirect();
            $this->fail('Expected AJAX response to terminate execution.');
        } catch (CelestialSitemapAjaxExit) {
        }

        $response = $GLOBALS['cel_last_json_response'];
        $this->assertTrue($response['success']);

        $rows = RedirectManager::getAll();
        $this->assertCount(1, $rows);
        $this->assertSame('prefix', $rows[0]->match_type);
    }

    public function test_ajax_add_redirect_preserves_named_regex_captures_and_japanese_paths(): void
    {
        $controller = new AdminController(new Options());

        $_POST = [
            '_ajax_nonce' => 'nonce-cel_admin_nonce',
            // WordPress runs wp_magic_quotes() on $_POST before AJAX handlers read it.
            'source'      => addslashes('^/items/(?<id>\d+)/$'),
            'target'      => 'https://example.org/products/$1/',
            'status_code' => '301',
            'match_type'  => 'regex',
        ];

        try {
            $controller->ajaxAddRedirect();
            $this->fail('Expected AJAX response to terminate execution.');
        } catch (CelestialSitemapAjaxExit) {
        }

        $this->assertTrue($GLOBALS['cel_last_json_response']['success']);

        $_POST = [
            '_ajax_nonce' => 'nonce-cel_admin_nonce',
            'source'      => '/%E6%97%A5%E6%9C%AC%E8%AA%9E/',
            'target'      => 'https://example.org/ja/',
            'status_code' => '301',
            'match_type'  => 'exact',
        ];

        try {
            $controller->ajaxAddRedirect();
            $this->fail('Expected AJAX response to terminate execution.');
        } catch (CelestialSitemapAjaxExit) {
        }

        $this->assertTrue($GLOBALS['cel_last_json_response']['success']);

        $sources = array_map(static fn(object $row): string => (string) $row->source_url, RedirectManager::getAll());
        $this->assertContains('^/items/(?<id>\d+)/$', $sources);
        $this->assertContains('/日本語/', $sources);
    }

    public function test_dashboard_template_does_not_double_escape_verification_examples(): void
    {
        $controller = new AdminController(new Options());

        ob_start();
        $controller->renderDashboard();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('&lt;meta name=&quot;google-site-verification&quot; content=&quot;…&quot; /&gt;', $html);
        $this->assertStringContainsString('&lt;meta name=&quot;msvalidate.01&quot; content=&quot;…&quot; /&gt;', $html);
        $this->assertStringContainsString('&lt;meta name=&quot;p:domain_verify&quot; content=&quot;…&quot; /&gt;', $html);
        $this->assertStringNotContainsString('&amp;lt;', $html);
        $this->assertStringNotContainsString('&amp;gt;', $html);
    }

    public function test_ajax_save_settings_persists_new_toggles_404_limits_and_validates_schema_org_type(): void
    {
        $controller = new AdminController(new Options());

        $_POST = [
            '_ajax_nonce'               => 'nonce-cel_admin_nonce',
            'cel_settings_form'         => '1',
            'cel_sitemap_news_enabled'  => '1',
            'cel_discovery_footer_links'=> '1',
            'cel_404_rate_limit'        => '250',
            'cel_404_max_rows'          => '20000',
            'cel_schema_org_type'       => 'InvalidType',
        ];

        try {
            $controller->ajaxSaveSettings();
            $this->fail('Expected AJAX response to terminate execution.');
        } catch (CelestialSitemapAjaxExit) {
        }

        $this->assertTrue($GLOBALS['cel_last_json_response']['success']);
        $this->assertSame(1, (int) get_option('cel_sitemap_news_enabled'));
        $this->assertSame(1, (int) get_option('cel_discovery_footer_links'));
        $this->assertSame(250, (int) get_option('cel_404_rate_limit'));
        $this->assertSame(20000, (int) get_option('cel_404_max_rows'));
        $this->assertSame('Organization', get_option('cel_schema_org_type'));
    }
}
