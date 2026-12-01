<?php
/**
 * Main plugin controller.
 *
 * @package Crescelo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin controller.
 */
class Crescelo_AI_Assistant {

	/**
	 * Options saved by the "Scraper" settings form.
	 */
	const SCRAPER_GROUP = 'crescelo_scraper_options';

	/**
	 * Options saved by the "Chat widget" settings form.
	 */
	const WIDGET_GROUP = 'crescelo_widget_options';

	/**
	 * API client.
	 *
	 * @var Crescelo_Client
	 */
	private $client;

	/**
	 * Content scanner.
	 *
	 * @var Crescelo_Site_Scanner
	 */
	private $scanner;

	/**
	 * Connect URL, built once per request.
	 *
	 * @var string|null
	 */
	private $connect_url = null;

	/**
	 * Single instance.
	 *
	 * @var Crescelo_AI_Assistant|null
	 */
	private static $instance = null;

	/**
	 * Get the plugin instance.
	 *
	 * @return Crescelo_AI_Assistant
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor. Runs on `plugins_loaded`, after WooCommerce and other plugins are loaded.
	 */
	private function __construct() {
		$this->client  = new Crescelo_Client();
		$this->scanner = new Crescelo_Site_Scanner();

		new Crescelo_Wizard_Controller( $this->scanner, $this->client );
		new Crescelo_Live_API();
		new Crescelo_Sync_Hooks( $this->client, $this->scanner );
		new Crescelo_WooCommerce_Admin();

		add_action( 'admin_init', array( $this, 'maybe_upgrade' ), 5 );
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'handle_crescelo_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_public_widget' ) );
		add_filter( 'script_loader_tag', array( $this, 'filter_widget_script_tag' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'render_admin_notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CRESCELO_PLUGIN_FILE ), array( $this, 'add_action_links' ) );
	}

	/**
	 * Content scanner (used by the admin templates).
	 *
	 * @return Crescelo_Site_Scanner
	 */
	public function scanner() {
		return $this->scanner;
	}

	/**
	 * Move pre-2.2 `ai_assistant_*` options to `crescelo_*` once.
	 */
	public function maybe_upgrade() {
		if ( get_option( 'crescelo_db_version' ) === CRESCELO_PLUGIN_VERSION ) {
			return;
		}
		$keys = array( 'host_url', 'id', 'api_key', 'site_secret', 'account_email', 'assistant_name', 'connected_at', 'enabled', 'wizard_completed', 'allowed_post_types', 'scrape_include_meta', 'scrape_include_taxonomies', 'scrape_include_excerpt', 'scrape_method', 'batch_size', 'auto_sync', 'website_type', 'objective', 'features', 'last_scraped', 'scrape_stats' );
		foreach ( $keys as $key ) {
			$legacy = get_option( 'ai_assistant_' . $key, null );
			if ( null !== $legacy && null === get_option( 'crescelo_' . $key, null ) ) {
				update_option( 'crescelo_' . $key, $legacy );
			}
			delete_option( 'ai_assistant_' . $key );
		}
		update_option( 'crescelo_db_version', CRESCELO_PLUGIN_VERSION );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function add_action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=crescelo' ) ) . '">' . esc_html__( 'Settings', 'crescelo' ) . '</a>' );
		return $links;
	}

	/**
	 * Admin menu.
	 */
	public function add_admin_menu() {
		add_menu_page(
			__( 'Crescelo AI Assistant & Knowledge Scraper', 'crescelo' ),
			__( 'Crescelo AI', 'crescelo' ),
			'manage_options',
			'crescelo',
			array( $this, 'render_admin_page' ),
			'dashicons-format-chat',
			58
		);
	}

	/**
	 * Register the two settings forms. Each form only submits its own options,
	 * so saving one form never resets the other's values or the connection.
	 */
	public function register_settings() {
		$scraper = array(
			'crescelo_allowed_post_types'        => array( 'array', array( $this, 'sanitize_post_types_array' ), Crescelo_Site_Scanner::default_post_types() ),
			'crescelo_excluded_taxonomies'       => array( 'array', array( $this, 'sanitize_excluded_taxonomies' ), array() ),
			'crescelo_scrape_include_meta'       => array( 'boolean', 'rest_sanitize_boolean', true ),
			'crescelo_scrape_include_taxonomies' => array( 'boolean', 'rest_sanitize_boolean', true ),
			'crescelo_scrape_include_excerpt'    => array( 'boolean', 'rest_sanitize_boolean', true ),
			'crescelo_scrape_method'             => array( 'string', array( $this, 'sanitize_scrape_method' ), 'db' ),
			'crescelo_batch_size'                => array( 'integer', array( $this, 'sanitize_batch_size' ), 15 ),
			'crescelo_auto_sync'                 => array( 'boolean', 'rest_sanitize_boolean', true ),
			'crescelo_ecommerce_enabled'         => array( 'boolean', 'rest_sanitize_boolean', true ),
			'crescelo_allow_order_cancellation'  => array( 'boolean', 'rest_sanitize_boolean', true ),
		);
		$widget  = array(
			'crescelo_enabled' => array( 'boolean', 'rest_sanitize_boolean', true ),
			'crescelo_id'      => array( 'string', array( $this, 'sanitize_assistant_id' ), '' ),
		);

		foreach ( array(
			self::SCRAPER_GROUP => $scraper,
			self::WIDGET_GROUP  => $widget,
		) as $group => $settings ) {
			foreach ( $settings as $name => $meta ) {
				register_setting(
					$group,
					$name,
					array(
						'type'              => $meta[0],
						'sanitize_callback' => $meta[1],
						'default'           => $meta[2],
					)
				);
			}
		}
	}

	/**
	 * Sanitize the allowed post types list.
	 *
	 * @param mixed $input Raw value.
	 * @return string[]
	 */
	public function sanitize_post_types_array( $input ) {
		if ( ! is_array( $input ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( array_map( 'sanitize_key', $input ) ) ) );
	}

	/**
	 * Sanitize the excluded taxonomies. The settings form sends every listed
	 * taxonomy in `listed` and the ticked ones in `included`; anything listed
	 * but not ticked is excluded. Taxonomies added later are included by default.
	 *
	 * @param mixed $input Raw value.
	 * @return string[]
	 */
	public function sanitize_excluded_taxonomies( $input ) {
		if ( ! is_array( $input ) ) {
			return array();
		}
		if ( isset( $input['listed'] ) ) {
			$listed   = array_map( 'sanitize_key', (array) $input['listed'] );
			$included = isset( $input['included'] ) ? array_map( 'sanitize_key', (array) $input['included'] ) : array();
			return array_values( array_diff( $listed, $included ) );
		}
		return array_values( array_filter( array_map( 'sanitize_key', $input ) ) );
	}

	/**
	 * Sanitize the scrape method.
	 *
	 * @param mixed $input Raw value.
	 * @return string
	 */
	public function sanitize_scrape_method( $input ) {
		return in_array( $input, array( 'db', 'html' ), true ) ? $input : 'db';
	}

	/**
	 * Sanitize the batch size (5–50).
	 *
	 * @param mixed $input Raw value.
	 * @return int
	 */
	public function sanitize_batch_size( $input ) {
		return min( 50, max( 5, absint( $input ) ) );
	}

	/**
	 * Sanitize an assistant ID.
	 *
	 * @param mixed $input Raw value.
	 * @return string
	 */
	public function sanitize_assistant_id( $input ) {
		$id = sanitize_text_field( (string) $input );
		return preg_match( '/^[A-Za-z0-9_\-]{0,64}$/', $id ) ? $id : (string) crescelo_get_option( 'id', '' );
	}

	/**
	 * URL of the one-click connect page on Crescelo, with a fresh single-use state token.
	 *
	 * @return string
	 */
	public function get_connect_url() {
		if ( null !== $this->connect_url ) {
			return $this->connect_url;
		}
		$state = strtolower( wp_generate_password( 32, false, false ) ); // Lowercase: the callback reads it with sanitize_key().
		set_transient( 'crescelo_oauth_state_' . $state, get_current_user_id(), 15 * MINUTE_IN_SECONDS );

		$this->connect_url = add_query_arg(
			rawurlencode_deep(
				array(
					'site_url'   => home_url(),
					'site_name'  => get_bloginfo( 'name' ),
					'return_url' => admin_url( 'admin.php?page=crescelo' ),
					'state'      => $state,
				)
			),
			Crescelo_Client::normalize_host( crescelo_get_option( 'host_url', CRESCELO_DEFAULT_HOST ) ) . '/connect/wordpress'
		);
		return $this->connect_url;
	}

	/**
	 * Redirect back to the plugin page with a notice.
	 *
	 * @param string $message Message.
	 * @param string $type    'notice' or 'error'.
	 */
	private function redirect_with( $message, $type = 'notice' ) {
		set_transient( 'crescelo_admin_' . $type . '_' . get_current_user_id(), $message, 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=crescelo' ) );
		exit;
	}

	/**
	 * Handle the one-click connect callback and the disconnect action.
	 */
	public function handle_crescelo_actions() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the callback is verified by its single-use state token; disconnect by check_admin_referer().
		if ( ! isset( $_GET['page'], $_GET['crescelo_action'] ) || 'crescelo' !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_GET['crescelo_action'] ) );

		if ( 'callback' === $action ) {
			$state      = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : '';
			$state_user = '' !== $state ? get_transient( 'crescelo_oauth_state_' . $state ) : false;

			if ( false === $state_user || get_current_user_id() !== (int) $state_user ) {
				$this->redirect_with( __( 'Connection failed: the link expired or was not started from this account. Please try again.', 'crescelo' ), 'error' );
			}
			delete_transient( 'crescelo_oauth_state_' . $state );

			$assistant_id = isset( $_GET['assistant_id'] ) ? sanitize_text_field( wp_unslash( $_GET['assistant_id'] ) ) : '';
			if ( '' === $assistant_id || ! preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $assistant_id ) ) {
				$this->redirect_with( __( 'Connection failed: the response did not include a valid Assistant ID.', 'crescelo' ), 'error' );
			}

			$values = array(
				'id'             => $assistant_id,
				'assistant_name' => isset( $_GET['assistant_name'] ) ? sanitize_text_field( wp_unslash( $_GET['assistant_name'] ) ) : __( 'AI Assistant', 'crescelo' ),
				'api_key'        => isset( $_GET['api_key'] ) ? sanitize_text_field( wp_unslash( $_GET['api_key'] ) ) : '',
				'site_secret'    => isset( $_GET['site_secret'] ) ? sanitize_text_field( wp_unslash( $_GET['site_secret'] ) ) : '',
				'host_url'       => isset( $_GET['host_url'] ) ? Crescelo_Client::normalize_host( esc_url_raw( wp_unslash( $_GET['host_url'] ) ) ) : Crescelo_Client::normalize_host( crescelo_get_option( 'host_url', CRESCELO_DEFAULT_HOST ) ),
				'account_email'  => isset( $_GET['account_email'] ) ? sanitize_email( wp_unslash( $_GET['account_email'] ) ) : '',
				'connected_at'   => current_time( 'mysql' ),
				'enabled'        => true,
			);
			// phpcs:enable

			foreach ( $values as $key => $value ) {
				crescelo_update_option( $key, $value );
			}
			$this->redirect_with( __( 'Your site is now connected to Crescelo.', 'crescelo' ) );
		}

		if ( 'disconnect' === $action ) {
			check_admin_referer( 'crescelo_disconnect_nonce' );
			crescelo_forget_connection();
			$this->redirect_with( __( 'Disconnected from Crescelo. You can reconnect anytime.', 'crescelo' ) );
		}
	}

	/**
	 * Show the notice queued by redirect_with() for the current user.
	 */
	public function render_admin_notices() {
		$user = get_current_user_id();
		foreach ( array(
			'notice' => 'notice-success',
			'error'  => 'notice-error',
		) as $type => $class ) {
			$message = get_transient( 'crescelo_admin_' . $type . '_' . $user );
			if ( $message ) {
				delete_transient( 'crescelo_admin_' . $type . '_' . $user );
				printf( '<div class="notice %1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
			}
		}
	}

	/**
	 * Admin CSS/JS, only on the plugin's own page.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_admin_assets( $hook ) {
		if ( 'toplevel_page_crescelo' !== $hook ) {
			return;
		}

		wp_enqueue_style( 'crescelo-wizard', CRESCELO_PLUGIN_URL . 'assets/css/wizard.css', array(), CRESCELO_PLUGIN_VERSION );
		wp_enqueue_script( 'crescelo-wizard', CRESCELO_PLUGIN_URL . 'assets/js/wizard.js', array(), CRESCELO_PLUGIN_VERSION, true );

		$assistant_id = sanitize_text_field( (string) crescelo_get_option( 'id', '' ) );

		wp_localize_script(
			'crescelo-wizard',
			'CresceloWizardData',
			array(
				'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
				'nonce'              => wp_create_nonce( 'crescelo_wizard_nonce' ),
				'hostUrl'            => Crescelo_Client::normalize_host( crescelo_get_option( 'host_url', CRESCELO_DEFAULT_HOST ) ),
				'connectUrl'         => $this->get_connect_url(),
				'currentAssistantId' => $assistant_id,
				'isConnected'        => '' !== $assistant_id,
				'siteName'           => get_bloginfo( 'name' ),
				'siteUrl'            => home_url(),
				'assistantName'      => sanitize_text_field( (string) crescelo_get_option( 'assistant_name', '' ) ),
				'accountEmail'       => sanitize_email( (string) crescelo_get_option( 'account_email', '' ) ),
				'connectedAt'        => sanitize_text_field( (string) crescelo_get_option( 'connected_at', '' ) ),
				'allowedPostTypes'   => $this->scanner->get_allowed_post_types(),
				'batchSize'          => (int) crescelo_get_option( 'batch_size', 15 ),
			)
		);
	}

	/**
	 * Enqueue the public chat widget (the Crescelo service's own script).
	 */
	public function enqueue_public_widget() {
		if ( ! (bool) crescelo_get_option( 'enabled', true ) ) {
			return;
		}
		$assistant_id = (string) crescelo_get_option( 'id', '' );
		if ( '' === $assistant_id || ! preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $assistant_id ) ) {
			return;
		}

		$host = Crescelo_Client::normalize_host( crescelo_get_option( 'host_url', CRESCELO_DEFAULT_HOST ) );
		wp_enqueue_script( 'crescelo-widget', $host . '/widget.js', array(), CRESCELO_PLUGIN_VERSION, true );
	}

	/**
	 * Add the assistant ID and `defer` to the widget script tag.
	 *
	 * @param string $tag    Script tag.
	 * @param string $handle Handle.
	 * @return string
	 */
	public function filter_widget_script_tag( $tag, $handle ) {
		if ( 'crescelo-widget' !== $handle ) {
			return $tag;
		}
		$assistant_id = (string) crescelo_get_option( 'id', '' );
		$extra        = ' data-assistant="' . esc_attr( $assistant_id ) . '"';
		if ( false === strpos( $tag, ' defer' ) ) {
			$extra .= ' defer';
		}
		return preg_replace( '/<script\b/', '<script' . $extra, $tag, 1 );
	}

	/**
	 * Render the wizard or the settings dashboard.
	 */
	public function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'crescelo' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch.
		$force_wizard         = isset( $_GET['view'] ) && 'wizard' === sanitize_key( wp_unslash( $_GET['view'] ) );
		$crescelo_scanner     = $this->scanner;
		$crescelo_connect_url = $this->get_connect_url();

		if ( ! crescelo_get_option( 'wizard_completed', false ) || $force_wizard ) {
			include CRESCELO_PLUGIN_DIR . 'templates/admin-wizard.php';
		} else {
			include CRESCELO_PLUGIN_DIR . 'templates/admin-settings.php';
		}
	}
}
