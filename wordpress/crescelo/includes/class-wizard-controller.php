<?php
/**
 * Onboarding Wizard and Scraper Controller
 *
 * Secure AJAX endpoints for the setup wizard and the website scraper.
 * Every handler requires the `manage_options` capability and a valid nonce.
 *
 * @package Crescelo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AJAX handlers for the admin screens.
 */
class Crescelo_Wizard_Controller {

	/**
	 * Content extractor.
	 *
	 * @var Crescelo_Site_Scanner
	 */
	private $scanner;

	/**
	 * API client.
	 *
	 * @var Crescelo_Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param Crescelo_Site_Scanner $scanner Content extractor.
	 * @param Crescelo_Client       $client  API client.
	 */
	public function __construct( Crescelo_Site_Scanner $scanner, Crescelo_Client $client ) {
		$this->scanner = $scanner;
		$this->client  = $client;

		add_action( 'wp_ajax_crescelo_wizard_scan', array( $this, 'ajax_scan_site' ) );
		add_action( 'wp_ajax_crescelo_wizard_register', array( $this, 'ajax_register_assistant' ) );
		add_action( 'wp_ajax_crescelo_wizard_sync_batch', array( $this, 'ajax_sync_batch' ) );
		add_action( 'wp_ajax_crescelo_wizard_finish', array( $this, 'ajax_finish_setup' ) );
		add_action( 'wp_ajax_crescelo_wizard_reset', array( $this, 'ajax_reset_configuration' ) );
		add_action( 'wp_ajax_crescelo_save_post_types', array( $this, 'ajax_save_post_types' ) );
		add_action( 'wp_ajax_crescelo_record_scrape_complete', array( $this, 'ajax_record_scrape_complete' ) );
		add_action( 'wp_ajax_crescelo_manual_connect_key', array( $this, 'ajax_manual_connect_key' ) );
		add_action( 'wp_ajax_crescelo_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_crescelo_disconnect', array( $this, 'ajax_disconnect' ) );
	}

	/**
	 * Check permissions and CSRF nonce; ends the request on failure.
	 */
	private function verify_security() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'error' => __( 'You do not have permission to do this.', 'crescelo' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'crescelo_wizard_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'error' => __( 'Your session has expired. Please reload the page and try again.', 'crescelo' ) ), 403 );
		}
	}

	/**
	 * A boolean POST field, or the default when absent.
	 *
	 * @param string $key     Field name.
	 * @param bool   $fallback Value when the field is absent.
	 * @return bool
	 */
	private function post_bool( $key, $fallback ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_security() ran first.
		return isset( $_POST[ $key ] ) ? rest_sanitize_boolean( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : $fallback;
	}

	/**
	 * A list of keys from a POST array field.
	 *
	 * @param string $key Field name.
	 * @return string[]
	 */
	private function post_keys( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_security() ran first.
		if ( ! isset( $_POST[ $key ] ) || ! is_array( $_POST[ $key ] ) ) {
			return array();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by array_map below.
		$raw = wp_unslash( $_POST[ $key ] );
		return array_values( array_filter( array_map( 'sanitize_key', array_filter( $raw, 'is_scalar' ) ) ) );
	}

	/**
	 * Store connection credentials (current and legacy option names).
	 *
	 * @param array $values Map of option key (without prefix) => value.
	 */
	private function save_options( $values ) {
		foreach ( $values as $key => $value ) {
			crescelo_update_option( $key, $value );
		}
	}

	/**
	 * Step 2 / Diagnostic: Scan the WordPress site and database.
	 */
	public function ajax_scan_site() {
		$this->verify_security();
		wp_send_json_success( $this->scanner->scan_site_summary() );
	}

	/**
	 * Save the administrator's selection of post types allowed for scraping.
	 */
	public function ajax_save_post_types() {
		$this->verify_security();

		$detectable = $this->scanner->get_detectable_post_types();
		$selected   = array_values( array_intersect( $this->post_keys( 'allowed_post_types' ), array_keys( $detectable ) ) );
		crescelo_update_option( 'allowed_post_types', $selected );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verify_security() ran first.
		if ( isset( $_POST['excluded_taxonomies'] ) || isset( $_POST['taxonomies_present'] ) ) {
			crescelo_update_option( 'excluded_taxonomies', $this->post_keys( 'excluded_taxonomies' ) );
		}
		foreach ( array( 'scrape_include_meta', 'scrape_include_taxonomies', 'scrape_include_excerpt' ) as $flag ) {
			if ( isset( $_POST[ $flag ] ) ) {
				crescelo_update_option( $flag, $this->post_bool( $flag, true ) );
			}
		}
		if ( isset( $_POST['scrape_method'] ) ) {
			$method = sanitize_key( wp_unslash( $_POST['scrape_method'] ) );
			crescelo_update_option( 'scrape_method', in_array( $method, array( 'db', 'html' ), true ) ? $method : 'db' );
		}
		if ( isset( $_POST['batch_size'] ) ) {
			crescelo_update_option( 'batch_size', min( 50, max( 5, absint( wp_unslash( $_POST['batch_size'] ) ) ) ) );
		}
		// phpcs:enable

		wp_send_json_success(
			array(
				'saved'              => true,
				'allowed_post_types' => $selected,
				'message'            => __( 'Scraping configuration updated successfully.', 'crescelo' ),
			)
		);
	}

	/**
	 * Step 1 -> 3: Register assistant in Crescelo with selected type and objective.
	 */
	public function ajax_register_assistant() {
		$this->verify_security();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verify_security() ran first.
		$allowed_types = array( 'woocommerce', 'service_booking', 'content_docs', 'lead_generation', 'general' );
		$raw_type      = isset( $_POST['website_type'] ) ? sanitize_key( wp_unslash( $_POST['website_type'] ) ) : 'general';
		$website_type  = in_array( $raw_type, $allowed_types, true ) ? $raw_type : 'general';

		$allowed_objectives = array( 'sales', 'booking', 'support', 'leads' );
		$raw_objective      = isset( $_POST['objective'] ) ? sanitize_key( wp_unslash( $_POST['objective'] ) ) : 'support';
		$objective          = in_array( $raw_objective, $allowed_objectives, true ) ? $raw_objective : 'support';

		$allowed_features = array( 'add_to_cart', 'live_stock', 'comparison', 'order_tracking', 'order_cancel', 'booking', 'lead_capture' );
		$features         = array_values( array_intersect( $this->post_keys( 'features' ), $allowed_features ) );

		$host_url = isset( $_POST['host_url'] )
			? Crescelo_Client::normalize_host( esc_url_raw( wp_unslash( $_POST['host_url'] ) ) )
			: Crescelo_Client::normalize_host( crescelo_get_option( 'host_url', CRESCELO_DEFAULT_HOST ) );
		// The key is never printed into the page, so an empty field means "keep the saved key".
		$api_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		if ( '' === $api_key ) {
			$api_key = sanitize_text_field( (string) crescelo_get_option( 'api_key', '' ) );
		}
		// phpcs:enable

		$client = new Crescelo_Client( $host_url, $api_key );
		$result = $client->register_site(
			array(
				'websiteType' => $website_type,
				'objective'   => $objective,
				'features'    => $features,
			)
		);

		if ( empty( $result['success'] ) ) {
			wp_send_json_error( array( 'error' => $result['error'] ) );
		}

		$assistant_id = isset( $result['assistantId'] ) ? sanitize_text_field( $result['assistantId'] ) : '';
		if ( '' === $assistant_id ) {
			wp_send_json_error( array( 'error' => __( 'The Crescelo server did not return an assistant ID.', 'crescelo' ) ) );
		}

		$this->save_options(
			array(
				'host_url'     => $host_url,
				'api_key'      => $api_key,
				'website_type' => $website_type,
				'objective'    => $objective,
				'features'     => $features,
				'id'           => $assistant_id,
				'site_secret'  => isset( $result['siteSecret'] ) ? sanitize_text_field( $result['siteSecret'] ) : '',
			)
		);

		wp_send_json_success(
			array(
				'assistantId'   => $assistant_id,
				'assistantName' => isset( $result['assistantName'] ) ? sanitize_text_field( $result['assistantName'] ) : '',
			)
		);
	}

	/**
	 * Step 4 & standalone scraper: one batch of one content type.
	 */
	public function ajax_sync_batch() {
		$this->verify_security();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verify_security() ran first.
		$batch_type = isset( $_POST['batch_type'] ) ? sanitize_key( wp_unslash( $_POST['batch_type'] ) ) : 'page';

		if ( 'product' === $batch_type && class_exists( 'WooCommerce' ) ) {
			$batch_type = 'products';
		} elseif ( 'attachment' === $batch_type || 'document' === $batch_type ) {
			$batch_type = 'documents';
		}

		$is_valid = 'documents' === $batch_type
			|| ( 'products' === $batch_type && class_exists( 'WooCommerce' ) )
			|| $this->scanner->is_scrapable_post_type( $batch_type );
		if ( ! $is_valid ) {
			wp_send_json_error(
				array(
					'error' => sprintf(
						/* translators: %s: post type name */
						__( 'This content type cannot be scraped: %s', 'crescelo' ),
						$batch_type
					),
				)
			);
		}

		$default_limit = (int) crescelo_get_option( 'batch_size', 15 );
		$offset        = isset( $_POST['offset'] ) ? absint( wp_unslash( $_POST['offset'] ) ) : 0;
		$limit         = min( 50, max( 1, isset( $_POST['limit'] ) ? absint( wp_unslash( $_POST['limit'] ) ) : $default_limit ) );

		$selected_ids = array();
		if ( isset( $_POST['selected_ids'] ) && is_array( $_POST['selected_ids'] ) ) {
			$selected_ids = array_filter( array_map( 'absint', wp_unslash( $_POST['selected_ids'] ) ) );
		}

		$method  = isset( $_POST['scrape_method'] ) ? sanitize_key( wp_unslash( $_POST['scrape_method'] ) ) : sanitize_key( crescelo_get_option( 'scrape_method', 'db' ) );
		$options = array(
			'include_meta'       => $this->post_bool( 'include_meta', (bool) crescelo_get_option( 'scrape_include_meta', true ) ),
			'include_taxonomies' => $this->post_bool( 'include_taxonomies', (bool) crescelo_get_option( 'scrape_include_taxonomies', true ) ),
			'include_excerpt'    => $this->post_bool( 'include_excerpt', (bool) crescelo_get_option( 'scrape_include_excerpt', true ) ),
			'scrape_method'      => in_array( $method, array( 'db', 'html' ), true ) ? $method : 'db',
		);
		// phpcs:enable

		$assistant_id = sanitize_text_field( (string) crescelo_get_option( 'id', '' ) );
		if ( '' === $assistant_id ) {
			wp_send_json_error( array( 'error' => __( 'No assistant is connected yet. Connect an assistant first.', 'crescelo' ) ) );
		}
		if ( '' === (string) crescelo_get_option( 'api_key', '' ) && '' === (string) crescelo_get_option( 'site_secret', '' ) ) {
			wp_send_json_error( array( 'error' => __( 'This site is connected with an Assistant ID only, which can show the chat widget but cannot sync content. Reconnect with "Log In & Connect" or a connector key to sync content.', 'crescelo' ) ) );
		}

		$items     = $this->scanner->get_items_batch( $batch_type, $offset, $limit, $selected_ids, $options );
		$raw_count = $this->scanner->get_last_raw_count();
		$has_more  = empty( $selected_ids ) && $raw_count >= $limit;

		$total_chunks = 0;
		if ( ! empty( $items ) ) {
			$sync_res = $this->client->sync_batch( $assistant_id, $batch_type, $items );
			if ( empty( $sync_res['success'] ) ) {
				wp_send_json_error(
					array(
						'error'     => $sync_res['error'],
						'retryable' => in_array( (int) $sync_res['code'], array( 0, 429, 500, 502, 503, 504 ), true ),
					)
				);
			}
			$total_chunks = isset( $sync_res['totalChunks'] ) ? absint( $sync_res['totalChunks'] ) : 0;
		}

		wp_send_json_success(
			array(
				'completed'      => ! $has_more,
				'processedCount' => count( $items ),
				'totalChunks'    => $total_chunks,
				'nextOffset'     => $offset + $raw_count,
				'hasMore'        => $has_more,
			)
		);
	}

	/**
	 * Record completed website scrape metrics into WordPress options.
	 */
	public function ajax_record_scrape_complete() {
		$this->verify_security();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verify_security() ran first.
		$total_items  = isset( $_POST['total_items'] ) ? absint( wp_unslash( $_POST['total_items'] ) ) : 0;
		$total_chunks = isset( $_POST['total_chunks'] ) ? absint( wp_unslash( $_POST['total_chunks'] ) ) : 0;
		// phpcs:enable

		$now   = current_time( 'mysql' );
		$stats = array(
			'total_items'        => $total_items,
			'total_chunks'       => $total_chunks,
			'last_run'           => $now,
			'scraped_post_types' => $this->post_keys( 'scraped_post_types' ),
		);

		crescelo_update_option( 'last_scraped', $now );
		crescelo_update_option( 'scrape_stats', $stats );

		wp_send_json_success(
			array(
				'recorded'    => true,
				'lastScraped' => $now,
				'totalItems'  => $total_items,
				'totalChunks' => $total_chunks,
			)
		);
	}

	/**
	 * Step 5: Finalize setup and activate live widget.
	 */
	public function ajax_finish_setup() {
		$this->verify_security();

		$enabled = $this->post_bool( 'enabled', true );
		crescelo_update_option( 'enabled', $enabled );
		crescelo_update_option( 'wizard_completed', true );

		wp_send_json_success(
			array(
				'enabled'     => $enabled,
				'widgetSrc'   => Crescelo_Client::normalize_host( crescelo_get_option( 'host_url', CRESCELO_DEFAULT_HOST ) ) . '/widget.js',
				'assistantId' => sanitize_text_field( (string) crescelo_get_option( 'id', '' ) ),
			)
		);
	}

	/**
	 * Reset configuration to re-run the wizard.
	 */
	public function ajax_reset_configuration() {
		$this->verify_security();
		crescelo_update_option( 'wizard_completed', false );
		wp_send_json_success( array( 'reset' => true ) );
	}

	/**
	 * Connect manually using a connector key (or, widget only, an assistant ID).
	 */
	public function ajax_manual_connect_key() {
		$this->verify_security();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verify_security() ran first.
		$api_key  = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		$host_url = isset( $_POST['host_url'] )
			? Crescelo_Client::normalize_host( esc_url_raw( wp_unslash( $_POST['host_url'] ) ) )
			: Crescelo_Client::normalize_host( crescelo_get_option( 'host_url', CRESCELO_DEFAULT_HOST ) );
		// phpcs:enable

		if ( '' === $api_key ) {
			wp_send_json_error( array( 'error' => __( 'Please enter a connector key or Assistant ID.', 'crescelo' ) ) );
		}

		$client = new Crescelo_Client( $host_url, $api_key );
		$now    = current_time( 'mysql' );
		$body   = $client->verify_key( $api_key );

		if ( ! empty( $body['success'] ) && ! empty( $body['assistantId'] ) ) {
			$assistant_id   = sanitize_text_field( $body['assistantId'] );
			$assistant_name = ! empty( $body['assistantName'] ) ? sanitize_text_field( $body['assistantName'] ) : __( 'AI Assistant', 'crescelo' );

			$this->save_options(
				array(
					'id'               => $assistant_id,
					'assistant_name'   => $assistant_name,
					'api_key'          => $api_key,
					'site_secret'      => ! empty( $body['siteSecret'] ) ? sanitize_text_field( $body['siteSecret'] ) : $api_key,
					'host_url'         => $host_url,
					'connected_at'     => $now,
					'enabled'          => true,
					'wizard_completed' => true,
				)
			);

			wp_send_json_success(
				array(
					'connected'     => true,
					'assistantId'   => $assistant_id,
					'assistantName' => $assistant_name,
					'hostUrl'       => $host_url,
					'connectedAt'   => $now,
					'message'       => __( 'Connected successfully via connector key!', 'crescelo' ),
				)
			);
		}

		// Not a valid key. A plain Assistant ID can still show the widget, but
		// gets no secret: the order/stock endpoints and content sync stay locked.
		$looks_like_key = 0 === strpos( $api_key, 'cres_' );
		if ( ! $looks_like_key && in_array( (int) $body['code'], array( 401, 404 ), true ) && $client->assistant_exists( $api_key ) ) {
			$assistant_name = sprintf(
				/* translators: %s: site name */
				__( '%s AI Assistant', 'crescelo' ),
				get_bloginfo( 'name' )
			);
			$this->save_options(
				array(
					'id'               => $api_key,
					'assistant_name'   => $assistant_name,
					'api_key'          => '',
					'site_secret'      => '',
					'host_url'         => $host_url,
					'connected_at'     => $now,
					'enabled'          => true,
					'wizard_completed' => true,
				)
			);
			wp_send_json_success(
				array(
					'assistantId'   => $api_key,
					'assistantName' => $assistant_name,
					'widgetOnly'    => true,
					'message'       => __( 'Chat widget connected with your Assistant ID. To sync content or enable order and stock features, connect with a connector key.', 'crescelo' ),
				)
			);
		}

		wp_send_json_error( array( 'error' => $body['error'] ) );
	}

	/**
	 * Test active connection health.
	 */
	public function ajax_test_connection() {
		$this->verify_security();

		$assistant_id = sanitize_text_field( (string) crescelo_get_option( 'id', '' ) );
		if ( '' === $assistant_id ) {
			wp_send_json_error( array( 'error' => __( 'No assistant connected.', 'crescelo' ) ) );
		}

		if ( ! $this->client->assistant_exists( $assistant_id ) ) {
			wp_send_json_error( array( 'error' => __( 'Could not reach your Crescelo assistant. Check that the server is online and the Assistant ID is correct.', 'crescelo' ) ) );
		}

		wp_send_json_success(
			array(
				'healthy'       => true,
				'assistantId'   => $assistant_id,
				'assistantName' => (string) crescelo_get_option( 'assistant_name', __( 'Active Assistant', 'crescelo' ) ),
				'message'       => __( 'Connection is healthy and active!', 'crescelo' ),
			)
		);
	}

	/**
	 * Disconnect the site from Crescelo.
	 */
	public function ajax_disconnect() {
		$this->verify_security();
		crescelo_forget_connection();
		wp_send_json_success(
			array(
				'disconnected' => true,
				'message'      => __( 'Disconnected from Crescelo.', 'crescelo' ),
			)
		);
	}
}
