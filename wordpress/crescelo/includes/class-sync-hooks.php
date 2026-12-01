<?php
/**
 * Real-time Content Synchronization Hooks
 *
 * Notifies Crescelo when products, pages, posts, or any allowed custom post
 * type are published, changed, unpublished, or deleted.
 *
 * @package Crescelo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lifecycle hooks that keep the knowledge base current.
 */
class Crescelo_Sync_Hooks {

	/**
	 * API client.
	 *
	 * @var Crescelo_Client
	 */
	private $client;

	/**
	 * Content extractor.
	 *
	 * @var Crescelo_Site_Scanner
	 */
	private $scanner;

	/**
	 * Items already sent in this request, so a save that fires several hooks
	 * (block editor + meta boxes, WooCommerce product save) syncs once.
	 *
	 * @var array
	 */
	private $sent = array();

	/**
	 * Constructor. Instantiated on `plugins_loaded`, so WooCommerce is loaded.
	 *
	 * @param Crescelo_Client       $client  API client.
	 * @param Crescelo_Site_Scanner $scanner Content extractor.
	 */
	public function __construct( Crescelo_Client $client, Crescelo_Site_Scanner $scanner ) {
		$this->client  = $client;
		$this->scanner = $scanner;

		// Runs after all metadata and terms are saved (also for REST / block editor saves).
		add_action( 'wp_after_insert_post', array( $this, 'handle_post_save' ), 20, 2 );
		add_action( 'transition_post_status', array( $this, 'handle_status_transition' ), 20, 3 );
		add_action( 'before_delete_post', array( $this, 'handle_post_delete' ), 20, 1 );

		if ( class_exists( 'WooCommerce' ) ) {
			add_action( 'woocommerce_update_product', array( $this, 'handle_product_save' ), 20, 1 );
			add_action( 'woocommerce_new_product', array( $this, 'handle_product_save' ), 20, 1 );
		}
	}

	/**
	 * Whether real-time sync should run at all.
	 *
	 * @return string Assistant ID, or '' when sync is off.
	 */
	private function active_assistant_id() {
		if ( ! (bool) crescelo_get_option( 'auto_sync', true ) ) {
			return '';
		}
		return sanitize_text_field( (string) crescelo_get_option( 'id', '' ) );
	}

	/**
	 * Whether this post type is selected for syncing.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	private function is_allowed_type( $post_type ) {
		return in_array( $post_type, $this->scanner->get_allowed_post_types(), true )
			&& ( 'product' === $post_type || $this->scanner->is_scrapable_post_type( $post_type ) );
	}

	/**
	 * Batch type key the server uses for a post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return string
	 */
	private function batch_type_for( $post_type ) {
		return ( 'product' === $post_type && class_exists( 'WooCommerce' ) ) ? 'products' : $post_type;
	}

	/**
	 * Send one sync call, at most once per item and action per request.
	 *
	 * @param string $assistant_id Assistant ID.
	 * @param string $action       'update' or 'delete'.
	 * @param string $batch_type   Batch type.
	 * @param array  $item         Item.
	 */
	private function send( $assistant_id, $action, $batch_type, $item ) {
		$key = $action . ':' . $batch_type . ':' . $item['id'];
		if ( isset( $this->sent[ $key ] ) ) {
			return;
		}
		$this->sent[ $key ] = true;
		$this->client->sync_item_async( $assistant_id, $action, $batch_type, $item );
	}

	/**
	 * Handle saving/updating any post, page, or custom post type.
	 *
	 * Runs regardless of the current user so scheduled posts, imports and
	 * WP-CLI updates are synced too; only already-public content is sent.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public function handle_post_save( $post_id, $post ) {
		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( 'product' === $post->post_type && class_exists( 'WooCommerce' ) ) {
			return; // Handled by handle_product_save with price and stock data.
		}

		$assistant_id = $this->active_assistant_id();
		if ( '' === $assistant_id || ! $this->is_allowed_type( $post->post_type ) ) {
			return;
		}

		if ( 'publish' !== $post->post_status ) {
			return; // Unpublishing is handled by handle_status_transition.
		}

		$item = $this->scanner->format_post(
			$post,
			array(
				// Fetching the rendered page during a save would slow every save down.
				'scrape_method' => apply_filters( 'crescelo_realtime_scrape_method', 'db' ),
			)
		);

		if ( $item ) {
			$this->send( $assistant_id, 'update', $post->post_type, $item );
		} else {
			// Now password protected (or filtered out): make sure it is not in the knowledge base.
			$this->send(
				$assistant_id,
				'delete',
				$post->post_type,
				array(
					'id'    => (int) $post->ID,
					'title' => $post->post_title,
				)
			);
		}
	}

	/**
	 * Remove an item from the knowledge base when it stops being published.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public function handle_status_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $old_status || 'publish' === $new_status || ! $post instanceof WP_Post ) {
			return;
		}
		if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return;
		}
		$assistant_id = $this->active_assistant_id();
		if ( '' === $assistant_id || ! $this->is_allowed_type( $post->post_type ) ) {
			return;
		}

		$this->send(
			$assistant_id,
			'delete',
			$this->batch_type_for( $post->post_type ),
			array(
				'id'    => (int) $post->ID,
				'title' => $post->post_title,
			)
		);
	}

	/**
	 * Handle permanent deletion of any post, page, product, or custom post type.
	 *
	 * @param int $post_id Post ID.
	 */
	public function handle_post_delete( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		$assistant_id = $this->active_assistant_id();
		if ( '' === $assistant_id || ! $this->is_allowed_type( $post->post_type ) ) {
			return;
		}

		$this->send(
			$assistant_id,
			'delete',
			$this->batch_type_for( $post->post_type ),
			array(
				'id'    => (int) $post->ID,
				'title' => $post->post_title,
			)
		);
	}

	/**
	 * Handle saving/updating WooCommerce products with rich attributes & pricing.
	 *
	 * @param int $product_id Product ID.
	 */
	public function handle_product_save( $product_id ) {
		$assistant_id = $this->active_assistant_id();
		if ( '' === $assistant_id || ! $this->is_allowed_type( 'product' ) ) {
			return;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product || $product->is_type( 'variation' ) ) {
			return;
		}

		$item = $this->scanner->format_product( $product );
		if ( $item ) {
			$this->send( $assistant_id, 'update', 'products', $item );
		} elseif ( 'publish' === $product->get_status() ) {
			// Published but excluded (password protected or filtered out).
			$this->send(
				$assistant_id,
				'delete',
				'products',
				array(
					'id'    => (int) $product_id,
					'title' => $product->get_name(),
				)
			);
		}
	}
}
