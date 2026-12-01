<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Removes every option and transient Crescelo stored, including connection
 * credentials, on every site of a multisite network. Content already sent to
 * the Crescelo service is managed from the Crescelo dashboard.
 *
 * @package Crescelo
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete this plugin's options and transients on the current site.
 */
function crescelo_uninstall_site() {
	global $wpdb;

	$keys = array(
		'host_url',
		'id',
		'api_key',
		'site_secret',
		'account_email',
		'assistant_name',
		'connected_at',
		'enabled',
		'wizard_completed',
		'allowed_post_types',
		'excluded_taxonomies',
		'scrape_include_meta',
		'scrape_include_taxonomies',
		'scrape_include_excerpt',
		'scrape_method',
		'batch_size',
		'auto_sync',
		'ecommerce_enabled',
		'allow_order_cancellation',
		'website_type',
		'objective',
		'features',
		'last_scraped',
		'scrape_stats',
		'db_version',
	);

	foreach ( $keys as $key ) {
		delete_option( 'crescelo_' . $key );
		delete_option( 'ai_assistant_' . $key ); // Pre-2.2 option names.
	}

	// Transients with dynamic names (one-click connect state tokens, per-user notices).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup on uninstall.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_crescelo_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_crescelo_' ) . '%'
		)
	);
}

if ( is_multisite() ) {
	$crescelo_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $crescelo_site_ids as $crescelo_site_id ) {
		switch_to_blog( $crescelo_site_id );
		crescelo_uninstall_site();
		restore_current_blog();
	}
} else {
	crescelo_uninstall_site();
}
