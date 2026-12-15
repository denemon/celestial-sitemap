<?php

declare(strict_types=1);

namespace CelestialSitemap\SEO;

use CelestialSitemap\Core\Options;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Controls robots meta tags and robots.txt output.
 *
 * Per-post noindex: `_cel_noindex` post meta = '1'.
 * Per-term noindex: `_cel_noindex` term meta = '1'.
 * Global noindex:   plugin options for archives, tags, author, date, search.
 * Site visibility:  strips preview directives (`max-image-preview`, etc.) when
 *                   `noindex` is set or `blog_public` is '0'.
 * robots.txt:       appends `/sitemap.xml` or serves custom robots.txt content.
 *
 * Filter: `cel_robots_directives` allows third-party override of the robots array.
 */
final class RobotsManager
{
    private Options $opts;

    public function __construct(Options $opts)
    {
        $this->opts = $opts;
    }

    public function register(): void
    {
        add_filter('wp_robots', [$this, 'filterRobots'], 99);
        add_filter('robots_txt', [$this, 'filterRobotsTxt'], 99, 2);
    }

    /**
     * Filter the wp_robots array (WP 5.7+).
     *
     * @param array<string,bool|string> $robots
     * @return array<string,bool|string>
     */
    public function filterRobots(array $robots): array
    {
        $siteDiscouraged = (string) get_option('blog_public', '1') === '0';

        if ($this->shouldNoindex()) {
            $robots['noindex'] = true;
            $robots['follow']  = true;
            unset($robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview']);
        } elseif ($siteDiscouraged || ! empty($robots['noindex'])) {
            // Avoid emitting contradictory preview directives alongside noindex.
            unset($robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview']);
        }

        /**
         * @var array<string,bool|string> $robots Filtered robots directives.
         */
        return (array) apply_filters('cel_robots_directives', $robots);
    }

    private function shouldNoindex(): bool
    {
        // Per-post
        if (is_singular()) {
            $noindex = get_post_meta((int) get_the_ID(), '_cel_noindex', true);
            if ($noindex === '1') {
                return true;
            }
        }

        // Per-term
        if (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            if ($term instanceof \WP_Term) {
                $noindex = get_term_meta($term->term_id, '_cel_noindex', true);
                if ($noindex === '1') {
                    return true;
                }
            }
        }

        // Global rules
        if (is_date() && $this->opts->noindexDate()) {
            return true;
        }
        if (is_author() && $this->opts->noindexAuthor()) {
            return true;
        }
        if (is_search() && $this->opts->noindexSearch()) {
            return true;
        }
        if (is_tag() && $this->opts->noindexTags()) {
            return true;
        }
        if ((is_category() || is_tax()) && $this->opts->noindexArchives()) {
            return true;
        }

        return false;
    }

    /**
     * Filter robots.txt output.
     *
     * When custom robots.txt is enabled and content is non-empty, replaces
     * the entire WP-generated output with custom content. The sitemap URL
     * is auto-appended unless the custom content already contains a Sitemap
     * directive pointing to our sitemap.
     *
     * When disabled, falls back to WP default + sitemap URL append.
     *
     * WordPress passes $public as string ('0' or '1'), though other plugins or
     * tests may pass int or bool. Accept string|int|bool under strict_types=1.
     *
     * @param string          $output  Current robots.txt content.
     * @param string|int|bool $public  Truthy if blog is public, falsy otherwise.
     * @return string
     */
    public function filterRobotsTxt(string $output, string|int|bool $public): string
    {
        if (! (bool) $public) {
            return $output;
        }

        $sitemapUrl       = home_url('/sitemap.xml');
        $legacySitemapUrl = home_url('/cel-sitemap.xml');

        if ($this->opts->robotsTxtEnabled()) {
            $custom = $this->opts->robotsTxtContent();
            if ($custom !== '') {
                $output = $custom;

                // Ensure trailing newline for well-formed robots.txt
                if (! str_ends_with($output, "\n")) {
                    $output .= "\n";
                }

                // Auto-append sitemap URL only if not already present
                if (stripos($output, $sitemapUrl) === false && stripos($output, $legacySitemapUrl) === false) {
                    $output .= "\nSitemap: " . $sitemapUrl . "\n";
                }

                return $output;
            }
        }

        // Default: append sitemap URL to WP-generated output
        $output .= "\n# Celestial Sitemap v" . CEL_VERSION . "\n";
        $output .= 'Sitemap: ' . $sitemapUrl . "\n";

        return $output;
    }
}
