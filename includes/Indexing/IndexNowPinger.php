<?php

declare(strict_types=1);

namespace CelestialSitemap\Indexing;

use CelestialSitemap\Core\Options;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * IndexNow protocol client — notifies Bing / Yandex / Seznam / Naver of URL
 * changes as soon as a post is published. Google does not participate in
 * IndexNow, but the other engines honour the protocol.
 *
 * Responsibilities:
 *   - Lazily generate and persist a 32-character site key.
 *   - Serve that key as pure HTTP 200 text/plain at `/cel-indexnow-key.txt`
 *     so search engines can verify ownership.
 *   - Ping the IndexNow endpoint non-blocking when a post transitions to
 *     `publish`, deferring editor-form saves until `save_post:99` so freshly
 *     marked noindex posts are never announced.
 *   - Skip revisions, autosaves, password-protected posts, noindex posts, and
 *     non-production environments by default (`cel_indexnow_enabled` filter).
 *   - Debounce duplicate pings for the same URL within a short window.
 */
final class IndexNowPinger
{
    private const ENDPOINT         = 'https://api.indexnow.org/indexnow';
    private const KEY_FILE_SLUG    = 'cel-indexnow-key.txt';
    private const KEY_QUERY_VAR    = 'cel_indexnow_key';
    private const DEBOUNCE_SECONDS = 60;

    /** @var array<int, object> Posts awaiting save_post meta persistence before pinging. */
    private array $pendingPosts = [];

    public function __construct(private Options $opts)
    {
    }

    public function register(): void
    {
        add_action('init', [$this, 'registerRewrite']);
        add_filter('query_vars', [$this, 'addQueryVars']);
        add_action('template_redirect', [$this, 'maybeServeKeyFile'], 0);
        add_action('transition_post_status', [$this, 'handleTransition'], 10, 3);
        add_action('save_post', [$this, 'handlePostSaved'], 99, 2);
        add_action('shutdown', [$this, 'flushPendingPings']);
    }

    public function registerRewrite(): void
    {
        add_rewrite_rule(
            '^' . preg_quote(self::KEY_FILE_SLUG, '/') . '/?$',
            'index.php?' . self::KEY_QUERY_VAR . '=1',
            'top'
        );
    }

    /**
     * @param array<int, string> $vars
     * @return array<int, string>
     */
    public function addQueryVars(array $vars): array
    {
        $vars[] = self::KEY_QUERY_VAR;
        return $vars;
    }

    public function maybeServeKeyFile(): void
    {
        if (! $this->isKeyFileRequest()) {
            return;
        }
        $this->cleanOutputBuffer();
        $this->serveKeyFile();
        exit;
    }

    /**
     * Detect requests for the IndexNow key file either via rewrite query var or
     * direct top-level URI fallback (handles plain permalinks and unflushed rules).
     */
    private function isKeyFileRequest(): bool
    {
        if ((int) get_query_var(self::KEY_QUERY_VAR) === 1) {
            return true;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }

        $path = wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return false;
        }

        $path     = rawurldecode($path);
        $homePath = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($homePath !== '') {
            if (! str_starts_with($path, $homePath . '/')) {
                return false;
            }
            $path = substr($path, strlen($homePath));
        }

        return trim($path, '/') === self::KEY_FILE_SLUG;
    }

    /**
     * Returns the persisted IndexNow key, generating one on first use. Stable
     * for the lifetime of the site unless explicitly rotated.
     */
    public function ensureKey(): string
    {
        $existing = trim($this->opts->indexNowKey());
        if ($existing !== '') {
            return $existing;
        }

        $key = wp_generate_password(32, false, false);
        $this->opts->set('cel_indexnow_key', $key);
        return $key;
    }

    /**
     * Emit the key as plain text at the fixed verification endpoint.
     *
     * Does not call wp_die(), which would append an HTML error page and
     * send HTTP 500 in real WordPress environments; maybeServeKeyFile()
     * terminates the request via exit.
     */
    public function serveKeyFile(): void
    {
        $key = $this->ensureKey();

        status_header(200);

        if (! headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Robots-Tag: noindex');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: public, max-age=86400');
        }

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
            return;
        }

        echo $key;
    }

    private function cleanOutputBuffer(): void
    {
        if (headers_sent()) {
            return;
        }

        $attempts = ob_get_level();
        while ($attempts > 0 && ob_get_level() > 0) {
            if (! @ob_end_clean()) {
                break;
            }
            $attempts--;
        }
    }

    /**
     * Hook callback for `transition_post_status`. Fires once per state change.
     *
     * @param string $new  New post status.
     * @param string $old  Previous post status.
     * @param mixed  $post Post object.
     */
    public function handleTransition(string $new, string $old, mixed $post): void
    {
        // Fire only when a post first enters the publish state.
        if ($new !== 'publish' || $old === 'publish') {
            return;
        }

        if (! is_object($post) || ! isset($post->ID)) {
            return;
        }

        $postId = (int) $post->ID;

        if (wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
            return;
        }

        $registered = get_post_types(['public' => true], 'names');
        if (! in_array($post->post_type ?? '', $registered, true)) {
            return;
        }

        // When publishing from the post editor form, transition_post_status fires
        // BEFORE AdminController::saveMetaBox() persists _cel_noindex on save_post:10.
        // Defer pinging until save_post:99 (or shutdown) so freshly checked noindex
        // posts are never announced to IndexNow.
        if (isset($_POST['cel_meta_nonce'])) {
            $this->pendingPosts[$postId] = $post;
            return;
        }

        $this->dispatchPostPing($post);
    }

    /**
     * Runs on save_post:99 after meta box fields (including _cel_noindex) are persisted.
     */
    public function handlePostSaved(int $postId, mixed $post = null): void
    {
        if (! isset($this->pendingPosts[$postId])) {
            return;
        }

        $queuedPost = $this->pendingPosts[$postId];
        unset($this->pendingPosts[$postId]);

        $this->dispatchPostPing(is_object($post) ? $post : $queuedPost);
    }

    /**
     * Fallback flush on shutdown in case save_post did not fire for a queued post.
     */
    public function flushPendingPings(): void
    {
        if ($this->pendingPosts === []) {
            return;
        }

        $queued             = $this->pendingPosts;
        $this->pendingPosts = [];

        foreach ($queued as $post) {
            $this->dispatchPostPing($post);
        }
    }

    private function dispatchPostPing(object $post): void
    {
        $postId = (int) ($post->ID ?? 0);
        if ($postId <= 0) {
            return;
        }

        $defaultEnabled = true;
        if (function_exists('wp_get_environment_type') && wp_get_environment_type() !== 'production') {
            $defaultEnabled = false;
        }

        if (! (bool) apply_filters('cel_indexnow_enabled', $defaultEnabled, $post)) {
            return;
        }

        if (get_post_meta($postId, '_cel_noindex', true) === '1') {
            return;
        }

        if (! empty($post->post_password)) {
            return;
        }

        // Lazily generate a key on first publish so the very first content
        // change is also announced (the dashboard may never have been opened).
        $key = $this->ensureKey();
        if ($key === '') {
            return;
        }

        $permalink = (string) get_permalink($post);
        if ($permalink === '') {
            return;
        }

        $this->ping($permalink, $key);
    }

    private function ping(string $url, string $key): void
    {
        $debounceKey = 'cel_indexnow_ping_' . md5($url);
        if (get_transient($debounceKey) !== false) {
            return;
        }
        set_transient($debounceKey, 1, self::DEBOUNCE_SECONDS);

        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host === '') {
            return;
        }

        $payload = [
            'host'        => $host,
            'key'         => $key,
            'keyLocation' => home_url('/' . self::KEY_FILE_SLUG),
            'urlList'     => [$url],
        ];

        wp_remote_post(self::ENDPOINT, [
            'blocking' => false,
            'timeout'  => 2,
            'headers'  => ['Content-Type' => 'application/json; charset=utf-8'],
            'body'     => wp_json_encode($payload),
        ]);
    }
}
