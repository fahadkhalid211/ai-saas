<?php
/**
 * Plugin Name:       Crescelo – AI Chatbot, Website Scraper & Customer Support Assistant
 * Plugin URI:        https://crescelo.com
 * Description:       Add the Crescelo AI chatbot to your site and train it on your pages, posts, WooCommerce products, custom post types and documents, with a setup wizard and real-time sync.
 * Version:           2.3.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Crescelo
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       crescelo
 *
 * @package Crescelo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CRESCELO_PLUGIN_VERSION', '2.3.0' );
define( 'CRESCELO_PLUGIN_FILE', __FILE__ );
define( 'CRESCELO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CRESCELO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CRESCELO_DEFAULT_HOST', 'https://crescelo.com' );

/**
 * Read a plugin option, falling back to the pre-2.2 `ai_assistant_*` name.
 *
 * @param string $key     Option key without prefix.
 * @param mixed  $fallback Value returned when the option is unset.
 * @return mixed
 */
function crescelo_get_option( $key, $fallback = false ) {
	$primary = get_option( 'crescelo_' . $key, null );
	if ( null !== $primary ) {
		return $primary;
	}
	$legacy = get_option( 'ai_assistant_' . $key, null );
	if ( null !== $legacy ) {
		return $legacy;
	}
	return $fallback;
}

/**
 * Update a plugin option.
 *
 * @param string $key   Option key without prefix.
 * @param mixed  $value New value.
 * @return bool
 */
function crescelo_update_option( $key, $value ) {
	return update_option( 'crescelo_' . $key, $value );
}

/**
 * Delete a plugin option under both the current and the legacy name.
 *
 * @param string $key Option key without prefix.
 */
function crescelo_delete_option( $key ) {
	delete_option( 'crescelo_' . $key );
	delete_option( 'ai_assistant_' . $key );
}

/**
 * Forget the connection credentials (used by both disconnect paths).
 */
function crescelo_forget_connection() {
	foreach ( array( 'id', 'assistant_name', 'api_key', 'site_secret', 'account_email', 'connected_at' ) as $key ) {
		crescelo_delete_option( $key );
	}
}

require_once CRESCELO_PLUGIN_DIR . 'includes/class-crescelo-client.php';
require_once CRESCELO_PLUGIN_DIR . 'includes/class-site-scanner.php';
require_once CRESCELO_PLUGIN_DIR . 'includes/class-wizard-controller.php';
require_once CRESCELO_PLUGIN_DIR . 'includes/class-live-api.php';
require_once CRESCELO_PLUGIN_DIR . 'includes/class-sync-hooks.php';
require_once CRESCELO_PLUGIN_DIR . 'includes/class-woocommerce-admin.php';
require_once CRESCELO_PLUGIN_DIR . 'includes/class-crescelo-ai-assistant.php';

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage.
 */
function crescelo_declare_hpos_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'crescelo_declare_hpos_compatibility' );

add_action( 'plugins_loaded', array( 'Crescelo_AI_Assistant', 'instance' ) );
