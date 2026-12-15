<?php

declare(strict_types=1);

namespace CelestialSitemap\SEO;

use CelestialSitemap\Core\Options;
use CelestialSitemap\Schema\SchemaManager;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Unified head builder — centralized single-pass metadata generation.
 *
 * Architecture:
 *   1. collect() runs at `template_redirect` (priority 10) — resolves ALL
 *      metadata in one pass: verification tags, RSS discovery fallback,
 *      meta description, canonical/prev/next, OGP/Twitter Cards, and schema.
 *   2. outputHead() runs at `wp_head` (priority 1) — echoes the pre-built
 *      HTML fragment. No DB queries, no computation at render time.
 *
 * Distinguishes the site front page from a dedicated static posts page
 * (`page_for_posts`), strips HTML/shortcodes from auto-generated descriptions,
 * protects password-protected post content, and suppresses OGP on 404/search.
 *
 * Filters (all applied during collect phase):
 *  - `cel_head_title`        — resolved document title (string)
 *  - `cel_head_description`  — resolved meta description (string)
 *  - `cel_head_ogp`          — Open Graph / Twitter Card tag array (array<string,string>)
 *  - `cel_canonical_url`     — canonical URL (via CanonicalManager)
 *  - `cel_schema_*`          — structured data schemas (via SchemaManager)
 */
final class HeadManager
{
    private Options $opts;
    private CanonicalManager $canonical;
    private SchemaManager $schema;

    /** @var string|null Pre-built HTML fragment, populated by collect(). */
    private ?string $headHtml = null;

    /** @var string|null Cached description, shared between meta and OGP. */
    private ?string $cachedDescription = null;

    public function __construct(Options $opts, CanonicalManager $canonical, SchemaManager $schema)
    {
        $this->opts      = $opts;
        $this->canonical = $canonical;
        $this->schema    = $schema;
    }

    public function register(): void
    {
        // Title filters (must remain as filters, not part of head HTML)
        add_filter('pre_get_document_title', [$this, 'filterTitle'], 99);
        add_filter('document_title_parts', [$this, 'filterTitleParts'], 99);
        add_filter('document_title_separator', [$this, 'filterSeparator'], 99);

        // Robots directives via wp_robots filter (separate from head output)
        add_filter('wp_robots', [$this, 'filterRobotsDirectives'], 50);

        // Collect all metadata at template_redirect (after redirects, before output)
        add_action('template_redirect', [$this, 'collect'], 10);

        // Output pre-built head HTML at wp_head priority 1
        add_action('wp_head', [$this, 'outputHead'], 1);
    }

    // ── Collection phase (template_redirect) ────────────────────────

    /**
     * Resolve all head metadata in a single pass and build the HTML fragment.
     * Called at template_redirect, before any output begins.
     */
    public function collect(): void
    {
        $html = '';

        // 1. Search engine verification tags (front page only — GSC / Bing / etc.
        //    only check the home document for ownership proof).
        $html .= $this->buildVerificationTags();

        // 2. RSS auto-discovery link. Only emitted when the theme (or another
        //    plugin) has unhooked WordPress core's feed_links() — otherwise we
        //    would duplicate the tag.
        $html .= $this->buildFeedLink();

        // 3. Meta description
        $desc = $this->resolveDescription();
        if ($desc !== '') {
            $html .= '<meta name="description" content="' . esc_attr($desc) . '" />' . "\n";
        }

        // 4. Canonical + prev/next (delegated to CanonicalManager)
        $html .= $this->canonical->getCanonicalHtml();

        // 5. OGP + Twitter Card tags
        $ogp = $this->buildOgp();
        foreach ($ogp as $property => $content) {
            if ($content === '') {
                continue;
            }
            if (str_starts_with($property, 'twitter:')) {
                $html .= '<meta name="' . esc_attr($property) . '" content="' . esc_attr($content) . '" />' . "\n";
            } else {
                $html .= '<meta property="' . esc_attr($property) . '" content="' . esc_attr($content) . '" />' . "\n";
            }
        }

        // 6. Schema JSON-LD (delegated to SchemaManager)
        $html .= $this->schema->getSchemaHtml();

        $this->headHtml = $html;
    }

    // ── Output phase (wp_head) ──────────────────────────────────────

    /**
     * Echo the pre-built head HTML. If collect() hasn't run (edge case),
     * fall back to building inline.
     */
    public function outputHead(): void
    {
        if ($this->headHtml === null) {
            $this->collect();
        }

        echo $this->headHtml;
    }

    // ── Title ────────────────────────────────────────────────────────

    public function filterTitle(mixed $title): string
    {
        $title = is_scalar($title) ? (string) $title : '';
        if (is_singular()) {
            $id = (int) get_the_ID();
            if ($id === 0) {
                return $title;
            }
            $custom = (string) get_post_meta($id, '_cel_title', true);
            if ($custom !== '') {
                return (string) apply_filters('cel_head_title', $custom);
            }
        }
        return $title;
    }

    public function filterTitleParts(array $parts): array
    {
        if ($this->isSiteFrontPage()) {
            $custom = $this->opts->homepageTitle();
            if ($custom !== '') {
                $parts['title'] = $custom;
                unset($parts['tagline']);
            }
        } elseif (is_home()) {
            $postsPageId = (int) get_option('page_for_posts', 0);
            if ($postsPageId > 0) {
                $custom = (string) get_post_meta($postsPageId, '_cel_title', true);
                if ($custom !== '') {
                    $parts['title'] = $custom;
                }
            }
        }

        if (is_singular()) {
            $id = (int) get_the_ID();
            if ($id > 0) {
                $custom = (string) get_post_meta($id, '_cel_title', true);
                if ($custom !== '') {
                    $parts['title'] = $custom;
                }
            }
        }

        if (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            if ($term instanceof \WP_Term) {
                $custom = (string) get_term_meta($term->term_id, '_cel_title', true);
                if ($custom !== '') {
                    $parts['title'] = $custom;
                }
            }
        }

        $parts['title'] = (string) apply_filters('cel_head_title', $parts['title'] ?? '');

        return $parts;
    }

    public function filterSeparator(mixed $sep): string
    {
        // WordPress core already pads the separator with spaces in wp_get_document_title().
        $fallback = is_scalar($sep) ? (string) $sep : '-';
        $custom   = trim($this->opts->titleSeparator());
        return $custom !== '' ? $custom : $fallback;
    }

    /**
     * Determine whether the current view is the site's front page.
     *
     * Avoids misclassifying a dedicated static posts page (e.g. /blog/) where
     * is_home() is true while is_front_page() is false.
     */
    private function isSiteFrontPage(): bool
    {
        if (is_front_page()) {
            return true;
        }

        return is_home()
            && (int) get_option('page_for_posts', 0) === 0
            && (string) get_option('show_on_front', 'posts') !== 'page';
    }

    // ── Robots directives (via wp_robots filter) ─────────────────────

    /**
     * @param array<string,bool|string> $robots
     * @return array<string,bool|string>
     */
    public function filterRobotsDirectives(array $robots): array
    {
        if (is_singular()) {
            $robots['max-image-preview'] = 'large';
            $robots['max-snippet']       = '-1';
            $robots['max-video-preview'] = '-1';
        }
        return $robots;
    }

    // ── Search engine verification ───────────────────────────────────

    /**
     * Meta name attribute for each supported provider.
     * Each vendor specifies a different attribute name — Google uses
     * `google-site-verification`, Bing uses `msvalidate.01`, etc.
     */
    private const VERIFICATION_META_NAMES = [
        'google'    => 'google-site-verification',
        'bing'      => 'msvalidate.01',
        'yandex'    => 'yandex-verification',
        'baidu'     => 'baidu-site-verification',
        'naver'     => 'naver-site-verification',
        'pinterest' => 'p:domain_verify',
    ];

    private function buildVerificationTags(): string
    {
        if (! $this->isSiteFrontPage()) {
            return '';
        }

        $html = '';
        foreach (self::VERIFICATION_META_NAMES as $provider => $metaName) {
            $code = trim($this->opts->verificationCode($provider));
            if ($code === '') {
                continue;
            }
            $html .= '<meta name="' . esc_attr($metaName) . '" content="' . esc_attr($code) . '" />' . "\n";
        }
        return $html;
    }

    // ── RSS auto-discovery link ──────────────────────────────────────

    /**
     * Emit a <link rel="alternate" type="application/rss+xml"> tag on the
     * front page when WordPress core's feed_links() action has been removed.
     * Themes frequently unhook feed_links to strip unused attribute handlers,
     * which also removes the RSS discovery signal search engines look for.
     */
    private function buildFeedLink(): string
    {
        if (! $this->isSiteFrontPage()) {
            return '';
        }
        if (has_action('wp_head', 'feed_links') !== false) {
            return '';
        }

        $feedUrl = (string) get_bloginfo('rss2_url');
        if ($feedUrl === '') {
            return '';
        }

        $siteName = (string) get_bloginfo('name');
        $title    = $siteName !== '' ? sprintf('%s » Feed', $siteName) : 'Feed';

        return sprintf(
            '<link rel="alternate" type="application/rss+xml" title="%s" href="%s" />' . "\n",
            esc_attr($title),
            esc_url($feedUrl)
        );
    }

    // ── Meta Description ─────────────────────────────────────────────

    private function resolveDescription(): string
    {
        if ($this->cachedDescription !== null) {
            return $this->cachedDescription;
        }

        $desc = '';

        if (is_singular()) {
            $post = get_post();
            if (! $post) {
                $this->cachedDescription = '';
                return '';
            }

            $custom = (string) get_post_meta($post->ID, '_cel_description', true);
            if ($custom !== '') {
                $desc = $custom;
            } elseif (! post_password_required($post)) {
                $text = $post->post_excerpt !== '' ? $post->post_excerpt : $post->post_content;
                $text = wp_strip_all_tags(strip_shortcodes($text));
                $desc = $this->truncateDescription($text);
            }
        } elseif ($this->isSiteFrontPage()) {
            $custom = $this->opts->homepageDesc();
            if ($custom !== '') {
                $desc = $custom;
            } else {
                $desc = (string) get_bloginfo('description');
            }
        } elseif (is_home()) {
            $postsPageId = (int) get_option('page_for_posts', 0);
            if ($postsPageId > 0) {
                $desc = (string) get_post_meta($postsPageId, '_cel_description', true);
            }
        } elseif (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            if ($term instanceof \WP_Term) {
                $custom = (string) get_term_meta($term->term_id, '_cel_description', true);
                if ($custom !== '') {
                    $desc = $custom;
                } elseif ($term->description !== '') {
                    $desc = $this->truncateDescription(
                        wp_strip_all_tags(strip_shortcodes((string) $term->description))
                    );
                }
            }
        } elseif (is_author()) {
            $author = get_queried_object();
            if ($author instanceof \WP_User) {
                $bio = (string) get_the_author_meta('description', $author->ID);
                if ($bio !== '') {
                    $desc = $this->truncateDescription(
                        wp_strip_all_tags(strip_shortcodes($bio))
                    );
                }
            }
        }

        // Normalize embedded line breaks in custom/auto descriptions so meta content stays single-line.
        if ($desc !== '') {
            $desc = (string) preg_replace('/\s+/', ' ', trim($desc));
        }

        $this->cachedDescription = (string) apply_filters('cel_head_description', $desc);
        return $this->cachedDescription;
    }

    private function truncateDescription(string $text): string
    {
        $text = preg_replace('/\s+/', ' ', trim($text));
        if ($text === null) {
            return '';
        }
        if (mb_strlen($text) <= 160) {
            return $text;
        }
        $truncated = mb_substr($text, 0, 157);
        $lastSpace = function_exists('mb_strrpos')
            ? mb_strrpos($truncated, ' ')
            : strrpos($truncated, ' ');
        if ($lastSpace !== false && $lastSpace > 100) {
            $truncated = mb_substr($truncated, 0, $lastSpace);
        }
        return $truncated . '...';
    }

    // ── OGP ──────────────────────────────────────────────────────────

    /**
     * @return array<string,string>
     */
    private function buildOgp(): array
    {
        if (! $this->opts->ogpEnabled()) {
            return [];
        }

        // Do not emit OGP with a bogus homepage og:url on 404 or search pages.
        if (is_404() || is_search()) {
            return [];
        }

        $canonicalUrl = $this->canonical->resolve();

        $og = [];
        $og['og:locale']    = $this->normalizeOgpLocale((string) get_locale());
        $og['og:site_name'] = get_bloginfo('name');

        if (is_singular()) {
            $post           = get_post();
            $isArticle      = is_singular('post');
            $og['og:type']  = $isArticle ? 'article' : 'website';
            $og['og:title'] = wp_get_document_title();
            $og['og:url']   = $canonicalUrl !== '' ? $canonicalUrl : (string) get_permalink($post);

            $desc = $this->resolveDescription();
            if ($desc !== '') {
                $og['og:description'] = $desc;
            }

            $imageUrl = $this->resolveOgImage((int) get_the_ID());
            if ($imageUrl !== '') {
                $og['og:image']      = $imageUrl;
                $og['twitter:image'] = $imageUrl;
            }

            if ($isArticle) {
                $og['article:published_time'] = get_the_date('c', $post);
                $og['article:modified_time']  = get_the_modified_date('c', $post);
            }

            $og['twitter:card']  = ($imageUrl !== '') ? 'summary_large_image' : 'summary';
            $og['twitter:title'] = $og['og:title'];
            if (isset($og['og:description'])) {
                $og['twitter:description'] = $og['og:description'];
            }
        } else {
            $og['og:type']  = 'website';
            $og['og:title'] = wp_get_document_title();
            $og['og:url']   = $canonicalUrl !== '' ? $canonicalUrl : home_url('/');

            $desc = $this->resolveDescription();
            if ($desc !== '') {
                $og['og:description'] = $desc;
            }

            $defaultImage = $this->opts->ogpDefaultImage();
            if ($defaultImage !== '') {
                $og['og:image']      = $defaultImage;
                $og['twitter:image'] = $defaultImage;
            }

            $og['twitter:card']  = ($defaultImage !== '') ? 'summary_large_image' : 'summary';
            $og['twitter:title'] = $og['og:title'];
            if (isset($og['og:description'])) {
                $og['twitter:description'] = $og['og:description'];
            }
        }

        // Prevent output of invalid OGP (og:url is required by spec)
        if (empty($og['og:url'])) {
            return [];
        }

        $fbAppId = $this->opts->fbAppId();
        if ($fbAppId !== '') {
            $og['fb:app_id'] = $fbAppId;
        }

        $twitterSite = $this->opts->twitterSite();
        if ($twitterSite !== '') {
            $og['twitter:site'] = $twitterSite;
        }

        return (array) apply_filters('cel_head_ogp', $og);
    }

    /**
     * OGP expects language_TERRITORY (e.g. ja_JP). WordPress sometimes returns
     * a bare language code (e.g. "ja"), so map common ones to their default
     * territory.
     */
    private function normalizeOgpLocale(string $locale): string
    {
        $locale = str_replace('-', '_', trim($locale));
        if ($locale === '' || str_contains($locale, '_')) {
            return $locale;
        }

        $map = [
            'ja' => 'ja_JP',
            'en' => 'en_US',
            'zh' => 'zh_CN',
            'ko' => 'ko_KR',
            'de' => 'de_DE',
            'fr' => 'fr_FR',
            'es' => 'es_ES',
            'it' => 'it_IT',
            'pt' => 'pt_BR',
            'ru' => 'ru_RU',
            'nl' => 'nl_NL',
            'sv' => 'sv_SE',
            'da' => 'da_DK',
            'fi' => 'fi_FI',
            'nb' => 'nb_NO',
            'pl' => 'pl_PL',
            'tr' => 'tr_TR',
            'cs' => 'cs_CZ',
            'hu' => 'hu_HU',
            'ro' => 'ro_RO',
            'el' => 'el_GR',
            'he' => 'he_IL',
            'ar' => 'ar_SA',
            'hi' => 'hi_IN',
            'th' => 'th_TH',
            'vi' => 'vi_VN',
            'id' => 'id_ID',
            'uk' => 'uk_UA',
            'bg' => 'bg_BG',
            'sk' => 'sk_SK',
            'hr' => 'hr_HR',
            'sr' => 'sr_RS',
            'ca' => 'ca_ES',
            'et' => 'et_EE',
            'lv' => 'lv_LV',
            'lt' => 'lt_LT',
            'sl' => 'sl_SI',
        ];

        return $map[strtolower($locale)] ?? $locale;
    }

    private function resolveOgImage(int $postId): string
    {
        $custom = (string) get_post_meta($postId, '_cel_og_image', true);
        if ($custom !== '') {
            return $custom;
        }

        if (has_post_thumbnail($postId)) {
            $src = wp_get_attachment_image_src(get_post_thumbnail_id($postId), 'large');
            if ($src) {
                return $src[0];
            }
        }

        return $this->opts->ogpDefaultImage();
    }
}
