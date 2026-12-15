<?php

declare(strict_types=1);

namespace CelestialSitemap\Core;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Logs 404 errors to a dedicated DB table with URL deduplication.
 *
 * Deduplication: updates existing rows by full URL (avoiding 191-char unique
 * prefix collisions on long URLs), plain-inserts long URLs (>191 chars), and
 * uses INSERT … ON DUPLICATE KEY UPDATE for standard-length URLs.
 *
 * Automatic cleanup: entries older than 90 days are pruned daily via cron
 * (scheduled in Activator::activate()).
 *
 * Rate limiting: fixed-window per-minute cap on newly seen URLs to prevent
 * log flooding attacks. Duplicate URL hits are always recorded.
 *
 * Table cap: when the table reaches the configured max row count, new inserts
 * are skipped while existing URLs continue updating.
 */
final class NotFoundLogger
{
    /**
     * Transient key for the rate limiter counter.
     */
    private const RATE_LIMIT_KEY = 'cel_404_rate_count';

    /**
     * Rate limit window in seconds.
     */
    private const RATE_LIMIT_WINDOW = 60;

    /**
     * Transient key storing the start timestamp of the current fixed window.
     */
    private const RATE_LIMIT_WINDOW_KEY = 'cel_404_rate_window';

    public function register(): void
    {
        add_action('template_redirect', [$this, 'log404'], 99);

        // Cron scheduling lives in Activator::scheduleCron(); bind the handler here.
        add_action('cel_cleanup_404_log', [$this, 'cleanup']);
    }

    public function log404(): void
    {
        if (! is_404()) {
            return;
        }

        global $wpdb;

        $url = mb_substr(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '')), 0, 2048);
        if ($url === '') {
            return;
        }

        // wp_get_referer() rejects external referrers via wp_validate_redirect();
        // read the raw header so cross-site 404 referrers are still recorded.
        $rawReferer = isset($_SERVER['HTTP_REFERER'])
            ? wp_unslash((string) $_SERVER['HTTP_REFERER'])
            : '';
        if ($rawReferer === '') {
            $rawReferer = (string) wp_get_referer();
        }
        $referrer  = mb_substr(esc_url_raw($rawReferer), 0, 2048);
        $userAgent = mb_substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 512);
        $now       = current_time('mysql', true);

        // Rate limit: only throttle genuinely new URLs.
        // Check if this URL already exists (upserts are always allowed).
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$wpdb->prefix}cel_404_log WHERE url = %s LIMIT 1",
            $url
        ));

        if (! $exists) {
            // Check table cap before inserting a new URL.
            if ($this->isTableFull()) {
                return;
            }

            if (! $this->acquireRateSlot()) {
                return; // Rate limit exceeded for new URLs
            }
        }

        if ($exists) {
            // Update by the full URL instead of ON DUPLICATE KEY. The unique
            // index only covers the first 191 characters, so long URLs that
            // share a prefix must not overwrite each other.
            $result = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}cel_404_log
                 SET hit_count = hit_count + 1, last_seen = %s, referrer = %s, user_agent = %s
                 WHERE url = %s",
                $now,
                $referrer,
                $userAgent,
                $url
            ));
        } elseif (mb_strlen($url) > 191) {
            // Plain insert: if another long URL owns the same 191-character
            // unique prefix, the insert fails and we skip this entry rather
            // than corrupting the other row.
            $result = $wpdb->insert(
                $wpdb->prefix . 'cel_404_log',
                [
                    'url'        => $url,
                    'referrer'   => $referrer,
                    'user_agent' => $userAgent,
                    'hit_count'  => 1,
                    'first_seen' => $now,
                    'last_seen'  => $now,
                ],
                ['%s', '%s', '%s', '%d', '%s', '%s']
            );
        } else {
            $result = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->prefix}cel_404_log (url, referrer, user_agent, hit_count, first_seen, last_seen)
                 VALUES (%s, %s, %s, 1, %s, %s)
                 ON DUPLICATE KEY UPDATE
                    hit_count  = hit_count + 1,
                    last_seen  = %s,
                    referrer   = VALUES(referrer),
                    user_agent = VALUES(user_agent)",
                $url,
                $referrer,
                $userAgent,
                $now,
                $now,
                $now
            ));
        }

        if ($result !== false && ! $exists) {
            delete_transient('cel_404_row_count');
        }
    }

    /**
     * Check if the rate limit allows a new unique URL insert.
     * Returns true if a slot was acquired, false if limit exceeded.
     */
    private function acquireRateSlot(): bool
    {
        $maxPerMinute = (int) get_option('cel_404_rate_limit', 100);
        if ($maxPerMinute <= 0) {
            return true; // Disabled
        }

        $now         = time();
        $windowStart = (int) get_transient(self::RATE_LIMIT_WINDOW_KEY);

        // Start a new fixed window when none exists or the window expired.
        if ($windowStart <= 0 || ($now - $windowStart) >= self::RATE_LIMIT_WINDOW) {
            set_transient(self::RATE_LIMIT_KEY, 1, self::RATE_LIMIT_WINDOW);
            set_transient(self::RATE_LIMIT_WINDOW_KEY, $now, self::RATE_LIMIT_WINDOW);
            return true;
        }

        $count = (int) get_transient(self::RATE_LIMIT_KEY);
        if ($count >= $maxPerMinute) {
            return false;
        }

        // Keep the original window start/expiry so repeated hits do not extend
        // the sliding window indefinitely.
        $remaining = \max(1, self::RATE_LIMIT_WINDOW - ($now - $windowStart));
        set_transient(self::RATE_LIMIT_KEY, $count + 1, $remaining);

        return true;
    }

    /**
     * Check if the 404 log table has exceeded the configured max rows.
     */
    private function isTableFull(): bool
    {
        $maxRows = (int) get_option('cel_404_max_rows', 50000);
        if ($maxRows <= 0) {
            return false; // Disabled
        }

        // Use a short-lived transient to avoid COUNT(*) on every 404
        $count = get_transient('cel_404_row_count');
        if ($count === false) {
            global $wpdb;
            $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}cel_404_log");
            set_transient('cel_404_row_count', $count, 300); // Cache for 5 minutes
        }

        return (int) $count >= $maxRows;
    }

    public function cleanup(): void
    {
        global $wpdb;

        $cutoff = gmdate('Y-m-d H:i:s', time() - (90 * 86400));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}cel_404_log WHERE last_seen < %s",
            $cutoff
        ));

        // Refresh the row count cache after cleanup
        delete_transient('cel_404_row_count');
    }

    // ── Read methods (for admin) ─────────────────────────────────────

    /**
     * @return array<object>
     */
    public static function getAll(int $limit = 100, int $offset = 0): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}cel_404_log ORDER BY hit_count DESC, last_seen DESC LIMIT %d OFFSET %d",
            $limit,
            $offset
        ));
    }

    public static function countAll(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}cel_404_log");
    }

    public static function deleteEntry(int $id): bool
    {
        global $wpdb;
        $result = (bool) $wpdb->delete($wpdb->prefix . 'cel_404_log', ['id' => $id], ['%d']);
        if ($result) {
            delete_transient('cel_404_row_count');
        }
        return $result;
    }

    /**
     * Clear all 404 log entries.
     *
     * Uses DELETE instead of TRUNCATE to avoid requiring DROP privilege
     * on shared hosting environments.
     */
    public static function clearAll(): bool
    {
        global $wpdb;
        $result = $wpdb->query("DELETE FROM {$wpdb->prefix}cel_404_log");
        delete_transient('cel_404_row_count');

        if ($result === false) {
            return false;
        }

        // Reset AUTO_INCREMENT (best-effort; OK if it fails on restricted hosts)
        $wpdb->query("ALTER TABLE {$wpdb->prefix}cel_404_log AUTO_INCREMENT = 1");

        return true;
    }
}
