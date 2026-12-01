<?php
/**
 * Crescelo API Client for WordPress
 *
 * Handles authenticated communication between WordPress and the Crescelo AI SaaS backend.
 *
 * @package Crescelo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTTP client for the Crescelo connector API.
 */
class Crescelo_Client {

	/**
	 * API base URL, without trailing slash.
	 *
	 * @var string
	 */
	private $host_url;

	/**
	 * Connector key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Site secret (same value as the connector key for current connections).
	 *
	 * @var string
	 */
	private $site_secret;

	/**
	 * Constructor.
	 *
	 * @param string|null $host_url API base URL; defaults to the saved host.
	 * @param string|null $api_key  Connector key; defaults to the saved key.
	 */
	public function __construct( $host_url = null, $api_key = null ) {
		$this->host_url    = self::normalize_host( $host_url ? $host_url : crescelo_get_option( 'host_url', CRESCELO_DEFAULT_HOST ) );
		$this->api_key     = sanitize_text_field( (string) ( $api_key ? $api_key : crescelo_get_option( 'api_key', '' ) ) );
		$this->site_secret = sanitize_text_field( (string) crescelo_get_option( 'site_secret', '' ) );
	}

	/**
	 * A safe http(s) base URL, falling back to the default Crescelo host.
	 *
	 * @param string $raw Raw URL.
	 * @return string
	 */
	public static function normalize_host( $raw ) {
		$clean  = esc_url_raw( trim( (string) $raw ), array( 'http', 'https' ) );
		$scheme = wp_parse_url( $clean, PHP_URL_SCHEME );
		if ( empty( $clean ) || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return CRESCELO_DEFAULT_HOST;
		}
		return untrailingslashit( $clean );
	}

	/**
	 * Base URL in use.
	 *
	 * @return string
	 */
	public function get_host_url() {
		return $this->host_url;
	}

	/**
	 * Authentication headers.
	 *
	 * @return array
	 */
	private function headers() {
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);
		if ( '' !== $this->api_key ) {
			$headers['X-Crescelo-Key'] = $this->api_key;
		}
		if ( '' !== $this->site_secret ) {
			$headers['X-Crescelo-Secret'] = $this->site_secret;
		}
		return $headers;
	}

	/**
	 * POST JSON to a connector endpoint and decode the reply.
	 *
	 * Never throws; network failures, timeouts, non-JSON replies (e.g. a proxy
	 * error page) and non-2xx statuses all come back as `success => false`
	 * with a readable `error`.
	 *
	 * @param string $path    Path below the host, starting with "/".
	 * @param array  $payload Body.
	 * @param int    $timeout Seconds.
	 * @return array
	 */
	public function post( $path, $payload, $timeout = 30 ) {
		$response = wp_remote_post(
			$this->host_url . $path,
			array(
				'timeout'     => $timeout,
				'redirection' => 0, // A redirect would turn the POST into a GET.
				'headers'     => $this->headers(),
				'body'        => wp_json_encode( $payload ),
				'data_format' => 'body',
				'user-agent'  => 'Crescelo-WordPress/' . CRESCELO_PLUGIN_VERSION . '; ' . home_url(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'code'    => 0,
				'error'   => sprintf(
					/* translators: %s: error message from the HTTP library */
					__( 'Could not reach the Crescelo server: %s', 'crescelo' ),
					$response->get_error_message()
				),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) ) {
			return array(
				'success' => false,
				'code'    => $code,
				'error'   => sprintf(
					/* translators: %d: HTTP status code */
					__( 'The Crescelo server returned an unexpected response (HTTP %d). Please try again in a few minutes.', 'crescelo' ),
					$code
				),
			);
		}

		if ( $code < 200 || $code >= 300 || empty( $body['success'] ) ) {
			$body['success'] = false;
			$body['code']    = $code;
			$body['error']   = ! empty( $body['error'] ) && is_string( $body['error'] )
				? sanitize_text_field( $body['error'] )
				: sprintf(
					/* translators: %d: HTTP status code */
					__( 'Request failed with HTTP code %d.', 'crescelo' ),
					$code
				);
			return $body;
		}

		$body['code'] = $code;
		return $body;
	}

	/**
	 * Register or link the WordPress site with the Crescelo backend.
	 *
	 * @param array $data Site configuration data.
	 * @return array
	 */
	public function register_site( $data ) {
		$body = array_merge(
			array(
				'siteUrl'             => home_url(),
				'siteName'            => get_bloginfo( 'name' ),
				'adminEmail'          => sanitize_email( get_option( 'admin_email' ) ),
				'websiteType'         => 'woocommerce',
				'objective'           => 'sales',
				'features'            => array(),
				'existingAssistantId' => sanitize_text_field( (string) crescelo_get_option( 'id', '' ) ),
			),
			$data
		);

		return $this->post( '/api/connectors/wordpress/register', $body, 45 );
	}

	/**
	 * Verify a connector key and link this site.
	 *
	 * @param string $api_key Connector key.
	 * @return array
	 */
	public function verify_key( $api_key ) {
		return $this->post(
			'/api/connectors/wordpress/verify-key',
			array(
				'apiKey'   => $api_key,
				'siteUrl'  => home_url(),
				'siteName' => get_bloginfo( 'name' ),
			),
			20
		);
	}

	/**
	 * Whether an assistant ID exists (its public widget config loads).
	 *
	 * @param string $assistant_id Assistant ID.
	 * @return bool
	 */
	public function assistant_exists( $assistant_id ) {
		if ( ! preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $assistant_id ) ) {
			return false;
		}
		$res = wp_remote_get(
			$this->host_url . '/api/widget/' . rawurlencode( $assistant_id ) . '/config',
			array( 'timeout' => 10 )
		);
		return ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res );
	}

	/**
	 * Dispatch a batch of extracted items (products, pages, documents) to Crescelo.
	 *
	 * @param string $assistant_id Target assistant identifier.
	 * @param string $batch_type   Type of items (e.g. 'page', 'post', 'products').
	 * @param array  $items        Array of formatted content items.
	 * @return array
	 */
	public function sync_batch( $assistant_id, $batch_type, $items ) {
		return $this->post(
			'/api/connectors/wordpress/sync',
			array(
				'assistantId' => sanitize_text_field( $assistant_id ),
				'batchType'   => sanitize_key( $batch_type ),
				'items'       => is_array( $items ) ? array_values( $items ) : array(),
			),
			120
		);
	}

	/**
	 * Non-blocking single-item incremental sync (for save_post / woocommerce_update_product).
	 *
	 * The request is fire-and-forget so editors never wait on, or see errors
	 * from, the Crescelo server; a failure only leaves that one item stale until
	 * the next save or full scrape.
	 *
	 * @param string $assistant_id Target assistant identifier.
	 * @param string $action       Action performed ('update' or 'delete').
	 * @param string $batch_type   Type of item.
	 * @param array  $item         Content data.
	 */
	public function sync_item_async( $assistant_id, $action, $batch_type, $item ) {
		if ( '' === $this->api_key && '' === $this->site_secret ) {
			return; // Widget-only connection: nothing to authenticate with.
		}

		wp_remote_post(
			$this->host_url . '/api/connectors/wordpress/sync-item',
			array(
				'timeout'     => 5,
				'blocking'    => false,
				'redirection' => 0,
				'headers'     => $this->headers(),
				'body'        => wp_json_encode(
					array(
						'assistantId' => sanitize_text_field( $assistant_id ),
						'action'      => sanitize_key( $action ),
						'batchType'   => sanitize_key( $batch_type ),
						'item'        => is_array( $item ) ? $item : array(),
					)
				),
				'data_format' => 'body',
			)
		);
	}
}
