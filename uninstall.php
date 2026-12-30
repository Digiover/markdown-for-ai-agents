<?php
/**
 * Uninstall Handler
 * 
 * This file is run when the plugin is deleted from the WordPress admin plugins page.
 */

// If uninstall not called from WordPress, die
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// 8. Clean up options
delete_option('markdown_for_ai_agents_post_types');
