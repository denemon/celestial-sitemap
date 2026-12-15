<?php

declare(strict_types=1);

namespace CelestialSitemap\Redirect;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Redirect engine with compiled redirect map.
 *
 * Supports three match types:
 *  - exact:  Hash-based O(1) lookup for exact path matches.
 *  - prefix: Longest-prefix-first matching (e.g., /blog/ → /news/).
 *  - regex:  PCRE pattern matching with backreference substitution.
 *
 * Compiled map structure (cached in transient):
 *   [
 *     'exact'  => ['/path/' => ['id'=>1, 'target_url'=>'...', 'status_code'=>301], ...],
 *     'prefix' => [['source'=>'/blog/', 'target_url'=>'/news/', ...], ...],
 *     'regex'  => [['pattern'=>'/old-(\d+)/', 'target_url'=>'/new-$1/', ...], ...],
 *   ]
 *
 * Prefix rules are sorted by source length (longest first) for correct matching.
 * The compiled map is rebuilt when redirect rules change (add/delete).
 *
 * For tables > CACHE_LIMIT, falls back to direct DB lookups that still
 * preserve exact/prefix/regex behavior without building the full map.
 */
final class RedirectManager
{
    private const CACHE_KEY    = 'cel_redirect_compiled';
    private const CACHE_TTL    = 3600;
    private const CACHE_LIMIT  = 10000;

    public function register(): void
    {
        add_action('template_redirect', [$this, 'handleRedirect'], 1);
    }

    public function handleRedirect(): void
    {
        $requestPath = $this->normalise(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
        if ($requestPath === '' || $requestPath === '/') {
            return;
        }

        $redirect = $this->findRedirect($requestPath);
        if ($redirect === null) {
            return;
        }

        // Increment counter
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}cel_redirects SET hit_count = hit_count + 1 WHERE id = %d",
            $redirect['id']
        ));

        wp_redirect(esc_url_raw($redirect['target_url']), $redirect['status_code']);
        exit;
    }

    /**
     * Find a redirect for the given path using the compiled map.
     *
     * @return array{id: int, target_url: string, status_code: int}|null
     */
    private function findRedirect(string $path): ?array
    {
        // Try compiled map from cache
        $map = get_transient(self::CACHE_KEY);
        if (is_array($map)) {
            return $this->matchCompiledMap($map, $path);
        }

        // Cache miss — check table size
        global $wpdb;
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}cel_redirects");

        if ($count <= self::CACHE_LIMIT) {
            $map = $this->buildCompiledMap();
            set_transient(self::CACHE_KEY, $map, self::CACHE_TTL);
            return $this->matchCompiledMap($map, $path);
        }

        // Large table: direct DB lookup without building the in-memory map.
        return $this->findViaDirect($path);
    }

    // ── Compiled map ────────────────────────────────────────────────

    /**
     * Build the compiled redirect map from all redirect rules.
     *
     * @return array{exact: array, prefix: array, regex: array}
     */
    private function buildCompiledMap(): array
    {
        global $wpdb;

        $map = [
            'exact'  => [],
            'prefix' => [],
            'regex'  => [],
        ];

        // Use SELECT * to gracefully handle missing match_type column
        $rows = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}cel_redirects",
            ARRAY_A
        );

        if (! is_array($rows)) {
            return $map;
        }

        foreach ($rows as $row) {
            $matchType = $row['match_type'] ?? 'exact';
            $entry = [
                'id'          => (int) $row['id'],
                'target_url'  => $row['target_url'],
                'status_code' => (int) $row['status_code'],
            ];

            switch ($matchType) {
                case 'prefix':
                    $entry['source'] = $row['source_url'];
                    $map['prefix'][] = $entry;
                    break;

                case 'regex':
                    $entry['pattern'] = $row['source_url'];
                    $map['regex'][]   = $entry;
                    break;

                default: // 'exact'
                    $map['exact'][$row['source_url']] = $entry;
                    break;
            }
        }

        // Sort prefix rules by source length (longest first) for correct matching
        usort($map['prefix'], static fn(array $a, array $b) => strlen($b['source']) <=> strlen($a['source']));

        return $map;
    }

    /**
     * Match a path against the compiled map.
     * Order: exact → prefix → regex (fast to slow).
     *
     * @param array{exact: array, prefix: array, regex: array} $map
     * @return array{id: int, target_url: string, status_code: int}|null
     */
    private function matchCompiledMap(array $map, string $path): ?array
    {
        // 1. Exact match (O(1) hash lookup)
        if (isset($map['exact'][$path])) {
            return $map['exact'][$path];
        }

        // 2. Prefix match (longest-prefix-first)
        foreach ($map['prefix'] as $rule) {
            if (str_starts_with($path, $rule['source'])) {
                return $this->buildPrefixMatch($rule, $path);
            }
        }

        // 3. Regex match
        foreach ($map['regex'] as $rule) {
            $match = $this->buildRegexMatch($rule, $path);
            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }

    /**
     * Direct DB lookup for large tables.
     *
     * Exact matches stay indexed. Prefix matches use a single SQL query that
     * returns the longest matching prefix rule. Regex rules are fetched as a
     * much smaller subset than the full redirect table and evaluated in PHP.
     */
    private function findViaDirect(string $path): ?array
    {
        global $wpdb;

        $hasMatchType = self::hasMatchTypeColumn();

        if ($hasMatchType) {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT id, target_url, status_code FROM {$wpdb->prefix}cel_redirects
                 WHERE source_url = %s AND (match_type = 'exact' OR match_type IS NULL)
                 LIMIT 1",
                $path
            ), ARRAY_A);
        } else {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT id, target_url, status_code FROM {$wpdb->prefix}cel_redirects
                 WHERE source_url = %s LIMIT 1",
                $path
            ), ARRAY_A);
        }

        if ($row) {
            return [
                'id'          => (int) $row['id'],
                'target_url'  => $row['target_url'],
                'status_code' => (int) $row['status_code'],
            ];
        }

        if (! $hasMatchType) {
            return null;
        }

        $prefixRule = $wpdb->get_row($wpdb->prepare(
            "SELECT id, source_url, target_url, status_code FROM {$wpdb->prefix}cel_redirects
             WHERE match_type = 'prefix' AND LEFT(%s, CHAR_LENGTH(source_url)) = source_url
             ORDER BY CHAR_LENGTH(source_url) DESC, id ASC
             LIMIT 1",
            $path
        ), ARRAY_A);

        if (is_array($prefixRule)) {
            return $this->buildPrefixMatch($prefixRule, $path);
        }

        $regexRules = $wpdb->get_results(
            "SELECT id, source_url, target_url, status_code FROM {$wpdb->prefix}cel_redirects
             WHERE match_type = 'regex'
             ORDER BY id ASC",
            ARRAY_A
        );

        if (! is_array($regexRules)) {
            return null;
        }

        foreach ($regexRules as $rule) {
            $rule['pattern'] = $rule['source_url'] ?? '';

            $match = $this->buildRegexMatch($rule, $path);
            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }

    /**
     * @param array{id:int, source:string, target_url:string, status_code:int}|array{id:int, source_url:string, target_url:string, status_code:int} $rule
     * @return array{id:int, target_url:string, status_code:int}
     */
    private function buildPrefixMatch(array $rule, string $path): array
    {
        $source    = (string) ($rule['source'] ?? $rule['source_url'] ?? '');
        $remainder = substr($path, strlen($source));

        // Keep any query string / fragment from the target intact by inserting
        // the remaining request path before them.
        $target   = (string) $rule['target_url'];
        $fragment = '';
        $query    = '';

        if (str_contains($target, '#')) {
            [$target, $fragment] = explode('#', $target, 2);
            $fragment = '#' . $fragment;
        }
        if (str_contains($target, '?')) {
            [$target, $query] = explode('?', $target, 2);
            $query = '?' . $query;
        }

        $targetUrl = rtrim($target, '/') . '/' . ltrim($remainder, '/') . $query . $fragment;

        return [
            'id'          => (int) $rule['id'],
            'target_url'  => $targetUrl,
            'status_code' => (int) $rule['status_code'],
        ];
    }

    /**
     * @param array{id:int, pattern:string, target_url:string, status_code:int}|array{id:int, source_url:string, target_url:string, status_code:int} $rule
     * @return array{id:int, target_url:string, status_code:int}|null
     */
    private function buildRegexMatch(array $rule, string $path): ?array
    {
        $pattern = self::compileRegexPattern((string) ($rule['pattern'] ?? $rule['source_url'] ?? ''));

        if (! @preg_match($pattern, $path, $matches)) {
            return null;
        }

        // Substitute backreferences ($0, $1, $2, ...) in a single pass so
        // multi-digit references like $10 are not corrupted by replacing $1.
        $targetUrl = preg_replace_callback(
            '/\$(\d+)/',
            static function (array $ref) use ($matches): string {
                $index = (int) $ref[1];
                if (! array_key_exists($index, $matches)) {
                    return '';
                }

                return (string) $matches[$index];
            },
            (string) $rule['target_url']
        ) ?? (string) $rule['target_url'];

        return [
            'id'          => (int) $rule['id'],
            'target_url'  => $targetUrl,
            'status_code' => (int) $rule['status_code'],
        ];
    }

    /**
     * Invalidate the compiled redirect map cache.
     */
    public static function invalidateCache(): void
    {
        delete_transient(self::CACHE_KEY);
    }

    /**
     * Wrap a user-supplied PCRE pattern in `#` delimiters without corrupting
     * already-escaped `\#` sequences.
     */
    private static function compileRegexPattern(string $pattern): string
    {
        $escaped = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)#/', '$1\\#', $pattern);
        return '#' . ($escaped ?? $pattern) . '#';
    }

    /**
     * Normalise a request URI: strip query strings, URL-decode, ensure leading and trailing slash.
     */
    private function normalise(string $uri): string
    {
        return self::normalisePath($uri);
    }

    private static function normalisePath(string $uri): string
    {
        $trimmed = trim($uri);
        if ($trimmed === '') {
            return '/';
        }

        $parsed = wp_parse_url($trimmed);
        $path   = is_array($parsed) && isset($parsed['path']) ? (string) $parsed['path'] : $trimmed;
        $path   = rawurldecode($path);

        if ($path === '') {
            return '/';
        }

        if (! str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        return rtrim($path, '/') . '/';
    }

    // ── CRUD (used by admin) ─────────────────────────────────────────

    /**
     * @return array<object>
     */
    public static function getAll(int $limit = 100, int $offset = 0): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}cel_redirects ORDER BY updated_at DESC LIMIT %d OFFSET %d",
            $limit,
            $offset
        ));
    }

    public static function countAll(): int
    {
        global $wpdb;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}cel_redirects");
    }

    /**
     * Add a redirect rule.
     *
     * @param string $source    Source URL path (exact), prefix, or regex pattern.
     * @param string $target    Target URL.
     * @param int    $code      HTTP status code (301, 302, 307, 308).
     * @param string $matchType Match type: 'exact', 'prefix', or 'regex'.
     * @return true on success.
     * @throws \InvalidArgumentException on validation failure.
     */
    public static function add(string $source, string $target, int $code = 301, string $matchType = 'exact'): bool
    {
        if (! in_array($matchType, ['exact', 'prefix', 'regex'], true)) {
            $matchType = 'exact';
        }

        if (! in_array($code, [301, 302, 307, 308], true)) {
            throw new \InvalidArgumentException(
                __('Invalid redirect status code.', 'celestial-sitemap')
            );
        }

        // Normalise source for exact/prefix matches (including URL-decoding
        // percent-encoded multibyte paths so they match normalise() at runtime).
        if ($matchType !== 'regex') {
            $source = self::normalisePath($source);
            if ($source === '/' || $source === '') {
                throw new \InvalidArgumentException(
                    __('Source URL cannot be empty or the site root "/".', 'celestial-sitemap')
                );
            }
        } else {
            $source = trim($source);
            if ($source === '') {
                throw new \InvalidArgumentException(
                    __('Invalid regex pattern.', 'celestial-sitemap')
                );
            }
        }

        // Validate target URL: only http(s) or root-relative paths are allowed.
        $target = trim($target);
        if ($target === '' || preg_match('/[\x00-\x1F\x7F]/', $target)) {
            throw new \InvalidArgumentException(
                __('Invalid target URL.', 'celestial-sitemap')
            );
        }
        if (str_starts_with($target, '//')) {
            throw new \InvalidArgumentException(
                __('Invalid target URL.', 'celestial-sitemap')
            );
        }
        if (! str_starts_with($target, '/')) {
            $scheme = strtolower((string) wp_parse_url($target, PHP_URL_SCHEME));
            $host   = (string) wp_parse_url($target, PHP_URL_HOST);
            if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
                throw new \InvalidArgumentException(
                    __('Invalid target URL.', 'celestial-sitemap')
                );
            }
        }

        // Validate regex pattern
        if ($matchType === 'regex') {
            $testPattern = self::compileRegexPattern($source);
            if (@preg_match($testPattern, '') === false) {
                throw new \InvalidArgumentException(
                    __('Invalid regex pattern.', 'celestial-sitemap')
                );
            }
        }

        // Reject duplicate source
        global $wpdb;
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}cel_redirects WHERE source_url = %s LIMIT 1",
            $source
        ));
        if ($exists !== null) {
            throw new \InvalidArgumentException(
                __('A redirect for this source URL already exists.', 'celestial-sitemap')
            );
        }

        self::assertNoRedirectLoop($source, $target, $matchType);

        // Build insert data — handle missing match_type column gracefully
        $insertData = [
            'source_url'  => $source,
            'target_url'  => $target,
            'status_code' => $code,
        ];
        $insertFormats = ['%s', '%s', '%d'];

        // Check if match_type column exists before including it
        if (self::hasMatchTypeColumn()) {
            $insertData['match_type'] = $matchType;
            $insertFormats[] = '%s';
        }

        $result = (bool) $wpdb->insert(
            $wpdb->prefix . 'cel_redirects',
            $insertData,
            $insertFormats
        );

        if ($result) {
            self::invalidateCache();
        }

        return $result;
    }

    private static function assertNoRedirectLoop(string $source, string $target, string $matchType): void
    {
        $manager = new self();

        foreach (self::buildLoopCheckPaths($source, $matchType) as $path) {
            $targetUrl = $manager->previewRuleTargetUrl($source, $target, $matchType, $path);
            if ($targetUrl === null || $targetUrl === '') {
                continue;
            }

            // External destinations leave this site and cannot loop back via local rules,
            // even when their path happens to match the source path.
            if ($manager->isExternalRedirectTarget($targetUrl)) {
                continue;
            }

            $targetPath = $manager->normalise($targetUrl);
            if ($targetPath === $path) {
                throw new \InvalidArgumentException(
                    __('Source and target resolve to the same URL.', 'celestial-sitemap')
                );
            }

            // Follow the existing redirect chain (up to a safe hop limit) and
            // reject if it returns to the new source path.
            $seen        = [$path => true];
            $currentPath = $targetPath;

            for ($hop = 0; $hop < 10; $hop++) {
                if (isset($seen[$currentPath])) {
                    throw new \InvalidArgumentException(
                        __('This redirect would create a loop: the target already redirects back to the source.', 'celestial-sitemap')
                    );
                }
                $seen[$currentPath] = true;

                $next = $manager->findRedirect($currentPath);
                if ($next === null) {
                    break;
                }

                $nextUrl = (string) $next['target_url'];
                if ($manager->isExternalRedirectTarget($nextUrl)) {
                    break;
                }

                $nextPath = $manager->normalise($nextUrl);
                if (isset($seen[$nextPath])) {
                    throw new \InvalidArgumentException(
                        __('This redirect would create a loop: the target already redirects back to the source.', 'celestial-sitemap')
                    );
                }

                $currentPath = $nextPath;
            }
        }
    }

    private function isExternalRedirectTarget(string $targetUrl): bool
    {
        $host = (string) wp_parse_url($targetUrl, PHP_URL_HOST);
        if ($host === '') {
            return false; // Root-relative target.
        }

        $homeHost = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
        if ($homeHost === '') {
            return false;
        }

        return strcasecmp($host, $homeHost) !== 0;
    }

    /**
     * @return list<string>
     */
    private static function buildLoopCheckPaths(string $source, string $matchType): array
    {
        if ($matchType === 'exact') {
            return [$source];
        }

        if ($matchType === 'prefix') {
            return [
                $source,
                rtrim($source, '/') . '/cel-loop-check/',
            ];
        }

        $samplePath = self::buildRegexLoopCheckPath($source);

        return $samplePath !== null ? [$samplePath] : [];
    }

    private static function buildRegexLoopCheckPath(string $pattern): ?string
    {
        $sample = preg_replace('/^\^|\$$/', '', $pattern) ?? $pattern;

        $sample = preg_replace_callback('/\(([^()]+)\)/', static function (array $matches): string {
            $group = $matches[1];

            if (str_contains($group, '\\d') || str_contains($group, '[0-9]')) {
                return '123';
            }

            return 'sample';
        }, $sample) ?? $sample;

        $sample = preg_replace('/\[[^][]+\]\+?/', 'sample', $sample) ?? $sample;
        $sample = preg_replace('/\\\\([\/._-])/', '$1', $sample) ?? $sample;

        if ($sample === '' || preg_match('/[\\^$*+?{}\[\]|]/', $sample)) {
            return null;
        }

        return rtrim($sample, '/') . '/';
    }

    private function previewRuleTargetUrl(string $source, string $target, string $matchType, string $path): ?string
    {
        if ($matchType === 'exact') {
            if ($path !== $source) {
                return null;
            }

            return $target;
        }

        if ($matchType === 'prefix') {
            if (! str_starts_with($path, $source)) {
                return null;
            }

            $match = $this->buildPrefixMatch([
                'id'          => 0,
                'source'      => $source,
                'target_url'  => $target,
                'status_code' => 301,
            ], $path);

            return $match['target_url'];
        }

        $match = $this->buildRegexMatch([
            'id'          => 0,
            'pattern'     => $source,
            'target_url'  => $target,
            'status_code' => 301,
        ], $path);

        return $match === null ? null : $match['target_url'];
    }

    public static function delete(int $id): bool
    {
        global $wpdb;
        $result = (bool) $wpdb->delete($wpdb->prefix . 'cel_redirects', ['id' => $id], ['%d']);

        if ($result) {
            self::invalidateCache();
        }

        return $result;
    }

    /**
     * Check if the match_type column exists in the redirects table.
     * Result is cached statically for the duration of the request.
     */
    private static function hasMatchTypeColumn(): bool
    {
        static $has = null;
        if ($has !== null) {
            return $has;
        }

        global $wpdb;
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$wpdb->prefix}cel_redirects");
        $has = in_array('match_type', $columns, true);
        return $has;
    }
}
