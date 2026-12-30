<?php
/**
 * Plugin Name: Markdown for AI Agents
 * Description: Serve clean Markdown versions of WordPress content to AI agents using HTTP content negotiation.
 * Version: 1.0.0
 * Author: Selvakumar Duraipandian
 * Author URI: https://github.com/selvasudar
 * Text Domain: markdown-for-ai-agents
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.9
 * Tested up to: 7.1
 * Requires PHP: 7.4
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
     * Initialize the plugin by hooking into template_redirect.
     */
    public function __construct() {
        add_action('template_redirect', [$this, 'handle_markdown_request']);
    }

    /**
     * Intercept request and serve Markdown if requested via Accept header.
     */
    public function handle_markdown_request() {
        // Check both conditions: Is it a Markdown request AND is it a valid post/page?
        if (!$this->is_markdown_requested() || !$this->is_eligible_content()) {
            return;
        }

        /**
         * Use WordPress 6.9+ template enhancement output buffer.
         * This is the standardized way to modify the entire response output.
         */
        add_filter('template_include', function($template) {
            ob_start([$this, 'convert_buffer_to_markdown']);
            return $template;
        });
        
        add_action('shutdown', function() {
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
        return strpos($accept, 'text/markdown') !== false;
    }

    /**
     * Check if the current request is for eligible content (singular posts/pages).
     */
    private function is_eligible_content() {
        return (
            is_singular() &&
            !is_admin() &&
            !wp_is_json_request()
        );
    }

    /**
     * This callback receives the full HTML of the page.
     */
    public function convert_buffer_to_markdown($html) {
        // 1. Ensure the converter library is available
        if (!class_exists('League\HTMLToMarkdown\HtmlConverter')) {
            return $html; // Fallback to HTML if library is missing
        }

        // 2. Configure the converter
        $converter = new \League\HTMLToMarkdown\HtmlConverter([
            'header_style' => 'atx',
            'strip_tags'   => true,
            'remove_nodes' => 'nav footer script style', // Optional: removes noise for AI
        ]);

        // 3. Convert the captured HTML to Markdown
        $markdown = $converter->convert($html);

        // 4. Normalize whitespace to reduce token usage
        // Remove trailing whitespace from each line
        $markdown = preg_replace('/\h+$/m', '', $markdown);
        // Reduce 3 or more consecutive newlines to 2
        $markdown = preg_replace('/(\r?\n){3,}/', "\n\n", $markdown);
        $markdown = trim($markdown);

        // 5. Set the HTTP headers for the AI Agent
        header('Content-Type: text/markdown; charset=utf-8');
        header('Vary: Accept');
        header('X-Markdown-Generator: ' . __('Markdown for AI Agents', 'markdown-for-ai-agents'));

        // 6. Calculate and send word count header
        $word_count = str_word_count(wp_strip_all_tags($markdown));
        header('X-Markdown-Word-Count: ' . absint($word_count));

        // 7. Return the Markdown
        return $markdown;
    }
}

// Initialize the plugin
new Markdown_For_AI_Agents();