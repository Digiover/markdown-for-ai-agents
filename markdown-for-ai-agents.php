<?php
/**
 * Plugin Name: Markdown for AI Agents
 * Description: Serve clean Markdown versions of WordPress content to AI agents using HTTP content negotiation.
 * Version: 1.0.2
 * Author: Selvakumar Duraipandian, changes by Jan Reilink
 * Author URI: https://github.com/selvasudar
 * Text Domain: markdown-for-ai-agents
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.9
 * Tested up to: 7.2
 * Requires PHP: 7.4
 * Update URI: false
 *
 * Fork of Markdown for AI Agents 1.0.0. Changes in 1.0.1 (Jan Reilink, 2026-12-25):
 *  - only the main content (<main>, else <article>, else <body>) is converted, with the page title and URL on top;
 *    header, navigation, breadcrumbs, sidebar, footer, forms, buttons, ads, font size menu, share button, support
 *    line, table of contents and related posts are removed (filter markdown_for_ai_agents_remove_selectors);
 *  - no "Undefined variable $markdown" warning and no wrong X-Markdown-Tokens header (it was always 1);
 *  - Vary: Accept is added to the existing Vary header (also on the HTML version), instead of replacing it;
 *  - Update URI: false, so an update of the original plugin cannot overwrite these changes.
 * Changes in 1.0.2 (Jan Reilink, 2026-12-30):
 *  - Markdown responses send Cache-Control: private, no-store and define DONOTCACHEPAGE, so page caches that
 *    ignore Vary: Accept do not store the Markdown version and serve it to browsers.
 * Cache Enabler serves its cached HTML to any request that accepts text/html, before plugins load: see the
 * wp-config.php snippet in the README (https://github.com/Digiover/markdown-for-ai-agents).
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Custom Autoloader for bundled League\HTMLToMarkdown library.
 */
spl_autoload_register(function ($class) {
    $prefix = 'League\\HTMLToMarkdown\\';
    $base_dir = plugin_dir_path(__FILE__) . 'includes/lib/HtmlToMarkdown/';

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relative_class = substr($class, $len);
    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';

    if (file_exists($file)) {
        require_once $file;
    }
});

/**
 * Class Markdown_For_AI_Agents
 * Handles content negotiation to serve Markdown content when requested.
 */
class Markdown_For_AI_Agents {

    /**
     * Class names (without dot) and ids (with #) of elements that are removed before conversion.
     * Tags such as nav, aside, footer, form and button are removed by tag name (REMOVE_TAGS).
     */
    const REMOVE_SELECTORS = [
        // breadcrumbs (Astra, Yoast, Rank Math, GeneratePress)
        'ast-breadcrumbs-wrapper', 'breadcrumbs', 'yoast-breadcrumbs', 'rank-math-breadcrumb', '#breadcrumbs',
        // own plugins: font size menu, share button and support line, table of contents, ads
        'saotn-fr', 'saotn-fr-auto', 'saotn-share', 'saotn-share-support', 'saotn-toc', 'wp-block-saotn-adsense-block',
        'adsbygoogle', 'google-auto-placed',
        // theme parts inside <main>
        'ast-single-related-posts-container', 'post-navigation', 'comments-area', '#comments', 'screen-reader-text',
        'skip-link', 'sharedaddy', 'jp-relatedposts',
    ];

    const REMOVE_TAGS = ['script', 'style', 'noscript', 'template', 'svg', 'iframe', 'form', 'button', 'input',
        'select', 'textarea', 'nav', 'aside', 'footer', 'ins'];

    /**
     * Initialize the plugin by hooking into template_redirect.
     */
    public function __construct() {
        add_action('template_redirect', [$this, 'handle_markdown_request']);
    }

    /**
     * Intercept request and serve Markdown if requested via Accept header.
     */
    public function handle_markdown_request() {
        if (!$this->is_eligible_content()) {
            return;
        }

        // The same URL has an HTML and a Markdown version: tell caches to keep them apart.
        header('Vary: Accept', false);

        if (!$this->is_markdown_requested()) {
            return;
        }

        // Send the headers now: the conversion runs in an output buffer callback, where headers cannot be sent.
        header('Content-Type: text/markdown; charset=utf-8');
        header('X-Markdown-Generator: Markdown for AI Agents');

        // Many page caches (and CDNs) ignore Vary: Accept. Keep the Markdown version out of every cache, so it is
        // never served to a browser. DONOTCACHEPAGE is honoured by Cache Enabler, WP Super Cache, W3 Total Cache
        // and others.
        header('Cache-Control: private, no-store');
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }

        add_filter('template_include', function ($template) {
            ob_start([$this, 'convert_buffer_to_markdown']);
            return $template;
        });

        add_action('shutdown', function () {
            if (ob_get_level() > 0) {
                ob_end_flush();
            }
        }, 0);
    }

    /**
     * Detect if text/markdown is in the Accept header.
     */
    private function is_markdown_requested() {
        $accept = isset($_SERVER['HTTP_ACCEPT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT'])) : '';
        return stripos($accept, 'text/markdown') !== false;
    }

    /**
     * Check if the current request is for eligible content (singular posts/pages and the home page).
     */
    private function is_eligible_content() {
        return (
            (is_singular() || is_front_page() || is_home()) &&
            !is_admin() &&
            !wp_is_json_request() &&
            !is_feed() &&
            !is_embed()
        );
    }

    /**
     * Returns the HTML of the main content with the noise removed, or '' when the page cannot be parsed.
     */
    private function extract_main_html($html) {
        if (!class_exists('DOMDocument')) {
            return '';
        }
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return '';
        }

        $xpath = new DOMXPath($doc);
        $root = $xpath->query('//main')->item(0);
        if (!$root) {
            $root = $xpath->query('//article')->item(0);
        }
        if (!$root) {
            $root = $doc->getElementsByTagName('body')->item(0);
        }
        if (!$root) {
            return '';
        }

        $remove = [];
        foreach (self::REMOVE_TAGS as $tag) {
            foreach ($xpath->query('.//' . $tag, $root) as $node) {
                $remove[] = $node;
            }
        }
        // <header> elements, except the article header that holds the h1
        foreach ($xpath->query('.//header[not(contains(concat(" ", normalize-space(@class), " "), " entry-header "))]', $root) as $node) {
            $remove[] = $node;
        }
        /**
         * Filters the class names (without dot) and ids (with #) of elements removed before conversion.
         *
         * @param string[] $selectors
         */
        $selectors = (array) apply_filters('markdown_for_ai_agents_remove_selectors', self::REMOVE_SELECTORS);
        foreach ($selectors as $selector) {
            $selector = trim((string) $selector);
            if ($selector === '' || preg_match('/[^A-Za-z0-9_#-]/', $selector)) {
                continue;
            }
            $query = $selector[0] === '#'
                ? './/*[@id="' . substr($selector, 1) . '"]'
                : './/*[contains(concat(" ", normalize-space(@class), " "), " ' . $selector . ' ")]';
            foreach ($xpath->query($query, $root) as $node) {
                $remove[] = $node;
            }
        }
        foreach ($remove as $node) {
            if ($node->parentNode) {
                $node->parentNode->removeChild($node);
            }
        }

        // An image and its caption become separate paragraphs instead of text glued to the image
        foreach (iterator_to_array($xpath->query('.//figure/img | .//figure/a[img]', $root)) as $image) {
            $p = $doc->createElement('p');
            $image->parentNode->replaceChild($p, $image);
            $p->appendChild($image);
        }
        foreach (iterator_to_array($xpath->query('.//figcaption', $root)) as $caption) {
            $p = $doc->createElement('p');
            while ($caption->firstChild) {
                $p->appendChild($caption->firstChild);
            }
            $caption->parentNode->replaceChild($p, $caption);
        }

        return (string) $doc->saveHTML($root);
    }

    /**
     * This callback receives the full HTML of the page.
     */
    public function convert_buffer_to_markdown($html) {
        // 1. Ensure the converter library is available
        if (!class_exists('League\HTMLToMarkdown\HtmlConverter')) {
            return $html; // Fallback to HTML if library is missing
        }

        // 2. Only the main content, without theme and plugin noise
        $main = $this->extract_main_html($html);
        if ($main === '') {
            $main = $html;
        }

        // 3. Configure the converter
        $converter = new \League\HTMLToMarkdown\HtmlConverter([
            'header_style' => 'atx',
            'strip_tags'   => true,
            'remove_nodes' => 'head nav footer aside script style noscript form button',
        ]);

        // 4. Convert the captured HTML to Markdown
        $markdown = $converter->convert($main);

        // 5. Outside code blocks: plain characters instead of HTML entities (&lt; and &gt; stay, so text is not
        //    read as HTML) and no single leading space left over from the HTML layout
        $parts = preg_split('/(^```.*?^```[ \t]*$)/ms', $markdown, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if (strpos($part, '```') === 0) {
                continue;
            }
            $part = str_replace(['&amp;', '&quot;', '&#039;', '&#39;', '&nbsp;', "\xC2\xA0"], ['&', '"', "'", "'", ' ', ' '], $part);
            $parts[$i] = preg_replace('/^ (?=\S)/m', '', $part);
        }
        $markdown = implode('', $parts);

        // 6. Normalize whitespace to reduce token usage
        $markdown = preg_replace('/\h+$/m', '', $markdown);
        $markdown = preg_replace('/(\r?\n){3,}/', "\n\n", $markdown);
        $markdown = trim($markdown);

        // 7. Title and URL on top, so the source stays clear when the text is used elsewhere
        if (strpos($markdown, '# ') !== 0) {
            $markdown = '# ' . wp_strip_all_tags(wp_get_document_title()) . "\n\n" . $markdown;
        }
        $url = is_singular() ? get_permalink() : home_url('/');
        $markdown = preg_replace('/^(# [^\n]*)\n/', "$1\n\nURL: " . esc_url_raw($url) . "\n", $markdown, 1);

        return $markdown . "\n";
    }
}

// Initialize the plugin
new Markdown_For_AI_Agents();
