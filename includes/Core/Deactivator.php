<?php

declare(strict_types=1);

namespace CelestialSitemap\Core;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Handles plugin deactivation cleanup.
 *
 * Respects $networkDeactivating on multisite: network-wide deactivation cleans
 * every site in the network, while single-site deactivation cleans only the
 * current site without affecting other blogs.
 *
 * Removes plugin transients, unschedules cron events, clears per-site sitemap
 * file cache, and flushes rewrite rules. Preserves user settings and DB tables.
 */
final class Deactivator
{
    public static function deactivate(bool $networkDeactivating = false): void
    {
        if (
            $networkDeactivating
            && \function_exists('is_multisite')
            && \is_multisite()
            && \function_exists('get_sites')
        ) {
            $networkId = \function_exists('get_current_network_id') ? (int) \get_current_network_id() : 1;
            $siteIds   = \get_sites([
                'fields'     => 'ids',
                'number'     => 0,
                'network_id' => $networkId,
            ]);

            if (\is_array($siteIds) && $siteIds !== []) {
                foreach ($siteIds as $siteId) {
                    if (\function_exists('switch_to_blog')) {
                        \switch_to_blog((int) $siteId);
                    }
                    self::deactivateCurrentSite();
                    if (\function_exists('restore_current_blog')) {
                        \restore_current_blog();
                    }
                }

                $parentDir = WP_CONTENT_DIR . '/cache/cel-sitemaps';
                if (\is_dir($parentDir)) {
                    @\rmdir($parentDir);
                }

                return;
            }
        }

        self::deactivateCurrentSite();
    }

    private static function deactivateCurrentSite(): void
    {
        // Clear plugin transients. Escape the leading underscores so they are
        // treated literally rather than as LIKE single-character wildcards.
        global $wpdb;
        $wpdb->query(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE '\\_transient\\_cel\\_%'
                OR option_name LIKE '\\_transient\\_timeout\\_cel\\_%'"
        );

        // Unschedule cron events (loop ensures all instances are cleared)
        while ($ts = wp_next_scheduled('cel_cleanup_404_log')) {
            wp_unschedule_event($ts, 'cel_cleanup_404_log');
        }
        while ($ts = wp_next_scheduled('cel_pregenerate_sitemaps')) {
            wp_unschedule_event($ts, 'cel_pregenerate_sitemaps');
        }

        // Remove sitemap file cache (per-site directory)
        $blogId   = get_current_blog_id();
        $cacheDir = WP_CONTENT_DIR . '/cache/cel-sitemaps/' . $blogId;
        self::removeDirectory($cacheDir);

        flush_rewrite_rules(false);
    }

    /**
     * Safely remove a cache directory and all files inside it.
     * Skips subdirectories. Silently handles restricted environments.
     */
    public static function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if (! is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_file($path)) {
                unlink($path);
            }
        }

        @rmdir($dir);
    }
}
