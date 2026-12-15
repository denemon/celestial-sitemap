<?php

declare(strict_types=1);

namespace CelestialSitemap\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Detects competing SEO plugins and displays a dismissible admin notice.
 *
 * Checked plugins:
 *  - Yoast SEO
 *  - Rank Math
 *  - All in One SEO
 *  - SEOPress
 *  - Google XML Sitemaps (Arne Brachhold)
 *  - XML Sitemap & Google News
 *  - Jetpack (Sitemaps module)
 *
 * Note: Google Site Kit is intentionally NOT flagged because it does not emit
 * competing canonical or robots meta tags on frontend pages.
 *
 * Detection uses function_exists(), defined(), and class_exists()
 * with autoload disabled to avoid fatal errors.
 */
final class ConflictDetector
{
    private const DISMISS_META_KEY = '_cel_dismissed_conflicts';
    private const DISMISS_NONCE    = 'cel_dismiss_conflicts';

    public function register(): void
    {
        add_action('admin_init', [$this, 'handleDismiss']);
        add_action('admin_notices', [$this, 'maybeShowNotice']);
    }

    public function handleDismiss(): void
    {
        if (! isset($_GET['cel_dismiss_conflicts']) || ! current_user_can('manage_options')) {
            return;
        }

        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash((string) $_GET['_wpnonce'])) : '';
        if ($nonce === '' || ! wp_verify_nonce($nonce, self::DISMISS_NONCE)) {
            return;
        }

        $hash   = sanitize_text_field(wp_unslash((string) $_GET['cel_dismiss_conflicts']));
        $userId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        if ($userId > 0 && $hash !== '' && function_exists('update_user_meta')) {
            update_user_meta($userId, self::DISMISS_META_KEY, $hash);
        }
    }

    public function maybeShowNotice(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        $detected = $this->detectConflicts();
        if ($detected === []) {
            return;
        }

        $hash   = md5(implode('|', $detected));
        $userId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        if ($userId > 0 && function_exists('get_user_meta')) {
            if ((string) get_user_meta($userId, self::DISMISS_META_KEY, true) === $hash) {
                return;
            }
        }

        $dismissUrl = add_query_arg([
            'cel_dismiss_conflicts' => $hash,
            '_wpnonce'              => wp_create_nonce(self::DISMISS_NONCE),
        ]);

        $names = esc_html(implode(', ', $detected));
        printf(
            '<div class="notice notice-warning is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
            sprintf(
                /* translators: %s: comma-separated list of detected SEO plugin names */
                esc_html__(
                    'Celestial Sitemap: The following SEO plugin(s) are also active: %s. Running multiple SEO plugins simultaneously may cause duplicate meta tags, conflicting canonical URLs, and duplicate structured data. Consider deactivating one to avoid conflicts.',
                    'celestial-sitemap'
                ),
                '<strong>' . $names . '</strong>'
            ),
            esc_url($dismissUrl),
            esc_html__('Dismiss', 'celestial-sitemap')
        );
    }

    /**
     * @return string[] Names of detected competing SEO plugins.
     */
    private function detectConflicts(): array
    {
        $conflicts = [];

        // Yoast SEO
        if (defined('WPSEO_VERSION') || class_exists('WPSEO_Options', false)) {
            $conflicts[] = 'Yoast SEO';
        }

        // Rank Math
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath', false)) {
            $conflicts[] = 'Rank Math';
        }

        // All in One SEO
        if (defined('AIOSEO_VERSION') || function_exists('aioseo')) {
            $conflicts[] = 'All in One SEO';
        }

        // SEOPress
        if (defined('SEOPRESS_VERSION') || function_exists('seopress_init')) {
            $conflicts[] = 'SEOPress';
        }

        // Google XML Sitemaps (Arne Brachhold / google-sitemap-generator)
        if (defined('SM_VERSION') || class_exists('GoogleSitemapGenerator', false)) {
            $conflicts[] = 'Google XML Sitemaps';
        }

        // XML Sitemap & Google News
        if (class_exists('XMLSF_Sitemaps', false)) {
            $conflicts[] = 'XML Sitemap & Google News';
        }

        // Jetpack (Sitemaps module)
        if (class_exists('Jetpack', false) && method_exists('Jetpack', 'is_module_active')) {
            if (\Jetpack::is_module_active('sitemaps')) {
                $conflicts[] = 'Jetpack Sitemaps';
            }
        }

        return $conflicts;
    }
}
