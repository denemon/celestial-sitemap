<?php

declare(strict_types=1);

namespace CelestialSitemap\SEO;

use CelestialSitemap\Core\Options;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Canonical URL management.
 *
 * Strategy:
 *  1. Per-post/term `_cel_canonical` meta overrides everything.
 *  2. Static front page & paginated archives → self-referencing canonical
 *     (supports both `paged` and static front-page `page` query vars).
 *  3. Dedicated static posts page (`page_for_posts`) → posts page permalink.
 *  4. Paginated singular (`<!--nextpage-->`) → delegated to wp_get_canonical_url().
 *  5. Taxonomies, CPT archives, author archives, and date archives (year/month/day).
 *
 * Filter: `cel_canonical_url` allows third-party override of the resolved URL.
 *
 * Output is handled by HeadManager (unified head builder).
 * This class provides resolve() and getCanonicalHtml() for HeadManager and SchemaManager.
 */
final class CanonicalManager
{
    private Options $opts;

    /** @var string|null Pre-resolved canonical URL (cached per request). */
    private ?string $resolvedUrl = null;

    public function __construct(Options $opts)
    {
        $this->opts = $opts;
    }

    /**
     * Register hooks. Only removes WP default rel_canonical.
     * Output is delegated to HeadManager via getCanonicalHtml().
     */
    public function register(): void
    {
        remove_action('wp_head', 'rel_canonical');
    }

    /**
     * Build canonical + prev/next HTML for the unified head builder.
     * All filters are applied. Result is a complete HTML fragment.
     */
    public function getCanonicalHtml(): string
    {
        $html = '';
        $url  = $this->resolve();

        if ($url !== '') {
            $html .= '<link rel="canonical" href="' . esc_url($url) . '" />' . "\n";
        }

        $html .= $this->buildPrevNextHtml();

        return $html;
    }

    /**
     * Resolve the canonical URL for the current request.
     * Result is cached per request.
     *
     * The `cel_canonical_url` filter is applied here so every consumer
     * (head output, OGP, etc.) receives the same resolved value.
     */
    public function resolve(): string
    {
        if ($this->resolvedUrl !== null) {
            return $this->resolvedUrl;
        }

        /** @var string $url Filtered canonical URL for the current request. */
        $url = (string) apply_filters('cel_canonical_url', $this->doResolve());

        $this->resolvedUrl = $url;
        return $this->resolvedUrl;
    }

    private function doResolve(): string
    {
        if (is_singular()) {
            $postId = (int) get_the_ID();
            if ($postId === 0) {
                return '';
            }
            $custom = (string) get_post_meta($postId, '_cel_canonical', true);
            if ($custom !== '') {
                return $custom;
            }
            return (string) wp_get_canonical_url($postId);
        }

        $paged = (int) get_query_var('paged', 0);

        if (is_front_page()) {
            $frontPage = max($paged, (int) get_query_var('page', 0));
            if ($frontPage > 1) {
                return (string) get_pagenum_link($frontPage);
            }
            return home_url('/');
        }

        if (is_home()) {
            if ($paged > 1) {
                return (string) get_pagenum_link($paged);
            }

            $postsPageId = (int) get_option('page_for_posts', 0);
            if ($postsPageId > 0) {
                $link = get_permalink($postsPageId);
                if ($link) {
                    return (string) $link;
                }
            }

            return home_url('/');
        }

        if (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            if ($term instanceof \WP_Term) {
                $custom = (string) get_term_meta($term->term_id, '_cel_canonical', true);
                if ($custom !== '') {
                    return $custom;
                }
                if ($paged > 1) {
                    return (string) get_pagenum_link($paged);
                }
                $link = get_term_link($term);
                return is_wp_error($link) ? '' : (string) $link;
            }
        }

        if (is_post_type_archive()) {
            $obj  = get_queried_object();
            $name = ($obj instanceof \WP_Post_Type) ? $obj->name : '';
            $link = $name !== '' ? get_post_type_archive_link($name) : false;
            if (! $link) {
                return '';
            }
            if ($paged > 1) {
                return (string) get_pagenum_link($paged);
            }
            return (string) $link;
        }

        if (is_author()) {
            $author = get_queried_object();
            if (! $author instanceof \WP_User) {
                return '';
            }
            if ($paged > 1) {
                return (string) get_pagenum_link($paged);
            }
            return get_author_posts_url($author->ID);
        }

        if (is_date()) {
            if ($paged > 1) {
                return (string) get_pagenum_link($paged);
            }
            $year  = (int) get_query_var('year', 0);
            $month = (int) get_query_var('monthnum', 0);
            $day   = (int) get_query_var('day', 0);
            if ($year > 0 && $month > 0 && $day > 0 && function_exists('get_day_link')) {
                return (string) get_day_link($year, $month, $day);
            }
            if ($year > 0 && $month > 0 && function_exists('get_month_link')) {
                return (string) get_month_link($year, $month);
            }
            if ($year > 0 && function_exists('get_year_link')) {
                return (string) get_year_link($year);
            }
        }

        return '';
    }

    private function buildPrevNextHtml(): string
    {
        $html = '';

        // Singular paginated posts (<!--nextpage-->). This runs at
        // template_redirect, before the loop sets up the global $page and
        // $numpages, so derive them from the post content and query vars.
        if (is_singular()) {
            $postId = (int) get_the_ID();
            if ($postId === 0) {
                return '';
            }

            $post = get_post($postId);
            if (! $post) {
                return '';
            }

            $content  = (string) ($post->post_content ?? '');
            $numpages = substr_count($content, '<!--nextpage-->') + 1;
            if ($numpages <= 1) {
                return '';
            }

            $page = max(1, (int) get_query_var('page', 1));
            $page = min($page, $numpages);

            if ($page > 1) {
                $prev = $this->singularPageUrl($postId, $page - 1);
                $html .= '<link rel="prev" href="' . esc_url($prev) . '" />' . "\n";
            }

            if ($page < $numpages) {
                $next = $this->singularPageUrl($postId, $page + 1);
                $html .= '<link rel="next" href="' . esc_url($next) . '" />' . "\n";
            }
            return $html;
        }

        // Archive pagination
        if (! is_archive() && ! is_home()) {
            return '';
        }

        global $wp_query;
        $maxPages = (int) $wp_query->max_num_pages;
        if ($maxPages <= 1) {
            return '';
        }

        $paged = max(1, (int) get_query_var('paged', 1));

        if ($paged > 1) {
            $html .= '<link rel="prev" href="' . esc_url((string) get_pagenum_link($paged - 1)) . '" />' . "\n";
        }

        if ($paged < $maxPages) {
            $html .= '<link rel="next" href="' . esc_url((string) get_pagenum_link($paged + 1)) . '" />' . "\n";
        }

        return $html;
    }

    /**
     * Build a paginated singular post URL that works with both
     * pretty permalinks and default (?p=123) permalink structures.
     */
    private function singularPageUrl(int $postId, int $pageNum): string
    {
        $permalink = get_permalink($postId);
        if (! $permalink) {
            return '';
        }

        if ($pageNum <= 1) {
            return (string) $permalink;
        }

        if (get_option('permalink_structure')) {
            $parts = explode('?', (string) $permalink, 2);
            $url   = trailingslashit($parts[0]) . $pageNum . '/';
            if (isset($parts[1])) {
                $url .= '?' . $parts[1];
            }
            return $url;
        }

        return add_query_arg('page', $pageNum, (string) $permalink);
    }
}
